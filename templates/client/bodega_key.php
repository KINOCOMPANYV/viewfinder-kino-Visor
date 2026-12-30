<?php
/** Entrada a Pedidos bodega (requireBodega): usuario y contraseña; la clave común queda como segunda opción. $bodegaNext = a dónde volver. */
$bodegaErr = $_SESSION['bodega_error'] ?? '';
unset($_SESSION['bodega_error']);
$bodegaOn = (string) env('PEDIDOS_CLAVE', '') !== '';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Pedidos bodega · Sistema Kino V1</title>
    <style>body{background:var(--color-bg,#161618);color:var(--color-text,#f5f5f7)}</style>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
    <style>
        .bk { max-width: 360px; margin: 8vh auto 0; padding: 1.6rem; border-radius: 16px; border: 1px solid #444; background: var(--color-surface,#1c1c1e); }
        .bk h1 { font-size: 1.3rem; margin: 0 0 .6rem; }
        .bk p { color: var(--color-text-muted,#c8c8d0); font-size: .92rem; }
        .bk input:not([type=checkbox]) { width: 100%; min-height: 46px; margin: .4rem 0 .8rem; padding: 0 .8rem; border-radius: 10px; border: 1px solid #555; background: transparent; color: inherit; font-size: 1.05rem; box-sizing: border-box; }
        .bk button { width: 100%; min-height: 46px; border: 0; border-radius: 99px; background: var(--color-primary-bg); color: var(--color-on-primary); font-weight: 800; font-size: 1rem; cursor: pointer; }
        .bk .err { color: #ff7b72; font-weight: 700; }
        .bk .rem { display: flex; gap: .5rem; align-items: center; min-height: 40px; margin-bottom: .6rem; font-size: .9rem; }
        .bk details { margin-top: 1.2rem; border-top: 1px solid #444; }
        .bk summary { min-height: 44px; display: flex; align-items: center; cursor: pointer; color: var(--color-text-muted,#c8c8d0); }
        .bk { margin-bottom: 2rem; }
    </style>
</head>
<body>
<main class="container">
    <div class="bk">
        <h1>📋 Pedidos bodega</h1>
        <?php if (currentUser()): ?><p class="err">Tu usuario no tiene permiso para Pedidos bodega. Pídelo al administrador.</p><?php endif; ?>
        <form method="post" action="/entrar" data-remember-user>
            <p>Solo para el equipo de Kino. Entra con tu usuario; este equipo lo recuerda.</p>
            <input type="text" name="username" placeholder="Usuario" aria-label="Usuario" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus>
            <input type="password" name="password" placeholder="Contraseña" aria-label="Contraseña" autocomplete="current-password" required>
            <label class="rem"><input type="checkbox" data-show-pass> Mostrar contraseña</label>
            <label class="rem"><input type="checkbox" name="remember" value="1" checked> Recordarme en este equipo (180 días, se renueva al usarlo)</label>
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <button type="submit">Entrar</button>
        </form>
        <?php if ($bodegaOn): ?>
            <details<?= $bodegaErr !== '' ? ' open' : '' ?>>
                <summary>Usar la clave de bodega</summary>
                <form method="post" action="/pedidos-alistar/entrar">
                    <?php if ($bodegaErr !== ''): ?><p class="err"><?= e($bodegaErr) ?></p><?php endif; ?>
                    <input type="password" name="clave" placeholder="Clave de bodega" aria-label="Clave de bodega" autocomplete="off" required>
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="next" value="<?= e($bodegaNext ?? '/pedidos-alistar') ?>">
                    <button type="submit">Entrar con la clave</button>
                </form>
            </details>
        <?php endif; ?>
        <p style="text-align:center; margin-top:1.5rem;"><a href="/catalogo" style="color:inherit; display:inline-block; padding:0.6rem;">← Volver al catálogo</a></p>
    </div>
</main>
<script src="<?= assetVersion('/assets/js/login_memory.js') ?>" defer></script>
</body>
</html>
