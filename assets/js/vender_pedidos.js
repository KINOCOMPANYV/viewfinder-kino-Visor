/*
 * /vender con pedidos reales (plan unificado, fase 3): clientes, confirmar, pedidos y despachos contra /api/pedidos.
 * vender.js lo usa a través de window.KyReal; con la fase apagada este archivo no se carga y todo sigue en demostración.
 */
window.KyReal = (function () {
    const $ = (id) => document.getElementById(id);
    const b = document.body.dataset;
    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = (n) => '$' + Math.round(n).toLocaleString('es-CO');
    const uuid = () => (window.crypto && crypto.randomUUID ? crypto.randomUUID() : 'v' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12));
    const keys = { cart: 'kinoCarrito_' + b.user, head: 'kinoCabeza_' + b.user }; // nunca se importan los datos de demostración
    async function call(body, query) {
        let r;
        try {
            r = await fetch('/api/pedidos' + (query ? '?' + new URLSearchParams(query) : ''), {
                method: body ? 'POST' : 'GET', credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': b.csrf },
                body: body ? JSON.stringify(body) : undefined,
            });
        } catch (e) { throw new Error('Sin conexión. Vuelve a intentar: no se duplica.'); }
        if (r.status === 401) location.href = '/entrar';
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.error || 'No se pudo (' + r.status + ').');
        return j;
    }
    const stateName = { borrador: 'Borrador', 'por alistar': 'Por alistar', 'en alistamiento': 'En alistamiento', alistado: 'Alistado', facturado: 'Facturado',
        'despacho parcial': 'Despacho parcial', despachado: 'Despachado', cancelado: 'Cancelado' };
    const summaryText = (o) => ['Pedido ' + o.number + ' · ' + o.client].concat(o.lines.map((l) => l.qty + ' × ' + l.sku + ' ' + money(l.qty * l.price)),
        o.disc ? ['Descuento ' + o.disc + ' %'] : [], o.delivery ? ['Envío ' + money(o.delivery)] : [],
        ['Total ' + money(o.total), 'Anticipo ' + money(o.deposit), (o.balance < 0 ? 'Saldo a favor ' : 'Saldo ') + money(Math.abs(o.balance))]).join('\n');

    // ── Carrito ──
    let customers = [], opId = null, opFor = '';
    const label = (c) => c.name + (c.phone ? ' · ' + c.phone : '');
    function cartInit(head, save) {
        let t = 0;
        const input = $('kyClient');
        const fill = async (q) => {
            try { customers = (await call(null, { a: 'clientes', q })).customers; } catch (e) { return; }
            $('kyClientList').innerHTML = customers.map((c) => '<option value="' + esc(label(c)) + '">').join('');
        };
        input.addEventListener('input', () => {
            const c = customers.find((x) => label(x) === input.value);
            head().customerId = c ? +c.id : 0; save();
            clearTimeout(t);
            if (!c) t = setTimeout(() => fill(input.value.split(' · ')[0]), 250);
        });
        fill('');
    }
    // Revisa disponibilidad y precios en el servidor; confirmar o guardar borrador con un solo op por contenido.
    async function checkout({ head, items, disc, openDlg, dlg, done }) {
        if (!head.customerId) {
            const name = (head.client || '').trim();
            if (!name || !confirm('«' + name + '» no está elegido de la lista. ¿Crear un cliente nuevo con ese nombre?')) { $('kyClient').focus(); return; }
            try { head.customerId = +(await call({ a: 'cliente', name })).customer.id; } catch (e) { alert(e.message); return; }
        }
        const list = items.map((i) => ({ code: i.sku, qty: i.qty }));
        let rows;
        try { rows = (await call({ a: 'revisar', items: list, id: head.editId || 0 })).rows; } catch (e) { alert(e.message); return; }
        const word = (r) => r.status === 'faltante' ? 'Solo hay ' + r.available : r.status === 'agotado' ? 'Agotado' : r.status === 'revisar' ? 'Sin stock confirmado'
            : r.status === 'no existe' ? 'No está en el catálogo' : !r.price ? 'Sin precio' : '';
        const bad = rows.filter(word);
        const sub = rows.reduce((s, r) => s + r.qty * r.price, 0);
        let who = customers.find((c) => +c.id === +head.customerId); // aviso de cartera: no bloquea
        if (!who) { try { who = (await call(null, { a: 'clientes', q: String(head.client || '').split(' · ')[0] })).customers.find((c) => +c.id === +head.customerId); } catch (e) { /* sin aviso */ } }
        const debt = who && who.balance > 0 ? '<p class="ky-warn">Este cliente debe ' + money(who.balance) + (who.days ? ' (hace ' + who.days + (who.days === 1 ? ' día)' : ' días)') : '') + '.</p>' : '';
        openDlg('<h2>Resumen del pedido</h2><p><b>' + esc(head.client) + '</b></p>' + debt + '<ul class="ky-summary">' +
            rows.map((r) => '<li><span>' + r.qty + ' × ' + esc(r.code) + (word(r) ? ' <b class="ky-out">' + word(r) + '</b>' : '') + '</span><span>' + money(r.qty * r.price) + '</span></li>').join('') +
            '</ul><p>Subtotal ' + money(sub) + (disc ? ' · Descuento ' + disc + ' %' : '') + '</p><form class="ky-move" id="kyPay">' +
            '<label>Envío<input name="delivery" inputmode="numeric" value="' + (head.delivery || '') + '" placeholder="0"></label>' +
            '<label>Anticipo<input name="deposit" inputmode="numeric" value="' + (head.deposit || '') + '" placeholder="0"></label></form>' +
            '<p class="ky-big" id="kyFinal"></p><p class="ky-warn" id="kyErr" role="alert">' + (bad.length ? 'Corrige las líneas marcadas o guárdalo como borrador (no reserva).' : '') + '</p>' +
            (head.editState === 'confirmado' ? '' : '<button type="button" class="ky-btn2" data-save="0">Guardar borrador</button> ') +
            '<button type="button" class="ky-btn" data-save="1"' + (bad.length ? ' disabled' : '') + '>' + (head.editState === 'confirmado' ? 'Guardar cambios' : 'Confirmar y reservar') + '</button>');
        const f = $('kyPay');
        const num = (n) => +String(f[n].value).replace(/\D/g, '') || 0;
        const paint = () => {
            const total = Math.round(sub * (1 - disc / 100)) + num('delivery');
            $('kyFinal').textContent = 'Total ' + money(total) + ' · Saldo ' + money(total - num('deposit'));
        };
        f.addEventListener('input', () => { head.delivery = num('delivery') || ''; head.deposit = num('deposit') || ''; paint(); });
        paint();
        dlg.querySelectorAll('[data-save]').forEach((btn) => btn.addEventListener('click', async () => {
            const body = { a: 'guardar', id: head.editId || 0, version: head.version || 0, confirm: btn.dataset.save === '1', customer_id: head.customerId,
                items: list, disc, delivery: num('delivery'), deposit: num('deposit'), note: (head.note || '').trim() };
            const sig = JSON.stringify(body);
            if (sig !== opFor) { opFor = sig; opId = uuid(); } // reintentar lo mismo no crea otro pedido
            body.op = opId;
            dlg.querySelectorAll('[data-save]').forEach((x) => { x.disabled = true; });
            try {
                const o = (await call(body)).order;
                done();
                location.href = '/vender?v=pedidos&ok=' + o.id;
            } catch (e) {
                $('kyErr').textContent = e.message;
                dlg.querySelectorAll('[data-save]').forEach((x) => { x.disabled = x.dataset.save === '1' && bad.length > 0; });
            }
        }));
    }

    // ── Pedidos ──
    function loadCart(o, edit) {
        const items = o.lines.map((l) => ({ sku: l.sku, qty: l.qty, name: l.name, price: l.price, cover: '' }));
        const head = { client: o.client + (o.phone ? ' · ' + o.phone : ''), customerId: o.customer_id, disc: o.disc || '', note: o.note };
        if (edit) Object.assign(head, { editing: o.number, editId: o.id, editState: o.stage, version: o.version, delivery: o.delivery || '', deposit: o.deposit || '' });
        const current = JSON.parse(localStorage.getItem(keys.cart) || '[]');
        if (current.length && !confirm('El carrito actual se reemplaza. ¿Continuar?')) return;
        localStorage.setItem(keys.cart, JSON.stringify(items));
        localStorage.setItem(keys.head, JSON.stringify(head));
        location.href = '/vender';
    }
    async function pedidos(openDlg, dlg) {
        const box = $('kyOrders');
        box.previousElementSibling.textContent = 'Pedidos del equipo. Confirmar reserva unidades y lo manda a bodega; el stock de la Hoja master no cambia.';
        const ok = +new URLSearchParams(location.search).get('ok');
        const cliente = +new URLSearchParams(location.search).get('cliente') || 0;
        let list;
        try { list = (await call(null, { a: 'pedidos', cliente })).orders; } catch (e) { box.textContent = e.message; return; }
        const saved = list.find((o) => o.id === ok);
        // Siguiente paso de cada pedido, solo si a esta persona le toca. El servidor vuelve a comprobar cada permiso.
        const next = (o) => {
            const wh = o.warehouse ? '/pedido-bodega?id=' + o.warehouse : '';
            if (o.state === 'borrador') return b.edit && o.manage ? { text: 'Confirmar', act: 'editar' } : null;
            if ((o.state === 'por alistar' || o.state === 'en alistamiento') && b.edit && wh) return { text: o.state === 'por alistar' ? 'Alistar' : 'Seguir alistando', href: wh };
            if (o.state === 'alistado') return b.invoice && wh ? { text: 'Facturar', href: wh } : null;
            if (o.state === 'facturado' || o.state === 'despacho parcial') {
                if (b.edit && o.manage && o.invoiced > o.shipped) return { text: 'Despachar', act: 'despachar' };
                if (b.invoice && o.reserved) return { text: 'Ver pendientes', act: 'ver' };
            }
            return null;
        };
        const card = (o) => {
            const n = next(o);
            const step = !n ? '' : n.href ? '<a class="ky-btn" href="' + n.href + '">' + n.text + '</a>' : '<button type="button" class="ky-btn" data-next="' + n.act + '">' + n.text + '</button>';
            return '<article class="ky-card ky-order" data-id="' + o.id + '"><div><b>' + esc(o.number) + ' · ' + esc(o.client) + '</b><small>' + esc(o.date.slice(0, 10)) + ' · ' + esc(o.seller) +
                ' · ' + o.items_count + (o.items_count === 1 ? ' referencia' : ' referencias') + '</small><small><b>' + esc(stateName[o.state] || o.state) + '</b>' +
                (o.pending && o.invoiced ? ' · ' + o.pending + (o.pending === 1 ? ' pendiente' : ' pendientes') : '') + (o.expired ? ' · <b class="ky-out">Reserva vencida</b>' : '') + '</small></div><b>' + money(o.total) +
                '</b><span class="ky-order-acts">' + step + '<button type="button" class="ky-btn2" data-open>Abrir</button></span></article>';
        };
        let tab = '', term = '';
        const tabs = () => [['', 'Todos', list.length], ['mio', 'Me toca a mí', list.filter(next).length]]
            .concat(Object.keys(stateName).map((k) => [k, stateName[k], list.filter((o) => o.state === k).length]).filter((t) => t[2]));
        box.innerHTML = (saved ? '<p class="ky-note" role="status">✓ Pedido ' + esc(saved.number) + ' guardado.</p>' : '') + (list.length
            ? '<label class="ky-search"><input type="search" id="kyOq" placeholder="Buscar por número, cliente o vendedor" aria-label="Buscar pedido"></label>' +
              '<div class="ky-states" role="group" aria-label="Etapa">' + tabs().map(([k, t, n]) => '<button type="button" class="ky-state' + (k === '' ? ' on' : '') + '" data-tab="' + k + '" aria-pressed="' + (k === '') + '">' + t + ' <b>' + n + '</b></button>').join('') +
              '</div><div id="kyOl"></div>'
            : '<p class="ky-help">Todavía no hay pedidos.</p>');
        const plain = (s) => String(s).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
        const paint = () => {
            const rows = list.filter((o) => (tab === '' || (tab === 'mio' ? next(o) : o.state === tab)) && plain(o.number + ' ' + o.client + ' ' + o.seller).includes(plain(term)));
            $('kyOl').innerHTML = rows.length ? rows.map(card).join('') : '<p class="ky-help">Ningún pedido con ese filtro.</p>';
        };
        if (list.length) {
            paint();
            $('kyOq').addEventListener('input', (e) => { term = e.target.value.trim(); paint(); });
        }
        const show = async (id, msg, act) => {
            let o;
            try { o = (await call(null, { a: 'pedido', id })).order; } catch (e) { alert(e.message); return; }
            const bodega = o.warehouse && o.stage === 'confirmado' ? '<a class="ky-btn2" href="/pedido-bodega?id=' + o.warehouse + '">Abrir en bodega</a>' : '';
            const canSend = o.delivery_lines.filter((l) => l.invoiced > l.shipped);
            const btn = (k, t) => '<button type="button" class="ky-btn2" data-act="' + k + '">' + t + '</button>';
            const actions = [
                o.editable ? btn('editar', 'Editar') : '', b.edit ? btn('repetir', 'Repetir') : '', btn('copiar', 'Copiar resumen'), bodega,
                o.stage !== 'borrador' ? '<a class="ky-btn2" href="/pedido-recibo?id=' + o.id + '" target="_blank" rel="noopener">Recibo</a>' : '',
                b.edit && o.manage && canSend.length ? btn('despachar', 'Despachar') : '',
                o.invoiced && o.reserved ? (b.invoice ? btn('facturar_pendientes', 'Facturar pendientes') : '') + (b.cancel && o.manage ? btn('liberar_pendientes', 'Anular pendientes') : '') : '',
                b.admin && o.invoiced ? btn('conciliar', 'Conciliar con SYS') : '',
                b.admin && o.reconciled ? btn('deshacer_conciliacion', 'Deshacer conciliación') : '',
                b.cancel && o.manage && o.stage !== 'cancelado' && !o.invoiced ? btn('cancelar', 'Cancelar pedido') : '',
            ].join(' ');
            openDlg('<h2>' + esc(o.number) + ' · ' + esc(o.client) + '</h2><p class="ky-help">' + esc(stateName[o.state] || o.state) + ' · ' + esc(o.seller) +
                (o.expires ? ' · reserva propuesta hasta ' + esc(o.expires.slice(0, 16)) : '') + '</p>' + (msg ? '<p class="ky-note" role="status">' + esc(msg) + '</p>' : '') +
                '<ul class="ky-summary">' + o.lines.map((l) => '<li><span>' + l.qty + ' × ' + esc(l.sku) + '</span><span>' + money(l.qty * l.price) + '</span></li>').join('') + '</ul>' +
                (o.invoiced ? '<p class="ky-help">' + o.delivery_lines.map((l) => esc(l.sku) + ': facturadas ' + l.invoiced + ', despachadas ' + l.shipped + (l.reserved ? ', pendientes de facturar ' + l.reserved : '')).join('<br>') + '</p>' : '') +
                '<p>' + (o.disc ? 'Descuento ' + o.disc + ' % · ' : '') + 'Envío ' + money(o.delivery) + ' · Anticipo ' + money(o.deposit) + '</p><p class="ky-big">Total ' + money(o.total) + (o.balance < 0 ? ' · Saldo a favor ' : ' · Saldo ') + money(Math.abs(o.balance)) + '</p>' +
                (o.note ? '<p>' + esc(o.note) + '</p>' : '') + '<div class="ky-actions">' + actions + '</div><div id="kyAct"></div>' +
                '<details><summary>Historial</summary><ul class="ky-summary">' + o.history.map((h) => '<li><span>' + esc(h.created_at.slice(0, 16)) + ' · ' + esc(h.action) + (h.note ? ' (' + esc(h.note) + ')' : '') + '</span><span>' + esc(h.user_name) + '</span></li>').join('') + '</ul></details>');
            const op = uuid(); // un op por vista: doble toque = una sola operación
            const post = async (body, done) => {
                try { await call(Object.assign({ id: o.id, op }, body)); dlg.close(); await show(o.id, done); } catch (e) { alert(e.message); }
            };
            dlg.querySelectorAll('[data-act]').forEach((el) => el.addEventListener('click', () => {
                const k = el.dataset.act;
                if (k === 'editar') return loadCart(o, true);
                if (k === 'repetir') return loadCart(o, false);
                if (k === 'copiar') return navigator.clipboard.writeText(summaryText(o)).then(() => { el.textContent = 'Copiado ✓'; }, () => alert(summaryText(o)));
                if (k === 'cancelar') { const reason = prompt('Motivo de la cancelación:'); return reason ? post({ a: 'cancelar', reason }, 'Pedido cancelado.') : null; }
                if (k === 'deshacer_conciliacion') { const reason = prompt('Motivo para deshacer la conciliación:'); return reason ? post({ a: k, reason }, 'Conciliación deshecha.') : null; }
                if (k === 'despachar') {
                    $('kyAct').innerHTML = '<form class="ky-move" id="kySend">' + canSend.map((l) => '<label>' + esc(l.sku) + ' (máx. ' + (l.invoiced - l.shipped) + ')<input inputmode="numeric" data-sku="' + esc(l.sku) + '" value="' + (l.invoiced - l.shipped) + '"></label>').join('') +
                        '<label>Guía o quién recibe<input name="guide" maxlength="100" required></label><label>Transportadora<input name="carrier" maxlength="100"></label><button class="ky-btn">Registrar despacho</button></form>';
                    $('kySend').addEventListener('submit', (ev) => {
                        ev.preventDefault();
                        const items = [...ev.target.querySelectorAll('[data-sku]')].map((i) => ({ code: i.dataset.sku, qty: parseInt(i.value, 10) || 0 })).filter((i) => i.qty > 0);
                        post({ a: 'despachar', items, guide: ev.target.guide.value, carrier: ev.target.carrier.value }, 'Despacho registrado.');
                    });
                    return null;
                }
                const ask = { facturar_pendientes: '¿Marcar como facturadas las unidades pendientes?', liberar_pendientes: '¿Anular las unidades pendientes y liberar su reserva?', conciliar: '¿Confirmas que el último SYS cargado ya refleja esta factura?' }[k];
                return confirm(ask) ? post({ a: k }, 'Hecho.') : null;
            }));
            const first = act && dlg.querySelector('[data-act="' + act + '"]');
            if (first) first.click();
        };
        box.addEventListener('click', (e) => {
            const chip = e.target.closest('[data-tab]');
            if (chip) {
                tab = chip.dataset.tab;
                box.querySelectorAll('[data-tab]').forEach((c) => { c.classList.toggle('on', c === chip); c.setAttribute('aria-pressed', c === chip); });
                paint();
                return;
            }
            const x = e.target.closest('[data-open], [data-next]');
            if (x) show(+x.closest('[data-id]').dataset.id, '', x.dataset.next);
        });
        const abrir = +new URLSearchParams(location.search).get('abrir') || 0;
        if (abrir) show(abrir);
    }

    // ── Clientes ──
    async function clientes(openDlg, dlg) {
        const form = $('kyNewClient'), box = $('kyClients');
        form.insertAdjacentHTML('beforebegin', '<label class="ky-search"><input type="search" id="kyCq" placeholder="Buscar por nombre o teléfono" aria-label="Buscar cliente"></label>');
        let list = [];
        const load = async () => {
            try { list = (await call(null, { a: 'clientes', q: $('kyCq').value })).customers; } catch (e) { box.textContent = e.message; return; }
            box.innerHTML = list.length ? list.map((c) => '<article class="ky-card" data-id="' + c.id + '"><div><b>' + esc(c.name) + '</b><small>' + esc([c.phone, c.city, c.address].filter(Boolean).join(' · ')) + '</small></div>' +
                '<a class="ky-link" href="/vender?v=pedidos&amp;cliente=' + c.id + '">Sus pedidos</a><button type="button" class="ky-btn2" data-last>Repetir último</button><button type="button" class="ky-btn2" data-edit>Editar</button></article>').join('') : '<p class="ky-help">No hay clientes con esa búsqueda.</p>';
        };
        let t = 0;
        $('kyCq').addEventListener('input', () => { clearTimeout(t); t = setTimeout(load, 300); });
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            try { await call({ a: 'cliente', name: $('kyNcName').value, phone: $('kyNcPhone').value }); } catch (err) { alert(err.message); return; }
            form.reset(); load();
        });
        box.addEventListener('click', async (e) => {
            const card = e.target.closest('[data-id]');
            if (!card) return;
            const c = list.find((x) => +x.id === +card.dataset.id);
            if (e.target.closest('[data-last]')) {
                try {
                    const last = (await call(null, { a: 'pedidos', cliente: c.id })).orders.find((o) => o.stage === 'confirmado');
                    if (!last) { alert('Ese cliente no tiene pedidos confirmados.'); return; }
                    loadCart((await call(null, { a: 'pedido', id: last.id })).order, false);
                } catch (err) { alert(err.message); }
            } else if (e.target.closest('[data-edit]')) {
                const f = (k, t2) => '<label>' + t2 + '<input name="' + k + '" value="' + esc(c[k]) + '"></label>';
                openDlg('<h2>Editar cliente</h2><form class="ky-move" id="kyEdit">' + f('name', 'Nombre') + f('phone', 'Teléfono') + f('doc_id', 'Documento') + f('city', 'Ciudad') + f('address', 'Dirección') + f('note', 'Nota') + '<button class="ky-btn">Guardar</button></form>');
                $('kyEdit').addEventListener('submit', async (ev) => {
                    ev.preventDefault();
                    try { await call(Object.assign({ a: 'cliente', id: c.id }, Object.fromEntries(new FormData(ev.target)))); dlg.close(); load(); } catch (err) { alert(err.message); }
                });
            }
        });
        load();
    }

    return { keys, cartInit, checkout, pedidos, clientes };
})();
