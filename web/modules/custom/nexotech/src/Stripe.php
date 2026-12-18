<?php

namespace Drupal\nexotech;

use Drupal\Core\Site\Settings;

/**
 * Cliente mínimo de la API de Stripe Checkout.
 */
class Stripe {

  public static function key(): string {
    $file = Settings::get('nexotech_stripe_key_file', '/etc/nexotech-stripe.key');
    return is_readable($file) ? trim((string) file_get_contents($file)) : '';
  }

  public static function call(string $method, string $path, array $params = []): array {
    $options = ['auth' => [self::key(), ''], 'timeout' => 20];
    if ($params) {
      $options['form_params'] = $params;
    }
    $base = Settings::get('nexotech_stripe_api', 'https://api.stripe.com/v1/');
    $res = \Drupal::httpClient()->request($method, $base . $path, $options);
    return json_decode((string) $res->getBody(), TRUE) ?: [];
  }

}
