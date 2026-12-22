<?php
/** Reglas puras de Hoja master → Shopify. Sin base ni red: php tests/shopify_plan_test.php */
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/ShopifySync.php';

$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }

$v = fn($sku, $stock, $price = '0.00', $x = []) => $x + ['id' => "v$sku", 'sku' => $sku, 'price' => $price, 'policy' => 'DENY', 'product' => 'p', 'title' => 't', 'item' => "i$sku", 'tracked' => true, 'stock' => $stock];
$sheet = InventoryLoad::sheetMap([['SKU', 'PRICE', 'STOCK'],
    ['A-1', 50000, 10], ['A-2', '', 2], ['A-3', '=B2', ''], ['B-1', 100, '=1+1'], ['C-1', 100, 'x'], ['D-1', 100, 0], ['E-1', 100, 9], ['e-1', 100, 9], ['F-1', 100, -4], ['G-1', 100, 7], ['H-1', 100, 7]]);
$plan = ShopifySync::buildPlan([$v('A-1', 1), $v('A-2', 5), $v('A-3', 5), $v('B-1', 5), $v('C-1', 5), $v('D-1', 5), $v('E-1', 5), $v('F-1', 5),
    $v('G-1', 1), $v('G-1', 2, '0.00', ['id' => 'v2']), $v('H-1', 1), $v('Z-9', 5), $v('', 5)], $sheet, 2.8, 3, ['H-1' => 'carga sin confirmar']);
$by = [];
foreach ($plan['changes'] as $c) $by[$c['kind']][$c['sku']] = $c['to'];

ok($by['stock'] === ['A-1' => 7, 'A-2' => 0, 'D-1' => 0, 'F-1' => 0], 'reserva 3; cada variante sola; 0 y negativo reales → 0');
ok(!isset($by['stock']['A-3']) && !isset($by['stock']['B-1']) && !isset($by['stock']['C-1']), 'STOCK vacío, fórmula o ilegible nunca se publica como 0');
ok($by['price']['A-1'] === '140000.00' && !isset($by['price']['A-2']) && !isset($by['price']['A-3']), 'precio PRICE × 2,8; vacío o fórmula no se toca');
ok(!isset($by['stock']['E-1']) && !isset($by['stock']['G-1']) && !isset($by['stock']['H-1']), 'repetido en hoja o en Shopify, y carga sin confirmar: no se tocan');
ok(count($plan['pendientes']) === 4 && count($plan['ambiguos']) === 3 && count($plan['sin_hoja']) === 1 && count($plan['sin_sku']) === 1, 'listas de revisión');
$pilot = ShopifySync::buildPlan([$v('A-1', 1), $v('A-2', 5), $v('', 1)], $sheet, 2.8, 3, [], ['a-2']);
ok(count($pilot['changes']) === 1 && $pilot['changes'][0]['sku'] === 'A-2' && !$pilot['sin_sku'], 'piloto: solo los códigos pedidos');
ok(ShopifySync::masterPrice('$55.000') === 55000.0 && ShopifySync::masterPrice('0') === null && ShopifySync::masterPrice('55 mil') === null, 'lectura de PRICE');
exit($fail ? 1 : 0);
