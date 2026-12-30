<?php
/**
 * POST /entrar (y /admin/login): una sola entrada para todos. Primero la cuenta Admin de las variables de entorno
 * (password_verify, bcrypt); si no, las cuentas de empleados (Admin → Usuarios).
 */
$user = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
$pass = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
$fail = function (string $msg): never {
    $_SESSION['login_error'] = $msg;
    redirect('/entrar');
};

if (!verifyCsrf()) $fail('La página venció. Intenta de nuevo.');

// En producción no se permite entrar con el password por defecto (admin123):
// obliga a configurar ADMIN_PASSWORD o ADMIN_PASSWORD_HASH en las variables de entorno.
if (APP_ENV === 'production' && ADMIN_PASSWORD_IS_DEFAULT) {
    $fail('Login deshabilitado: configura ADMIN_PASSWORD en las variables de entorno del servidor.');
}

// Límite de intentos fallidos (frena a quien prueba contraseñas en masa): ver loginFails().
$isAdminName = $user === ADMIN_USER;
$kind = $isAdminName ? 'login' : 'login_v';
if (loginFails($kind) >= LOGIN_MAX_FAILS) $fail('Demasiados intentos fallidos. Espera 15 minutos y vuelve a intentar.');

require_once __DIR__ . '/../services/Users.php';
$staff = null;
$isAdmin = $isAdminName && adminPasswordMatches($pass);
if (!$isAdminName) $staff = Users::authenticate(getDB(), $user, $pass);
if (!$isAdmin && !$staff) {
    loginFails($kind, 'fail');
    $fail('Usuario o contraseña incorrectos');
}
if ($staff && !(int) $staff['can_mobile'] && !(int) $staff['can_admin'] && !staffDeviceTrusted()) {
    $fail('Tu usuario solo entra en los equipos de la empresa y este no está autorizado. Pide al administrador que lo autorice.');
}
loginFails($kind, 'ok');

// Volver a la página que pidió entrar (solo rutas internas del equipo).
$next = $_SESSION['after_login'] ?? '';
unset($_SESSION['after_login'], $_SESSION['kino_uid'], $_SESSION['kino_av']);
if ($staff) {
    startStaffSession((int) $staff['id'], (int) $staff['auth_version'], true);
    if (!empty($_POST['remember'])) rememberCookie(...Users::remember(getDB(), (int) $staff['id'], (int) $staff['auth_version']));
} else {
    session_regenerate_id(true); // prevenir session fixation
    $_SESSION['admin_logged_in'] = true;
    adminRememberCookie(!empty($_POST['remember']));
}
$ok = is_string($next) && preg_match('#^/(admin|vender|inventario|pedidos-alistar|pedido-bodega)([/?]|$)#', $next)
    && !($staff && preg_match('#^/admin/?$#', $next));
// Sin página pendiente, quien alista o factura llega directo a su área en Pedidos bodega; los demás, a su inicio.
redirect($ok ? $next : ($staff && (userCan('edit') || userCan('invoice')) ? '/pedidos-alistar' : homeUrl()));
