# NexoTech

Tienda en línea de tecnología sobre Drupal 11 (PHP 8.3, Nginx, MariaDB) en AWS EC2, con stock, tres medios de pago (tarjeta con Stripe en modo de prueba, Yape y contra entrega), reporte de ventas en PDF y el asistente virtual Nova (n8n + Groq).

Proyecto del curso Negocios Electrónicos, Universidad Nacional de Juliaca.

## Contenido

- `web/modules/custom/nexotech/`: módulo de Drupal (productos, pedidos, pagos, PDF, chat).
- `web/themes/custom/nexotech_theme/`: tema de la tienda (carrito, pago, chat, QR de Yape).
- `composer.json`, `composer.lock`, `config/sync/` y `base-de-datos/`: se completan con `scripts/exportar_a_github.sh` desde el servidor.
- `scripts/actualizar_nexotech.sh`: actualizador que instala las funciones de venta en el servidor.
- `scripts/agregar_imagenes.sh`: agrega la página /imagenes-proyecto.
- `docs/`: manuales de instalación, uso y configuración, y documentos de Nginx, base de datos e imágenes.

## Instalación

El código de `web/` va en `/var/www/drupal/web`. Consulta `docs/Manual de instalacion NexoTech.docx`.

## Claves

Las claves (Stripe, Groq, archivo .pem) no se incluyen en este repositorio.
