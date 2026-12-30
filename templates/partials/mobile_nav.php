<?php
/**
 * Barra inferior tipo app, solo en el celular (≤ 640 px; estilos al final de style.css, "Etapa 2").
 * Antes de incluirla, la página pone $mnavActive = 'inicio' | 'buscar' | 'carpetas' | 'seleccion' | 'enviar' (o nada).
 * «Selección» lleva el número de fotos marcadas (kinoWaSel de wa_batch.js).
 */
$mnavActive = $mnavActive ?? '';
$mnavItems = [
    'inicio'   => ['/catalogo', 'home', 'Inicio'],
    'buscar'   => ['/buscar', 'search', 'Buscar'],
    'carpetas' => ['/catalogo#carpetas', 'folder', 'Carpetas'],
    'seleccion' => ['/mi-seleccion', 'star', 'Selección'],
    'enviar'   => ['/enviar-catalogo', 'send', 'Enviar'],
];
?>
<nav class="mnav" id="mobileNav" aria-label="Navegación">
    <?php foreach ($mnavItems as $mnavKey => [$mnavHref, $mnavIcon, $mnavLabel]): ?>
        <a href="<?= $mnavHref ?>" class="mnav-item<?= $mnavKey === $mnavActive ? ' active' : '' ?>" data-mnav="<?= $mnavKey ?>"<?= $mnavKey === $mnavActive ? ' aria-current="page"' : '' ?>>
            <span class="mnav-icon" aria-hidden="true"><?= icon($mnavIcon) ?><?php if ($mnavKey === 'seleccion'): ?><span class="mnav-badge" id="mnavSelCount" hidden></span><?php endif; ?></span>
            <span class="mnav-label"><?= $mnavLabel ?></span>
        </a>
    <?php endforeach; ?>
</nav>
<script>
    // Si la página ya tiene lo que se toca, no recarga: Buscar sube y abre el teclado en el buscador,
    // Carpetas baja a la sección del inicio, Inicio en el inicio sube arriba.
    // Botón ← Atrás en el encabezado (solo celular, todas las páginas menos el inicio): vuelve a la pantalla
    // anterior del visor; si se llegó desde fuera (enlace de WhatsApp, pestaña nueva), va a la página "de arriba"
    // (la del botón «← …» que el encabezado esconde en el celular, o el catálogo desde una ficha) o al inicio.
    (function () {
        var inner = document.querySelector('.header .header-inner');
        if (!inner || location.pathname === '/catalogo' || inner.querySelector('.hdr-back')) return;
        // Página «de arriba»: el botón «← …» del encabezado o «Volver al catálogo» de la ficha. Nunca un botón
        // del equipo (Pedidos bodega, Extractor): quien llega por un enlace de WhatsApp no debe caer en una clave.
        var up = null;
        inner.querySelectorAll('a.btn[href^="/"]').forEach(function (a) {
            if (!up && /^\s*←/.test(a.textContent || '')) up = a;
        });
        if (!up) up = document.getElementById('btnBackCatalog');
        var back = document.createElement('a');
        back.className = 'hdr-back';
        back.href = up ? up.getAttribute('href') : '/catalogo';
        back.setAttribute('aria-label', 'Atrás');
        back.title = 'Atrás';
        back.innerHTML = '<span class="hdr-back-arrow" aria-hidden="true"><svg class="ico" viewBox="0 0 24 24" focusable="false"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg></span><span>Atrás</span>';
        back.addEventListener('click', function (ev) {
            var fromHere = false;
            try { fromHere = !!document.referrer && new URL(document.referrer).origin === location.origin; } catch (err) {}
            if (fromHere && history.length > 1) { ev.preventDefault(); history.back(); }
        });
        inner.insertBefore(back, inner.firstChild);
    })();

    // Número de fotos marcadas sobre «Selección» (se actualiza al marcar, y si se marca en otra pestaña)
    (function () {
        var badge = document.getElementById('mnavSelCount');
        if (!badge) return;
        function paint(n) {
            if (typeof n !== 'number') {
                n = 0;
                try {
                    var d = JSON.parse(localStorage.getItem('kinoWaSel') || sessionStorage.getItem('kinoWaSel') || 'null');
                    n = d && Array.isArray(d.items) ? d.items.length : 0;
                } catch (err) {}
            }
            badge.textContent = n > 99 ? '99+' : String(n);
            badge.hidden = !n;
        }
        paint();
        window.addEventListener('kinoselchange', function (e) { paint(typeof e.detail === 'number' ? e.detail : undefined); });
        window.addEventListener('storage', function (e) { if (e.key === 'kinoWaSel') paint(); });
        window.addEventListener('pageshow', function () { paint(); });
    })();

    document.getElementById('mobileNav').addEventListener('click', function (e) {
        var a = e.target.closest('a');
        if (!a) return;
        var key = a.dataset.mnav;
        var input = document.getElementById('searchInput');
        var folders = document.getElementById('carpetas');
        if (key === 'buscar' && input) {
            e.preventDefault();
            window.scrollTo({ top: 0, behavior: 'smooth' });
            input.focus({ preventScroll: true });
        } else if (key === 'carpetas' && folders) {
            e.preventDefault();
            folders.scrollIntoView({ behavior: 'smooth' });
        } else if (key === 'inicio' && location.pathname === '/catalogo') {
            e.preventDefault();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    });
</script>
<script src="<?= assetVersion('/assets/js/first_tip.js') ?>" defer></script>
