// Aviso de la primera vez en el celular: cómo marcar fotos. Se muestra una sola vez por equipo («Entendido»).
(function () {
    var KEY = 'kino_tip_marcar';
    try { if (localStorage.getItem(KEY)) return; } catch (e) { return; }
    if (!window.matchMedia || !window.matchMedia('(max-width: 640px)').matches) return;
    if (!document.querySelector('.search-card-check')) return;
    var tip = document.createElement('div');
    tip.className = 'first-tip';
    tip.setAttribute('role', 'status');
    tip.innerHTML = '<span>Toca el círculo <b>○</b> de una foto para marcarla. Luego envías todas las marcadas por WhatsApp o en un PDF.</span>';
    var ok = document.createElement('button');
    ok.type = 'button';
    ok.textContent = 'Entendido';
    var close = function () { try { localStorage.setItem(KEY, '1'); } catch (e) {} tip.remove(); };
    ok.addEventListener('click', close);
    document.addEventListener('change', function (ev) {
        if (ev.target && ev.target.classList && ev.target.classList.contains('search-card-check')) close();
    });
    tip.appendChild(ok);
    document.body.appendChild(tip);
})();
