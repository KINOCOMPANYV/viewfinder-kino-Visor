<?php
/** Pestañas del admin (diseño anterior). Antes del include: $adminNav = 'products' | 'folders' | ... Con el diseño nuevo el menú lo pinta header.php. */
if (adminUiV2()) return;
$adminNav = $adminNav ?? '';
include __DIR__ . '/nav_items.php';
?>
<nav class="admin-nav">
    <?php foreach ($adminNavItems as $key => [$href, $label]): ?>
        <a href="<?= $href ?>"<?= $adminNav === $key ? ' class="active"' : '' ?>><?= $label ?></a>
    <?php endforeach; ?>
    <a href="/" target="_blank">🌐 Ver Portal</a>
    <?php if (env('KINO_UI_V2', '0') === '1'): ?><a href="/admin/vista?v=nueva">✨ Probar el diseño nuevo</a><?php endif; ?>
</nav>
