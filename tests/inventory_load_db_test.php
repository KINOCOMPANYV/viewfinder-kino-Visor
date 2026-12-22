<?php
/**
 * Regresiones de la auditoría del PR #277: aplicar y revertir contra una base real y una Hoja master simulada.
 * Necesita una base de PRUEBAS vacía y desechable (borra tablas):
 *   KINO_TEST_DB=1 DB_HOST=127.0.0.1 DB_DATABASE=kino_test DB_USERNAME=... DB_PASSWORD=... php tests/inventory_load_db_test.php
 */
if (getenv('KINO_TEST_DB') !== '1' || !str_contains((string) getenv('DB_DATABASE'), 'test')) { echo "SALTADA (sin base de pruebas)\n"; exit(0); }
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/InventoryLoad.php';

$db = getDB();
$db->exec("DROP TABLE IF EXISTS products, inventory_loads, inventory_load_rows, inventory_sku_cuts");
$db->exec("CREATE TABLE products (id INT AUTO_INCREMENT PRIMARY KEY, sku VARCHAR(100) UNIQUE, stock INT NOT NULL DEFAULT 0, sys_stock INT NULL,
    sys_price DECIMAL(14,2) NULL, price_suggested DECIMAL(14,2) NULL, in_sheet TINYINT NOT NULL DEFAULT 1, sheet_hash VARCHAR(64) NULL) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); // como en producción puede diferir de las tablas nuevas
foreach (preg_split('/;\s*$/m', preg_replace('/^--.*$/m', '', (string) file_get_contents(__DIR__ . '/../migrations/043_inventory_loads.sql'))) as $sql) if (trim($sql) !== '') $db->exec($sql);

$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }

// Hoja simulada. $hook permite meter un cambio ajeno o un fallo en un momento exacto.
$hoja = []; $writes = 0; $reads = 0; $hook = null;
SheetWriter::$transport = function (string $method, string $url, ?array $body) use (&$hoja, &$writes, &$reads, &$hook) {
    if ($hook) $hook($method, $reads);
    if ($method === 'BACKUP') return [];
    if (str_contains($url, 'fields=sheets')) return ['sheets' => [['properties' => ['sheetId' => 0, 'title' => 'Master']]]];
    if ($method === 'GET') { $reads++; return ['values' => $hoja]; }
    foreach ($body['data'] as $d) {
        preg_match('/!([A-Z])(\d+)$/', $d['range'], $m);
        $hoja[$m[2] - 1][ord($m[1]) - 65] = $d['values'][0][0];
        $writes++;
    }
    return [];
};
$reset = function (array $stock) use ($db, &$hoja, &$writes, &$hook) {
    foreach (['products', 'inventory_loads', 'inventory_load_rows', 'inventory_sku_cuts'] as $t) $db->exec("DELETE FROM $t");
    $hoja = [['SKU', 'PRICE', 'STOCK']];
    foreach ($stock as $sku => $n) {
        $hoja[] = [$sku, 100, $n];
        $db->prepare("INSERT INTO products (sku, stock, sys_price, price_suggested) VALUES (?, ?, 100, 200)")->execute([$sku, (int) $n]);
    }
    $writes = 0; $hook = null;
};
$kyte = fn(array $stock) => array_merge([['Nombre*', 'Código', 'Stock actual']], array_map(fn($k, $v) => ['x', $k, $v], array_keys($stock), $stock));
$sys = fn(array $stock) => array_merge([['Artículo', 'Exist. unidades', 'Precio']], array_map(fn($k, $v) => [$k, $v, '999'], array_keys($stock), $stock));
$prev = function (array $rows, string $hash, string $cut = '2026-12-20 08:00:00') use ($db) { return InventoryLoad::preview($db, $rows, 'a.xlsx', str_pad($hash, 64, '0'), $cut, 'admin'); };
$cell = function (string $sku) use (&$hoja) { foreach ($hoja as $r) if ($r[0] === $sku) return $r[2]; return null; };
$stockDb = fn(string $sku) => $db->query("SELECT stock FROM products WHERE sku = " . $db->quote($sku))->fetchColumn();
$status = fn(int $id) => InventoryLoad::load($db, $id)['status'];
$fails = function (callable $f): bool { try { $f(); return false; } catch (Throwable $e) { return true; } };

// 1. Ediciones simultáneas: el cambio ajeno llega durante la aplicación (antes de la última lectura)
foreach (['BACKUP' => 'al respaldar', 'GET' => 'antes de la última lectura'] as $moment => $label) {
    $reset(['A-1' => 5]);
    $id = $prev($kyte(['A-1' => 8]), 'c' . $moment);
    $seen = 0;
    $hook = function (string $method) use (&$hoja, &$seen, $moment) {
        if ($method === 'BACKUP' && $moment === 'BACKUP') $hoja[1][2] = 99;
        if ($method === 'BACKUP') $seen = 1;
        elseif ($seen && $method === 'GET' && $moment === 'GET') $hoja[1][2] = 99;
    };
    $r = InventoryLoad::apply($db, $id);
    ok(!$r['ok'] && $cell('A-1') === 99 && $writes === 0 && $status($id) === 'revision', "1. Cambio ajeno $label: no se pisa");
}

// 2. Reversión: exacta cuando puede y nunca «completa» si algo quedó sin restaurar
$reset(['A-1' => 5, 'B-1' => '']);
$id = $prev($kyte(['A-1' => 8, 'B-1' => 2]), 'r1');
InventoryLoad::apply($db, $id);
$r = InventoryLoad::revert($db, $id);
ok($cell('A-1') === 5 && $cell('B-1') === '' && !$r['skipped'] && $status($id) === 'revertida', '2. Revertir devuelve el contenido exacto (también el vacío)');
$reset(['A-1' => 5, 'B-1' => 3]);
$id = $prev($kyte(['A-1' => 8, 'B-1' => 2]), 'r2');
InventoryLoad::apply($db, $id);
$hook = function (string $method) { if ($method === 'POST') throw new RuntimeException('Google falló'); };
ok($fails(fn() => InventoryLoad::revert($db, $id)) && $status($id) === 'aplicada', '2. Si falla la restauración no se informa éxito');
$hook = null;
$hoja[1][2] = 40;
$r = InventoryLoad::revert($db, $id);
ok(count($r['skipped']) === 1 && $status($id) === 'parcial' && $cell('A-1') === 40 && $cell('B-1') === 3, '2. Con un cambio posterior queda «revertida en parte»');
$hoja[1][2] = 8;
InventoryLoad::revert($db, $id);
ok($cell('A-1') === 5 && $status($id) === 'revertida', '2. Se puede reintentar hasta completarla');
$reset(['A-1' => 5]);
$id = $prev($kyte(['A-1' => 8]), 'r3');
$hook = function (string $method) use (&$hoja) { if ($method === 'POST') { $hoja[1][2] = 8; throw new RuntimeException('se cayó después de escribir'); } };
$r = InventoryLoad::apply($db, $id);
$hook = null;
ok(!$r['ok'] && $status($id) === 'incompleta' && (int) $stockDb('A-1') === 8, '2. Envío que escribe y luego falla: se confirma releyendo');
$r = InventoryLoad::revert($db, $id);
ok($cell('A-1') === 8 && count($r['skipped']) === 1 && $status($id) === 'parcial', '2. Y sin respuesta de Google no se revierte solo: se avisa');

// 3. Solo Drive: fuera de la Hoja master no se actualiza
$reset(['A-1' => 5]);
$db->exec("INSERT INTO products (sku, stock, sys_stock, in_sheet) VALUES ('SOLO-1', 0, 2, 0)");
$id = $prev($kyte(['A-1' => 6, 'SOLO-1' => 11]), 's1');
InventoryLoad::apply($db, $id);
ok((int) $db->query("SELECT sys_stock FROM products WHERE sku = 'SOLO-1'")->fetchColumn() === 2
    && $db->query("SELECT " . stockSql() . " FROM products WHERE sku = 'SOLO-1'")->fetchColumn() === null, '3. Solo Drive no cambia ni muestra stock sin Master');

// 4. SYS no toca precios
$reset(['A-1' => 5]);
$id = $prev($sys(['A-1' => 9]), 'p1');
InventoryLoad::apply($db, $id);
$p = $db->query("SELECT sys_price, price_suggested FROM products WHERE sku = 'A-1'")->fetch(PDO::FETCH_NUM);
ok($hoja[1][1] === 100 && (float) $p[0] === 100.0 && (float) $p[1] === 200.0 && $cell('A-1') === 9, '4. SYS cambia stock y ningún precio');

// 5. Dos vistas previas del mismo archivo
$reset(['A-1' => 5]);
$a = $prev($kyte(['A-1' => 8]), 'd1');
$b = $prev($kyte(['A-1' => 8]), 'd1', '2026-12-20 09:00:00');
ok($a !== $b && $fails(fn() => InventoryLoad::apply($db, $a)), '5. La vista previa anterior ya no se puede aplicar');
InventoryLoad::apply($db, $b);
ok($fails(fn() => InventoryLoad::apply($db, $b)) && $prev($kyte(['A-1' => 8]), 'd1') === $b && $writes === 1, '5. El mismo archivo no se aplica dos veces');
$db->exec("UPDATE inventory_loads SET status = 'revision' WHERE id = $a");
ok($fails(fn() => InventoryLoad::apply($db, $a)), '5. Ni siquiera forzando dos vistas previas abiertas');

// 6. Repetidos idénticos
$reset(['A-1' => 5]);
$id = $prev(array_merge($kyte(['A-1' => 8]), [['x', 'A-1', 8]]), 'i1');
InventoryLoad::apply($db, $id);
ok($cell('A-1') === 5 && $writes === 0, '6. Código repetido idéntico: por revisar');

// 7. Sin respaldo no se escribe, ni una sola celda
$reset(['A-1' => 5]);
$id = $prev($kyte(['A-1' => 8]), 'b1');
$hook = function (string $method) { if ($method === 'BACKUP') throw new RuntimeException('Drive no respondió'); };
ok($fails(fn() => InventoryLoad::apply($db, $id)) && $cell('A-1') === 5 && $status($id) === 'revision', '7. Carga de una celda sin respaldo: no escribe');

// Corte: un archivo más viejo, preparado antes, no pisa uno más nuevo aplicado después
$reset(['A-1' => 5]);
$old = $prev($kyte(['A-1' => 1]), 'old', '2026-12-18 08:00:00');
$new = $prev($kyte(['A-1' => 8]), 'new', '2026-12-20 08:00:00');
InventoryLoad::apply($db, $new);
ok(!InventoryLoad::apply($db, $old)['ok'] && $cell('A-1') === 8 && (int) $stockDb('A-1') === 8, 'Corte: la vista previa vieja se detiene');

// Segunda auditoría
// A. Dos archivos con la misma fecha de corte, ambas vistas previas preparadas (en los dos órdenes)
foreach ([[8, 5], [5, 8]] as [$x, $y]) {
    $reset(['A-1' => 5]);
    $a = $prev($kyte(['A-1' => $x]), "same$x");
    $b = $prev($kyte(['A-1' => $y]), "same$y");
    InventoryLoad::apply($db, $a);
    ok(!InventoryLoad::apply($db, $b)['ok'] && $cell('A-1') === $x, "A. Mismo corte, $x y luego $y: la segunda se detiene");
}

// B. El código cambia de mayúsculas entre cargas: la antigua no pisa
$reset(['ab-1' => 5]);
InventoryLoad::apply($db, $prev($kyte(['ab-1' => 8]), 'm1'));
$hoja[1][0] = 'AB-1';
$id = $prev($kyte(['AB-1' => 1]), 'm2', '2026-12-18 08:00:00');
InventoryLoad::apply($db, $id);
ok($cell('AB-1') === 8, 'B. Cambio de mayúsculas: el corte viejo no pisa');

// C. Más de 2.000 celdas: un solo envío
$many = [];
for ($i = 1; $i <= 2500; $i++) $many["C-$i"] = 1;
$reset($many);
$id = $prev($kyte(array_map(fn() => 2, $many)), 'big');
$posts = 0;
$hook = function (string $method) use (&$posts) { if ($method === 'POST') $posts++; };
InventoryLoad::apply($db, $id);
ok($posts === 1 && $writes === 2500, 'C. 2.500 celdas van en un solo envío');

// D. Envío fallido y luego otra persona cambia la celda: revertir no la toca
$reset(['A-1' => 5]);
$id = $prev($kyte(['A-1' => 8]), 'f1');
$hook = function (string $method) { if ($method === 'POST') throw new RuntimeException('Google falló'); };
$r = InventoryLoad::apply($db, $id);
$hook = null;
$hoja[1][2] = 8;
ok(!$r['ok'] && $status($id) === 'revision' && $fails(fn() => InventoryLoad::revert($db, $id)) && $cell('A-1') === 8, 'D. Envío fallido: no hay nada que revertir y no se pisa a nadie');
// D2. Se cae todo (no se puede ni releer) y la celda aparece con el valor nuevo: no se restaura sola
$reset(['A-1' => 5]);
$id = $prev($kyte(['A-1' => 8]), 'f2');
$down = false;
$hook = function (string $method) use (&$down) { if ($method === 'POST') $down = true; if ($down && $method !== 'BACKUP') throw new RuntimeException('sin conexión'); };
$fails(fn() => InventoryLoad::apply($db, $id));
$hook = null;
$hoja[1][2] = 8;
$r = InventoryLoad::revert($db, $id);
ok($cell('A-1') === 8 && count($r['skipped']) === 1 && $status($id) === 'parcial', 'D. Sin confirmación: se avisa para revisar a mano');
ok($prev($kyte(['A-1' => 8]), 'f2') === $id && $fails(fn() => InventoryLoad::apply($db, $id)) && $cell('A-1') === 8, 'D. Subir de nuevo el archivo no cambia nada');

// E. Aparece un duplicado con otras mayúsculas entre la vista previa y aplicar
$reset(['ab-1' => 5]);
$id = $prev($kyte(['ab-1' => 8]), 'e1');
$hoja[] = ['AB-1', 100, 3];
ok(!InventoryLoad::apply($db, $id)['ok'] && $cell('ab-1') === 5 && $writes === 0, 'E. Duplicado nuevo con otra capitalización: se detiene');

// Tercera auditoría
// F. Se interrumpe antes del envío y alguien escribe a mano el mismo valor: no es de la carga
$reset(['A-1' => 5]);
$id = $prev($kyte(['A-1' => 8]), 'g1');
$seen = false;
$hook = function (string $method) use (&$seen, &$hoja) {
    if ($method === 'BACKUP') $seen = true;
    elseif ($seen && $method === 'GET') { $seen = false; $hoja[1][2] = 8; throw new RuntimeException('se cortó antes de enviar'); }
};
$threw = $fails(fn() => InventoryLoad::apply($db, $id));
$hook = null;
ok($threw && $writes === 0 && $status($id) === 'revision' && $fails(fn() => InventoryLoad::revert($db, $id)) && $cell('A-1') === 8, 'F. Interrupción antes del envío: el cambio ajeno se conserva');

// G. Aparece un duplicado durante el envío: no se informa éxito
$reset(['A-1' => 5]);
$id = $prev($kyte(['A-1' => 8]), 'g2');
$hook = function (string $method) use (&$hoja) { if ($method === 'POST') $hoja[] = ['a-1', 100, 3]; };
$r = InventoryLoad::apply($db, $id);
$hook = null;
ok(!$r['ok'] && $r['applied'] === 0 && $status($id) === 'incompleta' && (int) $stockDb('A-1') === 5, 'G. Duplicado durante el envío: avisa y no toca el visor');

// H. Está en la Hoja master pero no en el visor
$reset(['A-1' => 5, 'B-1' => 5]);
$db->exec("DELETE FROM products WHERE sku = 'B-1'");
$r = InventoryLoad::apply($db, $prev($kyte(['A-1' => 8, 'B-1' => 9]), 'g3'));
ok($r['missing'] === ['B-1'] && $cell('B-1') === 9 && (int) $stockDb('A-1') === 8, 'H. Falta en el visor: se informa, no se da por actualizado');

// Cuarta auditoría (22 dic 2026)
// I. Duplicado durante la escritura y reintento: nunca «aplicada» mientras siga la inconsistencia
$cutOf = fn(string $k) => $db->query("SELECT CONCAT(cut_at, '/', load_id) FROM inventory_sku_cuts WHERE sku = " . $db->quote(InventoryImport::exactKey($k)))->fetchColumn();
$dupDuring = function (string $sku, $value) use (&$hoja, &$hook) {
    $hook = function (string $method) use (&$hoja, $sku, $value) { if ($method === 'POST') $hoja[] = [$sku, 100, $value]; };
};
foreach (['otra capitalización' => 'a-1', 'mismo texto' => 'A-1'] as $label => $dupSku) {
    $reset(['A-1' => 4]);
    $first = $prev($kyte(['A-1' => 5]), 'i0', '2026-12-10 08:00:00');
    InventoryLoad::apply($db, $first);
    $before = $cutOf('A-1');
    $id = $prev($kyte(['A-1' => 8]), 'i1' . $dupSku);
    $older = $prev($kyte(['A-1' => 2]), 'i2' . $dupSku, '2026-12-15 08:00:00');
    $dupDuring($dupSku, 3);
    $r = InventoryLoad::apply($db, $id);
    $hook = null;
    ok(!$r['ok'] && $status($id) === 'incompleta' && (int) $stockDb('A-1') === 5 && $cutOf('A-1') === $before, "I ($label). Duplicado durante el envío: incompleta, visor y corte anterior intactos");
    $w = $writes;
    $r = InventoryLoad::apply($db, $id);
    ok(!$r['ok'] && $r['diffs'] && $status($id) === 'incompleta' && (int) $stockDb('A-1') === 5 && $cutOf('A-1') === $before && $writes === $w, "I ($label). Reintentar con el duplicado: sigue incompleta");
    $r = InventoryLoad::revert($db, $id);
    ok($r['skipped'] && $status($id) === 'parcial' && $writes === $w && $cutOf('A-1') === $before, "I ($label). Revertir con el duplicado: no toca nada y lo dice");
    $db->exec("UPDATE inventory_loads SET status = 'incompleta' WHERE id = $id");
    array_pop($hoja); // el administrador quita la fila repetida
    ok(!InventoryLoad::apply($db, $older)['ok'] && $cell('A-1') === 8, "I ($label). Mientras está pendiente, un archivo más viejo no la pisa");
    $r = InventoryLoad::apply($db, $id);
    ok($r['ok'] && $status($id) === 'aplicada' && (int) $stockDb('A-1') === 8 && $cutOf('A-1') === "2026-12-20 08:00:00/$id" && $writes === $w, "I ($label). Corregida la hoja, reintentar la completa sin reescribir");
    InventoryLoad::revert($db, $id);
    ok($cell('A-1') === 5 && (int) $stockDb('A-1') === 5 && $cutOf('A-1') === $before && $status($id) === 'revertida', "I ($label). Y revertirla devuelve celda, visor y corte anterior");
}

// J. Pendiente y resuelto el duplicado: se puede revertir sin reintentar antes
$reset(['A-1' => 5]);
$id = $prev($kyte(['A-1' => 8]), 'j1');
$dupDuring('a-1', 3);
InventoryLoad::apply($db, $id);
$hook = null;
array_pop($hoja);
$r = InventoryLoad::revert($db, $id);
ok(!$r['skipped'] && $cell('A-1') === 5 && $status($id) === 'revertida' && $cutOf('A-1') === false, 'J. Revertir lo pendiente devuelve la celda');

// K. Aparece una fórmula después de una escritura dudosa: tampoco se da por aplicada
$reset(['A-1' => 5]);
$id = $prev($kyte(['A-1' => 8]), 'k1');
$n = 0;
$hook = function (string $method) use (&$hoja, &$n, &$writes) { if ($method === 'GET' && $writes && !$n++) $hoja[1][2] = '=4+4'; };
$r = InventoryLoad::apply($db, $id);
$hook = null;
ok(!$r['ok'] && $status($id) === 'incompleta' && (int) $stockDb('A-1') === 5 && !InventoryLoad::apply($db, $id)['ok'] && $status($id) === 'incompleta', 'K. Fórmula en la celda: incompleta también al reintentar');

// L. Estados Hoja master / visor
$reset(['A-1' => 5]);
$db->exec("DELETE FROM products");
$id = $prev($kyte(['A-1' => 8]), 'l1');
InventoryLoad::apply($db, $id);
ok($status($id) === 'pendiente' && $prev($kyte(['A-1' => 8]), 'l1') === $id && $fails(fn() => InventoryLoad::apply($db, $id)), 'L. Cero en el visor: pendiente de sincronización, no «aplicada» (y no se repite)');
InventoryLoad::syncState($db);
ok($status($id) === 'pendiente', 'L. Sigue pendiente mientras no llegue al visor');
$db->exec("ALTER TABLE products MODIFY stock INT NULL");
$db->exec("INSERT INTO products (sku, stock) VALUES ('A-1', 3)"); // está en el visor, con otra cantidad
InventoryLoad::syncState($db);
ok($status($id) === 'pendiente', 'L. Master 8 y visor 3: sigue pendiente');
$db->exec("UPDATE products SET stock = NULL WHERE sku = 'A-1'");
InventoryLoad::syncState($db);
ok($status($id) === 'pendiente', 'L. Stock sin dato en el visor: sigue pendiente');
$db->exec("UPDATE products SET stock = 8 WHERE sku = 'A-1'"); // sincronizar la hoja
InventoryLoad::syncState($db);
ok($status($id) === 'aplicada' && $db->query("SELECT note FROM inventory_load_rows WHERE load_id = $id")->fetchColumn() === '', 'L. Tras sincronizar pasa a «aplicada»');
$reset(['A-1' => 5]);
$db->exec("DELETE FROM products");
$id = $prev($kyte(['A-1' => 8]), 'l2');
InventoryLoad::apply($db, $id);
InventoryLoad::revert($db, $id);
ok($cell('A-1') === 5 && $status($id) === 'revertida', 'L. Una pendiente de sincronizar se puede revertir');

// M. Variantes independientes y vacío ≠ 0
$reset(['A-1' => 5, 'A-2' => 7, 'B-1' => '', 'C-1' => 0, 'D-1' => 3]);
$id = $prev($kyte(['A-1' => 0, 'B-1' => 0, 'C-1' => '', 'D-1' => '']), 'm1');
InventoryLoad::apply($db, $id);
ok($cell('A-1') === 0 && $cell('A-2') === 7 && (int) $stockDb('A-2') === 7, 'M. Agotar una variante no toca las otras');
ok($cell('B-1') === 0 && $cell('C-1') === 0 && $cell('D-1') === 3, 'M. Vacío en el archivo no es 0; vacío en la hoja sí se llena con 0');
InventoryLoad::revert($db, $id);
ok($cell('B-1') === '' && $cell('C-1') === 0 && $cell('A-1') === 5, 'M. Al revertir, el vacío vuelve a vacío y el 0 sigue 0');

echo $fail ? "\n$fail fallas\n" : "\nTodo bien\n";
exit($fail ? 1 : 0);
