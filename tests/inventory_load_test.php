<?php
/** Reglas de la carga SYS/KYTE (InventoryLoad). Sin base de datos ni Google: php tests/inventory_load_test.php */
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/InventoryLoad.php';

$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }

ok(MasterSheet::stockValue('0') === 0 && MasterSheet::stockValue('') === null && MasterSheet::stockValue('#N/A') === null && MasterSheet::stockValue('2,5') === null && MasterSheet::stockValue('-3') === -3, 'Vacío o ilegible nunca es 0');

$kyte = InventoryLoad::detect([['ID', 'Nombre*', 'Categoría', 'Código', 'Precio*', 'Controlar stock', 'Stock actual'],
    ['1', 'RELOJ', 'X', '815B-1', '100', 'S', '4'], ['2', 'SIN CODIGO', 'X', '', '100', 'S', '4'], ['3', 'Y', 'X', '815B-2', '100', 'N', '4'], ['4', 'Z', 'X', '815B-3', '100', 'S', ''], ['5', 'N', 'X', 'null', '100', 'S', '4']]);
ok($kyte['source'] === 'KYTE' && count($kyte['items']) === 2 && $kyte['items'][0]['price'] === null && $kyte['items'][1]['stock'] === null
    && $kyte['skipped'] === ['sin_codigo' => 2, 'sin_control' => 1], 'KYTE se reconoce solo; sin precio; sin código o sin control no entran');
$sys = InventoryLoad::detect([['Artículo', 'Descripción', 'Exist. unidades', 'Precio'], ['815B-1', 'R', '', '100']]);
ok($sys['source'] === 'SYS' && $sys['items'][0]['stock'] === null, 'SYS se reconoce solo; vacío queda sin dato');
try { InventoryLoad::detect([['A', 'B'], ['1', '2']]); ok(false, 'Archivo desconocido'); } catch (RuntimeException $e) { ok(true, 'Archivo desconocido se rechaza'); }

$sheet = InventoryLoad::sheetMap([['SKU', 'PRICE', 'STOCK'], ['815B-1', 100, 15], ['815B-2', 100, 5], ['815B-3', 100, ''], ['D-1', 100, 1], ['d-1', 100, 1]]);
$item = fn($c, $s, $p = null) => ['code' => $c, 'stock' => $s, 'price' => $p, 'desc' => ''];
$run = function (array $items, string $cut = '2026-12-20 08:00:00', array $cuts = [], string $src = 'KYTE') use ($sheet) {
    return array_column(InventoryLoad::plan($src, $items, $cut, $sheet, [], $cuts)['rows'], null, 'sku');
};

$r = $run([$item('815B-1', 0)]);
ok($r['815B-1']['new_stock'] === 0 && count($r) === 1, 'Agotar una variante no toca las demás');
$r = $run([$item('815B-2', -4), $item('815B-3', 7)]);
ok($r['815B-2']['new_stock'] === 0 && $r['815B-3']['status'] === 'cambio' && $r['815B-3']['old_stock'] === null, 'Negativo → 0; un vacío de la hoja se puede llenar');
ok($run([$item('D-1', 9)])['D-1']['status'] === 'revisar', 'Repetido en la hoja (solo mayúsculas) queda por revisar');
$r = $run([$item('815B-1', 3), $item('815b-1', 4)]);
ok(array_values($r)[0]['status'] === 'revisar' && count($r) === 1, 'Repetido en el archivo con stock distinto: ni se suma ni se escoge');
$cuts = [InventoryImport::exactKey('815B-1') => '2026-12-20 08:00:00'];
ok($run([$item('815B-1', 3)], '2026-12-19 08:00:00', $cuts)['815B-1']['status'] === 'revisar', 'Un corte más viejo no pisa uno más reciente');
ok($run([$item('815B-1', 3)], '2026-12-20 08:00:00', $cuts)['815B-1']['status'] === 'revisar', 'Mismo corte con otro valor: por revisar');
ok($run([$item('815B-1', 15)], '2026-12-20 08:00:00', $cuts)['815B-1']['status'] === 'igual', 'Repetir la misma carga no cambia nada');
ok($run([$item('815B-1', 15, 120.0)], src: 'SYS')['815B-1']['new_price'] === 120.0 && $run([$item('815B-1', 15, 120.0)])['815B-1']['new_price'] === 100.0, 'El precio solo cambia con SYS');

echo $fail ? "\n$fail fallas\n" : "\nTodo bien\n";
exit($fail ? 1 : 0);
