/*
 * /vender (plan unificado, fase 1): Vender, Productos, Inventario, Pedidos y Clientes.
 * DEMOSTRACIÓN: carrito, pedidos y clientes van a localStorage (kinoDemo*). Inventario (fase 2) sí guarda en el servidor:
 * ubicaciones, traslados e historial (/api/inventario); nunca cambia STOCK de la Hoja master.
 * Filtros en la URL; la búsqueda es una sola entre Vender, Productos e Inventario; páginas y posición en sessionStorage.
 */
(function () {
    const $ = (id) => document.getElementById(id);
    const view = document.body.dataset.view;
    const inv = document.body.classList.contains('ky-inv');
    let maxDisc = +document.body.dataset.maxdisc || 0;
    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = (n) => '$' + Math.round(n).toLocaleString('en-US');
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

    // Menú propio (celular). Con el diseño nuevo no existe: lo maneja v2_shell.js
    const menu = (open) => {
        if (!$('kyBurger')) return;
        document.body.classList.toggle('ky-menu', open);
        $('kyScrim').hidden = !open;
        $('kyBurger').setAttribute('aria-expanded', String(open));
    };
    $('kyBurger')?.addEventListener('click', () => menu(true));
    $('kyScrim')?.addEventListener('click', () => menu(false));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') { menu(false); document.body.classList.remove('ky-cartopen'); } });

    const real = window.KyReal || null; // fase 3: pedidos, clientes y confirmación en el servidor
    const cartKey = real ? real.keys.cart : 'kinoDemoCarrito', headKey = real ? real.keys.head : 'kinoDemoCabeza';
    let cart = read(cartKey, []).filter((i) => i && i.sku && i.qty > 0);
    let head = read(headKey, {}); // {client, disc, note, editing}
    if (real && head.editing) maxDisc = Math.max(maxDisc, +head.disc || 0); // no bajar solo un descuento ya autorizado
    const clients = () => read('kinoDemoClientes', []);
    const orders = () => read('kinoDemoPedidos', []);
    const resetCart = () => { cart = []; head = {}; forget(cartKey); forget(headKey); };

    if (view === 'pedidos') return real ? real.pedidos(openDlg, dlg) : pedidos();
    if (view === 'clientes') return real ? real.clientes(openDlg, dlg) : clientes();

    // ── Buscador (Vender, Productos, Inventario) ──
    const KEYS = ['q', 'cat', 'marca', 'genero', 'stock', 'precio', 'orden', 'foto', 'ubic', 'color', 'conteo', 'dif'];
    const url = new URLSearchParams(location.search);
    const st = { page: 0, pages: 1, seq: 0 };
    KEYS.forEach((k) => { st[k] = url.get(k) || ''; });
    const meta = {};
    const posKey = 'kinoPos_' + (inv ? 'inv' : view), busKey = 'kinoBusqueda';
    const SHARED = ['q', 'cat', 'marca', 'genero', 'stock', 'precio', 'orden']; // los demás filtros son solo de inventario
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
        if (inv) ['ubic', 'color', 'conteo', 'dif'].forEach((k) => { if (st[k]) p.set(k, st[k]); });
        p.set('p', page);
        return p;
    }
    async function api(p) {
        const r = await fetch('/api/vender?' + p, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.status === 401) { location.href = '/entrar'; }
        if (!r.ok) throw new Error('http ' + r.status);
        return r.json();
    }

    const qtyOf = (sku) => (cart.find((i) => i.sku === sku) || {}).qty || 0;
    const badge = (p) => p.in == null ? '' : '<i class="ky-st ' + (p.in ? 'in' : 'out') + '">' + esc(p.stock != null ? p.stock : (p.in ? 'Disponible' : 'Agotado')) + '</i>';
    const img = (p) => p.cover ? '<img src="' + esc(p.cover) + '" alt="" loading="lazy">' : '<span class="ky-noimg">Sin foto</span>';
    function tile(p) {
        const sell = view === 'vender', q = sell ? qtyOf(p.sku) : 0, code = esc(p.sku);
        const detail = '<a class="ky-detail" href="/producto/' + encodeURIComponent(p.sku) + '">Detalle</a>';
        // Vender (como en v2): tocar la foto suma 1; en el carrito, la cantidad queda sobre la foto (CSS .ky-sell)
        const step = !sell ? detail : q
            ? '<button type="button" data-d="-1" aria-label="' + (q === 1 ? 'Quitar ' + code : 'Menos') + '">' + (q === 1 ? '🗑' : '−') + '</button><input class="ky-qin" inputmode="numeric" value="' + q + '" aria-label="Cantidad de ' + code + '"><button type="button" data-d="1" aria-label="Más">+</button>'
            : '<button type="button" class="ky-add" data-d="1">Agregar</button>';
        return '<article class="ky-tile' + (q ? ' in' : '') + '" data-sku="' + code + '">' +
            '<div class="ky-pic"><button type="button" ' + (sell ? 'data-d="1" aria-label="Agregar ' : 'data-zoom aria-label="Ampliar foto de ') + code + '">' + img(p) + '</button></div>' +
            '<div class="ky-name"><b>' + code + '</b><small>' + esc(p.name) + '</small></div>' +
            '<div class="ky-meta"><span class="ky-price">' + (p.price ? money(p.price) : 'Sin precio') + '</span>' + badge(p) + (sell ? detail : '') + '</div>' +
            '<div class="ky-step">' + step + '</div></article>';
    }
    // Inventario (fase 2): ubicaciones reales con cantidad por estante. La principal es la UBICACION de la Hoja master.
    const fmtDate = (d) => d ? d.slice(8, 10) + '/' + d.slice(5, 7) + ' ' + d.slice(11, 16) : '';
    function locField(l, kind, sku) {
        const val = l ? l.location : '';
        const qty = l && l.qty != null ? '<i class="ky-lq" title="' + (l.counted_at ? 'Contado ' + esc(fmtDate(l.counted_at)) : 'Por traslado') + '">' + l.qty + ' u.</i>' : '';
        return '<span class="ky-locw"><input class="ky-locin" data-kind="' + kind + '" data-old="' + esc(val) + '" data-key="' + esc(l ? l.key : '') + '" data-v="' + (l ? l.version : 0) + '" value="' + esc(val) + '" maxlength="100" placeholder="' + (kind === 'main' ? 'Sin ubicación' : 'Agregar') + '" aria-label="' + (kind === 'main' ? 'Ubicación principal' : 'Ubicación extra') + ' de ' + esc(sku) + '">' + qty + '</span>';
    }
    function locCell(p) {
        const locs = p.locs || [];
        const main = locs.find((l) => l.main) || null;
        const extra = locs.filter((l) => !l.main);
        const last = locs.map((l) => l.counted_at).filter(Boolean).sort().pop();
        const notes = [];
        if (p.porDistribuir != null) notes.push('<b class="ky-out">Por distribuir: ' + (p.porDistribuir > 0 ? '+' : '') + p.porDistribuir + '</b>');
        if (last) notes.push('Último conteo ' + esc(fmtDate(last)));
        return '<div class="ky-cell ky-loc1"><span>Ubicación principal ✎</span>' + (p.inSheet ? locField(main, 'main', p.sku) : '<small>Solo Drive: sin ubicación en Master</small>') + '</div>' +
            '<div class="ky-cell ky-loc2"><span>Ubicación extra ✎</span>' + (extra.length ? extra : [null]).map((l) => locField(l, 'extra', p.sku)).join('') +
            '<button type="button" class="ky-link" data-otra>+ otra</button></div>' +
            '<div class="ky-cell ky-acts"><span>Acción</span><a class="ky-link" href="/inventario/contar?sku=' + encodeURIComponent(p.sku) + '">Contar</a>' +
            (locs.some((l) => l.qty > 0) ? '<button type="button" class="ky-link" data-mover>Trasladar</button>' : '') +
            '<button type="button" class="ky-link" data-hist>Historial</button></div>' +
            (notes.length ? '<small class="ky-locnote">' + notes.join(' · ') + '</small>' : '');
    }
    function row(p) {
        return '<article class="ky-row" data-sku="' + esc(p.sku) + '">' +
            '<button type="button" class="ky-thumb" data-zoom aria-label="Ampliar foto de ' + esc(p.sku) + '">' + img(p) + '</button>' +
            '<div class="ky-name"><b>' + esc(p.sku) + '</b><small>' + esc(p.name) + '</small><small>' + esc([p.color, p.category].filter(Boolean).join(' · ')) + '</small></div>' +
            '<div class="ky-cell ky-stock"><span>Stock Master</span><b class="' + (p.in === false ? 'ky-out' : '') + '">' + (p.stock == null ? 'Sin dato' : p.stock) + '</b></div>' +
            '<div class="ky-locs">' + locCell(p) + '</div><span class="ky-saved" role="status"></span></article>';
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
        // Agrupado por categoría (sin búsqueda): encabezado cada vez que cambia, también entre páginas
        if (page === 1) st.lastCat = null;
        const html = j.items.map((it) => {
            const head = j.grouped && it.category !== st.lastCat ? '<h2 class="ky-cathead">' + esc(it.category || 'Sin categoría KYTE') + '</h2>' : '';
            st.lastCat = it.category;
            return head + draw(it);
        }).join('');
        if (page === 1) $('kyItems').innerHTML = html; else $('kyItems').insertAdjacentHTML('beforeend', html);
        st.page = page; st.pages = j.pages;
        $('kyTotalN').textContent = j.total.toLocaleString('en-US') + (j.total === 1 ? ' referencia' : ' referencias');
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
    function changed(texto) {
        window.kinoPaso('/vender?' + stateQs(), texto);
        syncFilterUi();
        window.scrollTo(0, 0);
        load(1);
    }
    let timer = 0;
    $('kyQ').addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => { st.q = $('kyQ').value.trim(); changed(true); }, 300); });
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

    // Volver a la búsqueda anterior (paso del historial creado por kinoPaso)
    window.addEventListener('popstate', async (e) => {
        const q = new URLSearchParams(location.search);
        KEYS.forEach((k) => { st[k] = q.get(k) || ''; });
        clearTimeout(timer);
        syncFilterUi();
        const antes = e.state || {};
        if (!(await load(1))) return;
        window.scrollTo(0, antes.y || 0);
    });
    // Al volver (otra sección, ficha o recarga) se recupera la búsqueda, las páginas cargadas y la posición.
    window.addEventListener('pagehide', () => {
        try {
            sessionStorage.setItem(posKey, JSON.stringify({ qs: stateQs(), page: st.page, y: window.scrollY }));
            sessionStorage.setItem(busKey, JSON.stringify(Object.fromEntries(SHARED.map((k) => [k, st[k]]))));
        } catch (e) { /* sin almacenamiento */ }
    });
    async function start() {
        let pos = null, bus = null;
        try { pos = JSON.parse(sessionStorage.getItem(posKey)); bus = JSON.parse(sessionStorage.getItem(busKey)); } catch (e) { /* nada guardado */ }
        // Desde el menú se llega sin filtros: se recupera la última búsqueda (la misma en las tres secciones)
        if (!history.state && (pos || bus) && !KEYS.some((k) => st[k])) {
            const q = new URLSearchParams(pos ? pos.qs : '');
            KEYS.forEach((k) => { st[k] = (bus && SHARED.includes(k) ? bus[k] : q.get(k)) || ''; });
            history.replaceState(null, '', '/vender?' + stateQs());
        }
        if (!history.state) history.replaceState({ kinoBusq: 0 }, '');
        syncFilterUi();
        if (!(await load(1))) return;
        if (!pos || pos.qs !== stateQs()) return;
        for (let p = 2; p <= Math.min(pos.page, st.pages, 10); p++) if (!(await load(p))) return;
        window.scrollTo(0, pos.y);
    }
    if ('scrollRestoration' in history) history.scrollRestoration = 'manual';

    // ── Inventario real (fase 2): cada cambio va al servidor con un identificador único (reintentar no duplica) ──
    if (inv) {
        const csrf = document.body.dataset.csrf;
        const uuid = () => (window.crypto && crypto.randomUUID ? crypto.randomUUID() : 'v' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12));
        const rowOf = (sku) => [...document.querySelectorAll('.ky-row')].find((r) => r.dataset.sku === sku);
        const flash = (r, html) => { r.querySelector('.ky-saved').innerHTML = html; };
        async function send(body) {
            const r = await fetch('/api/inventario', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, Accept: 'application/json' }, body: JSON.stringify(body) });
            if (r.status === 401) { location.href = '/entrar'; throw new Error('login'); }
            return { status: r.status, j: await r.json().catch(() => ({})) };
        }
        function repaint(sku, fila) {
            if (!fila || !meta[sku]) return;
            meta[sku].locs = fila.locs; meta[sku].location = fila.main; meta[sku].porDistribuir = fila.porDistribuir;
            const r = rowOf(sku);
            if (r) r.querySelector('.ky-locs').innerHTML = locCell(meta[sku]);
        }
        // Guardando → Guardado | Reintentar (mismo op) | conflicto (se muestra lo que hay ahora)
        async function run(sku, body, focusNext) {
            const r = rowOf(sku);
            flash(r, 'Guardando…');
            let res;
            try { res = await send(body); } catch (e) { res = { status: 0, j: {} }; }
            if (res.status === 200 && res.j.ok) {
                repaint(sku, res.j.fila);
                flash(rowOf(sku), '✓ Guardado' + (res.j.qty ? ': ' + res.j.qty + ' u. de ' + esc(res.j.from) + ' a ' + esc(res.j.to) + ' (total igual)' : ''));
                if (focusNext) focusNext();
                return true;
            }
            if (res.status === 409 || res.status === 400) {
                repaint(sku, res.j.fila);
                flash(rowOf(sku), '<span class="ky-out">' + esc(res.j.error || 'No se pudo guardar') + '</span>');
                return false;
            }
            flash(r, '<span class="ky-out">' + esc(res.j.error || 'Sin conexión.') + '</span> <button type="button" class="ky-link" data-retry>Reintentar</button>');
            r.querySelector('[data-retry]').onclick = () => run(sku, body, focusNext); // mismo op: si ya había llegado, no se repite
            return false;
        }
        const nextInput = (input) => () => {
            const rows = [...document.querySelectorAll('.ky-row')], i = rows.indexOf(input.closest('.ky-row'));
            const n = rows[i + 1] && rows[i + 1].querySelector('.ky-locin[data-kind="' + input.dataset.kind + '"]');
            if (n) n.focus();
        };
        function save(input, advance) {
            const val = input.value.trim(), old = input.dataset.old, sku = input.closest('.ky-row').dataset.sku;
            if (val === old) { if (advance) nextInput(input)(); return; }
            const op = uuid(), next = advance ? nextInput(input) : null;
            if (input.dataset.kind === 'main') return run(sku, { accion: 'principal', op, sku, ubicacion: val, antes: old }, next);
            if (!input.dataset.key) return val ? run(sku, { accion: 'extra', op, sku, ubicacion: val }, next) : null;
            if (!val && !confirm('¿Quitar la ubicación «' + old + '»?')) { input.value = old; return; }
            return run(sku, val ? { accion: 'renombrar', op, sku, de: old, a: val, version: +input.dataset.v } : { accion: 'quitar', op, sku, ubicacion: old, version: +input.dataset.v }, next);
        }
        let enterSave = null;
        $('kyItems').addEventListener('keydown', (e) => {
            const i = e.target;
            if (!i.classList || !i.classList.contains('ky-locin')) return;
            if (e.key === 'Enter') { e.preventDefault(); enterSave = i; save(i, true); }
            if (e.key === 'Escape') { i.value = i.dataset.old; i.blur(); }
        });
        $('kyItems').addEventListener('change', (e) => {
            if (!e.target.classList.contains('ky-locin')) return;
            if (enterSave === e.target) { enterSave = null; return; } // ya lo guardó el Enter
            save(e.target, false);
        });
        $('kyItems').addEventListener('click', async (e) => {
            const r = e.target.closest('.ky-row');
            if (!r) return;
            const sku = r.dataset.sku, p = meta[sku];
            if (e.target.closest('[data-otra]')) {
                const b = e.target.closest('[data-otra]');
                const all = b.parentNode.querySelectorAll('.ky-locin'), last = all[all.length - 1];
                if (!last.value.trim() || !last.dataset.key) { last.focus(); return; }
                b.insertAdjacentHTML('beforebegin', locField(null, 'extra', sku));
                b.previousElementSibling.querySelector('input').focus();
            } else if (e.target.closest('[data-mover]')) {
                const locs = p.locs || [];
                const from = locs.filter((l) => l.qty > 0), opt = (l) => '<option value="' + esc(l.location) + '">' + esc(l.location) + (l.qty != null ? ' (' + l.qty + ' u.)' : '') + '</option>';
                openDlg('<h2>Trasladar ' + esc(sku) + '</h2><p class="ky-help">Cambia el reparto entre estantes. El total (' + esc(p.stock == null ? 'sin dato' : p.stock) + ' en Master) no cambia.</p>' +
                    '<form id="kyMove" class="ky-move"><label>De<select name="de">' + from.map(opt).join('') + '</select></label>' +
                    '<label>A<input name="a" list="kyMoveTo" maxlength="100" required placeholder="Estante destino"><datalist id="kyMoveTo">' + locs.map(opt).join('') + '</datalist></label>' +
                    '<label>Unidades<input name="n" inputmode="numeric" required></label><p class="ky-help" id="kyMoveMsg"></p><button class="ky-btn">Trasladar</button></form>');
                const f = $('kyMove'), op = uuid(); // un op por diálogo: doble toque = un solo traslado
                f.addEventListener('submit', async (ev) => {
                    ev.preventDefault();
                    const n = parseInt(f.n.value, 10), src = from.find((l) => l.location === f.de.value);
                    if (!(n > 0)) { $('kyMoveMsg').textContent = 'Escribe cuántas unidades.'; return; }
                    if (src && n > src.qty) { $('kyMoveMsg').textContent = 'Saldo insuficiente: en ' + src.location + ' hay ' + src.qty + '.'; return; }
                    f.querySelector('button').disabled = true;
                    const okMove = await run(sku, { accion: 'trasladar', op, sku, de: f.de.value, a: f.a.value.trim(), cantidad: n });
                    if (okMove) dlg.close(); else { f.querySelector('button').disabled = false; $('kyMoveMsg').innerHTML = rowOf(sku).querySelector('.ky-saved').innerHTML; }
                });
            } else if (e.target.closest('[data-hist]')) {
                openDlg('<h2>Historial ' + esc(sku) + '</h2><p class="ky-help">Cargando…</p>');
                try {
                    const j = await (await fetch('/api/inventario?historial=' + encodeURIComponent(sku), { credentials: 'same-origin' })).json();
                    const names = { ubicacion: 'Ubicación principal', extra: 'Ubicación extra', renombrar: 'Renombrar', quitar: 'Quitar', traslado: 'Traslado', aprobado: 'Conteo aprobado', separado: 'Conteo separado', conciliado: 'Conciliado con SYS' };
                    dlg.querySelector('.ky-help').outerHTML = j.items.length ? '<ul class="ky-summary">' + j.items.map((h) => '<li><span>' + esc(fmtDate(h.created_at)) + ' · ' + esc(names[h.kind] || h.kind) + (h.from_loc || h.to_loc ? ': ' + esc(h.from_loc || '—') + ' → ' + esc(h.to_loc || '—') : '') + (h.qty != null ? ' · ' + h.qty + ' u.' : '') + (h.detail ? ' · ' + esc(h.detail) : '') + '</span><small>' + esc(h.created_by) + '</small></li>').join('') + '</ul>' : '<p class="ky-help">Sin movimientos todavía.</p>';
                } catch (err) { dlg.querySelector('.ky-help').textContent = 'No se pudo cargar.'; }
            }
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
        if (!store(cartKey, next)) { paintCart(); paintTile(sku); return; }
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
    if (real) real.cartInit(() => head, () => store(headKey, head));
    else $('kyClientList').innerHTML = clients().map((c) => '<option value="' + esc(c.name) + '">' + esc(c.phone || '') + '</option>').join('');
    [['kyClient', 'client'], ['kyDisc', 'disc'], ['kyNoteText', 'note']].forEach(([id, k]) => $(id).addEventListener('input', () => { head[k] = $(id).value; store(headKey, head); paintSums(); }));
    $('kyDisc').addEventListener('change', () => { head.disc = disc() || ''; store(headKey, head); $('kyDisc').value = head.disc; });

    $('kyGo').addEventListener('click', () => {
        const client = (head.client || '').trim();
        if (!client) { alert('Elige o escribe el cliente.'); $('kyClient').focus(); return; }
        const missing = noPrice(cart);
        if (missing.length) { alert('No se puede confirmar: sin precio ' + missing.join(', ') + '.'); return; }
        const d = disc();
        if (real) return real.checkout({ head, items: cart, disc: d, openDlg, dlg, done: resetCart });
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
    window.addEventListener('pageshow', (e) => { if (e.persisted) { cart = read(cartKey, []); head = read(headKey, {}); fillHead(); paintCart(); cart.forEach((i) => paintTile(i.sku)); } });
    fillHead();
    paintCart();
    start();

    // Un código que quedó «Sin precio» en el carrito toma el precio cuando ya exista; el precio ya cotizado no se toca.
    const pend = noPrice(cart);
    if (pend.length) api(new URLSearchParams({ skus: pend.join(',') })).then((j) => {
        const nuevo = Object.fromEntries(j.items.filter((p) => p.price > 0).map((p) => [p.sku, p.price]));
        const next = cart.map((i) => (!(i.price > 0) && nuevo[i.sku] ? Object.assign({}, i, { price: nuevo[i.sku] }) : i));
        if (Object.keys(nuevo).length && store(cartKey, next)) { cart = next; paintCart(); }
    }).catch(() => { /* sigue «Sin precio» y no deja confirmar */ });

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
                if (!store(cartKey, o.items)) return;
                if (!store(headKey, { client: o.client, disc: o.disc || '', note: o.note, editing: o.id })) { store(cartKey, cart); return; }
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
            if (store(headKey, head)) location.href = '/vender?v=vender';
        });
        paint();
    }
})();
