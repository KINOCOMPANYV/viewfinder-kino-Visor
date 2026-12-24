<?php
/** Inventario externo (SYS PLUS): lectura por páginas y comparación. Sin base de datos ni red: php tests/external_inventory_test.php */
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/ExternalInventory.php';

$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }
/** @return array{0:?array, 1:string, 2:array} lectura, error y conteo */
$read = function (array $pages): array {
    $stats = ['requests' => 0, 'pages' => 0];
    try { return [ExternalInventory::collect(fn(?string $p) => $pages[$p ?? '1'] ?? throw new RuntimeException('Falló'), $stats), '', $stats]; }
    catch (RuntimeException $e) { return [null, $e->getMessage(), $stats]; }
};
$cut = '2026-12-24T07:00:00-05:00';
$pg = fn(array $items, $next = null, $c = '2026-12-24T07:00:00-05:00') => ['corte' => $c, 'productos' => $items, 'siguiente_pagina' => $next];
$a = ['sku' => 'A-1', 'stock' => 1, 'precio' => 100];
$b = ['sku' => 'B-1', 'stock' => 2, 'precio' => 100];

[$r, , $st] = $read(['1' => $pg([$a], '2'), '2' => $pg([$b])]);
ok($r && count($r['items']) === 2 && $st === ['requests' => 2, 'pages' => 2] && $r['cut'] === '2026-12-24 07:00:00', 'Dos páginas: lectura completa, dos peticiones, corte en hora de Colombia');
ok($read(['1' => $pg([$a], null, '2026-12-24T12:00:00+00:00')])[0]['cut'] === '2026-12-24 07:00:00', 'Un corte en otra zona se pasa a Colombia');
[$r, , $st] = $read(['1' => $pg([$a], '2')]);
ok(!$r && $st === ['requests' => 2, 'pages' => 1], 'Falla la segunda página: bloqueada y con las peticiones contadas');
ok(!$read(['1' => $pg([])])[0], 'Respuesta vacía: bloqueada');
ok(!$read(['1' => $pg([$a], '2'), '2' => $pg([$b], '2')])[0], 'Páginas en ciclo: bloqueada');
ok(!$read(['1' => $pg([$a], '2'), '2' => $pg([$b], null, '2026-12-24T08:00:00-05:00')])[0], 'Cortes distintos entre páginas: bloqueada');
ok(!$read(['1' => ['mensaje' => 'ok']])[0] && !$read(['1' => ['corte' => $cut, 'productos' => [$a]]])[0], 'Formato desconocido o sin dato de más páginas: bloqueada');
foreach ([null, 'ayer', '2026-12-24T07:00:00', '2026-02-31T07:00:00-05:00', '2099-01-01T00:00:00-05:00'] as $bad) ok($read(['1' => $pg([$a], null, $bad)])[0]['cut'] === null, 'Corte no claro queda sin fecha: ' . var_export($bad, true));

$sheet = InventoryLoad::sheetMap([['SKU', 'PRICE', 'STOCK'], ['613B-C2', 50000, 20], ['613B-C3', 50000, 5], ['M:8329-2', 60000, 12], ['0012', 100, 1],
    ['D-1', 100, 1], ['d-1', 100, 1], ['F-1', 100, '=A1+1'], ['V-1', '', ''], ['T-1', '$1.000', 3]]);
$cmp = fn(array $items, ?string $c = '2026-12-24 07:00:00', array $cuts = []) => ExternalInventory::compare($items, $items, $c, $sheet, $cuts);
$one = fn($sku, $stock, $price, ...$x) => $cmp([['sku' => $sku, 'stock' => $stock, 'precio' => $price]], ...$x)['rows'][0];

$r = $cmp([['sku' => '613B-C2', 'stock' => 0, 'precio' => 50000]]);
ok(count($r['rows']) === 1 && $r['rows'][0]['stock'] === 'cambio' && $r['rows'][0]['stock_new'] === 0 && in_array('613B-C3', $r['absent'], true) && !in_array('613B-C2', $r['absent'], true), 'Cero explícito solo para esa variante; la que no llega no se toca');
$r = $one('M:8329-2', 12, 65000);
ok($r['sku'] === 'M:8329-2' && $r['stock'] === 'igual' && $r['price'] === 'cambio' && $r['price_new'] === 65000.0, 'Código con dos puntos exacto; el precio cambia aunque el stock sea igual');
ok($one('0012', 1, 100)['stock'] === 'igual' && $one('12', 1, 100)['stock'] === 'revisar', 'Los ceros iniciales cuentan');
ok($one('M8329-2', 1, 100)['stock'] === 'revisar' && $one('613b-c2', 1, 100)['stock'] === 'revisar', 'Un código parecido no se cruza');
ok($cmp([['sku' => 12, 'stock' => 1, 'precio' => 1]])['rows'][0]['note'] === 'Código vacío o no es texto (lista de stock)', 'Un código que llega como número queda por revisar');
foreach ([null, '', -1, 2.5, '2,5', true, 'x'] as $bad) { $r = $one('613B-C2', $bad, 50000); ok($r['stock'] === 'revisar' && $r['stock_new'] === null && $r['price'] === 'igual', 'Stock inválido por revisar, sin frenar el precio: ' . var_export($bad, true)); }
foreach ([null, '', 0, -5, '55.000,00', 'x', true] as $bad) { $r = $one('613B-C2', 20, $bad); ok($r['price'] === 'revisar' && $r['price_new'] === null && $r['stock'] === 'igual', 'Precio inválido por revisar, sin frenar el stock: ' . var_export($bad, true)); }
$r = $cmp([['sku' => '613B-C2', 'stock' => 1, 'precio' => 1], ['sku' => '613b-c2', 'stock' => 2, 'precio' => 1]]);
ok(count($r['rows']) === 1 && $r['rows'][0]['stock'] === 'revisar' && $r['rows'][0]['price'] === 'revisar', 'Repetido en la respuesta: por revisar');
ok($one('D-1', 9, 100)['stock'] === 'revisar' && $one('NUEVO-1', 9, 100)['note'] === 'No está en la Hoja master', 'Repetido o ausente en la Hoja master: por revisar');
ok($one('F-1', 9, 100)['stock'] === 'revisar' && $one('T-1', 3, 1000)['price'] === 'revisar', 'Fórmula en stock o precio ilegible en la Hoja master: por revisar');
ok($one('V-1', 4, 100)['stock'] === 'cambio' && $one('V-1', 4, 100)['price'] === 'cambio', 'Vacío en la Hoja master se muestra como cambio');
$cuts = ['613B-C2' => '2026-12-24 09:00:00'];
ok($one('613B-C2', 9, 50000, '2026-12-24 07:00:00', $cuts)['stock'] === 'revisar' && $one('613B-C2', 9, 50000, null, $cuts)['stock'] === 'revisar'
    && $one('613B-C2', 9, 50000, '2026-12-24 10:00:00', $cuts)['stock'] === 'cambio', 'Un conteo o carga más reciente que el corte manda');

$r = $one(' 613B-C2', 20, 50000);
ok($r['sku'] === '613B-C2' && $r['stock'] === 'igual' && $r['price'] === 'igual', 'Un espacio al inicio del código no impide el cruce');
ok(str_contains($one('613B-C2', -4, 50000)['note'], 'negativo en SYS PLUS (-4)'), 'El negativo se muestra y nunca pasa a 0');
$two = fn(array $s, array $p) => ExternalInventory::compare(array_map(fn($x) => ['sku' => '613B-C2', 'stock' => $x], $s), array_map(fn($x) => ['sku' => '613B-C2', 'precio' => $x], $p), null, $sheet)['rows'][0];
ok($two([20, 21], [50000])['stock'] === 'revisar' && $two([20, 21], [50000])['price'] === 'igual', 'Stock repetido no frena el precio');
ok($two([20], [50000, 45000])['price'] === 'revisar' && $two([20], [50000, 45000])['stock'] === 'igual', 'Varios precios para un código: solo el precio queda por revisar');
ok($two([20], [])['price'] === 'revisar' && $two([], [50000])['stock'] === 'revisar' && $two([], [50000])['stock_new'] === null, 'Lo que falta en una lista no se supone');

echo $fail ? "\n$fail fallas\n" : "\nTodo bien\n";
exit($fail ? 1 : 0);
