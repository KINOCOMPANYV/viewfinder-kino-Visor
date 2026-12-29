<?php
/** /mi-clave: cada empleado cambia su propia clave (pide la actual). Cierra sus otros equipos. */
require_once __DIR__ . '/../services/Users.php';
$me = staffUser();
$error = '';
$done = false;
if ($method === 'POST') {
    $str = fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    try {
        $db = getDB();
        $s = $db->prepare('SELECT password_hash FROM users WHERE id = ?');
        $s->execute([$me['id']]);
        if (!verifyCsrf()) throw new InvalidArgumentException('La página venció. Intenta de nuevo.');
        if (loginFails('login_v') >= LOGIN_MAX_FAILS) throw new InvalidArgumentException('Demasiados intentos fallidos. Espera 15 minutos.');
        if (!password_verify($str('actual'), (string) $s->fetchColumn())) {
            loginFails('login_v', 'fail');
            throw new InvalidArgumentException('La clave actual no es correcta.');
        }
        if ($str('nueva') !== $str('otra')) throw new InvalidArgumentException('Las dos claves nuevas no son iguales.');
        if ($str('nueva') === $str('actual')) throw new InvalidArgumentException('La clave nueva es igual a la actual.');
        Users::update($db, $me['id'], null, $str('nueva'));
        $s = $db->prepare('SELECT auth_version FROM users WHERE id = ?');
        $s->execute([$me['id']]);
        $version = (int) $s->fetchColumn();
        startStaffSession($me['id'], $version, true);
        if (!empty($_COOKIE['kino_user'])) rememberCookie(...Users::remember($db, $me['id'], $version)); // este equipo sigue recordado
        $done = true;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="es" data-default-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mi clave · Sistema Kino V1</title>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
</head>
<?php $adminNav = 'clave'; include __DIR__ . '/../../templates/admin/partials/header.php'; ?>
<main class="container" style="max-width:460px;">
    <h1 class="v2-h">Cambiar mi clave</h1>
    <?php if ($done): ?>
        <p role="status">✅ Listo, tu clave quedó cambiada. En tus otros equipos tienes que entrar de nuevo.</p>
        <p style="margin-top:1rem;"><a class="btn btn-primary" href="/hoy">Volver a Hoy</a></p>
    <?php else: ?>
        <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <form method="post" action="/mi-clave">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <div class="form-group"><label for="actual">Clave actual</label><input class="form-input" type="password" id="actual" name="actual" required autocomplete="current-password"></div>
            <div class="form-group"><label for="nueva">Clave nueva (mínimo 8)</label><input class="form-input" type="password" id="nueva" name="nueva" minlength="8" required autocomplete="new-password"></div>
            <div class="form-group"><label for="otra">Repite la clave nueva</label><input class="form-input" type="password" id="otra" name="otra" minlength="8" required autocomplete="new-password"></div>
            <button class="btn btn-primary btn-block">Guardar</button>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
