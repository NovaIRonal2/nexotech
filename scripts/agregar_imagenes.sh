#!/usr/bin/env bash
# Agrega la página /imagenes-proyecto. Uso: sudo bash agregar_imagenes.sh
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "Ejecuta con sudo."; exit 1; }
RAIZ=/var/www/drupal
MOD=$RAIZ/web/modules/custom/nexotech
[ -f "$MOD/src/Catalog.php" ] || { echo "No se encontró el módulo nexotech."; exit 1; }
cp "$MOD/nexotech.routing.yml" "/root/nexotech.routing.yml.respaldo-$(date +%s)"
cat > "$MOD/src/Controller/ImagenesController.php" <<'PHP'
<?php

namespace Drupal\nexotech\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\nexotech\Catalog;
use Symfony\Component\HttpFoundation\Response;

/**
 * Página imprimible con todas las imágenes usadas en el proyecto.
 */
class ImagenesController extends ControllerBase {

  const PROMOS = [
    'https://images.unsplash.com/photo-1496181133206-80ce9b88a853?auto=format&fit=crop&w=900&q=85',
    'https://images.unsplash.com/photo-1593305841991-05c297ba4575?auto=format&fit=crop&w=900&q=85',
    'https://images.unsplash.com/photo-1587829741301-dc798b83add3?auto=format&fit=crop&w=900&q=85',
  ];

  public function page(): Response {
    $e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $products = '';
    foreach (Catalog::products() as $n => $p) {
      $products .= '<figure><img src="' . $e($p['image']) . '" alt="' . $e($p['title']) . '">'
        . '<figcaption><b>' . ($n + 1) . '. ' . $e($p['title']) . '</b><br>' . $e($p['category']) . '<br><small>' . $e($p['image']) . '</small></figcaption></figure>';
    }
    $promos = '';
    foreach (self::PROMOS as $i => $url) {
      $promos .= '<figure><img src="' . $e($url) . '" alt="Promoción"><figcaption><b>Promoción ' . ($i + 1) . '</b><br><small>' . $e($url) . '</small></figcaption></figure>';
    }
    $qr = base_path() . \Drupal::service('extension.list.theme')->getPath('nexotech_theme') . '/images/yape.png';

    $html = '<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Imágenes del proyecto NexoTech</title><style>
body{font-family:"Times New Roman",serif;font-size:12pt;margin:30px auto;max-width:960px;color:#000}
h1{text-align:center;font-size:18pt}h2{font-size:14pt;border-bottom:1px solid #000;margin-top:28px}
.grid{display:grid;grid-template-columns:repeat(3,1fr);gap:14px}
figure{margin:0;border:1px solid #999;padding:8px;break-inside:avoid;font-size:10pt;word-break:break-all}
figure img{width:100%;height:170px;object-fit:cover;display:block;margin-bottom:6px}
.qr img{height:200px;object-fit:contain}button{padding:8px 16px;font-size:12pt}
@media print{button{display:none}body{margin:0}}
</style></head><body>
<h1>Imágenes utilizadas en el proyecto NexoTech</h1>
<p><button onclick="window.print()">Imprimir o guardar como PDF</button></p>
<h2>1. Código QR de Yape (guardado en el servidor)</h2>
<div class="grid"><figure class="qr"><img src="' . $e($qr) . '" alt="QR de Yape"><figcaption><b>yape.png</b><br><small>themes/custom/nexotech_theme/images/yape.png</small></figcaption></figure></div>
<h2>2. Carrusel de promociones</h2><div class="grid">' . $promos . '</div>
<h2>3. Fotografías de los productos</h2><div class="grid">' . $products . '</div>
</body></html>';
    return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
  }

}
PHP
chmod 644 "$MOD/src/Controller/ImagenesController.php"
if ! grep -q '^nexotech.imagenes:' "$MOD/nexotech.routing.yml"; then
cat >> "$MOD/nexotech.routing.yml" <<'YML'

nexotech.imagenes:
  path: '/imagenes-proyecto'
  defaults:
    _controller: '\Drupal\nexotech\Controller\ImagenesController::page'
    _title: 'Imágenes del proyecto'
  requirements:
    _permission: 'access content'
YML
fi
cd $RAIZ && vendor/bin/drush cache:rebuild
echo "Listo. Abre http://52.21.203.134/imagenes-proyecto"
