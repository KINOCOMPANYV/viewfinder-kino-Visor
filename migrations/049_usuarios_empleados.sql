-- Etapa 2 de la integración de v2: cada empleado entra con su usuario. Permiso de inventario aparte, quién marcó «Facturado»
-- y equipos recordados (se guarda solo la huella SHA-256 del token, nunca el token).
ALTER TABLE users ADD COLUMN can_inventory TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE warehouse_orders ADD COLUMN invoiced_by VARCHAR(120) NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS user_devices (
    token_hash CHAR(64) NOT NULL PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    auth_version INT NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_user_devices_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
