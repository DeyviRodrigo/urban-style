# Pagos de prueba de UrbanStyle

Solo para presentaciones. Al instalar con `vendor/bin/drush en urbanstyle_demo -y` se habilitan tres pasarelas de prueba. El checkout debe incluir información de pago, revisión y procesamiento en ese orden.

1. Inicia sesión, añade un producto y selecciona el envío.
2. Elige Tarjeta, Yape o Depósito.
3. Verifica el importe y la referencia US en el resumen. La tarjeta y el celular se muestran enmascarados y no hay campos bancarios editables.
4. Marca la casilla y pulsa «Confirmar pedido». Comprueba en Comercio que se creó un único pago completado en modo test por el saldo total y con referencia DEMO. La entrega sigue el proceso habitual.

El simulador siempre aprueba al confirmar. No valida credenciales ni se comunica con bancos. Los pagos cuentan en los totales e informes de Commerce y activan los eventos normales del pedido. No incluye un gestor de inventario. Antes de usar la tienda para ventas reales, desactiva las tres pasarelas y separa los datos de prueba.
