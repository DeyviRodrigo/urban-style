# UrbanStyle

UrbanStyle es una tienda de ropa y calzado para hombre desarrollada con Drupal 11 y Drupal Commerce. Permite consultar productos y tallas, agregar artículos al carrito y realizar pedidos con recojo o entrega. Los clientes con sesión iniciada pueden consultar disponibilidad y revisar sus pedidos desde el chat.

[Repositorio en GitHub](https://github.com/DeyviRodrigo/urban-style) · [Módulo de la tienda](web/modules/custom/urbanstyle) · [Tema visual](web/themes/custom/urbanstyle_shop) · [Licencia GPL v2](LICENSE.txt)

## Qué incluye el repositorio

| Ruta | Contenido |
| --- | --- |
| [composer.json](composer.json) y [composer.lock](composer.lock) | Dependencias y versiones fijadas para reproducir el entorno |
| [web/modules/custom/urbanstyle](web/modules/custom/urbanstyle) | Catálogo, panel administrativo y asistente de atención |
| [web/themes/custom/urbanstyle_shop](web/themes/custom/urbanstyle_shop) | Presentación de la tienda |
| [scripts](scripts) | Utilidades de carga de catálogo y ofertas |

**Para reproducir la tienda necesitas una copia autorizada de la base de datos y los archivos públicos correspondientes.** Drupal guarda en la base de datos la configuración activa, los productos, las cuentas y los pedidos. Git excluye estos respaldos, las credenciales y las dependencias instaladas. Una instalación nueva de Drupal requiere configurar la tienda y cargar el catálogo por separado.

> [!WARNING]
> El script [cargar_tienda.php](cargar_tienda.php) elimina los nodos existentes antes de cargar imágenes. Omítelo durante la instalación y la restauración. Revisa las utilidades de carga en una copia desechable antes de usarlas.

## Requisitos

- Git, Composer 2 y PHP 8.3 o superior compatible con las dependencias fijadas.
- Un servidor web con soporte para PHP y reescritura de rutas. Configura la raíz pública en el directorio `web/`.
- Una base de datos compatible con Drupal 11 y con el formato del respaldo.
- Para el asistente externo, un flujo de n8n con un webhook HTTPS y un token compartido.

El archivo de bloqueo fija Drupal **11.4.14**, Drupal Commerce **3.3.14** y Drush **13.8.1**. Composer también instala Commerce Shipping y el módulo de Mercado Pago. La habilitación de los módulos y los métodos de pago depende de la configuración del sitio.

## Preparar una copia local

### 1. Descargar el código e instalar dependencias

```bash
git clone https://github.com/DeyviRodrigo/urban-style.git
cd urban-style
composer install
composer check-platform-reqs
```

Ejecuta los comandos desde la raíz del proyecto. Si Composer indica que falta una extensión, habilítala para la versión de PHP que usa la consola y comprueba también la configuración de PHP del servidor web.

### 2. Restaurar los datos en un entorno aislado

1. Crea una base de datos vacía y un usuario con permisos sobre esa base. Importa el respaldo con el cliente del motor correspondiente.
2. Copia los archivos públicos del mismo respaldo a `web/sites/default/files/`. Concede al proceso de PHP acceso de escritura en esa carpeta.
3. Prepara `web/sites/default/settings.php` a partir de `default.settings.php` o de una plantilla autorizada. Configura la conexión en `$databases`, la clave `hash_salt` y los dominios permitidos en `trusted_host_patterns`.
4. Coloca `urbanstyle.settings.php` en el mismo directorio y comprueba que `settings.php` lo incluya si contiene ajustes del entorno. Mantén ambos archivos fuera de Git.
5. Desactiva los envíos de correo reales y configura las integraciones de pago en modo de prueba antes de realizar pedidos.

### 3. Comprobar Drupal

```bash
vendor/bin/drush status
```

Verifica que Drupal arranque y que la conexión corresponda a la base de pruebas. Después reconstruye la caché y revisa el tema activo.

```bash
vendor/bin/drush cr
vendor/bin/drush config:get system.theme default
```

El tema esperado es `urbanstyle_shop`. Comprueba en **Administración → Extender** que el módulo `urbanstyle` esté habilitado.

## Uso y comprobaciones

| Prueba | Resultado esperado |
| --- | --- |
| Abrir `/tienda` como visitante | Aparece el catálogo publicado con imágenes y precios. |
| Elegir una talla y agregar el producto al carrito | La variante, la cantidad y el subtotal coinciden con la selección. |
| Comparar recojo y entrega con datos de prueba | El total refleja el costo del método elegido. |
| Abrir `/panel` con una cuenta autorizada | Se muestra el panel de UrbanStyle. Un visitante anónimo no debe acceder. |
| Consultar un pedido propio desde el chat | El cliente recibe el estado de su pedido. Comprueba también que un pedido ajeno quede protegido. |

## Configurar el chat con n8n

El navegador envía las consultas a `POST /ayuda/chat/mensaje`. La ruta exige una sesión iniciada y un token CSRF válido. El [controlador](web/modules/custom/urbanstyle/src/Controller/ChatController.php) puede resolver consultas de pedidos directamente y consultar existencias por talla. Para las consultas que requieren n8n, prepara `/etc/urbanstyle/chat.json` en el servidor.

```json
{
  "endpoint": "https://example.com/webhook/urbanstyle",
  "token": "REEMPLAZAR_POR_UN_SECRETO"
}
```

Sustituye ambos valores y limita la lectura del archivo al servicio PHP y a los administradores. El flujo debe validar la cabecera `X-UrbanStyle-Bridge` y responder con HTTP 200 y un campo `reply` de texto no vacío.

```json
{"reply": "¿Qué producto te interesa?"}
```

## Solución de problemas

| Síntoma | Qué revisar |
| --- | --- |
| Drupal muestra el instalador | Comprueba la importación y la conexión en `settings.php` antes de continuar. |
| El catálogo devuelve 404 | Revisa la raíz pública, la reescritura de rutas y la habilitación de `urbanstyle`. Reconstruye la caché. |
| Faltan imágenes | Verifica que los archivos correspondan al respaldo y que PHP pueda leerlos y generar miniaturas. |
| El chat devuelve 503 | Revisa la ruta, los permisos y el contenido de `chat.json`. Comprueba la disponibilidad del webhook. |
| El chat devuelve 429 | Se alcanzó un límite de consultas. Espera antes de volver a intentarlo. |

## Contribuir

Trabaja en una rama separada. Incluye en la solicitud de cambios los pasos para reproducir y comprobar el resultado. Si modificas configuración desde la administración de Drupal, documenta cómo aplicarla en otro entorno. Revisa que el cambio excluya datos de clientes, claves y respaldos.
