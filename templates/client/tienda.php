<?php
$img = '/assets/img/marcas/';
$ver = APP_VERSION;
$tagline = 'Vista previa · Solo referencias con existencias en Master';
?>
<!DOCTYPE html>
<html lang="es" data-default-theme="light">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#ffffff">
<title>Kino Company · Tienda de relojes</title>
<meta name="description" content="Relojes POEDAGAR, JOEFOX y más. Elige con fotos, agrega a tu pedido y comparte la cotización.">
<meta property="og:title" content="Kino Company · Tienda de relojes"><meta property="og:type" content="website">
<style>body{background:var(--color-bg,#fbfbfd);color:var(--color-text,#1d1d1f)}</style>
<link rel="preconnect" href="https://lh3.googleusercontent.com">
<link rel="preload" as="image" href="<?= $img ?>kino-company.webp">
<script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
<link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
<link rel="stylesheet" href="/assets/css/tienda.css?v=<?= @filemtime(BASE_DIR . '/assets/css/tienda.css') ?>">
</head>
<body class="tn">
<header class="tn-head"><div class="tn-head-in">
    <a class="tn-brand" href="/admin" aria-label="Volver a Administración">
        <img class="tn-logo tn-logo-l" src="<?= $img ?>kino-company.webp?v=<?= $ver ?>" alt="KINO COMPANY" width="720" height="274">
        <img class="tn-logo tn-logo-d" src="<?= $img ?>kino-company-oscuro.webp?v=<?= $ver ?>" alt="" width="720" height="274" aria-hidden="true">
    </a>
    <button class="tn-cartbtn" id="tnCartBtn" type="button" aria-label="Mi cotización"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 7h12l-1 12H7L6 7Z"/><path d="M9 7a3 3 0 0 1 6 0"/></svg><span class="tn-cartlbl">Mi cotización</span><span class="tn-cartt" id="tnCartT"></span><span class="tn-cartn" id="tnCartN" hidden>0</span></button>
</div></header>

<main class="tn-main" id="tnMain">
    <section class="tn-hero" id="tnHero">
        <div class="tn-hero-txt">
            <h1>Las mejores marcas y el mejor respaldo para tu negocio</h1>
            <p class="tn-sub"><?= e($tagline) ?></p>
            <div class="tn-bar" id="tnBarTop">
                <label class="tn-search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m20 20-4-4"/></svg>
                    <input type="search" id="tnQ" placeholder="Buscar por referencia, marca o producto" autocomplete="off" enterkeyhint="search" aria-label="Buscar por referencia, marca o producto"></label>
                <button class="tn-filterbtn" id="tnFilterBtn" type="button" aria-expanded="false" aria-controls="tnFilters"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/></svg><span>Filtros</span><b id="tnFilterN" hidden></b></button>
            </div>
            <div class="tn-filters" id="tnFilters" hidden>
                <select id="tnCat" class="tn-sel" aria-label="Categoría"><option value="">Todas las categorías</option></select>
                <select id="tnMarca" class="tn-sel" aria-label="Marca"><option value="">Todas las marcas</option></select>
                <span class="tn-seg" id="tnGenero" role="group" aria-label="Para">
                    <button type="button" data-g="hombre">Hombre</button><button type="button" data-g="mujer">Mujer</button><button type="button" data-g="unisex">Unisex</button>
                </span>
                <select id="tnPrecio" class="tn-sel" aria-label="Precio">
                    <option value="">Cualquier precio</option><option value="0-50000">Hasta $50,000</option><option value="50000-100000">$50,000 – $100,000</option>
                    <option value="100000-200000">$100.000 – $200.000</option><option value="200000-">Más de $200.000</option>
                </select>
                <select id="tnOrden" class="tn-sel" aria-label="Ordenar">
                    <option value="">Categoría y código</option><option value="precio-asc">Precio: menor a mayor</option><option value="precio-desc">Precio: mayor a menor</option><option value="codigo-desc">Código Z-A</option>
                </select>
                <button type="button" class="tn-link" id="tnClear" hidden>Limpiar</button>
            </div>
            <a class="tn-cta" href="#tnCatalog" id="tnCta">Ver catálogo</a>
        </div>
        <?php if ($hero): ?><figure class="tn-hero-img"><img src="<?= e($hero['url']) ?>" alt="<?= e($hero['alt']) ?>" fetchpriority="high" decoding="async"></figure><?php endif; ?>
    </section>

    <div id="tnBrowse">
        <section class="tn-sec" aria-labelledby="tnCatH">
            <h2 id="tnCatH">Por categoría</h2>
            <nav class="tn-cats" id="tnCats" aria-label="Categorías"></nav>
        </section>
        <section class="tn-sec" aria-labelledby="tnBrandH">
            <h2 id="tnBrandH">Por marca</h2>
            <div class="tn-brands">
                <?php if ($joefoxPhoto): ?><button type="button" class="tn-brand-card" data-marca="JOEFOX">
                    <span class="tn-bc-txt">
                        <img class="tn-bc-logo tn-logo-l" src="<?= $img ?>joefox.webp?v=<?= $ver ?>" alt="JOEFOX" width="640" height="281">
                        <img class="tn-bc-logo tn-logo-d" src="<?= $img ?>joefox-oscuro.webp?v=<?= $ver ?>" alt="" aria-hidden="true" width="640" height="281">
                        <span class="tn-bc-cap">Marca propia de KINO COMPANY</span>
                        <span class="tn-bc-go">Ver colección</span>
                    </span>
                    <?php if ($joefoxPhoto): ?><span class="tn-bc-ph"><img src="<?= e($joefoxPhoto['url']) ?>" alt="" loading="lazy" decoding="async"></span><?php endif; ?>
                </button><?php endif; ?>
                <?php if ($poedagarPhoto): ?><button type="button" class="tn-brand-card tn-bc-dark" data-marca="POEDAGAR">
                    <span class="tn-bc-txt">
                        <img class="tn-bc-logo" src="<?= $img ?>poedagar-blanco.png?v=<?= $ver ?>" alt="POEDAGAR" width="1200" height="887">
                        <span class="tn-bc-cap">KINO es distribuidor exclusivo autorizado de POEDAGAR en Colombia</span>
                        <span class="tn-bc-go">Ver colección</span>
                    </span>
                    <span class="tn-bc-ph"><img src="/assets/img/tienda/poedagar-oro-rosa-card.webp?v=<?= $ver ?>" alt="" loading="lazy" decoding="async"></span>
                </button><?php endif; ?>
            </div>
            <p class="tn-allbrands"><button type="button" class="tn-link" id="tnAllBrands" aria-expanded="false" aria-controls="tnBrandList">Ver todas las marcas</button></p>
            <div class="tn-brandlist" id="tnBrandList" hidden></div>
        </section>
    </div>

    <section class="tn-results" id="tnCatalog" aria-labelledby="tnTitle">
        <nav class="tn-crumbs" id="tnCrumbs" aria-label="Ruta"></nav>
        <div class="tn-headrow"><h2 id="tnTitle">Todos los productos</h2><span id="tnCount"></span></div>
        <div class="tn-chips" id="tnChips" aria-label="Filtros activos" hidden></div>
        <nav class="tn-subs" id="tnSubs" aria-label="Subcategorías" hidden></nav>
        <div class="tn-grid" id="tnGrid" aria-live="polite"></div>
        <p class="tn-empty" id="tnEmpty" hidden>No encontramos productos con esa búsqueda. Prueba con otra referencia o quita filtros.</p>
        <div class="tn-more"><button type="button" class="tn-btn tn-btn-ghost" id="tnMore" hidden>Ver más productos</button></div>
    </section>
</main>

<footer class="tn-foot">
    <b>Kino Company</b> · <?= e($tagline) ?>
    <span>Precios en pesos colombianos (COP). Cotización sin reserva.</span>
</footer>

<button type="button" class="tn-bottombar" id="tnBar" hidden><span id="tnBarN"></span><b id="tnBarT"></b><span class="tn-bar-go">Revisar cotización</span></button>

<dialog class="tn-quick" id="tnQuick" aria-label="Detalle del producto"></dialog>

<div class="tn-scrim" id="tnScrim" hidden></div>
<aside class="tn-drawer" id="tnDrawer" aria-label="Mi cotización" aria-hidden="true" tabindex="-1">
    <div class="tn-dhead"><button type="button" class="tn-back" id="tnBack" aria-label="Volver" hidden><svg viewBox="0 0 24 24"><path d="m15 5-7 7 7 7"/></svg></button>
        <h2 id="tnDTitle">Mi cotización</h2><button type="button" class="tn-x" id="tnClose" aria-label="Cerrar"><svg viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18"/></svg></button></div>

    <div class="tn-dbody">
        <section id="tnS1">
            <p class="tn-note" id="tnCartEmpty">Tu cotización está vacía. Toca «Agregar» en cualquier reloj.</p>
            <ul class="tn-lines" id="tnLines"></ul>
        </section>
    </div>

    <div class="tn-dfoot" id="tnFoot">
        <small>Compartir no registra la venta ni reserva unidades.</small>
        <p class="tn-err" id="tnErr" role="alert" hidden></p>
        <div class="tn-totalrow"><span>Total estimado</span><b id="tnTotal">$0</b></div>
        <button type="button" class="tn-btn tn-btn-primary" id="tnNext" disabled>Compartir por WhatsApp</button>
    </div>
</aside>

<script src="<?= e(assetVersion('/assets/js/volver.js')) ?>" defer></script>
<script src="/assets/js/tienda.js?v=<?= @filemtime(BASE_DIR . '/assets/js/tienda.js') ?>" defer></script>
</body></html>
