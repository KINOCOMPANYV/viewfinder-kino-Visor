-- Bandeja de agotados hacia KINO CATÁLOGO CONTROL (robot de Google Fotos), 2026-12-19. Ver docs/PLAN_AGOTADOS.md.
CREATE TABLE IF NOT EXISTS agotados (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(100) NOT NULL,
    action VARCHAR(12) NOT NULL DEFAULT 'agotado',
    source VARCHAR(20) NOT NULL DEFAULT 'admin',
    who VARCHAR(100) NOT NULL DEFAULT '',
    order_ref VARCHAR(80) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'pendiente',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    response VARCHAR(500) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_agotados_status (status, id),
    INDEX idx_agotados_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
