<?php
/** Historial de envíos a Shopify (solo lectura). Solo Administrador/Desarrollador. */
require_once __DIR__ . '/../services/ShopifySync.php';

header('Cache-Control: no-store');
$db = getDB();
$shop = new ShopifySync($db);
$ready = $shop->ready();
$error = null;
$flash = $_SESSION['shopify_flash'] ?? null;
unset($_SESSION['shopify_flash']);

// v2 no escribe en Shopify (fase 3): el envío se hace solo desde main (Admin → Shopify). Aquí queda el historial.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $error = 'Enviar a Shopify se movió al visor principal (Admin → 🛍 Shopify). Desde v2 no se escribe en la tienda.';
}

$push = $ready ? $shop->load((int) ($_GET['envio'] ?? 0)) : null;
$history = $ready ? $shop->history() : [];
$latest = $ready ? $shop->latestImport() : null;
$number = fn($n) => number_format((float) ($n ?? 0), 0, ',', '.');
include __DIR__ . '/../../templates/admin/shopify.php';
