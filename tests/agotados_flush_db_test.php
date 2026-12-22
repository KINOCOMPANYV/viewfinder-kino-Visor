<?php
/**
 * Fase 4: el envío a Google Fotos relee la Hoja master (simulada) y no manda lo que no respalda. Panel simulado local.
 *   KINO_TEST_DB=1 DB_HOST=127.0.0.1 DB_DATABASE=kino_test DB_USERNAME=... DB_PASSWORD=... php tests/agotados_flush_db_test.php
 */
if (getenv('KINO_TEST_DB') !== '1' || !str_contains((string) getenv('DB_DATABASE'), 'test')) { echo "SALTADA (sin base de pruebas)\n"; exit(0); }
$log = tempnam(sys_get_temp_dir(), 'panel');
$router = tempnam(sys_get_temp_dir(), 'router');
file_put_contents($router, '<?php file_put_contents(' . var_export($log, true) . ', file_get_contents("php://input") . "\n", FILE_APPEND); echo "{}";');
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:8765', $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(400000);
putenv('AGOTADOS_API_URL=http://127.0.0.1:8765'); $_ENV['AGOTADOS_API_URL'] = 'http://127.0.0.1:8765';
putenv('AGOTADOS_API_TOKEN=prueba'); $_ENV['AGOTADOS_API_TOKEN'] = 'prueba';
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/MasterCompare.php';
require __DIR__ . '/../src/services/Agotados.php';

$db = getDB();
$db->exec('DROP TABLE IF EXISTS agotados');
foreach (preg_split('/;\s*$/m', preg_replace('/^--.*$/m', '', (string) file_get_contents(__DIR__ . '/../migrations/042_agotados.sql'))) as $sql) if (trim($sql) !== '') $db->exec($sql);
$hoja = [['SKU', 'STOCK'], ['A-1', 0], ['A-2', 3], ['A-3', '']];
$down = false;
SheetWriter::$transport = function (string $method, string $url) use (&$hoja, &$down) {
    if ($down) throw new RuntimeException('Google caído');
    if (str_contains($url, 'fields=sheets')) return ['sheets' => [['properties' => ['sheetId' => 0, 'title' => 'Master']]]];
    if ($method !== 'GET') throw new LogicException('no debe escribir');
    return ['values' => $hoja];
};
$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }
$status = fn(string $c) => $db->query('SELECT status FROM agotados WHERE code = ' . $db->quote($c) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();

Agotados::queue($db, ['A-1', 'A-2', 'A-3'], 'agotado', 'admin');
$down = true;
$r = Agotados::flushAll($db);
ok($r['sent'] === 0 && $r['pending'] === 3 && filesize($log) === 0, 'sin Hoja master no sale nada y queda pendiente');
$down = false;
$r = Agotados::flushAll($db);
clearstatcache();
ok($r['sent'] === 1 && json_decode(trim(file_get_contents($log)), true) === ['agotados' => ['A-1'], 'disponibles' => []], 'solo llega lo agotado confirmado');
ok($status('A-2') === 'revisar' && $status('A-3') === 'revisar' && array_keys($r['revisar']) === ['A-2', 'A-3'], 'stock o vacío quedan «revisar»');
$hoja[1][1] = 2;
Agotados::queue($db, ['A-1'], 'disponible', 'admin');
$hoja[1][1] = 0;
Agotados::flushAll($db);
ok($status('A-1') === 'revisar' && Agotados::lastStates($db)['A-1']['action'] === 'agotado', 'devolución rechazada no olvida que la foto sigue retirada');

// Contradicción: se registra y no confirma (la pantalla no cambia la cantidad). Faltante físico: reporte aparte.
$db->exec('DELETE FROM agotados');
Agotados::queue($db, ['A-2'], 'agotado', 'alistador');
$r = Agotados::flush($db);
ok($r['confirmed'] === [] && isset($r['revisar']['A-2']) && $status('A-2') === 'revisar', 'contradicción registrada y sin confirmar');
$sentBefore = file_get_contents($log);
Agotados::reportShortage($db, ['A-2'], 'Ana', '12');
$r = Agotados::flush($db);
clearstatcache();
ok($db->query("SELECT COUNT(*) FROM agotados WHERE action = 'faltante' AND status = 'revisar'")->fetchColumn() == 1 && file_get_contents($log) === $sentBefore && Agotados::lastStates($db) === [], 'faltante físico: solo reporte, nada a Google Fotos');

// La hoja cambia entre el primer y el segundo lote: el segundo se valida con la lectura nueva
$db->exec('DELETE FROM agotados');
$codes = [];
$hoja = [['SKU', 'STOCK']];
for ($i = 1; $i <= 501; $i++) { $codes[] = "L-$i"; $hoja[] = ["L-$i", 0]; }
Agotados::queue($db, $codes, 'agotado', 'admin');
$reads = 0;
$base = SheetWriter::$transport;
SheetWriter::$transport = function (string $m, string $u) use (&$reads, &$hoja, $base) {
    if ($m === 'GET' && !str_contains($u, 'fields=sheets') && ++$reads === 2) $hoja[501][1] = 9; // L-501 recupera stock
    return $base($m, $u);
};
$r = Agotados::flushAll($db);
ok($reads === 2 && $r['sent'] === 500 && $status('L-501') === 'revisar', 'Master se relee antes de cada lote');
SheetWriter::$transport = $base;
$hoja = [['SKU', 'STOCK'], ['A-1', 0], ['A-2', 3], ['A-3', '']];
$db->exec('DELETE FROM agotados');
Agotados::queue($db, ['A-1'], 'agotado', 'admin');
Agotados::flush($db);

// Pendientes de pedidos distintos: cada solicitud recibe solo su resultado
$db->exec('DELETE FROM agotados');
Agotados::queue($db, ['A-1'], 'agotado', 'alistador', 'Ana', 'P-1'); // quedó pendiente de un pedido anterior
Agotados::queue($db, ['A-2'], 'agotado', 'alistador', 'Luis', 'P-2', $ids);
$r = Agotados::flush($db, 8, $ids);
$res = Agotados::results($db, $ids, $r);
ok(array_keys($res) === ['A-2'] && !$res['A-2']['sent'] && !$res['A-2']['confirmed'] && $res['A-2']['reason'] !== '' && $r['sent'] === 0 && $status('A-1') === 'pendiente', 'un envío anterior no cuenta para el pedido actual');
Agotados::queue($db, ['A-1'], 'agotado', 'alistador', 'Luis', 'P-2', $ids);
$res = Agotados::results($db, $ids, Agotados::flush($db, 8, $ids));
ok($res['A-1']['sent'] && $res['A-1']['confirmed'], 'resultado individual confirmado');

// Reversión documentada: el historial de revisión y faltantes se archiva, no se borra
Agotados::queue($db, ['A-2'], 'agotado', 'admin'); Agotados::flush($db);
Agotados::reportShortage($db, ['A-3']);
preg_match('/```sql\n(.*?)```/s', file_get_contents(__DIR__ . '/../docs/AUDITORIA_FASE4.md'), $m);
$kept = (int) $db->query("SELECT COUNT(*) FROM agotados WHERE status = 'revisar'")->fetchColumn();
foreach (preg_split('/;\s*$/m', $m[1] ?? '') as $sql) if (trim($sql) !== '') $db->exec($sql);
ok($kept >= 2 && (int) $db->query('SELECT COUNT(*) FROM agotados_revision')->fetchColumn() === $kept
    && (int) $db->query("SELECT COUNT(*) FROM agotados WHERE status = 'revisar'")->fetchColumn() === 0, 'reversión conserva el historial');
$db->exec('DROP TABLE agotados_revision');
$db->exec('DELETE FROM agotados');
Agotados::queue($db, ['A-1'], 'agotado', 'admin');
Agotados::flush($db);

// Dos ciclos completos (hoja + visor + Google Fotos) sin cambiar nada
$db->exec('DROP TABLE IF EXISTS products');
$db->exec("CREATE TABLE products (sku VARCHAR(100) PRIMARY KEY, stock INT NULL, in_sheet TINYINT NOT NULL DEFAULT 1, cover_image_url VARCHAR(50) NOT NULL DEFAULT 'x')");
$db->exec("INSERT INTO products (sku, stock) VALUES ('A-1', 5), ('A-2', 3)");
$snap = fn() => json_encode([$db->query('SELECT * FROM products')->fetchAll(), $db->query('SELECT * FROM agotados')->fetchAll(), $hoja]);
$before = $snap();
$c = MasterCompare::cycles($db, 2);
ok($c['estable'] && $c['ultimo']['counts']['distinto'] === 1 && $before === $snap(), 'dos ciclos estables y sin escrituras');

proc_terminate($server); unlink($log); unlink($router);
$db->exec('DROP TABLE agotados, products');
echo $fail ? "$fail fallas\n" : "Todo bien\n";
exit($fail ? 1 : 0);
