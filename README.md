# UrbanStyle

Tienda en Drupal 11 y Drupal Commerce. El módulo propio está en `web/modules/custom/urbanstyle` y el tema en `web/themes/custom/urbanstyle_shop`.

## Preparar una copia de la tienda

1. Ejecuta `composer install` desde la raíz con una versión de PHP compatible con el archivo de bloqueo.
2. Configura el servidor para servir únicamente `web/`.
3. Para reproducir la tienda existente, restaura una copia autorizada de la base de datos en un entorno aislado y copia los archivos públicos en `web/sites/default/files/`.
4. Prepara `web/sites/default/settings.php` y `urbanstyle.settings.php` en ese mismo directorio con los valores del entorno. Mantén las credenciales fuera de Git.
5. Para conectar el chat a n8n, configura `/etc/urbanstyle/chat.json` con las claves `endpoint` y `token`. Ejecuta `vendor/bin/drush cr` tras comprobar la conexión a la base de datos de destino.

El repositorio excluye la base de datos, los archivos subidos, las credenciales y las dependencias instaladas. La configuración activa de Drupal se conserva en la base de datos.

**Advertencia** — El script auxiliar `cargar_tienda.php` elimina los nodos existentes antes de cargar imágenes. No lo ejecutes para restaurar la tienda.
