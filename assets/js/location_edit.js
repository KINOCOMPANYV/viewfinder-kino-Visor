// 📍 Ubicación editable (tarjetas, ficha, Admin → Productos, Pedidos bodega): guarda en la Hoja master vía /pedidos-alistar/api/ubicacion.
(function () {
    const URL = '/pedidos-alistar/api/ubicacion';
    let tok = document.currentScript ? (document.currentScript.dataset.csrf || '') : '';
    const toast = (m, t) => (window.showToast ? showToast(m, t) : (t === 'error' ? alert(m) : null));
    async function post(code, val, csrf) {
        const r = await fetch(URL, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
            body: JSON.stringify({ code: code, ubicacion: val }),
        });
        return { r: r, j: await r.json().catch(() => ({})) };
    }
    // Guarda y devuelve la ubicación final. Si el token de la página venció (403), pide uno fresco y reintenta una vez.
    async function save(code, val, csrf) {
        let t = tok || csrf || window.CS_CSRF || '';
        let x = await post(code, val, t);
        if (x.r.status === 403) {
            const g = await fetch(URL + '?token=1', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then((r) => r.json()).catch(() => ({}));
            if (g.csrf) { tok = g.csrf; window.CS_CSRF = g.csrf; x = await post(code, val, g.csrf); }
        }
        if (!x.r.ok || !x.j.ok) throw new Error(x.j.error || 'No se pudo guardar la ubicación');
        return x.j.ubicacion;
    }
    window.kinoSaveLoc = save;
    // Casilla con lápiz: al editar pierde el verde; al guardar queda en verde.
    window.kinoLocMark = function (inp, ok) { inp.classList.toggle('loc-ok', !!ok); };
    async function onInput(inp) {
        const val = inp.value.trim();
        if (val === inp.dataset.old) { inp.value = val; return; }
        inp.disabled = true;
        try {
            inp.value = inp.dataset.old = await save(inp.dataset.code, val, '');
            inp.classList.add('loc-ok');
            toast('📍 Ubicación guardada en la Hoja master');
        } catch (e) {
            inp.value = inp.dataset.old;
            toast(e.message || 'Error de conexión', 'error');
        } finally { inp.disabled = false; }
    }
    const isLoc = (el) => el.classList && el.classList.contains('card-loc-input');
    document.addEventListener('change', (e) => { if (isLoc(e.target)) onInput(e.target); });
    document.addEventListener('input', (e) => { if (isLoc(e.target)) e.target.classList.remove('loc-ok'); });
    document.addEventListener('keydown', (e) => { if (isLoc(e.target) && e.key === 'Enter') { e.preventDefault(); e.target.blur(); } });
})();
