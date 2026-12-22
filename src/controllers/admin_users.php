<?php
/**
 * Admin — Usuarios (GET/POST /admin/usuarios). v2 módulo 1.
 * POST action=create | role | active | delete | password, con csrf_token. Solo se gestionan cuentas de rango menor al propio
 * (Users::manageable); el Admin principal del entorno (ADMIN_USER) no es una cuenta de esta tabla.
 * Cada fila muestra «Qué puede hacer» (Users::permissions).
 */
require_once __DIR__ . '/../services/Users.php';

$db = getDB();
$actorRole = currentRole();
$me = sessionUser();
$allowed = Users::manageable($actorRole);
$msg = null;
$err = null;
$tableOk = true;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $target = $id ? Users::find($db, $id) : null;
    $isSelf = $target && $me && (int) $target['id'] === (int) $me['id'];
    if (!verifyCsrf()) {
        $err = 'Tu sesión terminó. Recarga la página y vuelve a intentarlo.';
    } elseif ($action === 'create') {
        $err = Users::create($db, (string) ($_POST['username'] ?? ''), (string) ($_POST['name'] ?? ''),
            (string) ($_POST['role'] ?? ''), (string) ($_POST['password'] ?? ''), $actorRole);
        $msg = $err ? null : '✅ Cuenta creada.';
    } elseif (!$target) {
        $err = 'Cuenta no encontrada.';
    } elseif ($action === 'password' && ($isSelf || in_array($target['role'], $allowed, true))) {
        $pw = (string) ($_POST['password'] ?? '');
        if (mb_strlen($pw) < 8) {
            $err = 'La clave debe tener al menos 8 caracteres.';
        } else {
            $hash = password_hash($pw, PASSWORD_DEFAULT);
            try { // cierra las sesiones abiertas de esa cuenta (migración 052)
                $db->prepare("UPDATE users SET password_hash = ?, auth_version = auth_version + 1 WHERE id = ?")->execute([$hash, $id]);
                if ($isSelf) $_SESSION['auth_ver'] = (int) $db->query('SELECT auth_version FROM users WHERE id = ' . (int) $id)->fetchColumn();
            } catch (\PDOException $e) {
                $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([$hash, $id]);
            }
            $msg = '✅ Clave cambiada para «' . $target['username'] . '». Si tenía una sesión abierta, tendrá que entrar de nuevo.';
        }
    } elseif ($isSelf || !in_array($target['role'], $allowed, true)) {
        $err = 'No puedes modificar esta cuenta (es la tuya o de un nivel igual o superior).';
    } elseif ($action === 'role' && in_array((string) ($_POST['role'] ?? ''), $allowed, true)) {
        $db->prepare("UPDATE users SET role = ? WHERE id = ?")->execute([$_POST['role'], $id]);
        $msg = '✅ Perfil de «' . $target['username'] . '» cambiado.';
    } elseif ($action === 'delete') {
        // Borrar de verdad: sus clientes y pedidos abiertos quedan sin vendedor (para reasignarlos); el historial conserva los nombres.
        $db->beginTransaction();
        try {
            $db->prepare("UPDATE customers SET seller_user_id = NULL WHERE seller_user_id = ?")->execute([$id]);
            $db->prepare("UPDATE orders SET seller_user_id = NULL WHERE seller_user_id = ? AND stage NOT IN ('facturado','cancelado','eliminado')")->execute([$id]);
            $db->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
            $db->commit();
            $msg = '✅ Cuenta «' . $target['username'] . '» borrada.';
        } catch (\Throwable $e) {
            $db->rollBack();
            $err = 'No se pudo borrar: ' . $e->getMessage();
        }
    } elseif ($action === 'active') {
        $on = !empty($_POST['on']) ? 1 : 0;
        $db->prepare("UPDATE users SET is_active = ? WHERE id = ?")->execute([$on, $id]);
        $msg = $on ? '✅ Cuenta activada.' : '✅ Cuenta desactivada: ya no puede entrar.';
    } else {
        $err = 'Acción no válida.';
    }
    $_SESSION['users_flash'] = [$msg, $err];
    redirect('/admin/usuarios');
}
[$msg, $err] = $_SESSION['users_flash'] ?? [null, null];
unset($_SESSION['users_flash']);

$list = [];
try {
    $list = $db->query("SELECT id, username, name, role, is_active, last_login_at FROM users ORDER BY role, username")->fetchAll(PDO::FETCH_ASSOC);
} catch (\PDOException $e) {
    $tableOk = false;
}
?>
<?php $v2 = ['nav' => 'usuarios', 'title' => 'Usuarios', 'subtitle' => 'Cuentas y permisos'];
include __DIR__ . '/../../templates/admin/partials/v2_start.php'; ?>
<style>
        .us-card { background:var(--color-surface); border:1px solid var(--color-border); border-radius:var(--radius-lg); padding:1.25rem; margin-bottom:1.25rem; }
        .us-card p { color:var(--color-text-muted); font-size:0.85rem; }
        .us-form { display:flex; gap:0.5rem; flex-wrap:wrap; margin-top:0.75rem; }
        .us-form input, .us-form select, .us-row select, .us-row input { padding:0.45rem 0.6rem; border-radius:var(--radius-sm); border:1px solid var(--color-border); background:var(--color-surface-2); color:inherit; }
        .us-msg { padding:0.75rem 1rem; border-radius:var(--radius-sm); margin-bottom:1rem; font-size:0.9rem; }
        .us-msg.ok { background:rgba(52,168,83,0.12); border:1px solid rgba(52,168,83,0.4); }
        .us-msg.err { background:rgba(248,113,113,0.12); border:1px solid rgba(248,113,113,0.4); color:var(--color-danger); }
        .us-table { width:100%; border-collapse:collapse; font-size:0.88rem; }
        .us-table th, .us-table td { padding:0.55rem 0.6rem; border-bottom:1px solid var(--color-border); text-align:left; vertical-align:middle; }
        .us-table th { color:var(--color-text-muted); font-weight:600; font-size:0.78rem; }
        .us-row { display:inline-flex; gap:0.35rem; margin:0 0.5rem 0.25rem 0; }
        .us-off { opacity:0.55; }
        .us-perm summary { cursor:pointer; color:var(--color-text-muted); font-size:0.8rem; }
        .us-perm ul { list-style:none; margin:0.4rem 0 0; padding:0; font-size:0.8rem; }
        .us-perm li { padding:0.1rem 0; }
        .us-perm li.no { color:var(--color-text-muted); }
    </style>


        <?php if ($msg): ?><div class="us-msg ok"><?= e($msg) ?></div><?php endif; ?>
        <?php if ($err): ?><div class="us-msg err"><?= e($err) ?></div><?php endif; ?>

        <section class="us-card">
            <p>
                Tú entras como <b><?= e(Users::label($actorRole)) ?></b>. Hay dos niveles: <b>Básico</b> (todo el trabajo diario) y
                <b>Admin</b> (todo). Un Admin gestiona las cuentas Básico; el Admin principal gestiona también los Admin.
                Quien tenga una cuenta desactivada no puede entrar. Los <b>clientes</b> compran sin cuenta.
            </p>
            <?php if ($tableOk): ?>
                <form class="us-form" method="post" action="/admin/usuarios" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="create">
                    <input type="text" name="username" placeholder="usuario (minúsculas)" required maxlength="40">
                    <input type="text" name="name" placeholder="Nombre" maxlength="120">
                    <select name="role">
                        <?php foreach ($allowed as $r): if ($r === 'cliente') continue; /* el cliente compra sin cuenta: una cuenta «Cliente» no tiene por dónde entrar */ ?><option value="<?= e($r) ?>"><?= e(Users::label($r)) ?></option><?php endforeach; ?>
                    </select>
                    <input type="password" name="password" placeholder="Clave (mín. 8)" required minlength="8" autocomplete="new-password">
                    <button class="btn btn-primary" type="submit">➕ Crear cuenta</button>
                </form>
            <?php else: ?>
                <p style="color:var(--color-danger);">La tabla aún no existe: falta aplicar la migración 039 (se aplica sola al desplegar).</p>
            <?php endif; ?>
        </section>

        <section class="us-card">
            <?php if (!$list): ?>
                <p>Todavía no hay cuentas propias. La cuenta de las variables de entorno (<code>ADMIN_USER</code>) sigue entrando como Admin principal.</p>
            <?php else: ?>
                <div style="overflow-x:auto;">
                <table class="us-table">
                    <thead><tr><th>Usuario</th><th>Nombre</th><th>Perfil</th><th>Último ingreso</th><th>Acciones</th></tr></thead>
                    <tbody>
                    <?php foreach ($list as $u):
                        $self = $me && (int) $me['id'] === (int) $u['id'];
                        $canManage = !$self && in_array($u['role'], $allowed, true);
                        $canPw = $self || $canManage; ?>
                        <tr class="<?= $u['is_active'] ? '' : 'us-off' ?>">
                            <td><b><?= e($u['username']) ?></b><?= $self ? ' (tú)' : '' ?></td>
                            <td><?= e($u['name']) ?></td>
                            <td><?= e(Users::label($u['role'])) ?><?= $u['is_active'] ? '' : ' · desactivada' ?>
                                <?php if ($perms = Users::permissions($u['role'])): ?>
                                <details class="us-perm"><summary>Qué puede hacer</summary><ul>
                                    <?php foreach ($perms as [$txt, $ok]): ?><li class="<?= $ok ? 'si' : 'no' ?>"><?= $ok ? '✅' : '❌' ?> <?= e($txt) ?></li><?php endforeach; ?>
                                </ul></details>
                                <?php endif; ?>
                            </td>
                            <td><?= e((string) ($u['last_login_at'] ?? 'nunca')) ?></td>
                            <td>
                                <?php if ($canManage): ?>
                                    <form class="us-row" method="post" action="/admin/usuarios">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="role"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                        <select name="role"><?php foreach ($allowed as $r): ?><option value="<?= e($r) ?>"<?= $r === $u['role'] ? ' selected' : '' ?>><?= e(Users::label($r)) ?></option><?php endforeach; ?></select>
                                        <button class="btn btn-sm btn-secondary" type="submit">Cambiar perfil</button>
                                    </form>
                                    <form class="us-row" method="post" action="/admin/usuarios">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="active"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                        <input type="hidden" name="on" value="<?= $u['is_active'] ? 0 : 1 ?>">
                                        <button class="btn btn-sm btn-secondary" type="submit"><?= $u['is_active'] ? 'Desactivar' : 'Activar' ?></button>
                                    </form>
                                    <form class="us-row us-del" method="post" action="/admin/usuarios" data-user="<?= e($u['username']) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                        <button class="btn btn-sm btn-danger" type="submit">🗑 Borrar</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($canPw): ?>
                                    <form class="us-row" method="post" action="/admin/usuarios" autocomplete="off">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="password"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                        <input type="password" name="password" placeholder="Nueva clave" minlength="8" required autocomplete="new-password" style="width:130px;">
                                        <button class="btn btn-sm btn-secondary" type="submit">Cambiar clave</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
        </section>
    <script>
    document.querySelectorAll('.us-del').forEach(f => f.addEventListener('submit', ev => {
        if (!confirm('¿Borrar la cuenta «' + f.dataset.user + '»? No se puede deshacer. Sus clientes quedan sin vendedor.')) ev.preventDefault();
    }));
    </script>
    <?php include __DIR__ . '/../../templates/admin/partials/v2_end.php'; ?>
