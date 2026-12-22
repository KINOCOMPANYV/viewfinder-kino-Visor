<?php
// Fase 4: comparación Hoja master ↔ visor ↔ Google Fotos y validación antes de enviar. php tests/master_compare_test.php (sin base ni red).
require __DIR__ . '/../src/services/MasterSheet.php';
require __DIR__ . '/../src/services/MasterCompare.php';
require __DIR__ . '/../src/services/Agotados.php';

$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }

$sheet = InventoryLoad::sheetMap([
    ['SKU', 'PRICE', 'STOCK'],
    ['815-1', 10, 0], ['815-2', 10, 5],          // variantes: cada una por su lado
    ['VACIO', 10, ''], ['FORM', 10, '=A1'],
    ['DUP-1', 10, 0], ['dup-1', 10, 4],          // repetido sin contar mayúsculas
    ['BACK', 10, 3], ['NUEVO', 10, 2],
]);
$p = fn($sku, $stock, $photo = 1) => ['sku' => $sku, 'stock' => $stock, 'has_photo' => $photo];
$visor = [$p('815-1', 0), $p('815-2', 7), $p('VACIO', 0), $p('FORM', null), $p('DUP-1', null), $p('BACK', 3), $p('YA-NO', 1)];
$fotos = ['BACK' => ['action' => 'agotado', 'status' => 'enviado'], 'VACIO' => ['action' => 'agotado', 'status' => 'pendiente']];

$r = MasterCompare::compare($sheet, $visor, $fotos);
$has = fn(string $tipo, string $sku) => (bool) array_filter($r['rows'], fn($x) => $x['tipo'] === $tipo && $x['sku'] === $sku);
ok($has('distinto', '815-2') && !$has('distinto', '815-1'), 'diferencia por SKU');
ok($has('retirar', '815-1') && !$has('retirar', '815-2'), 'una variante agotada no retira a su hermana');
ok($has('vacio', 'VACIO') && $has('vacio', 'FORM') && !$has('retirar', 'VACIO') && $has('fotos_revisar', 'VACIO'), 'vacío o fórmula no es 0');
ok($has('duplicado', 'DUP-1') && !$has('retirar', 'DUP-1'), 'código repetido no se decide');
ok($has('devolver', 'BACK') && $has('solo_visor', 'YA-NO') && $has('falta_visor', 'NUEVO'), 'devolver y ausentes');

[$send, $skip] = Agotados::validate([
    ['id' => 1, 'code' => '815-1', 'action' => 'agotado'], ['id' => 2, 'code' => '815-2', 'action' => 'agotado'],
    ['id' => 3, 'code' => 'VACIO', 'action' => 'agotado'], ['id' => 4, 'code' => 'Dup-1', 'action' => 'agotado'],
    ['id' => 5, 'code' => 'back', 'action' => 'disponible'], ['id' => 6, 'code' => '815-1', 'action' => 'disponible'],
    ['id' => 7, 'code' => '815', 'action' => 'agotado'],
], MasterCompare::sheetIndex($sheet));
ok(array_column($send, 'id') === [1, 5], 'solo se envía lo que la hoja en vivo respalda');
ok(array_keys($skip) === [2, 3, 4, 6, 7], 'lo demás queda para revisar, con motivo');

$csv = MasterSheet::parse("SKU,STOCK\n815b-2,3\n815B-2,0\n815B-3,1\n");
ok($csv['rows']['815b-2']['stock'] === null && $csv['rows']['815B-2']['stock'] === null && $csv['rows']['815B-3']['stock'] === 1, 'repetido por mayúsculas queda sin dato en el sync');

$n = 0;
$c = MasterCompare::cycles(new PDO('sqlite::memory:'), 2, 0, function () use (&$n, $sheet, $visor, $fotos) { $n++; return MasterCompare::compare($sheet, $visor, $fotos); });
ok($n === 2 && $c['estable'], 'dos ciclos estables');

// Pedido facturado: solo pone la marca, nunca descuenta stock (se descontaría dos veces con SYS)
$wo = file_get_contents(__DIR__ . '/../src/controllers/warehouse_orders.php');
ok(!preg_match('/UPDATE\s+products[^"\']*\bstock\b|SheetWriter::writeColumns\([^)]*STOCK|InventoryLoad::/i', $wo), 'facturar no toca existencias');
// El comparador no escribe
$src = file_get_contents(__DIR__ . '/../src/services/MasterCompare.php');
ok(!preg_match('/\b(INSERT|UPDATE|DELETE|ALTER|REPLACE)\s|writeChecked|writeColumns|Agotados::(queue|flush)/', $src), 'el comparador es de solo lectura');

echo $fail ? "$fail fallas\n" : "Todo bien\n";
exit($fail ? 1 : 0);
