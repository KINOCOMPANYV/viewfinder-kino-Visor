<?php
/** /vender/entrar y /vender/salir: sesión de vendedor (no da acceso al admin). Mismo límite de intentos que el admin. */
if ($uri === '/vender/salir') {
    if ($method === 'POST' && hash_equals($_SESSION['csrf_token'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        unset($_SESSION['kino_uid'], $_SESSION['kino_av']);
        session_regenerate_id(true);
    }
    redirect('/vender/entrar');
}
$error = '';
if ($method === 'POST') {
    $failDir = __DIR__ . '/../../storage/ratelimit';
    if (!is_dir($failDir)) @mkdir($failDir, 0775, true);
    $failFile = $failDir . '/login_v_' . md5(getClientIP()) . '.json';
    $fails = array_values(array_filter(json_decode((string) @file_get_contents($failFile), true) ?: [], fn($t) => is_int($t) && $t > time() - 900));
    if (!hash_equals($_SESSION['csrf_token'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        $error = 'La página venció. Intenta de nuevo.';
    } elseif (count($fails) >= 10) {
        $error = 'Demasiados intentos fallidos. Espera 15 minutos.';
    } else {
        require_once __DIR__ . '/../services/Users.php';
        $u = Users::authenticate(getDB(), (string) ($_POST['username'] ?? ''), (string) ($_POST['password'] ?? ''));
        if ($u) {
            @unlink($failFile);
            session_regenerate_id(true);
            $_SESSION['kino_uid'] = (int) $u['id'];
            $_SESSION['kino_av'] = (int) $u['auth_version'];
            redirect('/vender');
        }
        $fails[] = time();
        @file_put_contents($failFile, json_encode($fails), LOCK_EX);
        $error = 'Usuario o contraseña incorrectos.';
    }
}
include __DIR__ . '/../../templates/client/vender_login.php';
