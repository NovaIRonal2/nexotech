<?php

namespace Drupal\nexotech;

/**
 * Reglas de Nova que no dependen del modelo de lenguaje.
 */
class Nova {

  const INFO = "INFORMACIÓN DE LA TIENDA (úsala para responder):\n"
    . "- WhatsApp y celular de contacto: 955 512 753\n"
    . "- Ubicación: Juliaca, Puno. Envíos a todo el Perú, se coordinan por WhatsApp\n"
    . "- Medios de pago: tarjeta, Yape (con código QR) y contra entrega\n"
    . "- Para comprar: agregar al carrito, pulsar Continuar compra y llenar los datos\n"
    . "- Responde en texto simple, sin asteriscos ni formato Markdown\n";

  /**
   * Respuesta fija para preguntas sobre la tienda; NULL si debe responder la IA.
   */
  public static function answer(string $message): ?string {
    $m = mb_strtolower($message);
    // Si pregunta por productos, que responda la IA.
    if (preg_match('/laptop|computadora|\bpc\b|monitor|teclado|mouse|ssd|memoria|procesador|placa|gr[aá]fica|router|webcam|aud[ií]fono|parlante/u', $m)) {
      return NULL;
    }
    $out = [];
    if (preg_match('/whats ?app|wh?asap|\bwsp\b|contacto|contactar|comunicar|tel[eé]fono|(n[uú]mero|celular) (de|para) (contacto|la tienda|ustedes|whats|celular|llamar)|(su|tu) (n[uú]mero|celular)|d(ame|ime|en) (el|un) (n[uú]mero|celular)/u', $m)) {
      $out[] = 'Nuestro WhatsApp es 955 512 753. Escríbenos y te atendemos.';
    }
    if (preg_match('/\bpagar\b|\bpagos?\b|\byape\b|contra ?entrega|aceptan tarjeta/u', $m)) {
      $out[] = 'Puedes pagar con tarjeta, con Yape (escaneando nuestro QR) o contra entrega. Eliges el medio al finalizar la compra.';
    }
    if (preg_match('/env[ií]os?\b|delivery|ubicaci[oó]n|direcci[oó]n|d[oó]nde (est[aá]n|quedan|se ubican)/u', $m)) {
      $out[] = 'Estamos en Juliaca, Puno, y hacemos envíos a todo el Perú. La entrega se coordina por WhatsApp al 955 512 753.';
    }
    return $out ? implode("\n\n", $out) : NULL;
  }

  /** Quita los signos de Markdown de la respuesta. */
  public static function clean(string $text): string {
    $text = preg_replace('/^[ \t]*[*+\-][ \t]+/m', '• ', $text);
    $text = preg_replace('/^[ \t]*#{1,6}[ \t]*/m', '', $text);
    return trim(str_replace(['**', '__', '`', '*'], '', $text));
  }

  /** Antepone los últimos mensajes para que Nova entienda el contexto. */
  public static function withHistory(string $message, $history): string {
    $lines = [];
    foreach (array_slice(is_array($history) ? $history : [], -6) as $turn) {
      if (is_array($turn) && is_string($turn['text'] ?? NULL)) {
        $who = ($turn['who'] ?? '') === 'bot' ? 'Nova' : 'Cliente';
        $lines[] = $who . ': ' . mb_substr($turn['text'], 0, 300);
      }
    }
    return $lines ? "Conversación previa:\n" . implode("\n", $lines) . "\n\nMensaje actual del cliente: " . $message : $message;
  }

}
