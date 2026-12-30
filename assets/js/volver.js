// Botón «← Volver» del encabezado (catálogo y admin, celular y computador): regresa a la última página
// navegada dentro de la app, con sus filtros y posición (historial del navegador). Si se llegó desde fuera
// (enlace de WhatsApp, pestaña nueva) va a la página «de arriba». En el inicio solo aparece si hay a dónde volver.
(function () {
    var home = (document.currentScript && document.currentScript.dataset.home) || '/catalogo';
    var bar = document.querySelector('.v2-top, .header .header-inner');
    if (!bar || bar.querySelector('.hdr-back')) return;

    var fromHere = false;
    try {
        var ref = new URL(document.referrer);
        // Nunca regresa a la pantalla de entrada o salida
        fromHere = ref.origin === location.origin && history.length > 1
            && !/^\/(entrar|salir|admin\/login|admin\/logout)$/.test(ref.pathname);
    } catch (err) {}
    if (!fromHere && location.pathname === home) return;

    // Página «de arriba»: el botón «← …» del encabezado o «Volver al catálogo» de la ficha. Nunca un botón
    // del equipo (Pedidos bodega, Extractor): quien llega por un enlace de WhatsApp no debe caer en una clave.
    var up = null;
    bar.querySelectorAll('a.btn[href^="/"]').forEach(function (a) {
        if (!up && /^\s*←/.test(a.textContent || '')) up = a;
    });
    if (!up) up = document.getElementById('btnBackCatalog');

    var back = document.createElement('a');
    back.className = 'hdr-back';
    back.href = up ? up.getAttribute('href') : home;
    back.title = 'Volver';
    back.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg><span>Volver</span>';
    back.addEventListener('click', function (ev) {
        if (fromHere && !ev.ctrlKey && !ev.metaKey && !ev.shiftKey) { ev.preventDefault(); history.back(); }
    });
    bar.insertBefore(back, bar.firstChild);
})();
