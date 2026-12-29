-- Fase 3 (auditoría de Codex): permisos por vendedor. Consultar es de toda cuenta activa; lo demás se concede aparte.
ALTER TABLE users ADD COLUMN can_edit TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE users ADD COLUMN can_cancel TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN can_invoice TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN max_disc TINYINT UNSIGNED NOT NULL DEFAULT 10;
