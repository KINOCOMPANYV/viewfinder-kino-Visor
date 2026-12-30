-- Revisión del sistema dos veces al día (2026-12-30, SystemReview): un renglón por revisión con su informe en JSON.
CREATE TABLE IF NOT EXISTS system_reviews (
    id INT AUTO_INCREMENT PRIMARY KEY,
    slot VARCHAR(30) NOT NULL,
    ok TINYINT(1) NOT NULL DEFAULT 0,
    report MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_system_reviews_slot (slot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
