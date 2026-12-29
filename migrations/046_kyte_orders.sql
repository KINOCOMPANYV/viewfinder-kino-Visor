-- Plan KINO v1.1, fase 3: vendedores, clientes, pedidos reales y reservas. users/customers/stock_commits siguen el esquema de v2.
-- Ninguna tabla cambia STOCK de la Hoja master. Se usan solo con KINO_KYTE_PEDIDOS=1.
CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(40) NOT NULL,
    name VARCHAR(120) NOT NULL DEFAULT '',
    password_hash VARCHAR(255) NOT NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'basico',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    auth_version INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL DEFAULT '',
    phone VARCHAR(40) NOT NULL DEFAULT '',
    phone_key VARCHAR(20) NULL DEFAULT NULL,
    doc_id VARCHAR(40) NOT NULL DEFAULT '',
    city VARCHAR(80) NOT NULL DEFAULT '',
    address VARCHAR(255) NOT NULL DEFAULT '',
    seller_user_id INT UNSIGNED NULL DEFAULT NULL,
    note VARCHAR(1000) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_customers_phone (phone_key),
    KEY idx_customers_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stage: borrador (sin reserva) | confirmado (reserva y pedido en bodega) | cancelado. El avance de bodega se lee de warehouse_orders.
CREATE TABLE IF NOT EXISTS orders (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    number VARCHAR(20) NULL DEFAULT NULL,
    stage VARCHAR(20) NOT NULL DEFAULT 'borrador',
    customer_id INT UNSIGNED NULL DEFAULT NULL,
    customer_name VARCHAR(255) NOT NULL DEFAULT '',
    customer_phone VARCHAR(40) NOT NULL DEFAULT '',
    seller_user_id INT UNSIGNED NOT NULL DEFAULT 0,
    seller_name VARCHAR(120) NOT NULL DEFAULT '',
    warehouse_order_id INT NULL DEFAULT NULL,
    items_count INT NOT NULL DEFAULT 0,
    total DECIMAL(14,2) NOT NULL DEFAULT 0,
    discount_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
    delivery_fee DECIMAL(12,2) NOT NULL DEFAULT 0,
    deposit DECIMAL(12,2) NOT NULL DEFAULT 0,
    note VARCHAR(1000) NOT NULL DEFAULT '',
    version INT UNSIGNED NOT NULL DEFAULT 1,
    expires_at DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_orders_number (number),
    UNIQUE KEY uq_orders_warehouse (warehouse_order_id),
    KEY idx_orders_stage (stage, created_at),
    KEY idx_orders_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_lines (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id INT UNSIGNED NOT NULL,
    sku VARCHAR(100) NOT NULL,
    name VARCHAR(255) NOT NULL DEFAULT '',
    qty INT NOT NULL,
    price DECIMAL(12,2) NOT NULL DEFAULT 0,
    KEY idx_order_lines (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- op_id único = reintentar la misma operación no la repite.
CREATE TABLE IF NOT EXISTS order_history (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id INT UNSIGNED NOT NULL,
    op_id VARCHAR(64) NULL DEFAULT NULL,
    action VARCHAR(20) NOT NULL,
    note VARCHAR(1000) NOT NULL DEFAULT '',
    user_id INT UNSIGNED NOT NULL DEFAULT 0,
    user_name VARCHAR(120) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_order_history_op (op_id),
    KEY idx_order_history_order (order_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- status: reservado | facturado (pendiente de SYS) | conciliado | liberado. Las dos primeras restan disponibilidad.
CREATE TABLE IF NOT EXISTS stock_commits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id INT UNSIGNED NOT NULL,
    sku VARCHAR(100) NOT NULL,
    qty INT NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'reservado',
    reason VARCHAR(60) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    invoiced_at DATETIME NULL DEFAULT NULL,
    released_at DATETIME NULL DEFAULT NULL,
    KEY idx_commits_order (order_id, status),
    KEY idx_commits_sku (sku, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_shipments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id INT UNSIGNED NOT NULL,
    sku VARCHAR(100) NOT NULL,
    qty INT NOT NULL,
    guide VARCHAR(100) NOT NULL DEFAULT '',
    carrier VARCHAR(100) NOT NULL DEFAULT '',
    created_by VARCHAR(120) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_shipments_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE warehouse_orders ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL;
