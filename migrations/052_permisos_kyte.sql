-- Permisos por persona como KYTE. Los que ya existían conservan lo que hacían: celular y ver pedidos de otros quedan encendidos,
-- descuento encendido si tenía porcentaje y crédito (cartera) igual que facturar. Equipos autorizados: solo la huella SHA-256.
ALTER TABLE users ADD COLUMN can_admin TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN can_mobile TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE users ADD COLUMN can_see_others TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE users ADD COLUMN can_discount TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN can_products TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN can_credit TINYINT(1) NOT NULL DEFAULT 0;
UPDATE users SET can_discount = 1 WHERE max_disc > 0;
UPDATE users SET can_credit = can_invoice;

CREATE TABLE IF NOT EXISTS trusted_devices (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    token_hash CHAR(64) NOT NULL,
    label VARCHAR(80) NOT NULL DEFAULT '',
    created_by VARCHAR(120) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL DEFAULT NULL,
    UNIQUE KEY uq_trusted_token (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
