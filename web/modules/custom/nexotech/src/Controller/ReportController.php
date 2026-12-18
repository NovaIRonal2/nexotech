<?php

namespace Drupal\nexotech\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\nexotech\Documents;
use Drupal\nexotech\Orders;
use Drupal\nexotech\Report;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Descarga del reporte y las notas de venta en PDF.
 */
class ReportController extends ControllerBase {

  public function pdf(): Response {
    Orders::syncPending();
    $date = \Drupal::service('date.formatter')->format(time(), 'custom', 'd/m/Y H:i', 'America/Lima');
    return self::download(Documents::report(Report::products(), Report::methods(), $date), 'reporte-ventas-nexotech.pdf');
  }

  public function receipt(int $order_id, string $token): Response {
    $order = Orders::load($order_id);
    if (!$order || !hash_equals(self::token($order), $token)) {
      throw new NotFoundHttpException();
    }
    $date = \Drupal::service('date.formatter')->format($order->created, 'custom', 'd/m/Y H:i', 'America/Lima');
    return self::download(Documents::receipt($order, Orders::items($order_id), $date), "nota-de-venta-$order_id.pdf");
  }

  /**
   * Enlace privado de la nota de venta de un pedido.
   */
  public static function receiptLink(object $order): Url {
    return Url::fromRoute('nexotech.receipt', ['order_id' => $order->id, 'token' => self::token($order)]);
  }

  private static function token(object $order): string {
    return substr(hash_hmac('sha256', "nota:{$order->id}:{$order->created}", Settings::getHashSalt()), 0, 32);
  }

  private static function download(string $content, string $name): Response {
    return new Response($content, 200, [
      'Content-Type' => 'application/pdf',
      'Content-Disposition' => 'attachment; filename="' . $name . '"',
      'Cache-Control' => 'private, no-store',
    ]);
  }

}
