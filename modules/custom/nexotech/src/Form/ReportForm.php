<?php

namespace Drupal\nexotech\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\nexotech\Controller\ReportController;
use Drupal\nexotech\Orders;
use Drupal\nexotech\Report;

/**
 * Reporte de ventas y stock, y confirmación de pagos manuales.
 */
class ReportForm extends FormBase {

  public function getFormId(): string {
    return 'nexotech_report';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    if (!$form_state->isSubmitted()) {
      Orders::syncPending();
    }
    $rows = Report::products();
    $units = array_sum(array_column($rows, 3));
    $money = array_sum(array_column($rows, 4));
    $form['#cache'] = ['max-age' => 0];
    $form['summary'] = [
      '#markup' => "<p><strong>Unidades vendidas: $units &nbsp;|&nbsp; Total vendido: S/ " . number_format($money, 2) . '</strong></p>',
    ];
    $form['pdf'] = [
      '#type' => 'link',
      '#title' => $this->t('Descargar reporte en PDF'),
      '#url' => Url::fromRoute('nexotech.report_pdf'),
      '#attributes' => ['class' => ['button']],
    ];
    $form['products'] = [
      '#type' => 'table',
      '#caption' => 'Ventas y stock por producto',
      '#header' => Report::HEADER,
      '#rows' => $rows,
    ];

    $form['orders'] = [
      '#type' => 'table',
      '#caption' => 'Últimos 100 pedidos',
      '#header' => ['N.º', 'Fecha', 'Cliente', 'Celular', 'Medio', 'Detalle', 'Total (S/)', 'Estado', 'Nota', 'Acción'],
      '#empty' => 'Todavía no hay pedidos.',
    ];
    $orders = \Drupal::database()->select('nexotech_sale', 'o')->fields('o')
      ->orderBy('id', 'DESC')->range(0, 100)->execute()->fetchAll();
    foreach ($orders as $o) {
      $detail = array_map(fn($i) => $i->qty . ' x ' . $i->title, Orders::items($o->id));
      $cells = [
        $o->id,
        \Drupal::service('date.formatter')->format($o->created, 'custom', 'd/m/Y H:i', 'America/Lima'),
        $o->customer,
        $o->phone,
        $o->method,
        implode(', ', $detail),
        number_format($o->total / 100, 2),
        str_replace('_', ' ', $o->status),
      ];
      foreach ($cells as $n => $value) {
        $form['orders'][$o->id][$n] = ['#plain_text' => $value];
      }
      $form['orders'][$o->id]['receipt'] = [
        '#type' => 'link',
        '#title' => 'PDF',
        '#url' => ReportController::receiptLink($o),
      ];
      $form['orders'][$o->id]['action'] = [];
      if ($o->status === 'por_confirmar') {
        foreach (['pay' => 'Confirmar pago', 'cancel' => 'Anular'] as $op => $label) {
          $form['orders'][$o->id]['action'][$op] = [
            '#type' => 'submit',
            '#value' => $label,
            '#name' => $op . '_' . $o->id,
            '#order_id' => (int) $o->id,
            '#op' => $op,
          ];
        }
      }
    }
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $button = $form_state->getTriggeringElement();
    try {
      if ($button['#op'] === 'pay') {
        Orders::markPaid($button['#order_id']);
        $this->messenger()->addStatus('Pago confirmado y stock descontado.');
      }
      else {
        Orders::cancel($button['#order_id']);
        $this->messenger()->addStatus('Pedido anulado.');
      }
    }
    catch (\DomainException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

}
