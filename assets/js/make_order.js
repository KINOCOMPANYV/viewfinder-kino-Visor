/* Hacer pedido / Nuevo pedido: explorador visual (carpetas → fotos → tocar para agregar) + carrito (window.kinoCart). */
(function () {
    const $ = (id) => document.getElementById(id);
    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = (n) => '$' + Math.round(n).toLocaleString('es-CO');
    const meta = {};            // sku → {name, cover, price, stock}
    const st = { folder: '', q: '', page: 1, pages: 1, todo: false, seq: 0, marca: '', cat: '', genero: '', stock: !!window.MO_STAFF /* Vender: «solo con stock» activo de entrada */, precio: '', orden: '', facets: false, cats: [] };
    let timer = 0, discPct = 0, subtotal = 0;
    const finalTotal = (t) => Math.round(t * (1 - discPct / 100));

    const qtyOf = (sku) => { const it = kinoCart.read().find((i) => i.sku === sku); return it ? it.qty : 0; };
    const setQty = (sku, q) => {
        const items = kinoCart.read();
        const it = items.find((i) => i.sku === sku);
        if (it) it.qty = Math.min(999, q); else if (q > 0) items.push({ sku, qty: Math.min(999, q) });
        kinoCart.write(items.filter((i) => i.qty > 0));
    };

    async function api(params) {
        const u = '/api/pedido/explorar?' + (params instanceof URLSearchParams ? params : new URLSearchParams(params)).toString();
        const r = await fetch(u, { headers: { Accept: 'application/json' } });
        if (!r.ok) throw new Error('http ' + r.status);
        return r.json();
    }

    // ── Explorador ──
    function tile(p) {
        const q = qtyOf(p.sku);
        const out = p.stock != null && p.stock <= 0;
        if (window.MO_STAFF) { // Vender: foto grande, un clic suma 1, barra con nombre y precio debajo (como KYTE)
            return '<div class="mo-tile mo-k' + (q ? ' in' : '') + '" data-sku="' + esc(p.sku) + '">' +
                '<div class="mo-kpic"><button type="button" class="mo-pic" data-add="1" aria-label="Agregar ' + esc(p.sku) + '"><img src="' + esc(p.cover) + '" alt="" loading="lazy"></button>' +
                (out ? '<i class="mo-dot" title="Sin stock"></i>' : '') +
                (q ? '<span class="mo-badge-q">' + q + '</span><span class="mo-kstep"><button type="button" data-d="-1" aria-label="Menos">' + (q === 1 ? '🗑' : '−') + '</button><b>' + q + '</b><button type="button" data-d="1" aria-label="Más">+</button></span>' : '') + '</div>' +
                '<div class="mo-kbar"><b>' + (p.destacado ? '<i class="mo-star" title="Destacado">★</i> ' : '') + esc(p.sku) + (p.name ? ' ' + esc(p.name) : '') + '</b><span>' + (p.price ? money(p.price) : 'Sin precio') + '</span></div>' +
                '<div class="mo-krow"><span class="mo-krow-n"><b>' + (p.destacado ? '<i class="mo-star" title="Destacado">★</i> ' : '') + esc(p.sku) + '</b>' + (p.name ? '<small>' + esc(p.name) + '</small>' : '') + '</span><span class="mo-st ' + (out ? 'out' : 'in') + '">' + (p.stock != null ? p.stock : '') + '</span><span class="mo-krow-p">' + (p.price ? money(p.price) : '') + '</span><button type="button" class="mo-addbtn" data-add="1">+ Producto</button></div></div>';
        }
        return '<div class="mo-tile' + (q ? ' in' : '') + '" data-sku="' + esc(p.sku) + '">' +
            '<button type="button" class="mo-pic" data-add="1" aria-label="Agregar ' + esc(p.sku) + '"><img src="' + esc(p.cover) + '" alt="" loading="lazy">' +
            (q ? '<span class="mo-badge-q">' + q + '</span>' : '') + '</button>' +
            '<div class="mo-tinfo"><b>' + esc(p.sku) + '</b>' + (p.name ? '<small>' + esc(p.name) + '</small>' : '') +
            '<span class="mo-price">' + (p.price ? money(p.price) : '') + (p.stock != null ? ' <i class="mo-st ' + (out ? 'out' : 'in') + '">' + (out ? 'Agotado' : 'Disponible') + '</i>' : '') + '</span></div>' +
            '<div class="mo-step">' + (q ? '<button type="button" data-d="-1" aria-label="Menos">−</button><span>' + q + '</span><button type="button" data-d="1" aria-label="Más">+</button>'
                : '<button type="button" class="mo-addbtn" data-add="1">+ Agregar</button>') + '</div></div>';
    }
    let lastCat = null;
    function drawItems(items, append) {
        items.forEach((p) => { meta[p.sku] = p; });
        if (!append) lastCat = null;
        const group = !window.MO_STAFF && !st.q && !st.marca && st.orden !== 'nuevos-desc'; // con búsqueda o una sola categoría no hacen falta encabezados
        const html = items.map((p) => {
            let h = '';
            if (group && p.category !== lastCat) { lastCat = p.category; h = '<h3 class="mo-cat">' + esc(p.category || 'Sin categoría') + '</h3>'; }
            return h + tile(p);
        }).join('');
        $('moItems').innerHTML = append ? $('moItems').innerHTML + html : html;
    }
    // Filtros activos como chips con ✕ (igual que en la tienda)
    const optTxt = (id) => { const o = $(id).selectedOptions[0]; return o ? o.textContent : ''; };
    function activeChips() {
        const c = [];
        if (st.q) c.push(['q', '«' + st.q + '»']);
        if (st.cat) c.push(['cat', st.cat]);
        if (st.marca) c.push(['marca', st.marca]);
        if (st.genero) c.push(['genero', st.genero.charAt(0).toUpperCase() + st.genero.slice(1)]);
        if (st.precio) c.push(['precio', optTxt('moPrecio')]);
        if (st.stock) c.push(['stock', 'Solo con stock']);
        if (st.orden) c.push(['orden', optTxt('moOrden')]);
        return c;
    }
    function chips() {
        const c = activeChips(), box = $('moChips');
        box.hidden = !c.length;
        box.innerHTML = c.map((x) => '<button type="button" class="mo-chip" data-chipx="' + x[0] + '" aria-label="Quitar filtro ' + esc(x[1]) + '">' + esc(x[1]) + ' ✕</button>').join('');
    }
    function crumbs(path) {
        const bits = [st.marca || st.cat || st.q ? '<a href="#" data-f="">Todas las categorías</a>' : '<span>Todas las categorías</span>'];
        if (st.cat) bits.push('<span>' + esc(st.cat) + '</span>');
        if (st.marca) bits.push('<span>' + esc(st.marca) + '</span>');
        if (st.q) bits.push('<span>Búsqueda: «' + esc(st.q) + '»</span>');
        $('moCrumbs').innerHTML = bits.join(' › ');
    }
    async function load(append) {
        const my = ++st.seq;
        const params = new URLSearchParams(); if (st.folder) params.set('carpeta', st.folder); if (st.q) params.set('q', st.q); if (st.todo) params.set('todo', 1); params.set('p', st.page);
        if (st.marca) params.append('marca[]', st.marca);
        if (st.cat) params.append('cat[]', st.cat);
        if (window.MO_STAFF) params.set('marcas', 1);
        if (st.genero) params.set('genero', st.genero);
        if (st.stock) params.set('stock', 'con');
        if (st.precio) { const [a, b] = st.precio.split('-'); if (a) params.set('pmin', a); if (b) params.set('pmax', b); }
        if (st.orden) { const [k, d] = st.orden.split('-'); if (k === 'nuevos') params.set('onuevos', 1); else params.set(k === 'precio' ? 'oprecio' : 'ocodigo', d); }
        params.set('cats', 1); if (window.MO_STAFF) { params.set('plano', 1); params.set('todos', 1); }
        if (!st.facets) params.set('facets', 1);
        $('moHint').textContent = append ? '' : 'Cargando…';
        let j;
        try { j = await api(params); } catch (e) { $('moHint').textContent = 'No se pudo cargar el catálogo. Intenta de nuevo.'; return; }
        if (my !== st.seq) return;
        st.pages = j.pages;
        if (j.facets && !st.facets) {
            st.facets = true;
            if (window.MO_STAFF) { // Vender: categorías (Hoja master) y marcas en dos filtros separados
                $('moCat').innerHTML = '<option value="">Todas las categorías</option>' + (j.facets.categories || []).map((b) => '<option>' + esc(b) + '</option>').join('');
                $('moMarca').innerHTML = '<option value="">Todas las marcas</option>' + j.facets.brands.map((b) => '<option>' + esc(b) + '</option>').join('');
            } else $('moMarca').innerHTML = '<option value="">Todas las categorías</option>' + j.facets.brands.map((b) => '<option>' + esc(b) + '</option>').join('');
            st.cats = j.facets.cats || [];
            $('moInv').textContent = j.facets.inv || '';
            if (!j.facets.prices) { $('moPrecio').hidden = true; }
        }
        crumbs(j.path); chips();
        const on = !!(st.marca || st.cat || st.genero || st.stock || st.precio);
        $('moClear').hidden = !on;
        if (!append) {
            const showCats = !window.MO_STAFF && !st.marca && !st.q && !on;
            $('moFolders').innerHTML = showCats ? st.cats.map((f) => '<button type="button" class="mo-folder" data-cat="' + esc(f.name) + '">' +
                (f.cover ? '<img src="' + esc(f.cover) + '" alt="" loading="lazy">' : '<span class="mo-noimg"></span>') + '<span>' + esc(f.name) + '</span></button>').join('') : '';
        }
        drawItems(j.items, append);
        $('moMore').hidden = st.page >= j.pages;
        const catsShown = !window.MO_STAFF && !st.marca && !st.q && !on;
        $('moHint').textContent = catsShown ? 'Elige una categoría o busca por código.'
            : (!j.items.length ? (st.q ? 'Sin resultados para «' + st.q + '».' : 'No hay productos aquí.') + (activeChips().length ? ' Quita un filtro de arriba (✕) para ver más.' : '') : (j.total ? j.total + ' producto' + (j.total === 1 ? '' : 's') : ''));
    }
    function go(cat) { st.marca = cat || ''; st.cat = ''; $('moMarca').value = st.marca; if ($('moCat')) $('moCat').value = ''; st.page = 1; st.q = ''; $('moQ').value = ''; load(false); window.scrollTo({ top: 0, behavior: 'smooth' }); }

    document.addEventListener('click', (ev) => {
        const f = ev.target.closest('[data-f]'); if (f) { ev.preventDefault(); go(''); return; }
        const c = ev.target.closest('[data-cat]'); if (c) { ev.preventDefault(); go(c.dataset.cat); return; }
    });
    $('moChips').addEventListener('click', (ev) => {
        const b = ev.target.closest('[data-chipx]'); if (!b) return; const k = b.dataset.chipx;
        if (k === 'q') { st.q = ''; $('moQ').value = ''; } else if (k === 'marca') { st.marca = ''; $('moMarca').value = ''; } else if (k === 'cat') { st.cat = ''; $('moCat').value = ''; }
        else if (k === 'genero') { st.genero = ''; $('moGenero').querySelectorAll('.mo-chip').forEach((c) => c.classList.remove('on')); }
        else if (k === 'precio') { st.precio = ''; $('moPrecio').value = ''; } else if (k === 'stock') { st.stock = false; $('moStock').classList.remove('on'); }
        else if (k === 'orden') { st.orden = ''; $('moOrden').value = ''; }
        refilter();
    });
    $('moItems').addEventListener('click', (ev) => {
        const tl = ev.target.closest('.mo-tile'); if (!tl) return;
        const sku = tl.dataset.sku, b = ev.target.closest('button'); if (!b) return;
        if (b.dataset.add) setQty(sku, qtyOf(sku) + 1);
        else if (b.dataset.d) setQty(sku, qtyOf(sku) + parseInt(b.dataset.d, 10));
    });
    // Filtros en vivo: se combinan entre sí y con el buscador y la carpeta
    const refilter = () => { st.page = 1; st.todo = false; load(false); };
    if ($('moCat')) $('moCat').addEventListener('change', () => { st.cat = $('moCat').value; refilter(); });
    $('moMarca').addEventListener('change', () => { st.marca = $('moMarca').value; refilter(); });
    $('moPrecio').addEventListener('change', () => { st.precio = $('moPrecio').value; refilter(); });
    $('moOrden').addEventListener('change', () => { st.orden = $('moOrden').value; refilter(); });
    $('moStock').addEventListener('click', () => { st.stock = !st.stock; $('moStock').classList.toggle('on', st.stock); refilter(); });
    $('moGenero').addEventListener('click', (ev) => {
        const b = ev.target.closest('[data-g]'); if (!b) return;
        st.genero = st.genero === b.dataset.g ? '' : b.dataset.g;
        $('moGenero').querySelectorAll('.mo-chip').forEach((c) => c.classList.toggle('on', c.dataset.g === st.genero));
        refilter();
    });
    $('moClear').addEventListener('click', () => {
        Object.assign(st, { marca: '', cat: '', genero: '', stock: !!window.MO_STAFF, precio: '', orden: '' });
        $('moOrden').value = ''; $('moMarca').value = ''; if ($('moCat')) $('moCat').value = ''; $('moPrecio').value = ''; $('moStock').classList.toggle('on', st.stock);
        $('moGenero').querySelectorAll('.mo-chip').forEach((c) => c.classList.remove('on'));
        refilter();
    });
    $('moMoreBtn').addEventListener('click', () => { st.page++; load(true); });
    $('moQ').addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(() => { st.q = $('moQ').value.trim(); if (st.q.length === 1) return; st.page = 1; load(false); }, 300);
    });

    // ── Carrito ──
    async function ensureMeta(skus) {
        const need = skus.filter((s) => !meta[s]);
        if (!need.length) return;
        try { (await api({ skus: need.join(',') })).items.forEach((p) => { meta[p.sku] = p; }); } catch (e) { /* se dibuja sin foto */ }
    }
    async function drawCart() {
        const items = kinoCart.read();
        await ensureMeta(items.map((i) => i.sku));
        let total = 0, units = 0;
        $('moCart').innerHTML = items.map((i) => {
            const m = meta[i.sku] || {};
            const p = m.price || 0; total += p * i.qty; units += i.qty;
            return '<li class="mo-line" data-sku="' + esc(i.sku) + '">' +
                (m.cover ? '<img src="' + esc(m.cover) + '" alt="" loading="lazy">' : '<span class="mo-noimg"></span>') +
                '<div class="mo-info"><b>' + esc(i.sku) + '</b><small>' + esc(m.name || '') + '</small><small>' + (p ? money(p) + ' c/u' : 'Sin precio en tabla') + '</small>' +
                (m.stock != null && i.qty > m.stock ? '<small class="mo-lowstock">Stock insuficiente (hay ' + Math.max(0, m.stock) + ')</small>' : '') + '</div>' +
                (window.MO_STAFF
                    ? '<input class="mo-qin" type="text" inputmode="numeric" value="' + i.qty + '" aria-label="Cantidad de ' + esc(i.sku) + '"><span class="mo-lt">' + money(p * i.qty) + '</span>'
                    : '<div class="mo-qty"><button type="button" data-d="-1" aria-label="Menos">−</button><span>' + i.qty + '</span><button type="button" data-d="1" aria-label="Más">+</button></div>') +
                '<button type="button" class="mo-del" data-del="1" aria-label="Quitar">✕</button></li>';
        }).join('');
        $('moEmpty').hidden = items.length > 0;
        $('moTotal').hidden = items.length === 0;
        $('moSend').disabled = items.length === 0;
        $('moCount').textContent = items.length ? '(' + items.length + ' ref.)' : '';
        subtotal = total;
        const fin = finalTotal(total);
        $('moTotalV').textContent = money(fin);
        if ($('moSub')) { $('moSub').textContent = money(total); $('moUnits').textContent = units + ' item' + (units === 1 ? '' : 's'); $('moDiscRow').hidden = !(discPct > 0); $('moDiscV').textContent = '−' + money(total - fin) + ' (' + discPct + '%)'; }
        $('moHeadTotal').textContent = items.length ? money(fin) : '';
        $('moBar').hidden = items.length === 0;
        $('moBarN').textContent = items.length; $('moBarT').textContent = money(fin);
        // refresca los contadores de las tarjetas visibles
        document.querySelectorAll('.mo-tile').forEach((tl) => { const p = meta[tl.dataset.sku]; if (p) tl.outerHTML = tile(p); });
    }
    $('moCart').addEventListener('change', (ev) => { // cantidad escrita a mano: Enter o salir del campo la aplica; vacío o 0 quita la línea
        const inp = ev.target.closest('.mo-qin'); if (!inp) return;
        const sku = inp.closest('.mo-line').dataset.sku, n = parseInt(String(inp.value).replace(/\D+/g, ''), 10) || 0;
        const items = kinoCart.read(), it = items.find((i) => i.sku === sku);
        if (it) { it.qty = Math.min(999, n); kinoCart.write(items.filter((i) => i.qty > 0)); }
    });
    $('moCart').addEventListener('keydown', (ev) => { if (ev.key === 'Enter' && ev.target.classList.contains('mo-qin')) ev.target.blur(); });
    $('moCart').addEventListener('click', (ev) => {
        const b = ev.target.closest('button'); if (!b) return;
        const sku = b.closest('.mo-line').dataset.sku;
        if (b.dataset.del) setQty(sku, 0); else setQty(sku, qtyOf(sku) + parseInt(b.dataset.d, 10));
    });
    const sheet = (on) => document.body.classList.toggle('mo-sheet-open', on);
    $('moBar').addEventListener('click', () => sheet(true));
    $('moClose').addEventListener('click', () => sheet(false));

    // ── Descuento (Vender): fijo o %, el vendedor hasta MO_MAXDISC %, el servidor vuelve a validar ──
    if ($('moDiscBtn')) {
        const box = $('moDiscBox'), msg = $('moDiscMsg');
        $('moDiscBtn').addEventListener('click', () => { box.hidden = !box.hidden; });
        $('moDiscCancel').addEventListener('click', () => { box.hidden = true; msg.hidden = true; });
        $('moDiscOk').addEventListener('click', () => {
            const fix = parseFloat(String($('moDiscFix').value).replace(/[^\d.]/g, '')) || 0, pc = parseFloat(String($('moDiscPct').value).replace(',', '.')) || 0;
            let p = pc > 0 ? pc : (subtotal > 0 ? fix * 100 / subtotal : 0);
            p = Math.round(Math.min(100, Math.max(0, p)) * 100) / 100;
            const max = window.MO_MAXDISC;
            if (max === 0) { msg.textContent = 'Tu perfil no puede dar descuentos.'; msg.hidden = false; return; }
            if (max !== null && p > max) { msg.textContent = 'Tu perfil da hasta ' + max + '%; más lo autoriza un Administrador.'; msg.hidden = false; return; }
            discPct = p; msg.hidden = true; box.hidden = true; $('moDiscBtn').textContent = p > 0 ? 'Cambiar descuento' : 'Dar descuento'; drawCart();
        });
    }
    if ($('moView')) { // cuadrícula / lista (se recuerda)
        const apply = (l) => { $('moItems').classList.toggle('mo-lista', l); $('moView').textContent = l ? '▦' : '☰'; $('moView').title = l ? 'Ver productos en cuadrícula' : 'Ver productos en lista'; };
        let lista = false; try { lista = localStorage.getItem('kinoVenderVista') === 'lista'; } catch (e) {}
        apply(lista);
        $('moView').addEventListener('click', () => { lista = !lista; apply(lista); try { localStorage.setItem('kinoVenderVista', lista ? 'lista' : 'grid'); } catch (e) {} });
    }

    // ── Envío ──
    $('moSend').addEventListener('click', async () => {
        const err = $('moErr'); err.hidden = true;
        const btn = $('moSend'); btn.disabled = true; btn.textContent = 'Enviando…';
        try {
            const ED = window.MO_EDIT; // personal editando un pedido «Recibido» (como «Editar» de KYTE)
            const pay = $('moPay') ? $('moPay').value : '';
            const num = (id) => ($(id) ? parseInt(($(id).value || '').replace(/\D+/g, ''), 10) || 0 : 0);
            const extra = window.MO_STAFF ? { fee: num('moFee'), cash: pay === 'efectivo' ? num('moCash') : 0, noteOnReceipt: $('moNoteRec') ? $('moNoteRec').checked : false } : {};
            const body = ED
                ? { csrf: window.MO_CSRF, name: $('moName').value, phone: $('moPhone').value, note: $('moNote').value, pay, ...extra, items: kinoCart.read() }
                : editing
                ? { csrf: window.MO_CSRF, id: editing.id, token: editing.token, note: $('moNote').value, items: kinoCart.read() }
                : { csrf: window.MO_CSRF, staff: !!window.MO_STAFF, name: $('moName').value, phone: $('moPhone').value, note: $('moNote').value, pay, ...extra, discount: discPct, website: $('moWeb').value, items: kinoCart.read() };
            const r = await fetch(ED ? '/pedidos/' + ED.id + '/editar' : editing ? '/hacer-pedido/mio' : '/hacer-pedido/enviar', {
                method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body)
            });
            const j = await r.json();
            if (!r.ok || !j.ok) throw new Error(j.error || 'No se pudo enviar el pedido.');
            kinoCart.write([]);
            if (ED) { location.href = '/pedidos/' + ED.id + '?guardado=1'; return; }
            if (!editing && j.token && j.id) { lastSent = { id: j.id, token: j.token, number: j.number || '' }; remember(lastSent); }
            else if (editing) lastSent = editing;
            editing = null;
            $('moEditLast').hidden = !lastSent;
            $('moDoneId').textContent = (j.number || (j.id ? '#' + j.id : '')) + (j.short && Object.keys(j.short).length ? ' · ⚠ Sin stock suficiente: ' + Object.keys(j.short).slice(0, 6).map((k) => k + ' (hay ' + j.short[k] + ')').join(', ') : '');
            sheet(false); $('moWork').hidden = true; $('moBar').hidden = true; $('moDone').hidden = false;
        } catch (e) {
            err.textContent = e.message; err.hidden = false;
            btn.disabled = false; btn.textContent = window.MO_EDIT ? 'Guardar pedido' : editing ? 'Guardar cambios' : 'Enviar pedido';
        }
    });

    // ── Editar mi pedido mientras está «Recibido» (el cliente no tiene cuenta: id + llave guardada en su dispositivo) ──
    let editing = null, lastSent = null;
    const MK = 'kinoMisPedidos';
    const mine = () => { try { const v = JSON.parse(localStorage.getItem(MK) || '[]'); return Array.isArray(v) ? v : []; } catch (e) { return []; } };
    const remember = (o) => { try { localStorage.setItem(MK, JSON.stringify([o].concat(mine().filter((x) => x.id !== o.id)).slice(0, 5))); } catch (e) {} };
    const mioCall = (o) => fetch('/hacer-pedido/mio', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ csrf: window.MO_CSRF, id: o.id, token: o.token }) }).then((r) => r.json());
    async function startEdit(o) {
        const j = await mioCall(o);
        if (!j.ok || !j.editable) { alert(j.error || 'Tu pedido ya está «' + (j.stageLabel || '') + '» y no se puede cambiar. Escríbenos por WhatsApp.'); return; }
        editing = o;
        kinoCart.write(j.items.map((i) => ({ sku: i.sku, qty: +i.qty })));
        $('moName').value = j.name; $('moPhone').value = j.phone; $('moNote').value = j.note || '';
        $('moName').readOnly = $('moPhone').readOnly = true;
        $('moSend').textContent = 'Guardar cambios';
        $('moDone').hidden = true; $('moWork').hidden = false;
        $('moMine').hidden = false; $('moMine').innerHTML = '✏️ Editando tu pedido <b>' + esc(j.number) + '</b>. Cambia lo que necesites y toca «Guardar cambios».';
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }
    $('moEditLast').addEventListener('click', () => lastSent && startEdit(lastSent));
    if (!window.MO_STAFF) (async () => {
        const o = mine()[0]; if (!o) return;
        try {
            const j = await mioCall(o); if (!j.ok) return;
            const box = $('moMine'); box.hidden = false;
            box.innerHTML = 'Tu último pedido <b>' + esc(j.number) + '</b>: ' + esc(j.stageLabel) + (j.editable ? ' · <button type="button" class="btn btn-sm btn-secondary" id="moEditBtn">✏️ Editar</button>' : '');
            if (j.editable) $('moEditBtn').addEventListener('click', () => startEdit(o));
        } catch (e) { /* sin red */ }
    })();

    // ── Vendedor: elegir un cliente existente (autocompletar por nombre o teléfono) ──
    if (window.MO_STAFF) {
        let ct = 0, found = [], lastFor = '';
        async function checkLast() {
            const box = $('moRepeat'), ph = $('moPhone').value.replace(/\D+/g, '');
            if (ph.length < 7 || ph === lastFor) { if (ph.length < 7) { box.hidden = true; lastFor = ''; } return; }
            lastFor = ph;
            let o = null;
            try { o = (await (await fetch('/clientes/ultimo?phone=' + encodeURIComponent(ph))).json()).order; } catch (e) { return; }
            if (!o || !o.items.length) { box.hidden = true; return; }
            box.hidden = false;
            box.innerHTML = 'Último pedido <b>' + esc(o.number) + '</b> (' + esc(o.date) + ', ' + o.items.length + ' ref.) · <button type="button" class="btn btn-sm btn-secondary" id="moRepeatBtn">↻ Repetir</button>';
            $('moRepeatBtn').addEventListener('click', () => {
                o.items.forEach((i) => setQty(i.sku, qtyOf(i.sku) + i.qty));
                box.hidden = true;
            });
        }
        const digits = (t) => String(t || '').replace(/\D+/g, '');
        // Cartera: aviso si el cliente elegido debe
        const showDebt = (c) => {
            const b = $('moDebt'), bal = c ? Number(c.balance) || 0 : 0;
            if (!c) { b.hidden = true; return; }
            b.hidden = false;
            const days = Number(c.debt_days) || 0;
            b.className = 'mo-debt' + (bal <= 0 ? ' mo-debt--ok' : days > 40 ? ' mo-debt--40' : '');
            b.textContent = bal <= 0 ? '✓ Cliente al día con la cartera.'
                : (days > 40 ? '‼ ' : '⚠ ') + 'Este cliente debe $' + Math.round(bal).toLocaleString('es-CO')
                  + (days > 20 ? ' hace ' + days + ' días' : '') + '. Revisa la cartera antes de despachar.';
        };
        $('moPhone').addEventListener('change', checkLast);
        $('moPhone').addEventListener('change', async () => {
            const p = digits($('moPhone').value);
            if (p.length < 7) { showDebt(null); return; }
            try {
                const list = (await (await fetch('/clientes/buscar?q=' + encodeURIComponent($('moPhone').value.trim()))).json()).customers || [];
                showDebt(list.find((c) => digits(c.phone) === p) || null);
            } catch (e) { /* sin red */ }
        });
        $('moName').addEventListener('input', () => {
            clearTimeout(ct);
            const v = $('moName').value.trim();
            const hit = found.find((c) => c.name + ' — ' + c.phone === v);
            if (hit) { $('moName').value = hit.name; $('moPhone').value = hit.phone; showDebt(hit); checkLast(); return; }
            ct = setTimeout(async () => {
                if (v.length < 2) return;
                try { found = (await (await fetch('/clientes/buscar?q=' + encodeURIComponent(v))).json()).customers || []; } catch (e) { return; }
                $('moCust').innerHTML = found.map((c) => '<option value="' + esc(c.name + ' — ' + c.phone) + '">').join('');
            }, 250);
        });
    }
    if (window.MO_STAFF) { // desde la ficha del cliente: /vender?nombre=…&tel=…
        const qs = new URLSearchParams(location.search);
        if (qs.get('tel')) {
            $('moName').value = qs.get('nombre') || ''; $('moPhone').value = qs.get('tel');
            $('moPhone').dispatchEvent(new Event('change'));
        }
    }
    const CK = window.MO_STAFF ? 'kinoClienteVendedor' : 'kinoCliente';
    if (!window.MO_STAFF) try { const s = JSON.parse(localStorage.getItem(CK) || 'null'); if (s) { $('moName').value = s.name || ''; $('moPhone').value = s.phone || ''; } } catch (e) {}
    if (!window.MO_STAFF) ['moName', 'moPhone'].forEach((id) => $(id).addEventListener('change', () => {
        try { localStorage.setItem(CK, JSON.stringify({ name: $('moName').value, phone: $('moPhone').value })); } catch (e) {}
    }));
    if (window.MO_EDIT) { // abre con el carrito, cliente, observación y pago del pedido
        const E = window.MO_EDIT;
        kinoCart.write(E.items.map((i) => ({ sku: i.sku, qty: +i.qty })));
        $('moName').value = E.name; $('moPhone').value = E.phone; $('moNote').value = E.note || '';
        if ($('moPay')) $('moPay').value = E.pay || '';
        if ($('moFee') && E.fee) $('moFee').value = E.fee;
        if ($('moCash') && E.cash) $('moCash').value = E.cash;
        if ($('moNoteRec')) $('moNoteRec').checked = !!E.noteOnReceipt;
        let dirty = false;
        window.addEventListener('kinoCart', () => { dirty = true; });
        ['moName', 'moPhone', 'moNote', 'moPay', 'moFee', 'moCash', 'moNoteRec'].forEach((id) => $(id) && $(id).addEventListener('input', () => { dirty = true; }));
        $('moSend').addEventListener('click', () => { dirty = false; }, true);
        window.addEventListener('beforeunload', (ev) => { if (dirty) { ev.preventDefault(); ev.returnValue = ''; } });
    }
    if ($('moPay')) { const sc = () => { $('moCashRow').hidden = $('moPay').value !== 'efectivo'; }; $('moPay').addEventListener('change', sc); sc(); }
    window.addEventListener('kinoCart', drawCart);
    load(false);
    drawCart();
})();
