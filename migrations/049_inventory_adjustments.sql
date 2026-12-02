-- Ajustes manuales de inventario (Admin → Inventario): quién, cuándo, de cuánto a cuánto.
CREATE TABLE IF NOT EXISTS inventory_adjustments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id INT UNSIGNED NOT NULL,
    sku VARCHAR(100) NOT NULL,
    old_stock INT NULL,
    new_stock INT NOT NULL,
    mode VARCHAR(10) NOT NULL DEFAULT 'poner',
    batch_key CHAR(12) NOT NULL DEFAULT '',
    user_id INT UNSIGNED NULL,
    user_name VARCHAR(120) NOT NULL DEFAULT '',
    note VARCHAR(200) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    KEY idx_invadj_product (product_id, id),
    KEY idx_invadj_created (created_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
