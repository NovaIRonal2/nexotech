<?php

namespace Drupal\nexotech;

/**
 * Datos del reporte de ventas.
 */
class Report {

  /**
   * Pedidos pagados por medio de pago: [medio => [pedidos, total]].
   */
  public static function methods(): array {
    $q = \Drupal::database()->select('nexotech_sale', 'o');
    $q->condition('o.status', 'pagado');
    $q->addField('o', 'method');
    $q->addExpression('COUNT(o.id)', 'n');
    $q->addExpression('SUM(o.total)', 'cents');
    $q->groupBy('o.method');
    $out = [];
    foreach ($q->execute()->fetchAll() as $row) {
      $out[$row->method] = [(int) $row->n, $row->cents / 100];
    }
    return $out;
  }

  const HEADER = ['Producto', 'Categoría', 'Precio actual (S/)', 'Vendidos', 'Total vendido (S/)', 'Stock restante'];

  public static function products(): array {
    $q = \Drupal::database()->select('nexotech_sale_item', 'i');
    $q->join('nexotech_sale', 'o', 'o.id = i.order_id');
    $q->condition('o.status', 'pagado');
    $q->addField('i', 'nid');
    $q->addExpression('SUM(i.qty)', 'units');
    $q->addExpression('SUM(i.qty * i.price)', 'cents');
    $q->groupBy('i.nid');
    $sold = $q->execute()->fetchAllAssoc('nid');

    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'producto')->sort('title')->execute();
    $rows = [];
    foreach ($storage->loadMultiple($ids) as $node) {
      $term = $node->get('field_categoria')->entity;
      $s = $sold[$node->id()] ?? NULL;
      $rows[] = [
        $node->label(),
        $term ? $term->label() : '',
        number_format((float) $node->get('field_precio')->value, 2, '.', ''),
        (int) ($s->units ?? 0),
        round(($s->cents ?? 0) / 100, 2),
        (int) $node->get('field_stock')->value,
      ];
    }
    return $rows;
  }

}
