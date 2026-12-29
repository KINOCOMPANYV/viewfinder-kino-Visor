<?php
/**
 * /api/pedidos (fase 3). Solo con sesión de vendedor o admin; POST con X-CSRF-Token.
 * GET  ?a=pedidos[&cliente=N] | pedido&id=N | clientes&q= | vendedores (admin)
 * POST {a: revisar|guardar|cancelar|facturar_pendientes|liberar_pendientes|despachar|conciliar|cliente|vendedor|vendedor_editar, …}
 */
require_once __DIR__ . '/../services/Orders.php';
require_once __DIR__ . '/../services/Users.php';
header('Cache-Control: no-store');

$user = kinoUser();
if (!$user) jsonResponse(['error' => 'Inicia sesión.'], 401);
if ($method === 'POST' && !hash_equals($_SESSION['csrf_token'] ?? '', (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    jsonResponse(['error' => 'La página venció. Recárgala.'], 403);
}
session_write_close();
$db = getDB();
$admin = Orders::isAdmin($user);

try {
    if ($method === 'GET') {
        $a = (string) ($_GET['a'] ?? '');
        if ($a === 'pedidos') jsonResponse(['orders' => Orders::all($db, $user, (int) ($_GET['cliente'] ?? 0))]);
        if ($a === 'pedido') jsonResponse(['order' => Orders::get($db, (int) ($_GET['id'] ?? 0), $user)]);
        if ($a === 'clientes') jsonResponse(['customers' => Orders::customers($db, (string) ($_GET['q'] ?? ''))]);
        if ($a === 'vendedores' && $admin) jsonResponse(['users' => Users::all($db)]);
        jsonResponse(['error' => 'Acción desconocida.'], 404);
    }
    $raw = (string) file_get_contents('php://input');
    $in = strlen($raw) <= 200000 ? json_decode($raw, true) : null;
    if (!is_array($in)) jsonResponse(['error' => 'Datos inválidos.'], 400);
    $a = (string) ($in['a'] ?? '');
    $id = (int) ($in['id'] ?? 0);
    $str = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
    $order = match ($a) {
        'guardar' => Orders::save($db, $in, $user),
        'cancelar' => Orders::cancel($db, $id, $str('reason'), $in['op'] ?? null, $user),
        'facturar_pendientes' => Orders::invoicePending($db, $id, $in['op'] ?? null, $user),
        'liberar_pendientes' => Orders::releasePending($db, $id, $in['op'] ?? null, $user),
        'despachar' => Orders::dispatch($db, $id, $in['items'] ?? null, $str('guide'), $str('carrier'), $in['op'] ?? null, $user),
        'conciliar' => Orders::reconcile($db, $id, $in['op'] ?? null, $user),
        'deshacer_conciliacion' => Orders::unreconcile($db, $id, $str('reason'), $in['op'] ?? null, $user),
        default => null,
    };
    if ($order) jsonResponse(['order' => $order]);
    if ($a === 'revisar') jsonResponse(['rows' => Orders::preview($db, $in['items'] ?? null, $id ? (int) Orders::get($db, $id, $user)['id'] : 0)]);
    if ($a === 'cliente') jsonResponse(['customer' => Orders::saveCustomer($db, $in, $user)]);
    if ($admin && $a === 'vendedor') {
        Users::create($db, $str('username'), $str('name'), $str('password'));
        jsonResponse(['ok' => true]);
    }
    if ($admin && $a === 'vendedor_editar') {
        Users::update($db, $id, isset($in['active']) ? !empty($in['active']) : null, $str('password') !== '' ? $str('password') : null);
        if (isset($in['max_disc'])) {
            Users::permissions($db, $id, !empty($in['edit']), !empty($in['cancel']), !empty($in['invoice']), !empty($in['others']), is_int($in['max_disc']) ? $in['max_disc'] : -1);
        }
        jsonResponse(['ok' => true]);
    }
    jsonResponse(['error' => 'Acción desconocida.'], 404);
} catch (OrderError $e) {
    jsonResponse(['error' => $e->getMessage(), 'rows' => $e->rows], $e->status);
} catch (InvalidArgumentException $e) {
    jsonResponse(['error' => $e->getMessage()], 400);
}
