<?php
/**
 * Stock comprometido (etapa 4). Un pedido «Facturado» descuenta sus unidades del disponible sin tocar el stock Master:
 * disponible = Master − products.committed. Se reintegra al devolver, cancelar o eliminar el pedido, y se libera cuando una
 * carga SYS posterior ya refleja la factura (releaseForImport). Todo en stock_commits (historial) y products.committed (suma activa).
 */
final class StockCommit
{
    /** Pone al día los compromisos de un pedido según su etapa actual. No lanza: nunca debe frenar el flujo de pedidos. */
    public static function sync(PDO $db, int $orderId): void
    {
        $own = !$db->inTransaction();
        try {
            if ($own) $db->beginTransaction();
            $s = $db->prepare('SELECT stage, warehouse_order_id FROM orders WHERE id = ? FOR UPDATE');
            $s->execute([$orderId]);
            $o = $s->fetch(PDO::FETCH_ASSOC);
            if (!$o) { if ($own) $db->rollBack(); return; }
            $c = $db->prepare("SELECT COUNT(*) FROM stock_commits WHERE order_id = ? AND status = 'activo'");
            $c->execute([$orderId]);
            $active = (int) $c->fetchColumn();
            if ($o['stage'] === 'facturado') {
                if ($active > 0) { if ($own) $db->commit(); return; }
                // Un reintento de la misma factura ya absorbida en Master no reserva otra vez.
                $past = $db->prepare("SELECT 1 FROM stock_commits c JOIN orders o ON o.id = c.order_id
                    WHERE c.order_id = ? AND c.reason = 'carga SYS' AND c.created_at >= o.stage_at LIMIT 1");
                $past->execute([$orderId]);
                if ($past->fetchColumn()) { if ($own) $db->commit(); return; }
                $lines = self::lines($db, (int) $o['warehouse_order_id']);
                if (!$lines) { if ($own) $db->commit(); return; }
                $ins = $db->prepare("INSERT INTO stock_commits (order_id, sku, qty, status, created_at) VALUES (?, ?, ?, 'activo', UTC_TIMESTAMP())");
                foreach ($lines as $sku => $qty) $ins->execute([$orderId, $sku, $qty]);
                self::recompute($db, array_keys($lines));
            } elseif ($active > 0) {
                self::release($db, "WHERE order_id = ? AND status = 'activo'", [$orderId], 'pedido ' . $o['stage']);
            }
            if ($own) $db->commit();
        } catch (\Throwable $e) {
            if (!$own) throw $e;
            if ($db->inTransaction()) $db->rollBack();
            if (class_exists('ErrorLog')) ErrorLog::record('php', 'stock_commit', $e->getMessage(), __FILE__, __LINE__);
        }
    }

    /** Solo referencias confirmadas en Master. No tocar pedidos posteriores al inicio de la carga. */
    public static function releaseForImport(PDO $db, string $importAtUtc, array $skus): int
    {
        $count = 0;
        foreach (array_chunk($skus, 500) as $batch) {
            $in = implode(',', array_fill(0, count($batch), '?'));
            $count += self::release($db, "WHERE status = 'activo' AND created_at < ? AND sku IN ($in)",
                array_merge([$importAtUtc], $batch), 'carga SYS');
        }
        return $count;
    }

    /**
     * Antes de aplicar una carga SYS: por cada código con compromisos activos, existencias SYS actuales, unidades comprometidas y pedidos.
     * @return array<string,array{sku:string,name:string,antes:?int,comprometido:int,pedidos:string}>
     */
    public static function snapshot(PDO $db, string $importAtUtc): array
    {
        $q = $db->prepare("SELECT c.sku, SUM(c.qty) AS q, GROUP_CONCAT(DISTINCT o.number) AS pedidos
            FROM stock_commits c LEFT JOIN orders o ON o.id = c.order_id WHERE c.status = 'activo' AND c.created_at < ? GROUP BY c.sku ORDER BY c.sku LIMIT 2000");
        $q->execute([$importAtUtc]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['sku']] = ['sku' => $r['sku'], 'name' => '', 'antes' => null, 'comprometido' => (int) $r['q'], 'pedidos' => mb_substr((string) $r['pedidos'], 0, 200)];
        foreach (array_chunk(array_keys($out), 200) as $chunk) {
            $p = $db->prepare('SELECT sku, name, stock FROM products WHERE in_sheet = 1 AND sku IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $p->execute($chunk);
            foreach ($p->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[$r['sku']]['name'] = mb_substr((string) $r['name'], 0, 80);
                $out[$r['sku']]['antes'] = $r['stock'] === null ? null : (int) $r['stock'];
            }
        }
        return $out;
    }

    /**
     * Cuadre tras la carga: cuánto bajó SYS frente a lo comprometido. diferencia = (SYS antes − SYS nuevo) − comprometido:
     * 0 = SYS descontó justo lo facturado; > 0 = SYS bajó de más (otras ventas); < 0 = SYS bajó menos (quizá falta facturar allá).
     * @return list<array<string,mixed>>
     */
    public static function reconcile(PDO $db, array $snapshot): array
    {
        $rows = [];
        foreach (array_chunk(array_keys($snapshot), 200) as $chunk) {
            $p = $db->prepare('SELECT sku, stock FROM products WHERE in_sheet = 1 AND sku IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $p->execute($chunk);
            foreach ($p->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $s = $snapshot[$r['sku']];
                $new = $r['stock'] === null ? null : (int) $r['stock'];
                $drop = ($s['antes'] !== null && $new !== null) ? $s['antes'] - $new : null;
                $rows[] = ['codigo' => $s['sku'], 'nombre' => $s['name'], 'sys_antes' => $s['antes'], 'sys_nuevo' => $new, 'comprometido' => $s['comprometido'],
                    'baja_sys' => $drop, 'diferencia' => $drop === null ? null : $drop - $s['comprometido'], 'pedidos' => $s['pedidos']];
            }
        }
        usort($rows, fn($a, $b) => abs((int) ($b['diferencia'] ?? 0)) <=> abs((int) ($a['diferencia'] ?? 0)));
        return $rows;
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
            $db->prepare("UPDATE products SET committed = COALESCE((SELECT SUM(c.qty) FROM stock_commits c WHERE c.sku = products.sku AND c.status = 'activo'), 0) WHERE products.sku IN ($in)")
                ->execute($chunk);
        }
    }
}
