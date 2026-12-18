<?php

namespace Drupal\nexotech\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\nexotech\Catalog;

/**
 * Página principal de la tienda.
 */
class StoreController extends ControllerBase {

  public function home(): array {
    return [
      '#theme' => 'nexotech_store',
      '#categories' => Catalog::categories(),
      '#products' => Catalog::products(),
      '#cache' => [
        'tags' => ['node_list', 'taxonomy_term_list', 'nexotech_stock'],
      ],
    ];
  }

}
