<?php
/**
 * Abre <body> y pinta el encabezado de todas las pantallas del admin.
 * Antes del include: $adminNav (clave de nav_items.php; 'hoy' = inicio).
 * KINO_UI_V2=1 → menú lateral + barra de celular (adaptado de v2); si no, el encabezado de siempre.
 * Un empleado (staffUser) ve el mismo menú con solo lo que tiene permitido; el servidor lo vuelve a comprobar en cada ruta.
 * Pedidos bodega también lo usa un equipo sin usuario (clave de bodega): menú corto, solo con pantallas que ya puede abrir.
 * Opcional antes del include: $v2Body = clases y datos extra de <body> ya escapados (['cp-page', 'data-x="1"']).
 */
$adminNav = $adminNav ?? '';
if (!adminUiV2()): ?>
<body>
    <header class="header">
        <div class="container header-inner">
            <a href="/admin" class="logo"><span class="logo-icon">SK</span> Sistema Kino V1 · Admin</a>
            <a href="/admin/logout" class="btn btn-sm btn-secondary">Cerrar Sesión</a>
        </div>
    </header>
    <script src="<?= e(assetVersion('/assets/js/volver.js')) ?>" data-home="/admin" defer></script>
<?php return; endif;

include __DIR__ . '/nav_items.php';
$v2Staff = staffUser();
$v2Admin = isAdminLoggedIn();
$v2Guest = !$v2Admin && !$v2Staff;
$v2Home = $v2Guest ? '/pedidos-alistar' : homeUrl();
$v2Plain = fn(string $t) => trim(preg_replace('/^[^\p{L}\p{N}]+/u', '', $t)); // texto sin el emoji inicial
$v2Icons = [
    'hoy' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
    'vender' => '<circle cx="12" cy="12" r="9"/><path d="m8.5 12 2.5 2.5 4.5-5"/>',
    'bodega' => '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
    'products' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
    'clientes' => '<circle cx="9" cy="8" r="4"/><path d="M2 21v-1a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v1M16 4.2a4 4 0 0 1 0 7.6M22 21v-1a6 6 0 0 0-4-5.7"/>',
    'inventario' => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="M3 8v9l9 5 9-5V8M12 13v9"/>',
    'herramientas' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><path d="M8 13h8"/><path d="M8 17h5"/>',
    'extractor' => '<path d="M6 2h9l5 5v13a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2Z"/><path d="M14 2v6h6M8 13h8M8 17h5"/>',
    'agotados' => '<circle cx="12" cy="12" r="9"/><path d="m5.6 5.6 12.8 12.8"/>',
    'manifiestos' => '<path d="M9 4h6a1 1 0 0 1 1 1v1H8V5a1 1 0 0 1 1-1Z"/><path d="M16 5h2a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h2M8 12h8M8 16h6"/>',
    'config' => '<path d="M21 5h-7M10 5H3M21 12h-9M8 12H3M21 19h-5M12 19H3M14 3v4M8 10v4M16 17v4"/>',
    'mas' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
];
$v2Svg = fn(string $k) => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $v2Icons[$k] . '</svg>';

// Entradas principales: [clave, ruta, texto]. Un módulo apagado o sin permiso no se muestra.
$v2Main = $v2Guest ? [] : [['hoy', $v2Home, 'Hoy']];
if ($v2Admin ? kyteEnabled() : ($v2Staff && kyteOrdersEnabled())) $v2Main[] = ['vender', '/vender', kyteOrdersEnabled() ? 'Vender' : 'Vender (demo)'];
if (isBodegaAllowed()) $v2Main[] = ['bodega', '/pedidos-alistar', 'Pedidos bodega'];
$v2Prod = userCan('products') || userCan('inventory');
$v2Main[] = ['products', $v2Prod ? '/admin/products' : '/catalogo', $v2Prod ? 'Productos' : 'Catálogo'];
if (!$v2Guest) $v2Main[] = ['clientes', '/clientes', 'Clientes'];
if (userCan('inventory')) $v2Main[] = ['inventario', '/admin/inventario', 'Inventario'];

// Grupos: las pantallas de nav_items.php que no son principales. Una clave nueva sin grupo cae en Configuración.
// Bloque rojo aparte (decisión del dueño 2026-12-30): Extractor + Agotados + Manifiestos (estos dos solo si el admin los tiene).
$v2Red = [['extractor', '/extractor', 'Extractor']];
$v2Tools = [['enviar', '/enviar-catalogo', 'Enviar fotos con lista'], ['catalogo_pdf', '/catalogo-pdf', 'Catálogo PDF']];
$v2Config = [];
foreach ($adminNavItems as $k => [$href, $label]) {
    if (in_array($k, ['products', 'inventario'], true)) continue;
    if (!$v2Admin && !($k === 'conteo' && userCan('inventory'))) continue; // lo demás es solo del admin
    $v2Row = [$k, $href, $v2Plain($label)];
    if ($k === 'dashboard') $v2Row = [$k, '/admin/tablero', 'Tablero anterior'];
    if ($k === 'pedidos') $v2Row[2] = 'Respaldo de pedidos';
    if (in_array($k, ['agotados', 'manifiestos'], true)) $v2Red[] = $v2Row;
    elseif (in_array($k, ['tienda', 'conteo', 'shopify'], true)) $v2Tools[] = $v2Row; else $v2Config[] = $v2Row;
}
$v2Title = (['hoy' => 'Hoy', 'clientes' => 'Clientes', 'clave' => 'Mi clave', 'bodega' => 'Pedidos bodega', 'vender' => 'Vender'] + array_column($v2Tools, 2, 0) + array_column($v2Red, 2, 0))[$adminNav] ?? $v2Plain($adminNavItems[$adminNav][1] ?? 'Administración');
?>
<body class="v2<?= isset($v2Body) ? ' ' . $v2Body[0] : '' ?>"<?= isset($v2Body[1]) ? ' ' . $v2Body[1] : '' ?>>
<link rel="stylesheet" href="<?= e(assetVersion('/assets/css/v2.css')) ?>">
<aside class="v2-side" id="v2Side">
    <div class="v2-brand"><a href="<?= $v2Home ?>" aria-label="KINO COMPANY · inicio"><img src="/assets/img/marcas/kino-company-oscuro.webp" alt="KINO COMPANY" width="900" height="346" decoding="async"></a><span>Sistema Kino V1</span></div>
    <nav class="v2-menu" aria-label="Menú">
        <?php foreach ($v2Main as [$k, $href, $label]): ?>
            <a class="v2-item<?= $adminNav === $k ? ' on' : '' ?>" href="<?= e($href) ?>"<?= $adminNav === $k ? ' aria-current="page"' : '' ?>><?= $v2Svg($k) ?><?= e($label) ?></a>
        <?php endforeach; ?>
        <div class="v2-red" role="group" aria-label="Extractor, agotados y manifiestos">
            <?php foreach ($v2Red as [$k, $href, $label]): $v2On = $k === $adminNav; ?>
                <a class="v2-red-item<?= $v2On ? ' on' : '' ?>" href="<?= e($href) ?>"<?= $v2On ? ' aria-current="page"' : '' ?>><?= $v2Svg($k) ?><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
        <?php foreach ([['herramientas', 'Herramientas', $v2Tools], ['config', 'Configuración', $v2Config]] as [$gk, $gl, $v2Rows]): if (!$v2Rows) continue; $v2Open = in_array($adminNav, array_column($v2Rows, 0), true) && $adminNav !== ''; ?>
            <details class="v2-group"<?= $v2Open ? ' open' : '' ?>>
                <summary class="v2-item<?= $v2Open ? ' on' : '' ?>"><?= $v2Svg($gk) ?><?= $gl ?><i class="v2-caret" aria-hidden="true"></i></summary>
                <div class="v2-subs">
                    <?php foreach ($v2Rows as [$k, $href, $label]): $v2On = $k !== '' && $k === $adminNav; ?>
                        <a class="v2-sub-item<?= $v2On ? ' on' : '' ?>" href="<?= e($href) ?>"<?= $v2On ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endforeach; ?>
    </nav>
    <div class="v2-foot">
        <?php if ($v2Staff): ?><a href="/mi-clave">Cambiar mi clave</a><?php endif; ?>
        <?php if ($v2Admin): ?><a href="/catalogo" target="_blank" rel="noopener">Ver catálogo público</a><?php endif; ?>
        <?php if ($v2Guest): ?><a href="/entrar">Entrar con mi usuario</a><?php else: ?><a href="/salir">Cerrar sesión</a><?php endif; ?>
    </div>
</aside>
<button class="v2-scrim" type="button" aria-label="Cerrar menú" tabindex="-1"></button>
<header class="v2-top">
    <a class="v2-top-logo kino-logo" href="<?= $v2Home ?>" aria-label="KINO COMPANY · inicio"></a>
    <b><?= e($v2Title) ?></b>
    <div class="v2-top-actions" data-theme-host><?php if ($v2Guest): ?><a class="btn btn-sm btn-secondary" href="/entrar">Entrar</a><?php else: ?><span class="v2-avatar" title="<?= e(userName()) ?>"><?= e(mb_strtoupper(mb_substr(userName(), 0, 2))) ?></span><?php endif; ?></div>
</header>
<nav class="v2-tabs" aria-label="Accesos rápidos">
    <?php $v2Bar = array_filter($v2Main, fn($m) => $m[0] !== 'clientes' && ($m[0] !== 'inventario' || !kyteEnabled())); // en celular, lo demás va en «Más»
    foreach (array_slice($v2Bar, 0, 4) as [$k, $href, $label]): ?>
        <a href="<?= e($href) ?>"<?= $adminNav === $k ? ' class="on" aria-current="page"' : '' ?>><?= $v2Svg($k) ?><span><?= e(['bodega' => 'Pedidos', 'vender' => 'Vender'][$k] ?? $label) ?></span></a>
    <?php endforeach; ?>
    <button type="button" aria-controls="v2Side" aria-expanded="false" data-v2-menu-toggle><?= $v2Svg('mas') ?><span>Más</span></button>
</nav>
<script src="<?= e(assetVersion('/assets/js/v2_shell.js')) ?>" defer></script>
<script src="<?= e(assetVersion('/assets/js/volver.js')) ?>" data-home="<?= e($v2Home) ?>" defer></script>
