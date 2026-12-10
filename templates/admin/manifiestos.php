<?php
/** v2 · Manifiestos: busca en KINO TRACE qué manifiestos/declaraciones cubren unos códigos y arma un PDF único resaltado. */
require_once __DIR__ . '/../../src/services/KinoTrace.php';
$v2 = ['nav' => 'manifiestos', 'title' => 'Manifiestos', 'subtitle' => 'Búsqueda en KINO TRACE'];
$ktOn = KinoTrace::configured();
include __DIR__ . '/partials/v2_start.php';
?>
<section class="mf" style="padding:1.5rem 1.75rem; max-width:1100px;">
    <div class="card" style="padding:1.25rem 1.5rem;">
        <h2 style="font-size:1.15rem; margin:0 0 .35rem;">Buscar manifiestos por código</h2>
        <p class="cell-muted" style="margin:0 0 .9rem;">Pega los códigos (uno por línea; se toma la primera columna, máx. 500). KINO TRACE dice qué documentos los cubren y arma un PDF con solo las hojas necesarias y los códigos resaltados.</p>
        <?php if (!$ktOn): ?>
            <p style="margin:0; padding:.75rem 1rem; border-radius:10px; background:rgba(185,31,49,.08);">⚠️ Falta conectar KINO TRACE: el administrador debe crear una clave en KINO TRACE (🔑 API) y ponerla en Railway como variable <strong>KINO_API_KEY</strong>.</p>
        <?php else: ?>
            <textarea id="mfCodes" rows="7" style="width:100%; font-family:ui-monospace,monospace; padding:.6rem; border-radius:10px;" placeholder="COD-777&#10;ALFA-222"></textarea>
            <div style="display:flex; gap:.5rem; flex-wrap:wrap; margin-top:.75rem; align-items:center;">
                <button type="button" class="btn btn-primary" id="mfSearch">🔎 Buscar documentos</button>
                <button type="button" class="btn" id="mfUnified">📄 PDF único resaltado</button>
                <span id="mfStatus" class="cell-muted"></span>
            </div>
        <?php endif; ?>
    </div>
    <div id="mfResult" style="margin-top:1rem;"></div>
    <div id="mfViewer" style="margin-top:1rem;"></div>
</section>
<?php if ($ktOn): ?>
<script>window.MF_CSRF = <?= json_encode(csrfToken()) ?>;</script>
<script type="module" src="/assets/js/manifiestos.js?v=<?= APP_VERSION ?>"></script>
<?php endif; ?>
<?php include __DIR__ . '/partials/v2_end.php'; ?>
