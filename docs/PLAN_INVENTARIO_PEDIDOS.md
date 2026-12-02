# Plan: inventario manual + pedidos ligados al stock (v2)
Decisiones del dueño (2026-12-02): opción B, descuento AL FACTURAR; editar stock: Admin/Dev/Facturación; sin stock → avisar al vendedor, bloquear en tienda; devolver facturado: basta uno (Admin o Facturación) con motivo; borrar pedido → estado «Eliminado» con historial, se mantiene `PEDIDOS_DELETE_PASSWORD`.
- **Idea B**: SYS (`sys_stock`) no se toca por pedidos. Nueva cifra «comprometido» (unidades de pedidos facturados que SYS aún no refleja). Disponible = SYS − comprometido. Cancelar/borrar/devolver un facturado la reintegra; una carga SYS marca desde qué carga ya está incluido.
1. ✅ Inventario manual (lista + lote + registro `inventory_adjustments`).
2. ✅ (PR en revisión) Borrar pedido con auditoría (Admin/Facturación, aunque esté facturado): estado «Eliminado», filtro para verlos.
3. ✅ (PR en revisión) Devolver pedido a etapa anterior / modificar (Admin o Facturación, motivo obligatorio; quita la marca facturado y reintegra).
4. ✅ (PR en revisión) Stock comprometido y disponible (Vender/Tienda usan disponible; vista SYS/comprometido/disponible).
5. ✅ (PR en revisión) Reporte de cuadre con SYS tras cada carga.

**Reglas de la etapa 4**: `stock_commits` (migración 051) guarda unidades finales por código al pasar a Facturado; `products.committed` = suma activa; `stockSql()` = SYS − comprometido, `stockBaseSql()` = SYS. Se reintegra al devolver, cancelar, eliminar o quitar facturado. Una carga SYS libera lo facturado antes de subirla (supone que SYS ya lo descontó). Tienda no deja pedir más que el disponible; Vender avisa. Shopify sigue usando SYS puro.
