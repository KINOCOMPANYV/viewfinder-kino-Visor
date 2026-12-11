<?php
/**
 * v2 · Manifiestos (KINO TRACE). Solo personal (requireStaff en index.php).
 *  POST /manifiestos/buscar  {action: voraz|unificado|estado, codigos}  → JSON (cabecera X-CSRF-Token)
 *  GET  /manifiestos/pdf?u=… → reenvía el PDF firmado de KINO TRACE (mismo origen para pdf.js; solo URLs kino-trace.com/pdf.php)
 */
require_once __DIR__ . '/../services/KinoTrace.php';

if ($manifAction === 'pdf') {
    $u = (string) ($_GET['u'] ?? '');
    if (!KinoTrace::isPdfUrl($u)) {
        http_response_code(400);
        exit('Enlace no válido.');
    }
    $ch = curl_init($u);
    $sent = 0;
    $max = 150 * 1024 * 1024;
    $headersDone = false;
    curl_setopt_array($ch, [
        CURLOPT_TIMEOUT => 120,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$sent, $max, &$headersDone) {
            if (!$headersDone) {
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($code !== 200) {
                    http_response_code($code === 410 ? 410 : 502);
                    echo $code === 410 ? 'El enlace venció. Busca de nuevo.' : 'KINO TRACE no entregó el PDF.';
                    return -1;
                }
                header('Content-Type: application/pdf');
                header('Content-Disposition: inline; filename="manifiestos.pdf"');
                header('Cache-Control: private, no-store');
                header('X-Content-Type-Options: nosniff');
                $headersDone = true;
            }
            $sent += strlen($chunk);
            if ($sent > $max) return -1;
            echo $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!$headersDone) {
        http_response_code($code === 410 ? 410 : 502);
        echo $code === 410 ? 'El enlace venció. Busca de nuevo.' : 'KINO TRACE no entregó el PDF.';
    }
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !hash_equals($_SESSION['csrf_token'] ?? '', (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Sesión vencida. Recarga la página.']);
    exit;
}
$in = json_decode((string) file_get_contents('php://input'), true) ?: [];
$action = (string) ($in['action'] ?? '');
if (!in_array($action, ['estado', 'voraz', 'unificado'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Acción no válida.']);
    exit;
}
$data = [];
if ($action !== 'estado') {
    $codes = KinoTrace::parseCodes($in['codigos'] ?? '');
    if (!$codes) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Escribe al menos un código.']);
        exit;
    }
    $data['codigos'] = $codes;
}
$r = KinoTrace::call($action, $data);
// Solo se pasan al navegador enlaces de PDF de kino-trace.com
foreach (($r['documentos'] ?? []) as $i => $d) {
    if (isset($d['pdf_url']) && !KinoTrace::isPdfUrl((string) $d['pdf_url'])) $r['documentos'][$i]['pdf_url'] = null;
}
if (isset($r['pdf_url']) && !KinoTrace::isPdfUrl((string) $r['pdf_url'])) $r['pdf_url'] = null;
unset($r['cliente_id']);
if (!$r['ok'] && $r['http'] >= 400) http_response_code($r['http'] === 429 ? 429 : 502);
echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
