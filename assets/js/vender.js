/* /vender: buscador + productos + carrito (y modo Inventario). Filtros en la URL; páginas cargadas y posición en sessionStorage. */
(function () {
    const $ = (id) => document.getElementById(id);
    const inv = document.body.classList.contains('ky-inv');
    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = (n) => '$' + Math.round(n).toLocaleString('es-CO');
    const store = (k, v) => { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* sin almacenamiento */ } };
    const read = (k, d) => { try { return JSON.parse(localStorage.getItem(k)) ?? d; } catch (e) { return d; } };

    const KEYS = ['q', 'cat', 'marca', 'genero', 'stock', 'precio', 'orden', 'foto', 'ubic'];
    const url = new URLSearchParams(location.search);
    const st = { page: 0, pages: 1, seq: 0 };
    KEYS.forEach((k) => { st[k] = url.get(k) || ''; });
    const meta = {};
    let cart = read('kinoVenta', []).filter((i) => i && i.sku && i.qty > 0);
    const posKey = 'kinoVenderPos' + (inv ? 'Inv' : '');
    const stateQs = () => {
        const p = new URLSearchParams();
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
        ['genero', 'stock', 'foto', 'ubic'].forEach((k) => { if (st[k]) p.set(k, st[k]); });
        if (st.precio) { const [a, b] = st.precio.split('-'); if (+a) p.set('pmin', a); if (b) p.set('pmax', b); }
        if (st.orden) { const [k, d] = st.orden.split('-'); p.set(k === 'precio' ? 'oprecio' : 'ocodigo', d); }
        p.set('p', page);
        return p;
    }
    async function api(p) {
        const r = await fetch('/api/vender?' + p, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.status === 401) { location.href = '/admin/login'; }
        if (!r.ok) throw new Error('http ' + r.status);
        return r.json();
    }

    // ── Productos ──
    const qtyOf = (sku) => (cart.find((i) => i.sku === sku) || {}).qty || 0;
    const stockText = (p) => p.stock != null ? String(p.stock) : (p.in == null ? '' : (p.in ? 'In Stock' : 'Out stock'));
    const badge = (p) => p.in == null ? '' : '<i class="ky-st ' + (p.in ? 'in' : 'out') + '">' + esc(stockText(p)) + '</i>';
    const img = (p) => p.cover ? '<img src="' + esc(p.cover) + '" alt="" loading="lazy">' : '<span class="ky-noimg">Sin foto</span>';
    function tile(p) {
        const q = qtyOf(p.sku);
        return '<article class="ky-tile' + (q ? ' in' : '') + '" data-sku="' + esc(p.sku) + '">' +
            '<div class="ky-pic"><button type="button" data-d="1" aria-label="Agregar ' + esc(p.sku) + '">' + img(p) + '</button>' +
            '<a class="ky-info" href="/producto/' + encodeURIComponent(p.sku) + '" aria-label="Ver ficha de ' + esc(p.sku) + '">ⓘ</a>' +
            (q ? '<span class="ky-q">' + q + '</span>' : '') + '</div>' +
            '<div class="ky-name"><b>' + esc(p.sku) + '</b><small>' + esc(p.name) + '</small></div>' +
            '<div class="ky-meta"><span class="ky-price">' + (p.price ? money(p.price) : 'Sin precio') + '</span>' + badge(p) + '</div>' +
            '<div class="ky-step">' + (q
                ? '<button type="button" data-d="-1" aria-label="Menos">−</button><b>' + q + '</b><button type="button" data-d="1" aria-label="Más">+</button>'
                : '<button type="button" class="ky-add" data-d="1">Agregar</button>') + '</div></article>';
    }
    function row(p) {
        const loc = p.inSheet
            ? '<span class="card-loc card-loc-edit"><input type="text" class="card-loc-input" maxlength="100" value="' + esc(p.location) + '" data-old="' + esc(p.location) + '" data-code="' + esc(p.sku) + '" placeholder="Sin ubicación" aria-label="Ubicación principal de ' + esc(p.sku) + '"></span>'
            : '<span class="ky-help">' + esc(p.location || 'No está en la Hoja master') + '</span>';
        return '<article class="ky-row" data-sku="' + esc(p.sku) + '">' +
            '<a class="ky-thumb" href="/producto/' + encodeURIComponent(p.sku) + '">' + img(p) + '</a>' +
            '<div class="ky-name"><b>' + esc(p.sku) + '</b><small>' + esc(p.name) + '</small><small>' + esc(p.category) + '</small></div>' +
            '<div class="ky-cell"><span>Stock Master</span><b class="' + (p.in === false ? 'ky-out' : '') + '">' + (p.stock == null ? 'Sin dato' : p.stock) + '</b></div>' +
            '<div class="ky-cell ky-loc"><span>Ubicación principal</span>' + loc + '</div>' +
            '<div class="ky-cell ky-soon"><span>Ubicación secundaria</span><input disabled placeholder="Fase 2"></div>' +
            '<div class="ky-cell ky-soon"><span>Conteo físico</span><input disabled inputmode="numeric" placeholder="Fase 2"></div>' +
            '<div class="ky-acts"><button type="button" disabled title="Fase 2">+ Ubicación</button><button type="button" disabled title="Fase 2">Trasladar</button></div></article>';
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
        history.replaceState(null, '', '/vender' + (stateQs() ? '?' + stateQs() : ''));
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

    // Posición: al salir (ficha, lista, recarga) se guarda; al volver se cargan las mismas páginas y se baja ahí.
    window.addEventListener('pagehide', () => {
        try { sessionStorage.setItem(posKey, JSON.stringify({ qs: stateQs(), page: st.page, y: window.scrollY })); } catch (e) { /* sin almacenamiento */ }
    });
    async function start() {
        syncFilterUi();
        let pos = null;
        try { pos = JSON.parse(sessionStorage.getItem(posKey)); } catch (e) { /* nada guardado */ }
        if (!(await load(1))) return;
        if (!pos || pos.qs !== stateQs()) return;
        for (let p = 2; p <= Math.min(pos.page, st.pages, 10); p++) if (!(await load(p))) return;
        window.scrollTo(0, pos.y);
    }
    if ('scrollRestoration' in history) history.scrollRestoration = 'manual';

    // Menú (celular)
    const menu = (open) => {
        document.body.classList.toggle('ky-menu', open);
        $('kyScrim').hidden = !open;
        $('kyBurger').setAttribute('aria-expanded', String(open));
    };
    $('kyBurger').addEventListener('click', () => menu(true));
    $('kyScrim').addEventListener('click', () => menu(false));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') { menu(false); document.body.classList.remove('ky-cartopen'); } });

    // La ubicación guardada se recuerda en los datos ya cargados (no se recarga la lista)
    document.addEventListener('change', (e) => { const i = e.target; if (i.classList.contains('card-loc-input') && meta[i.dataset.code]) meta[i.dataset.code].location = i.value.trim(); });

    if (inv) { start(); return; }

    // ── Fotos / lista ──
    const view = (list) => { $('kyItems').classList.toggle('ky-compact', list); };
    view(read('kinoVenderLista', false));
    $('kyView').addEventListener('click', () => { const l = !$('kyItems').classList.contains('ky-compact'); view(l); store('kinoVenderLista', l); });

    // ── Carrito ──
    function add(sku, d, set) {
        let it = cart.find((i) => i.sku === sku);
        const p = meta[sku];
        if (!it) { if (!p) return; it = { sku, qty: 0, name: p.name, price: p.price, cover: p.cover }; cart.push(it); }
        it.qty = Math.max(0, Math.min(999, set != null ? set : it.qty + d));
        cart = cart.filter((i) => i.qty > 0);
        store('kinoVenta', cart);
        paintCart();
        const el = document.querySelector('.ky-tile[data-sku="' + CSS.escape(sku) + '"]');
        if (el && p) el.outerHTML = tile(p);
    }
    function paintCart() {
        const units = cart.reduce((s, i) => s + i.qty, 0), total = cart.reduce((s, i) => s + i.qty * (i.price || 0), 0);
        $('kyLines').innerHTML = cart.map((i) => '<li data-sku="' + esc(i.sku) + '">' + (i.cover ? '<img src="' + esc(i.cover) + '" alt="">' : '<span class="ky-noimg"></span>') +
            '<div class="ky-name"><b>' + esc(i.sku) + '</b><small>' + (i.price ? money(i.price) + ' c/u' : 'Sin precio') + (i.gone ? ' · ya no está publicado' : '') + '</small></div>' +
            '<div class="ky-step"><button type="button" data-d="-1" aria-label="Menos">−</button><input inputmode="numeric" value="' + i.qty + '" aria-label="Cantidad de ' + esc(i.sku) + '"><button type="button" data-d="1" aria-label="Más">+</button></div></li>').join('');
        $('kyUnits').textContent = units ? '· ' + units + (units === 1 ? ' unidad' : ' unidades') : '';
        $('kySum').textContent = money(total);
        $('kyCartEmpty').hidden = cart.length > 0;
        $('kyEmptyCart').hidden = !cart.length;
        $('kyGo').disabled = !cart.length;
        $('kyBar').hidden = !cart.length;
        $('kyBarN').textContent = units + (units === 1 ? ' unidad' : ' unidades');
        $('kyBarT').textContent = money(total);
        if (!cart.length) document.body.classList.remove('ky-cartopen');
    }
    const onStep = (e) => {
        const b = e.target.closest('button[data-d]');
        if (b) add(b.closest('[data-sku]').dataset.sku, +b.dataset.d);
    };
    $('kyItems').addEventListener('click', onStep);
    $('kyLines').addEventListener('click', onStep);
    $('kyLines').addEventListener('change', (e) => { const li = e.target.closest('li'); if (li) add(li.dataset.sku, 0, parseInt(e.target.value, 10) || 0); });
    $('kyEmptyCart').addEventListener('click', () => {
        if (!confirm('¿Vaciar el pedido?')) return;
        const skus = cart.map((i) => i.sku);
        cart = []; store('kinoVenta', cart); paintCart();
        skus.forEach((s) => { const el = document.querySelector('.ky-tile[data-sku="' + CSS.escape(s) + '"]'); if (el && meta[s]) el.outerHTML = tile(meta[s]); });
    });
    $('kyBar').addEventListener('click', () => document.body.classList.add('ky-cartopen'));
    $('kyClose').addEventListener('click', () => document.body.classList.remove('ky-cartopen'));
    $('kyClient').value = read('kinoVentaCliente', '');
    $('kyClient').addEventListener('input', () => store('kinoVentaCliente', $('kyClient').value));

    // Precios al día antes de pasar el pedido (el carrito puede llevar días guardado)
    async function refresh() {
        if (!cart.length) return true;
        try {
            const j = await api(new URLSearchParams({ skus: cart.map((i) => i.sku).join(',') }));
            const now = Object.fromEntries(j.items.map((p) => [p.sku, p]));
            cart.forEach((i) => { const p = now[i.sku]; i.gone = !p; if (p) { i.price = p.price; i.name = p.name; i.cover = p.cover; } });
            store('kinoVenta', cart); paintCart();
            return true;
        } catch (e) { return false; }
    }
    $('kyGo').addEventListener('click', async () => {
        $('kyGo').disabled = true;
        const before = JSON.stringify(cart.map((i) => [i.sku, i.price]));
        const ok = await refresh();
        $('kyGo').disabled = !cart.length;
        if (!ok) { alert('No se pudieron confirmar los precios. Revisa la conexión e intenta de nuevo.'); return; }
        if (before !== JSON.stringify(cart.map((i) => [i.sku, i.price])) && !confirm('Algunos precios cambiaron. ¿Continuar con los precios actuales?')) return;
        const total = cart.reduce((s, i) => s + i.qty * (i.price || 0), 0), client = $('kyClient').value.trim();
        const data = {
            file: 'pedido del visor',
            order: { number: '', client, clientPdf: client, date: new Date().toLocaleDateString('es-CO'), totalText: total ? money(total) : '',
                itemsPdf: cart.length, unitsPdf: cart.reduce((s, i) => s + i.qty, 0), noQty: false, priceIsLineTotal: false },
            docType: 'pedido', discountPct: 0, discountCols: false,
            items: cart.map((i) => ({ code: i.sku, qty: i.qty, desc: i.name || '', note: '', priceText: i.price ? money(i.price) : '', lineTotalText: i.price ? money(i.price * i.qty) : '' })),
            warnings: [], edited: false,
        };
        try { sessionStorage.setItem('kinoPedido', JSON.stringify(data)); } catch (e) { alert('No se pudo pasar el pedido en este dispositivo.'); return; }
        location.href = '/lista-pedido';
    });
    window.addEventListener('pageshow', (e) => { if (e.persisted) { cart = read('kinoVenta', []); paintCart(); } });
    paintCart();
    refresh();
    start();
})();
