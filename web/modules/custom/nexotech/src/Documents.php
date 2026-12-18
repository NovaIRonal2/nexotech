<?php

namespace Drupal\nexotech;

/**
 * Nota de venta y reporte en PDF.
 */
class Documents {

  const NAVY = '#0b1b33';
  const BLUE = '#1d5eff';
  const MUTED = '#66758c';
  const SOFT = '#f2f5fa';
  const LINE = '#dfe5ee';

  public static function money(float $value): string {
    return 'S/ ' . number_format($value, 2);
  }

  private static function header(Pdf $pdf, string $title, string $ref, string $date): void {
    $pdf->rect(0, 0, Pdf::W, 108, self::NAVY);
    $pdf->rect(0, 108, Pdf::W, 4, self::BLUE);
    $pdf->text(40, 50, 'NEXO', 26, TRUE, '#ffffff');
    $pdf->text(40 + $pdf->width('NEXO', 26, TRUE), 50, 'TECH', 26, TRUE, '#55c8ff');
    $pdf->text(40, 68, 'Laptops, componentes, monitores y periféricos', 9, FALSE, '#c5d3ea');
    $pdf->text(40, 83, 'Juliaca, Puno - Perú  |  WhatsApp 955 512 753', 9, FALSE, '#c5d3ea');
    $pdf->text(555, 46, $title, 16, TRUE, '#ffffff', 'R');
    $pdf->text(555, 66, $ref, 11, TRUE, '#55c8ff', 'R');
    $pdf->text(555, 83, $date, 9, FALSE, '#c5d3ea', 'R');
  }

  /** Cabecera de tabla. Cada columna es [título, x, alineación]. */
  private static function tableHead(Pdf $pdf, float $y, array $columns): void {
    $pdf->rect(40, $y, 515, 24, self::NAVY);
    foreach ($columns as [$label, $x, $align]) {
      $pdf->text($x, $y + 16, $label, 8.5, TRUE, '#ffffff', $align);
    }
  }

  /**
   * @param object $order Fila de nexotech_sale (total en céntimos).
   * @param array $items Filas de nexotech_sale_item.
   */
  public static function receipt(object $order, array $items, string $date): string {
    $pdf = new Pdf();
    $pdf->addPage();
    $number = 'N.º ' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
    self::header($pdf, 'NOTA DE VENTA', $number, $date);

    $paid = $order->status === 'pagado';
    $state = $paid ? 'PAGADO' : ($order->status === 'anulado' ? 'ANULADO' : 'PENDIENTE DE PAGO');
    $pdf->rect(40, 136, 515, 92, self::SOFT);
    $pdf->text(56, 156, 'DATOS DEL CLIENTE', 8, TRUE, self::BLUE);
    foreach ([['Cliente', $order->customer], ['Celular', $order->phone], ['Ciudad', $order->city], ['Dirección', $order->address]] as $i => [$label, $value]) {
      $y = 173 + $i * 14;
      $pdf->text(56, $y, $label . ':', 9, TRUE, self::MUTED);
      $pdf->text(112, $y, $pdf->fit($value, 270, 9), 9);
    }
    $pdf->text(539, 156, 'MEDIO DE PAGO', 8, TRUE, self::BLUE, 'R');
    $pdf->text(539, 173, $order->method, 11, TRUE, self::NAVY, 'R');
    $pdf->rect(419, 188, 120, 24, $paid ? '#12805c' : ($order->status === 'anulado' ? '#b42318' : '#a85d00'));
    $pdf->text(479, 204, $state, 9, TRUE, '#ffffff', 'C');

    $columns = [['CANT.', 62, 'C'], ['DESCRIPCIÓN', 92, 'L'], ['P. UNITARIO', 458, 'R'], ['IMPORTE', 543, 'R']];
    self::tableHead($pdf, 248, $columns);
    $y = 272;
    foreach ($items as $i => $item) {
      if ($y > 700) {
        $pdf->addPage();
        self::tableHead($pdf, 40, $columns);
        $y = 64;
      }
      if ($i % 2) {
        $pdf->rect(40, $y, 515, 24, self::SOFT);
      }
      $pdf->text(62, $y + 16, (string) $item->qty, 10, FALSE, self::NAVY, 'C');
      $pdf->text(92, $y + 16, $pdf->fit($item->title, 280, 10), 10);
      $pdf->text(458, $y + 16, self::money($item->price / 100), 10, FALSE, self::NAVY, 'R');
      $pdf->text(543, $y + 16, self::money($item->price * $item->qty / 100), 10, FALSE, self::NAVY, 'R');
      $y += 24;
    }
    $pdf->rect(40, $y, 515, 1, self::LINE);
    $pdf->rect(345, $y + 16, 210, 40, self::NAVY);
    $pdf->text(361, $y + 41, 'TOTAL', 12, TRUE, '#ffffff');
    $pdf->text(543, $y + 41, self::money($order->total / 100), 15, TRUE, '#ffffff', 'R');

    $pdf->text(297, 778, '¡Gracias por tu compra en NexoTech!', 12, TRUE, self::NAVY, 'C');
    $pdf->text(297, 798, 'Documento interno de un proyecto académico. No es un comprobante de pago autorizado por SUNAT.', 8, FALSE, self::MUTED, 'C');
    return $pdf->output();
  }

  /**
   * @param array $rows [producto, categoría, precio, vendidos, total, stock].
   * @param array $methods [medio => [pedidos, total]] de pedidos pagados.
   */
  public static function report(array $rows, array $methods, string $date): string {
    $pdf = new Pdf();
    $pdf->addPage();
    self::header($pdf, 'REPORTE DE VENTAS', 'Ventas y stock', 'Generado el ' . $date);

    $cards = [
      ['TOTAL VENDIDO', self::money(array_sum(array_column($rows, 4)))],
      ['PEDIDOS PAGADOS', (string) array_sum(array_column($methods, 0))],
      ['UNIDADES VENDIDAS', (string) array_sum(array_column($rows, 3))],
      ['STOCK RESTANTE', (string) array_sum(array_column($rows, 5))],
    ];
    foreach ($cards as $i => [$label, $value]) {
      $x = 40 + $i * 131;
      $pdf->rect($x, 132, 122, 58, self::SOFT);
      $pdf->rect($x, 132, 3, 58, self::BLUE);
      $pdf->text($x + 13, 151, $label, 7.5, TRUE, self::MUTED);
      $pdf->text($x + 13, 176, $value, 15, TRUE, self::NAVY);
    }

    $columns = [['PRODUCTO', 48, 'L'], ['CATEGORÍA', 238, 'L'], ['PRECIO', 382, 'R'], ['VEND.', 420, 'R'], ['TOTAL', 505, 'R'], ['STOCK', 547, 'R']];
    $pdf->text(40, 218, 'Detalle por producto', 13, TRUE, self::NAVY);
    self::tableHead($pdf, 228, $columns);
    $y = 252;
    foreach (array_values($rows) as $i => [$name, $category, $price, $units, $total, $stock]) {
      if ($y > 758) {
        $pdf->addPage();
        self::tableHead($pdf, 40, $columns);
        $y = 64;
      }
      if ($i % 2) {
        $pdf->rect(40, $y, 515, 20, self::SOFT);
      }
      $pdf->text(48, $y + 13.5, $pdf->fit($name, 184, 8.5), 8.5);
      $pdf->text(238, $y + 13.5, $pdf->fit($category, 90, 8.5), 8.5, FALSE, self::MUTED);
      $pdf->text(382, $y + 13.5, number_format((float) $price, 2), 8.5, FALSE, self::NAVY, 'R');
      $pdf->text(420, $y + 13.5, (string) $units, 8.5, $units > 0, self::NAVY, 'R');
      $pdf->text(505, $y + 13.5, number_format($total, 2), 8.5, FALSE, self::NAVY, 'R');
      $pdf->text(547, $y + 13.5, (string) $stock, 8.5, TRUE, $stock <= 3 ? '#b42318' : self::NAVY, 'R');
      $y += 20;
    }
    $pdf->text(40, $y + 14, 'Importes en soles (S/). El stock en rojo indica 3 unidades o menos.', 8, FALSE, self::MUTED);

    if ($y > 640) {
      $pdf->addPage();
      $y = 20;
    }
    $y += 44;
    $pdf->text(40, $y, 'Ventas por medio de pago', 13, TRUE, self::NAVY);
    self::tableHead($pdf, $y + 10, [['MEDIO DE PAGO', 48, 'L'], ['PEDIDOS', 420, 'R'], ['TOTAL', 547, 'R']]);
    $y += 34;
    foreach ($methods as $method => [$count, $total]) {
      $pdf->text(48, $y + 14, $method, 9);
      $pdf->text(420, $y + 14, (string) $count, 9, FALSE, self::NAVY, 'R');
      $pdf->text(547, $y + 14, self::money($total), 9, TRUE, self::NAVY, 'R');
      $pdf->rect(40, $y + 21, 515, 0.6, self::LINE);
      $y += 22;
    }
    if (!$methods) {
      $pdf->text(48, $y + 14, 'Todavía no hay ventas pagadas.', 9, FALSE, self::MUTED);
    }

    for ($n = 0; $n < $pdf->pageCount(); $n++) {
      $pdf->setPage($n);
      $pdf->text(555, 820, 'NexoTech  |  Página ' . ($n + 1) . ' de ' . $pdf->pageCount(), 8, FALSE, self::MUTED, 'R');
    }
    return $pdf->output();
  }

}
