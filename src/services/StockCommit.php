<?php
/**
 * Stock comprometido (etapa 4). Un pedido «Facturado» descuenta sus unidades del disponible sin tocar el stock SYS:
 * disponible = SYS − products.committed. Se reintegra al devolver, cancelar o eliminar el pedido, y se libera cuando una
 * carga SYS posterior ya refleja la factura (releaseForImport). Todo en stock_commits (historial) y products.committed (suma activa).
 */
final class StockCommit
{
    /** Pone al día los compromisos de un pedido según su etapa actual. No lanza: nunca debe frenar el flujo de pedidos. */
    public static function sync(PDO $db, int $orderId): void
    {
        try {
            $s = $db->prepare('SELECT stage, warehouse_order_id FROM orders WHERE id = ?');
            $s->execute([$orderId]);
            $o = $s->fetch(PDO::FETCH_ASSOC);
            if (!$o) return;
            $c = $db->prepare("SELECT COUNT(*) FROM stock_commits WHERE order_id = ? AND status = 'activo'");
            $c->execute([$orderId]);
            $active = (int) $c->fetchColumn();
            if ($o['stage'] === 'facturado') {
                if ($active > 0) return;
                $lines = self::lines($db, (int) $o['warehouse_order_id']);
                if (!$lines) return;
                $db->beginTransaction();
                $ins = $db->prepare("INSERT INTO stock_commits (order_id, sku, qty, status, created_at) VALUES (?, ?, ?, 'activo', UTC_TIMESTAMP())");
                foreach ($lines as $sku => $qty) $ins->execute([$orderId, $sku, $qty]);
                self::recompute($db, array_keys($lines));
                $db->commit();
            } elseif ($active > 0) {
                self::release($db, "WHERE order_id = ? AND status = 'activo'", [$orderId], 'pedido ' . $o['stage']);
            }
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if (class_exists('ErrorLog')) ErrorLog::record('php', 'stock_commit', $e->getMessage(), __FILE__, __LINE__);
        }
    }

    /** Una carga SYS ya incluye lo facturado antes de subirla: libera los compromisos creados hasta ese momento. */
    public static function releaseForImport(PDO $db, string $importAtUtc): int
    {
        return self::release($db, "WHERE status = 'activo' AND created_at <= ?", [$importAtUtc], 'carga SYS');
    }

    /** @return array<string,int> unidades finales por código (cantidad 0 no cuenta) */
    public static function lines(PDO $db, int $whId): array
    {
        if ($whId <= 0) return [];
        $s = $db->prepare('SELECT lines_json, order_json FROM warehouse_orders WHERE id = ?');
        $s->execute([$whId]);
        $w = $s->fetch(PDO::FETCH_ASSOC);
        if (!$w) return [];
        $out = [];
        $lines = $w['lines_json'] ? (json_decode($w['lines_json'], true) ?: []) : [];
        if ($lines) {
            foreach ($lines as $l) self::add($out, (string) ($l['code'] ?? ''), (int) ($l['qty'] ?? 0));
        } else {
            $order = json_decode((string) $w['order_json'], true) ?: [];
            foreach (($order['items'] ?? []) as $it) self::add($out, (string) ($it['code'] ?? ''), isset($it['qty']) ? (int) $it['qty'] : 1);
        }
        return $out;
    }

    private static function add(array &$out, string $code, int $qty): void
    {
        $code = trim($code);
        if ($code !== '' && $qty > 0 && mb_strlen($code) <= 100) $out[$code] = ($out[$code] ?? 0) + $qty;
    }

    private static function release(PDO $db, string $where, array $args, string $reason): int
    {
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $q = $db->prepare("SELECT DISTINCT sku FROM stock_commits $where");
            $q->execute($args);
            $skus = $q->fetchAll(PDO::FETCH_COLUMN);
            $u = $db->prepare("UPDATE stock_commits SET status = 'liberado', reason = ?, released_at = UTC_TIMESTAMP() $where");
            $u->execute(array_merge([mb_substr($reason, 0, 60)], $args));
            $n = $u->rowCount();
            self::recompute($db, $skus);
            if ($own) $db->commit();
            return $n;
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    private static function recompute(PDO $db, array $skus): void
    {
        foreach (array_chunk($skus, 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $db->prepare("UPDATE products p SET p.committed = COALESCE((SELECT SUM(c.qty) FROM stock_commits c WHERE c.sku = p.sku AND c.status = 'activo'), 0) WHERE p.sku IN ($in)")
                ->execute($chunk);
        }
    }
}
