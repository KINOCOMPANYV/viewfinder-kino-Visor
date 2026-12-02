-- Restablecer una clave cierra las sesiones abiertas de esa cuenta (versión de acceso que se compara en cada petición).
ALTER TABLE users ADD COLUMN auth_version INT NOT NULL DEFAULT 0;
