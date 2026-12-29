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
- Consultar (ver pedidos confirmados y clientes) es de toda cuenta activa. «Editar» (crear, editar, clientes, despachar y bodega), «Cancelar» (cancelar y anular pendientes) y «Facturar» (facturar, quitar facturado y pendientes) se conceden por vendedor. Cuenta nueva: solo editar. Editar, despachar, cancelar y anular valen solo sobre los pedidos propios, salvo con el permiso «Pedidos ajenos»; el admin tiene acceso completo. Los borradores ajenos solo los ve el admin.
- Descuento máximo por vendedor (0 a 100 %, por defecto 10). Al editar se puede conservar, no subir, uno ya autorizado.
- Se edita mientras bodega no haya guardado avance. Se cancela mientras no haya unidades facturadas.
- Al facturar, anular pendientes o quitar «Facturado», las líneas, el total y el saldo del pedido se recalculan con lo vigente. Si el anticipo supera el total, se muestra «Saldo a favor».
- Facturar factura lo alistado; el faltante sigue pendiente. Un producto cambiado en bodega no deja pendiente el anterior.
- Solo se despacha lo facturado.
- «Conciliar con SYS» (solo admin) exige una carga de origen SYS en estado «aplicada», con la fila del código confirmada y corte posterior a la factura. Vista previa, KYTE, conteo, carga incompleta o revertida no sirven.

### Correcciones tras la revisión de Codex (23 de diciembre)

1. La conciliación miraba el corte por código, que también escriben otras operaciones. Ahora exige la carga SYS confirmada. La hora de factura se guarda en hora de Colombia, igual que el corte.
2. Permisos separados (migración 047).
3. Anular pendientes recalcula total y saldo.
4. Bodega y su PDF muestran descuento, envío, total del pedido, anticipo y saldo con la misma cuenta del servidor. El PDF de bodega no tenía botón: se agregó «📄 PDF del pedido» para pedidos de Vender.
5. Descuento máximo por vendedor.

### Segunda revisión de Codex (sobre 3100e57)

1. Pedidos propios por defecto; permiso «Pedidos ajenos» (migración 048). Facturar sigue gobernado solo por «Facturar». En bodega, una sesión de vendedor sin la clave de bodega solo guarda el alistado de sus propios pedidos; el equipo con la clave sigue alistando todos.
2. Una carga SYS con conciliaciones vinculadas no se puede revertir. El admin usa «Deshacer conciliación» (con motivo) en cada pedido indicado: las unidades vuelven a restar disponibilidad y queda en el historial. Conciliar y revertir usan el mismo candado.
3. «PDF del pedido» vuelve a leer los valores del servidor. Sin respuesta, avisa en pantalla y lo escribe dentro del PDF. Un pedido cancelado no genera PDF.

**Pruebas.** `tests/orders_db_test.php` en MariaDB desechable: todas pasan, incluida la de dos procesos a la vez por la última unidad (solo uno la obtiene) y los reintentos. Recorrido en navegador (celular y computador, sin errores de JavaScript): crear vendedor y dar permisos, cliente, confirmar, editar, bodega, facturar, despachar, anular pendientes y abrir el PDF. Las regresiones de los cinco puntos están en `orders_db_test.php`. Las demás pruebas pasan salvo una de `agotados_flush_db_test.php` («solo llega lo agotado confirmado»), que también falla sin estos cambios.

**Puntos para revisar.**
- Las cifras «Total original/final» de bodega siguen siendo a precio de lista; debajo van las comerciales.
- El margen de tres de Shopify no descuenta reservas: la web puede ofrecer unidades reservadas si quedan pocas.
- Si se apaga la fase con pedidos abiertos, sus reservas quedan guardadas y esos pedidos no se pueden facturar ni borrar hasta encenderla.
- No incluye: pegar lista de WhatsApp, enlace público para aceptación del cliente, conteo por estante al alistar ni importación de pedidos de V2.
- MySQL de Railway no se probó; la base de prueba fue MariaDB.

**Antes de activar.** 1) Respaldo de la base (Admin o `cli_sync.php respaldobd`) y de la Hoja master. Las migraciones 046 a 048 corren al fusionar aunque la fase esté apagada: crean tablas y columnas nuevas, incluida `warehouse_orders.deleted_at`. 2) Probar en PRUEBAS con datos ficticios. 3) Crear `PEDIDOS_CLAVE`, luego `KINO_KYTE_PEDIDOS=1`, luego las cuentas.

**Revertir.** Quitar `KINO_KYTE_PEDIDOS`. Las tablas pueden quedarse; no tocan STOCK ni Shopify.
