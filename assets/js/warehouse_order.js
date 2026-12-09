/**
 * Pedido de bodega (/pedido-bodega): alistar y chequear el pedido que leyó el Extractor (sessionStorage kinoPedido).
 * Por producto: foto, código, nombre, precio, cantidad pedida y final (+/−), cambiar de producto, nota y casilla
 * «Alistado». Total final recalculado contra el original. «Chequeado por» + «Finalizar» arman el PDF «Pedido finalizado»
 * (jsPDF en el dispositivo, nombre editable; pdf_shared.js). El avance se guarda en localStorage (kinoBodega).
 * Con ?id=N (Pedidos bodega, tabla warehouse_orders) el pedido y su avance se leen y guardan en el servidor
 * (GET/POST /pedidos-alistar/api/N); al finalizar queda «listo» (verde). Sin id: pedido de sessionStorage, solo local.
 * Nombre/precio/foto: POST /enviar-catalogo/extraer {codes}.
 */
(async function () {
    const KP = window.KinoPdf;
    const $ = (id) => document.getElementById(id);
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const msg = (t) => { $('pbMsg').textContent = t || ''; };

    const SID = Number(new URLSearchParams(location.search).get('id')) || 0;
    // Identificador de este celular (para el bloqueo del pedido: nadie más lo alista mientras este lo tiene)
    const DEV = (() => {
        let d = '';
        try { d = localStorage.getItem('kinoDevice') || ''; } catch (e) { /* sin guardado */ }
        if (!/^[a-f0-9]{32}$/.test(d)) {
            d = Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
            try { localStorage.setItem('kinoDevice', d); } catch (e) { /* sin guardado */ }
        }
        return d;
    })();
    let data = null, srv = null, offline = false;
    const SNAP = 'kinoBodegaSnap:' + SID, PEND = 'kinoBodegaPend:' + SID; // última copia del servidor / avance por subir (sin señal)
    if (SID) {
        try {
            let r = null;
            try { r = await fetch('/pedidos-alistar/api/' + SID + '?device=' + DEV, { credentials: 'same-origin', headers: { Accept: 'application/json' } }); } catch (netErr) { r = null; }
            if (r) {
                srv = await r.json();
                if (!r.ok) throw new Error(srv.error || 'error ' + r.status);
                try { localStorage.setItem(SNAP, JSON.stringify(srv)); } catch (e) { /* sin guardado */ }
            } else { // sin señal: se abre la última copia guardada en este celular
                try { srv = JSON.parse(localStorage.getItem(SNAP) || 'null'); } catch (e) { srv = null; }
                if (!srv) throw new Error('sin señal, y este pedido no se había abierto antes en este celular');
                srv.lock = null; offline = true;
            }
            data = srv.order;
        } catch (e) {
            $('pbEmpty').innerHTML = '<p>⚠️ No se pudo abrir el pedido (' + esc(e && e.message ? e.message : e) + ').</p><p><a href="/pedidos-alistar">← Volver a Pedidos bodega</a></p>';
            $('pbEmpty').hidden = false; return;
        }
    } else {
        try { data = JSON.parse(sessionStorage.getItem('kinoPedido') || 'null'); } catch (e) { data = null; }
    }
    if (!data || !Array.isArray(data.items) || !data.items.length) { $('pbEmpty').hidden = false; return; }
    const order = data.order || {};

    // Precio en pesos: «$130,000.00» (recibo) → 130000 · «$12.500» → 12500 · «$12.500,00» → 12500 · «130000» → 130000.
    // El último separador seguido de 1-2 dígitos es decimal; los demás puntos/comas son miles.
    function parsePrice(t) {
        let s = String(t || '').replace(/[^\d.,]/g, '');
        if (!s) return null;
        const m = s.match(/^(.*)[.,](\d{1,2})$/);
        s = m ? m[1].replace(/[.,]/g, '') + '.' + m[2] : s.replace(/[.,]/g, '');
        const n = parseFloat(s);
        return isFinite(n) && n > 0 ? n : null;
    }
    // Lectura antigua (dejaba «$130,000.00» en 13000000): solo para reparar avances guardados con ese error
    function parsePriceOld(t) {
        let s = String(t || '').replace(/[^\d.,]/g, '');
        if (!s) return null;
        if (/,\d{1,2}$/.test(s)) s = s.replace(/\./g, '').replace(',', '.'); else s = s.replace(/[.,]/g, '');
        const n = parseFloat(s);
        return isFinite(n) && n > 0 ? n : null;
    }
    // Estilo único de precios (2026-12-07): «$165.000», punto de miles, sin decimales (se redondean)
    const money = (n) => (n < 0 ? '-' : '') + '$' + String(Math.round(Math.abs(n))).replace(/\B(?=(\d{3})+(?!\d))/g, '.');

    // Líneas del pedido, en el orden del Extractor
    let uid = 0;
    const mk = (o) => Object.assign({ id: ++uid, code: '', name: '', price: null, orig: true, origQty: 1, qty: 1, checked: false, note: '', photo: undefined, base: null }, o);
    // Precio unitario del pedido: si el recibo trae el total de la línea (order.priceIsLineTotal), se divide por la cantidad
    // (pedidos guardados antes de ese dato: se deduce si la suma de precios cuadra con el Total del PDF sin multiplicar).
    const lineTotal = order.priceIsLineTotal != null ? !!order.priceIsLineTotal : (() => {
        const tot = parsePrice(order.totalText);
        if (tot == null) return false;
        let sp = 0, su = 0;
        data.items.forEach((it) => { const p = parsePrice(it.priceText) || 0, q = it.qty == null ? 1 : Number(it.qty); sp += p; su += p * q; });
        return Math.abs(sp - tot) < 1 && Math.abs(su - tot) >= 1;
    })();
    const unitPrice = (t, q, parse) => { const p = parse(t); return p == null ? null : (lineTotal && q > 0 ? Math.round(p / q) : p); };
    let lines = data.items.map((it) => {
        const q = it.qty == null ? 1 : Number(it.qty);
        const l = mk({ code: String(it.code || ''), name: String(it.desc || ''), price: unitPrice(it.priceText, q, parsePrice), origQty: q, qty: q });
        l.base = { code: l.code, name: l.name, price: l.price, photo: null };
        return l;
    });
    let who = '', onlyPending = false, curId = 0, falta = false;
    let view = 'card'; try { view = localStorage.getItem('kinoBodegaView') === 'list' ? 'list' : 'card'; } catch (e) { /* sin guardado */ }

    // ---- Guardado local ----
    const KEY = (order.number || '') + '|' + (order.client || '') + '|' + data.items.map((i) => i.code + ':' + i.qty).join(',');
    let srvTimer = null, srvBusy = Promise.resolve();
    let dirty = false, rev = 0, baseMd5 = srv ? (srv.md5 || '') : '', lostNote = '', wasOffline = false;
    const cleanLines = () => lines.map((l) => Object.assign({}, l, { photo: l.photo === undefined ? null : l.photo }));
    // Avance por subir: se guarda en el celular en cada cambio y se borra cuando el servidor lo confirma.
    // base = huella del avance del servidor sobre el que se trabajó (si otro lo cambia mientras tanto, gana el servidor).
    function setPending(on) {
        dirty = on;
        try { if (on) localStorage.setItem(PEND, JSON.stringify({ base: baseMd5, who, lines: cleanLines(), ts: Date.now() })); else localStorage.removeItem(PEND); } catch (e) { /* sin guardado */ }
    }
    function drawNet(synced) {
        const b = $('pbNet');
        if (!b) return;
        if (!SID) { b.hidden = true; return; }
        b.hidden = false;
        if (offline) {
            b.className = 'pb-state amber';
            b.innerHTML = '📴 <b>Sin señal.</b> Sigue alistando: tu avance se guarda en este celular y se sube solo cuando vuelva la señal.' + (dirty ? ' <span class="pb-help">(hay avance por subir)</span>' : '') +
                (isDone ? '' : ' Para finalizar el pedido sí hace falta señal.');
        } else if (synced) {
            b.className = 'pb-state green'; b.innerHTML = '✅ Volvió la señal: tu avance ya se subió.';
            setTimeout(() => { if (!offline) drawNet(); }, 4000);
        } else if (lostNote) {
            b.className = 'pb-state amber'; b.textContent = lostNote;
        } else b.hidden = true;
    }
    function saveServer(done) {
        if (!SID || ro) return Promise.resolve();
        clearTimeout(srvTimer); srvTimer = null;
        const myRev = rev;
        const body = JSON.stringify({ device: DEV, lines: cleanLines(), who: who.trim(), checked: lines.filter((l) => l.checked).length, total: totals().fin, done: !!done });
        const fatal = (m) => Object.assign(new Error(m), { fatal: true });
        srvBusy = srvBusy.then(() => fetch('/pedidos-alistar/api/' + SID, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': window.CS_CSRF || '', Accept: 'application/json' }, body,
        }).then(async (r) => {
            const j = await r.json().catch(() => ({}));
            if (r.status === 423) { takeLock(); throw fatal(j.error || 'Otro celular tiene el pedido.'); }
            if (r.status === 403 && navigator.onLine) { // la página abierta sin señal trae una sesión vieja: se recarga una vez (el avance por subir se conserva)
                if (!sessionStorage.getItem('kinoReload')) { sessionStorage.setItem('kinoReload', '1'); setTimeout(() => location.reload(), 300); }
                throw fatal('La sesión caducó; recargando…');
            }
            if (r.status >= 500 || r.status === 0) throw new Error('servidor');
            if (!r.ok) throw fatal(j.error || 'error ' + r.status);
            sessionStorage.removeItem('kinoReload');
            baseMd5 = j.md5 || baseMd5;
            if (done || rev === myRev) setPending(false);
            try { localStorage.setItem(SNAP, JSON.stringify(Object.assign({}, srv, { lines: cleanLines(), who: who.trim(), md5: baseMd5, status: j.status || (srv && srv.status) }))); } catch (e) { /* sin guardado */ }
            const was = wasOffline; offline = false; wasOffline = false;
            if (j.status) setStatus(j.status);
            drawNet(was);
        })).catch((e) => {
            if (e && e.fatal) { msg('⚠️ ' + e.message + (dirty ? ' Tu avance sin subir sigue guardado en este celular.' : '')); $('pbMsg').dataset.keep = '1'; return; }
            offline = true; wasOffline = true; drawNet(); // sin señal o servidor caído: queda en cola y se reintenta
        });
        return srvBusy;
    }
    function save() {
        try { localStorage.setItem('kinoBodega', JSON.stringify({ key: KEY, who, lines })); } catch (e) { /* sin guardado */ }
        if (SID) {
            if (!ro) { rev++; setPending(true); }
            clearTimeout(srvTimer); srvTimer = setTimeout(() => saveServer(false), 1200);
        }
    }
    // Reintento: al volver la señal y cada 15 s mientras haya avance por subir
    window.addEventListener('online', () => { if (dirty && !ro) saveServer(false); takeLock(); });
    window.addEventListener('offline', () => { offline = true; wasOffline = true; drawNet(); });
    setInterval(() => { if (dirty && !ro && !srvTimer) saveServer(false); }, 15000);
    window.addEventListener('pagehide', () => {
        if (srvTimer) saveServer(false);
        // Al salir del pedido se suelta el bloqueo (si no llega, vence solo a los 15 min)
        if (SID && !ro && !isDone && navigator.sendBeacon) {
            try { navigator.sendBeacon('/pedidos-alistar/api/' + SID + '/soltar?device=' + DEV + '&csrf=' + encodeURIComponent(window.CS_CSRF || ''), new Blob([JSON.stringify({ device: DEV })], { type: 'text/plain' })); } catch (e) { /* sin aviso */ }
        }
    });
    window.addEventListener('pageshow', (e) => { if (e.persisted) location.reload(); });
    // ---- Bloqueo del pedido (Etapa 3): quien lo abre lo «toma»; los demás lo ven en solo lectura ----
    let ro = false, lockTimer = 0;
    const lockApi = (path, extra) => fetch('/pedidos-alistar/api/' + SID + '/' + path + '?device=' + DEV, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': window.CS_CSRF || '', Accept: 'application/json' },
        body: JSON.stringify(Object.assign({ device: DEV, who: (who || '').trim() }, extra || {})),
    });
    function drawLock(lock) {
        const b = $('pbLock');
        if (!b) return;
        if (!SID || isDone) { b.hidden = true; return; }
        b.hidden = false;
        if (ro) {
            const mins = lock && lock.ts ? Math.max(0, Math.round((Date.now() / 1000 - lock.ts) / 60)) : 0;
            b.className = 'pb-state gray';
            b.innerHTML = '🔒 Lo está alistando <b>' + esc((lock && lock.by) || 'otro celular') + '</b>' + (lock && lock.ts ? ' (último aviso hace ' + mins + ' min)' : '') +
                '. Puedes mirarlo, pero no cambiarlo hasta que lo termine o suelte. Si lo abandonó, se libera solo a los 15 min sin señal.' +
                (dirty ? ' Tu avance sin subir sigue guardado en este celular.' : '') +
                (window.CS_ADMIN ? ' <button type="button" class="btn btn-sm btn-secondary" id="pbForce">🔓 Soltar pedido (admin)</button>' : '');
            const f = $('pbForce');
            if (f) f.addEventListener('click', async () => {
                f.disabled = true;
                try { const r = await lockApi('soltar', { force: true }); if (!r.ok) throw new Error((await r.json().catch(() => ({}))).error || 'error ' + r.status); location.reload(); }
                catch (e) { f.disabled = false; msg('⚠️ ' + (e && e.message ? e.message : e)); $('pbMsg').dataset.keep = '1'; }
            });
        } else {
            b.className = 'pb-state blue';
            b.innerHTML = '🔒 Estás alistando este pedido: nadie más puede alistarlo mientras no lo termines o lo sueltes. <button type="button" class="btn btn-sm btn-secondary" id="pbRelease">Soltar pedido</button>';
            $('pbRelease').addEventListener('click', async () => {
                $('pbRelease').disabled = true;
                try { await saveServer(false); await lockApi('soltar'); } catch (e) { /* vence solo */ }
                location.href = '/pedidos-alistar';
            });
        }
    }
    function setRo(on, lock) {
        ro = on;
        ['pbList', 'pbCard', 'pbAddBox', 'pbFin'].forEach((id) => { const e = $(id); if (e) { if (on) e.setAttribute('inert', ''); else e.removeAttribute('inert'); } });
        drawLock(lock);
    }
    // Toma el pedido (o renueva el latido). Sin señal no cambia nada: el avance sigue en el celular.
    async function takeLock() {
        if (!SID || isDone) return;
        try {
            const r = await lockApi('tomar'), j = await r.json().catch(() => ({}));
            if (r.status === 423) { if (!ro) { clearTimeout(srvTimer); srvTimer = null; } setRo(true, j.order && j.order.lock); return; }
            if (!r.ok) return;
            if (ro) { location.reload(); return; } // el otro lo soltó: se recarga con su avance
            drawLock(null);
            if (dirty && !srvTimer) saveServer(false); // hay avance hecho sin señal: se sube ahora
        } catch (e) { offline = true; wasOffline = true; drawNet(); }
    }
    let isDone = !!(srv && srv.status === 'listo');
    function setStatus(st) {
        isDone = st === 'listo';
        const b = $('pbState');
        if (!b) return;
        b.hidden = !SID;
        const fac = isDone && srv && srv.invoiced; // marcado a mano en Pedidos bodega (🧾 Facturado)
        b.className = 'pb-state ' + (fac ? 'orange' : isDone ? 'green' : 'red');
        b.innerHTML = isDone
            ? (fac ? '🟠 <b>Facturado</b> ' + esc(new Date(srv.invoiced * 1000).toLocaleString('es-CO', { dateStyle: 'medium', timeStyle: 'short' })) + ' · Pedido listo' : '🟢 <b>Pedido listo</b>') + (srv && srv.who ? ' · chequeó ' + esc(srv.who) : '') + (srv && srv.finished ? ' · ' + esc(new Date(srv.finished * 1000).toLocaleString('es-CO', { dateStyle: 'medium', timeStyle: 'short' })) : '').replace(/\.$/, '') + '. Revisa los cambios y copia el listado abajo.'
            : '🔴 <b>Falta alistar.</b> El avance se guarda solo en el servidor: otro celular puede seguirlo.';
        $('pbDone').textContent = isDone ? '📋 Ver listado para copiar' : '✅ Finalizar pedido';
        if (typeof drawLock === 'function' && SID) drawLock(null);
        drawCopy();
    }
    if (srv && Array.isArray(srv.lines) && srv.lines.length) {
        // Pedido por alistar: el nombre es el de ESTE celular (no el del último que guardó, para que el bloqueo diga quién es quién)
        lines = srv.lines; who = srv.status === 'listo' ? (srv.who || '') : ''; uid = lines.reduce((m, l) => Math.max(m, l.id), 0);
        try { if (!who) { const s = JSON.parse(localStorage.getItem('kinoBodega') || 'null'); if (s && s.who) who = s.who; } } catch (e) { /* sin guardado */ }
    } else try {
        const s = JSON.parse(localStorage.getItem('kinoBodega') || 'null');
        if (s && s.key === KEY && Array.isArray(s.lines) && s.lines.length) { lines = s.lines; who = s.who || ''; uid = lines.reduce((m, l) => Math.max(m, l.id), 0); }
        else if (s && s.who) who = s.who; // el nombre de quien chequea se recuerda entre pedidos
    } catch (e) { /* sin guardado */ }

    // Avance sin subir (se cortó la señal o se cerró la página antes de que el servidor lo confirmara)
    if (SID && srv && srv.status !== 'listo') {
        let pend = null; try { pend = JSON.parse(localStorage.getItem(PEND) || 'null'); } catch (e) { pend = null; }
        if (pend && Array.isArray(pend.lines) && pend.lines.length) {
            if (offline || (pend.base || '') === baseMd5) { lines = pend.lines; who = pend.who || who; uid = lines.reduce((m, l) => Math.max(m, l.id), 0); dirty = true; }
            else { // otro celular avanzó el pedido mientras tanto: gana el servidor y esta copia queda aparte
                try { localStorage.setItem('kinoBodegaLost:' + SID, JSON.stringify(pend)); localStorage.removeItem(PEND); } catch (e) { /* sin guardado */ }
                lostNote = '⚠️ Otro celular avanzó este pedido mientras no tenías señal. Se muestra lo que tiene el servidor; tu avance anterior quedó guardado aparte en este celular.';
            }
        }
    }

    // Reparar avances guardados con la lectura antigua del precio (p. ej. 13000000 en vez de 130000):
    // solo cambia el precio que coincide exactamente con el valor mal leído del PDF; uno escrito a mano se respeta.
    let fixed = 0;
    lines.forEach((l, i) => {
        const it = data.items[i];
        if (!l.orig || !l.base || !it || String(it.code || '') !== l.base.code) return;
        const bad = parsePriceOld(it.priceText), good = unitPrice(it.priceText, l.origQty, parsePrice);
        if (bad == null || good == null || bad === good) return;
        if (l.base.price === bad) { l.base.price = good; fixed++; }
        if (l.price === bad) l.price = good;
    });
    if (fixed) save();

    // ---- Estado de cada línea ----
    function status(l) {
        if (!l.orig) return { t: 'Agregado', c: 'green' };
        if (l.qty === 0) return { t: 'Quitado', c: 'red' };
        if (l.base && l.code !== l.base.code) return { t: 'Cambiado', c: '' };
        if (l.qty < l.origQty) return { t: 'Menos', c: 'red' };
        if (l.qty > l.origQty) return { t: 'Más', c: 'green' };
        return { t: 'Completo', c: 'green' };
    }
    const sub = (l) => l.price == null ? null : l.price * l.qty;
    function totals() {
        let orig = 0, fin = 0, noPrice = 0;
        lines.forEach((l) => {
            if (l.orig && l.base && l.base.price != null) orig += l.base.price * l.origQty;
            if (l.qty > 0 && l.price == null) noPrice++;
            const s = sub(l);
            if (s != null) fin += s;
        });
        return { orig, fin, noPrice };
    }

    // ---- Pantalla ----
    function drawOrder() {
        const f = [['N.º', order.number], ['Cliente', order.client], ['Fecha', order.date], ['Total de ítems', order.itemsPdf], ['Unidades', order.noQty ? null : order.unitsPdf], ['Valor total (PDF)', parsePrice(order.totalText) == null ? order.totalText : money(parsePrice(order.totalText))]]
            .filter((x) => x[1] != null && String(x[1]).trim() !== '');
        $('pbOrder').innerHTML = f.map((x) => '<div><span>' + esc(x[0]) + '</span>' + esc(x[1]) + '</div>').join('') || '<div>Sin datos del pedido</div>';
    }
    // Resumen fijo arriba: productos y unidades en renglones aparte (unidades resaltadas) y valor alistado vs. total del PDF.
    const pdfTotal = () => { const p = parsePrice(order.totalText); return p == null ? totals().orig : p; };
    function drawProg() {
        const done = lines.filter((l) => l.checked).length;
        let units = 0, unitsAll = 0, ready = 0;
        lines.forEach((l) => {
            if (l.orig) unitsAll += l.origQty;
            units += l.checked ? l.qty : Math.min(l.got || 0, l.qty);
            const s = sub(l); if (l.checked && s != null) ready += s;
        });
        $('pbProg').innerHTML = '<div class="pb-sum"><div>Productos <b>' + done + ' de ' + lines.length + '</b></div>' +
            '<div><mark class="pb-units">Unidades <b>' + units + ' de ' + unitsAll + '</b></mark></div>' +
            '<div>Alistado <b>' + money(ready) + '</b> de ' + money(pdfTotal()) + ' (PDF)</div></div>' +
            '<div class="pb-viewbar"><button type="button" class="btn btn-sm btn-secondary" id="pbView">' + (view === 'card' ? '📋 Ver lista' : '🃏 Un producto a la vez') + '</button>' +
            (view === 'list' ? '<label><input type="checkbox" id="pbOnly"' + (onlyPending ? ' checked' : '') + '> Ver solo pendientes</label>' : '') + '</div>';
        $('pbView').addEventListener('click', () => {
            view = view === 'card' ? 'list' : 'card';
            try { localStorage.setItem('kinoBodegaView', view); } catch (e) { /* sin guardado */ }
            falta = false; drawProg(); drawList();
        });
        const only = $('pbOnly');
        if (only) only.addEventListener('change', (e) => { onlyPending = e.target.checked; drawList(); });
    }
    // Orden de trabajo: por marca (sin marca al final) y dentro de cada marca por código alfanumérico (2 antes que 10).
    const coll = new Intl.Collator('es', { numeric: true, sensitivity: 'base' });
    const brandOf = (l) => (l.brand || '').trim();
    const ordered = () => lines.slice().sort((a, b) => {
        const A = brandOf(a), B = brandOf(b);
        if (!A !== !B) return A ? -1 : 1;
        return coll.compare(A, B) || coll.compare(a.code, b.code) || a.id - b.id;
    });
    function itemHtml(l) {
        const st = status(l), s = sub(l);
        const ph = l.photo === undefined ? '<div class="pb-ph none">Buscando…</div>' : l.photo
            ? '<div class="pb-ph"><img src="/enviar-catalogo/foto/' + encodeURIComponent(l.photo.id) + '" alt="" loading="lazy" decoding="async"></div>'
            : '<div class="pb-ph none">Foto no disponible</div>';
        const was = l.base && l.code !== l.base.code ? '<div class="pb-help">Antes: ' + esc(l.base.code) + ' <button type="button" class="btn btn-sm btn-secondary" data-act="undo" data-id="' + l.id + '">Deshacer cambio</button></div>' : '';
        return '<div class="pb-item' + (l.checked ? ' done' : '') + (l.qty === 0 ? ' gone' : '') + '" data-id="' + l.id + '">' + ph +
            '<div><div class="pb-code">' + esc(l.code) + '<span class="pb-tag ' + st.c + '">' + st.t + '</span></div>' +
            '<div class="pb-name">' + esc(l.name || 'Sin nombre') + '</div>' +
            '<div class="pb-help">Pedido: ' + (l.orig ? l.origQty : 0) + (l.orig ? '' : ' (no estaba)') + '</div>' + was + '</div>' +
            '<div class="pb-ctl">' +
            '<label class="pb-chk"><input type="checkbox" data-act="chk" data-id="' + l.id + '"' + (l.checked ? ' checked' : '') + '> Alistado</label>' +
            '<span class="pb-qty"><button type="button" data-act="minus" data-id="' + l.id + '" aria-label="Menos">−</button>' +
            '<input type="number" min="0" inputmode="numeric" value="' + l.qty + '" data-act="qty" data-id="' + l.id + '" aria-label="Cantidad final">' +
            '<button type="button" data-act="plus" data-id="' + l.id + '" aria-label="Más">+</button></span>' +
            '<span class="pb-price" title="Precio unitario (no se puede cambiar)">' + (l.price == null ? 'Sin precio' : money(l.price) + ' c/u') + '</span>' +
            '<span class="pb-sub">' + (s == null ? 'Sin precio' : money(s)) + '</span></div>' +
            '<div class="pb-ctl"><textarea class="pb-note" rows="1" maxlength="1000" placeholder="Nota (opcional)" data-act="note" data-id="' + l.id + '">' + esc(l.note) + '</textarea>' +
            '<button type="button" class="btn btn-sm btn-secondary" data-act="swap" data-id="' + l.id + '">🔄 Cambiar producto</button></div>' +
            '<div class="pb-sw" id="sw' + l.id + '" hidden></div></div>';
    }
    function grow(ta) { ta.style.height = 'auto'; ta.style.height = ta.scrollHeight + 2 + 'px'; }
    function drawList() {
        $('pbList').hidden = view !== 'list'; $('pbCard').hidden = view !== 'card';
        $('pbAddBox').hidden = view !== 'list';
        $('pbInfo').hidden = view === 'card'; $('pbTitle').hidden = view === 'card';
        // En «un producto a la vez» la barra de Finalizar solo aparece cuando todo está chequeado (no tapa los botones)
        $('pbFin').hidden = view === 'card' && !isDone && !lines.every((l) => l.checked);
        if (view === 'card') { drawCard(); drawTotal(); drawFin(); return; }
        const shown = ordered().filter((l) => !onlyPending || !l.checked);
        let last = null;
        $('pbList').innerHTML = shown.map((l) => {
            const b = brandOf(l) || 'Sin marca';
            const h = b !== last ? '<h3 class="pb-brand">' + esc(b) + '</h3>' : '';
            last = b; return h + itemHtml(l);
        }).join('') || '<div class="pb-card">✅ Todo chequeado.</div>';
        $('pbList').querySelectorAll('.pb-sw').forEach((e) => { e.hidden = true; });
        $('pbList').querySelectorAll('.pb-note').forEach((ta) => { if (ta.value.includes('\n') || ta.value.length > 40) grow(ta); });
        drawTotal(); drawFin();
    }
    // ---- Un producto a la vez ----
    // Tocar la foto cuenta de 1 en 1 («got»); al llegar a la cantidad se marca alistado (verde). «Falta» abre
    // No hay / Agregar o quitar (− +) / Cambiar por otro. «got» solo ayuda a contar: lo que vale es qty y checked.
    const got = (l) => (l.checked ? l.qty : Math.min(l.got || 0, l.qty));
    function drawCard() {
        const ord = ordered();
        let i = ord.findIndex((l) => l.id === curId);
        if (i < 0) { i = Math.max(0, ord.findIndex((l) => !l.checked)); curId = ord[i].id; }
        const l = ord[i], st = status(l), s = sub(l), n = ord.length, g = got(l);
        const ph = l.photo === undefined ? '<div class="pb-big none">Buscando…</div>' : l.photo
            ? '<div class="pb-big" data-act="tap" data-id="' + l.id + '" role="button" aria-label="Tocar para sumar 1"><img src="/enviar-catalogo/foto/' + encodeURIComponent(l.photo.id) + '" alt=""></div>'
            : '<div class="pb-big none" data-act="tap" data-id="' + l.id + '">Foto no disponible<br>(toca para sumar 1)</div>';
        const all = lines.every((x) => x.checked);
        const fv = l.fval == null ? g : l.fval;
        $('pbCard').innerHTML = (who.trim() ? '' : '<input class="pb-in pb-whocard" id="pbWhoCard" maxlength="80" autocomplete="name" placeholder="Tu nombre (así ven quién alista)" aria-label="Tu nombre">') +
            '<div class="pb-cardtop"><span class="pb-chip">' + esc(brandOf(l) || 'Sin marca') + '</span><span>' + (i + 1) + ' de ' + n + '</span></div>' +
            '<div class="pb-help" style="margin-bottom:0.4rem">Pedido ' + esc(order.number || '') + (order.client ? ' · ' + esc(order.client) : '') + '</div>' +
            '<div class="pb-cardbox' + (l.checked ? ' done' : '') + (l.qty === 0 ? ' gone' : '') + '">' + ph +
            '<div class="pb-bigcode">' + esc(l.code) + (st.t === 'Completo' ? '' : '<span class="pb-tag ' + st.c + '">' + st.t + '</span>') + '</div>' +
            '<div class="pb-name">' + esc(l.name || 'Sin nombre') + '</div>' +
            (l.base && l.code !== l.base.code ? '<div class="pb-help">Antes: ' + esc(l.base.code) + '</div>' : '') +
            '<div class="pb-count"><b>' + g + '</b> de ' + l.qty + (l.qty !== l.origQty ? ' <small>(pedido ' + (l.orig ? l.origQty : 0) + ')</small>' : '') + '</div>' +
            '<div class="pb-help" style="text-align:center">' + (l.price == null ? 'Sin precio' : money(l.price) + ' c/u · ' + money(s || 0)) + '</div>' +
            (falta ? '<div class="pb-falta"><div class="pb-ftit">Agregar o quitar (de 1 en 1)</div>' +
                '<div class="pb-fqty"><button type="button" class="pb-bt y" data-act="fminus" data-id="' + l.id + '" aria-label="Quitar 1">−</button><b>' + fv + '</b><button type="button" class="pb-bt g" data-act="fplus" data-id="' + l.id + '" aria-label="Agregar 1">+</button></div>' +
                '<button type="button" class="pb-bt b" data-act="fok" data-id="' + l.id + '">Guardar ' + fv + ' y seguir</button>' +
                '<button type="button" class="pb-bt r" data-act="fnone" data-id="' + l.id + '">No hay (0)</button>' +
                '<button type="button" class="pb-bt k" data-act="swap" data-id="' + l.id + '">🔄 Cambiar por otro</button>' +
                '<div class="pb-sw" id="sw' + l.id + '" hidden></div></div>'
              : '<div class="pb-actrow"><button type="button" class="pb-bt g" data-act="ok" data-id="' + l.id + '">' + (l.checked ? '✓ Listo (quitar)' : '✓ Listo') + '</button>' +
                '<button type="button" class="pb-bt r" data-act="falta" data-id="' + l.id + '">Falta</button></div>') +
            '</div>' +
            '<div class="pb-navrow"><button type="button" class="btn btn-secondary" data-act="prev">◀ Anterior</button>' +
            '<button type="button" class="btn btn-secondary" data-act="next">Siguiente ▶</button></div>' +
            (all ? '<p class="pb-help" style="text-align:center">✅ Todo alistado. Escribe quién chequea abajo y toca «Finalizar pedido».</p>' : '');
    }
    function goNext(from) {
        const ord = ordered(), i = ord.findIndex((l) => l.id === from);
        const nxt = ord.slice(i + 1).concat(ord.slice(0, i + 1)).find((l) => !l.checked);
        curId = (nxt || ord[Math.min(i + 1, ord.length - 1)]).id; falta = false;
    }
    function drawTotal() {
        const t = totals(), d = t.fin - t.orig;
        $('pbTotal').innerHTML = '<div><span>Total del PDF</span>' + money(pdfTotal()) + '</div><div><span>Total original (suma de líneas)</span>' + money(t.orig) + '</div>' +
            '<div><span>Total final</span><b class="big">' + money(t.fin) + '</b></div>' +
            '<div><span>Diferencia</span><b class="' + (d > 0 ? 'up' : d < 0 ? 'down' : '') + '">' + (d > 0 ? '+' : d < 0 ? '−' : '') + money(Math.abs(d)) + '</b></div>' +
            (t.noPrice ? '<div><span>Atención</span>' + t.noPrice + ' ítem(s) sin precio no suman</div>' : '');
    }
    function drawFin() {
        const pend = lines.filter((l) => !l.checked).length;
        $('pbDone').disabled = !isDone && (pend > 0 || !who.trim());
        $('pbDone').title = pend ? 'Faltan ' + pend + ' por chequear' : (!who.trim() ? 'Escribe quién chequea' : '');
        if (!$('pbMsg').dataset.keep) msg(isDone ? 'Pedido listo.' : pend ? 'Faltan ' + pend + ' ítem(s) por chequear.' : !who.trim() ? 'Escribe el nombre de quien chequea.' : 'Listo para finalizar.');
    }
    const refresh = () => { save(); drawProg(); drawList(); drawCopy(); };

    // ---- Datos del visor (foto, nombre, precio) ----
    async function lookup(codes) {
        const r = await fetch('/enviar-catalogo/extraer', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': window.CS_CSRF || '', 'Accept': 'application/json' },
            body: JSON.stringify({ codes }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok || !j.photos) throw new Error(j.error || 'error ' + r.status);
        return j.photos;
    }
    // ---- Galería: buscar con fotos (misma búsqueda que el visor) y tocar la foto para elegir ----
    const coverSrc = (c) => String(c || '').replace(/^\[VIDEO\]/, '');
    function gallery(inp, grid, onPick) {
        let timer = 0, seq = 0;
        inp.addEventListener('input', () => {
            clearTimeout(timer);
            const q = inp.value.trim();
            if (q.length < 2) { grid.innerHTML = ''; return; }
            timer = setTimeout(async () => {
                const my = ++seq;
                try {
                    const r = await fetch('/api/search?limit=30&q=' + encodeURIComponent(q), { credentials: 'same-origin' });
                    const data = await r.json();
                    if (my !== seq) return;
                    grid.innerHTML = Array.isArray(data) && data.length ? data.map((p) =>
                        '<button type="button" data-sku="' + esc(p.sku) + '" title="' + esc(p.name || '') + '">' +
                        '<img src="' + esc(coverSrc(p.cover_image_url)) + '" alt="" loading="lazy" decoding="async">' +
                        '<b>' + esc(p.sku) + '</b><small>' + esc(p.name || '') + '</small></button>').join('')
                        : '<span class="pb-help">Sin resultados con foto.</span>';
                } catch (e) { if (my === seq) grid.innerHTML = '<span class="pb-help">⚠️ No se pudo buscar.</span>'; }
            }, 250);
        });
        grid.addEventListener('click', (e) => {
            const b = e.target.closest('button[data-sku]'); if (!b) return;
            grid.innerHTML = '';
            onPick(b.dataset.sku);
        });
    }
    const pick = (p, code) => p && Object.prototype.hasOwnProperty.call(p, code) ? p[code] : null;

    // ---- Acciones ----
    const byId = (id) => lines.find((l) => l.id === Number(id));
    $('pbList').addEventListener('click', (e) => {
        const b = e.target.closest('[data-act]'); if (!b) return;
        const l = byId(b.dataset.id); if (!l) return;
        const act = b.dataset.act;
        if (act === 'plus') { l.qty++; refresh(); }
        else if (act === 'minus') { l.qty = Math.max(0, l.qty - 1); refresh(); }
        else if (act === 'undo') { Object.assign(l, { code: l.base.code, name: l.base.name, price: l.base.price, photo: l.base.photo }); refresh(); }
        else if (act === 'swap') openSwap(l);
        else if (act === 'swapok') swapTo(l);
    });
    function openSwap(l) {
            const box = $('sw' + l.id); box.hidden = !box.hidden;
            if (!box.hidden) {
                box.innerHTML = '<input class="pb-in" id="swc' + l.id + '" placeholder="Busca por código, nombre o carpeta" autocapitalize="characters" autocomplete="off" aria-label="Buscar el producto nuevo">' +
                    '<button type="button" class="btn btn-sm btn-primary" data-act="swapok" data-id="' + l.id + '">Cambiar</button><span class="pb-help" id="sws' + l.id + '">Escribe y toca la foto del producto nuevo.</span>' +
                    '<div class="pb-pick" id="swp' + l.id + '"></div>';
                const inp = $('swc' + l.id);
                gallery(inp, $('swp' + l.id), (code) => { inp.value = code; swapTo(l); });
                inp.focus();
            }
    }
    // La nota crece con el texto (varias líneas, hasta 1000 caracteres).
    $('pbList').addEventListener('input', (e) => { if (e.target.classList.contains('pb-note')) grow(e.target); });
    $('pbList').addEventListener('focusin', (e) => { if (e.target.classList.contains('pb-note')) grow(e.target); });
    $('pbList').addEventListener('change', (e) => {
        const b = e.target.closest('[data-act]'); if (!b) return;
        const l = byId(b.dataset.id); if (!l) return;
        const act = b.dataset.act;
        if (act === 'chk') l.checked = b.checked;
        else if (act === 'qty') l.qty = Math.max(0, Math.floor(Number(b.value) || 0));
        else if (act === 'note') { l.note = b.value.trim(); save(); return; }
        refresh();
    });
    // Un producto a la vez (mismas líneas que la lista; ver drawCard)
    $('pbCard').addEventListener('change', (e) => {
        if (e.target.id !== 'pbWhoCard') return;
        who = e.target.value; $('pbWho').value = who; delete $('pbMsg').dataset.keep; save(); takeLock(); drawList();
    });
    $('pbCard').addEventListener('click', (e) => {
        const b = e.target.closest('[data-act]'); if (!b) return;
        const act = b.dataset.act, l = b.dataset.id ? byId(b.dataset.id) : null;
        const buzz = () => { try { if (navigator.vibrate) navigator.vibrate(25); } catch (er) { /* sin vibración */ } };
        if (act === 'prev' || act === 'next') {
            const ord = ordered(), i = ord.findIndex((x) => x.id === curId);
            curId = ord[(i + (act === 'next' ? 1 : -1) + ord.length) % ord.length].id; falta = false; drawList(); return;
        }
        if (!l) return;
        if (act === 'tap') {
            if (l.checked || l.qty === 0) { buzz(); return; }
            l.got = Math.min((l.got || 0) + 1, l.qty); buzz();
            if (l.got >= l.qty) { l.checked = true; }
            refresh();
        } else if (act === 'ok') {
            if (l.checked) { l.checked = false; l.got = 0; } else { l.checked = true; l.got = l.qty; buzz(); goNext(l.id); }
            refresh();
        } else if (act === 'falta') { falta = true; l.fval = null; drawList(); }
        else if (act === 'fplus') { l.fval = (l.fval == null ? got(l) : l.fval) + 1; drawList(); }
        else if (act === 'fminus') { l.fval = Math.max(0, (l.fval == null ? got(l) : l.fval) - 1); drawList(); }
        else if (act === 'fok' || act === 'fnone') {
            const v = act === 'fnone' ? 0 : (l.fval == null ? got(l) : l.fval);
            l.qty = v; l.got = v; l.checked = true; delete l.fval; buzz(); goNext(l.id); refresh();
        } else if (act === 'swap') openSwap(l);
        else if (act === 'swapok') swapTo(l);
    });
    async function swapTo(l) {
        const code = ($('swc' + l.id).value || '').trim(), st = $('sws' + l.id);
        if (!code) return;
        st.textContent = 'Buscando…';
        try {
            const p = pick(await lookup([code]), code);
            if (!p) { st.textContent = '⚠️ No está en el visor (o no tiene foto).'; return; }
            Object.assign(l, { code: p.sku || code, brand: p.brand || '', fval: null, name: p.name || '', price: p.price == null ? null : Number(p.price), photo: { id: String(p.id), sku: String(p.sku || code) }, checked: false, got: 0 });
            falta = false; refresh();
        } catch (e) { st.textContent = '⚠️ No se pudo buscar (' + (e && e.message ? e.message : e) + ').'; }
    }
    gallery($('pbAddCode'), $('pbAddPick'), (code) => { $('pbAddCode').value = code; $('pbAddBtn').click(); });
    $('pbAddBtn').addEventListener('click', async () => {
        const code = $('pbAddCode').value.trim(), st = $('pbAddMsg');
        if (!code) return;
        st.textContent = 'Buscando…';
        try {
            const p = pick(await lookup([code]), code);
            if (!p) { st.textContent = '⚠️ No está en el visor (o no tiene foto).'; return; }
            lines.push(mk({ code: p.sku || code, brand: p.brand || '', name: p.name || '', price: p.price == null ? null : Number(p.price), orig: false, origQty: 0, qty: 1,
                photo: { id: String(p.id), sku: String(p.sku || code) } }));
            $('pbAddCode').value = ''; st.textContent = '✅ Agregado al final de la lista.';
            refresh();
        } catch (e) { st.textContent = '⚠️ No se pudo buscar (' + (e && e.message ? e.message : e) + ').'; }
    });
    $('pbWho').value = who;
    $('pbWho').addEventListener('input', () => { who = $('pbWho').value; delete $('pbMsg').dataset.keep; save(); drawFin(); });

    // ---- Resumen de cambios vs. el pedido original (pedido listo) ----
    function changes() {
        const g = { rm: [], sw: [], less: [], more: [], add: [], note: [] };
        lines.forEach((l) => {
            if (!l.orig) { if (l.qty > 0) g.add.push(l); }
            else if (l.qty === 0) g.rm.push(l);
            else if (l.base && l.code !== l.base.code) g.sw.push(l);
            else if (l.qty < l.origQty) g.less.push(l);
            else if (l.qty > l.origQty) g.more.push(l);
            else if (l.note) g.note.push(l);
        });
        return g;
    }
    const nm = (l) => l.name ? ' ' + l.name : '';
    const qTxt = (l, k) => k === 'sw' ? (l.qty === l.origQty ? 'cant. ' + l.qty : 'cant. ' + l.origQty + ' → ' + l.qty)
        : k === 'add' ? '0 → ' + l.qty : k === 'note' ? 'cant. ' + l.qty : 'pedía ' + l.origQty + ' → ' + l.qty;
    const GROUPS = [['rm', '❌ Quitados'], ['sw', '🔄 Cambiados por otro'], ['less', '➖ Menos cantidad'], ['more', '➕ Más cantidad'], ['add', '🆕 Agregados'], ['note', '📝 Solo con nota']];
    function drawChanges() {
        const box = $('pbChgBox');
        if (!box) return;
        box.hidden = !isDone;
        if (!isDone) return;
        const g = changes(), n = GROUPS.reduce((m, [k]) => m + (k === 'note' ? 0 : g[k].length), 0);
        const uo = lines.reduce((m, l) => m + (l.orig ? l.origQty : 0), 0), uf = lines.reduce((m, l) => m + l.qty, 0);
        const t = totals(), d = t.fin - t.orig;
        $('pbChgInfo').textContent = n ? n + ' cambio(s) de ' + lines.filter((l) => l.orig).length + ' productos del pedido original.' : '✅ Se alistó igual al pedido.';
        $('pbChg').innerHTML = GROUPS.filter(([k]) => g[k].length).map(([k, t]) => '<h3>' + t + ' (' + g[k].length + ')</h3><ul>' + g[k].map((l) =>
            '<li' + (k === 'rm' ? ' class="rm"' : '') + '>' + (k === 'sw' ? '<b>' + esc(l.base.code) + '</b> <span class="arrow">→</span> ' : '') +
            '<b>' + esc(l.code) + '</b>' + esc(nm(l)) + '<span class="q">' + qTxt(l, k) + '</span>' + (l.note ? '<span class="n">📝 ' + esc(l.note) + '</span>' : '') + '</li>').join('') + '</ul>').join('') +
            '<div class="sum"><div><span>Unidades</span> ' + uo + ' → ' + uf + '</div><div><span>Total original</span> ' + money(t.orig) + '</div>' +
            '<div><span>Total final</span> <b>' + money(t.fin) + '</b></div><div><span>Diferencia</span> <b class="' + (d > 0 ? 'up' : d < 0 ? 'down' : '') + '">' +
            (d > 0 ? '+' : d < 0 ? '−' : '') + money(Math.abs(d)) + '</b></div></div>';
    }
    function changesText() {
        const g = changes(), t = totals(), d = t.fin - t.orig;
        const head = 'Pedido' + (order.number ? ' N.º ' + order.number : '') + (order.client ? ' · ' + order.client : '') + ' — cambios en el alistado' + (who.trim() ? ' (chequeó ' + who.trim() + ')' : '');
        const body = GROUPS.filter(([k]) => g[k].length).map(([k, tt]) => tt + ':\n' + g[k].map((l) => '• ' + (k === 'sw' ? l.base.code + ' → ' : '') + l.code + nm(l) + ' (' + qTxt(l, k) + ')' + (l.note ? ' — ' + l.note : '')).join('\n')).join('\n\n');
        return head + '\n\n' + (body || '✅ Se alistó igual al pedido.') + '\n\nTotal original ' + money(t.orig) + ' · Total final ' + money(t.fin) + ' · Diferencia ' + (d > 0 ? '+' : d < 0 ? '−' : '') + money(Math.abs(d));
    }
    $('pbChgCopy').addEventListener('click', async () => {
        let ok = false;
        try { await navigator.clipboard.writeText(changesText()); ok = true; } catch (e) { ok = false; }
        $('pbChgMsg').textContent = ok ? '✅ ¡Copiado! Pégalo en WhatsApp.' : '⚠️ No se pudo copiar.';
        setTimeout(() => { $('pbChgMsg').textContent = ''; }, 3500);
    });
    $('pbChgBack').addEventListener('click', () => { window.scrollTo({ top: 0, behavior: 'smooth' }); });

    // ---- Listado para copiar (pedido listo): código ‖ cantidad final, como el Extractor pero a la inversa ----
    const copyText = () => lines.filter((l) => l.qty > 0 && l.code).map((l) => [l.code, '', l.qty, 'UNIDAD', ''].join('\t')).join('\n');
    function drawCopy() {
        drawChanges();
        const box = $('pbCopyBox');
        if (!box) return;
        box.hidden = !isDone;
        if (!isDone) return;
        const txt = copyText();
        $('pbCopyText').value = txt;
        $('pbCopyInfo').textContent = txt ? txt.split('\n').length + ' códigos · ' + lines.reduce((n, l) => n + (l.qty > 0 ? l.qty : 0), 0) + ' unidades' : 'Sin códigos con cantidad.';
    }
    $('pbCopyBtn').addEventListener('click', async () => {
        const text = copyText();
        let ok = false;
        try { await navigator.clipboard.writeText(text); ok = true; } catch (e) {
            const ta = $('pbCopyText'); ta.select();
            try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
        }
        $('pbCopyMsg').textContent = ok ? '✅ ¡Copiado! Pégalo en Excel o Google Sheets.' : '⚠️ No se pudo copiar; selecciona el texto y cópialo a mano.';
        setTimeout(() => { $('pbCopyMsg').textContent = ''; }, 3500);
    });

    // ---- PDF «Pedido finalizado» (opcional) ----
    const today = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
    const nowText = () => new Date().toLocaleString('es-CO', { dateStyle: 'medium', timeStyle: 'short' });
    const defName = () => 'Pedido_finalizado_' + ((KP.clean(order.number || order.client).replace(/[^\wÁÉÍÓÚÜÑáéíóúüñ -]+/g, '').trim().replace(/\s+/g, '_')) || today()) + '_' + today();
    let pdfFile = null, busy = false;

    async function build() {
        if (!window.jspdf || !window.jspdf.jsPDF) throw new Error('El generador de PDF no cargó; recarga la página');
        const imgs = new Map();
        const todo = lines.filter((l) => l.photo);
        for (let i = 0; i < todo.length; i += 6) {
            await Promise.all(todo.slice(i, i + 6).map((l) => KP.prepare(l.photo.id, 300).then((x) => imgs.set(l.id, x)).catch(() => {})));
            msg('Preparando fotos… ' + Math.min(i + 6, todo.length) + ' de ' + todo.length);
        }
        const doc = new window.jspdf.jsPDF({ unit: 'mm', format: 'a4' });
        const W = 210, M = 10, T = KP.clean;
        const cols = [['N.º', 7], ['Foto', 16], ['Código', 28], ['Producto / nota', 50], ['Precio', 23], ['Ped.', 10], ['Final', 11], ['Subtotal', 25], ['Estado', 20]];
        const t = totals(), d = t.fin - t.orig;
        let y = 0;
        const band = () => {
            doc.setFillColor(28, 28, 30); doc.rect(0, 0, W, 22, 'F');
            doc.setTextColor(201, 168, 76); doc.setFont('helvetica', 'bold'); doc.setFontSize(18); doc.text('Pedido finalizado', M, 14);
            doc.setTextColor(30, 30, 30);
        };
        const head = () => {
            doc.setFillColor(201, 168, 76); doc.rect(M, y, W - 2 * M, 7, 'F');
            doc.setFont('helvetica', 'bold'); doc.setFontSize(8); doc.setTextColor(28, 28, 30);
            let x = M; cols.forEach((c) => { doc.text(c[0], x + 1, y + 4.8); x += c[1]; });
            doc.setTextColor(30, 30, 30); y += 7;
        };
        band(); y = 30;
        doc.setFontSize(10);
        const info = [['Pedido N.º', order.number], ['Cliente', order.client], ['Fecha del pedido', order.date], ['Finalizado', nowText()], ['Chequeado por', who.trim()]].filter((x) => x[1]);
        info.forEach((x) => { doc.setFont('helvetica', 'bold'); doc.text(T(x[0]) + ':', M, y); doc.setFont('helvetica', 'normal'); doc.text(T(x[1]), M + 38, y); y += 5.5; });
        y += 2;
        const cnt = (f) => lines.filter(f).length;
        const sum = [['Total original', money(t.orig)], ['Total final', money(t.fin)], ['Diferencia', (d > 0 ? '+' : d < 0 ? '-' : '') + money(Math.abs(d))]];
        doc.setFillColor(245, 240, 225); doc.rect(M, y, W - 2 * M, 16, 'F');
        sum.forEach((x, i) => { const sx = M + 4 + i * 62; doc.setFont('helvetica', 'normal'); doc.setFontSize(8); doc.text(x[0], sx, y + 5); doc.setFont('helvetica', 'bold'); doc.setFontSize(12); doc.text(x[1], sx, y + 12); });
        y += 20; doc.setFontSize(8.5); doc.setFont('helvetica', 'normal');
        doc.text(T(cnt((l) => status(l).t === 'Completo') + ' completos · ' + cnt((l) => status(l).t === 'Menos') + ' con menos · ' + cnt((l) => status(l).t === 'Más') + ' con más · ' +
            cnt((l) => status(l).t === 'Cambiado') + ' cambiados · ' + cnt((l) => status(l).t === 'Agregado') + ' agregados · ' + cnt((l) => status(l).t === 'Quitado') + ' quitados' +
            (t.noPrice ? ' · ' + t.noPrice + ' sin precio' : '')), M, y);
        y += 6; head();
        const RH0 = 16, NW = W - 2 * M - 25;
        lines.forEach((l, i) => {
            // Nota completa (respeta los saltos de línea) en una franja a lo ancho, debajo de la fila.
            doc.setFontSize(7.5);
            const nl = l.note ? String(l.note).split(/\n/).map((p) => T(p)).filter(Boolean)
                .flatMap((p, j) => doc.splitTextToSize((j ? '' : 'Nota: ') + p, NW)) : [];
            doc.setFontSize(8);
            const RH = RH0 + (nl.length ? nl.length * 3.3 + 1.5 : 0);
            if (y + RH > 284) { doc.addPage(); y = 12; head(); }
            const st = status(l), s = sub(l);
            if (st.t === 'Menos' || st.t === 'Quitado') { doc.setFillColor(253, 232, 232); doc.rect(M, y, W - 2 * M, RH, 'F'); }
            doc.setDrawColor(210, 210, 210); doc.line(M, y + RH, W - M, y + RH);
            const im = imgs.get(l.id);
            if (im) { try { const k = Math.min(14 / im.w, 14 / im.h); doc.addImage(im.data, 'JPEG', M + 7 + 1 + (14 - im.w * k) / 2, y + 1 + (14 - im.h * k) / 2, im.w * k, im.h * k); } catch (e) { /* sin foto */ } }
            if (l.photo) doc.link(M + 7, y, 16, RH, { url: 'https://drive.google.com/file/d/' + encodeURIComponent(l.photo.id) + '/view' });
            doc.setFont('helvetica', 'normal'); doc.setFontSize(8); doc.setTextColor(30, 30, 30);
            let x = M; const cell = (txt, w, o) => { doc.text(T(txt), x + 1, y + (o || 6), { maxWidth: w - 2 }); x += w; };
            cell(String(i + 1), 7); x += 16;
            doc.setFont('helvetica', 'bold'); cell(l.code, 28); doc.setFont('helvetica', 'normal');
            const nm = doc.splitTextToSize(T(l.name || 'Sin nombre'), 48).slice(0, 2);
            doc.text(nm, x + 1, y + 5);
            if (nl.length) { doc.setFontSize(7.5); doc.setTextColor(90, 90, 90); doc.text(nl, M + 24, y + RH0 + 1.5); doc.setFontSize(8); doc.setTextColor(30, 30, 30); }
            x += 50;
            cell(l.price == null ? 'Sin precio' : money(l.price), 23); cell(String(l.orig ? l.origQty : 0), 10); cell(String(l.qty), 11);
            doc.setFont('helvetica', 'bold'); cell(s == null ? '-' : money(s), 25); doc.setFont('helvetica', 'normal');
            doc.setTextColor(...(st.c === 'red' ? [190, 40, 50] : st.c === 'green' ? [30, 130, 60] : [160, 110, 20]));
            const stx = st.t + (st.t === 'Cambiado' && l.base ? ' (de ' + l.base.code + ')' : '');
            doc.setFontSize(7); doc.text(doc.splitTextToSize(T(stx), 18), x + 1, y + 6); doc.setTextColor(30, 30, 30);
            y += RH;
        });
        y += 4; if (y > 280) { doc.addPage(); y = 14; }
        doc.setFont('helvetica', 'bold'); doc.setFontSize(10); doc.text('Total final: ' + money(t.fin) + '   (original ' + money(t.orig) + ')', W - M, y, { align: 'right' });
        const n = doc.getNumberOfPages();
        for (let p = 1; p <= n; p++) { doc.setPage(p); doc.setFont('helvetica', 'normal'); doc.setFontSize(7.5); doc.setTextColor(120, 120, 120); doc.text('Pág. ' + p + ' de ' + n, W - M, 292, { align: 'right' }); }
        return new File([doc.output('blob')], defName() + '.pdf', { type: 'application/pdf' });
    }

    let pdfjs = null, pvToken = 0;
    async function showPreview() {
        const pages = $('pbPages');
        pages.innerHTML = '<p>Cargando el previo…</p>';
        $('pbShare').hidden = !KP.canShareFiles;
        $('pbPv').hidden = false; document.body.style.overflow = 'hidden';
        const my = ++pvToken;
        try {
            if (!pdfjs) {
                pdfjs = await import('/assets/vendor/pdfjs/pdf.min.js');
                pdfjs.GlobalWorkerOptions.workerSrc = '/assets/vendor/pdfjs/pdf.worker.min.js';
            }
            const pdf = await pdfjs.getDocument({ data: new Uint8Array(await pdfFile.arrayBuffer()) }).promise;
            if (my !== pvToken) return;
            pages.innerHTML = '';
            const width = Math.min(820, pages.clientWidth - 32) * (window.devicePixelRatio || 1);
            for (let n = 1; n <= pdf.numPages; n++) {
                const page = await pdf.getPage(n);
                if (my !== pvToken) return;
                const v = page.getViewport({ scale: width / page.getViewport({ scale: 1 }).width });
                const cv = document.createElement('canvas'); cv.width = v.width; cv.height = v.height;
                pages.appendChild(cv);
                await page.render({ canvasContext: cv.getContext('2d'), viewport: v }).promise;
            }
        } catch (e) { pages.innerHTML = '<p>No se pudo mostrar el previo (' + esc(e && e.message ? e.message : e) + '). Puedes descargarlo igual.</p>'; }
    }
    const closePv = () => { pvToken++; $('pbPv').hidden = true; $('pbPages').innerHTML = ''; document.body.style.overflow = ''; };
    $('pbClose').addEventListener('click', closePv);
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !$('pbPv').hidden) closePv(); });
    const outFile = () => KP.named(pdfFile, $('pbName'));
    $('pbDown').addEventListener('click', () => KP.download(outFile(), msg));
    $('pbShare').addEventListener('click', () => KP.share(outFile(), 'Pedido finalizado', msg));

    $('pbDone').addEventListener('click', async () => {
        if (busy) return;
        if (!isDone) {
            if (SID && (offline || !navigator.onLine)) { msg('📴 Sin señal: para finalizar hace falta señal. Tu avance está guardado en este celular.'); $('pbMsg').dataset.keep = '1'; return; }
            $('pbDone').disabled = true; $('pbMsg').dataset.keep = '1';
            if (SID) {
                if (srv) { srv.who = who.trim(); srv.finished = Math.floor(Date.now() / 1000); }
                await saveServer(true);
                if (!isDone) { $('pbDone').disabled = false; msg('⚠️ No se pudo finalizar todavía (' + (offline ? 'sin señal' : 'revisa el aviso') + '). Tu avance sigue guardado en este celular; inténtalo de nuevo.'); return; }
            } else setStatus('listo');
            msg('✅ Pedido finalizado' + (SID ? ' y marcado en verde en Pedidos bodega' : '') + '. Revisa los cambios y copia el listado.');
            delete $('pbMsg').dataset.keep; drawFin();
        }
        drawCopy(); $('pbChgBox').scrollIntoView({ behavior: 'smooth', block: 'center' });
    });

    // ---- Arranque ----
    $('pbBody').hidden = false; $('pbFin').hidden = false;
    setStatus(isDone ? 'listo' : 'pendiente');
    drawOrder(); drawProg(); drawList();
    if (SID && !isDone) {
        if (srv && srv.lock && !srv.lock.mine) setRo(true, srv.lock); else takeLock();
        lockTimer = setInterval(takeLock, 30000);
    }
    if (offline) { wasOffline = true; }
    drawNet();
    // Sin señal (Etapa 4): service worker que guarda la página, los scripts y las fotos para poder abrir el pedido sin internet
    if (SID && 'serviceWorker' in navigator) navigator.serviceWorker.register('/sw-bodega.js', { scope: '/pedido-bodega' }).catch(() => {});
    async function warm() { // primera vez: deja en la copia del celular la página, los archivos y las fotos de este pedido
        if (!SID || offline || !('caches' in window)) return;
        try {
            const c = await caches.open('kino-bodega-v1');
            const urls = [location.href].concat(Array.from(document.querySelectorAll('link[rel=stylesheet][href], script[src]')).map((e) => e.href || e.src),
                lines.filter((l) => l.photo).map((l) => new URL('/enviar-catalogo/foto/' + encodeURIComponent(l.photo.id), location.origin).href));
            for (const u of new Set(urls)) {
                try {
                    if (u !== location.href && await c.match(u, { ignoreVary: true })) continue;
                    const r = await fetch(u, { credentials: 'same-origin' });
                    if (r.ok) await c.put(u, r);
                } catch (e) { /* ese archivo no se guardó */ }
            }
        } catch (e) { /* sin copia local */ }
    }
    (async () => {
        try {
            const need = lines.filter((l) => l.photo === undefined || l.brand === undefined || (l.orig && !l.name) || l.price == null);
            const codes = [...new Set(need.map((l) => l.code).filter(Boolean))];
            if (!codes.length) { lines.forEach((l) => { if (l.photo === undefined) l.photo = null; }); return; } // (finally: warm)
            const p = await lookup(codes);
            lines.forEach((l) => {
                const x = pick(p, l.code);
                if (l.photo === undefined) l.photo = x && x.id ? { id: String(x.id), sku: String(x.sku || l.code) } : null;
                if (l.brand === undefined) l.brand = x && x.brand ? String(x.brand) : '';
                if (x) {
                    if (!l.name) l.name = x.name || '';
                    if (l.price == null && x.price != null) l.price = Number(x.price); // precio del pedido primero; el del visor solo si falta
                    if (l.base && l.base.code === l.code) { l.base.name = l.name; l.base.price = l.price; l.base.photo = l.photo; }
                }
            });
            save(); drawList();
        } catch (e) { lines.forEach((l) => { if (l.photo === undefined) l.photo = null; }); drawList(); if (!offline) { msg('⚠️ No se pudieron buscar las fotos (' + (e && e.message ? e.message : e) + ').'); $('pbMsg').dataset.keep = '1'; } }
        finally { warm(); }
    })();
})();
