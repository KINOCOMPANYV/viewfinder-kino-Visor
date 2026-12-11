/* Alistamiento dentro del pedido v2 (/pedidos/{id}). Guarda en /pedidos-alistar/api/{id} (misma tabla warehouse_orders). */
(function () {
    const box = document.getElementById('alistar');
    if (!box) return;
    const d = JSON.parse(box.dataset.wh), csrf = box.dataset.csrf, ro = box.dataset.readonly === '1';
    const lines = d.lines, covers = d.covers || {}, list = document.getElementById('alList'), foot = document.getElementById('alFoot'), msg = document.getElementById('alMsg');
    let who = d.who || '', timer = null;
    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const pending = () => lines.filter((l) => !l.checked && l.qty > 0).length;
    function save(done, unlock) {
        clearTimeout(timer);
        return fetch('/pedidos-alistar/api/' + d.id, {
            method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
            body: JSON.stringify({ lines, who: who.trim(), checked: lines.filter((l) => l.checked).length, done: !!done, unlock: unlock || undefined }),
        }).then(async (r) => {
            const j = await r.json().catch(() => ({}));
            if (r.status >= 500) throw Object.assign(new Error('el servidor no respondió'), { net: true });
            if (!r.ok) throw new Error(j.error || 'error ' + r.status);
            if (j.md5) baseMd5 = j.md5;
            snap();
            return j;
        }, (e) => { throw Object.assign(new Error('sin señal'), { net: true }); });
    }
    // ---- Sin señal: el avance se guarda en este celular y se sube solo cuando vuelve la señal ----
    // PEND = avance por subir (base = huella del avance del servidor sobre el que se trabajó; si otro lo cambió, gana el servidor).
    // SNAP = última copia confirmada por el servidor (por si la página se abre sin señal desde la copia del celular).
    const PEND = 'kinoV2Pend:' + d.id, SNAP = 'kinoV2Snap:' + d.id, t0 = Date.now();
    let baseMd5 = d.md5 || '', offline = false, rev = 0, lostNote = '';
    const srvNow = () => (+d.ts || 0) + (Date.now() - t0) / 1000;
    const store = (k, v) => { try { if (v) localStorage.setItem(k, JSON.stringify(v)); else localStorage.removeItem(k); return true; } catch (e) { return false; } };
    const read = (k) => { try { return JSON.parse(localStorage.getItem(k) || 'null'); } catch (e) { return null; } };
    const setPending = (on) => store(PEND, on ? { base: baseMd5, who, lines, covers, ts: srvNow() } : null);
    function snap() { store(SNAP, { md5: baseMd5, who, lines, covers, ts: srvNow() }); }
    const net = document.createElement('div');
    net.hidden = true; net.setAttribute('role', 'status');
    net.style.cssText = 'margin:.5rem 0;padding:.65rem .8rem;border-radius:10px;border:1px solid #e0a10088;border-left:4px solid #e0a100;background:#e0a10018;line-height:1.4';
    msg.parentNode.insertBefore(net, msg);
    function drawNet(back) {
        if (ro) { net.hidden = true; return; }
        if (offline) { net.hidden = false; net.innerHTML = '📴 <b>Sin señal.</b> Sigue alistando: tu avance se guarda en este celular y se sube solo cuando vuelva la señal. Para finalizar sí hace falta señal.'; }
        else if (back) { net.hidden = false; net.innerHTML = '✅ Volvió la señal: tu avance ya se subió.'; setTimeout(() => { if (!offline && !lostNote) net.hidden = true; }, 4000); }
        else if (lostNote) { net.hidden = false; net.textContent = lostNote; }
        else net.hidden = true;
    }
    // Estado de guardado real: «Guardado» solo después de que el servidor confirma; si falla, botón para reintentar.
    let dirty = false, seq = 0;
    const hhmm = () => new Date().toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit' });
    function autosave() {
        const mine = ++seq, myRev = rev; msg.textContent = 'Guardando…'; clearTimeout(timer); timer = null;
        return save(false).then(() => {
            if (myRev === rev) setPending(false);
            const was = offline; offline = false; drawNet(was);
            if (mine === seq) { dirty = false; msg.textContent = 'Guardado a las ' + hhmm(); }
        })
            .catch((e) => {
                if (e.net) { offline = true; drawNet(); msg.textContent = 'Guardado en este celular a las ' + hhmm() + ' (falta subirlo).'; return; }
                msg.textContent = 'No se pudo guardar: ' + e.message + ' ';
                const b = document.createElement('button'); b.type = 'button'; b.className = 'v2-act'; b.textContent = 'Reintentar'; b.onclick = autosave; msg.appendChild(b);
            });
    }
    let kept = false; // el avance quedó guardado en este celular
    const later = () => { dirty = true; rev++; kept = setPending(true); clearTimeout(timer); msg.textContent = 'Cambios sin guardar…'; timer = setTimeout(autosave, 800); };
    window.addEventListener('beforeunload', (ev) => { if (dirty && !kept) { ev.preventDefault(); ev.returnValue = ''; } });
    // Reintento: al volver la señal y cada 15 s mientras haya avance por subir
    window.addEventListener('online', () => { if (dirty && !ro) autosave(); });
    window.addEventListener('offline', () => { offline = true; drawNet(); });
    setInterval(() => { if (dirty && !ro && !timer) autosave(); }, 15000);
    const money = (n) => '$' + Math.round(n).toLocaleString('es-CO');
    const pct = +d.pct || 0;
    // Total en vivo: lo pedido (precio original × cantidad pedida) vs lo alistado (precio × cantidad actual), con descuento.
    function totals() {
        let orig = 0, now = 0, short = 0, more = 0, swapped = 0, added = 0, removed = 0, noted = 0, units = 0, refs = 0;
        lines.forEach((l) => {
            const bp = l.base && l.base.price != null ? +l.base.price : (l.price != null ? +l.price : 0);
            const q = +l.qty || 0, oq = +l.origQty || 0;
            if (l.orig !== false) { orig += bp * oq; if (q < oq) short += oq - q; else if (q > oq) more += q - oq; if (q === 0) removed++; }
            else if (q > 0) added++;
            if (l.base && l.base.code && l.code !== l.base.code) swapped++;
            if (l.note) noted++;
            now += (l.price != null ? +l.price : 0) * q;
            units += q; if (q > 0) refs++;
        });
        const k = 1 - pct / 100, diff = (orig - now) * k;
        const head = document.getElementById('ordTotal');
        if (head) head.textContent = 'Total ' + (now > 0 ? money(now * k + (window.ORD_FEE || 0)) : '—');
        const chg = [];
        if (short) chg.push(short + ' unidad' + (short === 1 ? '' : 'es') + ' faltante' + (short === 1 ? '' : 's'));
        if (more) chg.push(more + ' de más');
        if (removed) chg.push(removed + ' producto' + (removed === 1 ? '' : 's') + ' sin alistar');
        if (swapped) chg.push(swapped + ' cambiado' + (swapped === 1 ? '' : 's'));
        if (added) chg.push(added + ' agregado' + (added === 1 ? '' : 's'));
        if (noted) chg.push(noted + ' con nota');
        return '<div style="flex-basis:100%;margin-top:.4rem;padding:1rem 1.1rem;border-radius:12px;background:var(--color-bg);border:1px solid var(--color-border-hover)">' +
            '<div style="display:flex;justify-content:space-between;gap:1rem;flex-wrap:wrap;align-items:baseline">' +
            '<div><div class="v2-code">Cliente</div><b style="font-size:1.15rem">' + esc(d.client || 'Sin nombre') + '</b>' + (d.number ? ' <span class="v2-code">' + esc(d.number) + '</span>' : '') + '</div>' +
            '<div style="text-align:right"><div class="v2-code">Total alistado' + (pct ? ' (con ' + pct + '% de descuento)' : '') + '</div><b style="font-size:1.9rem;line-height:1.1">' + money(now * k) + '</b></div></div>' +
            '<div style="display:flex;gap:1.2rem;flex-wrap:wrap;margin-top:.7rem;padding-top:.7rem;border-top:1px solid var(--color-border)">' +
            '<span><b>' + refs + '</b> referencia' + (refs === 1 ? '' : 's') + ' · <b>' + units + '</b> unidad' + (units === 1 ? '' : 'es') + '</span>' +
            '<span class="v2-code">Pedido original ' + money(orig * k) + '</span>' +
            (Math.round(diff) !== 0 ? '<span style="color:var(--color-' + (diff > 0 ? 'danger' : 'success') + ')">' + (diff > 0 ? '−' : '+') + money(Math.abs(diff)) + ' vs. pedido</span>' : '') + '</div>' +
            '<div style="margin-top:.5rem">' + (chg.length ? '<b>Cambios:</b> ' + chg.join(' · ') : '<span style="color:var(--color-success)">✅ Sin cambios: igual al pedido</span>') + '</div></div>';
    }
    let swapId = 0; // línea con el buscador de cambio abierto
    const coverSrc = (c) => String(c || '').replace(/^\[VIDEO\]/, '');
    function swapBox(l) {
        return '<div style="flex-basis:100%;margin-top:.4rem"><input id="swQ" placeholder="Busca el producto nuevo: código, nombre o carpeta" autocomplete="off" style="width:100%;padding:.4rem .55rem;border-radius:6px;border:1px solid var(--color-border-hover);background:var(--color-bg);color:inherit">' +
            '<div id="swMsg" class="v2-code" style="margin:.3rem 0">Escribe y toca la foto del producto nuevo.</div>' +
            '<div id="swGrid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:.5rem"></div></div>';
    }
    function bindSwap(l) {
        const inp = document.getElementById('swQ'), grid = document.getElementById('swGrid'), st = document.getElementById('swMsg');
        if (!inp) return;
        inp.focus();
        let t = 0, seq = 0;
        inp.addEventListener('input', () => {
            clearTimeout(t);
            const q = inp.value.trim();
            if (q.length < 2) { grid.innerHTML = ''; return; }
            t = setTimeout(() => {
                const my = ++seq;
                fetch('/api/search?limit=30&q=' + encodeURIComponent(q), { credentials: 'same-origin' }).then((r) => r.json()).then((data) => {
                    if (my !== seq) return;
                    grid.innerHTML = Array.isArray(data) && data.length ? data.map((x) =>
                        '<button type="button" class="v2-chip" data-sku="' + esc(x.sku) + '" data-name="' + esc(x.name || '') + '" data-cover="' + esc(coverSrc(x.cover_image_url)) + '" style="display:block;text-align:left;padding:.3rem;height:auto">' +
                        '<img src="' + esc(coverSrc(x.cover_image_url)) + '" alt="" loading="lazy" style="width:100%;aspect-ratio:1;object-fit:cover;border-radius:6px"><b style="display:block;font-size:.8rem">' + esc(x.sku) + '</b><small style="display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + esc(x.name || '') + '</small></button>').join('')
                        : '<span class="v2-code">Sin resultados con foto.</span>';
                }).catch(() => { if (my === seq) st.textContent = '⚠️ No se pudo buscar.'; });
            }, 250);
        });
        grid.addEventListener('click', (e) => {
            const b = e.target.closest('button[data-sku]'); if (!b) return;
            st.textContent = 'Cambiando…';
            fetch('/enviar-catalogo/extraer', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, body: JSON.stringify({ codes: [b.dataset.sku] }) })
                .then((r) => r.json()).then((j) => {
                    const pr = j && j.photos && j.photos[b.dataset.sku];
                    if (!l.base) l.base = { code: l.code, name: l.name, price: l.price };
                    Object.assign(l, { code: b.dataset.sku, name: b.dataset.name || (pr && pr.name) || '', price: pr && pr.price != null ? Number(pr.price) : null, checked: false });
                    if (b.dataset.cover) covers[l.code] = b.dataset.cover;
                    swapId = 0; draw(); later();
                }).catch(() => { st.textContent = '⚠️ No se pudo cambiar.'; });
        });
    }
    // Agrupado por categoría (promocionales primero, luego A-Z, sin categoría al final); un producto cambiado se queda en el grupo del original.
    const catOf = (l) => (d.cats || {})[l.code] || (l.base && (d.cats || {})[l.base.code]) || '';
    const rank = (c) => { const i = (d.catOrder || []).indexOf(c); return c === '' ? 1e9 : (i < 0 ? 1e6 : i); };
    const displayLines = () => lines.map((l, i) => [l, i]).sort((a, b) => rank(catOf(a[0])) - rank(catOf(b[0])) || a[1] - b[1]).map((x) => x[0]);
    function draw() {
        let lc = null;
        list.innerHTML = displayLines().map((l) => {
            const c = catOf(l); const hd = c !== lc ? (lc = c, '<div class="v2-cathead-d">' + esc(c || 'Sin categoría') + '</div>') : '';
            const img = covers[l.code] ? '<img class="v2-thumb al-zoom" loading="lazy" src="' + esc(covers[l.code]) + '" alt="Ver foto grande" title="Ver foto grande" data-code="' + esc(l.code) + '" data-name="' + esc(l.name) + '">' : '<div class="v2-thumb al-noimg">📦</div>';
            const lock = ro || l.checked; // alistado = bloqueado; solo Administración/Facturación lo abren con contraseña
            const off = lock ? ' disabled' : '';
            return hd + '<div class="al-row' + (l.qty === 0 ? ' al-zero' : '') + (l.checked ? ' al-done' : '') + '">' + img +
                '<div class="al-info"><div class="v2-name">' + esc(l.name) + '</div><span class="v2-code">' + esc(l.code) + ' · pedido <b>' + l.origQty + '</b></span>' +
                (l.base && l.code !== l.base.code ? '<div class="v2-code" style="margin-top:.25rem">🔄 Cambiado · antes ' + esc(l.base.code) + (lock ? '' : ' <button class="v2-chip" data-a="undo" data-i="' + l.id + '">Deshacer</button>') + '</div>' : '') + '</div>' +
                '<div class="al-ctl"><div class="al-qty"><button class="v2-chip" data-a="m" data-i="' + l.id + '"' + off + ' aria-label="Quitar uno">−</button><b>' + l.qty + '</b><button class="v2-chip" data-a="p" data-i="' + l.id + '"' + off + ' aria-label="Agregar uno">+</button></div>' +
                (ro ? (l.checked ? '<span class="al-chk">🔒 Alistado</span>' : '') : l.checked
                    ? '<button class="al-chk" data-a="u" data-i="' + l.id + '" title="Desbloquear: solo Administración o Facturación">🔒 Alistado</button>'
                    : '<label class="al-chk"><input type="checkbox" data-a="c" data-i="' + l.id + '"> Alistado</label>') + '</div>' +
                '<div class="al-extra"><input data-i="' + l.id + '" data-f="note" value="' + esc(l.note) + '" placeholder="Nota (faltante, cambio…)"' + off + '>' +
                (lock ? '' : '<button class="v2-chip" data-a="sw" data-i="' + l.id + '" title="Cambiar por otro producto">🔄 Cambiar</button>') + '</div></div>';
        }).join('');
        const sl = swapId && lines.find((x) => x.id === swapId);
        if (sl && !ro && !sl.checked) {
            const row = list.querySelector('button[data-a="sw"][data-i="' + sl.id + '"]');
            if (row) { row.parentElement.insertAdjacentHTML('beforeend', swapBox(sl)); bindSwap(sl); }
        }
        const p = pending();
        let prog = document.getElementById('alProg');
        if (!ro) {
            if (!prog) { prog = document.createElement('div'); prog.id = 'alProg'; prog.className = 'al-prog'; foot.parentNode.insertBefore(prog, foot); }
            const u = lines.reduce((a, l) => a + (+l.qty || 0), 0), ok = lines.length - p;
            prog.innerHTML = '<span><b>' + ok + ' de ' + lines.length + '</b> listos · ' + u + ' unidad' + (u === 1 ? '' : 'es') + '</span><i style="--p:' + (lines.length ? Math.round(ok * 100 / lines.length) : 0) + '%"></i>' +
                (p ? '' : '<a href="#alFoot" class="v2-btn">Finalizar ↓</a>');
        }
        if (ro) { foot.innerHTML = (d.status === 'listo' ? '🟢 Alistamiento finalizado' + (d.who ? ' · chequeó ' + esc(d.who) : '') : '') + totals(); return; }
        foot.innerHTML = '<span>' + (lines.length - p) + ' de ' + lines.length + ' listos</span>' +
            '<input id="alWho" value="' + esc(who) + '" placeholder="Chequeado por" style="padding:.45rem .6rem;border-radius:8px;border:1px solid var(--color-border-hover);background:var(--color-bg);color:inherit">' +
            '<button class="v2-btn" id="alDone"' + (p ? ' disabled style="opacity:.5;cursor:not-allowed"' : '') + '>✅ Finalizar alistamiento</button>' + totals();
        document.getElementById('alWho').oninput = (e) => { who = e.target.value; later(); };
        document.getElementById('alDone').onclick = () => {
            if (pending() || !who.trim()) { msg.textContent = 'Marca todo y escribe quién chequeó.'; return; }
            if (offline || !navigator.onLine) { msg.textContent = '📴 Sin señal: para finalizar hace falta señal. Tu avance está guardado en este celular.'; return; }
            save(true).then(() => { dirty = false; setPending(false); location.reload(); })
                .catch((e) => { if (e.net) { offline = true; drawNet(); msg.textContent = '📴 No se pudo finalizar (sin señal). Tu avance sigue guardado en este celular; inténtalo de nuevo.'; } else msg.textContent = '⚠️ ' + e.message; });
        };
    }
    function zoom(code, src, name) {
        const o = document.createElement('div'); o.className = 'al-lb';
        const big = src.replace(/=s\d+(-[a-z0-9-]+)?$/i, '=s1200');
        o.innerHTML = '<button type="button" class="al-lb-x" aria-label="Cerrar">✕</button><img src="' + esc(src) + '" alt=""><div class="al-lb-cap"><b>' + esc(code) + '</b> · ' + esc(name) + '</div>';
        const img = o.querySelector('img'); const hi = new Image(); hi.onload = () => { img.src = big; }; hi.src = big;
        const close = () => { o.remove(); document.removeEventListener('keydown', key); };
        const key = (ev) => { if (ev.key === 'Escape') close(); };
        o.addEventListener('click', close); document.addEventListener('keydown', key); document.body.appendChild(o);
    }
    function unlockLine(l) {
        // Campo de contraseña oculto (no se ve la clave); el servidor deja escrito quién autorizó.
        const o = document.createElement('div'); o.className = 'al-lb'; o.setAttribute('role', 'dialog');
        o.innerHTML = '<form style="background:var(--color-surface,#fff);color:var(--color-text,#20252d);padding:1.2rem;border-radius:10px;max-width:340px;width:90%;display:grid;gap:.6rem"><b>Producto ya alistado</b><small>Para cambiarlo, un usuario de Facturación o Administración debe escribir su contraseña. Queda registrado quién autorizó.</small><input type="password" autocomplete="off" placeholder="Contraseña" required style="padding:.6rem;border-radius:8px;border:1px solid var(--color-border,#ccc)"><div style="display:flex;gap:.5rem;justify-content:flex-end"><button type="button" class="v2-act">Cancelar</button><button class="v2-btn">Autorizar</button></div></form>';
        const f = o.querySelector('form'), inp = o.querySelector('input');
        const close = () => o.remove();
        o.addEventListener('click', (ev) => { if (ev.target === o) close(); }); o.querySelector('button[type=button]').onclick = close;
        f.onsubmit = (ev) => {
            ev.preventDefault(); const pw = inp.value; if (!pw) return; close(); l.checked = false;
            save(false, { password: pw }).then(() => { msg.textContent = 'Autorizado: ya puedes editar ' + l.code + '.'; draw(); })
                .catch((e) => { l.checked = true; msg.textContent = '⚠️ ' + e.message; draw(); });
        };
        document.body.appendChild(o); inp.focus();
    }
    list.addEventListener('click', (e) => {
        const z = e.target.closest('.al-zoom'); if (z) { zoom(z.dataset.code, z.src, z.dataset.name); return; }
        const b = e.target.closest('button[data-a]'); if (!b || ro) return;
        const l = lines.find((x) => x.id === +b.dataset.i);
        if (b.dataset.a === 'u') { unlockLine(l); return; }
        if (b.dataset.a === 'sw') { swapId = swapId === l.id ? 0 : l.id; draw(); return; }
        if (b.dataset.a === 'undo' && !l.checked && l.base) { Object.assign(l, { code: l.base.code, name: l.base.name, price: l.base.price }); draw(); later(); return; }
        if (l.checked) return;
        l.qty = Math.max(0, l.qty + (b.dataset.a === 'p' ? 1 : -1)); draw(); later();
    });
    list.addEventListener('change', (e) => {
        const t = e.target; if (ro) return;
        const l = lines.find((x) => x.id === +t.dataset.i); if (!l) return;
        if (t.dataset.a === 'c') l.checked = t.checked; else if (t.dataset.f === 'note') l.note = t.value;
        draw(); later();
    });
    // Al abrir: recuperar avance que no alcanzó a subir (o la última copia, si la página salió de la copia del celular)
    if (!ro && d.status !== 'listo') {
        const sn = read(SNAP), pend = read(PEND);
        const stale = sn && sn.ts > (+d.ts || 0) && sn.md5 !== baseMd5; // la página es más vieja que lo último que se guardó
        const use = (x) => { lines.splice(0, lines.length, ...x.lines); Object.assign(covers, x.covers || {}); if (x.who) who = x.who; };
        if (stale) { use(sn); baseMd5 = sn.md5; }
        if (pend && Array.isArray(pend.lines) && pend.lines.length) {
            if ((pend.base || '') === baseMd5) { use(pend); dirty = true; kept = true; timer = setTimeout(autosave, 500); }
            else { // otro celular avanzó el pedido mientras tanto: gana el servidor y esta copia queda aparte
                store('kinoV2Lost:' + d.id, pend); store(PEND, null);
                lostNote = '⚠️ Otra persona avanzó este pedido mientras no tenías señal. Se muestra lo que tiene el sistema; tu avance anterior quedó guardado aparte en este celular.';
            }
        }
        if (!navigator.onLine) offline = true;
        drawNet();
    } else store(PEND, null);
    draw();
    // Copia en el celular de la página, los archivos y las fotos de este pedido, para poder abrirlo sin señal
    if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw-pedidos.js', { scope: '/pedidos/' }).catch(() => {});
    if (!ro && 'caches' in window && navigator.onLine) setTimeout(async () => {
        try {
            const c = await caches.open('kino-pedidos-v1');
            const page = location.origin + location.pathname;
            const r = await fetch(page, { credentials: 'same-origin' }); if (r.ok && !r.redirected) await c.put(page, r);
            const urls = Array.from(document.querySelectorAll('link[rel=stylesheet][href], script[src]')).map((e) => e.href || e.src).filter((u) => u.startsWith(location.origin + '/assets/'));
            for (const u of new Set(urls)) { try { if (!(await c.match(u))) { const x = await fetch(u); if (x.ok) await c.put(u, x); } } catch (e) { /* ese archivo no */ } }
            for (const u of new Set(Object.values(covers))) {
                try { if (!(await c.match(u))) { const x = await fetch(u, { mode: 'no-cors' }); if (x.ok || x.type === 'opaque') await c.put(u, x); } } catch (e) { /* esa foto no */ }
            }
        } catch (e) { /* sin copia local */ }
    }, 1500);
})();
