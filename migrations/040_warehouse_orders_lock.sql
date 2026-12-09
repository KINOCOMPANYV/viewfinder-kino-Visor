-- Pedidos bodega: bloqueo de pedido (2026-12-09, decisión del dueño). Quien abre un pedido por alistar lo «toma»:
-- locked_device = identificador del celular, locked_by = nombre de quien chequea, locked_at = último latido.
-- El bloqueo vence a los 15 min sin latido (constante WO_LOCK_TTL en el controlador) y se libera al finalizar o con «Soltar pedido».
ALTER TABLE warehouse_orders ADD COLUMN locked_device VARCHAR(40) NOT NULL DEFAULT '';
ALTER TABLE warehouse_orders ADD COLUMN locked_by VARCHAR(80) NOT NULL DEFAULT '';
ALTER TABLE warehouse_orders ADD COLUMN locked_at DATETIME NULL;
