# Inventario de UrbanStyle

Instalar una sola vez con `vendor/bin/drush en urbanstyle_stock -y`. La instalación asigna de 8 a 20 unidades iniciales por variante existente y no procesa ventas históricas. Las variantes nuevas empiezan en cero. Desinstalar el módulo elimina las tablas de stock y movimientos.

En Panel → Inventario, los gestores con permiso de edición de productos pueden ajustar cantidades enteras por SKU. Si cambian las existencias durante la edición se cancela el lote de ajustes en conflicto. La ficha muestra las unidades por talla.

Al completar el saldo del pedido, el guardado del pago descuenta cantidades agrupadas por variante en orden de ID, con una actualización condicionada a tener existencias. La tabla us_stock_sale identifica las salidas por pedido y variante. No se reserva stock en el carrito.

## Devoluciones y reembolsos

En instalaciones existentes, ejecutar `vendor/bin/drush updb` y `vendor/bin/drush cr`. La actualización 11001 conserva las ventas y crea dos contadores por variante. Solo se reponen salidas registradas por este módulo.

- En Pedidos → Devoluciones, registrar el total acumulado de unidades recibidas por variante. La devolución física no genera un reembolso.
- En Pagos → Reembolsar, indicar el importe. En reembolsos parciales del simulador y de pagos manuales, indicar también el total acumulado de unidades reembolsadas por talla. Mantenerlo igual para ajustes de precio o envío. Un importe parcial externo sin detalle de artículos requiere registrar la devolución por separado.
- Al reembolsar todo el pedido se repone lo pendiente, incluso si todavía no se recibió la mercancía. Se considera que las unidades devueltas y las reembolsadas de una misma variante se solapan. La reposición acumulada es el mayor de los dos contadores y nunca supera lo vendido.

## Verificación

- Comprar dos unidades de una talla y comprobar que las demás mantienen el saldo.
- Volver a guardar el pago y comprobar que no hay una segunda salida.
- Probar una cantidad superior al stock y comprobar que se rechaza.
- Para pagos manuales, comprobar que solo el pago que completa el total descuenta stock.
- Vender dos unidades de una talla y una de otra. Recibir una de la primera y reembolsarla. Comprobar una única reposición. Reembolsar la otra talla y luego el saldo. Verificar ambos saldos iniciales y repetir la recepción para descartar duplicados.
