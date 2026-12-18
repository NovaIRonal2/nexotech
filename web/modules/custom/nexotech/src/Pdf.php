<?php

namespace Drupal\nexotech;

/**
 * Generador de PDF A4 sin dependencias (Helvetica, texto y rectángulos).
 */
class Pdf {

  const W = 595;
  const H = 842;

  private const REGULAR = '278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584';
  private const BOLD = '278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584';

  private array $pages = [];
  private int $page = -1;

  public function addPage(): void {
    $this->pages[++$this->page] = '';
  }

  public function pageCount(): int {
    return $this->page + 1;
  }

  public function setPage(int $n): void {
    $this->page = $n;
  }

  /** La coordenada y se mide desde arriba. */
  public function rect(float $x, float $y, float $w, float $h, string $color): void {
    $this->pages[$this->page] .= sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", $this->rgb($color), $x, self::H - $y - $h, $w, $h);
  }

  /** $align: L (x es el borde izquierdo), R (derecho) o C (centro). */
  public function text(float $x, float $y, string $text, float $size = 10, bool $bold = FALSE, string $color = '#111c2e', string $align = 'L'): void {
    if ($align !== 'L') {
      $width = $this->width($text, $size, $bold);
      $x -= $align === 'R' ? $width : $width / 2;
    }
    $safe = strtr($this->encode($text), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => ' ', "\n" => ' ']);
    $this->pages[$this->page] .= sprintf("BT %s rg /F%d %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $this->rgb($color), $bold ? 2 : 1, $size, $x, self::H - $y, $safe);
  }

  public function width(string $text, float $size, bool $bold = FALSE): float {
    static $tables = [];
    $tables[(int) $bold] ??= explode(',', $bold ? self::BOLD : self::REGULAR);
    // Las vocales con tilde miden lo mismo que sin ella.
    $plain = strtr($text, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N']);
    $sum = 0;
    foreach (str_split($this->encode($plain)) as $c) {
      $sum += $tables[(int) $bold][ord($c) - 32] ?? 556;
    }
    return $sum * $size / 1000;
  }

  /** Recorta el texto para que quepa en el ancho dado. */
  public function fit(string $text, float $max, float $size, bool $bold = FALSE): string {
    if ($this->width($text, $size, $bold) <= $max) {
      return $text;
    }
    while ($text !== '' && $this->width($text . '...', $size, $bold) > $max) {
      $text = mb_substr($text, 0, -1);
    }
    return $text . '...';
  }

  public function output(): string {
    $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => ''];
    foreach ([3 => 'Helvetica', 4 => 'Helvetica-Bold'] as $n => $font) {
      $objects[$n] = "<< /Type /Font /Subtype /Type1 /BaseFont /$font /Encoding /WinAnsiEncoding >>";
    }
    $kids = [];
    $n = 5;
    foreach ($this->pages as $content) {
      $kids[] = "$n 0 R";
      $objects[$n] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::W, self::H, $n + 1);
      $objects[$n + 1] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
      $n += 2;
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
    $out = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $id => $body) {
      $offsets[$id] = strlen($out);
      $out .= "$id 0 obj\n$body\nendobj\n";
    }
    $xref = strlen($out);
    $out .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
      $out .= sprintf("%010d 00000 n \n", $offset);
    }
    return $out . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
  }

  private function encode(string $text): string {
    return mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
  }

  private function rgb(string $hex): string {
    return implode(' ', array_map(fn($c) => sprintf('%.3F', hexdec($c) / 255), str_split(ltrim($hex, '#'), 2)));
  }

}
