<?php
/**
 * Revisión del sistema dos veces al día (decisión del dueño 2026-12-30): a las horas de REVISION_HORAS
 * (hora Colombia, por defecto «7,14») hace una sincronización completa (hoja + portadas) y revisa:
 * conexión a Drive, último éxito/error de cada sync, errores nuevos del registro y productos públicos.
 * Solo informa: no cambia datos fuera de lo que ya hace la sync normal. El informe queda en `system_reviews`
 * (migración 053, se guardan las últimas 60) y se ve en Admin → 🧾 Registro. Lo corre `php scripts/cli_sync.php revision`.
 */
class SystemReview
{
    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('America/Bogota'));
    }

    /** Horas del día (0-23, Colombia) en que toca la revisión. */
    public static function hours(): array
    {
        $h = array_map('intval', array_filter(array_map('trim', explode(',', env('REVISION_HORAS', '7,14'))), 'is_numeric'));
        return array_values(array_unique(array_filter($h, fn($x) => $x >= 0 && $x <= 23)));
    }

    /** Franja pendiente («2026-12-30 14») o null si ahora no toca o ya se hizo. */
    public static function dueSlot(PDO $db): ?string
    {
        $now = self::now();
        $due = array_filter(self::hours(), fn($h) => $h <= (int) $now->format('G'));
        if (!$due) return null;
        $slot = $now->format('Y-m-d') . ' ' . max($due);
        try {
            $st = $db->prepare('SELECT 1 FROM system_reviews WHERE slot = ? LIMIT 1');
            $st->execute([$slot]);
            return $st->fetchColumn() ? null : $slot;
        } catch (\Throwable $e) {
            return null; // migración 053 pendiente
        }
    }

    /** Última revisión guardada (informe + fecha en `_created`), o null. */
    public static function latest(PDO $db): ?array
    {
        try {
            $row = $db->query('SELECT report, created_at FROM system_reviews ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return null;
        }
        if (!$row) return null;
        return (json_decode($row['report'], true) ?: []) + ['_created' => $row['created_at']];
    }

    /** Revisa el estado (después de la sync) y devuelve el informe; «problemas» = lo que necesita atención. */
    public static function check(PDO $db, array $syncRun, string $since): array
    {
        $problems = [];
        $status = [];
        try {
            foreach ($db->query('SELECT name, last_ok_at, last_error_at, last_error, (last_ok_at < NOW() - INTERVAL 3 HOUR) AS viejo FROM sync_status') as $r) $status[$r['name']] = $r;
        } catch (\Throwable $e) { /* migración 025 pendiente */ }
        foreach (['hoja' => 'Hoja master', 'drive' => 'Drive (portadas)'] as $k => $label) {
            $s = $status[$k] ?? null;
            if (!$s || !$s['last_ok_at']) { $problems[] = "{$label}: nunca ha sincronizado bien."; continue; }
            if ($s['last_error_at'] && $s['last_error_at'] > $s['last_ok_at']) {
                $problems[] = "{$label}: el último intento falló (" . mb_substr((string) $s['last_error'], 0, 160) . ').';
            }
            if ((int) $s['viejo']) { // la hora se compara en MySQL (PHP y MySQL pueden tener zonas distintas)
                $problems[] = "{$label}: sin sincronizar bien desde {$s['last_ok_at']}.";
            }
        }
        foreach ($syncRun as $step => $ok) {
            if (!$ok) $problems[] = "La sincronización «{$step}» de esta revisión no terminó bien.";
        }

        require_once __DIR__ . '/GoogleDriveService.php';
        $driveOk = false;
        try { $driveOk = !empty((new GoogleDriveService())->getValidToken($db)); } catch (\Throwable $e) {}
        if (!$driveOk) $problems[] = 'Drive desconectado: reconectar en Admin → Media.';

        // Errores del registro desde la revisión anterior (agrupados: el mismo error cuenta veces)
        $errors = [];
        $errTotal = 0;
        try {
            $st = $db->prepare("SELECT source, level, message, file, line, count, last_seen FROM app_errors
                WHERE last_seen > ? ORDER BY (level IN ('fatal','parse')) DESC, count DESC LIMIT 5");
            $st->execute([$since]);
            $errors = $st->fetchAll(PDO::FETCH_ASSOC);
            $st = $db->prepare('SELECT COUNT(*) FROM app_errors WHERE last_seen > ?');
            $st->execute([$since]);
            $errTotal = (int) $st->fetchColumn();
        } catch (\Throwable $e) {}
        $fatal = count(array_filter($errors, fn($r) => in_array($r['level'], ['fatal', 'parse'], true)));
        if ($fatal) $problems[] = "{$fatal} error(es) grave(s) de PHP desde la revisión anterior (ver Admin → 🧾 Registro).";

        $products = ['total' => 0, 'publicos' => 0];
        try {
            $products = $db->query("SELECT COUNT(*) AS total, COALESCE(SUM(archived = 0 AND cover_image_url > ''), 0) AS publicos FROM products")
                ->fetch(PDO::FETCH_ASSOC) ?: $products;
            $products = array_map('intval', $products);
        } catch (\Throwable $e) { $problems[] = 'No se pudo leer la tabla de productos.'; }
        $prev = self::latest($db) ?: [];
        $prevPub = (int) ($prev['productos']['publicos'] ?? 0);
        if ($prevPub > 100 && $products['publicos'] < $prevPub * 0.9) {
            $problems[] = "Productos públicos bajaron de {$prevPub} a {$products['publicos']} (más del 10 %).";
        }

        return [
            'at' => self::now()->format('Y-m-d H:i'),
            'desde' => $since,
            'ok' => !$problems,
            'problemas' => $problems,
            'sync' => $syncRun,
            'drive_conectado' => $driveOk,
            'errores_nuevos' => $errTotal,
            'errores_top' => array_map(fn($r) => [
                'nivel' => $r['source'] . ' ' . $r['level'],
                'mensaje' => mb_substr((string) $r['message'], 0, 200),
                'donde' => basename((string) $r['file']) . ($r['line'] ? ':' . $r['line'] : ''),
                'veces' => (int) $r['count'],
            ], $errors),
            'productos' => $products,
        ];
    }

    public static function save(PDO $db, string $slot, array $report): void
    {
        $db->prepare('INSERT INTO system_reviews (slot, ok, report) VALUES (?, ?, ?)')
            ->execute([$slot, $report['ok'] ? 1 : 0, json_encode($report, JSON_UNESCAPED_UNICODE)]);
        $db->exec('DELETE FROM system_reviews WHERE id <= (SELECT id FROM (SELECT id FROM system_reviews ORDER BY id DESC LIMIT 1 OFFSET 60) t)');
        recordSyncStatus($db, 'revision', $report['ok'], $report['ok'] ? 'Todo bien' : implode(' | ', $report['problemas']));
    }

    /** Resumen sin textos de error (para /api/estado-sistema, que no pide sesión). */
    public static function publicSummary(PDO $db): array
    {
        $r = self::latest($db) ?: [];
        return [
            'revision' => $r['at'] ?? null,
            'ok' => $r['ok'] ?? null,
            'problemas' => count($r['problemas'] ?? []),
            'errores_nuevos' => $r['errores_nuevos'] ?? null,
            'drive_conectado' => $r['drive_conectado'] ?? null,
            'productos_publicos' => $r['productos']['publicos'] ?? null,
            'horas' => self::hours(),
        ];
    }
}
