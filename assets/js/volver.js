// Botón «← Volver» del encabezado (catálogo y admin, celular y computador): regresa a la última página
// navegada dentro de la app, con sus filtros y posición (historial del navegador). Si se llegó desde fuera
// (enlace de WhatsApp, pestaña nueva) va a la página «de arriba». En el inicio solo aparece si hay a dónde volver.
(function () {
    // ¿Se llegó desde la app? Una búsqueda lo anota en su paso del historial (al recargar cambia el referrer)
    var fromHere = false;
    try {
        var ref = new URL(document.referrer);
        // Nunca regresa a la pantalla de entrada o salida
        fromHere = ref.origin === location.origin && history.length > 1
            && !/^\/(entrar|salir|admin\/login|admin\/logout)$/.test(ref.pathname);
    } catch (err) {}
    if (history.state && typeof history.state.kinoDesde === 'boolean') fromHere = history.state.kinoDesde;

    // Búsquedas sin recargar la página (Vender, Productos, Buscar, Tienda): cada búsqueda o filtro nuevo es un
    // paso del historial, así Volver regresa a la anterior. Lo tecleado seguido cuenta como un solo paso.
    var escribiendo = false;
    addEventListener('focusout', function () { escribiendo = false; });
    addEventListener('popstate', function () { escribiendo = false; });
    window.kinoPaso = function (url, texto) {
        if (url === location.pathname + location.search) return;
        var s = history.state || {};
        if (texto && escribiendo) history.replaceState(s, '', url);
        else {
            history.replaceState(Object.assign({ kinoDesde: fromHere }, s, { y: scrollY }), '');
            history.pushState({ kinoBusq: (s.kinoBusq || 0) + 1 }, '', url);
        }
        escribiendo = !!texto;
        document.dispatchEvent(new Event('kinopaso'));
    };

    // Buscadores que filtran en la pantalla (sin URL): al volver se recupera lo que se había escrito
    var LOCALES = '#woQ, #kyOq, #kyCq, #mediaSearch';
    var clave = function (i) { return 'kinoTexto:' + location.pathname + location.search + '#' + i.id; };
    document.addEventListener('input', function (e) {
        if (e.target.matches && e.target.matches(LOCALES)) try { sessionStorage.setItem(clave(e.target), e.target.value); } catch (err) {}
    });
    var nav = performance.getEntriesByType('navigation')[0];
    if (nav && nav.type === 'back_forward') {
        var puestos = new WeakSet();
        var poner = function () {
            document.querySelectorAll(LOCALES).forEach(function (i) {
                var v = null;
                try { v = sessionStorage.getItem(clave(i)); } catch (err) {}
                if (puestos.has(i)) return;
                puestos.add(i);
                if (v) { i.value = v; i.dispatchEvent(new Event('input', { bubbles: true })); }
            });
        };
        poner();
        var mo = new MutationObserver(poner);
        mo.observe(document.body, { childList: true, subtree: true });
        setTimeout(function () { mo.disconnect(); }, 8000);
    }

    var home = (document.currentScript && document.currentScript.dataset.home) || '/catalogo';
    var bar = document.querySelector('.v2-top, .header .header-inner');
    if (!bar || bar.querySelector('.hdr-back')) return;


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
        var paso = history.state && history.state.kinoBusq;
        if ((fromHere || paso) && !ev.ctrlKey && !ev.metaKey && !ev.shiftKey) { ev.preventDefault(); history.back(); }
    });
    bar.insertBefore(back, bar.firstChild);
    // En el inicio sin historial no se muestra, hasta que haya una búsqueda a la cual volver
    var inicio = location.pathname;
    var mostrar = function () {
        back.hidden = !fromHere && inicio === home && !(history.state && history.state.kinoBusq);
    };
    mostrar();
    addEventListener('popstate', mostrar);
    document.addEventListener('kinopaso', mostrar);
})();
