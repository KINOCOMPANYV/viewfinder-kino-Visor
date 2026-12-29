<?php
/**
 * Fase 3 contra una base real: pedido normal, faltante, dos vendedores a la vez, reintento, edición, bodega, facturación,
 * despacho parcial, cancelación y conciliación con SYS. Necesita una base de PRUEBAS desechable (borra TODAS sus tablas):
 *   KINO_TEST_DB=1 DB_HOST=127.0.0.1 DB_DATABASE=kino_test DB_USERNAME=... DB_PASSWORD=... php tests/orders_db_test.php
 */
if (getenv('KINO_TEST_DB') !== '1' || !str_contains((string) getenv('DB_DATABASE'), 'test')) { echo "SALTADA (sin base de pruebas)\n"; exit(0); }
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/Orders.php';
require __DIR__ . '/../src/services/InventoryLoad.php';

$db = getDB();
$full = ['role' => 'basico', 'edit' => true, 'cancel' => true, 'invoice' => true, 'others' => false, 'see' => true, 'max_disc' => 10];
$ana = ['id' => 1, 'name' => 'Ana'] + $full;
$beto = ['id' => 2, 'name' => 'Beto'] + $full;
$admin = ['id' => 0, 'name' => 'admin', 'role' => 'dev'];
$op = fn() => bin2hex(random_bytes(12));

if (($argv[1] ?? '') === 'vendedor') { // proceso hijo de la prueba de la última unidad
    while (microtime(true) < (float) $argv[4]) usleep(1000);
    try {
        Orders::save($db, ['op' => $op(), 'confirm' => true, 'customer_id' => (int) $argv[3], 'items' => [['code' => 'ULT-1', 'qty' => 1]]], (int) $argv[2] === 1 ? $ana : $beto);
        echo 'OK';
    } catch (OrderError $e) { echo 'NO'; }
    exit;
}

$db->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) $db->exec("DROP TABLE `$t`");
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../migrate.php') . ' > /dev/null', $rc);

$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }
$err = function (callable $f, string $needle = ''): bool { try { $f(); return false; } catch (OrderError $e) { return $needle === '' || str_contains($e->getMessage(), $needle); } };
$ins = $db->prepare('INSERT INTO products (sku, name, price_suggested, stock, in_sheet, archived) VALUES (?, ?, ?, ?, 1, 0)');
foreach (['312-2' => 12, '312-3' => 5, 'ULT-1' => 1, 'CERO' => 0, 'SIN' => null] as $sku => $stock) $ins->execute([$sku, "Reloj $sku", 100000, $stock]);
$n = fn(string $sql) => (int) $db->query($sql)->fetchColumn();
$held = fn(string $sku, string $st) => $n("SELECT COALESCE(SUM(qty),0) FROM stock_commits WHERE sku = " . $db->quote($sku) . " AND status = '$st'");

$c = Orders::saveCustomer($db, ['name' => 'Carlos', 'phone' => '+57 300 111 2233'], $ana);
ok($err(fn() => Orders::saveCustomer($db, ['name' => 'Otro', 'phone' => '3001112233'], $beto), 'Carlos'), 'un teléfono no se duplica');
ok(count(Orders::customers($db, '1112233')) === 1 && count(Orders::customers($db, 'carl')) === 1, 'busca por nombre o teléfono');
$base = fn(array $items, array $more = []) => $more + ['op' => $op(), 'confirm' => true, 'customer_id' => $c['id'], 'items' => $items];
$line = fn(string $code, int $qty) => ['code' => $code, 'qty' => $qty];

ok($err(fn() => Orders::save($db, $base([$line('312-2', 1)]), $ana), 'sin stock confirmado'), 'sin lectura reciente de la Hoja master no se confirma');
recordSyncStatus($db, 'hoja', true, 'prueba');

$draft = Orders::save($db, $base([$line('CERO', 2)], ['confirm' => false]), $ana);
ok($draft['state'] === 'borrador' && $n('SELECT COUNT(*) FROM stock_commits') === 0 && $n('SELECT COUNT(*) FROM warehouse_orders') === 0, 'borrador: sin reserva ni bodega');
ok($err(fn() => Orders::get($db, $draft['id'], $beto)) && Orders::get($db, $draft['id'], $admin)['id'] === $draft['id'], 'borrador ajeno: solo su autor y el admin');
ok($err(fn() => Orders::save($db, $base([$line('CERO', 1)]), $ana), 'agotado') && $err(fn() => Orders::save($db, $base([$line('SIN', 1)]), $ana), 'sin stock')
    && $err(fn() => Orders::save($db, $base([$line('312-3', 6)]), $ana), 'solo hay 5') && $err(fn() => Orders::save($db, $base([$line('NOPE', 1)]), $ana), 'catálogo'), 'agotado, sin dato, faltante e inexistente se rechazan');
ok($err(fn() => Orders::save($db, $base([$line('312-2', 1)], ['disc' => 11]), $ana), 'descuento'), 'vendedor: descuento máximo 10 %');

$in = $base([$line('312-2', 3), $line('312-3', 1)], ['disc' => 10, 'delivery' => 12000, 'deposit' => 100000, 'items_price' => 1]);
$o = Orders::save($db, $in, $ana);
ok($o['state'] === 'por alistar' && $o['total'] === 372000 && $o['balance'] === 272000 && $o['number'] === sprintf('P-%05d', $o['id']), 'confirmado: total, saldo y número del servidor');
$again = Orders::save($db, $in, $ana);
ok($again['id'] === $o['id'] && $n("SELECT COUNT(*) FROM orders WHERE stage = 'confirmado'") === 1 && $held('312-2', 'reservado') === 3, 'reintento: mismo pedido, sin doble reserva');
ok($n('SELECT stock FROM products WHERE sku = "312-2"') === 12, 'STOCK no cambia');
ok(Orders::preview($db, [$line('312-2', 10)])[0]['available'] === 9, 'la reserva resta disponibilidad');

ok($err(fn() => Orders::save($db, $base([$line('312-2', 4)], ['id' => $o['id'], 'version' => 0]), $ana), 'Otra persona'), 'edición con versión vieja: conflicto');
$mine = fn(array $u) => $err(fn() => Orders::save($db, $base([$line('312-2', 3)], ['id' => $o['id'], 'version' => $o['version']]), $u), 'solo modifica sus propios');
ok($mine($beto) && $err(fn() => Orders::cancel($db, $o['id'], 'm', $op(), $beto), 'solo modifica') && !Orders::get($db, $o['id'], $beto)['editable'] && !Orders::get($db, $o['id'], $beto)['manage'], 'pedido ajeno: ni editar ni cancelar');
$ciego = ['see' => false] + $beto;
ok($err(fn() => Orders::get($db, $o['id'], $ciego), 'no existe') && !in_array($o['id'], array_column(Orders::all($db, $ciego), 'id'), true)
    && in_array($o['id'], array_column(Orders::all($db, $beto), 'id'), true), 'sin «ver transacciones de otros»: el pedido ajeno no sale');
ok(!Orders::managesId($db, $o['id'], $beto) && Orders::managesId($db, $o['id'], $ana) && Orders::managesId($db, $o['id'], $admin) && Orders::managesId($db, $o['id'], ['others' => true] + $beto), 'bodega por sesión: propio, permiso de ajenos o admin');
$g = Orders::save($db, $base([$line('312-3', 1)], ['id' => null]), $ana);
$g = Orders::save($db, $base([$line('312-3', 2)], ['id' => $g['id'], 'version' => $g['version']]), ['others' => true] + $beto);
$g = Orders::save($db, $base([$line('312-3', 1)], ['id' => $g['id'], 'version' => $g['version']]), $admin);
ok(Orders::cancel($db, $g['id'], 'prueba', $op(), ['others' => true] + $beto)['state'] === 'cancelado', 'con permiso de ajenos o admin sí se gestiona');
$o = Orders::save($db, $base([$line('312-2', 10), $line('312-3', 1)], ['id' => $o['id'], 'version' => $o['version']]), $ana);
ok($held('312-2', 'reservado') === 10 && $n('SELECT COUNT(*) FROM warehouse_orders WHERE deleted_at IS NULL') === 1, 'editar reemplaza la reserva y conserva un solo pedido de bodega');

$clientes = [1, 2];
$at = microtime(true) + 0.6;
$procs = [];
foreach ($clientes as $v) $procs[] = [proc_open([PHP_BINARY, __FILE__, 'vendedor', (string) $v, (string) $c['id'], (string) $at], [1 => ['pipe', 'w']], $pipes), $pipes[1]];
$res = [];
foreach ($procs as [$p, $pipe]) { $res[] = stream_get_contents($pipe); proc_close($p); }
sort($res);
ok($res === ['NO', 'OK'] && $held('ULT-1', 'reservado') === 1, 'dos vendedores a la vez por la última unidad: solo uno (' . implode(',', $res) . ')');

// Bodega: alista 8 de 10 y finaliza (mismo efecto que el guardado del controlador)
$wid = $o['warehouse'];
$pick = fn(array $lines) => $db->prepare("UPDATE warehouse_orders SET lines_json = ?, status = 'listo' WHERE id = ?")->execute([json_encode($lines), $wid]);
$pick([['code' => '312-2', 'qty' => 8], ['code' => '312-3', 'qty' => 1], ['code' => 'CERO', 'qty' => 1]]);
ok($err(fn() => Orders::save($db, $base([$line('312-2', 1)], ['id' => $o['id'], 'version' => $o['version']]), $ana), 'Bodega ya empezó'), 'con bodega en curso no se edita');
$invoice = fn(bool $on) => Orders::transaction($db, fn() => Orders::setInvoiced($db, $o['id'], $wid, $on, $ana));
ok($err(fn() => $invoice(true), 'CERO'), 'un agregado sin disponibilidad bloquea la factura');
$pick([['code' => '312-2', 'qty' => 8], ['code' => '312-3', 'qty' => 1]]);
ok($err(fn() => Orders::dispatch($db, $o['id'], [$line('312-2', 1)], 'G0', '', $op(), $ana), 'facturadas'), 'no se despacha sin facturar');
$invoice(true);
$invoice(true);
ok($held('312-2', 'facturado') === 8 && $held('312-2', 'reservado') === 2 && Orders::preview($db, [$line('312-2', 1)])[0]['available'] === 2, 'factura 8 de 10: 2 pendientes, disponibilidad igual');
ok($err(fn() => Orders::cancel($db, $o['id'], 'x', $op(), $ana), 'facturadas'), 'facturado no se cancela');
$invoice(false);
ok($held('312-2', 'facturado') === 0 && $held('312-2', 'reservado') === 10, 'quitar «Facturado» devuelve a reservado');
$invoice(true);
$send = $op();
Orders::dispatch($db, $o['id'], [$line('312-2', 8)], 'G1', 'Coordinadora', $send, $ana);
$d = Orders::dispatch($db, $o['id'], [$line('312-2', 8)], 'G1', 'Coordinadora', $send, $ana);
ok($d['shipped'] === 8 && $d['pending'] === 3 && $d['state'] === 'despacho parcial', 'guía de 8 (reintentada): 2 pendientes de 312-2 y 1 sin despachar de 312-3');
ok($err(fn() => Orders::dispatch($db, $o['id'], [$line('312-2', 1)], 'G2', '', $op(), $ana), 'solo hay 0'), 'no se despacha más de lo facturado');
ok($err(fn() => $invoice(false), 'despachos'), 'con despachos no se quita «Facturado»');
$rec = fn(array $u) => Orders::reconcile($db, $o['id'], $op(), $u);
ok($err(fn() => $rec($ana), 'admin') && $err(fn() => $rec($admin), 'carga SYS'), 'conciliar: solo admin y con carga SYS');
// Regresión 1: ninguna de estas sirve como evidencia
$db->exec("INSERT INTO inventory_sku_cuts (sku, cut_at, load_id) VALUES ('312-2', NOW() + INTERVAL 1 DAY, 99)");
$load = function (string $source, string $status, int $applied, string $cut) use ($db) {
    $db->exec("INSERT INTO inventory_loads (source, file_name, file_hash, cut_at, status) VALUES ('$source', 'x', 'h', NOW() $cut, '$status')");
    $db->exec("INSERT INTO inventory_load_rows (load_id, sku, status, applied) VALUES (" . (int) $db->lastInsertId() . ", '312-2', 'cambio', $applied)");
};
foreach ([['KYTE', 'aplicada', 1], ['CONT', 'aplicada', 1], ['SYS', 'revision', 0], ['SYS', 'revertida', 1], ['SYS', 'incompleta', 1], ['SYS', 'aplicada', 2]] as [$src, $st, $ap]) $load($src, $st, $ap, '+ INTERVAL 1 DAY');
$load('SYS', 'aplicada', 1, '- INTERVAL 2 DAY');
ok($err(fn() => $rec($admin), 'carga SYS'), 'corte suelto, KYTE, conteo, vista previa, revertida, incompleta o anterior a la factura no concilian');
$load('SYS', 'aplicada', 1, '+ INTERVAL 1 DAY');
$rec($admin);
ok($held('312-2', 'conciliado') === 8 && $held('312-2', 'facturado') === 0 && $held('312-3', 'facturado') === 1, 'concilia solo los códigos con SYS confirmada');
$sys = (int) $db->query('SELECT MAX(load_id) FROM stock_commits')->fetchColumn();
$blocked = '';
try { InventoryLoad::revert($db, $sys); } catch (RuntimeException $e) { $blocked = $e->getMessage(); }
$db->query("SELECT RELEASE_LOCK('vf_sync')");
ok(str_contains($blocked, 'ventas conciliadas') && str_contains($blocked, $o['number']), 'una carga SYS con conciliaciones no se revierte');
ok($err(fn() => Orders::unreconcile($db, $o['id'], 'x', $op(), $ana), 'admin') && $err(fn() => Orders::unreconcile($db, $o['id'], ' ', $op(), $admin), 'motivo'), 'deshacer conciliación: solo admin y con motivo');
Orders::unreconcile($db, $o['id'], 'revertir carga', $op(), $admin);
ok($held('312-2', 'facturado') === 8 && $held('312-2', 'conciliado') === 0, 'deshecha, las unidades vuelven a restar');
$check = new ReflectionMethod(InventoryLoad::class, 'assertNotReconciled');
$check->setAccessible(true);
ok($check->invoke(null, $db, $sys) === null, 'sin conciliaciones la carga ya puede revertirse');
$rec($admin);

// Regresión 3: anular pendientes recalcula total y saldo (8×312-2 + 1×312-3, sin las 2 pendientes)
$before = Orders::get($db, $o['id'], $ana);
$after = Orders::releasePending($db, $o['id'], $op(), $ana);
ok($before['total'] === 1100000 && $after['total'] === 900000 && $after['balance'] === 900000 && $after['lines'][0]['qty'] === 8 && $held('312-2', 'reservado') === 0, 'anular pendientes: total y saldo recalculados');

// Regresión 2: permisos separados
$solo = ['id' => 3, 'name' => 'Consulta', 'role' => 'basico', 'see' => true, 'edit' => false, 'cancel' => false, 'invoice' => false, 'max_disc' => 0];
$y = Orders::save($db, $base([$line('312-3', 1)]), $beto);
ok(Orders::get($db, $y['id'], $solo)['id'] === $y['id'] && !Orders::get($db, $y['id'], $solo)['editable'], 'consulta: ve pedidos, no edita');
ok($err(fn() => Orders::save($db, $base([$line('312-3', 1)]), $solo), 'permiso') && $err(fn() => Orders::saveCustomer($db, ['name' => 'Z'], $solo), 'permiso')
    && $err(fn() => Orders::dispatch($db, $y['id'], [$line('312-3', 1)], 'G', '', $op(), $solo), 'permiso'), 'sin «editar» no crea ni despacha');
ok($err(fn() => Orders::cancel($db, $y['id'], 'm', $op(), ['cancel' => false] + $beto), 'permiso') && $err(fn() => Orders::releasePending($db, $y['id'], $op(), ['cancel' => false] + $beto), 'permiso'), 'sin «cancelar» no cancela ni anula');
ok($err(fn() => Orders::transaction($db, fn() => Orders::setInvoiced($db, $y['id'], $y['warehouse'], true, ['invoice' => false] + $beto)), 'permiso')
    && $err(fn() => Orders::invoicePending($db, $y['id'], $op(), ['invoice' => false] + $beto), 'permiso'), 'sin «facturar» no factura');

// Regresión 5: descuento por vendedor
$mayorista = ['max_disc' => 25] + $beto;
$z = Orders::save($db, $base([$line('312-3', 1)], ['disc' => 25]), $mayorista);
ok($z['total'] === 75000 && $err(fn() => Orders::save($db, $base([$line('312-3', 1)], ['disc' => 26]), $mayorista), 'descuento'), 'descuento máximo configurable');
$z = Orders::save($db, $base([$line('312-3', 1)], ['disc' => 25, 'id' => $z['id'], 'version' => $z['version']]), ['others' => true] + $ana);
ok($z['disc'] === 25.0 && $err(fn() => Orders::save($db, $base([$line('312-3', 1)], ['disc' => 26, 'id' => $z['id'], 'version' => $z['version']]), ['others' => true] + $ana), 'descuento'), 'otro vendedor conserva el descuento autorizado, no lo sube');

// Regresión 4: bodega y pedido usan los mismos valores; un producto cambiado no queda pendiente
$m = Orders::save($db, $base([$line('312-2', 1)], ['disc' => 10, 'delivery' => 12000, 'deposit' => 20000]), $ana);
ok(Orders::commercial($db, $m['id']) === ['disc' => 10.0, 'delivery' => 12000, 'deposit' => 20000, 'total' => 102000, 'balance' => 82000] && Orders::total(100000, 10, 12000) === 102000, 'valores comerciales del pedido para bodega y PDF');
$db->prepare("UPDATE warehouse_orders SET lines_json = ?, status = 'listo' WHERE id = ?")->execute([json_encode([['code' => '312-3', 'qty' => 1, 'price' => 100000, 'orig' => true, 'origQty' => 1, 'base' => ['code' => '312-2']]]), $m['warehouse']]);
Orders::transaction($db, fn() => Orders::setInvoiced($db, $m['id'], $m['warehouse'], true, $ana));
$m = Orders::get($db, $m['id'], $ana);
ok($m['pending'] === 1 && $m['reserved'] === 0 && array_column($m['lines'], 'sku') === ['312-3'] && $m['total'] === 102000, 'cambio en bodega: se factura el nuevo, no queda el anterior');

$db->exec("UPDATE products SET stock = 20 WHERE sku = '312-3'");
$x = Orders::save($db, $base([$line('312-3', 4)]), $beto);
$cancel = $op();
Orders::cancel($db, $x['id'], 'Cliente desistió', $cancel, $beto);
Orders::cancel($db, $x['id'], 'Cliente desistió', $cancel, $beto);
ok($n("SELECT COUNT(*) FROM stock_commits WHERE order_id = {$x['id']} AND status = 'reservado'") === 0 && $n("SELECT COUNT(*) FROM warehouse_orders WHERE deleted_at IS NOT NULL AND id = {$x['warehouse']}") === 1 && $n("SELECT COUNT(*) FROM order_history WHERE action = 'cancelado' AND order_id = {$x['id']}") === 1, 'cancelar libera una sola vez y sale de bodega');
ok(count(Orders::all($db, $beto, $c['id'])) >= 2, 'historial por cliente');

echo $fail ? "$fail FALLAS\n" : "TODO BIEN\n";
exit($fail ? 1 : 0);
