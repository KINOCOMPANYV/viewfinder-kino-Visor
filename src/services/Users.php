<?php
/**
 * Cuentas de empleados (tabla users, mismo esquema que v2). El Admin es la cuenta de las variables de entorno; aquí solo se crean
 * cuentas «basico», y lo que puede cada una son interruptores (PERMS) que se leen en cada petición.
 */
class Users
{
    /** Clave del permiso => [columna, título, explicación]. Única lista: sesión, pantalla Usuarios y guardado salen de aquí. */
    public const PERMS = [
        'admin' => ['can_admin', 'Administrador', 'Todo lo de esta lista y descuento hasta 100 %. Precios, usuarios, Shopify, sincronizar y respaldos siguen siendo de la cuenta principal.'],
        'mobile' => ['can_mobile', 'Usar en celular personal', 'Apagado: solo entra en los equipos autorizados (abajo).'],
        'see' => ['can_see_others', 'Ver pedidos de otros', 'Apagado: en Vender y Clientes solo ve los suyos.'],
        'others' => ['can_others', 'Cambiar pedidos de otros', 'Editar, cancelar o despachar pedidos de otra persona.'],
        'discount' => ['can_discount', 'Dar descuentos', 'Hasta el porcentaje máximo.'],
        'edit' => ['can_edit', 'Vender y alistar', 'Crea pedidos en Vender y alista en Pedidos bodega.'],
        'invoice' => ['can_invoice', 'Facturar y cartera (crédito)', 'Marca pedidos facturados y anota lo que deben los clientes.'],
        'cancel' => ['can_cancel', 'Cancelar o borrar pedidos', ''],
        'products' => ['can_products', 'Productos', 'Activar o desactivar productos. El precio solo lo cambia la cuenta principal.'],
        'inventory' => ['can_inventory', 'Stock', 'Editar el stock en Productos y en la ficha (se guarda en la Hoja master), subir SYS, conteos y ubicaciones.'],
    ];

    /** Secciones de la pantalla Usuarios (como KYTE, pero agrupado). */
    public const GROUPS = [
        'Acceso' => ['admin', 'mobile'],
        'Ventas' => ['edit', 'discount', 'see', 'others'],
        'Pedidos' => ['invoice', 'cancel'],
        'Productos e inventario' => ['products', 'inventory'],
    ];

    /** Básicos: encendidos al crear una cuenta. Los perfiles no tocan celular ni ver pedidos de otros. */
    public const DEFAULT_ON = ['mobile', 'see', 'edit', 'discount'];
    public const KEEP = ['mobile', 'see'];

    /** Perfiles para marcar los interruptores de una vez al crear la cuenta; después se cambia lo que se quiera. */
    public const PROFILES = [
        'Vendedor' => ['edit', 'discount'],
        'Facturación' => ['invoice'],
        'Facturación e inventario' => ['invoice', 'inventory'],
        'Gestor de bodega' => ['edit', 'cancel', 'others'],
        'Alistador' => ['edit'],
    ];

    public const REMEMBER_DAYS = 180; // se renueva cada vez que recupera la sesión (restoreStaffSession)

    private static function cols(): string
    {
        return implode(', ', array_column(self::PERMS, 0));
    }

    /** Valida usuario y clave; devuelve la fila activa o null. */
    public static function authenticate(PDO $db, string $username, string $password): ?array
    {
        $s = $db->prepare('SELECT id, name, username, password_hash, is_active, auth_version, can_mobile, can_admin FROM users WHERE username = ?');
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
        if ($out['admin']) { // «Administrador»: todo lo de la lista, nunca la cuenta principal
            foreach (self::PERMS as $k => $p) $out[$k] = true;
            $out['max_disc'] = 100;
        }
        if ($out['others']) $out['see'] = true;
        if (!$out['discount']) $out['max_disc'] = 0;
        return $out;
    }

    public static function all(PDO $db): array
    {
        return $db->query('SELECT id, username, name, is_active, max_disc, last_login_at, ' . self::cols() . ' FROM users ORDER BY is_active DESC, username')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param string[] $perms claves de PERMS concedidas */
    public static function create(PDO $db, string $username, string $name, string $password, array $perms = self::DEFAULT_ON): int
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

    /** Alarga el equipo recordado otros REMEMBER_DAYS (quien usa la app seguido no vuelve a entrar). */
    public static function renew(PDO $db, string $token): int
    {
        $db->prepare('UPDATE user_devices SET expires_at = NOW() + INTERVAL ' . self::REMEMBER_DAYS . ' DAY WHERE token_hash = ?')
            ->execute([hash('sha256', $token)]);
        return time() + self::REMEMBER_DAYS * 86400;
    }

    public static function forget(PDO $db, string $token): void
    {
        $db->prepare('DELETE FROM user_devices WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    }

    // ── Equipos autorizados (para quien no tiene «uso en celular personal»): cookie `kino_equipo`, en la base solo su huella ──

    public const DEVICE_COOKIE = 'kino_equipo';

    /** Autoriza el equipo desde el que entra el admin. @return string token para la cookie */
    public static function trustDevice(PDO $db, string $label, string $by): string
    {
        $token = bin2hex(random_bytes(32));
        $db->prepare('INSERT INTO trusted_devices (token_hash, label, created_by) VALUES (?, ?, ?)')
            ->execute([hash('sha256', $token), mb_substr(trim($label), 0, 80) ?: 'Equipo', mb_substr($by, 0, 120)]);
        return $token;
    }

    /** ¿El token de este equipo está autorizado? */
    public static function deviceTrusted(PDO $db, string $token): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return false;
        $s = $db->prepare('UPDATE trusted_devices SET last_used_at = NOW() WHERE token_hash = ?');
        $s->execute([hash('sha256', $token)]);
        if ($s->rowCount()) return true;
        $s = $db->prepare('SELECT 1 FROM trusted_devices WHERE token_hash = ?'); // rowCount 0 si last_used_at no cambió en el mismo segundo
        $s->execute([hash('sha256', $token)]);
        return (bool) $s->fetchColumn();
    }

    public static function devices(PDO $db): array
    {
        return $db->query('SELECT id, token_hash, label, created_by, created_at, last_used_at FROM trusted_devices ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function untrustDevice(PDO $db, int $id): void
    {
        $db->prepare('DELETE FROM trusted_devices WHERE id = ?')->execute([$id]);
    }

    private static function checkPassword(string $p): void
    {
        if (mb_strlen($p) < 8) throw new InvalidArgumentException('La clave debe tener al menos 8 caracteres.');
    }
}
