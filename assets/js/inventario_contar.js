/**
 * /inventario/contar (plan KINO v1.1, fase 2): conteo físico desde el celular.
 * Estante → código (escáner o búsqueda) → confirmar foto y color → unidades → Guardar y siguiente.
 * No muestra la cifra esperada. Cada captura lleva un identificador único (op): si se corta la señal queda en cola
 * («pendiente de sincronizar») y al reconectar se envía sin duplicar. La foto orienta; el código identifica.
 */
(function () {
    'use strict';
    const box = document.getElementById('cnt');
    if (!box) return;
    const $ = (id) => document.getElementById(id);
    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const countId = box.dataset.id, csrf = box.dataset.csrf;
    const qKey = 'kinoConteoCola_' + countId, dKey = 'kinoConteoHechas_' + countId, sKey = 'kinoConteoEstante_' + countId;
    const read = (k, d) => { try { return JSON.parse(localStorage.getItem(k)) ?? d; } catch (e) { return d; } };
    const write = (k, v) => { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { alert('Este celular no deja guardar la cola: no cierres la página hasta sincronizar.'); } };
    const uuid = () => (window.crypto && crypto.randomUUID ? crypto.randomUUID() : 'c' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12));
    let queue = read(qKey, []), done = read(dKey, []);
    let cur = null; // {p, qty, mark}
    let busy = false;

    $('cntShelf').value = read(sKey, '');
    const shelf = () => $('cntShelf').value.trim();
    $('cntShelf').addEventListener('change', () => write(sKey, shelf()));
    $('cntShelf').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); write(sKey, shelf()); $('cntQ').focus(); } });

    function beep() {
        try { const a = new (window.AudioContext || window.webkitAudioContext)(), o = a.createOscillator(); o.frequency.value = 880; o.connect(a.destination); o.start(); o.stop(a.currentTime + 0.08); } catch (e) { /* sin sonido */ }
        if (navigator.vibrate) navigator.vibrate(40);
    }
    function paintStatus(text) {
        $('cntPending').textContent = queue.length;
        $('cntDone').textContent = done.length;
        if (text != null) $('cntLast').innerHTML = text;
    }

    // ── Búsqueda ──
    async function search(q, exactOnly) {
        const p = new URLSearchParams({ modo: 'inventario', q, p: 1 });
        const r = await fetch('/api/vender?' + p, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.status === 401) { location.href = '/admin/login'; return []; }
        if (!r.ok) throw new Error('http ' + r.status);
        const items = (await r.json()).items || [];
        const ex = items.filter((i) => i.sku.toLowerCase() === q.toLowerCase());
        return exactOnly ? ex : (ex.length ? ex : items.slice(0, 12));
    }
    async function lookup(q) {
        q = q.trim();
        if (!q) return;
        if (!shelf()) { alert('Primero escanea o escribe el estante.'); $('cntShelf').focus(); return; }
        // Modo por unidad: leer otra vez el mismo código suma 1
        if (cur && $('cntUnit').checked && cur.p.sku.toLowerCase() === q.toLowerCase()) { setQty((cur.qty || 0) + 1); beep(); $('cntQ').value = ''; return; }
        $('cntResults').innerHTML = '<p class="ky-help">Buscando…</p>';
        let list;
        try { list = await search(q); } catch (e) { $('cntResults').innerHTML = '<p class="ky-help">Sin conexión para buscar. Intenta de nuevo.</p>'; return; }
        if (list.length === 1 && list[0].sku.toLowerCase() === q.toLowerCase()) { $('cntResults').innerHTML = ''; openCard(list[0]); $('cntQ').value = ''; return; }
        $('cntResults').innerHTML = list.length
            ? list.map((p, i) => '<button type="button" class="ky-cnt-pick" data-i="' + i + '">' + (p.cover ? '<img src="' + esc(p.cover) + '" alt="">' : '<span class="ky-noimg">Sin foto</span>') + '<b>' + esc(p.sku) + '</b><small>' + esc(p.color || p.name) + '</small></button>').join('')
            : '<p class="ky-help">No encontré ese código. Si no tiene etiqueta, déjalo aparte para identificarlo (no se crean productos).</p>';
        $('cntResults').onclick = (e) => { const b = e.target.closest('[data-i]'); if (b) { openCard(list[+b.dataset.i]); $('cntResults').innerHTML = ''; $('cntQ').value = ''; } };
    }
    $('cntQ').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); lookup($('cntQ').value); } });

    // ── Tarjeta grande ──
    function openCard(p) {
        cur = { p, qty: $('cntUnit').checked ? 1 : null, mark: 'normal' };
        const locs = (p.locs || []).map((l) => esc(l.location) + (l.main ? ' (principal)' : '')).join(' · ') || 'Sin ubicación registrada';
        $('cntCard').hidden = false;
        $('cntCard').innerHTML =
            '<button type="button" class="ky-cnt-photo" id="cntZoom" aria-label="Ampliar foto">' + (p.cover ? '<img src="' + esc(p.cover) + '" alt="Foto de ' + esc(p.sku) + '">' : '<span class="ky-noimg">Sin foto</span>') + '</button>' +
            '<h2>' + esc(p.sku) + '</h2><p class="ky-help">' + esc(p.name) + (p.color ? ' · <b>' + esc(p.color) + '</b>' : '') + '<br>Ubicaciones: ' + locs + '<br>Contando en: <b>' + esc(shelf()) + '</b></p>' +
            '<div class="ky-cnt-qty"><button type="button" data-d="-1">−1</button><input id="cntN" inputmode="numeric" aria-label="Unidades" placeholder="Unidades"><button type="button" data-d="1">+1</button><button type="button" data-d="5">+5</button></div>' +
            '<div class="ky-cnt-marks"><button type="button" data-m="cero">Confirmar cero</button><button type="button" data-m="sin_etiqueta">Sin etiqueta</button><button type="button" data-m="dudosa">Variante dudosa</button><button type="button" data-m="danado">Dañado</button></div>' +
            '<p class="ky-help" id="cntMark"></p>' +
            '<button type="button" class="ky-btn" id="cntSave">Guardar y siguiente</button> <button type="button" class="ky-btn2" id="cntSkip">Cancelar</button>';
        setQty(cur.qty);
        $('cntN').addEventListener('input', () => { const v = $('cntN').value.replace(/\D/g, ''); cur.qty = v === '' ? null : +v; if (cur.mark === 'cero') setMark('normal'); });
        $('cntN').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); save(); } });
        $('cntSave').onclick = save;
        $('cntSkip').onclick = closeCard;
        $('cntZoom').onclick = () => $('cntZoom').classList.toggle('big');
        $('cntCard').querySelectorAll('[data-d]').forEach((b) => { b.onclick = () => { setQty(Math.max(0, (cur.qty || 0) + +b.dataset.d)); if (cur.mark === 'cero') setMark('normal'); }; });
        $('cntCard').querySelectorAll('[data-m]').forEach((b) => { b.onclick = () => setMark(cur.mark === b.dataset.m ? 'normal' : b.dataset.m); });
        if (!$('cntUnit').checked) $('cntN').focus();
    }
    function setQty(n) { cur.qty = n; const i = $('cntN'); if (i) i.value = n == null ? '' : n; }
    function setMark(m) {
        cur.mark = m;
        if (m === 'cero') setQty(0);
        $('cntCard').querySelectorAll('[data-m]').forEach((b) => b.classList.toggle('on', b.dataset.m === m));
        $('cntMark').textContent = { normal: '', cero: 'Se guardará CERO confirmado.', sin_etiqueta: 'Queda para revisión: no cambia nada.', dudosa: 'Queda para revisión: no cambia nada.', danado: 'Queda para revisión: no cambia nada.' }[m];
    }
    function closeCard() { cur = null; $('cntCard').hidden = true; $('cntCard').innerHTML = ''; $('cntQ').focus(); }

    function save() {
        if (!cur) return;
        if (!shelf()) { alert('Falta el estante.'); return; }
        if (cur.mark === 'normal' && !cur.qty) { alert(cur.qty === 0 ? 'Para registrar cero toca «Confirmar cero».' : 'Escribe las unidades.'); return; }
        const op = { op: uuid(), accion: 'capturar', conteo: countId, sku: cur.p.sku, ubicacion: shelf(), cantidad: cur.mark === 'normal' || cur.mark === 'cero' ? cur.qty : (cur.qty || ''), marca: cur.mark };
        queue.push(op); write(qKey, queue);
        paintStatus('Guardando ' + esc(op.sku) + '…');
        closeCard();
        flush();
    }

    // ── Cola: envía en orden; un error de red deja la captura para el próximo intento ──
    async function post(body) {
        const r = await fetch('/api/inventario', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, Accept: 'application/json' }, body: JSON.stringify(body) });
        if (r.status === 401) { location.href = '/admin/login'; throw new Error('login'); }
        const j = await r.json().catch(() => ({}));
        return { status: r.status, j };
    }
    async function flush() {
        if (busy || !queue.length) { paintStatus(); return; }
        busy = true;
        try {
            while (queue.length) {
                const op = queue[0];
                let res;
                try { res = await post(op); } catch (e) { paintStatus('⚠️ Sin conexión: ' + queue.length + ' pendiente(s) de sincronizar. Se envían solos al volver la señal.'); break; }
                if (res.status >= 500) { paintStatus('⚠️ El servidor no respondió. Se reintenta en unos segundos.'); break; }
                queue.shift(); write(qKey, queue);
                if (res.status === 200 && res.j.ok) {
                    if (!res.j.repetida) { done.push({ line: res.j.line, sku: op.sku, shelf: op.ubicacion, qty: op.cantidad, mark: op.marca }); write(dKey, done.slice(-200)); }
                    paintStatus('✓ Guardado: <b>' + esc(op.sku) + '</b> en ' + esc(op.ubicacion) + ' · ' + esc(op.marca === 'normal' ? op.cantidad + ' u.' : op.marca === 'cero' ? 'cero' : op.marca) + ' <button type="button" class="ky-link" id="cntUndo">Deshacer</button>');
                } else {
                    paintStatus('⚠️ No se guardó ' + esc(op.sku) + ': ' + esc(res.j.error || 'error'));
                }
            }
        } finally { busy = false; paintStatus(); }
    }
    document.addEventListener('click', async (e) => {
        if (e.target.id !== 'cntUndo') return;
        const last = done[done.length - 1];
        if (!last || !confirm('¿Deshacer la captura de ' + last.sku + ' en ' + last.shelf + '?')) return;
        try {
            const res = await post({ op: uuid(), accion: 'deshacer', conteo: countId, sku: last.sku, linea: last.line });
            if (res.status === 200) { done.pop(); write(dKey, done); paintStatus('Captura de ' + esc(last.sku) + ' deshecha.'); } else paintStatus('⚠️ ' + esc(res.j.error || 'No se pudo deshacer'));
        } catch (err) { paintStatus('⚠️ Sin conexión para deshacer.'); }
    });
    window.addEventListener('online', flush);
    setInterval(flush, 15000);
    window.addEventListener('beforeunload', (e) => { if (queue.length) { e.preventDefault(); e.returnValue = ''; } });

    paintStatus(queue.length ? 'Hay capturas pendientes de sincronizar de antes.' : '');
    flush();
    const start = box.dataset.sku;
    if (start) { if (shelf()) lookup(start); else { $('cntQ').value = start; $('cntShelf').focus(); } } else $(shelf() ? 'cntQ' : 'cntShelf').focus();
})();
