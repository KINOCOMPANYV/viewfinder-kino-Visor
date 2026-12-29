<!doctype html>
<html lang="es"<?= adminUiV2() ? ' data-default-theme="light"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Manifiestos · Admin Sistema Kino V1</title>
<script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
<link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
</head>
<?php $adminNav = 'manifiestos'; include __DIR__ . '/partials/header.php'; ?>
<main class="container">
<?php $adminNav = 'manifiestos'; include __DIR__ . '/partials/nav.php'; ?>
<section class="mf" style="padding:1.5rem 1.75rem; max-width:1100px;">
    <div class="card" style="padding:1.25rem 1.5rem;">
        <h2 style="font-size:1.15rem; margin:0 0 .35rem;">Buscar manifiestos por código</h2>
        <p class="cell-muted" style="margin:0 0 .9rem;">Pega los códigos (uno por línea; se toma la primera columna, máx. 500). KINO TRACE dice qué documentos los cubren y arma un PDF con solo las hojas necesarias y los códigos resaltados.</p>
            <textarea id="mfCodes" rows="7" style="width:100%; font-family:ui-monospace,monospace; padding:.6rem; border-radius:10px;" placeholder="COD-777&#10;ALFA-222"></textarea>
            <div style="display:flex; gap:.5rem; flex-wrap:wrap; margin-top:.75rem; align-items:center;">
                <button type="button" class="btn btn-primary" id="mfSearch">🔎 Buscar documentos</button>
                <button type="button" class="btn" id="mfUnified">📄 PDF único resaltado</button>
                <span id="mfStatus" class="cell-muted"></span>
            </div>
    </div>
    <div id="mfResult" style="margin-top:1rem;"></div>
    <div id="mfViewer" style="margin-top:1rem;"></div>
</section>
<script>window.MF_CSRF = <?= json_encode(csrfToken()) ?>;</script>
<script type="module" src="/assets/js/manifiestos.js?v=<?= APP_VERSION ?>"></script>
</main>
</body>
</html>
