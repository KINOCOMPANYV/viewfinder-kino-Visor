<!DOCTYPE html>
<html lang="es"<?= adminUiV2() ? ' data-default-theme="light"' : '' ?>>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Productos · Admin Sistema Kino V1</title>
    <style>body{background:var(--color-bg,#161618);color:var(--color-text,#f5f5f7)}</style>
    <link rel="preconnect" href="https://lh3.googleusercontent.com">
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
    <style>
        .prod-filters { display:flex; gap:0.5rem; flex-wrap:wrap; margin-bottom:1rem; }
        .prod-filters .form-input { padding:0.5rem 0.75rem; font-size:0.85rem; width:auto; }
        .prod-tabs { display:flex; gap:0.4rem; flex-wrap:wrap; margin-bottom:1rem; }
        .prod-tabs a { padding:0.35rem 0.8rem; border-radius:999px; font-size:0.8rem; border:1px solid var(--color-border); color:var(--color-text-muted); text-decoration:none; }
        .prod-tabs a.active, .prod-tabs a:hover { border-color:var(--color-primary); color:var(--color-primary); }
        .bulk-bar { position:sticky; top:0; z-index:5; display:flex; align-items:center; gap:0.6rem; flex-wrap:wrap;
            padding:0.6rem 0.9rem; margin-bottom:0.75rem; background:var(--color-surface-2); border:1px solid var(--color-border); border-radius:var(--radius); font-size:0.85rem; }
        .bulk-bar .muted { color:var(--color-text-muted); }
        .bulk-bar .link { background:none; border:none; color:var(--color-primary); cursor:pointer; text-decoration:underline; font-size:0.85rem; padding:0; }
        .prod-thumb { width:96px; height:96px; border-radius:8px; object-fit:contain; background:var(--color-surface-2); display:flex; align-items:center; justify-content:center; }
        .prod-price-f { width:130px; }
        tr.is-off td { opacity:0.55; }
        tr.is-off td:first-child, tr.is-off td:last-child { opacity:1; }
        .tag-out { font-size:0.7rem; color:var(--color-warning); }
        .cell-muted { color:var(--color-text-muted); font-size:0.8rem; }
        .prod-table th, .prod-table td { padding:0.5rem 0.6rem; vertical-align:middle; }
        .only-mobile { display:none; }
        .price-input { width:110px; padding:0.35rem 0.5rem; font-size:0.85rem; text-align:right; }
        .price-input.saving { opacity:0.5; }
        .price-input.saved { border-color:#22c55e; }
        .stock-input { width:70px; padding:0.35rem 0.5rem; font-size:0.85rem; text-align:right; }
        .stock-input.saving { opacity:0.5; }
        .stock-input.saved { border-color:#22c55e; }
        .loc-input { width:120px; padding:0.35rem 0.5rem; font-size:0.85rem; }
        .loc-input.saving { opacity:0.5; }
        .loc-input.saved { border-color:#22c55e; }
        .price-note { font-size:0.7rem; margin-top:0.15rem; display:flex; gap:0.4rem; align-items:center; }
        .tag-manual { color:var(--color-accent); }
        .link-reset { background:none; border:none; color:var(--color-primary); cursor:pointer; text-decoration:underline; font-size:0.7rem; padding:0; }
        /* Móvil: cada fila es una tarjeta (casilla · foto · código/nombre · interruptor) */
        @media (max-width: 900px) {
            .prod-filters .form-input { flex:1 1 100%; width:100%; min-width:0 !important; max-width:none !important; font-size:16px; }
            .prod-filters .prod-price-f { flex:1 1 40%; }
            .prod-filters .btn { flex:1; min-height:44px; justify-content:center; }
            .bulk-bar { top:var(--header-h, 56px); }
            .bulk-bar .bulk-spacer { display:none; }
            .bulk-bar .btn { flex:1; min-height:44px; justify-content:center; }
            .bulk-bar #bulkCount { flex-basis:100%; }
            .prod-tabs a { padding:0.55rem 0.9rem; }
            .prod-table thead tr { display:flex; align-items:center; gap:0.5rem; }
            .prod-table thead th { display:none; }
            .prod-table thead th:first-child { display:block; background:none; }
            .prod-table thead th:first-child::after { content:' Marcar esta página'; font-size:0.8rem; text-transform:none; letter-spacing:0; font-weight:500; }
            .prod-table tbody tr { display:grid; grid-template-columns:28px 84px minmax(0,1fr) auto; column-gap:0.6rem; align-items:center;
                padding:0.6rem 0.5rem; border-top:1px solid var(--color-border); }
            .prod-table tbody td { padding:0; border:none; }
            .prod-table .c-check { grid-row:1 / span 2; }
            .prod-table .c-thumb { grid-row:1 / span 2; }
            .prod-table .c-sku { grid-column:3; grid-row:1; }
            .prod-table .c-name { grid-column:3; grid-row:2; font-size:0.85rem; line-height:1.3; }
            .prod-table .c-active { grid-column:4; grid-row:1 / span 2; }
            .prod-table .c-price { grid-column:3; grid-row:3; margin-top:0.35rem; display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap; }
            .prod-table .c-loc { grid-column:3; grid-row:4; margin-top:0.35rem; display:flex; align-items:center; gap:0.4rem; }
            .prod-table .c-loc::before { content:'📍'; }
            .loc-input { font-size:16px !important; flex:1; }
            .price-input { font-size:16px !important; }
            .prod-table .c-meta { display:none; }
            .prod-table .only-mobile { display:block; margin-top:0.15rem; font-size:0.75rem; }
            .prod-table input[type=checkbox] { width:22px; height:22px; }
            .prod-thumb { width:84px; height:84px; }
        }
        /* Vista en grilla (botón ▦ Grilla / ☰ Lista; se recuerda en este equipo) */
        .view-switch { display:inline-flex; border:1px solid var(--color-border); border-radius:8px; overflow:hidden; margin-left:auto; }
        .view-switch button { background:none; border:none; padding:0.35rem 0.75rem; font-size:0.85rem; cursor:pointer; color:var(--color-text-muted); }
        .view-switch button.on { background:var(--color-primary); color:var(--color-on-primary, #fff); }
        .prod-grid .prod-table, .prod-grid .prod-table thead { display:block; }
        .prod-grid .prod-table thead tr { display:flex; align-items:center; gap:0.5rem; }
        .prod-grid .prod-table thead th { display:none; }
        .prod-grid .prod-table thead th:first-child { display:block; background:none; border:none; }
        .prod-grid .prod-table thead th:first-child::after { content:' Marcar esta página'; font-size:0.8rem; text-transform:none; letter-spacing:0; font-weight:500; }
        .prod-grid .prod-table tbody { display:grid; grid-template-columns:repeat(auto-fill, minmax(190px, 1fr)); gap:0.75rem; padding:0.75rem; }
        .prod-grid .prod-table tbody tr { display:flex; flex-direction:column; align-items:stretch; gap:0.35rem; position:relative; padding:0.6rem; border:1px solid var(--color-border); border-radius:10px; background:var(--color-surface, transparent); }
        .prod-grid .prod-table tbody tr.prod-cat { grid-column:1 / -1; padding:0.4rem 0.6rem; border:none; background:none; }
        .prod-grid .prod-table tbody td { display:block; padding:0; border:none !important; }
        .prod-grid .prod-table .c-check { position:absolute; top:0.5rem; left:0.5rem; z-index:1; }
        .prod-grid .prod-table .c-thumb .prod-thumb { width:100%; height:170px; }
        .prod-grid .prod-table .c-name { font-size:0.85rem; line-height:1.3; }
        .prod-grid .prod-table .c-meta { display:none; }
        .prod-grid .prod-table .only-mobile { display:block; margin-top:0.15rem; font-size:0.75rem; }
        .prod-grid .prod-table .c-price { display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap; }
        .prod-grid .prod-table .price-input { width:100%; }
        .prod-grid .prod-table .c-loc { display:flex; align-items:center; gap:0.4rem; }
        .prod-grid .prod-table .c-loc::before { content:'📍'; }
        .prod-grid .prod-table .loc-input { flex:1; width:auto; min-width:0; }
        .prod-grid .prod-table .c-active { display:flex; align-items:center; justify-content:space-between; text-align:left !important; margin-top:auto; }
        .prod-grid .prod-table input[type=checkbox] { width:20px; height:20px; }
        @media (max-width: 900px) {
            .prod-grid .prod-table tbody { grid-template-columns:repeat(2, minmax(0, 1fr)); gap:0.5rem; padding:0.5rem; }
            .prod-grid .prod-table .c-thumb .prod-thumb { height:140px; }
        }
    </style>
</head>

<?php $adminNav = 'products'; include __DIR__ . '/partials/header.php'; ?>

    <main class="container" style="padding-top:2rem; padding-bottom:3rem;">
        <?php $adminNav = 'products'; include __DIR__ . '/partials/nav.php'; ?>

        <?php $ui2 = adminUiV2(); ?>
        <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
            <h1 style="font-size:1.5rem;">Productos</h1>
            <span class="cell-muted">Los datos vienen de la hoja maestra (<a href="/admin/sync" style="color:var(--color-primary);">sincronizar</a>). El stock se guarda en la Hoja master (permiso «Stock»); el precio solo lo cambia la cuenta principal, y solo en el visor.</span>
        </div>

        <?php
        $baseFilters = array_filter($filters, fn($v) => $v !== '');
        $tabUrl = fn(string $estado) => '/admin/products?' . http_build_query(array_filter(['estado' => $estado] + $baseFilters, fn($v) => $v !== ''));
        $tabs = [
            '' => ['Todos', $summary['total']],
            'activos' => ['Visibles', $summary['visibles']],
            'inactivos' => ['Desactivados', $summary['inactivos']],
            'fuera' => ['Fuera de la Hoja master', $summary['fuera']],
            'sinfoto' => ['Sin foto', null],
            'conportada' => ['Con portada', null],
            'sinportada' => ['Sin portada', null],
            'hoy' => ['Actualizados hoy', null],
            'sinprecio' => ['Sin precio', null],
            'preciomanual' => ['Precio editado', null],
        ];
        ?>
        <?php if ($ui2):
            // Diseño nuevo: buscador + accesos rápidos; todo lo demás se pliega en «Filtros»
            $quick = array_unique(['', 'activos', 'inactivos', 'sinfoto', 'sinprecio', isset($tabs[$filters['estado']]) ? $filters['estado'] : '']);
            $inFold = array_filter(array_diff_key($filters, ['q' => 1, 'estado' => 1]), fn($v, $k) => $v !== '' && !($k === 'stock' && $v === 'sin'), ARRAY_FILTER_USE_BOTH);
            $stockUrl = '/admin/products?' . http_build_query(['stock' => $filters['stock'] === 'sin' ? '' : 'sin'] + $baseFilters);
        ?>
        <section class="v2-card">
        <?php endif; ?>
        <?php if (!$ui2): ?>
        <div class="prod-tabs">
            <?php foreach ($tabs as $key => [$label, $n]): ?>
                <a href="<?= e($tabUrl($key)) ?>" class="<?= $filters['estado'] === $key ? 'active' : '' ?>">
                    <?= $label ?><?= $n !== null ? ' (' . number_format((int) $n) . ')' : '' ?>
                </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <form action="/admin/products" method="GET" class="prod-filters">
            <?php if (!$ui2): ?><input type="hidden" name="estado" value="<?= e($filters['estado']) ?>"><?php endif; ?>

            <?php if ($filters['genero'] !== ''): ?>
                <input type="hidden" name="genero" value="<?= e($filters['genero']) ?>">
                <span class="cell-muted">Género: <strong><?= e(ucfirst($filters['genero'])) ?></strong></span>
            <?php endif; ?>
            <input type="text" name="q" value="<?= e($filters['q']) ?>" placeholder="Código, nombre, marca, color o carpeta…" title="Varias palabras en cualquier orden, ej.: poedagar dama dorado" class="form-input" style="min-width:260px;">
            <?php if ($ui2): ?>
            <button type="submit" class="btn btn-sm btn-primary">Buscar</button>
            <?php if ($baseFilters): ?><a href="/admin/products" class="btn btn-sm btn-secondary">Limpiar</a><?php endif; ?>
            <nav class="v2-chips" aria-label="Accesos rápidos">
                <?php foreach ($quick as $key): ?>
                    <a class="v2-chip<?= $filters['estado'] === $key ? ' on' : '' ?>" href="<?= e($tabUrl($key)) ?>"<?= $filters['estado'] === $key ? ' aria-current="true"' : '' ?>><?= $tabs[$key][0] ?><?= $tabs[$key][1] !== null ? ' <b>' . number_format((int) $tabs[$key][1], 0, '.', ',') . '</b>' : '' ?></a>
                <?php endforeach; ?>
                <a class="v2-chip<?= $filters['stock'] === 'sin' ? ' on' : '' ?>" href="<?= e($stockUrl) ?>">Sin stock</a>
            </nav>
            <details class="prod-fold"<?= $inFold ? ' open' : '' ?>>
            <summary class="v2-chip">Filtros<?= $inFold ? ' <b>' . count($inFold) . '</b>' : '' ?></summary>
            <div class="prod-fold-in">
            <select name="estado" class="form-input" onchange="this.form.submit()" aria-label="Mostrar">
                <?php foreach ($tabs as $key => [$label]): ?><option value="<?= e($key) ?>" <?= $filters['estado'] === $key ? 'selected' : '' ?>>Mostrar: <?= $label ?></option><?php endforeach; ?>
            </select>
            <?php endif; ?>
            <select name="marca" class="form-input" onchange="this.form.submit()">
                <option value="">Todas las marcas</option>
                <?php foreach ($brands as $b): ?>
                    <option value="<?= e($b['brand']) ?>" <?= $filters['marca'] === $b['brand'] ? 'selected' : '' ?>><?= e($b['brand']) ?> (<?= $b['n'] ?>)</option>
                <?php endforeach; ?>
            </select>
            <select name="categoria" class="form-input" onchange="this.form.submit()">
                <option value="">Todas las categorías</option>
                <?php foreach ($categories as $c): ?>
                    <option value="<?= e($c['category']) ?>" <?= $filters['categoria'] === $c['category'] ? 'selected' : '' ?>><?= e($c['category']) ?> (<?= $c['n'] ?>)</option>
                <?php endforeach; ?>
                <?php if ($sinCategoria): ?>
                    <option value="__sin__" <?= $filters['categoria'] === '__sin__' ? 'selected' : '' ?>>Sin categoría KYTE (<?= $sinCategoria ?>)</option>
                <?php endif; ?>
            </select>
            <?php if ($folders): ?>
            <select name="carpeta" class="form-input" onchange="this.form.submit()" style="max-width:260px;">
                <option value="">Todas las carpetas</option>
                <?php foreach ($folders as $fo): ?>
                    <option value="<?= e($fo['id']) ?>" <?= $filters['carpeta'] === $fo['id'] ? 'selected' : '' ?>><?= e($fo['label']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <input type="text" name="contiene" value="<?= e($filters['contiene']) ?>" placeholder="Contiene la palabra…" title="En el nombre del producto o del archivo en Drive" class="form-input" style="width:170px;">
            <select name="oprecio" class="form-input" onchange="this.form.submit()" title="Se combina con el orden por código">
                <?php foreach (['' => 'Precio: sin ordenar', 'desc' => 'Precio: mayor → menor', 'asc' => 'Precio: menor → mayor'] as $ov => $ol): ?>
                    <option value="<?= e($ov) ?>" <?= $filters['oprecio'] === $ov ? 'selected' : '' ?>><?= e($ol) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="ocodigo" class="form-input" onchange="this.form.submit()" title="Con precio elegido, ordena los de igual precio">
                <?php foreach (['' => 'Código: sin ordenar', 'asc' => 'Código: A → Z', 'desc' => 'Código: Z → A'] as $ov => $ol): ?>
                    <option value="<?= e($ov) ?>" <?= $filters['ocodigo'] === $ov ? 'selected' : '' ?>><?= e($ol) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="stock" class="form-input" onchange="this.form.submit()" title="Stock SYS o STOCK de la Hoja master">
                <?php foreach (['' => 'Stock: todos', 'con' => 'Con stock', 'sin' => 'Sin stock (0)'] as $ov => $ol): ?>
                    <option value="<?= e($ov) ?>" <?= $filters['stock'] === $ov ? 'selected' : '' ?>><?= e($ol) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="pmin" value="<?= e($filters['pmin']) ?>" inputmode="numeric" placeholder="Precio desde $" class="form-input prod-price-f">
            <input type="text" name="pmax" value="<?= e($filters['pmax']) ?>" inputmode="numeric" placeholder="hasta $" class="form-input prod-price-f">
            <button type="submit" class="btn btn-sm btn-primary"><?= $ui2 ? 'Aplicar' : 'Buscar' ?></button>
            <?php if ($baseFilters && !$ui2): ?><a href="/admin/products" class="btn btn-sm btn-secondary">Limpiar</a><?php endif; ?>
            <?php if ($ui2): ?></div></details><?php endif; ?>
        </form>

        <?php if ($total > 0): ?>
            <div class="prod-sum" style="display:flex; align-items:center; gap:0.75rem; flex-wrap:wrap; margin-bottom:0.75rem;">
                <strong><?= number_format($total) ?> productos<?= isset($tabs[$filters['estado']]) && $filters['estado'] !== '' ? ' · ' . e($tabs[$filters['estado']][0]) : '' ?></strong>
                <a class="btn btn-sm btn-<?= $ui2 ? 'secondary' : 'primary' ?>" href="/admin/products?<?= e(http_build_query($baseFilters + ['descargar' => 'xlsx'])) ?>"
                   title="Toda la lista de este filtro, no solo esta página">⬇ Descargar Excel</a>
                <?php if ($ui2 && kyteInventoryEnabled()): ?>
                    <a class="btn btn-sm btn-secondary" href="/vender?<?= e(http_build_query(array_filter(['v' => 'productos', 'modo' => 'inventario', 'q' => $filters['q']], 'strlen'))) ?>">📍 Ubicaciones y conteo</a>
                <?php endif; ?>
                <span class="view-switch" role="group" aria-label="Ver como">
                    <button type="button" data-view="lista" onclick="setView('lista')">☰ Lista</button>
                    <button type="button" data-view="grilla" onclick="setView('grilla')">▦ Grilla</button>
                </span>
            </div>
        <?php endif; ?>

        <?php if (empty($products)): ?>
            <div class="empty-state">
                <div class="empty-icon">📦</div>
                <h3>Sin productos</h3>
                <p><?= $summary['total'] ? 'Ningún producto coincide con el filtro.' : 'Sincroniza la hoja maestra para traer el catálogo.' ?></p>
                <?php if (!$summary['total']): ?><a href="/admin/sync" class="btn btn-primary" style="margin-top:1rem;">🔄 Sincronizar</a><?php endif; ?>
            </div>
        <?php else: ?>
            <div class="bulk-bar"<?= $canActive ? '' : ' style="display:none"' ?>>
                <span id="bulkCount" class="muted">Marca productos para activarlos o desactivarlos juntos.</span>
                <button type="button" class="link" id="bulkAllBtn" onclick="selectAllFilter()" style="display:none;">
                    Seleccionar los <?= number_format($total) ?> del filtro
                </button>
                <span class="bulk-spacer" style="flex:1;"></span>
                <button type="button" class="btn btn-sm btn-primary" onclick="bulkSet(1)">✅ Activar</button>
                <button type="button" class="btn btn-sm btn-secondary" onclick="bulkSet(0)">⏸️ Desactivar</button>
            </div>

            <div class="table-wrapper" id="prodView">
                <table class="table prod-table">
                    <thead>
                        <tr>
                            <th style="width:32px;"><input type="checkbox" id="checkPage" onchange="checkPage(this.checked)" title="Seleccionar esta página"></th>
                            <th style="width:108px;"></th>
                            <?php if ($ui2): ?>
                            <th>Producto</th>
                            <th>Categoría</th>
                            <?php else: ?>
                            <th>Código</th>
                            <th>Nombre</th>
                            <th>Marca</th>
                            <th>Color</th>
                            <th>Categoría</th>
                            <?php endif; ?>
                            <th>Precio</th>
                            <th>Stock</th>
                            <th title="Ubicación en bodega (columna UBICACION de la Hoja master)">📍 Ubicación</th>
                            <th style="text-align:center;"><?= $ui2 ? 'Catálogo' : 'Activo' ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $lastCat = null; foreach ($products as $p):
                            $cover = parseStoredCover($p['cover_image_url'], 240);
                            $visible = $p['is_active'] && ($p['in_sheet'] || $p['from_drive']);
                            if ($grouped && ($cat = trim((string) $p['category'])) !== $lastCat): $lastCat = $cat; ?>
                            <tr class="prod-cat"><td colspan="8"><?= e($cat !== '' ? $cat : 'Sin categoría KYTE') ?></td></tr>
                            <?php endif; ?>
                            <tr data-id="<?= (int) $p['id'] ?>" class="<?= $visible ? '' : 'is-off' ?>">
                                <td class="c-check"><input type="checkbox" class="row-check" value="<?= (int) $p['id'] ?>" onchange="updateBulk()"></td>
                                <td class="c-thumb">
                                    <?php if ($cover['url']): ?>
                                        <img class="prod-thumb" src="<?= e($cover['url']) ?>" alt="" loading="lazy" onerror="this.outerHTML='<div class=\'prod-thumb\'>📷</div>'">
                                    <?php else: ?>
                                        <div class="prod-thumb">📷</div>
                                    <?php endif; ?>
                                </td>
                                <?php if ($ui2): ?>
                                <td class="c-name">
                                    <a href="/producto/<?= urlencode($p['sku']) ?>" target="_blank"><?= e($p['name'] !== '' && $p['name'] !== null ? $p['name'] : $p['sku']) ?></a>
                                    <small>Cód. <b><?= e($p['sku']) ?></b></small>
                                    <?php if (!$p['in_sheet']): ?><div class="tag-out"><?= $p['from_drive'] ? 'Solo Drive (falta en la hoja)' : 'No está en la hoja' ?></div><?php endif; ?>
                                    <div class="cell-muted only-mobile"><?= e(implode(' · ', array_filter([$p['brand'], $p['color'], 'Stock ' . ($p['stock'] ?? '?')]))) ?></div>
                                </td>
                                <td class="c-meta"><?= e($p['category']) ?: '—' ?><small><?= e(implode(' · ', array_filter([$p['brand'], $p['color']]))) ?></small></td>
                                <?php else: ?>
                                <td class="c-sku">
                                    <a href="/producto/<?= urlencode($p['sku']) ?>" target="_blank" style="color:var(--color-primary); font-weight:600; font-family:monospace;"><?= e($p['sku']) ?></a>
                                    <?php if (!$p['in_sheet']): ?><div class="tag-out"><?= $p['from_drive'] ? 'Solo Drive (falta en la hoja)' : 'No está en la hoja' ?></div><?php endif; ?>
                                </td>
                                <td class="c-name">
                                    <?= e($p['name']) ?>
                                    <div class="cell-muted only-mobile"><?= e(implode(' · ', array_filter([$p['brand'], $p['color'], 'Stock ' . ($p['stock'] ?? '?')]))) ?></div>
                                </td>
                                <td class="cell-muted c-meta"><?= e($p['brand']) ?: '—' ?></td>
                                <td class="cell-muted c-meta"><?= e($p['color']) ?: '—' ?></td>
                                <td class="cell-muted c-meta"><?= e($p['category']) ?: '—' ?></td>
                                <?php endif; ?>
                                <td class="c-price">
                                    <?php if ($canPrice): ?>
                                    <div class="price-edit">
                                        <input type="text" inputmode="numeric" class="form-input price-input" value="<?= $p['price_suggested'] > 0 ? number_format((float) $p['price_suggested'], 0, '.', ',') : '' ?>"
                                               placeholder="Sin precio" data-id="<?= (int) $p['id'] ?>" data-old="<?= $p['price_suggested'] > 0 ? number_format((float) $p['price_suggested'], 0, '.', ',') : '' ?>"
                                               onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}" onblur="savePrice(this)" aria-label="Precio de <?= e($p['sku']) ?>">
                                    </div>
                                    <?php else: ?>
                                    <div class="price-edit" title="El precio solo lo cambia la cuenta principal"><?= $p['price_suggested'] > 0 ? e(priceText($p['price_suggested'])) : '' ?></div>
                                    <?php endif; ?>
                                    <div class="price-note">
                                        <?php if ($p['price_manual']): ?>
                                            <span class="tag-manual" title="Hoja master: <?= e(priceText($p['price_sheet'])) ?>">✏️ Editado</span>
                                            <?php if ($canPrice): ?><button type="button" class="link-reset" onclick="resetPrice(<?= (int) $p['id'] ?>, this)" title="Volver al precio de la Hoja master">↩ Hoja</button><?php endif; ?>
                                        <?php elseif (!($p['price_suggested'] > 0)): ?>
                                            <span class="tag-out">Sin precio en tabla</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="cell-muted c-meta c-stock<?= $p['stock'] !== null && (int) $p['stock'] <= 0 ? ' is-out' : '' ?>"><?php if ($canStock && $p['in_sheet']): ?><input type="text" inputmode="numeric" class="form-input stock-input" value="<?= $p['stock'] === null ? '' : (int) $p['stock'] ?>" data-sku="<?= e($p['sku']) ?>" data-old="<?= $p['stock'] === null ? '' : (int) $p['stock'] ?>" placeholder="—" onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}" onblur="saveStock(this)" aria-label="Stock de <?= e($p['sku']) ?>" title="Se guarda en la Hoja master"><?php else: ?><?= $p['stock'] === null ? '—' : (int) $p['stock'] ?><?php endif; ?></td>
                                <td class="c-loc">
                                    <?php if ($p['in_sheet']): ?>
                                        <input type="text" class="form-input loc-input" maxlength="100" value="<?= e((string) $p['location']) ?>" data-code="<?= e($p['sku']) ?>" data-old="<?= e((string) $p['location']) ?>"
                                               placeholder="Sin ubicación" onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}" oninput="this.classList.remove('loc-ok')" onblur="saveLoc(this)" aria-label="Ubicación de <?= e($p['sku']) ?>"> <span class="loc-pencil" aria-hidden="true">✏️</span>
                                    <?php else: ?>
                                        <span class="cell-muted" title="Solo se guarda para productos de la Hoja master">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="c-active" style="text-align:center;">
                                    <label class="toggle-switch" title="<?= $p['is_active'] ? 'Activo' : 'Desactivado' ?>">
                                        <input type="checkbox" <?= $p['is_active'] ? 'checked' : '' ?><?= $canActive ? '' : ' disabled' ?> onchange="toggleOne(this)" aria-label="<?= e($p['sku']) ?> en el catálogo">
                                        <span class="toggle-slider"></span>
                                    </label>
                                    <?php if ($ui2): ?><small class="prod-si"><?= $p['is_active'] ? 'Sí' : 'No' ?></small><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($totalPages > 1): ?>
                <div class="pagination">
                    <?php
                    $pages = array_unique(array_filter(
                        [1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $totalPages],
                        fn($n) => $n >= 1 && $n <= $totalPages
                    ));
                    sort($pages);
                    $prev = 0;
                    foreach ($pages as $i):
                        if ($i - $prev > 1): ?><span>…</span><?php endif;
                        $prev = $i;
                        $url = '/admin/products?' . http_build_query($baseFilters + ['page' => $i]);
                        if ($i === $page): ?>
                            <span class="current"><?= $i ?></span>
                        <?php else: ?>
                            <a href="<?= e($url) ?>"><?= $i ?></a>
                        <?php endif;
                    endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($ui2): ?></section><?php endif; ?>
    </main>

    <div class="toast-container" id="toast-container"></div>

    <script src="/assets/js/location_edit.js?v=<?= APP_VERSION ?>"></script>
    <script>
        const CSRF = '<?= csrfToken() ?>';
        const FILTERS = <?= json_encode($filters, JSON_UNESCAPED_UNICODE) ?>;
        const TOTAL = <?= (int) $total ?>;
        const UI2 = <?= $ui2 ? 'true' : 'false' ?>;
        function setView(v) {
            const box = document.getElementById('prodView');
            if (box) box.classList.toggle('prod-grid', v === 'grilla');
            document.querySelectorAll('.view-switch button').forEach(b => b.classList.toggle('on', b.dataset.view === v));
            try { localStorage.setItem('prodView', v); } catch (e) {}
        }
        setView((() => { try { return localStorage.getItem('prodView') || 'lista'; } catch (e) { return 'lista'; } })());
        let allFilter = false; // true = la acción va a todos los del filtro, no solo a los marcados

        function showToast(msg, type = 'success', undo = null) {
            const t = document.createElement('div');
            t.className = `toast ${type}`;
            t.textContent = msg;
            if (undo) {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'toast-undo';
                b.textContent = 'Deshacer';
                b.onclick = () => { t.remove(); undo(); };
                t.appendChild(b);
            }
            document.getElementById('toast-container').appendChild(t);
            setTimeout(() => t.remove(), undo ? 8000 : 4000);
        }

        function checkedIds() {
            return [...document.querySelectorAll('.row-check:checked')].map(c => c.value);
        }

        function updateBulk() {
            const n = checkedIds().length;
            const all = document.querySelectorAll('.row-check').length;
            const label = document.getElementById('bulkCount');
            const allBtn = document.getElementById('bulkAllBtn');
            if (allFilter) {
                label.textContent = `Seleccionados los ${TOTAL.toLocaleString('en-US')} productos del filtro.`;
                allBtn.style.display = 'none';
            } else {
                label.textContent = n ? `${n} seleccionado${n === 1 ? '' : 's'}.` : 'Marca productos para activarlos o desactivarlos juntos.';
                allBtn.style.display = (n === all && TOTAL > all) ? '' : 'none';
            }
            document.getElementById('checkPage').checked = n > 0 && n === all;
        }

        function checkPage(on) {
            document.querySelectorAll('.row-check').forEach(c => c.checked = on);
            allFilter = false;
            updateBulk();
        }

        function selectAllFilter() {
            allFilter = true;
            updateBulk();
        }

        async function setActive(active, body) {
            body.append('active', active ? '1' : '0');
            const resp = await fetch('/admin/products/active', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': CSRF },
                body
            });
            const data = await resp.json();
            if (!data.ok) throw new Error(data.error || 'Error al guardar');
            return data;
        }

        async function bulkSet(active) {
            const body = new FormData();
            let count;
            if (allFilter) {
                body.append('all', '1');
                Object.entries(FILTERS).forEach(([k, v]) => body.append(k, v));
                count = TOTAL;
            } else {
                const ids = checkedIds();
                if (!ids.length) { showToast('Marca al menos un producto', 'info'); return; }
                body.append('ids', ids.join(','));
                count = ids.length;
            }
            if (!active && !confirm(`¿Seguro que quieres quitar ${count === 1 ? 'este producto' : count.toLocaleString('en-US') + ' productos'} del catálogo?`)) return;
            if (active && count > 50 && !confirm(`¿Activar ${count.toLocaleString('en-US')} productos?`)) return;
            try {
                const data = await setActive(active, body);
                showToast(data.message);
                setTimeout(() => location.reload(), 600);
            } catch (e) {
                showToast(e.message || 'Error de conexión', 'error');
            }
        }

        async function postPrice(body) {
            const resp = await fetch('/admin/products/price', { method: 'POST', headers: { 'X-CSRF-TOKEN': CSRF }, body });
            const data = await resp.json();
            if (!data.ok) throw new Error(data.error || 'Error al guardar');
            return data;
        }

        // Stock (permiso «Stock»): escribe primero la Hoja master y luego el visor.
        async function saveStock(input) {
            const val = input.value.trim().replace(/[.,\s]/g, '');
            if (val === input.dataset.old) { input.value = val; return; }
            if (!/^\d{1,6}$/.test(val)) { input.value = input.dataset.old; showToast('Escribe el stock en números enteros (0 o más).', 'error'); return; }
            const body = new FormData();
            body.append('sku', input.dataset.sku);
            body.append('stock', val);
            input.classList.add('saving');
            try {
                const r = await fetch('/admin/products/stock', { method: 'POST', body, credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': CSRF, Accept: 'application/json' } });
                const data = await r.json().catch(() => ({}));
                if (!r.ok || !data.ok) throw new Error(data.error || 'No se pudo guardar el stock');
                input.value = input.dataset.old = String(data.stock);
                input.classList.add('saved');
                input.closest('td').classList.toggle('is-out', data.stock <= 0);
                showToast(data.message);
            } catch (e) {
                input.value = input.dataset.old;
                showToast(e.message || 'Error de conexión', 'error');
            } finally {
                input.classList.remove('saving');
            }
        }

        async function savePrice(input) {
            const val = input.value.trim();
            if (val === input.dataset.old) return;
            if (val === '') { input.value = input.dataset.old; showToast('Para quitar el cambio usa «↩ Hoja».', 'info'); return; }
            const body = new FormData();
            body.append('id', input.dataset.id);
            body.append('price', val);
            input.classList.add('saving');
            try {
                const data = await postPrice(body);
                input.value = input.dataset.old = data.price > 0 ? Math.round(data.price).toLocaleString('en-US') : '';
                input.classList.add('saved');
                const note = input.closest('td').querySelector('.price-note');
                note.innerHTML = '<span class="tag-manual">✏️ Editado</span> <button type="button" class="link-reset" title="Volver al precio de la Hoja master">↩ Hoja</button>';
                note.querySelector('button').onclick = function () { resetPrice(input.dataset.id, this); };
                showToast(data.message);
            } catch (e) {
                input.value = input.dataset.old;
                showToast(e.message || 'Error de conexión', 'error');
            } finally {
                input.classList.remove('saving');
            }
        }

        async function resetPrice(id, btn) {
            const body = new FormData();
            body.append('id', id);
            body.append('reset', '1');
            try {
                const data = await postPrice(body);
                const td = btn.closest('td');
                const input = td.querySelector('.price-input');
                input.value = input.dataset.old = data.price > 0 ? Math.round(data.price).toLocaleString('en-US') : '';
                td.querySelector('.price-note').innerHTML = data.price > 0 ? '' : '<span class="tag-out">Sin precio en tabla</span>';
                showToast(data.message);
            } catch (e) {
                showToast(e.message || 'Error de conexión', 'error');
            }
        }

        // Ubicación: mismo guardado que Pedidos bodega (escribe primero la Hoja master, luego el visor).
        async function saveLoc(input) {
            const val = input.value.trim();
            if (val === input.dataset.old) { input.value = val; return; }
            input.classList.add('saving');
            try {
                input.value = input.dataset.old = await window.kinoSaveLoc(input.dataset.code, val, CSRF);
                input.classList.add('saved', 'loc-ok');
                showToast('📍 Ubicación guardada en la Hoja master');
            } catch (e) {
                input.value = input.dataset.old;
                showToast(e.message || 'Error de conexión', 'error');
            } finally {
                input.classList.remove('saving');
            }
        }

        // Diseño nuevo: cambia al tocar y ofrece «Deshacer» (la vista anterior sigue preguntando antes)
        async function toggleOne(checkbox, undone = false) {
            const row = checkbox.closest('tr');
            const active = checkbox.checked;
            if (!UI2 && !active && !confirm('¿Seguro que quieres quitar este producto del catálogo?')) { checkbox.checked = true; return; }
            checkbox.disabled = true;
            const body = new FormData();
            body.append('ids', row.dataset.id);
            try {
                const data = await setActive(active, body);
                const outOfSheet = !!row.querySelector('.c-name .tag-out, .c-sku .tag-out');
                row.classList.toggle('is-off', !active || outOfSheet);
                checkbox.closest('.toggle-switch').title = active ? 'Activo' : 'Desactivado';
                const si = row.querySelector('.prod-si');
                if (si) si.textContent = active ? 'Sí' : 'No';
                showToast(data.message, 'success', UI2 && !undone ? () => { checkbox.checked = !active; toggleOne(checkbox, true); } : null);
            } catch (e) {
                checkbox.checked = !active;
                showToast(e.message || 'Error de conexión', 'error');
            }
            checkbox.disabled = false;
        }
    </script>
</body>

</html>
