/* Catálogo de V2 · Cotización local sin reserva */
(function () {
    const $ = (id) => document.getElementById(id);
    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = (n) => '$' + Math.round(n).toLocaleString('en-US');
    const big = (u) => String(u || '').replace(/=s\d+/, '=s900');
    const KEY = 'kinoVistaTienda1';
    const meta = Object.create(null);
    const st = { folder: '', q: '', page: 1, pages: 1, marca: '', cat: '', genero: '', precio: '', orden: '', seq: 0 };
    const nameOf = (m) => (m.name || '').replace(new RegExp('\\s*' + m.sku.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*', 'i'), ' ').trim() || 'Reloj ' + m.sku;
    const isOut = (m) => !m || m.missing;
    const PLUS = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>';
    const MINUS = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/></svg>';

    // ── Carrito (localStorage) ──
    const read = () => { try { const v = JSON.parse(localStorage.getItem(KEY) || '[]'); return Array.isArray(v) ? v : []; } catch (e) { return []; } };
    const write = (items) => { try { localStorage.setItem(KEY, JSON.stringify(items.filter((i) => i.qty > 0))); } catch (e) { alert('No se pudo guardar el carrito en este navegador.'); return; } paintCart(); };
    const qtyOf = (sku) => (read().find((i) => i.sku === sku) || { qty: 0 }).qty;
    function setQty(sku, q) {
        const items = read(); const it = items.find((i) => i.sku === sku);
        q = Math.max(0, Math.min(99, q));
        if (it) it.qty = q; else if (q > 0) items.push({ sku, qty: q });
        write(items);
    }
    const totals = () => read().reduce((a, i) => { const m = meta[i.sku]; a.n += i.qty; a.refs++; a.t += m ? m.price * i.qty : 0; return a; }, { n: 0, refs: 0, t: 0 });

    function paintCart() {
        const t = totals();
        const partial = read().some(i => !meta[i.sku]?.price);
        const badge = $('tnCartN'); badge.hidden = t.n < 1; badge.textContent = t.n > 99 ? '99+' : t.n;
        $('tnCartT').textContent = t.t ? (partial ? 'Parcial · ' : '') + money(t.t) : ''; $('tnCartBtn').classList.toggle('has', t.n > 0);
        const bar = $('tnBar'); bar.hidden = t.n < 1 || $('tnDrawer').classList.contains('open');
        $('tnBarN').textContent = t.n + (t.n === 1 ? ' unidad' : ' unidades'); $('tnBarT').textContent = t.t ? (partial ? 'Parcial · ' : '') + money(t.t) : '';
        // tarjetas visibles
        document.querySelectorAll('.tn-card').forEach((c) => paintAdd(c, c.dataset.sku));
        if ($('tnDrawer').classList.contains('open')) paintLines();
    }
    const clampQ = (v) => Math.max(1, Math.min(99, parseInt(v, 10) || 1));
    function paintAdd(card, sku) {
        const q = qtyOf(sku); const box = card.querySelector('.tn-act'); if (!box) return;
        const qb = card.querySelector('.tn-qb'); if (qb) { qb.hidden = q < 1; qb.textContent = q; } // cuántas lleva en el pedido
        const mode = isOut(meta[sku]) && q === 0 ? 'out' : (q > 0 ? 'in' : 'add');
        if (box.dataset.mode === mode) { const i = box.querySelector('.tn-qi'); if (mode === 'in' && i && document.activeElement !== i) i.value = q; return; }
        const had = box.contains(document.activeElement);
        box.dataset.mode = mode;
        const inp = (v) => '<input class="tn-qi" inputmode="numeric" pattern="[0-9]*" maxlength="2" value="' + v + '" aria-label="Cantidad">';
        if (mode === 'out') box.innerHTML = '<button type="button" class="tn-btn tn-btn-primary" disabled>Agotado</button>';
        else if (mode === 'in') box.innerHTML = '<div class="tn-step"><button type="button" data-d="-1" aria-label="Quitar uno">' + MINUS + '</button>' + inp(q) + '<button type="button" data-d="1" aria-label="Agregar otro">' + PLUS + '</button></div><small class="tn-inl">en tu pedido</small>';
        else box.innerHTML = '<div class="tn-pick"><div class="tn-step tn-step-s"><button type="button" data-p="-1" aria-label="Menos">' + MINUS + '</button>' + inp(1) + '<button type="button" data-p="1" aria-label="Más">' + PLUS + '</button></div><button type="button" class="tn-btn tn-btn-primary" data-add>Agregar</button></div>';
        if (had) { const b = box.querySelector('button'); if (b) b.focus({ preventScroll: true }); }
    }

    // ── API ──
    async function api(p) {
        const r = await fetch('/api/tienda?' + new URLSearchParams(p).toString(), { headers: { Accept: 'application/json' } });
        if (!r.ok) throw new Error('http ' + r.status);
        return r.json();
    }
    function params() {
        const p = { p: st.page };
        if (st.cat) p['cat[]'] = st.cat;
        if (st.q) p.q = st.q;
        if (st.marca) p['marca[]'] = st.marca;
        if (st.genero) p.genero = st.genero;
        if (st.precio) { const [a, b] = st.precio.split('-'); if (a) p.pmin = a; if (b) p.pmax = b; }
        if (st.orden) { const [k, d] = st.orden.split('-'); if (k === 'precio') p.oprecio = d; else p.ocodigo = d; }
        return p;
    }

    // ── Pintar catálogo ──
    function card(it, i) {
        meta[it.sku] = it;
        const out = isOut(it);
        const exact = !!st.q && it.sku.toLowerCase() === st.q.toLowerCase();
        return '<article class="tn-card' + (out ? ' out' : '') + (exact ? ' exact' : '') + '" data-sku="' + esc(it.sku) + '" style="--i:' + (i % 12) + '">'
            + '<button type="button" class="tn-ph" data-tap="' + esc(it.sku) + '" aria-label="' + (out ? 'Ver detalle de ' : 'Agregar al pedido: ') + esc(it.sku) + '">'
            + '<img src="' + esc(it.cover) + '" alt="' + esc(it.name || it.sku) + '" loading="lazy" decoding="async" width="400" height="400">'
            + (out ? '<span class="tn-badge">Agotado</span>' : (exact ? '<span class="tn-badge ok">Referencia exacta</span>' : '')) + '<span class="tn-qb" hidden></span></button>'
            + '<div class="tn-info"><span class="tn-code">' + esc(it.sku) + '</span><span class="tn-nm">' + esc(nameOf(it)) + '</span>'
            + '<div class="tn-pr">' + (it.price ? '<b>' + money(it.price) + '</b><small>COP</small>' : '<b class="ask">Consultar precio</b>') + '</div>'
            + '<button type="button" class="tn-detail" data-quick="' + esc(it.sku) + '">Ver detalle</button>'
            + '<div class="tn-act"></div></div></article>';
    }
    let lastCat = null;
    async function load(reset) {
        const seq = ++st.seq; const grid = $('tnGrid');
        if (reset) { st.page = 1; grid.innerHTML = '<div class="tn-skel"></div>'.repeat(8); $('tnEmpty').hidden = true; $('tnMore').hidden = true; }
        let d;
        try { d = await api(params()); } catch (e) { if (seq === st.seq) grid.innerHTML = '<p class="tn-empty">No pudimos cargar los productos. Revisa tu conexión e intenta de nuevo.</p>'; return; }
        if (seq !== st.seq) return;
        if (reset) { grid.innerHTML = ''; paintCats(); }
        if (reset) lastCat = null;
        const group = !st.q && !st.cat && !st.marca && !st.orden;
        const base = grid.querySelectorAll('.tn-card').length;
        grid.insertAdjacentHTML('beforeend', d.items.map((it, i) => {
            let h = '';
            if (group && it.category !== lastCat) { lastCat = it.category; h = '<h3 class="tn-cat">' + esc(it.category || 'Sin categoría') + '</h3>'; }
            return h + card(it, base + i);
        }).join(''));
        grid.querySelectorAll('.tn-card:not([data-ok])').forEach((c) => { c.dataset.ok = '1'; paintAdd(c, c.dataset.sku); });
        st.pages = d.pages;
        $('tnMore').hidden = st.page >= st.pages;
        $('tnEmpty').hidden = grid.children.length > 0; if (!$('tnEmpty').hidden) $('tnEmpty').innerHTML = emptyText();
        $('tnCount').textContent = d.total ? d.total.toLocaleString('en-US') + (d.total === 1 ? ' producto' : ' productos') : '';
        if (d.facets && d.facets.brands) fillBrands(d.facets.brands);
        paintCart();
    }
    let CATS = [];
    const tile = (c) => '<button type="button" class="tn-cat" data-cat="' + esc(c.name) + '"><span class="tn-cat-ph">' + (c.cover ? '<img src="' + esc(c.cover) + '" alt="" loading="lazy" decoding="async" data-fb="' + esc(c.name.charAt(0)) + '">' : esc(c.name.charAt(0))) + (c.promo ? '<i class="tn-promo">Promo</i>' : '') + '</span><span class="tn-cat-nm">' + esc(c.name) + '</span></button>';
    function paintCats() {
        const home = isHome();
        $('tnMain').classList.toggle('tn-searching', !home);
        $('tnCrumbs').innerHTML = home ? '' : '<button type="button" data-home>Inicio</button>' + (st.cat ? ' › <button type="button" aria-current="page">' + esc(st.cat) + '</button>' : '');
        $('tnTitle').textContent = st.q ? 'Resultados para «' + st.q + '»' : (st.cat ? st.cat : (st.marca ? st.marca : (home ? 'Todos los productos' : 'Resultados')));
        const cats = $('tnCats');
        cats.innerHTML = home ? CATS.map(tile).join('') : '';
        cats.closest('.tn-sec').hidden = !(home && CATS.length);
    }
    function fillCats(list) {
        CATS = list || [];
        const s = $('tnCat'); CATS.forEach((c) => addOpt(s, c.name)); s.value = st.cat;
        paintCats();
    }
    function fillBrands(b) {
        const names = b.map((x) => typeof x === 'string' ? x : (x.name || x.brand || '')).filter(Boolean);
        const s = $('tnMarca'); names.forEach((n) => addOpt(s, n)); s.value = st.marca;
        const l = $('tnBrandList'); if (!l.childElementCount) l.innerHTML = names.map((n) => '<button type="button" class="tn-chip" data-marca="' + esc(n) + '">' + esc(n) + '</button>').join('');
    }
    function isHome() { return !(st.q || st.cat || filtersCount()); }
    function resetAll() {
        st.cat = st.q = st.marca = st.genero = st.precio = st.orden = '';
        $('tnQ').value = ''; $('tnCat').value = $('tnMarca').value = $('tnPrecio').value = $('tnOrden').value = '';
        reload(); window.scrollTo({ top: 0 });
    }
    function pickBrand(name) {
        const s = $('tnMarca'); addOpt(s, name);
        st.marca = name; s.value = name; st.cat = ''; $('tnCat').value = ''; st.q = ''; $('tnQ').value = '';
        reload(); window.scrollTo({ top: 0, behavior: 'smooth' });
    }
    function filtersCount() { return [st.cat, st.marca, st.genero, st.precio, st.orden].filter(Boolean).length; }
    // Filtros activos como chips con ✕ (y los mismos botones si no hay resultados)
    const cap = (t) => t.charAt(0).toUpperCase() + t.slice(1);
    const optTxt = (id) => { const o = $(id).selectedOptions[0]; return o ? o.textContent : ''; };
    function activeChips() {
        const c = [];
        if (st.q) c.push(['q', '«' + st.q + '»']);
        if (st.cat) c.push(['cat', st.cat]); if (st.marca) c.push(['marca', st.marca]);
        if (st.genero) c.push(['genero', cap(st.genero)]); if (st.precio) c.push(['precio', optTxt('tnPrecio')]);
        if (st.orden) c.push(['orden', optTxt('tnOrden')]);
        return c;
    }
    function paintChips() {
        const c = activeChips(), box = $('tnChips');
        box.hidden = !c.length;
        box.innerHTML = c.map((x) => '<button type="button" class="tn-fchip" data-chipx="' + x[0] + '" aria-label="Quitar filtro ' + esc(x[1]) + '">' + esc(x[1]) + ' <span aria-hidden="true">✕</span></button>').join('');
    }
    function emptyText() {
        const c = activeChips();
        return 'No encontramos productos con esa búsqueda.' + (c.length ? ' Quita un filtro para ver más:<div class="tn-chips tn-chips-e">' + c.map((x) => '<button type="button" class="tn-fchip" data-chipx="' + x[0] + '">Quitar «' + esc(x[1]) + '» <span aria-hidden="true">✕</span></button>').join('') + '</div>' : ' Prueba con otra referencia.');
    }
    function dropFilter(k) {
        if (k === 'q') { st.q = ''; $('tnQ').value = ''; } else if (k === 'cat') { st.cat = ''; $('tnCat').value = ''; } else if (k === 'marca') { st.marca = ''; $('tnMarca').value = ''; }
        else if (k === 'genero') st.genero = ''; else if (k === 'precio') { st.precio = ''; $('tnPrecio').value = ''; } else if (k === 'orden') { st.orden = ''; $('tnOrden').value = ''; }
        reload();
    }
    document.addEventListener('click', (e) => { const b = e.target.closest('[data-chipx]'); if (b) dropFilter(b.dataset.chipx); });
    function syncFilterUI() {
        paintChips();
        const n = filtersCount(); $('tnFilterN').hidden = !n; $('tnFilterN').textContent = n; $('tnClear').hidden = !n;
        $('tnGenero').querySelectorAll('button').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.g === st.genero)));
    }
    const reload = (texto) => { syncFilterUI(); writeUrl(texto === true); load(true); };

    // ── Enlace para compartir: los filtros viven en la URL (?cat=POEDAGAR&para=hombre…) y se restauran al abrirla ──
    const addOpt = (s, v) => { if (v && ![...s.options].some((o) => o.value === v)) s.add(new Option(v, v)); };
    const GEN = ['hombre', 'mujer', 'unisex'];
    function shareUrl() {
        const u = new URLSearchParams();
        if (st.q) u.set('q', st.q); if (st.cat) u.set('cat', st.cat); if (st.marca) u.set('marca', st.marca);
        if (st.genero) u.set('para', st.genero); if (st.precio) u.set('precio', st.precio); if (st.orden) u.set('orden', st.orden);
        const qs = u.toString(); return location.origin + location.pathname + (qs ? '?' + qs : '');
    }
    let urlVista = location.search;
    function writeUrl(texto) { try { window.kinoPaso(shareUrl().slice(location.origin.length), texto); urlVista = location.search; } catch (e) {}  }
    window.addEventListener('popstate', () => { if (location.search === urlVista) return; urlVista = location.search; clearTimeout(tm); st.q = st.cat = st.marca = st.genero = st.precio = st.orden = ''; readUrl(); st.page = 1; load(true); });
    function readUrl() {
        const u = new URLSearchParams(location.search); const g = (k) => (u.get(k) || '').trim().slice(0, 80);
        st.q = g('q'); st.cat = g('cat'); st.marca = g('marca');
        st.genero = GEN.includes(g('para')) ? g('para') : '';
        st.precio = [...$('tnPrecio').options].some((o) => o.value === g('precio')) ? g('precio') : '';
        st.orden = [...$('tnOrden').options].some((o) => o.value === g('orden')) ? g('orden') : '';
        $('tnQ').value = st.q; addOpt($('tnCat'), st.cat); addOpt($('tnMarca'), st.marca);
        $('tnCat').value = st.cat; $('tnMarca').value = st.marca; $('tnPrecio').value = st.precio; $('tnOrden').value = st.orden;
        if (filtersCount()) { $('tnFilters').hidden = false; $('tnFilterBtn').setAttribute('aria-expanded', 'true'); }
        syncFilterUI();
    }
    // ── Eventos del catálogo ──
    let tm = 0;
    $('tnQ').addEventListener('input', (e) => { clearTimeout(tm); tm = setTimeout(() => { st.q = e.target.value.trim(); reload(true); }, 280); });
    $('tnFilterBtn').addEventListener('click', () => { const f = $('tnFilters'); f.hidden = !f.hidden; $('tnFilterBtn').setAttribute('aria-expanded', String(!f.hidden)); });
    $('tnCat').addEventListener('change', (e) => { st.cat = e.target.value; st.q = ''; $('tnQ').value = ''; reload(); });
    $('tnMarca').addEventListener('change', (e) => { st.marca = e.target.value; reload(); });
    $('tnPrecio').addEventListener('change', (e) => { st.precio = e.target.value; reload(); });
    $('tnOrden').addEventListener('change', (e) => { st.orden = e.target.value; reload(); });
    $('tnGenero').addEventListener('click', (e) => { const b = e.target.closest('button'); if (!b) return; st.genero = st.genero === b.dataset.g ? '' : b.dataset.g; reload(); });
    $('tnClear').addEventListener('click', () => { st.cat = st.marca = st.genero = st.precio = st.orden = ''; $('tnCat').value = $('tnMarca').value = $('tnPrecio').value = $('tnOrden').value = ''; reload(); });
    $('tnMore').addEventListener('click', () => { st.page++; load(false); });
    const goCat = (e) => { const b = e.target.closest('[data-cat]'); if (!b) return; st.cat = b.dataset.cat; st.q = ''; $('tnQ').value = ''; $('tnCat').value = st.cat; reload(); window.scrollTo({ top: 0, behavior: 'smooth' }); };
    $('tnCats').addEventListener('click', goCat);
    $('tnCrumbs').addEventListener('click', (e) => { if (e.target.closest('[data-home]')) resetAll(); });
    document.addEventListener('click', (e) => { const b = e.target.closest('[data-marca]'); if (b) pickBrand(b.dataset.marca); });
    $('tnAllBrands').addEventListener('click', () => { const l = $('tnBrandList'); l.hidden = !l.hidden; $('tnAllBrands').setAttribute('aria-expanded', String(!l.hidden)); $('tnAllBrands').textContent = l.hidden ? 'Ver todas las marcas' : 'Ocultar marcas'; });
    document.addEventListener('error', (e) => { const t = e.target; if (t && t.tagName === 'IMG' && t.dataset.fb) { const sp = document.createElement('span'); sp.textContent = t.dataset.fb; t.replaceWith(sp); } }, true);
    $('tnGrid').addEventListener('click', (e) => {
        const c = e.target.closest('.tn-card'); if (!c) return;
        const d = e.target.closest('[data-d]'), p = e.target.closest('[data-p]'), ad = e.target.closest('[data-add]');
        if (d) { setQty(c.dataset.sku, qtyOf(c.dataset.sku) + Number(d.dataset.d)); if (Number(d.dataset.d) > 0) bump(); return; }
        if (p) { const i = c.querySelector('.tn-qi'); i.value = clampQ(Number(i.value) + Number(p.dataset.p)); return; }
        if (ad) { const i = c.querySelector('.tn-qi'); setQty(c.dataset.sku, qtyOf(c.dataset.sku) + clampQ(i.value)); bump(); if (docked()) openDrawer(); return; }
        if (e.target.closest('[data-tap]')) { // tocar la foto = sumar 1 al pedido (agotado: abre el detalle)
            if (isOut(meta[c.dataset.sku])) return quick(c.dataset.sku);
            setQty(c.dataset.sku, qtyOf(c.dataset.sku) + 1); bump(); if (docked()) openDrawer(); return;
        }
        if (e.target.closest('[data-quick]')) quick(c.dataset.sku);
    });
    $('tnGrid').addEventListener('change', (e) => {
        const i = e.target.closest('.tn-qi'); if (!i) return; const c = i.closest('.tn-card');
        if (c.querySelector('.tn-act').dataset.mode === 'in') setQty(c.dataset.sku, Math.max(0, parseInt(i.value, 10) || 0)); else i.value = clampQ(i.value);
    });
    $('tnGrid').addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.classList.contains('tn-qi')) { e.preventDefault(); const c = e.target.closest('.tn-card'); const a = c.querySelector('[data-add]'); if (a) a.click(); else e.target.blur(); } });
    function bump() { const b = $('tnCartBtn'); b.classList.remove('bump'); void b.offsetWidth; b.classList.add('bump'); setTimeout(() => b.classList.remove('bump'), 700); }

    // ── Vista rápida ──
    function quick(sku) {
        const m = meta[sku]; if (!m) return; const q = $('tnQuick'); const out = isOut(m);
        q.innerHTML = '<div class="tn-q" style="position:relative"><button class="tn-qclose" type="button" data-x aria-label="Cerrar"><svg viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18"/></svg></button>'
            + '<img src="' + esc(big(m.cover)) + '" alt="' + esc(nameOf(m)) + '"><div class="tn-qbody"><span class="tn-code">' + esc(sku) + '</span><h3>' + esc(nameOf(m)) + '</h3>'
            + '<div class="tn-qprice">' + (m.price ? money(m.price) + ' <small>COP</small>' : 'Consultar precio') + '</div>' + (out ? '<small class="tn-outtag">Agotado</small>' : '')
            + '<div style="margin-top:auto"></div><button type="button" class="tn-btn tn-btn-primary" data-add' + (out ? ' disabled' : '') + '>' + PLUS + ' Agregar al pedido</button></div></div>';
        q.showModal();
    }
    $('tnQuick').addEventListener('click', (e) => {
        const q = $('tnQuick'); if (e.target === q || e.target.closest('[data-x]')) return q.close();
        if (e.target.closest('[data-add]')) { const sku = q.querySelector('.tn-code').textContent; setQty(sku, qtyOf(sku) + 1); bump(); q.close(); if (docked()) openDrawer(); }
    });

    // ── Cajón del pedido ──
    const drawer = $('tnDrawer');
    let savedY = 0;
    const isOpen = () => drawer.classList.contains('open');
    const mq = window.matchMedia('(min-width: 1100px)'); let dockedNow = false; const docked = () => mq.matches;
    function openDrawer() {
        if (isOpen()) return; savedY = window.scrollY; dockedNow = docked();
        drawer.classList.add('open'); drawer.setAttribute('aria-hidden', 'false'); $('tnBar').hidden = true;
        if (dockedNow) document.body.classList.add('tn-dock');
        else { $('tnScrim').hidden = false; document.body.classList.add('tn-lock'); try { history.pushState({ tnDrawer: 1 }, ''); } catch (e) {} }
        ensureMeta().then(paintLines); if (!dockedNow) drawer.focus();
    }
    function hideDrawer() {
        if (!isOpen()) return;
        drawer.classList.remove('open'); drawer.setAttribute('aria-hidden', 'true'); $('tnScrim').hidden = true; document.body.classList.remove('tn-lock', 'tn-dock'); paintCart();
        if (!dockedNow) { window.scrollTo({ top: savedY }); $('tnCartBtn').focus({ preventScroll: true }); }
    }
    // Cerrar con ✕ o fuera del cajón vuelve atrás en el historial (así el botón «atrás» del celular también cierra el pedido y no sale de la tienda)
    function closeDrawer() { if (isOpen() && !dockedNow && history.state && history.state.tnDrawer) history.back(); else hideDrawer(); }
    window.addEventListener('popstate', () => { if (!dockedNow) hideDrawer(); });
    $('tnCartBtn').addEventListener('click', () => { if (isOpen() && dockedNow) closeDrawer(); else openDrawer(); }); $('tnBar').addEventListener('click', openDrawer);
    $('tnClose').addEventListener('click', closeDrawer); $('tnScrim').addEventListener('click', closeDrawer);
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && drawer.classList.contains('open')) closeDrawer(); });

    async function ensureMeta() {
        const need = read().map((i) => i.sku).filter((s) => !meta[s]);
        if (!need.length) return;
        try {
            for (let i = 0; i < need.length; i += 30) {
                const batch = need.slice(i, i + 30);
                const params = new URLSearchParams();
                batch.forEach(sku => params.append('skus[]', sku));
                const d = await api(params);
                batch.forEach(sku => { meta[sku] = { sku, missing: true }; });
                d.items.forEach(it => { meta[it.sku] = it; });
            }
        } catch (e) {
            $('tnErr').textContent = 'No se pudo verificar el carrito. Recarga para volver a intentar.';
            $('tnErr').hidden = false;
        }
    }
    function paintLines() {
        const items = read().filter((i) => meta[i.sku]); const ul = $('tnLines');
        $('tnCartEmpty').hidden = items.length > 0;
        ul.innerHTML = items.map((i) => { const m = meta[i.sku]; return '<li class="tn-line" data-sku="' + esc(i.sku) + '"><img src="' + esc(m.cover || '') + '" alt="">'
            + '<div class="nm">' + esc(nameOf(m)) + '<small>' + esc(i.sku) + '</small>' + (isOut(m) ? '<small class="tn-outtag">Sin disponibilidad confirmada. Quita la referencia para continuar.</small>' : '') + '<div class="pr">' + (m.price ? money(m.price * i.qty) : 'Consultar') + '</div></div>'
            + '<div class="tn-qty"><button type="button" data-d="-1" aria-label="Quitar uno">' + MINUS + '</button><b>' + i.qty + '</b><button type="button" data-d="1" aria-label="Agregar otro">' + PLUS + '</button></div></li>'; }).join('');
        const t = totals();
        $('tnTotal').textContent = (read().some(i => !meta[i.sku]?.price) ? 'Parcial · ' : '') + money(t.t); $('tnNext').disabled = items.length !== read().length || !items.length || items.some((i) => isOut(meta[i.sku]));
    }
    $('tnLines').addEventListener('click', (e) => { const d = e.target.closest('[data-d]'); if (!d) return; const sku = d.closest('.tn-line').dataset.sku; setQty(sku, qtyOf(sku) + Number(d.dataset.d)); });


    $('tnNext').addEventListener('click', () => {
        const items = read();
        if (!items.length || items.some(i => isOut(meta[i.sku]))) return;
        const lines = items.map(i => i.qty + ' × ' + i.sku + ' · ' +
            (meta[i.sku].price ? money(meta[i.sku].price * i.qty) : 'Consultar precio'));
        const total = items.some(i => !meta[i.sku].price) ? 'Subtotal parcial' : 'Total estimado';
        const msg = ['KINO COMPANY · Cotización', ...lines, total + ' ' + money(totals().t) + ' COP',
            'Sujeto a confirmación de precio y disponibilidad. Sin reserva.'].join('\n');
        window.open('https://wa.me/?text=' + encodeURIComponent(msg), '_blank', 'noopener');
    });
    api({facets: '1'}).then(d => { fillBrands(d.facets.brands); fillCats(d.facets.cats); }).catch(() => {});
    readUrl();
    paintCart();
    ensureMeta().then(paintCart);
    load(true);
})();
