<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Entrar · Sistema Kino V1</title>
    <style>
        body {
            background: var(--color-bg,#161618);
            color: var(--color-text,#f5f5f7)
        }
    </style>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
</head>

<body>
    <div style="min-height:100vh; display:flex; align-items:center; justify-content:center;">
        <div class="container-sm fade-in" style="max-width:400px;">
            <div style="text-align:center; margin-bottom:2rem;">
                <div class="logo" style="justify-content:center; font-size:1.4rem; margin-bottom:0.5rem;">
                    <span class="logo-icon" style="width:48px;height:48px;font-size:1rem;">SK</span>
                    Sistema Kino V1
                </div>
                <p style="color:var(--color-text-muted); font-size:0.9rem;">Entrada para el equipo de Kino.</p>
                <p style="color:var(--color-text-dim); font-size:0.82rem; margin-top:0.35rem;">Para ver el catálogo no necesitas cuenta. Si trabajas con Kino y no tienes usuario, pídelo al administrador.</p>
            </div>

            <?php if (isset($_SESSION['login_error'])): ?>
                <div class="alert alert-error">
                    <?= e($_SESSION['login_error']) ?>
                </div>
                <?php unset($_SESSION['login_error']); ?>
            <?php endif; ?>

            <form method="POST" action="/entrar" id="loginForm" data-remember-user
                style="background:var(--color-surface); border:1px solid var(--color-border); border-radius:var(--radius-lg); padding:2rem;">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <div class="form-group">
                    <label for="username">Usuario</label>
                    <input type="text" id="username" name="username" class="form-input" required autofocus autocomplete="username" autocapitalize="none" spellcheck="false">
                </div>
                <div class="form-group">
                    <label for="password">Contraseña</label>
                    <input type="password" id="password" name="password" class="form-input" required autocomplete="current-password">
                    <label style="display:flex; gap:0.4rem; align-items:center; font-size:0.82rem; color:var(--color-text-muted); margin-top:0.4rem; cursor:pointer;">
                        <input type="checkbox" data-show-pass> Mostrar contraseña
                    </label>
                </div>
                <label style="display:flex; gap:0.5rem; align-items:center; font-size:0.9rem; min-height:40px; cursor:pointer;">
                    <input type="checkbox" name="remember" value="1" checked> Recordarme en este equipo (180 días, se renueva al usarlo)
                </label>
                <button type="submit" class="btn btn-primary btn-block" style="margin-top:0.5rem;">
                    Entrar
                </button>
            </form>

            <p style="text-align:center; margin-top:1.5rem;">
                <a href="/catalogo" style="color:var(--color-text-muted); font-size:0.9rem; display:inline-block; padding:0.5rem;">← Volver al catálogo</a>
            </p>
        </div>
    </div>
    <script src="<?= assetVersion('/assets/js/login_memory.js') ?>" defer></script>
</body>

</html>