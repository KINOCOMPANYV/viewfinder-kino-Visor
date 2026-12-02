-- Etapa 4: stock comprometido. products.committed = unidades de pedidos facturados que SYS aún no refleja.
-- Disponible = existencias SYS − committed (helpers stockSql()).
ALTER TABLE products ADD COLUMN committed INT NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS stock_commits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id INT UNSIGNED NOT NULL,
    sku VARCHAR(100) NOT NULL,
    qty INT NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'activo',
    reason VARCHAR(60) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    released_at DATETIME NULL DEFAULT NULL,
    KEY idx_commits_order (order_id, status),
    KEY idx_commits_sku (sku, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
