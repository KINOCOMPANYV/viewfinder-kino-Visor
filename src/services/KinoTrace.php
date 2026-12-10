<?php
/**
 * KINO TRACE · API externa (servidor a servidor): qué manifiestos/declaraciones cubren unos códigos y PDF único resaltado.
 * La clave (kt_...) va SOLO en la variable KINO_API_KEY; nunca llega al navegador. Sin clave, el módulo queda cerrado.
 * Doc de la API: docs/ARQUITECTURA.md (Manifiestos).
 */
class KinoTrace
{
    public static function configured(): bool
    {
        return str_starts_with(trim(env('KINO_API_KEY')), 'kt_');
    }

    public static function apiUrl(): string
    {
        return trim(env('KINO_TRACE_URL', 'https://kino-trace.com/api_externa.php'));
    }

    /** Llama una acción (estado | voraz | unificado). Siempre devuelve ['ok'=>bool, ...]; nunca expone la clave. */
    public static function call(string $action, array $data = []): array
    {
        if (!self::configured()) {
            return ['ok' => false, 'error' => 'Falta la variable KINO_API_KEY en Railway.', 'http' => 0];
        }
        $url = self::apiUrl();
        if (!self::isTraceUrl($url)) {
            return ['ok' => false, 'error' => 'KINO_TRACE_URL no es una dirección https de kino-trace.com.', 'http' => 0];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . trim(env('KINO_API_KEY')), 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['action' => $action] + $data),
        ]);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $r = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($r)) {
            error_log('KinoTrace ' . $action . ': sin respuesta JSON (HTTP ' . $http . ') ' . $err);
            return ['ok' => false, 'error' => 'KINO TRACE no respondió. Intenta de nuevo en un momento.', 'http' => $http];
        }
        $r['ok'] = !empty($r['ok']);
        if (!$r['ok']) {
            $r['error'] = match (true) {
                $http === 401 => 'La clave de KINO TRACE no es válida o fue revocada (revisa KINO_API_KEY).',
                $http === 429 => 'Demasiadas búsquedas seguidas. Espera ' . (int) ($r['retry_after'] ?? 60) . ' s.',
                default => (string) ($r['error'] ?? 'Error de KINO TRACE.'),
            };
        }
        $r['http'] = $http;
        return $r;
    }

    /** Códigos desde texto (un código por línea, primera columna) o arreglo: limpios, únicos, máx. 500 de ≤100 caracteres. */
    public static function parseCodes(mixed $input): array
    {
        $lines = is_array($input) ? $input : preg_split('/\R/', (string) $input);
        $out = [];
        foreach ($lines as $l) {
            $l = trim((string) $l);
            if ($l === '') continue;
            $c = mb_substr(preg_split('/[\s,;\t]+/', $l)[0], 0, 100);
            if ($c !== "") $out[mb_strtoupper($c)] ??= $c;
        }
        return array_slice(array_values($out), 0, 500);
    }

    /** Solo https en kino-trace.com o un subdominio (evita que el proxy de PDF abra otras direcciones). */
    public static function isTraceUrl(string $url): bool
    {
        $p = parse_url($url);
        if (!$p || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return false;
        $host = strtolower($p['host'] ?? '');
        return $host === 'kino-trace.com' || str_ends_with($host, '.kino-trace.com');
    }

    /** Enlace firmado de PDF de KINO TRACE (…/pdf.php?...). */
    public static function isPdfUrl(string $url): bool
    {
        return self::isTraceUrl($url) && (parse_url($url, PHP_URL_PATH) === '/pdf.php');
    }
}
