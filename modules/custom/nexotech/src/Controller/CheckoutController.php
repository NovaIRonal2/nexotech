<?php

namespace Drupal\nexotech\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\nexotech\Orders;
use Drupal\nexotech\Stripe;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Compra, pago con Stripe y páginas de resultado.
 */
class CheckoutController extends ControllerBase {

  const METHODS = ['Tarjeta', 'Yape', 'Contra entrega'];
  const WHATSAPP = '51955512753';

  public function checkout(Request $request): JsonResponse {
    $flood = \Drupal::flood();
    if (!$flood->isAllowed('nexotech.checkout', 10, 600)) {
      return $this->fail('Demasiados intentos. Espera unos minutos.', 429);
    }
    $flood->register('nexotech.checkout', 600);

    $data = json_decode($request->getContent(), TRUE);
    if (!str_starts_with((string) $request->headers->get('Content-Type'), 'application/json') || !is_array($data)) {
      return $this->fail('Solicitud no válida.');
    }
    $customer = [];
    foreach (['customer' => 120, 'phone' => 30, 'city' => 80, 'address' => 255] as $key => $max) {
      $customer[$key] = mb_substr(trim((string) ($data[$key] ?? '')), 0, $max);
      if ($customer[$key] === '') {
        return $this->fail('Completa todos los datos.');
      }
    }
    $method = (string) ($data['payment'] ?? '');
    $cart = [];
    foreach ((array) ($data['items'] ?? []) as $line) {
      $id = (int) ($line['id'] ?? 0);
      $qty = (int) ($line['qty'] ?? 0);
      if ($id > 0 && $qty > 0 && $qty <= 100) {
        $cart[$id] = $qty;
      }
    }
    if (!in_array($method, self::METHODS, TRUE) || !$cart || count($cart) > 50) {
      return $this->fail('Revisa tu carrito y el medio de pago.');
    }
    if ($method === 'Tarjeta' && Stripe::key() === '') {
      return $this->fail('El pago con tarjeta aún no está configurado.', 503);
    }

    try {
      $order = Orders::create($cart, $customer, $method);
    }
    catch (\DomainException $e) {
      return $this->fail($e->getMessage(), 409);
    }

    if ($method !== 'Tarjeta') {
      $yape = $method === 'Yape';
      $text = 'Hola NexoTech, mi pedido es el #' . $order['id'] . " (pago: $method).\n";
      foreach ($order['items'] as $i) {
        $text .= $i['qty'] . ' x ' . $i['title'] . "\n";
      }
      $text .= 'Total: S/ ' . number_format($order['total'] / 100, 2);
      if ($yape) {
        $text .= "\nTe envío la captura de mi Yape.";
      }
      return new JsonResponse([
        'title' => 'Pedido #' . $order['id'] . ' registrado',
        'message' => $yape
          ? 'Yapea S/ ' . number_format($order['total'] / 100, 2) . ' escaneando el QR y envíanos la captura por WhatsApp. Confirmaremos tu pago.'
          : 'Pagarás S/ ' . number_format($order['total'] / 100, 2) . ' al recibir tu pedido. Coordina la entrega por WhatsApp.',
        'yape' => $yape,
        'whatsapp' => 'https://wa.me/' . self::WHATSAPP . '?text=' . rawurlencode($text),
        'receipt' => ReportController::receiptLink(Orders::load($order['id']))->toString(),
      ]);
    }

    $base = $request->getSchemeAndHttpHost() . $request->getBasePath();
    $params = [
      'mode' => 'payment',
      'success_url' => $base . '/pago/exito?session_id={CHECKOUT_SESSION_ID}',
      'cancel_url' => $base . '/pago/cancelado?session_id={CHECKOUT_SESSION_ID}',
      'expires_at' => time() + 1860,
      'client_reference_id' => $order['id'],
    ];
    foreach ($order['items'] as $n => $i) {
      $params['line_items'][$n] = [
        'quantity' => $i['qty'],
        'price_data' => [
          'currency' => 'pen',
          'unit_amount' => $i['price'],
          'product_data' => ['name' => $i['title']],
        ],
      ];
    }
    try {
      $session = Stripe::call('POST', 'checkout/sessions', $params);
      if (empty($session['id']) || empty($session['url'])) {
        throw new \RuntimeException('Respuesta incompleta de Stripe.');
      }
    }
    catch (\Exception $e) {
      Orders::cancel($order['id']);
      $this->getLogger('nexotech')->error('Stripe: @m', ['@m' => $e->getMessage()]);
      return $this->fail('No se pudo iniciar el pago. Intenta de nuevo.', 502);
    }
    \Drupal::database()->update('nexotech_sale')->fields(['session_id' => $session['id']])
      ->condition('id', $order['id'])->execute();
    return new JsonResponse(['redirect' => $session['url']]);
  }

  public function success(Request $request): array {
    $order = $this->orderFromRequest($request);
    if ($order) {
      Orders::sync($order);
      $order = Orders::load($order->id);
    }
    $paid = $order && $order->status === 'pagado';
    if ($paid) {
      $text = "¡Pago confirmado! Pedido #{$order->id} por S/ " . number_format($order->total / 100, 2) . '.';
    }
    else {
      $text = 'Todavía no pudimos confirmar el pago. Actualiza la página en unos segundos o escríbenos por WhatsApp.';
    }
    return $this->result($text, $paid, $order);
  }

  public function cancelled(Request $request): array {
    $order = $this->orderFromRequest($request);
    if ($order && $order->status === 'pendiente') {
      try {
        Stripe::call('POST', 'checkout/sessions/' . rawurlencode($order->session_id) . '/expire');
        Orders::cancel($order->id);
      }
      catch (\Exception $e) {
        Orders::sync($order);
      }
    }
    return $this->result('El pago no se completó. Tu carrito sigue guardado.', FALSE);
  }

  private function orderFromRequest(Request $request): ?object {
    $session = (string) $request->query->get('session_id');
    return $session === '' ? NULL : Orders::bySession($session);
  }

  private function result(string $text, bool $paid, ?object $order = NULL): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['pay-result'], 'data-paid' => $paid ? '1' : '0'],
      'text' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $text],
      'receipt' => $paid ? [
        '#type' => 'link',
        '#title' => 'Descargar nota de venta (PDF)',
        '#url' => ReportController::receiptLink($order),
        '#attributes' => ['class' => ['pay-receipt']],
      ] : [],
      'back' => ['#type' => 'link', '#title' => 'Volver a la tienda', '#url' => \Drupal\Core\Url::fromRoute('<front>')],
      '#cache' => ['max-age' => 0],
    ];
  }

  private function fail(string $message, int $code = 400): JsonResponse {
    return new JsonResponse(['error' => $message], $code);
  }

}
