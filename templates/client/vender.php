<?php
/**
 * /vender: «Productos» estilo KYTE (menú lateral, buscador, cuadrícula/lista, carrito) con identidad KINO.
 * El carrito vive en el navegador y «Continuar» lo entrega a /lista-pedido (Lista Bodega, Cotización y Pedidos bodega);
 * aquí no se crea otro sistema de pedidos ni se descuenta stock.
 * El admin tiene además el modo Inventario (?modo=inventario) con el mismo buscador.
 */
$admin = isAdminLoggedIn();
$inv = ($_GET['modo'] ?? '') === 'inventario';
if ($inv) requireAdmin();
$menu = [
    ['/vender', 'home', 'Productos', !$inv],
    $admin ? ['/vender?modo=inventario', 'clipboard', 'Inventario', $inv] : null,
    ['/pedidos-alistar', 'clipboard', 'Pedidos bodega', false],
    ['/enviar-catalogo', 'send', 'Enviar fotos', false],
    ['/catalogo-pdf', 'image', 'Catálogo PDF', false],
    ['/extractor', 'receipt', 'Extractor', false],
    ['/mi-seleccion', 'star', 'Mi selección', false],
    ['/', 'folder', 'Catálogo público', false],
    [$admin ? '/admin' : '/admin/login', 'sliders', $admin ? 'Panel admin' : 'Entrar como admin', false],
];
?><!DOCTYPE html>
<html lang="es" data-default-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#fbfbfd">
    <title><?= $inv ? 'Inventario' : 'Productos' ?> · Kino Company</title>
    <link rel="preconnect" href="https://lh3.googleusercontent.com">
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
    <link rel="stylesheet" href="/assets/css/vender.css?v=<?= APP_VERSION ?>">
</head>
<body class="ky<?= $inv ? ' ky-inv' : '' ?>">
<div class="ky-shell">
    <aside class="ky-side" id="kySide">
        <div class="ky-brand"><b>KINO COMPANY S.A.S</b><span>Sistema Kino</span></div>
        <nav aria-label="Menú">
            <?php foreach (array_filter($menu) as [$href, $ico, $label, $on]): ?>
                <a href="<?= $href ?>" class="ky-item<?= $on ? ' on' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= icon($ico) ?><span><?= e($label) ?></span></a>
            <?php endforeach; ?>
        </nav>
    </aside>
    <button type="button" class="ky-scrim" id="kyScrim" aria-label="Cerrar menú" hidden></button>

    <main class="ky-main">
        <header class="ky-top" data-theme-host>
            <button type="button" class="ky-burger" id="kyBurger" aria-label="Abrir menú" aria-controls="kySide" aria-expanded="false">☰</button>
            <h1><?= $inv ? 'Inventario' : 'Productos' ?></h1>
            <span class="ky-total" id="kyTotalN" aria-live="polite"></span>
        </header>

        <div class="ky-tools">
            <div class="ky-searchrow">
                <label class="ky-search"><?= icon('search') ?><input type="search" id="kyQ" placeholder="Código o nombre" autocomplete="off" aria-label="Buscar por código o nombre"></label>
                <button type="button" class="ky-btn2" id="kyFiltersBtn" aria-controls="kyFilters" aria-expanded="false"><?= icon('sliders') ?><span>Filtros</span> <b id="kyNf" hidden></b></button>
                <?php if (!$inv): ?><button type="button" class="ky-btn2" id="kyView" aria-label="Cambiar entre fotos y lista">☰</button><?php endif; ?>
            </div>
            <div class="ky-filters" id="kyFilters" hidden>
                <select data-f="cat" aria-label="Categoría"><option value="">Todas las categorías</option></select>
                <select data-f="marca" aria-label="Marca"><option value="">Todas las marcas</option></select>
                <select data-f="genero" aria-label="Género"><option value="">Todo género</option><option value="hombre">Hombre</option><option value="mujer">Mujer</option><option value="unisex">Unisex</option></select>
                <select data-f="stock" aria-label="Stock"><option value="">Con y sin stock</option><option value="con">Con stock</option><option value="sin">Sin stock</option></select>
                <select data-f="precio" aria-label="Precio"><option value="">Cualquier precio</option><option value="0-50000">Hasta $50.000</option><option value="50000-100000">$50.000 a $100.000</option><option value="100000-200000">$100.000 a $200.000</option><option value="200000-">Más de $200.000</option></select>
                <select data-f="orden" aria-label="Orden"><option value="">Código A-Z</option><option value="codigo-desc">Código Z-A</option><option value="precio-asc">Precio: menor a mayor</option><option value="precio-desc">Precio: mayor a menor</option></select>
                <?php if ($inv): ?>
                <select data-f="foto" aria-label="Fotografía"><option value="">Con y sin foto</option><option value="con">Con foto</option><option value="sin">Sin foto</option></select>
                <select data-f="ubic" aria-label="Ubicación"><option value="">Toda ubicación</option><option value="sin">Sin ubicación</option></select>
                <?php endif; ?>
                <button type="button" class="ky-link" id="kyClear">Limpiar filtros</button>
            </div>
        </div>

        <?php if ($inv): ?>
        <p class="ky-note">El stock es el de la <b>Hoja master</b> y aquí no se edita. La <b>ubicación principal</b> se guarda en la Hoja master. Ubicación secundaria, más ubicaciones, conteo físico y traslados llegan en la fase 2 (se ven desactivados).</p>
        <?php endif; ?>

        <div class="ky-work">
            <section class="ky-list">
                <p class="ky-help" id="kyHint" role="status">Cargando…</p>
                <div class="ky-grid<?= $inv ? ' ky-rows' : '' ?>" id="kyItems"></div>
                <div class="ky-more" id="kyMore" hidden><button type="button" class="ky-btn2" id="kyMoreBtn">Ver más</button></div>
            </section>

            <?php if (!$inv): ?>
            <aside class="ky-cart" id="kyCart" aria-label="Pedido">
                <div class="ky-cart-head"><b>Pedido <span id="kyUnits"></span></b><button type="button" class="ky-link" id="kyEmptyCart" hidden>Vaciar</button><button type="button" class="ky-close" id="kyClose" aria-label="Cerrar">✕</button></div>
                <p class="ky-help" id="kyCartEmpty">Toca una foto para agregarla.</p>
                <ul id="kyLines"></ul>
                <div class="ky-cart-foot">
                    <label>Cliente (opcional)<input id="kyClient" maxlength="120" autocomplete="off"></label>
                    <div class="ky-sum"><span>Total</span><b id="kySum">$0</b></div>
                    <button type="button" class="ky-btn" id="kyGo" disabled>Continuar</button>
                    <small>Sigue a Lista Bodega: PDF, Cotización o Enviar a pedidos bodega.</small>
                </div>
            </aside>
            <?php endif; ?>
        </div>
        <?php if (!$inv): ?><button type="button" class="ky-bar" id="kyBar" hidden><span id="kyBarN"></span><b id="kyBarT"></b><span>Ver pedido ›</span></button><?php endif; ?>
    </main>
</div>
<?php if ($inv): ?><script src="/assets/js/location_edit.js?v=<?= APP_VERSION ?>" data-csrf="<?= e(csrfToken()) ?>" defer></script><?php endif; ?>
<script src="/assets/js/vender.js?v=<?= APP_VERSION ?>" defer></script>
</body>
</html>
