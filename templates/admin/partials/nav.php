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
    'precios' => ['/admin/precios', '💲 Precios'],
    'remision' => ['/admin/remision', '🚚 Cotización'],
    'condenados' => ['/admin/condenados', '🚫 Condenados'],
    'pedidos' => ['/admin/pedidos', '🗄 Pedidos'],
    'registro' => ['/admin/registro', '🧾 Registro'],
];
?>
<nav class="admin-nav">
    <?php foreach ($adminNavItems as $key => [$href, $label]): ?>
        <a href="<?= $href ?>"<?= $adminNav === $key ? ' class="active"' : '' ?>><?= $label ?></a>
    <?php endforeach; ?>
    <a href="/" target="_blank">🌐 Ver Portal</a>
</nav>
<?php $recPend = function_exists('inventoryRemindersPending') ? inventoryRemindersPending() : []; ?>
<?php if ($recPend): ?>
<div role="alert" style="margin:10px 0;padding:12px 14px;border:1px solid var(--color-orange,#ff9f0a);border-radius:8px;background:rgba(255,159,10,.12)">
    <strong>⏰ Recordatorio de inventario (<?= htmlspecialchars(reset($recPend)['desde']) ?>)</strong>
    <?php foreach ($recPend as $k => $t): ?>
        <form method="post" action="/admin/recordatorio" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:8px">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
            <input type="hidden" name="tarea" value="<?= $k ?>">
            <input type="hidden" name="volver" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? '/admin') ?>">
            <span><?= $t['link'] ? '<a href="' . $t['link'] . '">' . htmlspecialchars($t['label']) . '</a>' : htmlspecialchars($t['label']) ?></span>
            <button type="submit" class="btn btn-sm">✓ Ya lo hice</button>
        </form>
    <?php endforeach; ?>
</div>
<?php endif; ?>
