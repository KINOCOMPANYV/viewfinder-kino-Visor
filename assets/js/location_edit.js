// Edición de 📍 Ubicación directamente en las tarjetas (escribe en la Hoja master vía /pedidos-alistar/api/ubicacion).
(function () {
    const CSRF = document.currentScript ? document.currentScript.dataset.csrf : '';
    const toast = (m, t) => (window.showToast ? showToast(m, t) : (t === 'error' ? alert(m) : null));
    async function save(inp) {
        const val = inp.value.trim();
        if (val === inp.dataset.old) { inp.value = val; return; }
        inp.disabled = true;
        try {
            const r = await fetch('/pedidos-alistar/api/ubicacion', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF, Accept: 'application/json' },
                body: JSON.stringify({ code: inp.dataset.code, ubicacion: val }),
            });
            const j = await r.json().catch(() => ({}));
            if (!r.ok || !j.ok) throw new Error(j.error || 'No se pudo guardar la ubicación');
            inp.value = inp.dataset.old = j.ubicacion;
            toast('📍 Ubicación guardada en la Hoja master');
        } catch (e) {
            inp.value = inp.dataset.old;
            toast(e.message || 'Error de conexión', 'error');
        } finally { inp.disabled = false; }
    }
    document.addEventListener('change', (e) => { if (e.target.classList && e.target.classList.contains('card-loc-input')) save(e.target); });
    document.addEventListener('keydown', (e) => {
        if (e.target.classList && e.target.classList.contains('card-loc-input') && e.key === 'Enter') { e.preventDefault(); e.target.blur(); }
    });
})();
