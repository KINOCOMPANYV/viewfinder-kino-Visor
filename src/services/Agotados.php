<?php
/**
 * Agotados → KINO CATÁLOGO CONTROL (robot de Google Fotos). Plan: docs/PLAN_AGOTADOS.md.
 * Todas las pantallas solo ANOTAN (queue) en la tabla `agotados`; flush() las envía a `POST {AGOTADOS_API_URL}/api/agotados/`
 * (Bearer AGOTADOS_API_TOKEN = KINO_API_TOKEN del panel) en lotes de 500. Si el panel no responde queda «pendiente» y se
 * reintenta en el sync (`cli_sync.php agotados`), hasta 8 intentos. Sin las dos variables, solo se anota.
 * Un código pendiente que se anota otra vez con la acción contraria reemplaza al anterior (gana lo último).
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
    public static function queue(PDO $db, array $codes, string $action, string $source, string $who = '', string $ref = ''): int
    {
        if (!in_array($action, ['agotado', 'disponible'], true)) return 0;
        $n = 0;
        $del = $db->prepare("DELETE FROM agotados WHERE code = ? AND status = 'pendiente'");
        $ins = $db->prepare('INSERT INTO agotados (code, action, source, who, order_ref) VALUES (?,?,?,?,?)');
        foreach (self::parseCodes($codes) as $c) {
            $del->execute([$c]);
            $ins->execute([$c, $action, mb_substr($source, 0, 20), mb_substr($who, 0, 100), mb_substr($ref, 0, 80)]);
            $n++;
        }
        return $n;
    }

    /**
     * Envía lo pendiente. Devuelve ['sent' => n, 'failed' => n, 'pending' => n, 'error' => '', 'not_found' => [...]].
     * $timeout = segundos de espera al panel (corto cuando lo pide una pantalla).
     */
    public static function flush(PDO $db, int $timeout = 8): array
    {
        $res = ['sent' => 0, 'failed' => 0, 'pending' => 0, 'error' => '', 'not_found' => []];
        $url = self::endpoint();
        $token = (string) env('AGOTADOS_API_TOKEN', '');
        $rows = $db->query("SELECT id, code, action FROM agotados WHERE status = 'pendiente' ORDER BY id LIMIT " . self::MAX_BATCH)->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return $res;
        if ($url === '' || $token === '') {
            $res['pending'] = count($rows);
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
            $res['sent'] = count($ids);
            $res['not_found'] = $nf;
            return $res;
        }
        $msg = $http === 401 ? 'El panel rechazó la clave (revisa AGOTADOS_API_TOKEN).'
            : ($http === 400 && is_array($json) && !empty($json['error']) ? 'El panel dijo: ' . $json['error']
            : ($http ? "El panel respondió $http." : 'No se pudo conectar con el panel' . ($cerr ? " ($cerr)" : '') . '.'));
        $db->exec("UPDATE agotados SET attempts = attempts + 1, response = " . $db->quote(mb_substr($msg, 0, 400)) . " WHERE id IN ($in)");
        $db->exec("UPDATE agotados SET status = 'error' WHERE id IN ($in) AND attempts >= " . self::MAX_ATTEMPTS);
        $res['failed'] = count($ids);
        $res['pending'] = (int) $db->query("SELECT COUNT(*) FROM agotados WHERE status = 'pendiente'")->fetchColumn();
        $res['error'] = $msg;
        return $res;
    }
}
