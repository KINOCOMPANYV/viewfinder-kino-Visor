<?php
/** php tests/shopify_plan_test.php — reglas del plan Hoja master → Shopify Poedagar (sin red). */
function env(string $k, string $d = ''): string { return $d; }
require __DIR__ . '/../src/services/ShopifySync.php';
$v = fn($sku, $price, $stock, $pid = null, $tracked = true) => ['id' => "v$sku", 'sku' => $sku, 'price' => $price, 'productId' => $pid ?? "p$sku", 'productTitle' => 'T ' . ($pid ?? $sku), 'inventoryItemId' => "i$sku", 'tracked' => $tracked, 'stock' => $stock];
$fails = 0;
function ok(bool $c, string $m): void { global $fails; if (!$c) { $fails++; echo "FALLA: $m\n"; } }

$csv = "\xEF\xBB\xBFSKU,NAME,PRICE,STOCK,BRAND\n"
    . "100-1,A,\"45.000\",8,POEDAGAR\n"
    . "200-1,B,10000,-3,POEDAGAR\n"
    . "300-1,C,10000,5,POEDAGAR\n"
    . "400-1,D,,,POEDAGAR\n"
    . "P680-1,P,50000,1,POEDAGAR\n"
    . "P680-7,P,50000,4,POEDAGAR\n"
    . "500-1,E,1000,1,POEDAGAR\n500-2,E,1000,3,POEDAGAR\n"
    . "600-1,F,1000,2,POEDAGAR\n600-1,F,1000,9,POEDAGAR\n";
$m = ShopifySync::masterRows($csv);
ok($m['sin_columna'] === [], 'columnas encontradas');
$bySku = array_column($m['rows'], null, 'sku');
ok($bySku['400-1']['stock'] === null && $bySku['400-1']['price'] === null, 'celda vacía = null, no 0');
ok($bySku['100-1']['price'] === 45000.0, 'precio con punto de miles');
ok($bySku['600-1']['stock'] === null, 'SKU repetido con datos distintos = pendiente');

$plan = ShopifySync::buildPlan([
    $v('100-1', '100.00', 1), $v('200-1', '28000.00', 4), $v('300-1', '28000.00', 2), $v('400-1', '1.00', 7),
    $v('P680-1', '140000.00', 3, 'pP680'), $v('P680-7', '140000.00', 3, 'pP680'),
    $v('500-1', '2800.00', 2, 'p500'), $v('500-2', '2800.00', 2, 'p500'),
    $v('600-1', '2800.00', 2), $v('999-1', '1.00', 1), $v('', '1.00', 1),
], $m['rows'], 2.8, 3);
$st = array_column($plan['stock'], 'despues', 'sku');
ok($st['100-1'] === 5, 'reserva: 8 − 3 = 5');
ok($st['200-1'] === 0, 'negativo → 0');
ok(!isset($st['300-1']), '5 − 3 = 2 ya está al día');
ok(!isset($st['400-1']) && in_array('400-1', array_column($plan['pendientes'], 'sku'), true), 'STOCK vacío: no se toca, queda pendiente');
ok(in_array('600-1', array_column($plan['pendientes'], 'sku'), true), 'repetido: pendiente');
// Prueba de aceptación del dueño: P680-1 = 1 → agotado; P680-7 = 4 → 1; el modelo sigue a la venta.
ok($st['P680-1'] === 0 && $st['P680-7'] === 1, 'P680-1 agotado, P680-7 con 1');
$agotados = array_column($plan['modelos_agotados'], 'titulo');
ok(!in_array('T pP680', $agotados, true), 'P680 sigue a la venta');
ok(in_array('T p500', $agotados, true), 'modelo con todas sus variantes en 0 = agotado');
ok(!in_array('T 400-1', $agotados, true), 'pendiente no cuenta como agotado');
$pr = array_column($plan['price'], 'despues', 'sku');
ok($pr['100-1'] === '126000.00', 'precio ×2,8');
ok(!isset($pr['400-1']), 'PRICE vacío: no se toca el precio');
ok(count($plan['sin_sys']) === 1 && count($plan['sin_sku']) === 1, 'listas a mano');
echo $fails ? "$fails fallas\n" : "OK\n"; exit($fails ? 1 : 0);
