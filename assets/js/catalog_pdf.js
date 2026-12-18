/**
 * Catálogo en PDF (/catalogo-pdf, docs/PLAN_PDF.md).
 * Lista = lo marcado (localStorage kinoWaSel de wa_batch.js) o, si la URL trae ?desde=lista, la lista que otra
 * pantalla dejó en sessionStorage kinoPdfSrc ({name, items:[{id, sku}]}).
 * Cada foto lleva su código y, si el usuario escribió algo, su texto (uno por código, se recuerda en kinoPdfTexts).
 * Diseño: colores primario/secundario, título, subtítulo, pie de catálogo (kinoPdfOpts), logo propio (kinoPdfLogo) y
 * subtítulos de sección antes de una foto (kinoPdfHeads, por id de foto). El PDF (A4) se arma aquí con jsPDF.
 * Nada de esto se envía al servidor: solo se piden las fotos livianas (/enviar-catalogo/foto/{id}).
 * ?desde=filtro (+ q, marca[], carpeta[], cat[], pmin, pmax): la lista sale de /catalogo-pdf/lista con esos filtros;
 * se guarda en sessionStorage kinoPdfFiltro ({qs, name, items, total}) y la página se recarga para usarla.
 */
(function () {
    const MAX_ITEMS = 300;
    const $ = (id) => document.getElementById(id);
    const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const code = (sku) => String(sku || '').replace(/\.\w{2,4}$/i, ''); // como cleanSkuDisplay()
    const KP = window.KinoPdf;
    const canShareFiles = KP.canShareFiles;

    // ---- Guardado en el dispositivo ----
    const ls = (() => { try { localStorage.setItem('kinoT', '1'); localStorage.removeItem('kinoT'); return localStorage; } catch (e) { return null; } })();
    function readJson(store, key, def) {
        try { const v = JSON.parse((store && store.getItem(key)) || 'null'); return v == null ? def : v; } catch (e) { return def; }
    }
    function writeJson(key, val) {
        if (!ls) return true;
        try { ls.setItem(key, JSON.stringify(val)); return true; } catch (e) { return false; }
    }
    const asMap = (v) => (v && typeof v === 'object' && !Array.isArray(v) ? v : {});

    // ---- La lista ----
    function loadItems() {
        let raw = [];
        let name = '';
        let from = null;
        const desde = new URLSearchParams(location.search).get('desde');
        const fromList = desde === 'lista';
        if (desde === 'filtro') {
            const d = readJson(sessionStorage, 'kinoPdfFiltro', null);
            if (d && d.qs === location.search && Array.isArray(d.items)) { raw = d.items; name = String(d.name || ''); from = ['Con filtros', '/catalogo-pdf']; }
            else return { pending: true, items: [] };
        } else if (fromList) {
            const d = readJson(sessionStorage, 'kinoPdfSrc', null);
            if (d && Array.isArray(d.items)) { raw = d.items; name = String(d.name || ''); from = Array.isArray(d.from) ? d.from : null; }
        } else {
            let d = readJson(ls, 'kinoWaSel', null);
            if (!d || !Array.isArray(d.items)) d = readJson(sessionStorage, 'kinoWaSel', null);
            if (d && Array.isArray(d.items)) raw = d.items;
        }
        const seen = new Set();
        const items = [];
        raw.forEach((x) => {
            if (!x || !x.id || seen.has(x.id)) return;
            seen.add(x.id);
            items.push({ id: String(x.id), code: code(x.sku || x.id) });
        });
        return { items, name, fromList, from, cut: Math.max(0, items.length - MAX_ITEMS) };
    }

    const src = loadItems();
    // Catálogo con filtros: se pide la lista al servidor una vez y se recarga la página con ella
    if (src.pending) {
        const st = $('cpFilterSt');
        const say = (t) => { if (st) { st.textContent = t; st.hidden = false; } };
        say('⏳ Buscando las fotos que cumplen los filtros…');
        fetch('/catalogo-pdf/lista' + location.search, { headers: { Accept: 'application/json' } })
            .then((r) => r.json())
            .then((d) => {
                if (!d || !Array.isArray(d.items)) throw new Error((d && d.error) || 'Respuesta inválida');
                if (!d.items.length) { say('No hay productos con foto que cumplan esos filtros. Prueba con menos filtros.'); $('cpEmpty').hidden = false; return; }
                try { sessionStorage.setItem('kinoPdfFiltro', JSON.stringify({ qs: location.search, name: d.name || '', items: d.items, total: d.total })); }
                catch (e) { say('No se pudo preparar la lista en este dispositivo (memoria llena).'); return; }
                location.reload();
            })
            .catch(() => say('No se pudo armar la lista. Revisa la conexión e intenta de nuevo.'));
        return;
    }
    if (new URLSearchParams(location.search).get('desde') === 'filtro') {
        const d = readJson(sessionStorage, 'kinoPdfFiltro', null);
        const st = $('cpFilterSt');
        if (st && d) {
            st.textContent = d.total > src.items.length
                ? `✓ ${d.total} productos cumplen los filtros; entran los primeros ${src.items.length} (máximo ${MAX_ITEMS}).`
                : `✓ ${src.items.length} foto${src.items.length === 1 ? '' : 's'} con estos filtros.`;
            st.hidden = false;
        }
    }
    let items = src.items.slice(0, MAX_ITEMS); // se puede quitar productos de la lista antes de generar (✕ Quitar)
    const texts = asMap(readJson(ls, 'kinoPdfTexts', {}));
    const heads = asMap(readJson(ls, 'kinoPdfHeads', {}));
    const saved = asMap(readJson(ls, 'kinoPdfOpts', {}));
    // Antes había un campo "Contacto" (arriba); ahora es el pie de catálogo
    if (saved.footer == null && saved.contact) saved.footer = saved.contact;
    const opts = Object.assign({ title: '', subtitle: '', footer: '', per: 6, c1: '#1c1c1e', c2: '#c9a84c', open: true, price: true, total: true }, saved);
    // Precio cambiado a mano por código (pesos, entero); lo que no está aquí usa el precio del visor
    const prices = asMap(readJson(ls, 'kinoPdfPrices', {}));
    const toNum = (v) => { const d = String(v == null ? '' : v).replace(/[^\d]/g, ''); return d ? Math.min(+d, 999999999999) : 0; };
    const money = (n) => '$' + String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    // Antes el precio se escribía en el texto libre: si el texto de un código es solo un precio, pasa a su casilla
    Object.keys(texts).forEach((k) => {
        const m = /^\s*(?:precio\s*:?)?\s*\$?\s*([\d][\d.,]*)\s*$/i.exec(String(texts[k] || ''));
        if (m && toNum(m[1]) >= 100 && prices[k] == null) { prices[k] = toNum(m[1]); texts[k] = ''; }
    });
    delete opts.contact;
    if (![1, 2, 4, 6, 9].includes(+opts.per)) opts.per = 6;
    const HEX = /^#[0-9a-f]{6}$/i;
    if (!HEX.test(opts.c1)) opts.c1 = '#1c1c1e';
    if (!HEX.test(opts.c2)) opts.c2 = '#c9a84c';
    // Lista de un catálogo con nombre (enlace /c/…, catálogo guardado): ese nombre es el título (se puede cambiar)
    if (src.name) opts.title = src.name;
    // Miga del medio: de dónde vino la lista (enlace /c/…, Enviar catálogo, catálogo guardado)
    if (src.from && typeof src.from[0] === 'string' && /^\/[\w\/-]*$/.test(String(src.from[1] || ''))) {
        const mid = document.querySelector('#cpCrumbs a[href="/mi-seleccion"]');
        if (mid) { mid.textContent = src.from[0].slice(0, 40); mid.setAttribute('href', src.from[1]); }
    }
    if (src.fromList) {
        const back = document.querySelector('.header-inner a.btn');
        if (back && history.length > 1) { back.textContent = '← Volver'; back.addEventListener('click', (e) => { e.preventDefault(); history.back(); }); }
    }
    let logo = readJson(ls, 'kinoPdfLogo', null); // {src: dataURL PNG, w, h}
    if (!logo || !logo.src) logo = null;

    $('cpCount').textContent = items.length ? '(' + items.length + ')' : '';
    $('cpEmpty').hidden = !!items.length;
    if (!items.length && $('cpFilter')) $('cpFilter').open = true; // sin fotos: los filtros son el camino
    $('cpBody').hidden = !items.length;
    $('cpBar').hidden = !items.length;
    if (!items.length) return;

    // ---- Colores ----
    const rgb = (h) => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16));
    const lum = (h) => {
        const [r, g, b] = rgb(h).map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
    };
    const contrast = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
    const onColor = (h) => (contrast(h, '#ffffff') >= contrast(h, '#1a1a1a') ? '#ffffff' : '#1a1a1a');
    // Un color sobre fondo blanco: si es muy claro (no se leería), se usa casi negro
    const onWhite = (h) => (contrast(h, '#ffffff') >= 2.2 ? h : '#2a2a2a');
    // Subtítulo sobre la franja: el secundario si se lee, si no el color del texto de la franja
    const subOnBand = () => (contrast(opts.c2, opts.c1) >= 2.2 ? opts.c2 : onColor(opts.c1));
    const PRESETS = [
        ['Negro y dorado', '#1c1c1e', '#c9a84c'],
        ['Azul y plata', '#1e3a5f', '#b8c4d2'],
        ['Verde y crema', '#1f4d3a', '#e0c98f'],
        ['Vino y rosa', '#5a1e2c', '#e8b4b8'],
        ['Grafito y naranja', '#2f3640', '#e1813a'],
        ['Blanco y negro', '#f4f4f2', '#1c1c1e'],
    ];
    $('cpPresets').innerHTML = PRESETS.map(([n, a, b], i) => `<button type="button" class="cp-preset" data-i="${i}" title="${esc(n)}"><span style="background:${a}"></span><span style="background:${b}"></span><small>${esc(n)}</small></button>`).join('');

    // ---- Pantalla ----
    const list = $('cpList');
    list.innerHTML = items.map((it, i) => `<li class="ms-item cp-item" data-id="${esc(it.id)}">
            <div class="cp-headrow"${heads[it.id] ? '' : ' hidden'}><input type="text" maxlength="50" data-head="${esc(it.id)}" value="${esc(heads[it.id] || '')}" placeholder="Subtítulo de sección (ej.: Relojes de dama)"><button type="button" data-a="nohead" title="Quitar subtítulo">✕</button></div>
            <span class="ms-n">${i + 1}</span>
            <img src="https://lh3.googleusercontent.com/d/${encodeURIComponent(it.id)}=s400" alt="" loading="lazy">
            <span class="cp-info"><span class="cp-pname" data-nm="${esc(it.code)}"></span>
                <span class="cp-info-top"><strong>${esc(it.code)}</strong><span class="cp-stock" data-sk="${esc(it.code)}" hidden></span><button type="button" class="cp-addhead" data-a="head"${heads[it.id] ? ' hidden' : ''}>＋ Subtítulo</button><button type="button" class="cp-del" data-a="del" title="Quitar este producto de la lista" aria-label="Quitar ${esc(it.code)} de la lista">✕ Quitar</button></span>
                <span class="cp-price-row"><span>Precio</span><input type="text" class="cp-price" inputmode="numeric" maxlength="16" data-pcode="${esc(it.code)}" value="${prices[it.code] != null ? esc(money(prices[it.code])) : ''}" placeholder="Sin precio" aria-label="Precio de ${esc(it.code)}"><button type="button" data-a="preset" title="Volver al precio del visor" hidden>↩</button><em></em></span>
                <textarea rows="2" maxlength="120" data-code="${esc(it.code)}" placeholder="Otra información (opcional)">${esc(texts[it.code] || '')}</textarea>
            </span></li>`).join('');

    $('cpTitle').value = opts.title;
    $('cpSub').value = opts.subtitle;
    $('cpFoot').value = opts.footer;
    $('cpC1').value = opts.c1;
    $('cpC2').value = opts.c2;
    document.querySelectorAll('input[name="cpPer"]').forEach((r) => { r.checked = +r.value === +opts.per; });
    $('cpOpen').checked = opts.open !== false;
    $('cpNames').checked = opts.names !== false;
    $('cpPrice').checked = opts.price !== false;
    $('cpVisor').checked = opts.visor !== false;
    $('cpTotalPdf').checked = opts.total !== false;
    if (src.cut) warn(`El PDF admite hasta ${MAX_ITEMS} fotos: se dejaron las primeras ${MAX_ITEMS} (sobran ${src.cut}).`);

    // Precio de cada código (decisión del dueño 2026-11-24: sale por defecto, con casilla para quitarlo;
    // 2026-11-25: se puede cambiar por código antes de generar y se muestra el total)
    const autoPrice = {}; // código → pesos (del visor)
    const useVisor = () => opts.visor !== false; // «Usar precio del visor»: apagado, solo sale el que escribas
    const priceOf = (code) => (prices[code] != null ? prices[code] : (useVisor() ? (autoPrice[code] || 0) : 0));
    let codesInList = [...new Set(items.map((it) => it.code))];
    const names = {}, brands = {}; // código → nombre del producto (va encima del código) / marca (resumen final)
    const nameOf = (code) => (opts.names !== false ? clean(names[code] || '') : '');
    function drawNames() {
        list.classList.toggle('no-names', opts.names === false);
        $('cpPrev').classList.toggle('no-names', opts.names === false);
        list.querySelectorAll('.cp-pname').forEach((e) => { e.textContent = names[e.dataset.nm] || ''; });
    }
    try {
        fetch('/api/nombres?codes=' + encodeURIComponent(codesInList.slice(0, 400).join(',')), { headers: { Accept: 'application/json' } })
            .then((r) => r.json()).then((d) => { Object.keys(d || {}).forEach((k) => { names[k] = String((d[k] && d[k].n) || ''); brands[k] = String((d[k] && d[k].m) || ''); }); drawNames(); }).catch(() => {});
    } catch (e) { /* sin nombres */ }
    // Aviso de inventario (solo en pantalla, nunca va en el PDF): marca los productos con stock cero o bajo para quitarlos antes de generar
    const stockInfo = {}; // código → {l: 'cero'|'bajo'|'ok', n?: cantidad}
    function drawStock() {
        list.querySelectorAll('.cp-stock').forEach((e) => {
            const s = stockInfo[e.dataset.sk], bad = s && (s.l === 'cero' || s.l === 'bajo');
            e.hidden = !s;
            if (s) { e.className = 'cp-stock ' + s.l; e.textContent = 'Inventario: ' + (s.n != null ? s.n : (s.l === 'cero' ? '0' : s.l === 'bajo' ? 'bajo' : 'hay')) + (s.l === 'cero' ? ' · sin stock' : s.l === 'bajo' ? ' · bajo' : ''); }
            e.closest('.cp-item').classList.toggle('is-lowstock', !!bad);
        });
        const cero = codesInList.filter((c) => stockInfo[c] && stockInfo[c].l === 'cero');
        const bajo = codesInList.filter((c) => stockInfo[c] && stockInfo[c].l === 'bajo');
        const box = $('cpStockWarn');
        box.hidden = !(cero.length || bajo.length);
        if (box.hidden) return;
        $('cpStockTxt').textContent = '📦 Inventario: ' + (cero.length ? cero.length + ' sin stock' : '') + (cero.length && bajo.length ? ' y ' : '') + (bajo.length ? bajo.length + ' con stock bajo' : '') +
            '. Revisa antes de enviar el catálogo: este aviso no sale en el PDF.';
        $('cpStockDel').hidden = !cero.length;
        $('cpStockDel').textContent = '✕ Quitar los ' + cero.length + ' sin stock';
    }
    try {
        fetch('/api/stock?codes=' + encodeURIComponent(codesInList.slice(0, 400).join(',')), { headers: { Accept: 'application/json' } })
            .then((r) => r.json()).then((d) => { Object.keys(d || {}).forEach((k) => { stockInfo[k] = d[k]; }); drawStock(); }).catch(() => {});
    } catch (e) { /* sin aviso de inventario */ }
    $('cpStockDel').addEventListener('click', () => {
        items.filter((it) => stockInfo[it.code] && stockInfo[it.code].l === 'cero').map((it) => it.id).forEach((id) => removeItem(id));
    });
    const txt = (code) => {
        const p = opts.price !== false ? priceOf(code) : 0;
        const t = clean(texts[code]);
        return [p ? money(p) : '', t].filter(Boolean).join('\n');
    };
    function totals() {
        let sum = 0; const none = [];
        codesInList.forEach((c) => { const p = priceOf(c); if (p) sum += p; else none.push(c); });
        return { sum, none, n: codesInList.length };
    }
    function drawPrices() {
        const on = opts.price !== false;
        $('cpMoneyOn').hidden = !on;
        list.classList.toggle('no-price', !on);
        $('cpPrev').classList.toggle('no-price', !on);
        list.querySelectorAll('.cp-price').forEach((inp) => {
            const c = inp.dataset.pcode, a = useVisor() ? autoPrice[c] : 0;
            inp.placeholder = a ? money(a) : 'Sin precio';
            if (document.activeElement !== inp) inp.value = prices[c] != null ? money(prices[c]) : '';
            const edited = prices[c] != null && prices[c] !== (a || 0);
            const row = inp.parentNode;
            row.querySelector('button').hidden = !(prices[c] != null && a);
            row.querySelector('em').textContent = edited ? (a ? 'cambiado (visor ' + money(a) + ')' : 'escrito a mano') : (a ? 'del visor' : '');
            row.classList.toggle('is-edited', edited);
            row.classList.toggle('is-none', !priceOf(c));
        });
        const t = totals();
        $('cpTotal').innerHTML = `Total: <b>${money(t.sum)}</b> <small>· ${t.n} referencia${t.n === 1 ? '' : 's'}${t.none.length ? ', ' + (t.n - t.none.length) + ' con precio' : ''}</small>`;
        $('cpNoPrice').hidden = !t.none.length;
        $('cpNoPrice').textContent = t.none.length ? `⚠️ Sin precio (${t.none.length}): ${t.none.slice(0, 12).join(', ')}${t.none.length > 12 ? '…' : ''}. Escríbelo en su casilla o sale sin precio.` : '';
    }
    function savePrices() {
        if (!writeJson('kinoPdfPrices', prices)) msg('⚠️ No se pudieron guardar los precios en este dispositivo (memoria llena).');
    }
    try {
        fetch('/api/precios?codes=' + encodeURIComponent(codesInList.slice(0, 400).join(',')), { headers: { Accept: 'application/json' } })
            .then((r) => r.json()).then((d) => {
                Object.keys(d || {}).forEach((k) => { const n = toNum(d[k]); if (n) autoPrice[k] = n; });
                // Un precio guardado igual al del visor ya no cuenta como cambiado
                Object.keys(prices).forEach((k) => { if (autoPrice[k] && prices[k] === autoPrice[k] && useVisor()) delete prices[k]; });
                savePrices(); drawPrices();
            }).catch(() => {});
    } catch (e) { /* sin precios automáticos */ }

    function warn(t) { const w = $('cpWarn'); w.textContent = t || ''; w.hidden = !t; }
    function msg(t) { $('cpMsg').textContent = t || ''; }

    // Vista previa en pequeño (misma lógica de colores que el PDF)
    function drawPreview() {
        const p = $('cpPrev');
        p.style.setProperty('--p1', opts.c1);
        p.style.setProperty('--p2', opts.c2);
        p.style.setProperty('--pon', onColor(opts.c1));
        p.style.setProperty('--psub', subOnBand());
        p.style.setProperty('--pcode', onWhite(opts.c1));
        $('cpPrevTitle').textContent = opts.title.trim() || 'Título del catálogo';
        $('cpPrevSub').textContent = opts.subtitle.trim();
        $('cpPrevFoot').textContent = opts.footer.trim() || 'Pie de catálogo (contacto)';
        $('cpPrevLogo').innerHTML = logo ? `<img src="${logo.src}" alt="">` : '';
        $('cpPrevLogo').hidden = !logo;
        p.classList.toggle('no-open', opts.open === false);
        document.querySelectorAll('.cp-preset').forEach((b) => {
            const [, a, c] = PRESETS[+b.dataset.i];
            b.classList.toggle('on', a === opts.c1.toLowerCase() && c === opts.c2.toLowerCase());
        });
    }
    drawPreview();
    drawPrices();
    if (Object.keys(prices).length) { savePrices(); writeJson('kinoPdfTexts', texts); }

    let saveT;
    function saveTexts() {
        clearTimeout(saveT);
        saveT = setTimeout(() => {
            // Solo lo que tiene texto (lo vacío no ocupa espacio)
            Object.keys(texts).forEach((k) => { if (!texts[k]) delete texts[k]; });
            Object.keys(heads).forEach((k) => { if (!heads[k]) delete heads[k]; });
            if (!writeJson('kinoPdfTexts', texts) || !writeJson('kinoPdfHeads', heads)) msg('⚠️ No se pudieron guardar los textos en este dispositivo (memoria llena).');
        }, 300);
    }
    function saveOpts() { writeJson('kinoPdfOpts', opts); drawPreview(); }

    // Un texto por código: si el mismo código tiene varias fotos, todas muestran lo mismo
    list.addEventListener('input', (e) => {
        const el = e.target;
        if (el.dataset.head) { heads[el.dataset.head] = el.value; saveTexts(); stale(); return; }
        if (el.dataset.pcode) {
            // Precio de un código: vacío = el del visor; las otras fotos del mismo código cambian igual
            const c = el.dataset.pcode;
            if (el.value.trim() === '') delete prices[c]; else prices[c] = toNum(el.value);
            list.querySelectorAll('.cp-price').forEach((o) => { if (o !== el && o.dataset.pcode === c) o.value = el.value; });
            savePrices(); drawPrices(); stale(); return;
        }
        if (el.tagName !== 'TEXTAREA') return;
        const c = el.dataset.code;
        texts[c] = el.value;
        list.querySelectorAll('textarea').forEach((o) => { if (o !== el && o.dataset.code === c) o.value = el.value; });
        saveTexts(); stale();
    });
    // Quitar un producto de la lista (solo de este PDF; la selección guardada no cambia). Recalcula conteo y total al instante.
    function removeItem(id) {
        const i = items.findIndex((it) => it.id === id);
        if (i < 0) return;
        items.splice(i, 1);
        const li = list.querySelector('.cp-item[data-id="' + (window.CSS && CSS.escape ? CSS.escape(id) : id) + '"]');
        if (li) li.remove();
        list.querySelectorAll('.ms-n').forEach((n, k) => { n.textContent = k + 1; });
        codesInList = [...new Set(items.map((it) => it.code))];
        $('cpCount').textContent = items.length ? '(' + items.length + ')' : '';
        if (!items.length) { $('cpBody').hidden = true; $('cpBar').hidden = true; $('cpEmpty').hidden = false; }
        drawPrices(); drawStock(); stale();
        msg('Quitaste ' + (items.length ? 'un producto: quedan ' + items.length + '.' : 'el último producto.') + ' Recarga la página para recuperar la lista.');
    }
    list.addEventListener('focusout', (e) => { if (e.target.classList && e.target.classList.contains('cp-price')) drawPrices(); });
    list.addEventListener('click', (e) => {
        const b = e.target.closest('button[data-a]');
        if (!b) return;
        const li = b.closest('.cp-item');
        if (b.dataset.a === 'preset') {
            const inp = b.parentNode.querySelector('.cp-price');
            delete prices[inp.dataset.pcode]; savePrices(); drawPrices(); stale(); return;
        }
        if (b.dataset.a === 'del') { removeItem(li.dataset.id); return; }
        const row = li.querySelector('.cp-headrow');
        const input = row.querySelector('input');
        if (b.dataset.a === 'head') {
            row.hidden = false; li.querySelector('.cp-addhead').hidden = true; input.focus();
        } else {
            input.value = ''; heads[li.dataset.id] = '';
            row.hidden = true; li.querySelector('.cp-addhead').hidden = false;
            saveTexts(); stale();
        }
    });
    const bindOpt = (id, key) => $(id).addEventListener('input', (e) => { opts[key] = e.target.value; saveOpts(); stale(); });
    bindOpt('cpTitle', 'title');
    bindOpt('cpSub', 'subtitle');
    bindOpt('cpFoot', 'footer');
    bindOpt('cpC1', 'c1');
    bindOpt('cpC2', 'c2');
    $('cpPresets').addEventListener('click', (e) => {
        const b = e.target.closest('.cp-preset');
        if (!b) return;
        const [, a, c] = PRESETS[+b.dataset.i];
        opts.c1 = a; opts.c2 = c;
        $('cpC1').value = a; $('cpC2').value = c;
        saveOpts(); stale();
    });
    document.querySelectorAll('input[name="cpPer"]').forEach((r) => r.addEventListener('change', () => { opts.per = +r.value; saveOpts(); stale(); }));
    $('cpVisor').addEventListener('change', (e) => { opts.visor = e.target.checked; saveOpts(); drawPrices(); stale(); });
    $('cpPrice').addEventListener('change', (e) => { opts.price = e.target.checked; saveOpts(); drawPrices(); stale(); });
    $('cpTotalPdf').addEventListener('change', (e) => { opts.total = e.target.checked; saveOpts(); stale(); });
    $('cpPctApply').addEventListener('click', () => {
        const pct = parseFloat(String($('cpPct').value).replace(',', '.'));
        if (!isFinite(pct) || pct === 0 || pct < -90 || pct > 500) { $('cpPct').focus(); msg('Escribe un porcentaje (ej.: 10 para subir, −10 para bajar).'); return; }
        let n = 0;
        codesInList.forEach((c) => { const p = priceOf(c); if (p) { prices[c] = Math.round(p * (1 + pct / 100) / 100) * 100; n++; } });
        $('cpPct').value = '';
        msg(n ? `Precios ${pct > 0 ? 'subidos' : 'bajados'} ${Math.abs(pct)} % en ${n} código${n === 1 ? '' : 's'} (redondeado a $100).` : 'No hay precios para ajustar.');
        savePrices(); drawPrices(); stale();
    });
    $('cpPriceReset').addEventListener('click', () => {
        const mine = codesInList.filter((c) => prices[c] != null);
        if (!mine.length) { msg('Todos los precios ya son los del visor.'); return; }
        if (!confirm(`¿Volver al precio del visor en ${mine.length} código${mine.length === 1 ? '' : 's'}?`)) return;
        mine.forEach((c) => delete prices[c]);
        msg(''); savePrices(); drawPrices(); stale();
    });
    $('cpNames').addEventListener('change', (e) => { opts.names = e.target.checked; saveOpts(); drawNames(); stale(); });
    $('cpOpen').addEventListener('change', (e) => { opts.open = e.target.checked; saveOpts(); stale(); });

    function bulk(mode) {
        const t = $('cpBulkText').value.trim();
        if (mode !== 'clear' && !t) { $('cpBulkText').focus(); msg('Escribe el texto rápido primero.'); return; }
        if (mode === 'clear' && !confirm('¿Borrar los textos de todas las fotos de esta lista?')) return;
        items.forEach((it) => {
            if (mode === 'all') texts[it.code] = t;
            else if (mode === 'empty' && !(texts[it.code] || '').trim()) texts[it.code] = t;
            else if (mode === 'clear') texts[it.code] = '';
        });
        list.querySelectorAll('textarea').forEach((ta) => { ta.value = texts[ta.dataset.code] || ''; });
        msg(''); saveTexts(); stale();
    }
    $('cpBulkAll').addEventListener('click', () => bulk('all'));
    $('cpBulkEmpty').addEventListener('click', () => bulk('empty'));
    $('cpBulkClear').addEventListener('click', () => bulk('clear'));

    // ---- Logo del usuario (opcional; PNG ≤ 400 px en el dispositivo) ----
    function drawLogo() {
        $('cpLogoImg').hidden = !logo;
        $('cpLogoNone').hidden = !!logo;
        $('cpLogoDel').hidden = !logo;
        if (logo) $('cpLogoImg').src = logo.src; else $('cpLogoImg').removeAttribute('src');
        drawPreview();
    }
    drawLogo();
    $('cpLogoFile').addEventListener('change', async (e) => {
        const f = e.target.files && e.target.files[0];
        e.target.value = '';
        if (!f) return;
        try {
            const img = await bitmap(f);
            const k = Math.min(1, 400 / Math.max(img.width, img.height));
            const c = document.createElement('canvas');
            c.width = Math.max(1, Math.round(img.width * k)); c.height = Math.max(1, Math.round(img.height * k));
            c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
            if (img.close) img.close();
            logo = { src: c.toDataURL('image/png'), w: c.width, h: c.height };
            if (!writeJson('kinoPdfLogo', logo)) msg('El logo sale en este PDF, pero no se pudo guardar para la próxima vez (memoria llena).');
            else msg('');
            drawLogo(); stale();
        } catch (err) { msg('No se pudo leer esa imagen. Prueba con una foto PNG o JPG.'); }
    });
    $('cpLogoDel').addEventListener('click', () => {
        logo = null;
        try { ls && ls.removeItem('kinoPdfLogo'); } catch (e) {}
        drawLogo(); stale();
    });

    // ---- Fotos y texto del PDF: piezas comunes en pdf_shared.js (window.KinoPdf) ----
    const { bitmap, prepare, clean, lostChars } = KP;

    // ---- Generar ----
    let pdfFile = null;
    let busy = false;
    function stale() {
        if (busy) return;
        pdfFile = null;
        $('cpShare').hidden = true;
        $('cpDown').hidden = true; $('cpPreview').hidden = true;
        $('cpNameRow').hidden = true;
        $('cpMake').textContent = '📄 Generar PDF';
    }

    const LAYOUT = { 1: [1, 1], 2: [1, 2], 4: [2, 2], 6: [2, 3], 9: [3, 3] };
    const MAXPX = { 1: 1400, 2: 1100, 4: 900, 6: 750, 9: 560 };
    const today = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
    const fileName = () => (clean(opts.title).replace(/[^\wÁÉÍÓÚÜÑáéíóúüñ -]+/g, '').trim().replace(/\s+/g, '_') || 'Catalogo') + '_' + today() + '.pdf';
    const mb = KP.mb;

    // Ubica cada foto (y cada subtítulo de sección) en su página. Un subtítulo empieza fila nueva y nunca queda
    // solo al final de una página.
    function layout(rows, g, hm) {
        const out = [];
        let page = 0, y = g.top, col = 0;
        const newPage = () => { page++; y = g.top; col = 0; };
        rows.forEach((r) => {
            const head = hm[r.it.id] || '';
            if (head) {
                if (col > 0) { y += g.ch + g.gap; col = 0; }
                if (y + g.headH + g.ch > g.bottom + 0.01 && y > g.top) newPage();
                out.push({ type: 'head', page, y, text: head });
                y += g.headH;
            }
            if (col === 0 && y + g.ch > g.bottom + 0.01 && y > g.top) newPage();
            out.push({ type: 'item', page, x: g.M + col * (g.cw + g.gap), y, r });
            col++;
            if (col === g.cols) { col = 0; y += g.ch + g.gap; }
        });
        return { boxes: out, pages: page + 1 };
    }

    async function make() {
        if (busy) return;
        if (!window.jspdf || !window.jspdf.jsPDF) { msg('El generador de PDF no cargó. Revisa la conexión y recarga la página.'); return; }
        busy = true;
        const btn = $('cpMake');
        btn.disabled = true;
        $('cpShare').hidden = true; $('cpDown').hidden = true; $('cpPreview').hidden = true; $('cpNameRow').hidden = true;
        pdfFile = null;
        const per = +opts.per;
        const maxPx = MAXPX[per];
        warn(src.cut ? `El PDF admite hasta ${MAX_ITEMS} fotos: se dejaron las primeras ${MAX_ITEMS} (sobran ${src.cut}).` : '');
        list.querySelectorAll('.cp-item.is-bad').forEach((li) => li.classList.remove('is-bad'));
        try {
            // 1) Fotos: 4 a la vez, en orden
            const ready = new Array(items.length);
            const bad = [];
            let done = 0, next = 0;
            const worker = async () => {
                while (next < items.length) {
                    const i = next++;
                    try { ready[i] = await prepare(items[i].id, maxPx); } catch (e) { ready[i] = null; bad.push(items[i]); }
                    done++;
                    btn.textContent = `⏳ Fotos ${done}/${items.length}`;
                    msg(`Preparando fotos: ${done} de ${items.length}…`);
                }
            };
            await Promise.all([worker(), worker(), worker(), worker()]);
            const rows = items.map((it, i) => ({ it, img: ready[i] })).filter((x) => x.img);
            bad.forEach((it) => { const li = list.querySelector(`.cp-item[data-id="${CSS.escape(it.id)}"]`); if (li) li.classList.add('is-bad'); });
            if (!rows.length) throw new Error('ninguna foto bajó. Revisa la conexión e intenta otra vez.');
            // Un subtítulo puesto en una foto que no bajó pasa a la siguiente que sí está
            let carry = '';
            const headsUse = {};
            items.forEach((it, i) => {
                const h = clean(heads[it.id]);
                if (!ready[i]) { if (h) carry = h; return; }
                if (h || carry) headsUse[it.id] = h || carry;
                carry = '';
            });

            // 2) Medidas (mm) y colores
            const { jsPDF } = window.jspdf;
            const doc = new jsPDF({ unit: 'mm', format: 'a4', compress: true });
            const W = 210, H = 297, M = 12, GAP = 5;
            const [cols, rowsPerPage] = LAYOUT[per];
            const title = clean(opts.title), subtitle = clean(opts.subtitle), footer = clean(opts.footer);
            const big = !!(title || subtitle || logo);
            const bandH = big ? 26 : 9;
            const top = bandH + 1.2 + 7;
            const footLines = (() => { doc.setFont('helvetica', 'normal'); doc.setFontSize(8.5); return footer ? doc.splitTextToSize(footer, W - 2 * M - 24).slice(0, 2) : []; })();
            const bottom = H - (footLines.length > 1 ? 21 : 18);
            const cw = (W - 2 * M - (cols - 1) * GAP) / cols;
            // Con subtítulos de sección se guarda espacio para uno por página, así cada página sigue llevando sus N fotos
            const HEAD_H = 12;
            const ch = (bottom - top - (Object.keys(headsUse).length ? HEAD_H : 0) - (rowsPerPage - 1) * GAP) / rowsPerPage;
            const codePt = cols === 1 ? 16 : cols === 2 ? 12 : 10, textPt = cols === 1 ? 12 : cols === 2 ? 10 : 8.5;
            const lh = (pt) => pt * 0.3528 * 1.25;
            const anyText = rows.some((r) => txt(r.it.code));
            // Nombre del producto (hasta 2 líneas) encima del código: se reserva su altura para no encimarse con la foto
            const namePt = cols === 1 ? 11 : cols === 2 ? 9 : 7.5;
            const anyName = rows.some((r) => nameOf(r.it.code));
            const nameH = anyName ? 2 * lh(namePt) + 1 : 0;
            // Botón «Abrir foto» (activado por defecto): enlace a la foto en Drive, sin mostrar la dirección
            const openBtn = opts.open !== false, BTN_H = cols <= 2 ? 6.5 : 5.5, btnPt = cols <= 2 ? 9 : 7.5;
            const textH = nameH + lh(codePt) + 3 + (anyText ? 3 * lh(textPt) : 0) + 3 + (openBtn ? BTN_H + 2 : 0);
            const c1 = rgb(opts.c1), c2 = rgb(opts.c2), on1 = rgb(onColor(opts.c1)), sub1 = rgb(subOnBand()), ink1 = rgb(onWhite(opts.c1));
            const { boxes, pages } = layout(rows, { M, top, bottom, cw, ch, cols, gap: GAP, headH: HEAD_H }, headsUse);
            // Página final de resumen (con «Poner el total»): total grande, cantidades y resumen por marcas
            let sumData = null;
            if (opts.price !== false && opts.total !== false) {
                const cs = [...new Set(rows.map((r) => r.it.code))];
                const sum = cs.reduce((a, c) => a + priceOf(c), 0), withP = cs.filter((c) => priceOf(c)).length;
                if (sum) {
                    const by = {};
                    cs.forEach((c) => { const m = clean(brands[c] || '') || 'Sin marca'; const o = by[m] || (by[m] = { m, n: 0, sum: 0 }); o.n++; o.sum += priceOf(c); });
                    sumData = { sum, withP, n: cs.length, fotos: rows.length, brands: Object.values(by).sort((a, b) => b.sum - a.sum || b.n - a.n) };
                }
            }
            const totalPages = pages + (sumData ? 1 : 0);
            const emojis = rows.some((r) => lostChars(txt(r.it.code)) || lostChars(heads[r.it.id]) || lostChars(nameOf(r.it.code))) || lostChars(opts.title) || lostChars(opts.subtitle) || lostChars(opts.footer);

            const lines = (t, width) => {
                doc.setFont('helvetica', 'normal'); doc.setFontSize(textPt);
                let ls2 = doc.splitTextToSize(t, width);
                if (ls2.length > 3) {
                    ls2 = ls2.slice(0, 3);
                    let last = ls2[2];
                    while (last.length && doc.getTextWidth(last + '…') > width) last = last.slice(0, -1);
                    ls2[2] = last.replace(/\s+$/, '') + '…';
                }
                return ls2;
            };
            const fit = (t, width) => doc.splitTextToSize(t, width)[0] || '';
            let cutText = false;

            function drawFrame(p) {
                // Franja superior a todo el ancho con logo, título y subtítulo; línea fina del secundario debajo
                doc.setFillColor(...c1); doc.rect(0, 0, W, bandH, 'F');
                doc.setFillColor(...c2); doc.rect(0, bandH, W, 1.2, 'F');
                if (big) {
                    let x = M;
                    if (logo) {
                        const k = Math.min(34 / logo.w, 15 / logo.h);
                        const lw = logo.w * k, lhh = logo.h * k;
                        const pw = lw + 4, ph = lhh + 4;
                        doc.setFillColor(255, 255, 255);
                        doc.roundedRect(M, (bandH - ph) / 2, pw, ph, 2, 2, 'F');
                        doc.addImage(logo.src, 'PNG', M + 2, (bandH - lhh) / 2, lw, lhh, 'kinoLogo', 'FAST');
                        x = M + pw + 6;
                    }
                    const tw = W - M - x;
                    if (title) {
                        doc.setFont('helvetica', 'bold'); doc.setFontSize(19); doc.setTextColor(...on1);
                        doc.text(fit(title, tw), x, subtitle ? 12.5 : 15.5);
                    }
                    if (subtitle) {
                        doc.setFont('helvetica', 'normal'); doc.setFontSize(10.5); doc.setTextColor(...sub1);
                        doc.text(fit(subtitle, tw), x, title ? 19.5 : 15);
                    }
                }
                // Pie: línea del secundario, texto de contacto a la izquierda y número de página a la derecha
                const fy = H - (footLines.length > 1 ? 15 : 12);
                doc.setDrawColor(...c2); doc.setLineWidth(0.4); doc.line(M, fy, W - M, fy);
                doc.setFont('helvetica', 'normal'); doc.setFontSize(8.5); doc.setTextColor(85, 85, 85);
                footLines.forEach((ln, i) => doc.text(ln, M, fy + 5 + i * 4));
                doc.setFont('helvetica', 'bold'); doc.setTextColor(...ink1);
                doc.text(`${p + 1} / ${totalPages}`, W - M, fy + 5, { align: 'right' });
            }

            // 3) Páginas
            let cur = -1;
            for (const b of boxes) {
                if (b.page !== cur) {
                    if (cur >= 0) doc.addPage();
                    cur = b.page;
                    btn.textContent = `⏳ Página ${cur + 1}/${totalPages}`;
                    msg(`Armando página ${cur + 1} de ${totalPages}…`);
                    await new Promise((ok) => setTimeout(ok, 0)); // deja respirar la pantalla
                    drawFrame(cur);
                }
                if (b.type === 'head') {
                    doc.setFont('helvetica', 'bold'); doc.setFontSize(13); doc.setTextColor(...ink1);
                    const t = fit(b.text, W - 2 * M - 20);
                    doc.text(t, M, b.y + 6.5);
                    const ex = M + doc.getTextWidth(t) + 4;
                    doc.setDrawColor(...c2); doc.setLineWidth(0.5);
                    if (ex < W - M) doc.line(ex, b.y + 5, W - M, b.y + 5);
                    continue;
                }
                const { x: cx, y: cy, r } = b;
                // Tarjeta blanca con borde muy suave
                doc.setDrawColor(228, 228, 228); doc.setLineWidth(0.25);
                doc.roundedRect(cx, cy, cw, ch, 2.5, 2.5, 'S');
                // Foto entera (sin recortar), centrada en su recuadro
                const bw = cw - 6, bh = ch - textH - 5;
                const s = Math.min(bw / r.img.w, bh / r.img.h);
                const iw = r.img.w * s, ih = r.img.h * s;
                doc.addImage(r.img.data, 'JPEG', cx + 3 + (bw - iw) / 2, cy + 3 + (bh - ih) / 2, iw, ih, undefined, 'FAST');
                // Código (primario), raya corta (secundario) y texto del cliente
                let ty = cy + 3 + bh + 2;
                const nm = nameOf(r.it.code);
                if (nm) {
                    doc.setFont('helvetica', 'normal'); doc.setFontSize(namePt); doc.setTextColor(40, 40, 40);
                    let nl = doc.splitTextToSize(nm, bw);
                    if (nl.length > 2) {
                        nl = nl.slice(0, 2);
                        let last = nl[1];
                        while (last.length && doc.getTextWidth(last + '…') > bw) last = last.slice(0, -1);
                        nl[1] = last.replace(/\s+$/, '') + '…';
                    }
                    // Una sola línea queda pegada al código (abajo del bloque de 2 líneas)
                    let ny = ty + lh(namePt) * 0.8 + (nl.length === 1 ? lh(namePt) : 0);
                    nl.forEach((ln) => { doc.text(ln, cx + cw / 2, ny, { align: 'center' }); ny += lh(namePt); });
                }
                ty += nameH + lh(codePt) * 0.8;
                doc.setTextColor(...ink1); doc.setFont('helvetica', 'bold'); doc.setFontSize(codePt);
                doc.text(fit(clean(r.it.code), bw), cx + cw / 2, ty, { align: 'center' });
                ty += 2.2;
                doc.setDrawColor(...c2); doc.setLineWidth(0.6);
                doc.line(cx + cw / 2 - 5, ty, cx + cw / 2 + 5, ty);
                const t = txt(r.it.code);
                if (t) {
                    const ls2 = lines(t, bw);
                    if (ls2.length === 3 && ls2[2].endsWith('…') && !t.endsWith('…')) cutText = true;
                    doc.setFont('helvetica', 'normal'); doc.setFontSize(textPt); doc.setTextColor(60, 60, 60);
                    ty += 1;
                    ls2.forEach((ln) => { ty += lh(textPt); doc.text(ln, cx + cw / 2, ty, { align: 'center' }); });
                }
                if (openBtn) {
                    doc.setFont('helvetica', 'bold'); doc.setFontSize(btnPt);
                    const label = 'Abrir foto';
                    const pw = Math.min(bw, doc.getTextWidth(label) + 8), px = cx + (cw - pw) / 2, py = cy + ch - 3 - BTN_H;
                    doc.setFillColor(...c1); doc.roundedRect(px, py, pw, BTN_H, BTN_H / 2, BTN_H / 2, 'F');
                    doc.setTextColor(...on1);
                    doc.text(label, cx + cw / 2, py + BTN_H / 2 + btnPt * 0.3528 * 0.35, { align: 'center' });
                    doc.link(px, py, pw, BTN_H, { url: 'https://drive.google.com/file/d/' + encodeURIComponent(r.it.id) + '/view' });
                }
            }

            if (sumData) {
                doc.addPage(); drawFrame(pages);
                let y = top + 4;
                doc.setFont('helvetica', 'bold'); doc.setFontSize(16); doc.setTextColor(...ink1);
                doc.text('Resumen', M, y + 5);
                doc.setDrawColor(...c2); doc.setLineWidth(0.6); doc.line(M, y + 8, M + 22, y + 8);
                y += 22;
                // Total grande (un precio por código)
                doc.setFont('helvetica', 'bold'); doc.setFontSize(34); doc.setTextColor(...ink1);
                doc.text(money(sumData.sum), M, y + 8);
                doc.setFont('helvetica', 'normal'); doc.setFontSize(13); doc.setTextColor(60, 60, 60);
                y += 17;
                doc.text(`${sumData.n} referencia${sumData.n === 1 ? '' : 's'} · ${sumData.fotos} foto${sumData.fotos === 1 ? '' : 's'}`, M, y);
                if (sumData.withP < sumData.n) { y += 7; doc.setFontSize(11); doc.text(`${sumData.n - sumData.withP} sin precio (no suman)`, M, y); }
                y += 14;
                // Resumen por marcas
                doc.setFont('helvetica', 'bold'); doc.setFontSize(13); doc.setTextColor(...ink1);
                doc.text('Resumen por marcas', M, y);
                y += 4;
                const rh = 9.5, x2 = W - M - 55, x3 = W - M;
                doc.setFillColor(...c1); doc.rect(M, y, W - 2 * M, rh, 'F');
                doc.setFontSize(11); doc.setTextColor(...on1);
                doc.text('Marca', M + 3, y + 6.3); doc.text('Cantidad', x2, y + 6.3, { align: 'right' }); doc.text('Subtotal', x3 - 3, y + 6.3, { align: 'right' });
                y += rh;
                const maxRows = Math.floor((bottom - y - rh - 2) / rh);
                const list2 = sumData.brands.length > maxRows ? sumData.brands.slice(0, maxRows - 1) : sumData.brands;
                const rest = sumData.brands.slice(list2.length);
                if (rest.length) list2.push({ m: `Otras (${rest.length})`, n: rest.reduce((a, o) => a + o.n, 0), sum: rest.reduce((a, o) => a + o.sum, 0) });
                list2.forEach((o, i) => {
                    if (i % 2) { doc.setFillColor(244, 244, 244); doc.rect(M, y, W - 2 * M, rh, 'F'); }
                    doc.setFont('helvetica', 'bold'); doc.setFontSize(12); doc.setTextColor(...ink1);
                    doc.text(fit(o.m, x2 - M - 30), M + 3, y + 6.4);
                    doc.setFont('helvetica', 'normal'); doc.setTextColor(40, 40, 40);
                    doc.text(String(o.n), x2, y + 6.4, { align: 'right' });
                    doc.text(money(o.sum), x3 - 3, y + 6.4, { align: 'right' });
                    y += rh;
                });
                doc.setDrawColor(...c2); doc.setLineWidth(0.5); doc.line(M, y, W - M, y);
                doc.setFont('helvetica', 'bold'); doc.setFontSize(12.5); doc.setTextColor(...ink1);
                doc.text('Total', M + 3, y + 7); doc.text(String(sumData.n), x2, y + 7, { align: 'right' }); doc.text(money(sumData.sum), x3 - 3, y + 7, { align: 'right' });
            }

            const blob = doc.output('blob');
            pdfFile = new File([blob], fileName(), { type: 'application/pdf' });
            const notes = [];
            if (bad.length) notes.push(`⚠️ ${bad.length === 1 ? 'No bajó 1 foto' : 'No bajaron ' + bad.length + ' fotos'} (${bad.slice(0, 5).map((x) => x.code).join(', ')}${bad.length > 5 ? '…' : ''}): el PDF salió sin ellas.`);
            if (cutText) notes.push('Algún texto era muy largo y se cortó a 3 líneas.');
            if (emojis) notes.push('Los emojis no salen en el PDF.');
            warn(notes.join(' '));
            msg(`✅ PDF listo: ${rows.length} foto${rows.length === 1 ? '' : 's'}, ${totalPages} página${totalPages === 1 ? '' : 's'} · ${mb(blob.size)}.`
                + (canShareFiles ? '' : ' Descárgalo y adjúntalo en WhatsApp Web (📎 → Documento).'));
            $('cpShare').hidden = !canShareFiles;
            $('cpDown').hidden = false; $('cpPreview').hidden = false;
            KP.setName([$('cpName')], pdfFile.name); $('cpNameRow').hidden = false;
            btn.textContent = '🔄 Rehacer';
            showPreview();
        } catch (e) {
            msg('No se pudo generar el PDF: ' + (e && e.message ? e.message : e));
            btn.textContent = '📄 Generar PDF';
        } finally {
            busy = false;
            btn.disabled = false;
        }
    }
    $('cpMake').addEventListener('click', make);

    // Previo: el PDF ya armado, pintado página por página con pdf.js (igual que Lista Bodega)
    let pdfjs = null, pvToken = 0;
    async function showPreview() {
        if (!pdfFile) return;
        const pages = $('cpPvPages');
        $('cpPvTitle').textContent = '👁 Previo: ' + (clean(opts.title) || 'Catálogo');
        $('cpPvShare').hidden = !canShareFiles;
        KP.setName([$('cpPvName')], pdfFile.name);
        pages.innerHTML = '<p>Cargando el previo…</p>';
        $('cpPv').hidden = false; document.body.style.overflow = 'hidden';
        const my = ++pvToken;
        try {
            if (!pdfjs) {
                pdfjs = await import('/assets/vendor/pdfjs/pdf.min.js');
                pdfjs.GlobalWorkerOptions.workerSrc = '/assets/vendor/pdfjs/pdf.worker.min.js';
            }
            const doc = await pdfjs.getDocument({ data: new Uint8Array(await pdfFile.arrayBuffer()) }).promise;
            if (my !== pvToken) return;
            pages.innerHTML = '';
            const width = Math.min(820, pages.clientWidth - 32) * (window.devicePixelRatio || 1);
            for (let n = 1; n <= doc.numPages; n++) {
                const page = await doc.getPage(n);
                if (my !== pvToken) return;
                const vp = page.getViewport({ scale: 1 });
                const v = page.getViewport({ scale: width / vp.width });
                const cv = document.createElement('canvas');
                cv.width = v.width; cv.height = v.height;
                pages.appendChild(cv);
                await page.render({ canvasContext: cv.getContext('2d'), viewport: v }).promise;
            }
        } catch (e) {
            pages.innerHTML = '<p>No se pudo mostrar el previo (' + String(e && e.message ? e.message : e).replace(/[<>&]/g, '') + '). Puedes descargarlo igual.</p>';
        }
    }
    const closePreview = () => { pvToken++; $('cpPv').hidden = true; $('cpPvPages').innerHTML = ''; document.body.style.overflow = ''; };
    $('cpPreview').addEventListener('click', showPreview);
    $('cpPvClose').addEventListener('click', closePreview);
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !$('cpPv').hidden) closePreview(); });
    KP.linkNames([$('cpName'), $('cpPvName')]);
    $('cpPvDown').addEventListener('click', () => KP.download(outFile(), msg));
    $('cpPvShare').addEventListener('click', () => KP.share(outFile(), clean(opts.title) || 'Catálogo', msg));

    // Nombre del archivo: se puede cambiar antes de Descargar / Compartir
    const outFile = () => KP.named(pdfFile, $('cpName'));
    $('cpShare').addEventListener('click', () => KP.share(outFile(), clean(opts.title) || 'Catálogo', msg));
    $('cpDown').addEventListener('click', () => KP.download(outFile(), msg));

    // Las fotos empiezan a bajar desde que se abre la página (las primeras), así Generar tarda menos
    items.slice(0, 12).forEach((it) => prepare(it.id, MAXPX[+opts.per]).catch(() => {}));
})();
