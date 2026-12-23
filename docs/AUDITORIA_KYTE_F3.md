# Fase 3 · Ventas y pedido único

23 de diciembre de 2026 · Primer avance para revisión. Base de producción `94b355f` (PR #283).
Plan vigente en [PLAN_KINO_UNIFICADO.md](PLAN_KINO_UNIFICADO.md), apartados 2, 4 y 5.

## Punto de partida

En Railway PRUEBAS se aprobó el conteo simulado #1 de 312-2. Se trasladaron dos unidades de A-03 a B-07. Al recargar quedaron 15 y 10, total 25. Se comprobó el historial y la vista previa #4. La escritura de STOCK por conteo permaneció deshabilitada. Las ubicaciones del piloto son ficticias.

## Primer avance

`src/services/OrderAvailability.php` calcula una vista previa interna por variante. Recibe líneas con `code` y `qty` como las de `warehouse_orders`. Agrupa antes de comparar y conserva separadores y ceros iniciales. El consumidor debe entregar cantidades enteras validadas.

| Dato por SKU | Origen esperado |
|---|---|
| stock | Última lectura fiable del stock físico según Master. Usar null si falta, es dudosa o está desactualizada |
| reserved | Suma de reservas vigentes sin facturar, excluyendo las de la versión que se reemplaza al editar |
| invoiced | Unidades facturadas pendientes de conciliación con SYS, excluidas ya de reserved |

Cada unidad comprometida se incluye en un solo grupo. La disponibilidad es stock menos ambos grupos. El margen de tres de Shopify pertenece al canal web. Si los datos no cuadran, la línea queda en revisión. El resultado es interno y contiene cantidades que no se deben mostrar al público.

## Pruebas y límites

PHP 8.4.28 local. Sintaxis correcta y 17 comprobaciones superadas con `php tests/order_availability_test.php`. Incluyen variantes similares, líneas repetidas, agotados, faltantes, última unidad, facturación y entradas inválidas. Sin base, interfaz ni servicios externos. No se modifican rutas, tablas, pedidos, Master ni Shopify. Para revertir este primer avance basta retirar los archivos nuevos.

## Siguiente entrega para Claude y Codex

1. Trabajar sobre esta rama o incorporar sus commits. Mantener el modo real apagado hasta el piloto. Revisar `src/controllers/api_vender.php` y `src/controllers/warehouse_orders.php`. Identificar los clientes y pedidos existentes y cómo enlazar cada pedido con bodega sin repetirlo.
2. Incorporar identidad del vendedor y permisos del servidor. Buscar clientes por nombre o teléfono, guardar y reabrir borradores del usuario. Evitar importar automáticamente los datos demo del navegador.
3. Implementar reservas persistentes. Al confirmar, bloquear las variantes en orden estable, releer saldos y compromisos, recalcular disponibilidad y precios en el servidor y guardar pedido y reservas en una transacción. Repetir la misma confirmación debe devolver el mismo pedido. No permitir que dos vendedores confirmen la última unidad.
4. Pasar de reservado a facturado pendiente sin liberar unidades. Conciliar solo con evidencia de SYS. Una cancelación previa a facturación libera su reserva una vez. No descontar STOCK en Master. Documentar el vencimiento elegido antes de activar reservas reales.
5. Generar el resumen del cliente con descuento autorizado, envío, anticipo y saldo. Conservar un único pedido para bodega y sus entregas parciales. Una guía de 8 sobre 10 deja 2 pendientes.
6. Entregar pruebas en base aislada de pedido normal, faltante, dos vendedores simultáneos, reintento, cancelación, facturación y despacho parcial. Documentar respaldo y reversión antes de activar en producción.
