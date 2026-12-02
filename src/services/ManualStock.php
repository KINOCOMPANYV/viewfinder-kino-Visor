<?php
/**
 * Ajuste manual de existencias (Admin → Inventario). Escribe products.sys_stock (la columna que leen stockSql(), Vender y la tienda)
 * y deja cada cambio en inventory_adjustments. La próxima carga SYS vuelve a sobrescribir ese valor.
 */
final class ManualStock
{
    public const MAX_BATCH = 2000;
    public const LIMIT = 1000000;

    public static function ready(PDO $db): bool
    {
        try { $db->query('SELECT 1 FROM inventory_adjustments LIMIT 1'); return true; }
        catch (PDOException $e) { return false; }
    }

    /** Nuevo valor según el modo: poner / sumar / restar. Nunca baja de 0. */
    public static function compute(?int $old, string $mode, int $qty): int
    {
        $base = (int) ($old ?? 0);
        $new = match ($mode) { 'sumar' => $base + $qty, 'restar' => $base - $qty, default => $qty };
        return max(0, min(self::LIMIT, $new));
    }

    /**
     * @param array<int,array{id:int,sku:string,old:?int}> $rows
     * @return int productos cambiados
     */
    public static function apply(PDO $db, array $rows, string $mode, int $qty, ?array $user, string $note = ''): int
    {
        $key = substr(bin2hex(random_bytes(6)), 0, 12);
        $who = (string) ($user['name'] ?? $user['username'] ?? (defined('ADMIN_USER') ? ADMIN_USER : ''));
        $uid = isset($user['id']) ? (int) $user['id'] : null;
        $changed = 0;
        $db->beginTransaction();
        try {
            $upd = $db->prepare('UPDATE products SET sys_stock = ? WHERE id = ?');
            $log = $db->prepare('INSERT INTO inventory_adjustments (product_id, sku, old_stock, new_stock, mode, batch_key, user_id, user_name, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())');
            foreach ($rows as $r) {
                $new = self::compute($r['old'], $mode, $qty);
                if ($r['old'] !== null && $new === $r['old']) continue;
                $upd->execute([$new, $r['id']]);
                $log->execute([$r['id'], $r['sku'], $r['old'], $new, $mode, $key, $uid, mb_substr($who, 0, 120), mb_substr($note, 0, 200)]);
                $changed++;
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $changed;
    }
}
