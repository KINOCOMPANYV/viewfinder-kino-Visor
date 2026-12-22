<?php
/**
 * Envío, errores y reversión con base real de PRUEBAS (borra tablas), Hoja master y Shopify simulados. Nunca llama a la red.
 *   KINO_TEST_DB=1 DB_HOST=127.0.0.1 DB_DATABASE=kino_test DB_USERNAME=... DB_PASSWORD=... php tests/shopify_send_db_test.php
 */
if (getenv('KINO_TEST_DB') !== '1' || !str_contains((string) getenv('DB_DATABASE'), 'test')) { echo "SALTADA (sin base de pruebas)\n"; exit(0); }
putenv('SHOPIFY_SHOP=tienda-prueba'); putenv('SHOPIFY_ENVIO=1'); $_ENV['SHOPIFY_SHOP'] = 'tienda-prueba'; $_ENV['SHOPIFY_ENVIO'] = '1';
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/ShopifySync.php';

$db = getDB();
$db->exec('DROP TABLE IF EXISTS shopify_sends, inventory_loads, inventory_load_rows');
foreach (['043_inventory_loads.sql', '044_shopify_sends.sql'] as $f) {
    foreach (preg_split('/;\s*$/m', preg_replace('/^--.*$/m', '', (string) file_get_contents(__DIR__ . "/../migrations/$f"))) as $sql) {
        if (trim($sql) !== '' && !str_contains($sql, 'ALTER TABLE products') && !str_contains($sql, 'inventory_sku_cuts')) $db->exec($sql);
    }
}

$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }
$fails = function (callable $f): bool { try { $f(); return false; } catch (RuntimeException $e) { return true; } };

$hoja = [];
SheetWriter::$transport = function (string $method, string $url) use (&$hoja) {
    if ($method !== 'GET') throw new LogicException('Shopify no debe escribir en la Hoja master');
    return str_contains($url, 'fields=sheets') ? ['sheets' => [['properties' => ['sheetId' => 0, 'title' => 'Master']]]] : ['values' => $hoja];
};
// Shopify simulado: $shop[sku] = {stock, price}; $mode: '' | 'caida' (responde error de red) | 'perdida' (aplica y se pierde la respuesta)
$shop = []; $mode = ''; $mutations = 0; $locId = 'loc';
$api = new ShopifyApi(function (string $q, array $vars) use (&$shop, &$mode, &$mutations, &$locId) {
    if (str_contains($q, 'locations(')) return ['locations' => ['nodes' => [['id' => $locId, 'isActive' => true]]]];
    if (str_contains($q, 'productVariants(')) {
        $nodes = [];
        foreach ($shop as $sku => $s) $nodes[] = ['id' => "v-$sku", 'sku' => $s['sku'] ?? $sku, 'price' => $s['price'], 'inventoryPolicy' => 'DENY', 'product' => ['id' => "p-$sku", 'title' => $sku],
            'inventoryItem' => ['id' => "i-$sku", 'tracked' => true, 'inventoryLevel' => ['quantities' => [['quantity' => $s['stock']]]]]];
        return ['productVariants' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => $nodes]];
    }
    $mutations++;
    if ($mode === 'caida') throw new RuntimeException('HTTP 502');
    if (str_contains($q, 'inventorySetQuantities')) {
        foreach ($vars['input']['quantities'] as $x) if ($shop[substr($x['inventoryItemId'], 2)]['stock'] !== $x['changeFromQuantity']) return ['inventorySetQuantities' => ['userErrors' => [['message' => 'cambió']]]];
        foreach ($vars['input']['quantities'] as $x) $shop[substr($x['inventoryItemId'], 2)]['stock'] = $x['quantity'];
        if ($mode === 'perdida') throw new RuntimeException('timeout');
        return ['inventorySetQuantities' => ['userErrors' => []]];
    }
    foreach ($vars['v'] as $x) $shop[substr($x['id'], 2)]['price'] = $x['price'];
    return ['productVariantsBulkUpdate' => ['userErrors' => []]];
});
$reset = function () use (&$hoja, &$shop, &$mode, &$mutations) {
    $hoja = [['SKU', 'PRICE', 'STOCK'], ['A-1', 100, 10], ['A-2', 100, 8], ['A-3', 100, '']];
    $shop = ['A-1' => ['stock' => 1, 'price' => '1.00'], 'A-2' => ['stock' => 2, 'price' => '2.00'], 'A-3' => ['stock' => 9, 'price' => '280.00']];
    $mode = ''; $mutations = 0;
};
$preview = fn() => ShopifySync::preview($db, $api, 'admin');

$reset(); $id = $preview();
ok($mutations === 0, 'la vista previa no escribe nada');
$r = ShopifySync::send($db, $api, $id, 'admin', false);
ok($r['status'] === 'sent' && $shop['A-1']['stock'] === 7 && $shop['A-2']['stock'] === 5, 'envía existencias y relee Shopify');
ok($shop['A-1']['price'] === '1.00' && $shop['A-3']['stock'] === 9, 'sin marcar precios no los toca; STOCK vacío no se publica');
ok($fails(fn() => ShopifySync::send($db, $api, $id, 'admin', false)), 'no se envía dos veces');
$r = ShopifySync::revert($db, $api, $id);
ok($r['status'] === 'reverted' && $shop['A-1']['stock'] === 1 && $shop['A-2']['stock'] === 2, 'reversión');

$reset(); $id = $preview(); ShopifySync::send($db, $api, $id, 'admin', true);
ok($shop['A-1']['price'] === '280.00', 'con la casilla envía precios');
$shop['A-1']['stock'] = 6; // venta posterior
$r = ShopifySync::revert($db, $api, $id);
ok($r['status'] === 'revert_partial' && $shop['A-1']['stock'] === 6 && $shop['A-2']['stock'] === 2 && $shop['A-1']['price'] === '1.00', 'revertir no pisa una venta posterior');

$reset(); $old = $preview(); $id = $preview();
ok($fails(fn() => ShopifySync::send($db, $api, $old, 'admin', false)), 'solo se envía la vista previa más nueva');
$hoja[1][2] = ''; $hoja[2][2] = 20;
$fails(fn() => ShopifySync::send($db, $api, $id, 'admin', false));
ok($mutations === 0 && $shop['A-1']['stock'] === 1, 'si la Hoja master cambió, no se envía el valor viejo');

$reset(); $id = $preview(); $shop['A-1']['stock'] = 0; // venta entre la vista previa y el envío
$r = ShopifySync::send($db, $api, $id, 'admin', false);
ok($r['status'] === 'partial' && $r['rechazado'] === 2 && $shop['A-1']['stock'] === 0, 'venta intermedia: Shopify rechaza el lote, nada se pisa');

$reset(); $id = $preview(); $mode = 'caida';
$r = ShopifySync::send($db, $api, $id, 'admin', false);
ok($r['status'] === 'partial' && $r['sin_confirmar'] === 2, 'caída: queda «sin respuesta», no como éxito');
$mode = ''; $r = ShopifySync::send($db, $api, $preview(), 'admin', false);
ok($r['status'] === 'sent' && $shop['A-1']['stock'] === 7, 'recuperación con una nueva vista previa');

$reset(); $id = $preview(); $mode = 'perdida';
$r = ShopifySync::send($db, $api, $id, 'admin', false); $mode = '';
$r = ShopifySync::revert($db, $api, $id);
ok($r['status'] === 'revert_partial' && $shop['A-1']['stock'] === 7, 'respuesta perdida: no revierte lo que no puede confirmar');

$reset(); $id = $preview();
$db->exec("INSERT INTO inventory_loads (id, source, file_name, file_hash, cut_at, status) VALUES (1, 'SYS', 'a', 'h', NOW(), 'incompleta')");
$db->exec("INSERT INTO inventory_load_rows (load_id, sku, status, applied) VALUES (1, 'A-1', 'cambio', 3)");
$r = ShopifySync::send($db, $api, $id, 'admin', false);
ok($r['omitido'] === 1 && $shop['A-1']['stock'] === 1 && $shop['A-2']['stock'] === 5, 'código de una carga sin confirmar no se publica');

$reset(); $id = $preview(); ShopifySync::send($db, $api, $id, 'admin', false); $shop['A-1']['stock'] = 4;
ok(ShopifySync::verify($db, $api, $id)['status'] === 'sent', 'una venta posterior no cambia el estado de un envío confirmado');

$reset(); $id = $preview(); ShopifySync::send($db, $api, $id, 'admin', false); $mode = 'perdida';
ShopifySync::revert($db, $api, $id); $mode = '';
ok(ShopifySync::verify($db, $api, $id)['status'] === 'reverted', 'reversión sin respuesta: «Comprobar» la cierra');

$reset(); $id = $preview(); ShopifySync::send($db, $api, $id, 'admin', false); $db->exec("UPDATE shopify_sends SET status = 'sending' WHERE id = $id");
ok(ShopifySync::verify($db, $api, $id)['status'] === 'sent' || ShopifySync::load($db, $id)['status'] === 'sent', 'envío interrumpido: «Comprobar» lo cierra leyendo Shopify');

$reset(); $id = $preview(); putenv('SHOPIFY_ENVIO=0'); $_ENV['SHOPIFY_ENVIO'] = '0';
ok($fails(fn() => ShopifySync::send($db, $api, $id, 'admin', false)) && $mutations === 0, 'sin SHOPIFY_ENVIO=1 no se envía');

// Auditoría de Codex sobre c036672: una regresión por hallazgo
putenv('SHOPIFY_ENVIO=1'); $_ENV['SHOPIFY_ENVIO'] = '1';
$changes = fn(int $id) => ShopifySync::load($db, $id)['plan']['changes'];

$db->exec('DELETE FROM inventory_load_rows'); $db->exec('DELETE FROM inventory_loads'); // quita el bloqueo de la prueba anterior

// 1. Envío interrumpido con cambios sin procesar
$reset(); $id = $preview(); $mode = 'caida';
$r = ShopifySync::send($db, $api, $id, 'admin', true); $mode = '';
ok($r['status'] === 'partial' && $r['pendiente'] === 2, '1: lo que quedó sin procesar no es éxito');
$db->exec("UPDATE shopify_sends SET status = 'sending' WHERE id = $id");
ok(ShopifySync::verify($db, $api, $id)['status'] === 'partial', '1: «Comprobar» tampoco lo da por exitoso');

// 2. Identidad antes de enviar
foreach (['SKU' => function () use (&$shop) { $shop['A-1']['sku'] = 'OTRO-1'; }, 'duplicado' => function () use (&$shop) { $shop['A-9'] = ['sku' => 'A-1', 'stock' => 1, 'price' => '1.00']; }] as $what => $change) {
    $reset(); $id = $preview(); $change();
    $r = ShopifySync::send($db, $api, $id, 'admin', false);
    ok($r['omitido'] === 1 && $shop['A-1']['stock'] === 1 && $shop['A-2']['stock'] === 5, "2: $what cambiado desde la vista previa se omite");
}
$reset(); $id = $preview(); $locId = 'otra';
ok($fails(fn() => ShopifySync::send($db, $api, $id, 'admin', false)) && $mutations === 0, '2: ubicación cambiada no envía nada');
$locId = 'loc';

// 3. Reversión antigua
$reset(); $first = $preview(); ShopifySync::send($db, $api, $first, 'admin', false);
$hoja[1][2] = 20; ShopifySync::send($db, $api, $preview(), 'admin', false);
$hoja[1][2] = 10; ShopifySync::send($db, $api, $preview(), 'admin', false); // vuelve al valor del primer envío
$r = ShopifySync::revert($db, $api, $first);
ok($r['status'] === 'revert_partial' && $shop['A-1']['stock'] === 7 && $shop['A-2']['stock'] === 2, '3: no sobrescribe envíos posteriores');
$reset(); $id = $preview(); ShopifySync::send($db, $api, $id, 'admin', false);
$shop['A-1']['stock'] = 4; ShopifySync::verify($db, $api, $id); $shop['A-1']['stock'] = 7;
ShopifySync::revert($db, $api, $id);
ok($shop['A-1']['stock'] === 7, '3: tras un movimiento detectado no revierte aunque el valor coincida');

// 4. Piloto con A-1 y A1
$reset(); $shop['A1'] = ['stock' => 3, 'price' => '1.00'];
$id = ShopifySync::preview($db, $api, 'admin', ['A-1']);
$p = ShopifySync::load($db, $id)['plan'];
ok(!$p['changes'] && count($p['ambiguos']) === 1, '4: el piloto no esconde la ambigüedad A-1 / A1');

// 5. Precio cambiado en Shopify desde la vista previa
$reset(); $id = $preview(); $shop['A-1']['price'] = '99.00';
$r = ShopifySync::send($db, $api, $id, 'admin', true);
$why = array_column(array_filter($changes($id), fn($c) => $c['st'] === 'omitido'), 'motivo');
ok($r['status'] === 'partial' && $shop['A-1']['price'] === '99.00' && $shop['A-2']['price'] === '280.00' && $why === ['el precio cambió en Shopify'], '5: precio cambiado se omite y se reporta');
exit($fail ? 1 : 0);
