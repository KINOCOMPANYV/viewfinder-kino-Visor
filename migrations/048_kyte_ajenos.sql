-- Fase 3 (segunda revisión de Codex): gestionar pedidos ajenos es un permiso aparte, y cada conciliación recuerda su carga SYS.
ALTER TABLE users ADD COLUMN can_others TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE stock_commits ADD COLUMN load_id INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE stock_commits ADD INDEX idx_commits_load (load_id, status);
