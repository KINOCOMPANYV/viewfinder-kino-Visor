<?php
/**
 * Cuentas de empleados contra una base real: permisos, cambio de clave, desactivar y equipo recordado. Base de PRUEBAS (usa cuentas prueba_*):
 *   KINO_TEST_DB=1 DB_HOST=127.0.0.1 DB_DATABASE=kino_test DB_USERNAME=... DB_PASSWORD=... php tests/users_db_test.php
 */
if (getenv('KINO_TEST_DB') !== '1' || !str_contains((string) getenv('DB_DATABASE'), 'test')) { echo "SALTADA (sin base de pruebas)\n"; exit(0); }
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/Users.php';

$db = getDB();
$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }
$err = function (callable $f, string $needle): bool { try { $f(); return false; } catch (InvalidArgumentException $e) { return str_contains($e->getMessage(), $needle); } };
$clean = fn() => $db->exec("DELETE FROM users WHERE username LIKE 'prueba\\_%'");
$version = fn(int $id) => (int) $db->query("SELECT auth_version FROM users WHERE id = $id")->fetchColumn();
$clean();

ok($err(fn() => Users::create($db, 'prueba_x', 'X', '1234567'), '8 caracteres'), 'clave de 7 caracteres: se rechaza');
$id = Users::create($db, ' Prueba_Fac ', 'Facturadora', 'clave-larga-1', ['invoice', 'inventory', 'no_existe']);
ok($err(fn() => Users::create($db, 'prueba_fac', 'Otra', 'clave-larga-1'), 'ya existe'), 'usuario repetido: se rechaza');
$u = Users::session($db, $id, $version($id));
ok($u && $u['invoice'] && $u['inventory'] && !$u['edit'] && !$u['cancel'] && !$u['others'], 'solo quedan los permisos marcados');
ok(Users::authenticate($db, 'PRUEBA_FAC', 'clave-larga-1') !== null && Users::authenticate($db, 'prueba_fac', 'otra') === null, 'entra con su clave y no con otra');

Users::permissions($db, $id, ['edit']);
$u = Users::session($db, $id, $version($id));
ok($u['edit'] && !$u['invoice'] && !$u['inventory'] && $u['max_disc'] === 10, 'cambiar permisos vale enseguida y conserva el descuento');
ok($err(fn() => Users::permissions($db, $id, ['edit'], 101), '0 a 100'), 'descuento fuera de rango: se rechaza');

$v = $version($id);
[$token] = Users::remember($db, $id, $v);
ok((int) (Users::byDevice($db, $token)['id'] ?? 0) === $id && Users::byDevice($db, str_repeat('0', 64)) === null, 'equipo recordado: vale su token y no otro');
ok((int) $db->query('SELECT COUNT(*) FROM user_devices WHERE token_hash = ' . $db->quote($token))->fetchColumn() === 0, 'en la base no queda el token, solo su huella');
$db->exec("UPDATE user_devices SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE user_id = $id");
ok(Users::byDevice($db, $token) === null, 'equipo recordado vencido: no vale');
[$token] = Users::remember($db, $id, $v);
Users::update($db, $id, null, 'clave-nueva-2');
ok(Users::byDevice($db, $token) === null && Users::session($db, $id, $v) === null, 'cambiar la clave cierra sesiones y equipos');
[$token] = Users::remember($db, $id, $version($id));
$v = $version($id);
Users::update($db, $id, false, null);
ok(Users::byDevice($db, $token) === null && Users::session($db, $id, $v) === null && Users::authenticate($db, 'prueba_fac', 'clave-nueva-2') === null, 'cuenta desactivada: no entra por ningún lado');
[$token] = Users::remember($db, $id, $version($id));
Users::forget($db, $token);
ok((int) $db->query("SELECT COUNT(*) FROM user_devices WHERE user_id = $id")->fetchColumn() === 0, 'salir olvida el equipo');

$_SESSION['csrf_token'] = null; $_POST['csrf_token'] = '';
ok(!verifyCsrf(), 'token CSRF vacío contra vacío no vale');
$clean();
echo $fail ? "\n$fail FALLA(S)\n" : "\nTodo bien\n";
exit($fail ? 1 : 0);
