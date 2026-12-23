<?php
/**
 * Fase 2 (plan KINO v1.1) contra una base real y una Hoja master simulada: ubicaciones, traslados, conteo, aprobación,
 * KYTE solo compara, conciliación con SYS y reversión. Necesita una base de PRUEBAS vacía y desechable (borra tablas):
 *   KINO_TEST_DB=1 DB_HOST=127.0.0.1 DB_DATABASE=kino_test DB_USERNAME=... DB_PASSWORD=... php tests/inventario_fase2_db_test.php
 */
if (getenv('KINO_TEST_DB') !== '1' || !str_contains((string) getenv('DB_DATABASE'), 'test')) { echo "SALTADA (sin base de pruebas)\n"; exit(0); }
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/InventoryCount.php';
putenv('KINO_CONTEO_APLICAR'); // apagado al empezar

$db = getDB();
$db->exec("DROP TABLE IF EXISTS products, inventory_loads, inventory_load_rows, inventory_sku_cuts, inventory_locations, inventory_moves, inventory_counts, inventory_count_lines, inventory_count_items");
$db->exec("CREATE TABLE products (id INT AUTO_INCREMENT PRIMARY KEY, sku VARCHAR(100) UNIQUE, name VARCHAR(255) NOT NULL DEFAULT '', stock INT NULL, sys_stock INT NULL,
    location VARCHAR(100) NOT NULL DEFAULT '', cover_image_url VARCHAR(500) NOT NULL DEFAULT '', in_sheet TINYINT NOT NULL DEFAULT 1, sheet_hash VARCHAR(64) NULL)
    DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
foreach (['043_inventory_loads.sql', '045_inventory_locations.sql'] as $m) {
    foreach (preg_split('/;\s*$/m', preg_replace('/^--.*$/m', '', (string) file_get_contents(__DIR__ . '/../migrations/' . $m))) as $sql) if (trim($sql) !== '') $db->exec($sql);
}

$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }
$fails = function (callable $f, string $needle = ''): bool { try { $f(); return false; } catch (Throwable $e) { return $needle === '' || str_contains($e->getMessage(), $needle); } };

// Hoja simulada: SKU | PRICE | STOCK | UBICACION
$hoja = []; $writes = 0;
SheetWriter::$transport = function (string $method, string $url, ?array $body) use (&$hoja, &$writes) {
    if ($method === 'BACKUP') return [];
    if (str_contains($url, 'fields=sheets')) return ['sheets' => [['properties' => ['sheetId' => 0, 'title' => 'Master']]]];
    if ($method === 'GET') return ['values' => $hoja];
    foreach ($body['data'] as $d) {
        preg_match('/!([A-Z])(\d+)$/', $d['range'], $m);
        $hoja[$m[2] - 1][ord($m[1]) - 65] = $d['values'][0][0];
        $writes++;
    }
    return [];
};
$reset = function (array $rows) use ($db, &$hoja, &$writes) {
    foreach (['products', 'inventory_loads', 'inventory_load_rows', 'inventory_sku_cuts', 'inventory_locations', 'inventory_moves', 'inventory_counts', 'inventory_count_lines', 'inventory_count_items'] as $t) $db->exec("DELETE FROM $t");
    $hoja = [['SKU', 'PRICE', 'STOCK', 'UBICACION']];
    foreach ($rows as $sku => [$n, $loc]) {
        $hoja[] = [$sku, 100, $n, $loc];
        $db->prepare("INSERT INTO products (sku, stock, location) VALUES (?, ?, ?)")->execute([$sku, $n === '' ? null : (int) $n, $loc]);
    }
    $writes = 0;
};
$cell = function (string $sku, int $col = 2) use (&$hoja) { foreach ($hoja as $r) if ($r[0] === $sku) return $r[$col] ?? null; return null; };
$op = fn() => bin2hex(random_bytes(8));
$locs = fn(string $sku) => array_column(InventoryLocations::forSkus($db, [$sku])[$sku]['locs'], 'qty', 'location');
$moves = fn(string $kind) => (int) $db->query("SELECT COUNT(*) FROM inventory_moves WHERE kind = " . $db->quote($kind))->fetchColumn();
$sys = fn(array $stock) => array_merge([['Artículo', 'Exist. unidades', 'Precio']], array_map(fn($k, $v) => [$k, $v, '999'], array_keys($stock), $stock));
$kyte = fn(array $stock) => array_merge([['Nombre*', 'Código', 'Stock actual']], array_map(fn($k, $v) => ['x', $k, $v], array_keys($stock), $stock));
$status = fn(int $id) => InventoryLoad::load($db, $id)['status'];

// ── A. KYTE solo compara (servidor, vistas previas viejas y reintentos) ──
$reset(['A-1' => [5, '']]);
$id = InventoryLoad::preview($db, $kyte(['A-1' => 8]), 'k.xlsx', str_repeat('a', 64), '2026-12-20 08:00:00', 'admin');
ok($status($id) === 'revision', 'A. KYTE genera la comparación (vista previa)');
ok($fails(fn() => InventoryLoad::apply($db, $id), 'KYTE solo sirve para comparar') && $cell('A-1') === 5 && $writes === 0, 'A. Aplicar KYTE se rechaza en el servidor: la Hoja master no cambia');
$db->exec("UPDATE inventory_loads SET status = 'incompleta' WHERE id = $id");
ok($fails(fn() => InventoryLoad::apply($db, $id)) && $cell('A-1') === 5, 'A. Una carga KYTE vieja o a medias tampoco se puede reintentar');
ok(InventoryLoad::canApply('SYS') && !InventoryLoad::canApply('KYTE') && !InventoryLoad::canApply('CONT'), 'A. Solo SYS escribe; el conteo espera KINO_CONTEO_APLICAR');

// ── B. Ubicaciones: principal en la Hoja master, extra en el visor; nada toca STOCK ──
$reset(['312-2' => [12, 'A-03'], '312-3' => [5, 'A-04'], 'Z-9' => [3, '']]);
$r = InventoryLocations::addExtra($db, '312-2', 'B-07', 'admin', $op());
ok($r['ok'] && $cell('312-2') === 12 && $writes === 0, 'B. Agregar ubicación extra no escribe en la Hoja master ni cambia stock');
ok($fails(fn() => InventoryLocations::addExtra($db, '312-2', 'b-07', 'admin', bin2hex(random_bytes(8))), 'ya está'), 'B. Estante repetido (b-07 = B-07) rechazado');
ok($fails(fn() => InventoryLocations::addExtra($db, '312-2', 'a-03', 'admin', bin2hex(random_bytes(8))), 'principal'), 'B. La principal no se repite como extra');
$same = $op();
InventoryLocations::addExtra($db, '312-3', 'C-09', 'admin', $same);
$again = InventoryLocations::addExtra($db, '312-3', 'C-09', 'admin', $same);
ok(!empty($again['repetida']) && $moves('extra') === 2, 'B. Reintento con el mismo identificador: una sola operación');
$r = InventoryLocations::setMain($db, '312-3', 'A-05', 'admin', $op(), 'A-04');
ok($r['ok'] && $cell('312-3', 3) === 'A-05' && $cell('312-3') === 5, 'B. Ubicación principal: se escribe UBICACION en la Hoja master; STOCK igual');
ok($fails(fn() => InventoryLocations::setMain($db, '312-3', 'A-06', 'admin', bin2hex(random_bytes(8)), 'A-04'), 'Otra persona'), 'B. Cambio simultáneo de la principal: conflicto, no se pisa');
$v = InventoryLocations::forSkus($db, ['312-3'])['312-3']['locs'][1]['version'];
InventoryLocations::renameExtra($db, '312-3', 'C-09', 'C-10', $v, 'admin', $op());
ok($fails(fn() => InventoryLocations::renameExtra($db, '312-3', 'C-10', 'C-11', $v, 'admin', bin2hex(random_bytes(8))), 'Otra persona'), 'B. Renombrar con versión vieja: conflicto');

// ── C. Conteo del ejemplo del plan: Master 12, A tiene 7 y B tiene 3 → aprobar 10 ──
$c = InventoryCount::open($db, 'Estantes A y B', 'Laura', 'admin');
ok($fails(fn() => InventoryCount::capture($db, $c, bin2hex(random_bytes(8)), '312-2', 'A-03', 0, 'normal', 'admin'), 'Confirmar cero'), 'C. Cero sin «Confirmar cero» se rechaza');
ok($fails(fn() => InventoryCount::capture($db, $c, bin2hex(random_bytes(8)), 'NO-EXISTE', 'A-03', 1, 'normal', 'admin'), 'no se crean'), 'C. Código desconocido: no se crea producto');
$o1 = $op();
InventoryCount::capture($db, $c, $o1, '312-2', 'A-03', 7, 'normal', 'admin');
$dup = InventoryCount::capture($db, $c, $o1, '312-2', 'A-03', 7, 'normal', 'admin'); // reconexión
ok(!empty($dup['repetida']) && (int) $db->query("SELECT COUNT(*) FROM inventory_count_lines")->fetchColumn() === 1, 'C. Reintento tras perder la conexión: una sola captura');
ok($cell('312-2') === 12 && (int) $db->query("SELECT stock FROM products WHERE sku = '312-2'")->fetchColumn() === 12, 'C. Guardar 7 en A no cambia la Hoja master ni el visor');
InventoryCount::capture($db, $c, $op(), '312-2', 'B-07', 3, 'normal', 'admin');
InventoryCount::capture($db, $c, $op(), '312-3', 'A-05', 5, 'normal', 'admin');
InventoryCount::capture($db, $c, $op(), '312-3', 'C-10', null, 'cero', 'admin'); // todas sus ubicaciones, la extra vacía
ok($fails(fn() => InventoryCount::approve($db, $c, ['312-2'], [], 'admin'), 'Cierra'), 'C. No se aprueba con el conteo abierto');
InventoryCount::capture($db, $c, $op(), '312-2', 'A-03', 7, 'normal', 'admin');
InventoryCount::capture($db, $c, $op(), '312-2', 'B-07', 3, 'normal', 'admin');
$bad = InventoryCount::capture($db, $c, $op(), '312-2', 'B-07', 30, 'normal', 'admin');
InventoryCount::undo($db, $c, $bad['line']);
InventoryCount::close($db, $c);
ok($fails(fn() => InventoryCount::capture($db, $c, bin2hex(random_bytes(8)), '312-2', 'A-03', 1, 'normal', 'admin'), 'cerró'), 'C. Conteo cerrado: no recibe capturas');
$rev = InventoryCount::review($db, $c)['rows'];
ok($rev['312-2']['total'] === 10 && $rev['312-2']['diff'] === -2 && !$rev['312-2']['blockers'], 'C. Deshacer anula la captura equivocada; 7 + 3 = 10, segundo conteo igual');
$r = InventoryCount::approve($db, $c, ['312-2'], [], 'admin');
ok(!$r['approved'] && str_contains($r['skipped'][0], 'motivo'), 'C. Diferencia sin motivo: no se aprueba');
$r = InventoryCount::approve($db, $c, ['312-2', '312-3'], ['312-2' => 'Dos unidades dañadas sin registrar'], 'admin');
ok(count($r['approved']) === 2 && $r['load'] > 0 && $status($r['load']) === 'revision' && $cell('312-2') === 12, 'C. Aprobar crea la vista previa CONT; aún no escribe la Hoja master');
ok($locs('312-2') === ['A-03' => 7, 'B-07' => 3], 'C. El reparto verificado queda 7 + 3 con fecha de conteo');
ok($fails(fn() => InventoryLoad::apply($db, $r['load']), 'KINO_CONTEO_APLICAR') && $cell('312-2') === 12, 'C. Sin KINO_CONTEO_APLICAR=1 no se escribe');
putenv('KINO_CONTEO_APLICAR=1');
$a = InventoryLoad::apply($db, $r['load']);
ok($a['ok'] && $cell('312-2') === 10 && $cell('312-3') === 5 && (int) $db->query("SELECT stock FROM products WHERE sku = '312-2'")->fetchColumn() === 10, 'C. Con el piloto aprobado: la Hoja master pasa de 12 a 10; 312-3 intacto');
ok($fails(fn() => InventoryLoad::apply($db, $r['load']), 'ya no está vigente') && $cell('312-2') === 10, 'C. Aplicar otra vez no resta ni duplica');
$r2 = InventoryCount::approve($db, $c, ['312-2'], ['312-2' => 'x'], 'admin');
ok(!$r2['approved'] && str_contains($r2['skipped'][0], 'ya se decidió'), 'C. Un conteo aprobado no se aprueba dos veces');

// ── D. Traslados: cambian el reparto, nunca el total ──
$t = $op();
$r = InventoryLocations::transfer($db, '312-2', 'A-03', 'B-07', 2, 'admin', $t);
InventoryLocations::transfer($db, '312-2', 'A-03', 'B-07', 2, 'admin', $t); // doble toque
ok($locs('312-2') === ['A-03' => 5, 'B-07' => 5] && $cell('312-2') === 10 && $moves('traslado') === 1, 'D. Trasladar 2 de A-03 a B-07: 5 + 5, Master sigue en 10, un solo movimiento');
ok($fails(fn() => InventoryLocations::transfer($db, '312-2', 'A-03', 'B-07', 6, 'admin', bin2hex(random_bytes(8))), 'insuficiente') && $locs('312-2') === ['A-03' => 5, 'B-07' => 5], 'D. Saldo insuficiente: bloqueado, nada cambia');
InventoryLocations::transfer($db, '312-2', 'B-07', 'D-01', 1, 'admin', $op());
ok($locs('312-2') === ['A-03' => 5, 'B-07' => 4, 'D-01' => 1], 'D. Trasladar a un estante nuevo lo crea como extra');
$vB = 0; foreach (InventoryLocations::forSkus($db, ['312-2'])['312-2']['locs'] as $l) if ($l['location'] === 'B-07') $vB = $l['version'];
ok($fails(fn() => InventoryLocations::removeExtra($db, '312-2', 'B-07', $vB, 'admin', bin2hex(random_bytes(8))), 'Trasládalas'), 'D. No se quita una ubicación con saldo');
ok($fails(fn() => InventoryLocations::setMain($db, '312-2', '', 'admin', bin2hex(random_bytes(8)), 'A-03'), 'saldo'), 'D. No se deja sin principal un estante con saldo');
InventoryLocations::setMain($db, '312-2', 'A-03X', 'admin', $op(), 'A-03');
ok($locs('312-2')['A-03X'] === 5 && $cell('312-2', 3) === 'A-03X', 'D. Corregir el nombre de la principal conserva su saldo');

// ── E. SYS después del conteo: conciliar ──
$rows = fn(int $id) => $db->query("SELECT sku, status, note FROM inventory_load_rows WHERE load_id = $id")->fetchAll(PDO::FETCH_ASSOC);
$s1 = InventoryLoad::preview($db, $sys(['312-2' => 12]), 's1.xlsx', str_repeat('b', 64), '2027-01-01 08:00:00', 'admin');
ok($rows($s1)[0]['status'] === 'revisar' && str_contains($rows($s1)[0]['note'], 'Conteo físico'), 'E. SYS posterior que vuelve a decir 12: queda por revisar hasta conciliar');
$s0 = InventoryLoad::preview($db, $sys(['312-2' => 12]), 's0.xlsx', str_repeat('c', 64), '2026-12-01 08:00:00', 'admin');
ok($rows($s0)[0]['status'] === 'revisar', 'E. SYS anterior al conteo: se omite (corte más reciente)');
$s2 = InventoryLoad::preview($db, $sys(['312-2' => 10, '312-3' => 4, 'Z-9' => 4]), 's2.xlsx', str_repeat('d', 64), '2027-01-01 09:00:00', 'admin');
$reconciled = fn() => $db->query("SELECT reconciled_at FROM inventory_count_items WHERE sku = '312-2'")->fetchColumn();
$sx = array_column($rows($s2), 'status', 'sku');
// Hallazgo 4: la vista previa no concilia; solo una carga aplicada y confirmada
ok($reconciled() === null && isset(InventoryLoad::countHolds($db)['312-2']), 'H4. Ver la vista previa de SYS no concilia nada');
InventoryLoad::apply($db, $s2);
ok($reconciled() !== null && array_keys(InventoryLoad::countHolds($db)) === ['312-3'], 'E. SYS aplicado con la misma cantidad (10): conciliado solo');
ok($sx['312-3'] === 'revisar' && $sx['Z-9'] === 'cambio', 'E. 312-3 (contado 5, SYS dice 4) por revisar; los códigos no contados siguen normales');
InventoryCount::reconcile($db, 1, '312-3', 'SYS ajustado con nota 123', 'admin');
ok(InventoryLoad::countHolds($db) === [], 'E. Conciliar a mano libera el código');

// ── F. Casos que no escriben ──
$reset(['X-1' => [4, 'A'], 'X-2' => [6, 'A'], 'X-3' => [2, 'A']]);
InventoryLocations::addExtra($db, 'X-1', 'B', 'admin', $op());
$c = InventoryCount::open($db, 'Zona F', 'Ana', 'admin');
InventoryCount::capture($db, $c, $op(), 'X-1', 'A', 4, 'normal', 'admin');                  // falta B
InventoryCount::capture($db, $c, $op(), 'X-2', 'A', null, 'dudosa', 'admin');               // variante dudosa
InventoryCount::capture($db, $c, $op(), 'X-3', 'A', 2, 'normal', 'admin');
$db->exec("UPDATE products SET stock = 1 WHERE sku = 'X-3'");                                // venta/SYS durante el conteo
InventoryCount::close($db, $c);
$r = InventoryCount::approve($db, $c, ['X-1', 'X-2', 'X-3'], [], 'admin');
ok(!$r['approved'] && $r['load'] === 0 && count($r['skipped']) === 3 && $writes === 0, 'F. Cobertura parcial, variante dudosa y Master cambiado: cero escrituras');
ok(InventoryCount::separate($db, $c, ['X-2'], 'Revisar color con compras', 'admin') === 1, 'F. Separar deja registro');
ok(str_contains(InventoryCount::csv($db, $c), 'Variante dudosa'), 'F. CSV del conteo con marcas y bloqueos');

// ── G. Revertir un conteo aplicado (misma reversión de SYS) ──
$reset(['R-1' => [9, 'A']]);
$c = InventoryCount::open($db, 'Zona G', 'Ana', 'admin');
InventoryCount::capture($db, $c, $op(), 'R-1', 'A', 9, 'normal', 'admin');
InventoryCount::capture($db, $c, $op(), 'R-1', 'A', 9, 'normal', 'admin');
$db->exec("UPDATE inventory_count_lines SET qty = 8"); // prueba: 8 contadas dos veces
InventoryCount::close($db, $c);
$r = InventoryCount::approve($db, $c, ['R-1'], ['R-1' => 'Faltante'], 'admin');
InventoryLoad::apply($db, $r['load']);
$back = InventoryLoad::revert($db, $r['load']);
ok($cell('R-1') === 9 && !$back['skipped'] && $status($r['load']) === 'revertida', 'G. Revertir la carga del conteo devuelve el valor exacto anterior');
putenv('KINO_CONTEO_APLICAR');

// ── H. Hallazgos de la auditoría del PR #283 ──
$count = function (array $master, array $qty) use ($db, $reset, $op) {
    $reset($master);
    $c = InventoryCount::open($db, 'Zona H', 'Ana', 'admin');
    foreach ($qty as $sku => $n) for ($i = 0; $i < 2; $i++) InventoryCount::capture($db, $c, $op(), $sku, 'A', $n, 'normal', 'admin');
    InventoryCount::close($db, $c);
    return $c;
};
$n = fn(string $sql) => (int) $db->query($sql)->fetchColumn();
$approvedRows = fn() => $n("SELECT COUNT(*) FROM inventory_count_items WHERE decision = 'aprobado'");

// H1: la Hoja master cambió (el visor aún no lo sabe): se compara contra la cantidad original del conteo
$c = $count(['H-1' => [12, 'A']], ['H-1' => 10]);
$hoja[1][2] = 11;
$r = InventoryCount::approve($db, $c, ['H-1'], ['H-1' => 'm'], 'admin');
ok(!$r['approved'] && $r['load'] === 0 && str_contains($r['skipped'][0], 'volver a contar') && $approvedRows() === 0 && $n("SELECT COUNT(*) FROM inventory_loads") === 0,
    'H1. Master pasó de 12 a 11 después del conteo: no se aprueba ni se crea carga');

// H2: fallo a mitad de la aprobación → no queda carga, decisión, reparto ni historial
$c = $count(['H-1' => [12, 'A'], 'H-2' => [5, 'A']], ['H-1' => 10, 'H-2' => 4]);
$db->exec("CREATE TRIGGER falla_h2 BEFORE INSERT ON inventory_moves FOR EACH ROW BEGIN IF NEW.kind = 'aprobado' AND NEW.sku = 'H-2' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fallo simulado'; END IF; END");
$failed = $fails(fn() => InventoryCount::approve($db, $c, ['H-1', 'H-2'], ['H-1' => 'm', 'H-2' => 'm'], 'admin'), 'fallo simulado');
$db->exec("DROP TRIGGER falla_h2");
ok($failed && $approvedRows() === 0 && $n("SELECT COUNT(*) FROM inventory_loads") === 0 && $n("SELECT COUNT(*) FROM inventory_locations WHERE qty IS NOT NULL") === 0
    && $moves('aprobado') === 0, 'H2. Aprobación y carga son indivisibles: un fallo deshace todo');

// H3: otra aprobación gana después de leer la revisión y antes de guardar (conexión aparte)
$c = $count(['H-1' => [12, 'A']], ['H-1' => 10]);
$other = new PDO('mysql:host=' . env('DB_HOST') . ';dbname=' . env('DB_DATABASE') . ';charset=utf8mb4', env('DB_USERNAME'), env('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$sheetFake = SheetWriter::$transport;
SheetWriter::$transport = function (string $method, string $url, ?array $body) use ($sheetFake, $other, $c) {
    if ($method === 'GET') $other->exec("UPDATE inventory_count_items SET decision = 'aprobado', approved_qty = 10, load_id = 999 WHERE count_id = $c AND decision = ''");
    return $sheetFake($method, $url, $body);
};
$lost = $fails(fn() => InventoryCount::approve($db, $c, ['H-1'], ['H-1' => 'm'], 'admin'), 'otra persona ya decidió');
SheetWriter::$transport = $sheetFake;
ok($lost && $n("SELECT COUNT(*) FROM inventory_loads") === 0 && $n("SELECT load_id FROM inventory_count_items WHERE count_id = $c") === 999,
    'H3. Aprobación simultánea: la segunda no crea carga ni pisa la primera');

// H4b: un SYS visto antes de que el conteo llegara a Master tampoco puede pisarlo al aplicarlo después
$c = $count(['H-1' => [12, 'A']], ['H-1' => 10]);
putenv('KINO_CONTEO_APLICAR=1');
$r = InventoryCount::approve($db, $c, ['H-1'], ['H-1' => 'm'], 'admin');
$old = InventoryLoad::preview($db, $sys(['H-1' => 12]), 'h.xlsx', str_repeat('e', 64), '2027-01-01 08:00:00', 'admin');
InventoryLoad::apply($db, $r['load']);
$x = InventoryLoad::apply($db, $old);
ok(!$x['ok'] && $cell('H-1') === 10 && InventoryLoad::countHolds($db) !== [], 'H4. SYS con otra cantidad no se aplica sobre el conteo ni lo concilia');
putenv('KINO_CONTEO_APLICAR');

// ── I. Segunda revisión de Codex ──
// I1: un traslado entre la revisión y el guardado anula la aprobación; uno durante el guardado espera a que termine
$seed = function () use ($db, $count) {
    $c = $count(['I-1' => [10, 'A']], ['I-1' => 10]);
    $db->exec("INSERT INTO inventory_locations (sku, location, loc_key, qty) VALUES ('I-1', 'A', 'A', 10)");
    return $c;
};
$c = $seed();
$done = false;
SheetWriter::$transport = function (string $method, string $url, ?array $body) use ($sheetFake, $other, &$done) {
    if ($method === 'GET' && !$done) { $done = true; InventoryLocations::transfer($other, 'I-1', 'A', 'B', 2, 'bodega', 'traslado-i1-antes'); }
    return $sheetFake($method, $url, $body);
};
$blocked = $fails(fn() => InventoryCount::approve($db, $c, ['I-1'], [], 'admin'), 'traslado o cambio de estante');
$clean = $approvedRows() === 0 && $n("SELECT COUNT(*) FROM inventory_loads") === 0 && $locs('I-1') === ['A' => 8, 'B' => 2];
$c = $seed();
$child = null;
$code = 'require "config/database.php"; require "src/helpers.php"; require "src/services/InventoryLocations.php"; usleep(800000);'
    . ' InventoryLocations::transfer(getDB(), "I-1", "A", "B", 2, "bodega", "traslado-i1-durante"); echo microtime(true);';
$db->exec("CREATE TRIGGER lenta BEFORE INSERT ON inventory_moves FOR EACH ROW BEGIN IF NEW.kind = 'aprobado' THEN DO SLEEP(2); END IF; END");
SheetWriter::$transport = function (string $method, string $url, ?array $body) use ($sheetFake, $code, &$child, &$pipes) {
    if ($method === 'GET' && !$child) $child = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes, __DIR__ . '/..');
    return $sheetFake($method, $url, $body);
};
$start = microtime(true);
$r = InventoryCount::approve($db, $c, ['I-1'], [], 'admin');
$movedAt = (float) stream_get_contents($pipes[1]);
proc_close($child);
$db->exec("DROP TRIGGER lenta");
SheetWriter::$transport = $sheetFake;
ok($blocked && $clean && $r['approved'] === ['I-1'] && $movedAt - $start >= 2 && $locs('I-1') === ['A' => 8, 'B' => 2],
    'I1. Traslado antes de guardar: no se aprueba; traslado durante la aprobación: espera y se aplica después');

// I2: CONT solo con SKU exacto y solo lo aprobado
$c = $count(['I-2' => [10, 'A']], ['I-2' => 9]);
$hoja[1][0] = 'i-2';
$r = InventoryCount::approve($db, $c, ['I-2'], ['I-2' => 'm'], 'admin');
$exact = !$r['approved'] && str_contains($r['skipped'][0], 'exactamente') && $n("SELECT COUNT(*) FROM inventory_loads") === 0;
$c = $count(['I-3' => [10, 'A'], 'I-4' => [5, '']], ['I-3' => 9]);
putenv('KINO_CONTEO_APLICAR=1');
$r = InventoryCount::approve($db, $c, ['I-3'], ['I-3' => 'm'], 'admin');
$db->exec("INSERT INTO inventory_load_rows (load_id, sku, file_code, status, old_stock, new_stock, old_raw) VALUES ({$r['load']}, 'I-4', 'I-4', 'cambio', 5, 1, '5')");
InventoryLoad::apply($db, $r['load']);
ok($exact && $cell('I-3') === 9 && $cell('I-4') === 5, 'I2. CONT: SKU distinto no se aprueba y una fila no aprobada no se escribe');
putenv('KINO_CONTEO_APLICAR');

echo $fail ? "\n$fail fallas\n" : "\nTodo bien\n";
exit($fail ? 1 : 0);
