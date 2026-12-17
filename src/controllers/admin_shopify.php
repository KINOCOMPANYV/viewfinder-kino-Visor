<?php
/** Enviar a Shopify: vista previa (solo lee) y envío con confirmación. Solo Administrador/Desarrollador. */
require_once __DIR__ . '/../services/ShopifySync.php';

header('Cache-Control: no-store');
$db = getDB();
$shop = new ShopifySync($db);
$ready = $shop->ready();
$configured = ShopifySync::configured();
$error = null;
$flash = $_SESSION['shopify_flash'] ?? null;
unset($_SESSION['shopify_flash']);

// Decisión del dueño 2026-12-17: el envío a Shopify Poedagar se hace SOLO desde el visor main (Admin → 🛍 Shopify). Aquí queda apagado.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        throw new RuntimeException('Enviar a Shopify se movió al visor principal (Admin → 🛍 Shopify). Desde v2 ya no se escribe en la tienda.');
        if (empty($_SESSION['csrf_token']) || !verifyCsrf()) throw new RuntimeException('La sesión expiró. Recarga la página.');
        if (!$ready) throw new RuntimeException('Falta aplicar la migración 048.');
        if (!$configured) throw new RuntimeException('Faltan las credenciales de Shopify en Railway.');
        set_time_limit(300);
        $user = sessionUser() ?: ['username' => ADMIN_USER];
        $action = (string) ($_POST['accion'] ?? '');
        if ($action === 'previa') {
            $id = $shop->preview($user);
            $_SESSION['shopify_flash'] = 'Vista previa lista. No se cambió nada en Shopify.';
        } elseif ($action === 'enviar') {
            $id = (int) ($_POST['envio'] ?? 0);
            if (($_POST['confirmo'] ?? '') !== '1') throw new RuntimeException('Marca la casilla de confirmación para enviar.');
            $res = $shop->send($id, $user);
            $_SESSION['shopify_flash'] = 'Envío terminado: ' . $res['stock_ok'] . ' existencias y ' . $res['price_ok'] . ' precios actualizados' . ($res['errores'] ? ' (con errores, revisa abajo).' : '.');
        } else {
            throw new RuntimeException('Acción no disponible.');
        }
        redirect('/admin/shopify?envio=' . $id);
    } catch (Throwable $e) {
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'No se pudo completar el proceso. Revisa el Registro.';
        if (!($e instanceof RuntimeException) && class_exists('ErrorLog')) ErrorLog::record('php', 'shopify', $e->getMessage(), __FILE__, __LINE__);
    }
}

$push = $ready ? $shop->load((int) ($_GET['envio'] ?? 0)) : null;
$history = $ready ? $shop->history() : [];
$latest = $ready ? $shop->latestImport() : null;
$number = fn($n) => number_format((float) ($n ?? 0), 0, ',', '.');
include __DIR__ . '/../../templates/admin/shopify.php';
