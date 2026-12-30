<?php
/**
 * Admin → Usuarios (/admin/usuarios): una cuenta por empleado y lo que puede hacer (Users::PERMS). Solo el admin.
 * POST accion=crear | permisos | clave | activo | equipo | quitar_equipo, con csrf_token. No se borran cuentas: se desactivan (su nombre sigue en los registros).
 */
require_once __DIR__ . '/../services/Users.php';

$db = getDB();
$sales = kyteOrdersEnabled(); // ver/cambiar pedidos de otros y el descuento solo valen con los pedidos de Vender encendidos
$salesOnly = ['see', 'others', 'discount'];
$perms = array_filter(Users::PERMS, fn($k) => $sales || !in_array($k, $salesOnly, true), ARRAY_FILTER_USE_KEY);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $str = fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    $id = (int) $str('id');
    $on = array_values(array_filter(array_map(fn($p) => is_string($p) ? $p : '', (array) ($_POST['perm'] ?? []))));
    try {
        if (!verifyCsrf()) throw new InvalidArgumentException('La sesión expiró: recarga la página.');
        $u = null;
        foreach (Users::all($db) as $row) if ((int) $row['id'] === $id) $u = $row;
        $accion = $str('accion');
        if (!in_array($accion, ['crear', 'equipo', 'quitar_equipo'], true) && !$u) throw new InvalidArgumentException('Esa cuenta no existe.');
        $who = $u ? '«' . ($u['name'] ?: $u['username']) . '»' : '';
        if ($accion === 'crear') {
            if (!$sales) $on = array_merge($on, array_intersect(Users::DEFAULT_ON, $salesOnly)); // ocultos: quedan como en KYTE
            $newId = Users::create($db, $str('username'), $str('name'), $str('password'), $on);
            if ($sales && preg_match('/^\d{1,3}$/', $str('max_disc'))) Users::permissions($db, $newId, $on, (int) $str('max_disc'));
            $msg = '✅ Cuenta creada. Ya puede entrar en ' . rtrim((string) (($_SERVER['HTTP_HOST'] ?? '') ?: ''), '/') . '/entrar';
        } elseif ($accion === 'permisos') {
            if (!$sales) foreach ($salesOnly as $k) if ((int) $u[Users::PERMS[$k][0]]) $on[] = $k; // ocultos: se conservan como estaban
            $disc = $str('max_disc');
            Users::permissions($db, $id, $on, !$sales ? null : (preg_match('/^\d{1,3}$/', $disc) ? (int) $disc : -1));
            $msg = "✅ Permisos de $who guardados. Valen desde ya.";
        } elseif ($accion === 'clave') {
            Users::update($db, $id, null, $str('password'));
            $msg = "✅ Clave de $who cambiada. Tiene que entrar de nuevo en todos sus equipos.";
        } elseif ($accion === 'activo') {
            Users::update($db, $id, $str('on') === '1', null);
            $msg = $str('on') === '1' ? "✅ $who puede entrar otra vez." : "✅ $who quedó desactivado: ya no puede entrar.";
        } elseif ($accion === 'equipo') {
            $token = Users::trustDevice($db, $str('label'), userName());
            setcookie(Users::DEVICE_COOKIE, $token, ['expires' => time() + 5 * 365 * 86400, 'path' => '/', 'httponly' => true,
                'secure' => !empty(session_get_cookie_params()['secure']), 'samesite' => 'Lax']);
            $msg = '✅ Este equipo quedó autorizado. Si borran los datos del navegador, hay que autorizarlo otra vez.';
        } elseif ($accion === 'quitar_equipo') {
            Users::untrustDevice($db, $id);
            $msg = '✅ Autorización quitada: quien no tiene «uso en celular personal» ya no puede entrar en ese equipo.';
        } else {
            throw new InvalidArgumentException('Acción desconocida.');
        }
        $_SESSION['users_flash'] = [true, $msg];
    } catch (InvalidArgumentException $e) {
        $_SESSION['users_flash'] = [false, '⚠️ ' . $e->getMessage()];
    }
    redirect('/admin/usuarios');
}

[$ok, $flash] = $_SESSION['users_flash'] ?? [true, ''];
unset($_SESSION['users_flash']);
$users = Users::all($db);
$csrf = '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
$devices = Users::devices($db);
$myDevice = is_string($_COOKIE[Users::DEVICE_COOKIE] ?? null) ? hash('sha256', $_COOKIE[Users::DEVICE_COOKIE]) : '';
$switches = function (array $on, int $disc = -1) use ($perms, $sales): void {
    foreach (Users::GROUPS as $group => $keys):
        $keys = array_values(array_filter($keys, fn($k) => isset($perms[$k])));
        if (!$keys) continue; ?>
        <fieldset class="us-group"><legend><?= e($group) ?></legend>
        <?php foreach ($keys as $k): [, $title, $help] = $perms[$k]; ?>
            <label class="us-sw"><span><b><?= e($title) ?></b><?php if ($help !== ''): ?><small><?= e($help) ?></small><?php endif; ?></span><input type="checkbox" name="perm[]" value="<?= $k ?>"<?= in_array($k, $on, true) ? ' checked' : '' ?><?= in_array($k, Users::KEEP, true) ? ' data-keep' : '' ?>><i aria-hidden="true"></i></label>
            <?php if ($k === 'discount' && $sales): ?><label class="us-disc">Descuento máximo (%)<input name="max_disc" inputmode="numeric" maxlength="3" value="<?= $disc < 0 ? 10 : $disc ?>"></label><?php endif; ?>
        <?php endforeach; ?>
        </fieldset>
    <?php endforeach;
};
?>
<!DOCTYPE html>
<html lang="es"<?= adminUiV2() ? ' data-default-theme="light"' : '' ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Usuarios · Admin Sistema Kino V1</title>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
    <style>
        .us-card { background:var(--color-surface); border:1px solid var(--color-border); border-radius:var(--radius-lg,14px); padding:1.1rem 1.2rem; margin-bottom:1rem; }
        .us-card h2 { font-size:1.05rem; margin:0 0 0.8rem; }
        .us-fields { display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:0.7rem; }
        .us-fields label, .us-disc { display:block; font-size:0.85rem; color:var(--color-text-muted); }
        .us-fields input, .us-line input, .us-disc input { width:100%; min-height:42px; margin-top:0.25rem; padding:0 0.8rem; border-radius:10px; border:1px solid var(--color-border); background:var(--color-bg); color:var(--color-text); font-size:1rem; box-sizing:border-box; }
        .us-disc input { width:90px; display:block; }
        .us-disc { padding:0.4rem 0 0.6rem; }
        .us-chips { display:flex; flex-wrap:wrap; gap:0.5rem; margin:0.9rem 0 0.3rem; align-items:center; font-size:0.85rem; color:var(--color-text-muted); }
        .us-sw { display:flex; align-items:center; justify-content:space-between; gap:1rem; min-height:44px; padding:0.55rem 0; cursor:pointer; border-bottom:1px solid var(--color-border); }
        .us-sw > span { display:flex; flex-direction:column; gap:0.15rem; }
        .us-sw b { font-weight:500; font-size:0.98rem; }
        .us-sw small { color:var(--color-text-muted); font-size:0.82rem; line-height:1.35; }
        .us-group { border:0; margin:0.8rem 0 0; padding:0; }
        .us-group legend { font-size:0.78rem; font-weight:600; letter-spacing:0.04em; text-transform:uppercase; color:var(--color-text-muted); padding:0 0 0.2rem; }
        .us-perms { margin-top:0.6rem; }
        .us-perms > summary { display:flex; justify-content:space-between; align-items:center; gap:0.8rem; cursor:pointer; list-style:none; }
        .us-perms > summary::-webkit-details-marker { display:none; }
        .us-perms[open] > summary .btn { display:none; }
        .us-sum { font-size:0.9rem; color:var(--color-text-muted); }
        .us-dev { display:flex; justify-content:space-between; align-items:center; gap:0.8rem; padding:0.5rem 0; border-bottom:1px solid var(--color-border); flex-wrap:wrap; }
        .us-sw input { position:absolute; opacity:0; width:1px; height:1px; }
        .us-sw i { flex:0 0 auto; width:42px; height:24px; border-radius:99px; background:#8a919c; position:relative; transition:background .15s; }
        .us-sw i::after { content:''; position:absolute; top:3px; left:3px; width:18px; height:18px; border-radius:50%; background:#fff; transition:left .15s; }
        .us-sw input:checked + i { background:#1f8a4c; }
        .us-sw input:checked + i::after { left:21px; }
        .us-sw input:focus-visible + i { outline:3px solid var(--color-primary); outline-offset:2px; }
        .us-head { display:flex; align-items:center; gap:0.8rem; flex-wrap:wrap; }
        .us-head b { font-size:1.05rem; }
        .us-head small, .us-help { color:var(--color-text-muted); font-size:0.85rem; }
        .us-off { opacity:0.65; }
        .us-line { display:flex; gap:0.6rem; flex-wrap:wrap; align-items:flex-end; margin-top:0.7rem; }
        .us-line input { width:220px; margin:0; }
        .us-acts { display:flex; gap:0.6rem; flex-wrap:wrap; align-items:center; margin-top:0.6rem; padding-top:0.7rem; border-top:1px solid var(--color-border); }
        .us-acts summary { cursor:pointer; list-style:none; }
        .us-flash { padding:0.8rem 1rem; border-radius:10px; margin-bottom:1rem; border:1px solid #1f8a4c88; background:#1f8a4c18; }
        .us-flash.err { border-color:#b91f3188; background:#b91f3118; }
        .us-card .btn { min-height:42px; }
    </style>
</head>
<?php $adminNav = 'usuarios'; include __DIR__ . '/../../templates/admin/partials/header.php'; ?>
<main class="container" style="max-width:860px; padding-top:1.5rem; padding-bottom:6rem;">
    <?php include __DIR__ . '/../../templates/admin/partials/nav.php'; ?>
    <h1 class="pb-title">Usuarios</h1>
    <p class="us-help" style="margin-bottom:1rem;">Una cuenta por empleado. Cada quien entra en <b>/entrar</b> y ve solo lo que tiene encendido. Usuarios, Shopify, sincronizar y respaldos son siempre de la cuenta principal.</p>
    <?php if ($flash): ?><p class="us-flash<?= $ok ? '' : ' err' ?>" role="status"><?= e($flash) ?></p><?php endif; ?>

    <?php foreach ($users as $u): $active = (int) $u['is_active']; $name = $u['name'] ?: $u['username']; ?>
        <section class="us-card<?= $active ? '' : ' us-off' ?>" id="u<?= (int) $u['id'] ?>">
            <div class="us-head"><b><?= e($name) ?></b><small>usuario: <?= e($u['username']) ?><?= $active ? '' : ' · desactivado' ?> ·
                <?= $u['last_login_at'] ? 'última entrada ' . e((new DateTime($u['last_login_at']))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y H:i')) : 'todavía no ha entrado' ?></small></div>
            <?php $uOn = array_keys(array_filter(Users::PERMS, fn($p) => (int) $u[$p[0]])); ?>
            <details class="us-perms">
                <summary><span class="us-sum"><?= (int) $u['can_admin'] ? 'Administrador (todo)' : e(implode(' · ', array_map(fn($k) => $perms[$k][1], array_values(array_filter($uOn, fn($k) => isset($perms[$k]) && $k !== 'admin')))) ?: 'Solo consulta') ?></span><span class="btn btn-sm btn-secondary">Editar permisos</span></summary>
                <form method="post">
                    <?= $csrf ?><input type="hidden" name="accion" value="permisos"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                    <?php $switches($uOn, (int) $u['max_disc']); ?>
                    <button class="btn btn-sm btn-primary" style="margin-top:0.5rem;">Guardar permisos</button>
                </form>
            </details>
            <div class="us-acts">
                <details>
                    <summary class="btn btn-sm btn-secondary">Cambiar clave</summary>
                    <form method="post" class="us-line">
                        <?= $csrf ?><input type="hidden" name="accion" value="clave"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                        <input type="password" name="password" minlength="8" required autocomplete="new-password" placeholder="Clave nueva (mínimo 8)" aria-label="Clave nueva de <?= e($name) ?>">
                        <button class="btn btn-sm btn-primary">Guardar clave</button>
                    </form>
                </details>
                <form method="post"<?= $active ? ' onsubmit="return confirm(\'¿Desactivar esta cuenta? No podrá entrar hasta que la actives de nuevo.\')"' : '' ?>>
                    <?= $csrf ?><input type="hidden" name="accion" value="activo"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><input type="hidden" name="on" value="<?= $active ? 0 : 1 ?>">
                    <button class="btn btn-sm btn-secondary"><?= $active ? 'Desactivar' : 'Activar' ?></button>
                </form>
            </div>
        </section>
    <?php endforeach; ?>

    <section class="us-card">
        <h2><?= $users ? 'Agregar otro empleado' : 'Crear la primera cuenta' ?></h2>
        <form method="post" id="usNew">
            <?= $csrf ?><input type="hidden" name="accion" value="crear">
            <div class="us-fields">
                <label>Nombre<input name="name" maxlength="120" required autocomplete="off"></label>
                <label>Usuario (en minúsculas, sin espacios)<input name="username" maxlength="40" required autocapitalize="none" spellcheck="false" autocomplete="off"></label>
                <label>Clave (mínimo 8)<input type="password" name="password" minlength="8" required autocomplete="new-password"></label>
            </div>
            <div class="us-chips">Perfil: <?php foreach (Users::PROFILES as $label => $set): ?><button type="button" class="btn btn-sm btn-secondary" data-set="<?= e(implode(',', $set)) ?>"><?= e($label) ?></button><?php endforeach; ?></div>
            <?php $switches(Users::DEFAULT_ON); ?>
            <button class="btn btn-primary" style="margin-top:0.6rem;">Crear cuenta</button>
        </form>
    </section>

    <section class="us-card" id="equipos">
        <h2>Equipos autorizados</h2>
        <p class="us-help">Quien tiene apagado «Permitir uso en celular personal» solo entra en estos equipos. Para autorizar uno, entra con tu cuenta de administrador <b>en ese equipo</b> y pulsa el botón.</p>
        <?php foreach ($devices as $d): ?>
            <div class="us-dev"><span><b><?= e($d['label']) ?></b><?= hash_equals($d['token_hash'], $myDevice ?: str_repeat('0', 64)) ? ' · <b>este equipo</b>' : '' ?><br><small class="us-help">autorizado <?= e((new DateTime($d['created_at']))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y')) ?><?= $d['last_used_at'] ? ' · último uso ' . e((new DateTime($d['last_used_at']))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y H:i')) : '' ?></small></span>
                <form method="post" onsubmit="return confirm('¿Quitar la autorización de este equipo?')"><?= $csrf ?><input type="hidden" name="accion" value="quitar_equipo"><input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><button class="btn btn-sm btn-secondary">Quitar</button></form>
            </div>
        <?php endforeach; ?>
        <?php if (!$devices): ?><p class="us-help">Todavía no hay equipos autorizados.</p><?php endif; ?>
        <form method="post" class="us-line"><?= $csrf ?><input type="hidden" name="accion" value="equipo">
            <input name="label" maxlength="80" required placeholder="Nombre del equipo (ej.: Celular bodega 1)" aria-label="Nombre del equipo">
            <button class="btn btn-sm btn-primary">Autorizar este equipo</button>
        </form>
    </section>
</main>
<script>
document.getElementById('usNew').addEventListener('click', function (e) { // un perfil marca sus interruptores; se pueden cambiar después
    var b = e.target.closest('[data-set]'); if (!b) return;
    var on = b.dataset.set.split(',');
    this.querySelectorAll('[name="perm[]"]:not([data-keep])').forEach(function (c) { c.checked = on.indexOf(c.value) >= 0; });
});
document.addEventListener('change', function (e) { // «Administrador» enciende todo (el servidor lo da todo igual)
    var c = e.target;
    if (c.name === 'perm[]' && c.value === 'admin' && c.checked) c.form.querySelectorAll('[name="perm[]"]').forEach(function (x) { x.checked = true; });
});
</script>
</body>
</html>
