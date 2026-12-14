-- Ubicación del producto en bodega (2026-12-14). Viene de la columna UBICACION de la Hoja master y se edita en Pedidos bodega.
ALTER TABLE products ADD COLUMN location VARCHAR(100) NOT NULL DEFAULT '';
