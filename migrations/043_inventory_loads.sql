-- Plan de unificación, fase 1: cargas SYS/KYTE con vista previa, historial y reversión. STOCK vacío = NULL («Por revisar»), no 0.
ALTER TABLE products MODIFY COLUMN stock INT NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS inventory_loads (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source VARCHAR(4) NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    file_hash CHAR(64) NOT NULL,
    cut_at DATETIME NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'revision',
    created_by VARCHAR(100) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    applied_at DATETIME NULL,
    reverted_at DATETIME NULL,
    summary MEDIUMTEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS inventory_load_rows (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    load_id INT UNSIGNED NOT NULL,
    sku VARCHAR(100) NOT NULL,
    file_code VARCHAR(100) NOT NULL DEFAULT '',
    in_sheet TINYINT NOT NULL DEFAULT 1,
    status VARCHAR(8) NOT NULL,
    old_stock INT NULL,
    new_stock INT NULL,
    old_price DECIMAL(14,2) NULL,
    new_price DECIMAL(14,2) NULL,
    sys_price DECIMAL(14,2) NULL,
    old_sys_price DECIMAL(14,2) NULL,
    old_sys_stock INT NULL,
    prev_cut_at DATETIME NULL,
    prev_cut_load INT UNSIGNED NULL,
    applied TINYINT NOT NULL DEFAULT 0,
    note VARCHAR(255) NOT NULL DEFAULT '',
    INDEX idx_load (load_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS inventory_sku_cuts (
    sku VARCHAR(100) NOT NULL PRIMARY KEY,
    cut_at DATETIME NOT NULL,
    load_id INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
