<?php
/** Menú del admin. Antes del include: $adminNav = 'products' | 'folders' | ... */
$adminNav = $adminNav ?? '';
$adminNavItems = [
    'dashboard' => ['/admin', '📊 Dashboard'],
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
];
if (kyteInventoryEnabled()) $adminNavItems['conteo'] = ['/vender?v=productos&modo=inventario', '📍 Ubicaciones (demo)'];
?>
<nav class="admin-nav">
    <?php foreach ($adminNavItems as $key => [$href, $label]): ?>
        <a href="<?= $href ?>"<?= $adminNav === $key ? ' class="active"' : '' ?>><?= $label ?></a>
    <?php endforeach; ?>
    <a href="/" target="_blank">🌐 Ver Portal</a>
</nav>
