<?php
/**
 * Pedidos bodega (/pedidos-alistar): lista de los pedidos enviados desde Lista Bodega (tabla warehouse_orders).
 * Rojo = falta alistar (abre el checklist /pedido-bodega?id=N); verde = listo (abre para copiar el listado de códigos y cantidades);
 * naranja = facturado: el usuario lo marca a mano en un pedido verde («🧾 Facturado», POST /pedidos-alistar/api/N/facturado {on}); «↩» lo quita.
 * Datos por GET /pedidos-alistar/api. ?nuevo=N resalta el recién enviado.
 * 🗑 Borrar: pide confirmación + contraseña; la valida el servidor (POST /pedidos-alistar/api/N/borrar).
 * Con el diseño nuevo (adminUiV2) va dentro del menú y la lista es la tabla de v2 (drawV2, estilos en v2.css); datos y botones son los mismos.
 */
$woV2 = adminUiV2();
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Pedidos bodega · Sistema Kino V1</title>
    <style>body{background:var(--color-bg,#161618);color:var(--color-text,#f5f5f7)}</style>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
    <style>
        .wo-tabs { display:flex; flex-wrap:wrap; gap:0.5rem; margin-bottom:1rem; }
        .wo-tabs button { min-height:40px; padding:0 1rem; border-radius:99px; border:1px solid #444; background:var(--color-surface,#1c1c1e); color:var(--color-text,#f5f5f7); font-weight:700; cursor:pointer; }
        .wo-tabs button.on { background:#c4a46b; color:#111; border-color:#c4a46b; }
        .wo-item { display:flex; align-items:center; gap:0.8rem; padding:0.9rem 1rem; margin-bottom:0.6rem; border-radius:12px; text-decoration:none; color:inherit;
            border:1px solid; border-left-width:6px; }
        .wo-item.red { border-color:#e0505a88; border-left-color:#e0505a; background:#e0505a14; }
        .wo-item.green { border-color:#3fb95088; border-left-color:#3fb950; background:#3fb95012; }
        .wo-item.orange { border-color:#f0883e88; border-left-color:#f0883e; background:#f0883e14; }
        .wo-item.orange .wo-act { color:#ffa657; }
        .wo-inv { flex:0 0 auto; width:76px; border-radius:12px; border:1px solid #f0883e; background:#f0883e22; color:#ffa657; font-size:0.75rem; font-weight:800; line-height:1.2; cursor:pointer; padding:0.2rem; }
        .wo-inv.undo { border-color:#444; background:var(--color-surface,#1c1c1e); color:var(--color-text-muted,#c8c8d0); }
        .wo-inv:disabled { opacity:0.5; cursor:wait; }
        @media (max-width:600px) { /* celular: el pedido a lo ancho y debajo «Facturado/Quitar» + 🗑, para no apretar el texto */
            .wo-row.has-inv { flex-wrap:wrap; }
            .wo-row.has-inv .wo-item { flex:1 1 100%; }
            .wo-row.has-inv .wo-inv { flex:1; width:auto; min-height:44px; font-size:0.9rem; }
            .wo-row.has-inv .wo-inv br { display:none; }
            .wo-row.has-inv .wo-del { min-height:44px; }
        }
        .wo-item.locked { filter:grayscale(1); opacity:.6; border-color:#8888; border-left-color:#888; background:#8882; }
        .wo-item.mine { box-shadow:0 0 0 2px #4a90e2aa; }
        .wo-item.new { box-shadow:0 0 0 2px #c4a46b; }
        .wo-dot { font-size:1.4rem; }
        h2.wo-sec { font-size:1rem; margin:1.2rem 0 0.6rem; }
        .wo-main { flex:1; min-width:0; }
        .wo-title { font-weight:800; word-break:break-word; }
        .wo-sub { color:var(--color-text-muted,#a0a0b0); font-size:0.85rem; }
        .wo-act { font-weight:800; white-space:nowrap; }
        .wo-item.red .wo-act { color:var(--color-danger); } .wo-item.green .wo-act { color:var(--color-success); }
        .wo-row { display:flex; gap:0.5rem; align-items:stretch; margin-bottom:0.6rem; }
        .wo-row .wo-item { flex:1; margin-bottom:0; min-width:0; }
        .wo-del { flex:0 0 auto; width:48px; border-radius:12px; border:1px solid #444; background:var(--color-surface,#1c1c1e); color:var(--color-danger); font-size:1.2rem; cursor:pointer; }
        .wo-del:hover { border-color:#e0505a; }
        #woDlg { margin:auto; border:1px solid var(--color-surface-3,#2c2c2e); border-radius:14px; background:var(--color-surface,#1c1c1e); color:var(--color-text,#f5f5f7); padding:1.2rem; width:min(92vw, 380px); }
        #woDlg::backdrop { background:#000a; }
        #woDlg input { width:100%; min-height:44px; margin:0.6rem 0; padding:0 0.8rem; border-radius:10px; border:1px solid #444; background:var(--color-bg,#161618); color:var(--color-text,#f5f5f7); font-size:1.1rem; letter-spacing:0.2em; }
        #woDlg .dlg-btns { display:flex; gap:0.5rem; justify-content:flex-end; }
        #woDlg .dlg-btns button { min-height:42px; padding:0 1rem; border-radius:10px; font-weight:800; cursor:pointer; border:1px solid #444; background:var(--color-surface,#1c1c1e); color:var(--color-text,#f5f5f7); }
        #woDlg .dlg-btns .danger { background:#e0505a; border-color:#e0505a; color:#fff; }
        #woDlgErr { color:var(--color-danger); min-height:1.1rem; font-size:0.9rem; }
        .wo-note { color:#e6c76a; min-height:1rem; margin-bottom:0.6rem; }
        .wo-empty { background:var(--color-surface,#1c1c1e); border:1px solid var(--color-surface-3,#2c2c2e); border-radius:12px; padding:1.1rem; color:var(--color-text-muted,#c8c8d0); }
    </style>
</head>

<?php if ($woV2): $adminNav = 'bodega'; include __DIR__ . '/../admin/partials/header.php'; ?>
    <main class="container" style="padding-top:1.5rem; padding-bottom:3rem;">
        <div class="v2-head">
            <h1>Pedidos bodega</h1>
            <a class="btn btn-primary" href="/extractor" title="Lee el PDF del pedido en el Extractor y envíalo con «Lista Bodega»">+ Nuevo pedido</a>
        </div>
        <p id="woNote" class="wo-note" role="status"></p>
        <div class="v2-card">
            <div class="v2-bar">
                <input id="woQ" class="v2-search" type="search" placeholder="Número o cliente" aria-label="Buscar por número o cliente" autocomplete="off">
                <div class="v2-chips" id="woTabs"></div>
            </div>
            <div id="woList"><div class="wo-empty">Cargando…</div></div>
        </div>
        <p class="v2-hint">Alista el pedido y queda en «Listos». Cuando ya lo factures en la otra aplicación, ábrelo y toca «Facturar» al final.</p>
    </main>
<?php else: ?>
<body>
    <header class="header">
        <div class="container header-inner">
            <a href="/" class="logo"><span class="logo-icon">SK</span> Sistema Kino V1</a>
            <?php if (env('KINO_UI_V2', '0') === '1' && !currentUser()): ?><a href="/admin/vista?v=nueva" class="btn btn-sm btn-secondary" style="font-size:0.8rem; padding:0.4rem 0.8rem;">✨ Diseño nuevo</a><?php endif; ?>
            <a href="/extractor" class="btn btn-sm btn-secondary hdr-hide-m" style="font-size:0.8rem; padding:0.4rem 0.8rem;">← Extractor</a>
        </div>
    </header>

    <main class="container" style="padding-top:2rem; padding-bottom:6rem; max-width:900px;">
        <?= breadcrumbs([['Extractor', '/extractor'], ['Pedidos bodega', null]]) ?>
        <h1 style="font-size:1.5rem; margin-bottom:0.4rem;">📋 Pedidos bodega</h1>
        <p class="wo-sub" style="margin-bottom:1rem;">🔴 Falta alistar: tócalo para chequearlo. 🟢 Listo: tócalo para copiar el listado de códigos y cantidades. Cuando ya lo factures en la otra aplicación, toca «🧾 Marcar facturado» y pasa a 🟠.</p>
        <p id="woNote" class="wo-note"></p>
        <div class="wo-tabs" id="woTabs"></div>
        <div id="woList"><div class="wo-empty">Cargando…</div></div>
    </main>
<?php endif; ?>

    <dialog id="woDlg">
        <form id="woDlgForm" method="dialog">
            <strong style="font-size:1.1rem;">🗑 ¿Borrar este pedido?</strong>
            <p id="woDlgTxt" class="wo-sub" style="margin:0.4rem 0 0;"></p>
            <p class="wo-sub" style="margin:0.3rem 0 0;">No se puede deshacer. Escribe la contraseña para confirmar.</p>
            <input id="woDlgPass" type="password" inputmode="numeric" autocomplete="off" placeholder="Contraseña" required>
            <div id="woDlgErr"></div>
            <div class="dlg-btns">
                <button type="button" id="woDlgNo">Cancelar</button>
                <button type="submit" class="danger" id="woDlgOk">Borrar</button>
            </div>
        </form>
    </dialog>
    <script>window.CS_CSRF = '<?= csrfToken() ?>'; window.CS_ADMIN = <?= isAdminLoggedIn() ? 'true' : 'false' ?>;
        window.CS_CAN = <?= json_encode(($u = staffUser()) ? ['edit' => $u['edit'], 'invoice' => $u['invoice'], 'del' => $u['cancel']] : ['edit' => true, 'invoice' => true, 'del' => true]) ?>; // empleado: sus permisos; clave de bodega: como siempre</script>

    <script>
    (function () {
        const $ = (id) => document.getElementById(id);
        const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const when = (t) => t ? new Date(t * 1000).toLocaleString('es-CO', { dateStyle: 'medium', timeStyle: 'short' }) : '';
        const money = (n) => '$' + String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        const qs = new URLSearchParams(location.search), isNew = Number(qs.get('nuevo')) || 0;
        const can = window.CS_CAN;
        let orders = [], tab = ['pendiente', 'listo', 'facturado'].includes(qs.get('tab')) ? qs.get('tab') : 'todos';
        // «Todos» va separado por área: cada quien ve primero la suya (quien solo factura, Facturación); no se oculta ninguna
        const SECS = can.invoice && !can.edit ? ['listo', 'pendiente', 'facturado'] : ['pendiente', 'listo', 'facturado'];
        const SEC_NAME = { pendiente: 'Bodega · por alistar', listo: 'Facturación · listos por facturar', facturado: 'Facturados' };
        // Mismo identificador de celular que usa /pedido-bodega para tomar el pedido
        let DEV = ''; try { DEV = localStorage.getItem('kinoDevice') || ''; } catch (e) { /* sin guardado */ }
        if (!/^[a-f0-9]{32}$/.test(DEV)) DEV = '';
        // Diseño nuevo: buscador, etapas con contador y tabla (en el celular cada pedido es una tarjeta)
        const V2 = <?= $woV2 ? 'true' : 'false' ?>, plain = (s) => String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
        function rowV2(o) {
            const ok = o.status === 'listo', fac = ok && !!o.invoiced, href = '/pedido-bodega?id=' + o.id;
            const st = fac ? ['fac', 'Facturado'] : ok ? ['ok', 'Listo'] : o.checked > 0 ? ['pend', 'Alistando'] : ['pend', 'Por alistar'];
            const info = fac ? (o.invoiced_by ? 'por ' + esc(o.invoiced_by) : '') + (o.who ? (o.invoiced_by ? ' · ' : '') + 'chequeó ' + esc(o.who) : '')
                : ok ? (o.who ? 'chequeó ' + esc(o.who) : '') : o.checked + ' de ' + o.items + ' chequeados';
            const next = !ok ? '<a class="btn btn-sm ' + (can.edit ? 'btn-primary' : 'btn-secondary') + '" href="' + href + '">' + (can.edit ? (o.checked > 0 ? 'Seguir alistando' : 'Alistar') : 'Ver') + '</a>'
                : can.invoice && !fac ? '<a class="btn btn-sm btn-primary" href="' + href + '">Ver y facturar</a>' // «Facturar» está al final del pedido ya alistado (#pbInv)
                : '<a class="btn btn-sm btn-secondary" href="' + href + '">Ver</a>';
            return '<tr data-href="' + href + '" class="st-' + st[0] + (o.id === isNew ? ' new' : '') + '">' +
                '<td class="c-num"><a href="' + href + '">' + esc(o.number || 'Sin número') + '</a></td>' +
                '<td class="c-cli">' + esc(o.client || '—') + '</td>' +
                '<td class="c-st"><span class="v2-stage">' + st[1] + '</span>' + (info ? '<small>' + info + '</small>' : '') + '</td>' +
                '<td class="c-next">' + next + '</td>' +
                '<td class="c-items">' + o.items + '<span> ítems</span></td>' +
                '<td class="c-tot">' + (o.total > 0 ? money(o.total) : '—') + '</td>' +
                '<td class="c-date">' + (fac ? 'Facturado ' + esc(when(o.invoiced)) + '<small>listo ' + esc(when(o.finished)) + '</small>' : ok ? 'Listo ' + esc(when(o.finished))
                    : 'Enviado ' + esc(when(o.created)) + (o.date ? '<small>fecha del pedido ' + esc(o.date) + '</small>' : '')) + '</td>' +
                (can.del ? '<td class="c-del"><button type="button" class="v2-ico" data-del="' + o.id + '" title="Borrar pedido" aria-label="Borrar pedido ' + esc(o.number || '') + '"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M6 6l1 15h10l1-15M10 11v6M14 11v6"/></svg></button></td>' : '') + '</tr>';
        }
        function drawV2() {
            const q = plain($('woQ').value.trim()), hit = q ? orders.filter((o) => plain(o.number + ' ' + o.client).includes(q)) : orders;
            const by = { pendiente: hit.filter((o) => o.status !== 'listo'), listo: hit.filter((o) => o.status === 'listo' && !o.invoiced),
                facturado: hit.filter((o) => o.status === 'listo' && o.invoiced).sort((a, b) => b.invoiced - a.invoiced), todos: hit };
            $('woTabs').innerHTML = [['pendiente', 'Por alistar'], ['listo', 'Listos'], ['facturado', 'Facturados'], ['todos', 'Todos']]
                .map((t) => '<button type="button" data-t="' + t[0] + '" class="v2-chip' + (tab === t[0] ? ' on' : '') + '" aria-pressed="' + (tab === t[0]) + '">' + t[1] + ' <b>' + by[t[0]].length + '</b></button>').join('');
            const cols = can.del ? 8 : 7;
            const body = tab !== 'todos' ? by[tab].map(rowV2).join('')
                : SECS.filter((k) => !q || by[k].length).map((k) => '<tr class="wo-sec"><th colspan="' + cols + '">' + SEC_NAME[k] + ' <b>' + by[k].length + '</b></th></tr>'
                    + (by[k].map(rowV2).join('') || '<tr class="wo-none"><td colspan="' + cols + '">Sin pedidos.</td></tr>')).join('');
            $('woList').innerHTML = by[tab].length
                ? '<table class="v2-table wo-table"><thead><tr><th>Pedido</th><th>Cliente</th><th>Etapa</th><th>Siguiente paso</th><th>Ítems</th><th>Total</th><th>Fecha</th>' + (can.del ? '<th aria-label="Borrar"></th>' : '') + '</tr></thead><tbody>' + body + '</tbody></table>'
                : '<div class="wo-empty">' + (q ? 'Ningún pedido de esta etapa coincide con la búsqueda.' + (hit.length ? ' Mira los números de las otras etapas.' : '')
                    : { pendiente: 'No hay pedidos por alistar.', listo: 'No hay pedidos listos por facturar.', facturado: 'Todavía no hay pedidos facturados.', todos: 'No hay pedidos.' }[tab] + ' Para enviar uno: Extractor → Lista Bodega → «Enviar a pedidos bodega».') + '</div>';
        }
        if (V2) {
            $('woQ').addEventListener('input', draw);
            $('woList').addEventListener('click', (e) => { // toda la fila abre el pedido, menos sus botones y enlaces
                const tr = e.target.closest('tr[data-href]');
                if (tr && !e.target.closest('a, button') && !String(getSelection())) location.href = tr.dataset.href;
            });
        }
        function draw() {
            if (V2) return drawV2();
            const pend = orders.filter((o) => o.status !== 'listo'), done = orders.filter((o) => o.status === 'listo' && !o.invoiced),
                inv = orders.filter((o) => o.status === 'listo' && o.invoiced).sort((a, b) => b.invoiced - a.invoiced);
            $('woTabs').innerHTML = [['pendiente', '🔴 Por alistar (' + pend.length + ')'], ['listo', '🟢 Listos (' + done.length + ')'], ['facturado', '🟠 Facturados (' + inv.length + ')'], ['todos', 'Todos (' + orders.length + ')']]
                .map((t) => '<button type="button" data-t="' + t[0] + '" class="' + (tab === t[0] ? 'on' : '') + '">' + t[1] + '</button>').join('');
            const group = { pendiente: pend, listo: done, facturado: inv, todos: orders };
            const card = (o) => {
                const ok = o.status === 'listo', fac = ok && !!o.invoiced, lk = !ok && o.lock ? o.lock : null, other = !!lk && !lk.mine;
                const title = (o.number ? 'Pedido ' + o.number : 'Pedido sin número') + (o.client ? ' · ' + o.client : '');
                const sub = fac
                    ? '🧾 Facturado ' + esc(when(o.invoiced)) + (o.invoiced_by ? ' por ' + esc(o.invoiced_by) : '') + ' · listo ' + esc(when(o.finished)) + (o.who ? ' · chequeó ' + esc(o.who) : '') + ' · ' + o.items + ' ítems' + (o.total != null ? ' · ' + money(o.total) : '')
                    : ok
                    ? '✅ Listo ' + esc(when(o.finished)) + (o.who ? ' · chequeó ' + esc(o.who) : '') + ' · ' + o.items + ' ítems' + (o.total != null ? ' · ' + money(o.total) : '')
                    : (lk ? (lk.mine ? '🔒 Lo tienes tú · ' : '🔒 Lo está alistando ' + esc(lk.by || 'otro celular') + ' · ') : '') + o.checked + ' de ' + o.items + ' chequeados' + (o.date ? ' · fecha ' + esc(o.date) : '') + ' · enviado ' + esc(when(o.created));
                return '<div class="wo-row' + (ok && can.invoice ? ' has-inv' : '') + '"><a class="wo-item ' + (fac ? 'orange' : ok ? 'green' : 'red') + (o.id === isNew ? ' new' : '') + (other ? ' locked' : lk ? ' mine' : '') + '" href="/pedido-bodega?id=' + o.id + '">' +
                    '<span class="wo-dot">' + (fac ? '🟠' : ok ? '🟢' : '🔴') + '</span><span class="wo-main"><span class="wo-title">' + esc(title) + '</span><br><span class="wo-sub">' + sub + '</span></span>' +
                    '<span class="wo-act">' + (fac ? 'Ver ›' : ok ? 'Verificar ›' : other || !can.edit ? 'Ver ›' : 'Alistar ›') + '</span></a>' +
                    (!can.invoice ? '' : fac ? '<button type="button" class="wo-inv undo" data-inv="' + o.id + '" data-on="0" title="Quitar la marca de facturado (vuelve a verde)">↩<br> Quitar facturado</button>'
                        : ok ? '<button type="button" class="wo-inv" data-inv="' + o.id + '" data-on="1" title="Marcar como facturado (pasa a naranja)">🧾<br> Marcar facturado</button>' : '') +
                    (other && window.CS_ADMIN ? '<button type="button" class="wo-inv undo" data-unlock="' + o.id + '" title="Soltar el pedido para que otra persona lo alistee">🔓<br> Soltar</button>' : '') +
                    (can.del ? '<button type="button" class="wo-del" data-del="' + o.id + '" title="Borrar pedido" aria-label="Borrar pedido">🗑</button>' : '') + '</div>';
            };
            const list = tab !== 'todos' || !orders.length ? group[tab].map(card).join('')
                : SECS.map((k) => '<h2 class="wo-sec">' + SEC_NAME[k] + ' (' + group[k].length + ')</h2>' + (group[k].map(card).join('') || '<p class="wo-sub">Sin pedidos.</p>')).join('');
            $('woList').innerHTML = list || '<div class="wo-empty">' + (tab === 'listo' ? 'No hay pedidos listos por facturar.' : tab === 'facturado' ? 'Todavía no hay pedidos facturados.' : tab === 'pendiente' ? '✅ No hay pedidos por alistar.' : 'No hay pedidos.') +
                ' Para enviar uno: Extractor → Lista Bodega → «📦 Enviar a pedidos bodega».</div>';
        }
        $('woTabs').addEventListener('click', (e) => { const b = e.target.closest('[data-t]'); if (b) { tab = b.dataset.t; draw(); } });
        // Facturado: lo marca el usuario a mano cuando ya facturó en la otra aplicación (verde → naranja; ↩ lo devuelve)
        $('woList').addEventListener('click', (e) => {
            const b = e.target.closest('[data-inv]'); if (!b) return;
            const id = Number(b.dataset.inv), on = b.dataset.on === '1';
            b.disabled = true;
            fetch('/pedidos-alistar/api/' + id + '/facturado', { method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': window.CS_CSRF || '', Accept: 'application/json' },
                body: JSON.stringify({ on }) })
                .then((r) => r.json().catch(() => ({})).then((j) => { if (!r.ok) throw new Error(j.error || 'Error ' + r.status); return j; }))
                .then((j) => { orders = orders.map((x) => x.id === id ? j.order : x); draw();
                    $('woNote').textContent = on ? '🟠 Pedido marcado como facturado (está en «Facturados»).' : '🟢 Se quitó la marca de facturado.'; })
                .catch((err) => { b.disabled = false; $('woNote').textContent = '⚠️ ' + err.message; });
        });
        // Soltar un pedido bloqueado por otra persona (solo administrador; el servidor lo vuelve a comprobar)
        $('woList').addEventListener('click', (e) => {
            const b = e.target.closest('[data-unlock]'); if (!b) return;
            const id = Number(b.dataset.unlock);
            b.disabled = true;
            fetch('/pedidos-alistar/api/' + id + '/soltar?device=' + DEV, { method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': window.CS_CSRF || '', Accept: 'application/json' },
                body: JSON.stringify({ device: DEV, force: true }) })
                .then((r) => r.json().catch(() => ({})).then((j) => { if (!r.ok) throw new Error(j.error || 'Error ' + r.status); return j; }))
                .then((j) => { orders = orders.map((x) => x.id === id ? j.order : x); draw(); $('woNote').textContent = '🔓 Pedido soltado: ya se puede alistar.'; })
                .catch((err) => { b.disabled = false; $('woNote').textContent = '⚠️ ' + err.message; });
        });
        // Borrar: confirmación + contraseña (la valida el servidor)
        const dlg = $('woDlg'); let delId = 0;
        $('woList').addEventListener('click', (e) => {
            const b = e.target.closest('[data-del]'); if (!b) return;
            const o = orders.find((x) => x.id === Number(b.dataset.del)); if (!o) return;
            delId = o.id;
            $('woDlgTxt').textContent = (o.number ? 'Pedido ' + o.number : 'Pedido sin número') + (o.client ? ' · ' + o.client : '') + ' · ' + o.items + ' ítems';
            $('woDlgPass').value = ''; $('woDlgErr').textContent = ''; $('woDlgOk').disabled = false;
            dlg.showModal(); $('woDlgPass').focus();
        });
        $('woDlgNo').addEventListener('click', () => dlg.close());
        $('woDlgForm').addEventListener('submit', (e) => {
            e.preventDefault();
            $('woDlgOk').disabled = true; $('woDlgErr').textContent = '';
            fetch('/pedidos-alistar/api/' + delId + '/borrar', { method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': window.CS_CSRF || '', Accept: 'application/json' },
                body: JSON.stringify({ password: $('woDlgPass').value }) })
                .then((r) => r.json().catch(() => ({})).then((j) => { if (!r.ok) throw new Error(j.error || 'Error ' + r.status); return j; }))
                .then(() => { orders = orders.filter((x) => x.id !== delId); dlg.close(); draw(); $('woNote').textContent = '🗑 Pedido borrado.'; })
                .catch((err) => { $('woDlgErr').textContent = '⚠️ ' + err.message; $('woDlgOk').disabled = false; $('woDlgPass').select(); });
        });
        // Cada 30 s se refresca la lista para ver qué pedidos están en alistamiento (en gris)
        const refreshList = () => fetch('/pedidos-alistar/api?device=' + DEV, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((r) => r.json()).then((j) => { if (Array.isArray(j.orders) && !document.hidden && !dlg.open) { orders = j.orders; draw(); } }).catch(() => {});
        setInterval(refreshList, 30000);
        fetch('/pedidos-alistar/api?device=' + DEV, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((r) => r.json().then((j) => { if (!r.ok) throw new Error(j.error || 'error ' + r.status); return j; }))
            .then((j) => { orders = j.orders || [];
                const n = orders.find((o) => o.id === isNew); if (n && n.status === 'listo') tab = n.invoiced ? 'facturado' : 'listo';
                draw();
                if (isNew) $('woNote').textContent = qs.get('ya') ? 'ℹ️ Ese pedido ya estaba en la lista (resaltado); no se duplicó.' : '✅ Pedido enviado. Queda en «Por alistar» hasta que lo alisten.'; })
            .catch((e) => { $('woList').innerHTML = '<div class="wo-empty">⚠️ No se pudo cargar la lista (' + esc(e.message) + '). Recarga la página.</div>'; });
    })();
    </script>
    <?php $mnavActive = 'enviar'; if (!$woV2) include __DIR__ . '/../partials/mobile_nav.php'; ?>
</body>

</html>
