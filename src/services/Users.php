<?php
/**
 * Cuentas de vendedor (tabla users, mismo esquema que v2). Dos niveles, como en v2: «basico» (vender, pedidos, clientes)
 * y Admin. En main el Admin es la cuenta de las variables de entorno; aquí solo se crean cuentas «basico».
 */
class Users
{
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
        $s = $db->prepare('SELECT id, name, username, can_edit, can_cancel, can_invoice, can_others, max_disc FROM users WHERE id = ? AND is_active = 1 AND auth_version = ?');
        $s->execute([$id, $version]);
        $u = $s->fetch(PDO::FETCH_ASSOC);
        return $u ? ['id' => (int) $u['id'], 'name' => $u['name'] !== '' ? $u['name'] : $u['username'], 'role' => 'basico',
            'edit' => (bool) $u['can_edit'], 'cancel' => (bool) $u['can_cancel'], 'invoice' => (bool) $u['can_invoice'], 'others' => (bool) $u['can_others'], 'max_disc' => (int) $u['max_disc']] : null;
    }

    public static function all(PDO $db): array
    {
        return $db->query('SELECT id, username, name, is_active, can_edit, can_cancel, can_invoice, can_others, max_disc, last_login_at FROM users ORDER BY is_active DESC, username')->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function create(PDO $db, string $username, string $name, string $password): void
    {
        $username = strtolower(trim($username));
        if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) throw new InvalidArgumentException('Usuario: 3 a 40 letras minúsculas, números, punto, guion o guion bajo.');
        if (defined('ADMIN_USER') && strtolower((string) ADMIN_USER) === $username) throw new InvalidArgumentException('Ese usuario está reservado.');
        self::checkPassword($password);
        try {
            $db->prepare("INSERT INTO users (username, name, password_hash, role) VALUES (?, ?, ?, 'basico')")
                ->execute([$username, mb_substr(trim($name), 0, 120), password_hash($password, PASSWORD_DEFAULT)]);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) throw new InvalidArgumentException('Ese usuario ya existe.');
            throw $e;
        }
    }

    /** Desactivar o cambiar la clave cierra las sesiones abiertas de esa cuenta (auth_version). */
    public static function update(PDO $db, int $id, ?bool $active, ?string $password): void
    {
        if ($active !== null) $db->prepare('UPDATE users SET is_active = ?, auth_version = auth_version + 1 WHERE id = ?')->execute([$active ? 1 : 0, $id]);
        if ($password !== null) {
            self::checkPassword($password);
            $db->prepare('UPDATE users SET password_hash = ?, auth_version = auth_version + 1 WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
        }
    }

    /** Permisos y descuento máximo; valen desde la siguiente petición (se leen en cada una). */
    public static function permissions(PDO $db, int $id, bool $edit, bool $cancel, bool $invoice, bool $others, int $maxDisc): void
    {
        if ($maxDisc < 0 || $maxDisc > 100) throw new InvalidArgumentException('El descuento máximo va de 0 a 100 %.');
        $db->prepare('UPDATE users SET can_edit = ?, can_cancel = ?, can_invoice = ?, can_others = ?, max_disc = ? WHERE id = ?')
            ->execute([(int) $edit, (int) $cancel, (int) $invoice, (int) $others, $maxDisc, $id]);
    }

    private static function checkPassword(string $p): void
    {
        if (mb_strlen($p) < 8) throw new InvalidArgumentException('La clave debe tener al menos 8 caracteres.');
    }
}
