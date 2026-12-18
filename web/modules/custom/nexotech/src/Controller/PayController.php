<?php

namespace Drupal\nexotech\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\nexotech\Catalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pagos con Stripe Checkout, descuento de stock y reporte de ventas.
 */
class PayController extends ControllerBase {

  private function stripe(string $method, string $path, array $form = []): array {
    $options = ['auth' => [Settings::get('nexotech_stripe_sk', ''), ''], 'timeout' => 20];
    if ($form) {
      $options['form_params'] = $form;
    }
    $res = \Drupal::httpClient()->request($method, 'https://api.stripe.com/v1/' . $path, $options);
    return json_decode((string) $res->getBody(), TRUE);
  }

  public function checkout(Request $request): JsonResponse {
    $flood = \Drupal::flood();
    $data = json_decode($request->getContent(), TRUE);
    if (!str_contains((string) $request->headers->get('Content-Type'), 'application/json') || !is_array($data)) {
      return new JsonResponse(['error' => 'Solicitud no válida.'], 400);
    }
    if (!$flood->isAllowed('nexotech.pay', 10, 300)) {
      return new JsonResponse(['error' => 'Demasiados intentos. Espera unos minutos.'], 429);
    }
    $flood->register('nexotech.pay', 300);

    $client = [];
    foreach (['customer' => 100, 'phone' => 30, 'city' => 80, 'address' => 250] as $key => $max) {
      $client[$key] = mb_substr(trim((string) ($data[$key] ?? '')), 0, $max);
      if ($client[$key] === '') {
        return new JsonResponse(['error' => 'Completa todos los datos.'], 400);
      }
    }

    $method = (string) ($data['payment'] ?? '');
    if (!in_array($method, ['tarjeta', 'yape', 'transferencia', 'contraentrega'], TRUE)) {
      return new JsonResponse(['error' => 'Elige un medio de pago.'], 400);
    }

    // Precios y stock salen de Drupal, nunca del navegador.
    $products = array_column(Catalog::products(), NULL, 'id');
    $qtys = [];
    foreach ((array) ($data['items'] ?? []) as $item) {
      $id = (int) ($item['id'] ?? 0);
      $qtys[$id] = ($qtys[$id] ?? 0) + (int) ($item['qty'] ?? 0);
    }
    $items = [];
    $lines = [];
    $total = 0;
    foreach ($qtys as $id => $qty) {
      $p = $products[$id] ?? NULL;
      if (!$p || $qty < 1) {
        return new JsonResponse(['error' => 'Producto no válido en el carrito.'], 400);
      }
      if ($qty > $p['stock']) {
        return new JsonResponse(['error' => "Stock insuficiente: {$p['title']} (quedan {$p['stock']})."], 409);
      }
      $items[] = ['id' => $id, 'title' => $p['title'], 'qty' => $qty, 'price' => $p['price']];
      $lines[] = [
        'quantity' => $qty,
        'price_data' => [
          'currency' => 'pen',
          'unit_amount' => (int) round($p['price'] * 100),
          'product_data' => ['name' => $p['title']],
        ],
      ];
      $total += $qty * $p['price'];
    }
    if (!$items) {
      return new JsonResponse(['error' => 'El carrito está vacío.'], 400);
    }

    $order = $client + [
      'method' => $method,
      'items' => json_encode($items, JSON_UNESCAPED_UNICODE),
      'total' => $total,
      'status' => 'pendiente',
      'created' => time(),
    ];
    if ($method !== 'tarjeta') {
      $code = 'manual_' . bin2hex(random_bytes(16));
      \Drupal::database()->insert('nexotech_order')->fields($order + ['session_id' => $code])->execute();
      return new JsonResponse(['url' => Url::fromRoute('nexotech.success', [], ['query' => ['session_id' => $code]])->toString()]);
    }

    try {
      $success = Url::fromRoute('nexotech.success', [], ['absolute' => TRUE])->toString();
      $session = $this->stripe('POST', 'checkout/sessions', [
        'mode' => 'payment',
        'success_url' => $success . '?session_id={CHECKOUT_SESSION_ID}',
        'cancel_url' => Url::fromRoute('nexotech.home', [], ['absolute' => TRUE])->toString(),
        'line_items' => $lines,
      ]);
      \Drupal::database()->insert('nexotech_order')->fields($order + ['session_id' => $session['id']])->execute();
      return new JsonResponse(['url' => $session['url']]);
    }
    catch (\Throwable $e) {
      \Drupal::logger('nexotech')->error('Stripe: @m', ['@m' => $e->getMessage()]);
      return new JsonResponse(['error' => 'No se pudo iniciar el pago.'], 502);
    }
  }

  /**
   * Confirma con Stripe y descuenta el stock una sola vez.
   */
  private function confirm(string $session_id): ?object {
    $db = \Drupal::database();
    $find = fn() => $db->select('nexotech_order', 'o')->fields('o')->condition('session_id', $session_id)->execute()->fetchObject();
    $order = $find();
    if (!$order || $order->status === 'pagado' || $order->method !== 'tarjeta') {
      return $order ?: NULL;
    }
    try {
      $session = $this->stripe('GET', 'checkout/sessions/' . rawurlencode($session_id));
    }
    catch (\Throwable $e) {
      return $order;
    }
    if (($session['payment_status'] ?? '') === 'paid') {
      $this->markPaid($order);
    }
    return $find();
  }

  /**
   * Marca el pedido como pagado y baja el stock una sola vez.
   */
  private function markPaid(object $order): void {
    $db = \Drupal::database();
    $lock = \Drupal::lock();
    if (!$lock->acquire('nexotech.stock')) {
      return;
    }
    $changed = $db->update('nexotech_order')->fields(['status' => 'pagado'])
      ->condition('id', $order->id)->condition('status', 'pendiente')->execute();
    if ($changed) {
      $storage = $this->entityTypeManager()->getStorage('node');
      foreach (json_decode($order->items, TRUE) as $item) {
        if ($node = $storage->load($item['id'])) {
          $node->set('field_stock', max(0, (int) $node->get('field_stock')->value - $item['qty']))->save();
        }
      }
    }
    $lock->release('nexotech.stock');
  }

  /**
   * El administrador confirma un Yape, transferencia o contra entrega.
   */
  public function approve(int $order_id): RedirectResponse {
    $order = \Drupal::database()->select('nexotech_order', 'o')->fields('o')->condition('id', $order_id)->execute()->fetchObject();
    if ($order && $order->status === 'pendiente' && $order->method !== 'tarjeta') {
      $this->markPaid($order);
      $this->messenger()->addStatus("Pedido #$order_id confirmado y stock actualizado.");
    }
    return new RedirectResponse(Url::fromRoute('nexotech.report')->toString());
  }

  public function success(Request $request): array {
    $order = $this->confirm((string) $request->query->get('session_id', ''));
    $title = 'Pago no confirmado';
    $info = [];
    $qr = '';
    $text = 'Hola NexoTech, tengo una consulta sobre mi pago.';
    if ($order) {
      $total = 'S/ ' . number_format($order->total, 2);
      $text = "Hola NexoTech, mi pedido es el #{$order->id} por $total.";
      if ($order->status === 'pagado') {
        $title = '¡Pago recibido!';
        $info = ["Pedido #{$order->id} · Total: $total"];
      }
      elseif ($order->method !== 'tarjeta') {
        $title = "Pedido #{$order->id} registrado";
        $info = ["Total: $total"];
        if ($order->method === 'yape') {
          $info[] = 'Yapea o plinea al 955 512 753. Titular: ' . Settings::get('nexotech_titular', 'NexoTech');
          $info[] = 'Envía la captura por WhatsApp para confirmar tu pago.';
          $path = \Drupal::service('extension.list.theme')->getPath('nexotech_theme') . '/images/yape-qr.png';
          $qr = file_exists(DRUPAL_ROOT . '/' . $path) ? base_path() . $path : '';
          $text .= ' Envío la captura de mi Yape/Plin.';
        }
        elseif ($order->method === 'transferencia') {
          $info[] = 'Cuenta: ' . Settings::get('nexotech_cuenta', 'solicítala por WhatsApp');
          $info[] = 'Titular: ' . Settings::get('nexotech_titular', 'NexoTech');
          $info[] = 'Envía el comprobante por WhatsApp para confirmar tu pago.';
          $text .= ' Envío mi comprobante de transferencia.';
        }
        else {
          $info[] = 'Pagarás al recibir tu pedido. Coordina la entrega por WhatsApp.';
          $text .= ' Quiero coordinar la entrega contra entrega.';
        }
      }
    }
    return [
      '#type' => 'inline_template',
      '#template' => '<section class="pay-result"{% if ok %} id="pagoOk"{% endif %}><h2>{{ title }}</h2>{% for line in info %}<p>{{ line }}</p>{% endfor %}{% if qr %}<img src="{{ qr }}" alt="QR de Yape" width="240">{% endif %}<p><a href="https://wa.me/51955512753?text={{ text|url_encode }}" target="_blank" rel="noopener">Escríbenos por WhatsApp</a></p><p><a href="/tienda">Volver a la tienda</a></p></section>',
      '#context' => [
        'ok' => $order && ($order->status === 'pagado' || $order->method !== 'tarjeta'),
        'title' => $title,
        'info' => $info,
        'qr' => $qr,
        'text' => $text,
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  public function report(Request $request): array|Response {
    $db = \Drupal::database();
    // Revisa pagos de clientes que no regresaron a la tienda.
    $pending = $db->select('nexotech_order', 'o')->fields('o', ['session_id'])
      ->condition('status', 'pendiente')->condition('method', 'tarjeta')->condition('created', time() - 172800, '>')
      ->orderBy('id', 'DESC')->range(0, 20)->execute()->fetchCol();
    foreach ($pending as $session_id) {
      $this->confirm($session_id);
    }

    $sold = [];
    $income = [];
    $orders = $db->select('nexotech_order', 'o')->fields('o')->condition('status', 'pagado')->orderBy('id', 'DESC')->execute()->fetchAll();
    foreach ($orders as $o) {
      foreach (json_decode($o->items, TRUE) as $i) {
        $sold[$i['id']] = ($sold[$i['id']] ?? 0) + $i['qty'];
        $income[$i['id']] = ($income[$i['id']] ?? 0) + $i['qty'] * $i['price'];
      }
    }
    $rows = [];
    foreach (Catalog::products() as $p) {
      $rows[] = [$p['title'], $sold[$p['id']] ?? 0, $p['stock'], number_format($income[$p['id']] ?? 0, 2, '.', '')];
    }
    $header = ['Producto', 'Vendidos', 'Quedan', 'Ingresos (S/)'];

    if ($request->query->get('csv')) {
      $out = fopen('php://temp', 'r+');
      foreach (array_merge([$header], $rows) as $row) {
        fputcsv($out, $row, ',', '"', '');
      }
      rewind($out);
      return new Response("\xEF\xBB\xBF" . stream_get_contents($out), 200, [
        'Content-Type' => 'text/csv; charset=UTF-8',
        'Content-Disposition' => 'attachment; filename="ventas-nexotech.csv"',
      ]);
    }

    $total = array_sum($income);
    $waiting = [];
    foreach ($db->select('nexotech_order', 'o')->fields('o')->condition('status', 'pendiente')->condition('method', 'tarjeta', '<>')->orderBy('id', 'DESC')->execute() as $o) {
      $waiting[] = [$o->id, $o->method, $o->customer, $o->phone, $o->total, ['data' => [
        '#type' => 'link',
        '#title' => 'Confirmar pago',
        '#url' => Url::fromRoute('nexotech.approve', ['order_id' => $o->id]),
      ]]];
    }
    return [
      'waiting_title' => ['#markup' => '<h2>Pagos por confirmar</h2>'],
      'waiting' => ['#type' => 'table', '#header' => ['N.º', 'Medio', 'Cliente', 'Celular', 'Total (S/)', ''], '#rows' => $waiting, '#empty' => 'No hay pagos pendientes.'],
      'summary' => ['#markup' => '<p><b>Unidades vendidas:</b> ' . array_sum($sold) . ' · <b>Unidades en stock:</b> ' . array_sum(array_column($rows, 2)) . ' · <b>Ingresos:</b> S/ ' . number_format($total, 2) . ' · <a href="?csv=1">Descargar CSV</a></p>'],
      'products' => ['#type' => 'table', '#header' => $header, '#rows' => $rows],
      'title' => ['#markup' => '<h2>Pedidos pagados</h2>'],
      'orders' => [
        '#type' => 'table',
        '#header' => ['N.º', 'Fecha', 'Cliente', 'Celular', 'Total (S/)'],
        '#rows' => array_map(fn($o) => [$o->id, date('d/m/Y H:i', $o->created), $o->customer, $o->phone, $o->total], $orders),
        '#empty' => 'Aún no hay ventas.',
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

}
