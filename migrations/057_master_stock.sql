-- NULL = pendiente de verificación. Los ceros previos requieren releer Master.
ALTER TABLE products MODIFY COLUMN stock INT NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS master_stock_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sku VARCHAR(100) NOT NULL,
    previous_stock INT NULL,
    current_stock INT NULL,
    changed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_master_history (sku, changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TRIGGER IF NOT EXISTS kino_master_insert AFTER INSERT ON products
FOR EACH ROW INSERT INTO master_stock_history (sku, current_stock)
SELECT NEW.sku, NEW.stock WHERE NEW.in_sheet = 1 AND NEW.stock IS NOT NULL;

CREATE TRIGGER IF NOT EXISTS kino_master_update AFTER UPDATE ON products
FOR EACH ROW INSERT INTO master_stock_history (sku, previous_stock, current_stock)
SELECT NEW.sku, IF(OLD.in_sheet = 1, OLD.stock, NULL), IF(NEW.in_sheet = 1, NEW.stock, NULL)
WHERE NOT (IF(OLD.in_sheet = 1, OLD.stock, NULL) <=> IF(NEW.in_sheet = 1, NEW.stock, NULL));
