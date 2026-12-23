-- Plan KINO v1.1, fase 2: ubicaciones con cantidad, traslados, conteos físicos e historial. Ninguna tabla cambia STOCK de la Hoja master.
-- inventory_locations: una fila por variante y estante (loc_key = estante en mayúsculas). La principal es la de products.location
-- (UBICACION de la Hoja master); las demás son «extra». qty NULL = reparto sin verificar.
CREATE TABLE IF NOT EXISTS inventory_locations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sku VARCHAR(100) NOT NULL,
    location VARCHAR(100) NOT NULL,
    loc_key VARCHAR(100) NOT NULL,
    qty INT NULL,
    counted_at DATETIME NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    updated_by VARCHAR(100) NOT NULL DEFAULT '',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sku_loc (sku, loc_key),
    INDEX idx_loc (loc_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Historial de todo lo que pasa en inventario. op_id único = un reintento nunca repite la operación.
CREATE TABLE IF NOT EXISTS inventory_moves (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    op_id VARCHAR(64) NOT NULL,
    kind VARCHAR(12) NOT NULL,
    sku VARCHAR(100) NOT NULL,
    from_loc VARCHAR(100) NOT NULL DEFAULT '',
    to_loc VARCHAR(100) NOT NULL DEFAULT '',
    qty INT NULL,
    detail VARCHAR(500) NOT NULL DEFAULT '',
    result TEXT NULL,
    created_by VARCHAR(100) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_op (op_id),
    INDEX idx_sku (sku, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sesión de conteo por zona: abierta → revision (cerrada para capturas) → cerrada.
CREATE TABLE IF NOT EXISTS inventory_counts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    zone VARCHAR(100) NOT NULL,
    responsible VARCHAR(100) NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'abierta',
    cut_at DATETIME NOT NULL,
    created_by VARCHAR(100) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    closed_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cada captura (una lectura de un estante). mark: normal | cero | sin_etiqueta | dudosa | danado. voided = deshecha.
CREATE TABLE IF NOT EXISTS inventory_count_lines (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    count_id INT UNSIGNED NOT NULL,
    op_id VARCHAR(64) NOT NULL,
    sku VARCHAR(100) NOT NULL,
    location VARCHAR(100) NOT NULL,
    loc_key VARCHAR(100) NOT NULL,
    qty INT NULL,
    mark VARCHAR(12) NOT NULL DEFAULT 'normal',
    voided TINYINT NOT NULL DEFAULT 0,
    created_by VARCHAR(100) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_op (op_id),
    INDEX idx_count (count_id, sku)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Foto del SKU al empezar a contarlo y la decisión del supervisor. load_id = carga CONT de Admin → Inventario que escribe la Hoja master.
CREATE TABLE IF NOT EXISTS inventory_count_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    count_id INT UNSIGNED NOT NULL,
    sku VARCHAR(100) NOT NULL,
    master_at_open INT NULL,
    master_raw VARCHAR(255) NOT NULL DEFAULT '',
    locs_at_open VARCHAR(1000) NOT NULL DEFAULT '',
    first_at DATETIME NOT NULL,
    decision VARCHAR(10) NOT NULL DEFAULT '',
    approved_qty INT NULL,
    reason VARCHAR(500) NOT NULL DEFAULT '',
    decided_by VARCHAR(100) NOT NULL DEFAULT '',
    decided_at DATETIME NULL,
    load_id INT UNSIGNED NULL,
    reconciled_at DATETIME NULL,
    reconciled_note VARCHAR(255) NOT NULL DEFAULT '',
    UNIQUE KEY uq_count_sku (count_id, sku)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
