-- Etapa 4: cartera de clientes. Saldo en pesos que escribe una persona (no sale de los pedidos ni toca el stock) y su historial.
ALTER TABLE customers ADD COLUMN balance DECIMAL(14,2) NOT NULL DEFAULT 0;
ALTER TABLE customers ADD COLUMN debt_since DATE NULL DEFAULT NULL;
ALTER TABLE customers ADD COLUMN balance_note VARCHAR(255) NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS customer_balance_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    customer_id INT UNSIGNED NOT NULL,
    balance_before DECIMAL(14,2) NOT NULL,
    balance_after DECIMAL(14,2) NOT NULL,
    debt_since DATE NULL DEFAULT NULL,
    note VARCHAR(255) NOT NULL DEFAULT '',
    user_name VARCHAR(120) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_balance_log (customer_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
