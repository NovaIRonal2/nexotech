<?php

namespace Drupal\nexotech;

use Drupal\Core\Cache\Cache;
use Drupal\node\Entity\Node;

/**
 * Pedidos y stock.
 *
 * Estados: pendiente (tarjeta, unidades reservadas), por_confirmar (Yape,
 * transferencia o contra entrega; no reserva), pagado y anulado.
 */
class Orders {

  const LOCK = 'nexotech_stock';

  /**
   * Unidades reservadas por pagos con tarjeta en curso, por producto.
   */
  public static function reserved(): array {
    $q = \Drupal::database()->select('nexotech_sale_item', 'i');
    $q->join('nexotech_sale', 'o', 'o.id = i.order_id');
    $q->condition('o.status', 'pendiente');
    $q->addField('i', 'nid');
    $q->addExpression('SUM(i.qty)', 'qty');
    $q->groupBy('i.nid');
    return array_map('intval', $q->execute()->fetchAllKeyed());
  }

  /**
   * Registra un pedido. $cart es [nid => cantidad]; los precios salen de Drupal.
   *
   * @throws \DomainException
   *   Con un mensaje para el cliente.
   */
  public static function create(array $cart, array $customer, string $method): array {
    return self::locked(function () use ($cart, $customer, $method) {
      $reserved = self::reserved();
      $items = [];
      $total = 0;
      foreach ($cart as $nid => $qty) {
        $node = Node::load($nid);
        if (!$node || $node->bundle() !== 'producto' || !$node->isPublished()) {
          throw new \DomainException('Un producto de tu carrito ya no está disponible.');
        }
        $free = (int) $node->get('field_stock')->value - ($reserved[$nid] ?? 0);
        if ($qty > $free) {
          throw new \DomainException(sprintf('Stock insuficiente de %s: quedan %d.', $node->label(), max(0, $free)));
        }
        $price = (int) round(100 * (float) $node->get('field_precio')->value);
        $items[] = ['nid' => (int) $nid, 'title' => $node->label(), 'qty' => $qty, 'price' => $price];
        $total += $price * $qty;
      }
      $db = \Drupal::database();
      $transaction = $db->startTransaction();
      $id = $db->insert('nexotech_sale')->fields($customer + [
        'method' => $method,
        'status' => $method === 'Tarjeta' ? 'pendiente' : 'por_confirmar',
        'total' => $total,
        'session_id' => '',
        'created' => time(),
        'paid' => 0,
      ])->execute();
      foreach ($items as $item) {
        $db->insert('nexotech_sale_item')->fields($item + ['order_id' => $id])->execute();
      }
      unset($transaction);
      self::refresh();
      return ['id' => (int) $id, 'items' => $items, 'total' => $total];
    });
  }

  public static function load(int $id): ?object {
    return \Drupal::database()->select('nexotech_sale', 'o')->fields('o')
      ->condition('id', $id)->execute()->fetchObject() ?: NULL;
  }

  public static function bySession(string $session): ?object {
    return \Drupal::database()->select('nexotech_sale', 'o')->fields('o')
      ->condition('session_id', $session)->execute()->fetchObject() ?: NULL;
  }

  public static function items(int $id): array {
    return \Drupal::database()->select('nexotech_sale_item', 'i')->fields('i')
      ->condition('order_id', $id)->execute()->fetchAll();
  }

  /**
   * Marca el pedido como pagado y descuenta el stock una sola vez.
   */
  public static function markPaid(int $id): bool {
    return self::locked(function () use ($id) {
      $order = self::load($id);
      if (!$order || !in_array($order->status, ['pendiente', 'por_confirmar'])) {
        return FALSE;
      }
      $items = self::items($id);
      if ($order->status === 'por_confirmar') {
        $reserved = self::reserved();
        foreach ($items as $item) {
          $node = Node::load($item->nid);
          if (!$node || (int) $node->get('field_stock')->value - ($reserved[$item->nid] ?? 0) < $item->qty) {
            throw new \DomainException('No hay stock suficiente de ' . $item->title . '.');
          }
        }
      }
      $db = \Drupal::database();
      $transaction = $db->startTransaction();
      foreach ($items as $item) {
        if ($node = Node::load($item->nid)) {
          $node->set('field_stock', max(0, (int) $node->get('field_stock')->value - $item->qty))->save();
        }
      }
      $db->update('nexotech_sale')->fields(['status' => 'pagado', 'paid' => time()])->condition('id', $id)->execute();
      unset($transaction);
      self::refresh();
      return TRUE;
    });
  }

  public static function cancel(int $id): void {
    self::locked(function () use ($id) {
      \Drupal::database()->update('nexotech_sale')->fields(['status' => 'anulado'])
        ->condition('id', $id)->condition('status', ['pendiente', 'por_confirmar'], 'IN')->execute();
      self::refresh();
    });
  }

  /**
   * Consulta a Stripe el estado de un pago pendiente.
   */
  public static function sync(object $order): void {
    if ($order->status !== 'pendiente') {
      return;
    }
    if ($order->session_id === '') {
      if ($order->created < time() - 2400) {
        self::cancel($order->id);
      }
      return;
    }
    try {
      $s = Stripe::call('GET', 'checkout/sessions/' . rawurlencode($order->session_id));
      if (($s['payment_status'] ?? '') === 'paid' && (int) ($s['amount_total'] ?? 0) === (int) $order->total) {
        self::markPaid($order->id);
      }
      elseif (($s['status'] ?? '') === 'expired') {
        self::cancel($order->id);
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('nexotech')->error('Stripe, pedido @id: @m', ['@id' => $order->id, '@m' => $e->getMessage()]);
    }
  }

  public static function syncPending(): void {
    $orders = \Drupal::database()->select('nexotech_sale', 'o')->fields('o')
      ->condition('status', 'pendiente')->orderBy('id')->range(0, 20)->execute()->fetchAll();
    foreach ($orders as $order) {
      self::sync($order);
    }
  }

  private static function refresh(): void {
    Cache::invalidateTags(['nexotech_stock']);
  }

  private static function locked(callable $fn) {
    $lock = \Drupal::lock();
    for ($i = 0; !$lock->acquire(self::LOCK, 30); $i++) {
      if ($i > 9) {
        throw new \DomainException('La tienda está ocupada, intenta de nuevo.');
      }
      $lock->wait(self::LOCK, 1);
    }
    try {
      return $fn();
    }
    finally {
      $lock->release(self::LOCK);
    }
  }

}
