<?php
/**
 * Agotados → KINO CATÁLOGO CONTROL (robot de Google Fotos). Plan: docs/PLAN_AGOTADOS.md.
 * Todas las pantallas solo ANOTAN (queue) en la tabla `agotados`; flush() las envía a `POST {AGOTADOS_API_URL}/api/agotados/`
 * (Bearer AGOTADOS_API_TOKEN = KINO_API_TOKEN del panel) en lotes de 500. Si el panel no responde queda «pendiente» y se
 * reintenta en el sync (`cli_sync.php agotados`), hasta 8 intentos. Sin las dos variables, solo se anota.
 * Un código pendiente que se anota otra vez con la acción contraria reemplaza al anterior (gana lo último).
 * Fase 4: antes de cada envío se relee la Hoja master (validate()); lo que no coincide queda «revisar» con el motivo y no se envía.
 */
final class Agotados
{
    public const MAX_BATCH = 500;
    public const MAX_ATTEMPTS = 8;

    public static function configured(): bool
    {
        return self::endpoint() !== '' && (string) env('AGOTADOS_API_TOKEN', '') !== '';
    }

    private static function endpoint(): string
    {
        $u = rtrim(trim((string) env('AGOTADOS_API_URL', '')), '/');
        return preg_match('#^https?://[^\s/]+#i', $u) ? $u . '/api/agotados/' : '';
    }

    /** Normaliza una lista de códigos (texto o arreglo): sin vacíos ni repetidos, máx. 100 caracteres. */
    public static function parseCodes($in): array
    {
        $parts = is_array($in) ? $in : preg_split('/[\s,;]+/u', (string) $in);
        $out = [];
        foreach ($parts as $p) {
            $c = trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', (string) $p));
            if ($c !== '' && mb_strlen($c) <= 100) $out[mb_strtoupper($c)] = $c;
        }
        return array_values($out);
    }

    /** Anota códigos como 'agotado' o 'disponible'. Devuelve cuántos quedaron pendientes. */
    public static function queue(PDO $db, array $codes, string $action, string $source, string $who = '', string $ref = '', ?array &$ids = null): int
    {
        $ids = [];
        if (!in_array($action, ['agotado', 'disponible'], true)) return 0;
        $n = 0;
        $del = $db->prepare("DELETE FROM agotados WHERE code = ? AND status = 'pendiente'");
        $ins = $db->prepare('INSERT INTO agotados (code, action, source, who, order_ref) VALUES (?,?,?,?,?)');
        $tx = !$db->inTransaction() && $db->beginTransaction(); // miles de códigos: una sola transacción es mucho más rápido
        try {
            foreach (self::parseCodes($codes) as $c) {
                $del->execute([$c]);
                $ins->execute([$c, $action, mb_substr($source, 0, 20), mb_substr($who, 0, 100), mb_substr($ref, 0, 80)]);
                $ids[] = (int) $db->lastInsertId();
                $n++;
            }
            if ($tx) $db->commit();
        } catch (\Throwable $e) {
            if ($tx && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
        return $n;
    }

    /**
     * Faltante físico que reporta el alistador: queda solo como reporte («revisar»). No toca el pedido, el stock ni Google Fotos.
     */
    public static function reportShortage(PDO $db, array $codes, string $who = '', string $ref = ''): int
    {
        $ins = $db->prepare("INSERT INTO agotados (code, action, source, who, order_ref, status, response) VALUES (?, 'faltante', 'alistador', ?, ?, 'revisar', 'Faltante físico reportado: verificar en la Hoja master')");
        $n = 0;
        foreach (self::parseCodes($codes) as $c) {
            $ins->execute([$c, mb_substr($who, 0, 100), mb_substr($ref, 0, 80)]);
            $n++;
        }
        return $n;
    }

    /**
     * Envía lo pendiente. «enviado» = el panel recibió la solicitud; NO confirma que la foto ya se retiró o devolvió. Devuelve ['sent' => n, 'failed' => n, 'pending' => n, 'error' => '', 'not_found' => [...]].
     * $timeout = segundos de espera al panel (corto cuando lo pide una pantalla).
     */
    public static function flush(PDO $db, int $timeout = 8, ?array $ids = null): array
    {
        // $ids = solo esas filas (las de una solicitud); así su resultado no se mezcla con envíos anteriores
        $only = $ids === null ? '' : ' AND id IN (' . (implode(',', array_map('intval', $ids)) ?: '0') . ')';
        $left = fn() => (int) $db->query("SELECT COUNT(*) FROM agotados WHERE status = 'pendiente'$only")->fetchColumn();
        $res = ['sent' => 0, 'failed' => 0, 'pending' => 0, 'error' => '', 'not_found' => [], 'revisar' => [], 'confirmed' => []];
        $url = self::endpoint();
        $token = (string) env('AGOTADOS_API_TOKEN', '');
        $rows = $db->query("SELECT id, code, action FROM agotados WHERE status = 'pendiente'$only ORDER BY id LIMIT " . self::MAX_BATCH)->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return $res;
        // Volver a validar contra la Hoja master en vivo. Sin lectura válida no se envía nada (queda pendiente).
        try {
            $master = self::masterIndex($db); // se relee antes de cada lote
        } catch (\Throwable $e) {
            $res['pending'] = count($rows);
            $res['error'] = 'No se pudo releer la Hoja master (' . $e->getMessage() . '). No se envió nada; se reintenta solo.';
            return $res;
        }
        $all = $rows;
        [$rows, $skip] = self::validate($rows, $master);
        $res['confirmed'] = array_column($rows, 'code'); // la Hoja master respalda estos (no dice nada sobre Google Fotos)
        if ($skip) {
            $st = $db->prepare("UPDATE agotados SET status = 'revisar', response = ? WHERE id = ? AND status = 'pendiente'");
            $codes = array_column($all, 'code', 'id');
            foreach ($skip as $id => $why) {
                $st->execute([mb_substr('Revisar Hoja master: ' . $why, 0, 400), $id]);
                $res['revisar'][$codes[$id] ?? (string) $id] = $why;
            }
            $res['failed'] = count($skip);
        }
        if (!$rows) {
            $res['pending'] = $left();
            return $res;
        }
        if ($url === '' || $token === '') {
            $res['pending'] = count($rows); // Master ya validó; falta el panel
            $res['error'] = 'Falta conectar con Google Fotos (variables AGOTADOS_API_URL y AGOTADOS_API_TOKEN en Railway).';
            return $res;
        }
        $body = ['agotados' => [], 'disponibles' => []];
        foreach ($rows as $r) $body[$r['action'] === 'agotado' ? 'agotados' : 'disponibles'][] = $r['code'];
        $ids = array_column($rows, 'id');
        $in = implode(',', array_map('intval', $ids));

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => max(3, $timeout),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $raw = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
        $json = is_string($raw) ? json_decode($raw, true) : null;

        if ($http === 200 && is_array($json)) {
            $nf = array_map('strval', (array) ($json['no_encontrados'] ?? []));
            $summary = mb_substr('retiros ' . (int) ($json['retiros'] ?? 0) . ', restauraciones ' . (int) ($json['restauraciones'] ?? 0)
                . ($nf ? ', sin foto aún: ' . count($nf) : ''), 0, 400);
            $db->exec("UPDATE agotados SET status = 'enviado', sent_at = NOW(), attempts = attempts + 1, response = " . $db->quote($summary) . " WHERE id IN ($in)");
            if ($nf) {
                $st = $db->prepare("UPDATE agotados SET response = 'El panel no encontró su foto' WHERE id IN ($in) AND code = ?");
                foreach ($nf as $c) $st->execute([$c]);
            }
            $res['sent'] = count($ids);
            $res['not_found'] = $nf;
            return $res;
        }
        $msg = $http === 401 ? 'El panel rechazó la clave (revisa AGOTADOS_API_TOKEN).'
            : ($http === 400 && is_array($json) && !empty($json['error']) ? 'El panel dijo: ' . $json['error']
            : ($http ? "El panel respondió $http." : 'No se pudo conectar con el panel' . ($cerr ? " ($cerr)" : '') . '.'));
        $db->exec("UPDATE agotados SET attempts = attempts + 1, response = " . $db->quote(mb_substr($msg, 0, 400)) . " WHERE id IN ($in)");
        $db->exec("UPDATE agotados SET status = 'error' WHERE id IN ($in) AND attempts >= " . self::MAX_ATTEMPTS);
        $res['failed'] += count($ids);
        $res['pending'] = $left();
        $res['error'] = $msg;
        return $res;
    }

    /**
     * Resultado de cada código de UNA solicitud (las filas $ids que devolvió queue()), después de flush().
     * confirmed = la Hoja master lo respaldó; sent = el panel recibió esta solicitud (no confirma Google Fotos).
     * @return array<string, array{status: string, sent: bool, confirmed: bool, reason: string}>
     */
    public static function results(PDO $db, array $ids, array $flush): array
    {
        if (!$ids) return [];
        $checked = array_flip(array_map('mb_strtoupper', array_map('strval', $flush['confirmed'] ?? [])));
        $out = [];
        $q = $db->query('SELECT code, status, response FROM agotados WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $status = $r['status'];
            $out[$r['code']] = ['status' => $status, 'sent' => $status === 'enviado',
                'confirmed' => $status === 'enviado' || ($status !== 'revisar' && isset($checked[mb_strtoupper($r['code'])])),
                'reason' => $status === 'revisar' ? (string) preg_replace('/^Revisar Hoja master: /', '', $r['response']) : ''];
        }
        return $out;
    }

    /** Hoja master en vivo (API, render FORMULA) indexada por código exacto. Lanza excepción si no se puede leer. */
    public static function masterIndex(PDO $db): array
    {
        require_once __DIR__ . '/MasterCompare.php';
        return MasterCompare::sheetIndex(InventoryLoad::sheetMap(SheetWriter::read($db, 'FORMULA')['values']));
    }

    /**
     * Separa lo que se puede enviar de lo que no (sin E/S). Retirar exige STOCK ≤ 0 y devolver STOCK > 0 en la hoja,
     * con un solo renglón y dato legible. Cruce por código exacto (mayúsculas y espacios no cuentan; sin raíz ni familia).
     * @return array{0: array, 1: array<int, string>} [filas a enviar, [id => motivo]]
     */
    public static function validate(array $rows, array $master): array
    {
        require_once __DIR__ . '/MasterCompare.php';
        $ok = $skip = [];
        foreach ($rows as $r) {
            [$stock, $why] = MasterCompare::trusted($master, (string) $r['code']);
            if ($stock === null) { $skip[(int) $r['id']] = $why; continue; }
            if ($r['action'] === 'agotado' && $stock > 0) { $skip[(int) $r['id']] = "tiene STOCK {$stock}, no está agotado"; continue; }
            if ($r['action'] === 'disponible' && $stock <= 0) { $skip[(int) $r['id']] = "tiene STOCK {$stock}, sigue agotado"; continue; }
            $ok[] = $r;
        }
        return [$ok, $skip];
    }

    /**
     * Lo que el SISTEMA sabe que está agotado: productos con foto cuyo stock (solo Hoja master) es 0 o negativo.
     * Cada fila: sku, name, brand, stock, folder_id, state = nuevo | pendiente | enviado | error.
     * (Stock vacío = sin dato: no cuenta como agotado.)
     * @return array<int, array<string, mixed>>
     */
    public static function systemList(PDO $db): array
    {
        $rows = $db->query(
            "SELECT sku, name, brand, " . stockSql() . " AS stock,
                    (SELECT d.parent_id FROM drive_index d WHERE d.matched_sku = products.sku AND d.is_folder = 0 ORDER BY d.is_hidden LIMIT 1) AS folder_id
             FROM products
             WHERE cover_image_url > '' AND (" . stockSql() . ") IS NOT NULL AND (" . stockSql() . ") <= 0
             ORDER BY sku"
        )->fetchAll(PDO::FETCH_ASSOC);
        $last = self::lastStates($db);
        foreach ($rows as &$r) {
            $l = $last[mb_strtoupper($r['sku'])] ?? null;
            // una fila «revisar» nunca llegó al robot: no cuenta como último movimiento
            $r['state'] = $l && $l['action'] === 'agotado' ? ($l['status'] === 'enviado' ? 'enviado' : $l['status']) : 'nuevo';
        }
        return $rows;
    }

    /** Último movimiento de cada código: [CÓDIGO => ['action' => ..., 'status' => ...]]. */
    public static function lastStates(PDO $db): array
    {
        $out = [];
        $q = $db->query('SELECT a.code, a.action, a.status FROM agotados a JOIN (SELECT code, MAX(id) mid FROM agotados WHERE status <> \'revisar\' GROUP BY code) m ON a.id = m.mid');
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[mb_strtoupper($r['code'])] = $r;
        return $out;
    }

    /** Códigos que ya se mandaron como agotados pero el sistema ya tiene stock otra vez (hay que devolverlos al álbum). */
    public static function backInStock(PDO $db): array
    {
        $sent = [];
        foreach (self::lastStates($db) as $code => $l) {
            if ($l['action'] === 'agotado' && $l['status'] === 'enviado') $sent[] = $code;
        }
        $out = [];
        foreach (array_chunk($sent, 500) as $part) {
            $st = $db->prepare("SELECT sku, name FROM products WHERE sku IN (" . implode(',', array_fill(0, count($part), '?')) . ") AND (" . stockSql() . ") > 0");
            $st->execute($part);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = $r;
        }
        return $out;
    }

    /** Envía todo lo pendiente en varias tandas (hasta $rounds de 500). Devuelve el último resultado con totales. */
    public static function flushAll(PDO $db, int $rounds = 3, int $timeout = 25, ?array $ids = null): array
    {
        $tot = ['sent' => 0, 'failed' => 0, 'pending' => 0, 'error' => '', 'not_found' => [], 'revisar' => []];
        for ($i = 0; $i < $rounds; $i++) {
            $r = self::flush($db, $timeout, $ids);
            $tot['sent'] += $r['sent'];
            $tot['failed'] += $r['failed'];
            $tot['not_found'] = array_merge($tot['not_found'], $r['not_found']);
            $tot['revisar'] += $r['revisar'];
            if ($r['error']) { $tot['error'] = $r['error']; break; }
            if ($r['sent'] === 0 && $r['failed'] === 0) break;
        }
        $only = $ids === null ? '' : ' AND id IN (' . (implode(',', array_map('intval', $ids)) ?: '0') . ')';
        $tot['pending'] = (int) $db->query("SELECT COUNT(*) FROM agotados WHERE status = 'pendiente'$only")->fetchColumn();
        return $tot;
    }
}
