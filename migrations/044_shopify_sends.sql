-- Plan de unificación, fase 2: historial de envíos Hoja master → Shopify (vista previa, resultado y reversión).
CREATE TABLE IF NOT EXISTS shopify_sends (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    status VARCHAR(16) NOT NULL DEFAULT 'preview',
    user_name VARCHAR(100) NOT NULL DEFAULT '',
    plan_json MEDIUMTEXT NOT NULL,
    result_json TEXT NULL,
    created_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    sent_by VARCHAR(100) NULL,
    reverted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
