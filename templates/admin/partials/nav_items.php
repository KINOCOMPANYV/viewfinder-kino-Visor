<?php
/** Pantallas del admin: clave => [ruta, texto]. Única lista para las pestañas (nav.php) y el menú lateral (header.php). */
$adminNavItems = [
    'dashboard' => ['/admin', '📊 Dashboard'],
    'tienda' => ['/tienda', '🛍 Tienda (vista previa)'],
    'products' => ['/admin/products', '📦 Productos'],
    'folders' => ['/admin/folders', '📂 Carpetas'],
    'media' => ['/admin/media', '🖼️ Media'],
    'sync' => ['/admin/sync', '🔄 Sincronizar'],
    'hoja' => ['/admin/hoja', '📋 Hoja master'],
    'problemas' => ['/admin/problemas', '🩺 Problemas'],
    'inventario' => ['/admin/inventario', '📦 Inventario'],
    'externo' => ['/admin/inventario-externo', '🔌 Inventario externo'],
    'shopify' => ['/admin/shopify', '🛍 Shopify'],
    'precios' => ['/admin/precios', '💲 Precios'],
    'remision' => ['/admin/remision', '🚚 Cotización'],
    'condenados' => ['/admin/condenados', '🚫 Condenados'],
    'agotados' => ['/admin/agotados', '📸 Agotados'],
    'pedidos' => ['/admin/pedidos', '🗄 Pedidos'],
    'registro' => ['/admin/registro', '🧾 Registro'],
    'usuarios' => ['/admin/usuarios', '👥 Usuarios'],
];
require_once __DIR__ . '/../../../src/services/KinoTrace.php';
if (KinoTrace::configured()) $adminNavItems['manifiestos'] = ['/admin/manifiestos', '📄 Manifiestos'];
if (kyteInventoryEnabled()) $adminNavItems['conteo'] = ['/vender?v=productos&modo=inventario', '📍 Ubicaciones (demo)'];
