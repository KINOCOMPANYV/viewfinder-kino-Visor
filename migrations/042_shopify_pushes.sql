-- Envíos de existencias (Hoja master) y precios (SYS × 2,8) a Shopify Poedagar: vista previa guardada, confirmación y resultado (con valores anteriores).
CREATE TABLE IF NOT EXISTS shopify_pushes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    import_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'preview',
    user_name VARCHAR(120) NOT NULL DEFAULT '',
    stock_changes INT UNSIGNED NOT NULL DEFAULT 0,
    price_changes INT UNSIGNED NOT NULL DEFAULT 0,
    plan_json LONGTEXT NOT NULL,
    result_json LONGTEXT NULL,
    created_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    sent_by VARCHAR(120) NOT NULL DEFAULT '',
    KEY idx_shopify_pushes_created (created_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
