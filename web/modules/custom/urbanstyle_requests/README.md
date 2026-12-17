# Solicitudes de clientes

Habilitar con `vendor/bin/drush en urbanstyle_requests -y` después de actualizar urbanstyle_stock. El módulo requiere los contadores de la actualización 11001.

El propietario abre Mis pedidos y selecciona el enlace de la columna de estado. Indica el tipo, las unidades de esta solicitud y el motivo. Solo se admite una solicitud pendiente por pedido. La respuesta y el historial permanecen en la misma pantalla.

En Panel → Solicitudes de clientes, un administrador con permiso de administración de pagos y acceso al pedido puede aprobar o rechazar. El rechazo requiere una explicación. Aprobar una devolución registra la recepción física. Aprobar un reembolso actualiza los pagos simulados o manuales. El importe parcial usa el precio ajustado de los artículos. La última unidad reembolsada incluye el saldo pendiente de envío. Los pedidos sin salidas de inventario no generan entradas.

## Comprobación

1. Con una cuenta de prueba, solicitar una unidad de un pedido con dos unidades pagadas. Comprobar que la solicitud pendiente no altera las existencias.
2. Rechazar con motivo y consultar el historial del cliente. Repetir aprobando la devolución y comprobar que se repone una unidad.
3. Aprobar el reembolso de esa unidad y verificar que el pago sea parcial sin duplicar la reposición. Completar la segunda unidad y comprobar el total.
4. Verificar el bloqueo de decisiones repetidas y el rechazo del acceso de otra cuenta al formulario y a la bandeja.
