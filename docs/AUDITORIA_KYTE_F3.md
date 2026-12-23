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

## Segunda entrega · Pedidos reales (23 de diciembre, para revisión de Codex)

Apagado. Solo se activa con `KINO_KYTE=1`, `KINO_KYTE_PEDIDOS=1` y `PEDIDOS_CLAVE` definida. Sin fusionar.

**Qué hace.** Cuentas de vendedor (`/vender/entrar`), clientes, borradores, confirmar con reserva, editar, repetir, resumen con envío, anticipo y saldo, bodega, facturar, despacho parcial, cancelar y conciliar con SYS. Código en `src/services/Orders.php` (usa `OrderAvailability`), migración 046.

**Reglas elegidas. El dueño puede cambiarlas.**
- Confirmar exige disponibilidad y precio en todas las líneas. Si no, queda como borrador, que no reserva.
- Stock usado: STOCK de la Hoja master con sincronización buena de las últimas 6 h (`KINO_STOCK_MAX_HORAS`). Vacío o viejo = no se confirma. 0 o negativo = agotado.
- Vencimiento de reserva: 48 h propuestas (`KINO_RESERVA_HORAS`). Al vencer solo se marca «Reserva vencida»; no se libera sola.
- Vendedor («básico», como en V2): ve clientes y pedidos confirmados de todos; los borradores solo su autor y el admin; descuento máximo 10 %. Admin: hasta 100 % y conciliar.
- Se edita mientras bodega no haya guardado avance. Se cancela mientras no haya unidades facturadas.
- Facturar (botón de Pedidos bodega, con sesión de vendedor o admin) factura lo alistado; el faltante sigue reservado hasta «Facturar pendientes» o «Anular pendientes».
- Solo se despacha lo facturado.
- «Conciliar con SYS» solo libera códigos con un corte SYS aplicado posterior a la factura, y lo confirma una persona.

**Pruebas.** `tests/orders_db_test.php` en MariaDB desechable: todas pasan, incluida la de dos procesos a la vez por la última unidad (solo uno la obtiene) y los reintentos. Recorrido en navegador (celular y computador, sin errores de JavaScript): crear vendedor, cliente, confirmar, editar, bodega, facturar y despachar. Las demás pruebas pasan salvo una de `agotados_flush_db_test.php` («solo llega lo agotado confirmado»), que también falla sin estos cambios.

**Puntos para revisar.**
- El total de bodega y su PDF no incluyen el descuento ni el envío; el total del pedido sí.
- El margen de tres de Shopify no descuenta reservas: la web puede ofrecer unidades reservadas si quedan pocas.
- Si se apaga la fase con pedidos abiertos, sus reservas quedan guardadas y esos pedidos no se pueden facturar ni borrar hasta encenderla.
- No incluye: pegar lista de WhatsApp, enlace público para aceptación del cliente, conteo por estante al alistar ni importación de pedidos de V2.
- MySQL de Railway no se probó; la base de prueba fue MariaDB.

**Antes de activar.** 1) Respaldo de la base (Admin o `cli_sync.php respaldobd`) y de la Hoja master. La migración 046 corre al fusionar aunque la fase esté apagada: crea tablas nuevas y agrega `warehouse_orders.deleted_at`. 2) Probar en PRUEBAS con datos ficticios. 3) Crear `PEDIDOS_CLAVE`, luego `KINO_KYTE_PEDIDOS=1`, luego las cuentas.

**Revertir.** Quitar `KINO_KYTE_PEDIDOS`. Las tablas pueden quedarse; no tocan STOCK ni Shopify.
