-- Etapa 2 (inventario/pedidos): borrar un pedido ya no lo elimina; queda «Eliminado» con historial.
ALTER TABLE warehouse_orders ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL;
