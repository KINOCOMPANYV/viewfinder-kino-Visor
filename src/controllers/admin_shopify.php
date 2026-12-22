<?php
/** Admin → 🛍 Shopify (/admin/shopify): Hoja master → web Poedagar. Lógica en ShopifySync; reglas en docs/SHOPIFY.md. */
require_once __DIR__ . '/../services/ShopifySync.php';

header('Cache-Control: no-store');
$error = null;
$id = (int) ($_POST['id'] ?? $_GET['envio'] ?? 0);
$db = getDB();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!verifyCsrf()) throw new RuntimeException('La sesión expiró: recarga la página.');
        if (!ShopifyApi::configured()) throw new RuntimeException('Faltan las credenciales de Shopify en Railway.');
        @set_time_limit(600);
        ignore_user_abort(true); // cerrar la pestaña no corta un envío a medias
        $api = new ShopifyApi();
        $accion = $_POST['accion'] ?? '';
        if ($accion === 'previa') {
            $only = preg_split('/[\s,;]+/', (string) ($_POST['piloto'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            $id = ShopifySync::preview($db, $api, ADMIN_USER, $only);
            $_SESSION['shopify_flash'] = 'Vista previa lista. No se cambió nada en Shopify.';
        } elseif (in_array($accion, ['enviar', 'comprobar', 'revertir'], true)) {
            if ($accion !== 'comprobar' && ($_POST['confirmo'] ?? '') !== '1') throw new RuntimeException('Marca la casilla de confirmación.');
            $r = match ($accion) {
                'enviar' => ShopifySync::send($db, $api, $id, ADMIN_USER, ($_POST['precios'] ?? '') === '1'),
                'revertir' => ShopifySync::revert($db, $api, $id),
                default => ShopifySync::verify($db, $api, $id),
            };
            $_SESSION['shopify_flash'] = match ($r['status']) {
                'sent' => "✅ Enviado y releído en Shopify: {$r['ok']} cambios.",
                'reverted' => "✅ Revertido: {$r['revertido']} cambios.",
                'revert_partial' => "⚠️ Reversión incompleta: {$r['revertido']} devueltos, " . ($r['ok'] + $r['sin_confirmar']) . ' siguen sin revertir.',
                default => "⚠️ Envío incompleto: {$r['ok']} aceptados, {$r['rechazado']} rechazados, {$r['sin_confirmar']} sin respuesta, {$r['pendiente']} sin procesar, {$r['omitido']} omitidos (ver motivo en la tabla), {$r['distinto']} con otro valor al releer. Para terminar, genera una nueva vista previa.",
            };
        } else {
            throw new RuntimeException('Acción no disponible.');
        }
        redirect('/admin/shopify?envio=' . $id);
    } catch (Throwable $e) {
        error_log('shopify: ' . $e->getMessage());
        $error = $e instanceof RuntimeException && !($e instanceof PDOException) ? $e->getMessage() : 'No se pudo completar el proceso. Revisa Admin → Registro.';
    }
}

$flash = $_SESSION['shopify_flash'] ?? null;
unset($_SESSION['shopify_flash']);
$send = null;
$history = [];
$ready = true;
try {
    $history = ShopifySync::history($db);
    if ($id) $send = ShopifySync::load($db, $id);
} catch (PDOException $e) {
    $ready = false; // falta la migración 044
} catch (RuntimeException $e) {
    $error ??= $e->getMessage();
}
include __DIR__ . '/../../templates/admin/shopify.php';
