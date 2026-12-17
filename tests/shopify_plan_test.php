<?php
/** php tests/shopify_plan_test.php — reglas del plan visor → Shopify (sin red) y del stock KYTE. */
function env(string $k, string $d = ''): string { return $d; }
function extractCandidateRootSku(string $s): string { return $s; }
class MasterSheet { public static function parseNumber($v) { return (float) $v; } }
require __DIR__ . '/../src/services/InventoryImport.php';
require __DIR__ . '/../src/services/ShopifySync.php';
require __DIR__ . '/../src/services/PriceImport.php';
$v = fn($sku, $price, $stock, $tracked = true) => ['id' => "v$sku", 'sku' => $sku, 'price' => $price, 'productId' => "p$sku", 'productTitle' => "T $sku", 'inventoryItemId' => "i$sku", 'tracked' => $tracked, 'stock' => $stock];
$products = [
  ['sku' => '100-1', 'stock' => 5, 'base_price' => 45000],
  ['sku' => '200-1', 'stock' => -3, 'base_price' => 10000],
  ['sku' => '300-1', 'stock' => 2, 'base_price' => 10000],
  ['sku' => '400-1', 'stock' => null, 'base_price' => null],
];
$variants = [$v('100-1', '100.00', 1), $v('200-1', '28000.00', 4), $v('300-1', '28000.00', 2), $v('400-1', '1.00', 1), $v('999-1', '1.00', 1), $v('', '1.00', 1)];
$plan = ShopifySync::buildPlan($variants, $products, 2.8);
$fails = 0;
function ok(bool $c, string $m): void { global $fails; if (!$c) { $fails++; echo "FALLA: $m\n"; } }
ok(count($plan['stock']) === 2 && $plan['stock'][1]['despues'] === 0, 'negativo → 0');
ok(count($plan['price']) === 1 && $plan['price'][0]['despues'] === '126000.00', 'precio ×2,8');
ok($plan['same'] === 1, 'ya al día');
ok(count($plan['sin_sys']) === 2 && count($plan['sin_sku']) === 1, 'listas a mano');
$r = ShopifySync::buildPlan($variants, $products, 2.8, 3);
ok($r['stock'][0]['despues'] === 2, 'reserva 3: 5 → 2');
ok(count($r['stock']) === 3 && $r['stock'][2]['sku'] === '300-1' && $r['stock'][2]['despues'] === 0, 'reserva: 2 → 0');

// KYTE → stock de la Hoja master
$sheet = [['row' => 2, 'sku' => 'A-1', 'stock' => 5], ['row' => 3, 'sku' => 'B-1', 'stock' => 3], ['row' => 4, 'sku' => 'C-1', 'stock' => 1], ['row' => 5, 'sku' => 'D-1', 'stock' => 7]];
$it = fn($code, $stock, $from = false, $control = 'S') => ['code' => $code, 'stock' => $stock, 'from_name' => $from, 'control' => $control, 'name' => "N $code"];
$k = PriceImport::kyteStock([$it('A-1', 9), $it('B-1', -2), $it('C-1', 4, true), $it('D-1', 0, false, 'N'), $it('A-1', 9), $it('Z-9', 3)], $sheet);
ok($k['stock'] === ['A-1' => 9, 'B-1' => 0], 'KYTE: sube, negativo a 0, sin código real/N no tocan');
$k = PriceImport::kyteStock([$it('A-1', 9), $it('A-1', 8)], $sheet);
ok($k['stock'] === [] && $k['report'][0]['tipo'] === 'stock_kyte_conflicto', 'KYTE: repetido con stock distinto no toca nada');
echo $fails ? "$fails fallas\n" : "OK\n"; exit($fails ? 1 : 0);
