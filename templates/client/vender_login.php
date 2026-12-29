<!DOCTYPE html>
<html lang="es" data-default-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Entrar a Vender · Kino Company</title>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
    <link rel="stylesheet" href="/assets/css/vender.css?v=<?= APP_VERSION ?>">
</head>
<body class="ky">
    <form class="ky-login" method="POST" action="/vender/entrar">
        <h1>Entrar a Vender</h1>
        <?php if ($error): ?><p class="ky-warn" role="alert"><?= e($error) ?></p><?php endif; ?>
        <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
        <label>Usuario<input name="username" autocomplete="username" required autofocus></label>
        <label>Contraseña<input type="password" name="password" autocomplete="current-password" required></label>
        <button class="ky-btn">Entrar</button>
        <a class="ky-link" href="/admin/login">Entrar como admin</a>
    </form>
</body>
</html>
