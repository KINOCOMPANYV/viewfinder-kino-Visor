-- Inventario externo (SYS PLUS), etapa 1: historial de consultas de stock y precios. Solo comparación, no cambia productos.
CREATE TABLE IF NOT EXISTS external_inventory_runs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    mode VARCHAR(16) NOT NULL,
    scenario VARCHAR(30) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL,
    created_by VARCHAR(100) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    cut_at DATETIME NULL,
    requests INT UNSIGNED NOT NULL DEFAULT 0,
    pages INT UNSIGNED NOT NULL DEFAULT 0,
    received INT UNSIGNED NOT NULL DEFAULT 0,
    error VARCHAR(255) NOT NULL DEFAULT '',
    result_json MEDIUMTEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
