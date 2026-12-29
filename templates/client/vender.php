<?php
/**
 * /vender: pantallas tipo KYTE con identidad KINO (plan docs/PLAN_KINO_UNIFICADO.md, fase 1).
 *   ?v=vender (por defecto) | productos | pedidos | clientes;  ?v=productos&modo=inventario (admin)
 * DEMOSTRACIÓN: carrito, pedidos y clientes viven solo en este navegador. Inventario (fase 2) guarda ubicaciones y traslados
 * en el servidor (/api/inventario) sin cambiar STOCK de la Hoja master.
 */
$admin = isAdminLoggedIn();
$inv = ($_GET['modo'] ?? '') === 'inventario';
if ($inv) requireAdmin();
$real = !$inv && kyteOrdersEnabled(); // fase 3: pedidos reales, solo con sesión
$user = $real ? kinoUser() : null;
if ($real && !$user) redirect('/vender/entrar');
if ($real) require_once __DIR__ . '/../../src/services/Orders.php';
$titles = ['vender' => 'Vender', 'productos' => 'Productos', 'pedidos' => 'Pedidos', 'clientes' => 'Clientes'];
if ($real && $admin) $titles['vendedores'] = 'Vendedores';
$view = $inv ? 'productos' : (isset($titles[$_GET['v'] ?? '']) ? $_GET['v'] : 'vender');
$list = $view === 'vender' || $view === 'productos'; // vistas con buscador
$nav = ['vender' => 'receipt', 'pedidos' => 'clipboard', 'productos' => 'image', 'clientes' => 'star'];
$more = [
    ['/pedidos-alistar', 'clipboard', 'Pedidos bodega'],
    ['/enviar-catalogo', 'send', 'Enviar fotos'],
    ['/catalogo-pdf', 'image', 'Catálogo PDF'],
    ['/extractor', 'receipt', 'Extractor'],
    ['/', 'folder', 'Catálogo público'],
    [$admin ? '/admin' : '/admin/login', 'sliders', $admin ? 'Panel admin' : 'Entrar como admin'],
];
$title = $inv ? 'Inventario' : $titles[$view];
?><!DOCTYPE html>
<html lang="es" data-default-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#fbfbfd">
    <title><?= e($title) ?> · Sistema Kino V1</title>
    <link rel="preconnect" href="https://lh3.googleusercontent.com">
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
    <link rel="stylesheet" href="/assets/css/vender.css?v=<?= APP_VERSION ?>">
</head>
<body class="ky<?= $inv ? ' ky-inv' : '' ?>" data-view="<?= $view ?>" data-maxdisc="<?= $real ? Orders::maxDiscount($user) : ($admin ? 100 : 10) ?>"<?= $inv || $real ? ' data-csrf="' . e(csrfToken()) . '"' : '' ?><?= $real ? ' data-user="' . (int) $user['id'] . '"' . ($admin ? ' data-admin="1"' : '') . (Orders::can($user, 'edit') ? ' data-edit="1"' : '') . (Orders::can($user, 'cancel') ? ' data-cancel="1"' : '') . (Orders::can($user, 'invoice') ? ' data-invoice="1"' : '') : '' ?>>
<div class="ky-shell">
    <aside class="ky-side" id="kySide">
        <div class="ky-brand"><b>KINO COMPANY S.A.S</b><span>Sistema Kino V1</span></div>
        <nav aria-label="Menú">
            <?php foreach ($nav as $k => $ico): ?>
                <a href="/vender?v=<?= $k ?>" class="ky-item<?= $k === $view ? ' on' : '' ?>"<?= $k === $view ? ' aria-current="page"' : '' ?>><?= icon($ico) ?><span><?= $titles[$k] ?></span></a>
            <?php endforeach; ?>
            <?php if ($real && $admin): ?><a href="/vender?v=vendedores" class="ky-item<?= $view === 'vendedores' ? ' on' : '' ?>"><?= icon('sliders') ?><span>Vendedores</span></a><?php endif; ?>
            <hr>
            <?php foreach ($more as [$href, $ico, $label]): ?>
                <a href="<?= $href ?>" class="ky-item"><?= icon($ico) ?><span><?= e($label) ?></span></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($real && !$admin): ?><form method="POST" action="/vender/salir" class="ky-out-form"><input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>"><button class="ky-link">Salir (<?= e($user['name']) ?>)</button></form><?php endif; ?>
    </aside>
    <button type="button" class="ky-scrim" id="kyScrim" aria-label="Cerrar menú" hidden></button>

    <main class="ky-main">
        <header class="ky-top" data-theme-host>
            <button type="button" class="ky-burger" id="kyBurger" aria-label="Abrir menú" aria-controls="kySide" aria-expanded="false">☰</button>
            <h1><?= e($title) ?></h1>
            <?php if ($inv || !$real): ?><span class="ky-demo"><?= $inv ? 'Modo inventario: tocar la foto solo amplía' : 'Demostración' ?></span><?php endif; ?>
            <span class="ky-total" id="kyTotalN" aria-live="polite"></span>
            <?php if ($view === 'productos' && kyteInventoryEnabled() && $admin): ?>
                <span class="ky-switch">
                    <a href="/vender?v=productos" class="<?= $inv ? '' : 'on' ?>">Catálogo</a><a href="/vender?v=productos&amp;modo=inventario" class="<?= $inv ? 'on' : '' ?>">Inventario</a>
                </span>
            <?php endif; ?>
        </header>

        <?php if ($list): ?>
        <div class="ky-tools">
            <div class="ky-searchrow">
                <label class="ky-search"><?= icon('search') ?><input type="search" id="kyQ" placeholder="<?= $inv ? 'Código, nombre o ubicación' : 'Código o nombre' ?>" autocomplete="off" aria-label="Buscar"></label>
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
                <select data-f="ubic" aria-label="Ubicación"><option value="">Toda ubicación</option><option value="sin">Sin ubicación</option><option value="extra">Con ubicación extra</option></select>
                <select data-f="conteo" aria-label="Conteo"><option value="">Contados y sin contar</option><option value="sin">Sin contar</option></select>
                <select data-f="dif" aria-label="Diferencias"><option value="">Con y sin diferencias</option><option value="1">Con diferencias (reparto ≠ Master)</option></select>
                <input data-f="color" maxlength="50" placeholder="Color" aria-label="Color">
                <?php endif; ?>
                <button type="button" class="ky-link" id="kyClear">Limpiar filtros</button>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($inv): ?>
        <p class="ky-note"><b>Modo inventario.</b> Toca una ubicación para editarla (Enter guarda y pasa a la siguiente, Esc cancela). La principal se guarda en la Hoja master (UBICACION); las extra, en el visor. Editar o trasladar <b>no cambia el stock</b>: solo SYS o un conteo aprobado lo cambian. <a href="/inventario/contar">Contar desde el celular</a> · <a href="/inventario/conteos">Conteos y aprobación</a></p>
        <?php endif; ?>

        <div class="ky-work">
            <?php if ($list): ?>
            <section class="ky-list">
                <p class="ky-help" id="kyHint" role="status">Cargando…</p>
                <div class="ky-grid<?= $inv ? ' ky-rows' : '' ?>" id="kyItems"></div>
                <div class="ky-more" id="kyMore" hidden><button type="button" class="ky-btn2" id="kyMoreBtn">Ver más</button></div>
            </section>
            <?php elseif ($view === 'pedidos'): ?>
            <section class="ky-list"><p class="ky-help">Pedidos de prueba guardados en este navegador. No llegan a bodega ni descuentan stock.</p><div id="kyOrders"></div></section>
            <?php elseif ($view === 'vendedores'): ?>
            <section class="ky-list">
                <form class="ky-newclient" id="kyNewUser">
                    <input name="name" maxlength="120" placeholder="Nombre" aria-label="Nombre" required>
                    <input name="username" maxlength="40" placeholder="Usuario" aria-label="Usuario" autocapitalize="none" required>
                    <input name="password" type="password" minlength="8" placeholder="Clave (mínimo 8)" aria-label="Clave" autocomplete="new-password" required>
                    <button class="ky-btn">Crear vendedor</button>
                </form>
                <div id="kyUsers"></div>
            </section>
            <?php else: ?>
            <section class="ky-list">
                <form class="ky-newclient" id="kyNewClient">
                    <input id="kyNcName" maxlength="120" placeholder="Nombre del cliente" aria-label="Nombre del cliente" required>
                    <input id="kyNcPhone" maxlength="40" placeholder="Teléfono (opcional)" inputmode="tel" aria-label="Teléfono">
                    <button class="ky-btn">Agregar cliente</button>
                </form>
                <div id="kyClients"></div>
            </section>
            <?php endif; ?>

            <?php if ($view === 'vender'): ?>
            <aside class="ky-cart" id="kyCart" aria-label="Carrito">
                <div class="ky-cart-head"><b><span id="kyEditing">Carrito</span> <span id="kyUnits"></span></b><button type="button" class="ky-link" id="kyEmptyCart" hidden>Vaciar</button><button type="button" class="ky-close" id="kyClose" aria-label="Cerrar">✕</button></div>
                <div class="ky-cart-body">
                    <p class="ky-help" id="kyCartEmpty">Toca una foto para agregarla.</p>
                    <ul id="kyLines"></ul>
                    <div class="ky-cart-foot">
                        <label>Cliente<input id="kyClient" list="kyClientList" maxlength="120" autocomplete="off" placeholder="Elegir o escribir"><datalist id="kyClientList"></datalist></label>
                        <label>Descuento %<input id="kyDisc" inputmode="numeric" maxlength="3" placeholder="0"></label>
                        <label>Observación<textarea id="kyNoteText" rows="2" maxlength="500"></textarea></label>
                        <div class="ky-sum ky-small"><span>Subtotal</span><span id="kySub">$0</span></div>
                        <div class="ky-sum ky-small" id="kyDiscRow" hidden><span>Descuento</span><span id="kyDiscV"></span></div>
                        <div class="ky-sum"><span id="kySumLabel">Total</span><b id="kySum">$0</b></div>
                        <p class="ky-warn" id="kyNoPrice" role="status" hidden></p>
                        <button type="button" class="ky-btn" id="kyGo" disabled>Revisar pedido</button>
                    </div>
                </div>
            </aside>
            <?php endif; ?>
        </div>
        <?php if ($view === 'vender'): ?><button type="button" class="ky-bar" id="kyBar" hidden><span id="kyBarN"></span><b id="kyBarT"></b><span>Ver carrito ›</span></button><?php endif; ?>
    </main>
</div>
<nav class="ky-bottom" aria-label="Navegación">
    <?php foreach ($nav as $k => $ico): ?><a href="/vender?v=<?= $k ?>" class="<?= $k === $view ? 'on' : '' ?>"><?= icon($ico) ?><span><?= $titles[$k] ?></span></a><?php endforeach; ?>
</nav>
<dialog class="ky-dlg" id="kyDlg"></dialog>
<?php if ($real): ?><script src="/assets/js/vender_pedidos.js?v=<?= APP_VERSION ?>" defer></script><?php endif; ?>
<script src="/assets/js/vender.js?v=<?= APP_VERSION ?>" defer></script>
</body>
</html>
