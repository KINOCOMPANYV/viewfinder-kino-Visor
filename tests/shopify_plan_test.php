<?php
/** php tests/shopify_plan_test.php — reglas del plan Master → Shopify (sin red). */
function env(string $k, string $d = ''): string { return $d; }
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/ShopifySync.php';
$v = fn($sku, $price, $stock, $tracked = true) => ['id' => "v$sku", 'sku' => $sku, 'price' => $price, 'productId' => "p$sku", 'productTitle' => "T $sku", 'inventoryItemId' => "i$sku", 'tracked' => $tracked, 'stock' => $stock];
$products = [
  ['sku' => '100-1', 'sys_stock' => 987, 'in_sheet' => 1, 'stock' => 5, 'sys_price' => 45000, 'sys_at' => 'x'],
  ['sku' => '200-1', 'sys_stock' => 987, 'in_sheet' => 1, 'stock' => -3, 'sys_price' => 10000, 'sys_at' => 'x'],
  ['sku' => '300-1', 'sys_stock' => 987, 'in_sheet' => 1, 'stock' => 2, 'sys_price' => 10000, 'sys_at' => 'x'],
  ['sku' => '400-1', 'sys_stock' => 987, 'in_sheet' => 1, 'stock' => null, 'sys_price' => null, 'sys_at' => null],
];
$plan = ShopifySync::buildPlan([$v('100-1', '100.00', 1), $v('200-1', '28000.00', 4), $v('300-1', '28000.00', 2), $v('400-1', '1.00', 1), $v('999-1', '1.00', 1), $v('', '1.00', 1)], $products, 2.8);
$fails = 0;
function ok(bool $c, string $m): void { global $fails; if (!$c) { $fails++; echo "FALLA: $m\n"; } }
ok(count($plan['stock']) === 2 && $plan['stock'][1]['despues'] === 0, 'negativo → 0');
ok(count($plan['price']) === 1 && $plan['price'][0]['despues'] === '126000.00', 'precio ×2,8');
ok($plan['same'] === 1, 'ya al día');
ok(count($plan['sin_sys']) === 2 && count($plan['sin_sku']) === 1, 'listas a mano');
$products[0]['committed'] = 2;
$products[1]['in_sheet'] = 0;
$products[2]['stock'] = null;
$plan = ShopifySync::buildPlan([$v('100-1', '100', 9), $v('200-1', '10', 9), $v('300-1', '10', 9)], $products, 2.8);
ok(array_column($plan['stock'], 'despues') === [3], 'Master menos compromisos, nunca SYS');
ok(count($plan['sin_sys']) === 2, 'sin dato y fuera de Master no se publican');
echo $fails ? "$fails fallas\n" : "OK\n"; exit($fails ? 1 : 0);
