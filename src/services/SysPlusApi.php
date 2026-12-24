<?php
/**
 * API de SYS PLUS: SOLO consulta. Hace dos cosas: iniciar sesión y leer traeArticulos (existencias y precio en la misma fila).
 * No agregar aquí rutas que escriban. Documentación: https://api.dev.sysplus.co/api-docs/
 * Variables: SYSPLUS_USER, SYSPLUS_PASSWORD, SYSPLUS_NIT, SYSPLUS_COMPANIA y SYSPLUS_URL (por defecto, el entorno de pruebas).
 * La clave, el token y el cuerpo de las respuestas no salen en errores ni en registros. El token vive solo durante la consulta.
 */
class SysPlusApi
{
    public const SANDBOX = 'https://api.dev.sysplus.co/api';
    private const VARS = ['SYSPLUS_USER', 'SYSPLUS_PASSWORD', 'SYSPLUS_NIT', 'SYSPLUS_COMPANIA'];
    private const PER_PAGE = 15000; // hoy caben todos (10 313) en una petición de unos 9 s

    /** Solo pruebas (tests/): reemplaza la red. fn(string $method, string $url, array $headers, ?string $body): array{0:int, 1:string} */
    public static ?Closure $transport = null;
    /** Espera antes del único reintento (segundos) */
    public static int $wait = 3;

    private ?string $token = null;
    /** Peticiones HTTP hechas, con el inicio de sesión y los reintentos */
    public int $requests = 0;

    /** @return string[] variables que faltan (solo nombres) */
    public static function missing(): array
    {
        return array_values(array_filter(self::VARS, fn($v) => env($v) === ''));
    }

    public static function url(): string
    {
        // El proveedor suele mandar la dirección completa del inicio de sesión (…/api/login)
        return preg_replace('#(/login)?/*$#i', '', trim(env('SYSPLUS_URL', self::SANDBOX)), 1);
    }

    /** Una página de artículos en el formato de ExternalInventory::collect() */
    public function page(?string $page): array
    {
        $this->login();
        $r = $this->call('GET', '/traeArticulos?' . http_build_query(['compania' => env('SYSPLUS_COMPANIA'), 'limit' => self::PER_PAGE, 'page' => $page ?? '1']));
        $p = $r['pagination'] ?? null;
        if (!is_array($r['data'] ?? null) || !is_array($p) || !is_int($p['total'] ?? null) || !array_key_exists('nextPage', $p)) {
            throw new RuntimeException('SYS PLUS respondió con un formato distinto al esperado.');
        }
        $items = array_map(function ($a) {
            if (!is_array($a) || !array_key_exists('CODIGO', $a) || !array_key_exists('EXISTEN', $a) || !array_key_exists('PRECIO', $a)) {
                throw new RuntimeException('SYS PLUS respondió con un formato distinto al esperado.');
            }
            return ['sku' => $a['CODIGO'], 'stock' => $a['EXISTEN'], 'precio' => $a['PRECIO']];
        }, $r['data']);
        // SYS PLUS no informa la fecha de corte; la hora de descarga no la reemplaza
        return ['corte' => null, 'productos' => $items, 'siguiente_pagina' => $p['nextPage'], 'total' => $p['total']];
    }

    private function login(): void
    {
        if ($this->token !== null) return;
        if ($m = self::missing()) throw new RuntimeException('Faltan variables en Railway: ' . implode(', ', $m) . '. No se hizo ninguna consulta.');
        if (!str_starts_with(self::url(), 'https://')) throw new RuntimeException('SYSPLUS_URL debe empezar por https://. No se hizo ninguna consulta.');
        $r = $this->call('POST', '/login', ['user' => env('SYSPLUS_USER'), 'password' => env('SYSPLUS_PASSWORD'), 'nit' => env('SYSPLUS_NIT'), 'compania' => env('SYSPLUS_COMPANIA')]);
        if (!is_string($r['token'] ?? null) || $r['token'] === '') throw new RuntimeException('SYS PLUS no entregó una sesión válida.');
        $this->token = $r['token'];
    }

    private function call(string $method, string $path, ?array $body = null): array
    {
        $headers = ['Accept: application/json'];
        if ($body !== null) $headers[] = 'Content-Type: application/json';
        if ($this->token !== null) $headers[] = 'Authorization: Bearer ' . $this->token;
        $json = $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        for ($try = 1; ; $try++) {
            $this->requests++;
            [$code, $raw] = (self::$transport ?? self::http(...))($method, self::url() . $path, $headers, $json);
            // Un solo reintento, solo de lecturas y solo por falla de red o del servidor
            if ($try === 1 && $method === 'GET' && ($code === 0 || $code >= 500)) { sleep(self::$wait); continue; }
            break;
        }
        if ($code === 401 || $code === 403) throw new RuntimeException("SYS PLUS rechazó el acceso (HTTP $code): revisa las variables SYSPLUS_ en Railway.");
        if ($code === 429) throw new RuntimeException('SYS PLUS pidió esperar (límite de consultas). Intenta más tarde.');
        if ($code === 0) throw new RuntimeException('SYS PLUS no respondió a tiempo.');
        if ($code < 200 || $code >= 300) throw new RuntimeException("SYS PLUS respondió con error (HTTP $code).");
        $r = json_decode($raw, true);
        if (!is_array($r)) throw new RuntimeException('SYS PLUS respondió con un formato distinto al esperado.');
        return $r;
    }

    /** @return array{0:int, 1:string} código HTTP (0 = sin respuesta) y cuerpo. No sigue redirecciones: la clave solo va a SYSPLUS_URL. */
    private static function http(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60, CURLOPT_ENCODING => '']);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch);
        return $raw === false ? [0, ''] : [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $raw];
    }
}
