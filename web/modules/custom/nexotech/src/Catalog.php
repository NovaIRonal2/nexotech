<?php

namespace Drupal\nexotech;

/**
 * Lee los productos (nodos "producto") de Drupal.
 */
class Catalog {

  public static function products(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'producto')->condition('status', 1)->sort('nid')->execute();
    $out = [];
    $reserved = Orders::reserved();
    foreach ($storage->loadMultiple($ids) as $node) {
      $term = $node->get('field_categoria')->entity;
      $price = (float) $node->get('field_precio')->value;
      $out[] = [
        'id' => (int) $node->id(),
        'title' => $node->label(),
        'brand' => (string) $node->get('field_marca')->value,
        'specs' => (string) $node->get('field_especificaciones')->value,
        'image' => (string) $node->get('field_imagen_url')->value,
        'category' => $term ? $term->label() : '',
        'price' => $price,
        'stock' => max(0, (int) $node->get('field_stock')->value - ($reserved[$node->id()] ?? 0)),
        'price_fmt' => 'S/ ' . number_format($price, 2, '.', ','),
      ];
    }
    return $out;
  }

  public static function categories(): array {
    $names = [];
    $tree = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->loadTree('categoria_producto');
    foreach ($tree as $term) {
      $names[] = $term->name;
    }
    return $names;
  }

  /**
   * Texto del catálogo actual que se envía a Nova (n8n -> Groq).
   */
  public static function text(): string {
    $lines = [];
    foreach (self::products() as $p) {
      $lines[] = sprintf('- %s (%s, %s): %s - %s - stock: %d', $p['title'], $p['brand'], $p['category'], $p['price_fmt'], $p['specs'], $p['stock']);
    }
    return implode("\n", $lines);
  }

}
