<?php
/**
 * Cuentas de empleados (tabla users, mismo esquema que v2). El Admin es la cuenta de las variables de entorno; aquí solo se crean
 * cuentas «basico», y lo que puede cada una son interruptores (PERMS) que se leen en cada petición.
 */
class Users
{
    /** Clave del permiso => [columna, texto del interruptor]. Única lista: sesión, pantalla Usuarios y guardado salen de aquí. */
    public const PERMS = [
        'edit' => ['can_edit', 'Alistar y editar pedidos'],
        'invoice' => ['can_invoice', 'Marcar pedidos como facturados'],
        'cancel' => ['can_cancel', 'Cancelar o borrar pedidos'],
        'inventory' => ['can_inventory', 'Controlar inventario (subir SYS, conteos y ubicaciones)'],
        'others' => ['can_others', 'Cambiar pedidos de otros vendedores'],
    ];

    /** Perfiles para marcar los interruptores de una vez al crear la cuenta; después se cambia lo que se quiera. */
    public const PROFILES = [
        'Facturación' => ['invoice'],
        'Facturación e inventario' => ['invoice', 'inventory'],
        'Gestor de bodega' => ['edit', 'cancel', 'others'],
        'Pedidos' => ['edit'],
    ];

    private const REMEMBER_DAYS = 30;

    private static function cols(): string
    {
        return implode(', ', array_column(self::PERMS, 0));
    }

    /** Valida usuario y clave; devuelve la fila activa o null. */
    public static function authenticate(PDO $db, string $username, string $password): ?array
    {
        $s = $db->prepare('SELECT id, name, username, password_hash, is_active, auth_version FROM users WHERE username = ?');
        $s->execute([strtolower(trim($username))]);
        $u = $s->fetch(PDO::FETCH_ASSOC);
        if (!$u || !(int) $u['is_active'] || !password_verify($password, $u['password_hash'])) return null;
        $db->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$u['id']]);
        return $u;
    }

    /** Sesión vigente: cuenta activa y sin cambio de clave desde que entró. */
    public static function session(PDO $db, int $id, int $version): ?array
    {
        $s = $db->prepare('SELECT id, name, username, max_disc, ' . self::cols() . ' FROM users WHERE id = ? AND is_active = 1 AND auth_version = ?');
        $s->execute([$id, $version]);
        $u = $s->fetch(PDO::FETCH_ASSOC);
        if (!$u) return null;
        $out = ['id' => (int) $u['id'], 'name' => $u['name'] !== '' ? $u['name'] : $u['username'], 'role' => 'basico', 'max_disc' => (int) $u['max_disc']];
        foreach (self::PERMS as $k => [$col]) $out[$k] = (bool) $u[$col];
        return $out;
    }

    public static function all(PDO $db): array
    {
        return $db->query('SELECT id, username, name, is_active, max_disc, last_login_at, ' . self::cols() . ' FROM users ORDER BY is_active DESC, username')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param string[] $perms claves de PERMS concedidas */
    public static function create(PDO $db, string $username, string $name, string $password, array $perms = ['edit']): int
    {
        $username = strtolower(trim($username));
        if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) throw new InvalidArgumentException('Usuario: 3 a 40 letras minúsculas, números, punto, guion o guion bajo.');
        if (defined('ADMIN_USER') && strtolower((string) ADMIN_USER) === $username) throw new InvalidArgumentException('Ese usuario está reservado.');
        self::checkPassword($password);
        $vals = array_map(fn($k) => (int) in_array($k, $perms, true), array_keys(self::PERMS));
        try {
            $db->prepare("INSERT INTO users (username, name, password_hash, role, " . self::cols() . ") VALUES (?, ?, ?, 'basico'" . str_repeat(', ?', count($vals)) . ')')
                ->execute([$username, mb_substr(trim($name), 0, 120), password_hash($password, PASSWORD_DEFAULT), ...$vals]);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) throw new InvalidArgumentException('Ese usuario ya existe.');
            throw $e;
        }
        return (int) $db->lastInsertId();
    }

    /** Desactivar o cambiar la clave cierra las sesiones y los equipos recordados de esa cuenta (auth_version). */
    public static function update(PDO $db, int $id, ?bool $active, ?string $password): void
    {
        if ($active !== null) $db->prepare('UPDATE users SET is_active = ?, auth_version = auth_version + 1 WHERE id = ?')->execute([$active ? 1 : 0, $id]);
        if ($password !== null) {
            self::checkPassword($password);
            $db->prepare('UPDATE users SET password_hash = ?, auth_version = auth_version + 1 WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
        }
        $db->prepare('DELETE FROM user_devices WHERE user_id = ?')->execute([$id]);
    }

    /** Permisos y (si se manda) descuento máximo; valen desde la siguiente petición. @param string[] $perms claves concedidas */
    public static function permissions(PDO $db, int $id, array $perms, ?int $maxDisc = null): void
    {
        if ($maxDisc !== null && ($maxDisc < 0 || $maxDisc > 100)) throw new InvalidArgumentException('El descuento máximo va de 0 a 100 %.');
        $set = implode(', ', array_map(fn($p) => $p[0] . ' = ?', self::PERMS));
        $db->prepare("UPDATE users SET $set, max_disc = COALESCE(?, max_disc) WHERE id = ?")
            ->execute([...array_map(fn($k) => (int) in_array($k, $perms, true), array_keys(self::PERMS)), $maxDisc, $id]);
    }

    // ── «Recordar en este equipo»: cookie con un token al azar; en la base solo queda su huella ──

    /** Crea el token de este equipo. @return array{0:string,1:int} token y vencimiento */
    public static function remember(PDO $db, int $id, int $version): array
    {
        $token = bin2hex(random_bytes(32));
        $db->exec('DELETE FROM user_devices WHERE expires_at < NOW()');
        $db->prepare('INSERT INTO user_devices (token_hash, user_id, auth_version, expires_at) VALUES (?, ?, ?, NOW() + INTERVAL ' . self::REMEMBER_DAYS . ' DAY)')
            ->execute([hash('sha256', $token), $id, $version]);
        return [$token, time() + self::REMEMBER_DAYS * 86400];
    }

    /** Cuenta activa dueña de ese token, o null (vencido, revocado, clave cambiada o cuenta desactivada). */
    public static function byDevice(PDO $db, string $token): ?array
    {
        $s = $db->prepare('SELECT u.id, u.auth_version FROM user_devices d JOIN users u ON u.id = d.user_id AND u.auth_version = d.auth_version
            WHERE d.token_hash = ? AND d.expires_at > NOW() AND u.is_active = 1');
        $s->execute([hash('sha256', $token)]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function forget(PDO $db, string $token): void
    {
        $db->prepare('DELETE FROM user_devices WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    }

    private static function checkPassword(string $p): void
    {
        if (mb_strlen($p) < 8) throw new InvalidArgumentException('La clave debe tener al menos 8 caracteres.');
    }
}
