/*
 * /vender (plan unificado, fase 1): Vender, Productos, Inventario, Pedidos y Clientes.
 * DEMOSTRACIÓN: todo lo que se guarda va a localStorage (kinoDemo*). Contra el servidor solo se hacen lecturas.
 * Filtros en la URL; páginas cargadas y posición en sessionStorage.
 */
(function () {
    const $ = (id) => document.getElementById(id);
    const view = document.body.dataset.view;
    const inv = document.body.classList.contains('ky-inv');
    const maxDisc = +document.body.dataset.maxdisc || 0;
    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = (n) => '$' + Math.round(n).toLocaleString('es-CO');
    // false = no se guardó (sin espacio o navegación privada): quien llama no debe dar el cambio por hecho
    const store = (k, v) => {
        try { localStorage.setItem(k, JSON.stringify(v)); return true; } catch (e) { alert('No se pudo guardar en este dispositivo (sin espacio o navegación privada). El cambio no se aplicó.'); return false; }
    };
    const forget = (k) => { try { localStorage.removeItem(k); } catch (e) { /* sin almacenamiento */ } };
    const noPrice = (items) => items.filter((i) => !(i.price > 0)).map((i) => i.sku);
    const read = (k, d) => { try { return JSON.parse(localStorage.getItem(k)) ?? d; } catch (e) { return d; } };
    const units = (items) => items.reduce((s, i) => s + i.qty, 0);
    const subtotal = (items) => items.reduce((s, i) => s + i.qty * (i.price || 0), 0);
    const totalOf = (items, disc) => Math.round(subtotal(items) * (1 - disc / 100));
    const nUnits = (n) => n + (n === 1 ? ' unidad' : ' unidades');
    const dlg = $('kyDlg');
    const openDlg = (html) => { dlg.innerHTML = '<button type="button" class="ky-x" data-close aria-label="Cerrar">✕</button>' + html; dlg.showModal(); };
    dlg.addEventListener('click', (e) => { if (e.target === dlg || e.target.closest('[data-close]')) dlg.close(); });

    // Menú (celular)
    const menu = (open) => {
        document.body.classList.toggle('ky-menu', open);
        $('kyScrim').hidden = !open;
        $('kyBurger').setAttribute('aria-expanded', String(open));
    };
    $('kyBurger').addEventListener('click', () => menu(true));
    $('kyScrim').addEventListener('click', () => menu(false));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') { menu(false); document.body.classList.remove('ky-cartopen'); } });

    let cart = read('kinoDemoCarrito', []).filter((i) => i && i.sku && i.qty > 0);
    let head = read('kinoDemoCabeza', {}); // {client, disc, note, editing}
    const clients = () => read('kinoDemoClientes', []);
    const orders = () => read('kinoDemoPedidos', []);
    const resetCart = () => { cart = []; head = {}; forget('kinoDemoCarrito'); forget('kinoDemoCabeza'); };

    if (view === 'pedidos') return pedidos();
    if (view === 'clientes') return clientes();

    // ── Buscador (Vender, Productos, Inventario) ──
    const KEYS = ['q', 'cat', 'marca', 'genero', 'stock', 'precio', 'orden', 'foto', 'ubic'];
    const url = new URLSearchParams(location.search);
    const st = { page: 0, pages: 1, seq: 0 };
    KEYS.forEach((k) => { st[k] = url.get(k) || ''; });
    const meta = {};
    let demo = read('kinoDemoUbic', {}); // {sku: {main, extra: []}}
    const posKey = 'kinoPos_' + (inv ? 'inv' : view);
    const stateQs = () => {
        const p = new URLSearchParams({ v: view });
        if (inv) p.set('modo', 'inventario');
        KEYS.forEach((k) => { if (st[k]) p.set(k, st[k]); });
        return p.toString();
    };
    function apiQs(page) {
        const p = new URLSearchParams();
        if (inv) p.set('modo', 'inventario');
        if (st.q) p.set('q', st.q);
        if (st.cat) p.append('cat[]', st.cat);
        if (st.marca) p.append('marca[]', st.marca);
        ['genero', 'stock', 'foto'].forEach((k) => { if (st[k]) p.set(k, st[k]); });
        if (st.precio) { const [a, b] = st.precio.split('-'); if (+a) p.set('pmin', a); if (b) p.set('pmax', b); }
        if (st.orden) { const [k, d] = st.orden.split('-'); p.set(k === 'precio' ? 'oprecio' : 'ocodigo', d); }
        if (inv) {
            const skus = (f) => Object.keys(demo).filter((s) => f(demo[s]));
            if (st.ubic === 'sin') p.set('ubic', 'sin');
            if (st.ubic === 'extra') p.set('solo', skus((d) => (d.extra || []).length).join(','));
            const t = st.q.toLowerCase();
            if (t) p.set('extra', skus((d) => [d.main].concat(d.extra || []).some((x) => x && x.toLowerCase().includes(t))).join(','));
        }
        p.set('p', page);
        return p;
    }
    async function api(p) {
        const r = await fetch('/api/vender?' + p, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.status === 401) { location.href = '/admin/login'; }
        if (!r.ok) throw new Error('http ' + r.status);
        return r.json();
    }

    const qtyOf = (sku) => (cart.find((i) => i.sku === sku) || {}).qty || 0;
    const badge = (p) => p.in == null ? '' : '<i class="ky-st ' + (p.in ? 'in' : 'out') + '">' + esc(p.stock != null ? p.stock : (p.in ? 'In Stock' : 'Out stock')) + '</i>';
    const img = (p) => p.cover ? '<img src="' + esc(p.cover) + '" alt="" loading="lazy">' : '<span class="ky-noimg">Sin foto</span>';
    function tile(p) {
        const sell = view === 'vender', q = sell ? qtyOf(p.sku) : 0;
        return '<article class="ky-tile' + (q ? ' in' : '') + '" data-sku="' + esc(p.sku) + '">' +
            '<div class="ky-pic"><button type="button" ' + (sell ? 'data-d="1" aria-label="Agregar ' : 'data-zoom aria-label="Ampliar foto de ') + esc(p.sku) + '">' + img(p) + '</button>' +
            (q ? '<span class="ky-q">' + q + '</span>' : '') + '</div>' +
            '<div class="ky-name"><b>' + esc(p.sku) + '</b><small>' + esc(p.name) + '</small></div>' +
            '<div class="ky-meta"><span class="ky-price">' + (p.price ? money(p.price) : 'Sin precio') + '</span>' + badge(p) + '</div>' +
            '<div class="ky-step">' + (!sell ? '' : q
                ? '<button type="button" data-d="-1" aria-label="Menos">−</button><input class="ky-qin" inputmode="numeric" value="' + q + '" aria-label="Cantidad de ' + esc(p.sku) + '"><button type="button" data-d="1" aria-label="Más">+</button>'
                : '<button type="button" class="ky-add" data-d="1">Agregar</button>') +
            '<a class="ky-detail" href="/producto/' + encodeURIComponent(p.sku) + '">Detalle</a></div></article>';
    }
    function locCell(p) {
        const d = demo[p.sku] || {};
        const main = d.main != null ? d.main : p.location;
        const field = (val, idx, label) => '<input class="ky-locin" data-i="' + idx + '" data-old="' + esc(val) + '" value="' + esc(val) + '" maxlength="100" placeholder="' + (idx ? 'Agregar' : 'Sin ubicación') + '" aria-label="' + label + ' de ' + esc(p.sku) + '">';
        const extra = (d.extra || []).length ? d.extra : [''];
        return '<div class="ky-cell ky-loc1"><span>Ubicación principal</span>' + field(main, 0, 'Ubicación principal') + '</div>' +
            '<div class="ky-cell ky-loc2"><span>Ubicación extra</span>' + extra.map((x, i) => field(x, i + 1, 'Ubicación extra')).join('') +
            '<button type="button" class="ky-link" data-otra>+ otra</button></div>';
    }
    function row(p) {
        return '<article class="ky-row" data-sku="' + esc(p.sku) + '">' +
            '<button type="button" class="ky-thumb" data-zoom aria-label="Ampliar foto de ' + esc(p.sku) + '">' + img(p) + '</button>' +
            '<div class="ky-name"><b>' + esc(p.sku) + '</b><small>' + esc(p.name) + '</small><small>' + esc(p.category) + '</small></div>' +
            '<div class="ky-cell ky-stock"><span>Stock Master</span><b class="' + (p.in === false ? 'ky-out' : '') + '">' + (p.stock == null ? 'Sin dato' : p.stock) + '</b></div>' +
            locCell(p) + '<span class="ky-saved" role="status"></span></article>';
    }
    const draw = (p) => (inv ? row(p) : tile(p));

    async function load(page) {
        const my = ++st.seq;
        $('kyHint').textContent = 'Cargando…';
        const p = apiQs(page);
        if (!$('kyFilters').dataset.ready) p.set('facets', '1');
        let j;
        try { j = await api(p); } catch (e) { if (my === st.seq) $('kyHint').textContent = 'No se pudo cargar. Revisa la conexión e intenta de nuevo.'; return false; }
        if (my !== st.seq) return false;
        if (j.facets) facets(j.facets);
        j.items.forEach((it) => { meta[it.sku] = it; });
        const html = j.items.map(draw).join('');
        if (page === 1) $('kyItems').innerHTML = html; else $('kyItems').insertAdjacentHTML('beforeend', html);
        st.page = page; st.pages = j.pages;
        $('kyTotalN').textContent = j.total.toLocaleString('es-CO') + (j.total === 1 ? ' referencia' : ' referencias');
        $('kyHint').textContent = j.total ? '' : 'No hay productos con esa búsqueda.';
        $('kyMore').hidden = page >= j.pages;
        return true;
    }
    function facets(f) {
        $('kyFilters').dataset.ready = '1';
        const fill = (k, list) => {
            const s = document.querySelector('[data-f="' + k + '"]');
            const vals = st[k] && !list.includes(st[k]) ? list.concat(st[k]) : list;
            s.insertAdjacentHTML('beforeend', vals.map((v) => '<option>' + esc(v) + '</option>').join(''));
            s.value = st[k];
        };
        fill('cat', f.categories); fill('marca', f.brands);
    }
    function syncFilterUi() {
        $('kyQ').value = st.q;
        document.querySelectorAll('[data-f]').forEach((s) => { s.value = st[s.dataset.f]; });
        const n = KEYS.filter((k) => k !== 'q' && st[k]).length;
        $('kyNf').hidden = !n; $('kyNf').textContent = n;
    }
    function changed() {
        history.replaceState(null, '', '/vender?' + stateQs());
        syncFilterUi();
        window.scrollTo(0, 0);
        load(1);
    }
    let timer = 0;
    $('kyQ').addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => { st.q = $('kyQ').value.trim(); changed(); }, 300); });
    document.querySelectorAll('[data-f]').forEach((s) => s.addEventListener('change', () => { st[s.dataset.f] = s.value; changed(); }));
    $('kyClear').addEventListener('click', () => { KEYS.forEach((k) => { st[k] = ''; }); changed(); });
    $('kyFiltersBtn').addEventListener('click', () => {
        const box = $('kyFilters'); box.hidden = !box.hidden;
        $('kyFiltersBtn').setAttribute('aria-expanded', String(!box.hidden));
    });
    $('kyMoreBtn').addEventListener('click', () => load(st.page + 1));
    $('kyItems').addEventListener('click', (e) => {
        const z = e.target.closest('[data-zoom]');
        if (!z) return;
        const p = meta[z.closest('[data-sku]').dataset.sku];
        if (p && p.cover) openDlg('<h2>' + esc(p.sku) + '</h2><img class="ky-zoom" src="' + esc(p.cover.replace(/=s\d+$/, '=s1200-rj')) + '" alt="Foto de ' + esc(p.sku) + '">');
    });

    // Al volver (otra sección, ficha o recarga) se recupera la búsqueda, las páginas cargadas y la posición.
    window.addEventListener('pagehide', () => {
        try { sessionStorage.setItem(posKey, JSON.stringify({ qs: stateQs(), page: st.page, y: window.scrollY })); } catch (e) { /* sin almacenamiento */ }
    });
    async function start() {
        let pos = null;
        try { pos = JSON.parse(sessionStorage.getItem(posKey)); } catch (e) { /* nada guardado */ }
        // Desde el menú se llega sin filtros: se recupera la última búsqueda de esta sección
        if (pos && !KEYS.some((k) => st[k])) {
            const q = new URLSearchParams(pos.qs);
            KEYS.forEach((k) => { st[k] = q.get(k) || ''; });
            history.replaceState(null, '', '/vender?' + stateQs());
        }
        syncFilterUi();
        if (!(await load(1))) return;
        if (!pos || pos.qs !== stateQs()) return;
        for (let p = 2; p <= Math.min(pos.page, st.pages, 10); p++) if (!(await load(p))) return;
        window.scrollTo(0, pos.y);
    }
    if ('scrollRestoration' in history) history.scrollRestoration = 'manual';

    // ── Inventario de demostración: ubicaciones en este navegador ──
    if (inv) {
        const flash = (r, text) => { const s = r.querySelector('.ky-saved'); s.textContent = text; };
        const save = (input) => {
            if (input.value.trim() === input.dataset.old) return;
            const r = input.closest('.ky-row'), sku = r.dataset.sku;
            const inputs = [...r.querySelectorAll('.ky-locin')];
            const extra = inputs.slice(1).map((i) => i.value.trim()).filter(Boolean);
            if (new Set([inputs[0].value.trim(), ...extra].map((x) => x.toLowerCase())).size < extra.length + 1) {
                input.value = input.dataset.old; flash(r, 'Ese estante ya está en este producto'); return;
            }
            const next = Object.assign({}, demo, { [sku]: { main: inputs[0].value.trim(), extra } });
            if (!store('kinoDemoUbic', next)) { input.value = input.dataset.old; flash(r, 'No se guardó'); return; }
            demo = next;
            inputs.forEach((i) => { i.dataset.old = i.value.trim(); });
            flash(r, '✓ Guardado (demo)');
        };
        $('kyItems').addEventListener('change', (e) => { if (e.target.classList.contains('ky-locin')) save(e.target); });
        $('kyItems').addEventListener('keydown', (e) => {
            const i = e.target;
            if (!i.classList || !i.classList.contains('ky-locin')) return;
            if (e.key === 'Enter') { e.preventDefault(); i.blur(); }
            if (e.key === 'Escape') { i.value = i.dataset.old; i.blur(); }
        });
        $('kyItems').addEventListener('click', (e) => {
            const b = e.target.closest('[data-otra]');
            if (!b) return;
            const all = b.parentNode.querySelectorAll('.ky-locin'), last = all[all.length - 1];
            if (!last.value.trim()) { last.focus(); return; }
            const n = last.cloneNode();
            n.value = ''; n.dataset.old = ''; n.dataset.i = +last.dataset.i + 1;
            b.before(n); n.focus();
        });
        $('kyDemoReset').addEventListener('click', () => {
            if (!confirm('¿Borrar las ubicaciones de prueba de este navegador?')) return;
            demo = {}; forget('kinoDemoUbic'); load(1);
        });
        start();
        return;
    }

    // ── Fotos / lista ──
    const compact = (on) => { $('kyItems').classList.toggle('ky-compact', on); };
    compact(read('kinoDemoLista', false));
    $('kyView').addEventListener('click', () => { const l = !$('kyItems').classList.contains('ky-compact'); compact(l); store('kinoDemoLista', l); });
    if (view === 'productos') { start(); return; }

    // ── Carrito (Vender) ──
    const disc = () => Math.min(maxDisc, Math.max(0, parseInt(head.disc, 10) || 0));
    function paintTile(sku) {
        const el = document.querySelector('.ky-tile[data-sku="' + CSS.escape(sku) + '"]');
        if (el && meta[sku]) el.outerHTML = tile(meta[sku]);
    }
    function add(sku, d, set) {
        const old = cart.find((i) => i.sku === sku), p = meta[sku];
        if (!old && !p) return;
        const it = Object.assign({}, old || { sku, qty: 0, name: p.name, price: p.price, cover: p.cover });
        it.qty = Math.max(0, Math.min(999, set != null ? set : it.qty + d));
        const next = (old ? cart.map((i) => (i === old ? it : i)) : cart.concat(it)).filter((i) => i.qty > 0);
        if (!store('kinoDemoCarrito', next)) { paintCart(); paintTile(sku); return; }
        cart = next;
        const a = document.activeElement, inTile = a && a.closest && a.closest('.ky-tile'); // no perder el foco del teclado
        paintCart(); paintTile(sku);
        if (inTile && !document.body.contains(a)) { const n = document.querySelector('.ky-tile[data-sku="' + CSS.escape(sku) + '"] .ky-pic button'); if (n) n.focus({ preventScroll: true }); }
    }
    function paintSums() {
        const sub = subtotal(cart), d = disc(), total = totalOf(cart, d);
        $('kySub').textContent = money(sub);
        $('kyDiscRow').hidden = !d;
        $('kyDiscV').textContent = '−' + money(sub - total) + ' (' + d + ' %)';
        const missing = noPrice(cart);
        $('kySum').textContent = money(total);
        $('kySumLabel').textContent = missing.length ? 'Total parcial' : 'Total';
        $('kyNoPrice').hidden = !missing.length;
        $('kyNoPrice').textContent = 'Sin precio: ' + missing.join(', ') + '. Quítalo para confirmar el pedido.';
        $('kyBarT').textContent = money(total) + (missing.length ? ' (parcial)' : '');
    }
    function paintCart() {
        const u = units(cart);
        $('kyLines').innerHTML = cart.map((i) => '<li data-sku="' + esc(i.sku) + '">' + (i.cover ? '<img src="' + esc(i.cover) + '" alt="">' : '<span class="ky-noimg"></span>') +
            '<div class="ky-name"><b>' + esc(i.sku) + '</b><small>' + (i.price ? money(i.price) + ' c/u' : 'Sin precio') + '</small></div>' +
            '<div class="ky-step"><button type="button" data-d="-1" aria-label="Menos">−</button><input class="ky-qin" inputmode="numeric" value="' + i.qty + '" aria-label="Cantidad de ' + esc(i.sku) + '"><button type="button" data-d="1" aria-label="Más">+</button></div></li>').join('');
        $('kyEditing').textContent = head.editing ? 'Editando ' + head.editing : 'Carrito';
        $('kyUnits').textContent = u ? '· ' + nUnits(u) : '';
        $('kyCartEmpty').hidden = cart.length > 0;
        $('kyEmptyCart').hidden = !cart.length && !head.editing;
        $('kyEmptyCart').textContent = head.editing ? 'Cancelar edición' : 'Vaciar';
        $('kyGo').disabled = !cart.length;
        $('kyBar').hidden = !cart.length;
        $('kyBarN').textContent = nUnits(u);
        paintSums();
        if (!cart.length && !head.editing) document.body.classList.remove('ky-cartopen');
    }
    const onStep = (e) => { const b = e.target.closest('button[data-d]'); if (b) add(b.closest('[data-sku]').dataset.sku, +b.dataset.d); };
    const onQty = (e) => { if (e.target.classList.contains('ky-qin')) add(e.target.closest('[data-sku]').dataset.sku, 0, parseInt(e.target.value, 10) || 0); };
    [$('kyItems'), $('kyLines')].forEach((el) => { el.addEventListener('click', onStep); el.addEventListener('change', onQty); });
    $('kyEmptyCart').addEventListener('click', () => {
        if (!confirm(head.editing ? '¿Descartar los cambios de este pedido?' : '¿Vaciar el carrito?')) return;
        const skus = cart.map((i) => i.sku);
        resetCart(); fillHead(); paintCart(); skus.forEach(paintTile);
    });
    $('kyBar').addEventListener('click', () => { document.body.classList.add('ky-cartopen'); $('kyClose').focus(); });
    $('kyClose').addEventListener('click', () => document.body.classList.remove('ky-cartopen'));
    function fillHead() {
        $('kyClient').value = head.client || '';
        $('kyDisc').value = head.disc || '';
        $('kyNoteText').value = head.note || '';
    }
    $('kyClientList').innerHTML = clients().map((c) => '<option value="' + esc(c.name) + '">' + esc(c.phone || '') + '</option>').join('');
    [['kyClient', 'client'], ['kyDisc', 'disc'], ['kyNoteText', 'note']].forEach(([id, k]) => $(id).addEventListener('input', () => { head[k] = $(id).value; store('kinoDemoCabeza', head); paintSums(); }));
    $('kyDisc').addEventListener('change', () => { head.disc = disc() || ''; store('kinoDemoCabeza', head); $('kyDisc').value = head.disc; });

    $('kyGo').addEventListener('click', () => {
        const client = (head.client || '').trim();
        if (!client) { alert('Elige o escribe el cliente.'); $('kyClient').focus(); return; }
        const missing = noPrice(cart);
        if (missing.length) { alert('No se puede confirmar: sin precio ' + missing.join(', ') + '.'); return; }
        const d = disc();
        openDlg('<h2>Resumen del pedido</h2><p><b>' + esc(client) + '</b></p><ul class="ky-summary">' +
            cart.map((i) => '<li><span>' + i.qty + ' × ' + esc(i.sku) + '</span><span>' + money(i.qty * (i.price || 0)) + '</span></li>').join('') +
            '</ul><p>' + nUnits(units(cart)) + ' · Subtotal ' + money(subtotal(cart)) + (d ? ' · Descuento ' + d + ' %' : '') + '</p><p class="ky-big">Total ' + money(totalOf(cart, d)) + '</p>' +
            (head.note ? '<p>' + esc(head.note) + '</p>' : '') +
            '<button type="button" class="ky-btn" id="kyConfirm">' + (head.editing ? 'Guardar cambios' : 'Confirmar pedido de prueba') + '</button>');
        $('kyConfirm').addEventListener('click', () => {
            $('kyConfirm').disabled = true; // una sola vez
            const list = orders(), old = list.find((o) => o.id === head.editing);
            const id = old ? old.id : 'P-' + (list.reduce((m, o) => Math.max(m, +o.id.slice(2) || 0), 0) + 1);
            const order = { id, date: old ? old.date : new Date().toLocaleDateString('es-CO'), client, disc: d, note: (head.note || '').trim(), items: cart };
            if (!store('kinoDemoPedidos', old ? list.map((o) => (o.id === id ? order : o)) : [order].concat(list))) { dlg.close(); return; } // el carrito queda intacto
            if (!clients().some((c) => c.name.toLowerCase() === client.toLowerCase())) store('kinoDemoClientes', clients().concat({ name: client, phone: '' }));
            resetCart();
            location.href = '/vender?v=pedidos&ok=' + encodeURIComponent(id);
        }, { once: true });
    });
    window.addEventListener('pageshow', (e) => { if (e.persisted) { cart = read('kinoDemoCarrito', []); head = read('kinoDemoCabeza', {}); fillHead(); paintCart(); cart.forEach((i) => paintTile(i.sku)); } });
    fillHead();
    paintCart();
    start();

    // ── Pedidos de prueba ──
    function pedidos() {
        const ok = new URLSearchParams(location.search).get('ok');
        const list = orders();
        $('kyOrders').innerHTML = (ok ? '<p class="ky-note" role="status">✓ Pedido de prueba ' + esc(ok) + ' guardado.</p>' : '') + (list.length ? list.map((o) =>
            '<article class="ky-card" data-id="' + esc(o.id) + '"><div><b>' + esc(o.id) + ' · ' + esc(o.client) + '</b><small>' + esc(o.date) + ' · ' + o.items.length + (o.items.length === 1 ? ' referencia' : ' referencias') + ' · ' + nUnits(units(o.items)) + '</small>' +
            '<small>' + o.items.map((i) => i.qty + ' × ' + esc(i.sku)).join(', ') + '</small></div><b>' + money(totalOf(o.items, o.disc)) + '</b><button type="button" class="ky-btn2" data-edit>Editar</button></article>').join('') : '<p class="ky-help">Todavía no hay pedidos de prueba.</p>');
        $('kyOrders').addEventListener('click', (e) => {
            const b = e.target.closest('[data-edit]');
            if (!b) return;
            const o = orders().find((x) => x.id === b.closest('[data-id]').dataset.id);
            if (!o || (cart.length && head.editing !== o.id && !confirm('El carrito actual se reemplaza por este pedido. ¿Continuar?'))) return;
            if (head.editing !== o.id) {
                if (!store('kinoDemoCarrito', o.items)) return;
                if (!store('kinoDemoCabeza', { client: o.client, disc: o.disc || '', note: o.note, editing: o.id })) { store('kinoDemoCarrito', cart); return; }
            }
            location.href = '/vender?v=vender';
        });
    }

    // ── Clientes de prueba ──
    function clientes() {
        const paint = () => {
            const list = clients();
            $('kyClients').innerHTML = list.length ? list.map((c, i) => '<article class="ky-card"><div><b>' + esc(c.name) + '</b><small>' + esc(c.phone || 'Sin teléfono') + '</small></div><button type="button" class="ky-btn2" data-sell="' + i + '">Vender</button></article>').join('') : '<p class="ky-help">Todavía no hay clientes de prueba.</p>';
        };
        $('kyNewClient').addEventListener('submit', (e) => {
            e.preventDefault();
            const name = $('kyNcName').value.trim();
            if (!name) return;
            if (clients().some((c) => c.name.toLowerCase() === name.toLowerCase())) { alert('Ese cliente ya existe.'); return; }
            if (!store('kinoDemoClientes', clients().concat({ name, phone: $('kyNcPhone').value.trim() }))) return;
            e.target.reset(); paint();
        });
        $('kyClients').addEventListener('click', (e) => {
            const b = e.target.closest('[data-sell]');
            if (!b) return;
            head.client = clients()[+b.dataset.sell].name;
            if (store('kinoDemoCabeza', head)) location.href = '/vender?v=vender';
        });
        paint();
    }
})();
