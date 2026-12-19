<?php
/**
 * Hacer pedido (/hacer-pedido, cliente) y Vender (/vender = /pedidos/nuevo, vendedor: $moStaff = true). v2 módulos 3-4.
 * Explorador visual: carpetas con foto → fotos de productos → tocar para agregar (con cantidad); buscador del visor;
 * carrito siempre visible (columna a la derecha, o barra abajo en el celular). Carrito en localStorage; el envío
 * crea el pedido núcleo «recibido». Sin cuenta: nombre + WhatsApp.
 * Vendedor: dentro del marco v2 (menú lateral «Vender»), buscador en el centro y pedido a la derecha.
 */
$moStaff = !empty($moStaff);
if ($moStaff) require_once BASE_DIR . '/src/services/Orders.php';
$moUid = $moStaff ? (int) ((sessionUser()['id'] ?? 0)) : 0;
$moEdit = $moStaff && !empty($moEdit) ? $moEdit : null; // /pedidos/{id}/editar (orders_edit.php)
$cartKey = $moEdit ? 'kinoCarritoEdit_' . (int) $moEdit['id'] : ($moStaff ? 'kinoCarritoVendedor' . ($moUid ? '_' . $moUid : '') : 'kinoCarrito'); // un carrito por cuenta: en un computador compartido no se hereda el del anterior
?>
<?php if ($moStaff):
    $v2 = $moEdit ? ['nav' => 'pedidos', 'title' => 'Editar pedido ' . $moEdit['number'], 'subtitle' => 'EN EDICIÓN · cambia productos, cliente, observación o pago y toca «Guardar pedido»']
        : ['nav' => 'vender', 'title' => 'Vender', 'subtitle' => 'Busca con fotos y arma el pedido del cliente'];
    include __DIR__ . '/../admin/partials/v2_start.php'; ?>
<link rel="preconnect" href="https://lh3.googleusercontent.com">
<link rel="stylesheet" href="/assets/css/make_order.css?v=<?= @filemtime(BASE_DIR . '/assets/css/make_order.css') ?>">
<script>window.KINO_CART_KEY = '<?= $cartKey ?>';</script>
<?php else: ?>
<!DOCTYPE html>
<html lang="es"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex, nofollow">
<title>Hacer pedido · Sistema Kino Company SAS V2</title>
<style>body{background:var(--color-bg,#161618);color:var(--color-text,#f5f5f7)}</style>
<link rel="preconnect" href="https://lh3.googleusercontent.com">
<script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
<link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
<link rel="stylesheet" href="/assets/css/make_order.css?v=<?= @filemtime(BASE_DIR . '/assets/css/make_order.css') ?>">
<script>window.KINO_CART_KEY = '<?= $cartKey ?>';</script>
</head><body>
<header class="header"><div class="container header-inner">
    <a href="/" class="logo"><span class="logo-icon">SK</span> Sistema Kino Company SAS V2</a>
    <div style="display:flex;gap:.4rem;align-items:center">
        <?= pedidosHeaderBtn() ?>
    </div>
</div></header>
<?php endif; ?>
<<?= $moStaff ? 'div class="mo-wrap mo-v2"' : 'main class="mo-wrap"' ?>>
    <section class="mo-card" id="moDone" hidden>
        <h2>✅ Pedido enviado</h2>
        <p class="mo-help">Recibimos el pedido <b id="moDoneId"></b>. <?= $moStaff ? 'Ya está en «Recibido».' : 'Te contactaremos por WhatsApp para confirmarlo.' ?></p>
        <a class="btn btn-primary" href="<?= $moStaff ? '/pedidos' : '/buscar' ?>"><?= $moStaff ? 'Ver pedidos' : 'Seguir viendo el catálogo' ?></a>
        <button type="button" class="btn btn-secondary" id="moEditLast" hidden>✏️ Editar este pedido</button>
        <a class="btn btn-secondary" href="" onclick="location.reload();return false"><?= $moStaff ? 'Hacer otro' : 'Hacer otro pedido' ?></a>
    </section>

    <div class="mo-banner" id="moMine" hidden></div>
    <?php if ($moEdit): ?><div class="mo-banner">✏️ <b>EN EDICIÓN</b> · Pedido <b><?= e($moEdit['number']) ?></b>. Guardar no cambia la etapa. <a href="/pedidos/<?= (int) $moEdit['id'] ?>" onclick="try{localStorage.removeItem('<?= $cartKey ?>')}catch(e){}">Descartar cambios y volver</a></div><?php endif; ?>
    <div class="mo-grid" id="moWork">
        <div class="mo-browse">
            <?php if (!$moStaff): ?><h1 class="mo-title">🛒 Hacer pedido</h1><?php endif; ?>
            <div class="mo-searchbar"><input type="search" id="moQ" class="mo-input" placeholder="<?= $moStaff ? 'Nombre o código' : 'Buscar por código o nombre (ej. M8363-3)' ?>" autocomplete="off"><?php if ($moStaff): ?><button type="button" class="mo-viewbtn" id="moView" aria-label="Cambiar vista">☰</button><?php endif; ?></div>
            <div class="mo-filters" id="moFilters" aria-label="Filtros">
                <?php if ($moStaff): ?><select id="moCat" class="mo-sel" aria-label="Categoría"><option value="">Todas las categorías</option></select>
                <select id="moMarca" class="mo-sel" aria-label="Marca"><option value="">Todas las marcas</option></select>
                <?php else: ?><select id="moMarca" class="mo-sel" aria-label="Categoría"><option value="">Todas las categorías</option></select><?php endif; ?>
                <span class="mo-chipset" id="moGenero">
                    <button type="button" class="mo-chip" data-g="hombre">Hombre</button>
                    <button type="button" class="mo-chip" data-g="mujer">Mujer</button>
                    <button type="button" class="mo-chip" data-g="unisex">Unisex</button>
                </span>
                <select id="moPrecio" class="mo-sel" aria-label="Precio">
                    <option value="">Cualquier precio</option><option value="0-50000">Hasta $50.000</option><option value="50000-100000">$50.000 – $100.000</option>
                    <option value="100000-200000">$100.000 – $200.000</option><option value="200000-">Más de $200.000</option>
                </select>
                <button type="button" class="mo-chip<?= $moStaff ? ' on' : '' ?>" id="moStock">Solo con stock</button>
                <select id="moOrden" class="mo-sel" aria-label="Ordenar">
                    <option value="">Ordenar: Código A-Z</option><option value="nuevos-desc">Novedades (lo más nuevo)</option><option value="codigo-desc">Código Z-A</option><option value="precio-asc">Precio: menor a mayor</option><option value="precio-desc">Precio: mayor a menor</option>
                </select>
                <button type="button" class="mo-chip mo-clear" id="moClear" hidden>✕ Limpiar filtros</button>
            </div>
            <div class="mo-fchips" id="moChips" hidden></div>
            <nav class="mo-crumbs" id="moCrumbs"></nav>
            <div class="mo-folders" id="moFolders"></div>
            <p class="mo-help" id="moHint"></p>
            <p class="mo-help" id="moInv"></p>
            <div class="mo-items" id="moItems"></div>
            <div class="mo-more" id="moMore" hidden><button type="button" class="btn btn-secondary" id="moMoreBtn">Ver más</button></div>
        </div>

        <aside class="mo-cartbox" id="moCartBox">
            <div class="mo-sheet-head" id="moSheetHead"><b>Tu pedido <span id="moCount"></span></b><span id="moHeadTotal"></span><button type="button" class="mo-close" id="moClose" aria-label="Cerrar">✕</button></div>
            <div class="mo-sheet-body">
                <p class="mo-help" id="moEmpty">Toca una foto para agregarla al pedido.</p>
                <ul class="mo-cart" id="moCart"></ul>
                <?php if ($moStaff): $moMax = Orders::maxDiscount(currentRole()); ?>
                <div class="mo-sums" id="moSums"><div><span id="moUnits"></span><span>Subtotal: <b id="moSub"></b></span></div>
                    <div id="moDiscRow" hidden><span>Descuento</span><span id="moDiscV"></span></div>
                    <?php if (!$moEdit): ?><button type="button" class="mo-link" id="moDiscBtn">Dar descuento</button>
                    <div class="mo-discbox" id="moDiscBox" hidden>
                        <label class="mo-lbl">Descuento fijo $ <input class="mo-input" id="moDiscFix" inputmode="decimal" placeholder="0"></label>
                        <label class="mo-lbl">Descuento por porcentaje % <input class="mo-input" id="moDiscPct" inputmode="decimal" placeholder="0"></label>
                        <p class="mo-err" id="moDiscMsg" hidden></p>
                        <div class="mo-discact"><button type="button" class="btn btn-secondary" id="moDiscCancel">Cancelar</button><button type="button" class="btn btn-primary" id="moDiscOk">Aplicar descuento</button></div>
                    </div><?php endif; ?></div>
                <?php endif; ?>
                <div class="mo-total" id="moTotal" hidden>Total: <b id="moTotalV"></b></div>
                <div id="moForm">
                    <label class="mo-lbl"><?= $moStaff ? 'Nombre del cliente' : 'Nombre' ?> <input class="mo-input" id="moName" maxlength="120" autocomplete="<?= $moStaff ? 'off' : 'name' ?>"<?= $moStaff ? ' list="moCust"' : '' ?>><?php if ($moStaff): ?><datalist id="moCust"></datalist><?php endif; ?></label>
                    <?php if ($moStaff): ?><div class="mo-banner" id="moRepeat" hidden></div><?php endif; ?>
                    <label class="mo-lbl">WhatsApp / teléfono <input class="mo-input" id="moPhone" maxlength="40" inputmode="tel" autocomplete="tel"></label><?php if ($moStaff): ?>
                    <p class="mo-debt" id="moDebt" role="status" hidden></p><?php endif; ?>
                    <?php if ($moStaff): ?><label class="mo-lbl">Forma de pago <select class="mo-input" id="moPay"><option value="">Sin definir</option><?php foreach (Orders::PAY as $k => $v): ?><option value="<?= e($k) ?>"><?= e($v) ?></option><?php endforeach; ?></select></label>
                    <label class="mo-lbl" id="moCashRow" hidden>Valor recibido (efectivo) <input class="mo-input" id="moCash" inputmode="numeric" placeholder="$"></label>
                    <label class="mo-lbl">Entrega (opcional) <input class="mo-input" id="moFee" inputmode="numeric" placeholder="Costo de envío $"></label><?php endif; ?>
                    <label class="mo-lbl"><?= $moStaff ? 'Observación' : 'Nota' ?> (opcional) <textarea class="mo-input" id="moNote" maxlength="500" rows="2"></textarea></label>
                    <?php if ($moStaff): ?><label class="mo-lbl" style="flex-direction:row;gap:.5rem;align-items:center"><input type="checkbox" id="moNoteRec"> Mostrar la observación en el recibo</label><?php endif; ?>
                    <input type="text" id="moWeb" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px">
                    <p class="mo-err" id="moErr" role="alert" hidden></p>
                    <button class="btn btn-primary mo-send" id="moSend" type="button" disabled><?= $moEdit ? 'Guardar pedido' : 'Enviar pedido' ?></button>
                </div>
            </div>
        </aside>
    </div>
    <button type="button" class="mo-bar" id="moBar" hidden><span id="moBarN">0</span> ref. · <b id="moBarT"></b> <span class="mo-bar-go">Ver pedido ›</span></button>
</<?= $moStaff ? 'div' : 'main' ?>>
<script>window.MO_CSRF = '<?= csrfToken() ?>'; window.MO_STAFF = <?= $moStaff ? 'true' : 'false' ?>; window.MO_MAXDISC = <?= $moStaff ? json_encode($moMax ?? 0.0) : '0' ?>; window.MO_EDIT = <?= $moEdit ? json_encode($moEdit, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP) : 'null' ?>;</script>
<script src="/assets/js/cart_badge.js?v=<?= APP_VERSION ?>" defer></script>
<script src="/assets/js/make_order.js?v=<?= @filemtime(BASE_DIR . '/assets/js/make_order.js') ?>" defer></script>
<?php if ($moStaff): include __DIR__ . '/../admin/partials/v2_end.php'; else: ?>
</body></html>
<?php endif; ?>
