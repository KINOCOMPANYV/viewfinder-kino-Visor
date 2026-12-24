<?php
/** Inventario externo (SYS PLUS): lectura por páginas y comparación. Sin base de datos ni red: php tests/external_inventory_test.php */
require __DIR__ . '/../config/database.php';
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
$cmp = fn(array $items, ?string $c = '2026-12-24 07:00:00', array $cuts = []) => ExternalInventory::compare($items, $c, $sheet, $cuts);
$one = fn($sku, $stock, $price, ...$x) => $cmp([['sku' => $sku, 'stock' => $stock, 'precio' => $price]], ...$x)['rows'][0];

$r = $cmp([['sku' => '613B-C2', 'stock' => 0, 'precio' => 50000]]);
ok(count($r['rows']) === 1 && $r['rows'][0]['stock'] === 'cambio' && $r['rows'][0]['stock_new'] === 0 && in_array('613B-C3', $r['absent'], true) && !in_array('613B-C2', $r['absent'], true), 'Cero explícito solo para esa variante; la que no llega no se toca');
$r = $one('M:8329-2', 12, 65000);
ok($r['sku'] === 'M:8329-2' && $r['stock'] === 'igual' && $r['price'] === 'cambio' && $r['price_new'] === 65000.0, 'Código con dos puntos exacto; el precio cambia aunque el stock sea igual');
ok($one('0012', 1, 100)['stock'] === 'igual' && $cmp([['sku' => '12', 'stock' => 1, 'precio' => 100]])['unknown'] === ['12'], 'Los ceros iniciales cuentan');
ok($cmp([['sku' => 'M8329-2', 'stock' => 1, 'precio' => 100]])['unknown'] === ['M8329-2'] && $one('613b-c2', 1, 100)['stock'] === 'revisar', 'Un código parecido no se cruza');
ok($cmp([['sku' => 12, 'stock' => 1, 'precio' => 1]])['rows'][0]['note'] === 'Código vacío o no es texto', 'Un código que llega como número queda por revisar');
foreach ([null, '', -1, 2.5, '2,5', true, 'x'] as $bad) { $r = $one('613B-C2', $bad, 50000); ok($r['stock'] === 'revisar' && $r['stock_new'] === null && $r['price'] === 'igual', 'Stock inválido por revisar, sin frenar el precio: ' . var_export($bad, true)); }
foreach ([null, '', 0, -5, '55.000,00', 'x', true] as $bad) { $r = $one('613B-C2', 20, $bad); ok($r['price'] === 'revisar' && $r['price_new'] === null && $r['stock'] === 'igual', 'Precio inválido por revisar, sin frenar el stock: ' . var_export($bad, true)); }
$r = $cmp([['sku' => '613B-C2', 'stock' => 1, 'precio' => 1], ['sku' => '613b-c2', 'stock' => 2, 'precio' => 1]]);
ok(count($r['rows']) === 1 && $r['rows'][0]['stock'] === 'revisar' && $r['rows'][0]['price'] === 'revisar', 'Repetido en la respuesta: por revisar');
ok($one('D-1', 9, 100)['stock'] === 'revisar' && $cmp([['sku' => 'NUEVO-1', 'stock' => 9, 'precio' => 1]])['unknown'] === ['NUEVO-1'], 'Repetido o ausente en la Hoja master: por revisar');
ok($one('F-1', 9, 100)['stock'] === 'revisar' && $one('T-1', 3, 1000)['price'] === 'revisar', 'Fórmula en stock o precio ilegible en la Hoja master: por revisar');
ok($one('V-1', 4, 100)['stock'] === 'cambio' && $one('V-1', 4, 100)['price'] === 'cambio', 'Vacío en la Hoja master se muestra como cambio');
$cuts = ['613B-C2' => '2026-12-24 09:00:00'];
ok($one('613B-C2', 9, 50000, '2026-12-24 07:00:00', $cuts)['stock'] === 'revisar' && $one('613B-C2', 9, 50000, null, $cuts)['stock'] === 'revisar'
    && $one('613B-C2', 9, 50000, '2026-12-24 10:00:00', $cuts)['stock'] === 'cambio', 'Un conteo o carga más reciente que el corte manda');

$r = $one(' 613B-C2', 20, 50000);
ok($r['sku'] === '613B-C2' && $r['stock'] === 'igual' && $r['price'] === 'igual', 'Un espacio al inicio del código no impide el cruce');
ok(str_contains($one('613B-C2', -4, 50000)['note'], 'negativo en SYS PLUS (-4)'), 'El negativo se muestra y nunca pasa a 0');
$r = $cmp([['sku' => ' 613B-C2', 'stock' => 1, 'precio' => 1], ['sku' => '613B-C2', 'stock' => 2, 'precio' => 1]])['rows'];
ok(count($r) === 1 && $r[0]['stock'] === 'revisar' && str_contains($r[0]['note'], '« 613B-C2» y «613B-C2»'), 'El mismo código con y sin espacio en SYS PLUS: por revisar');
ok(!$read(['1' => $pg([$a]) + ['total' => 2]])[0] && $read(['1' => $pg([$a]) + ['total' => 1]])[0], 'Si no llegan todos los artículos anunciados: bloqueada');

// Conector SYS PLUS con red simulada
$vars = ['SYSPLUS_USER' => 'u', 'SYSPLUS_PASSWORD' => 'CLAVE-SECRETA', 'SYSPLUS_NIT' => '0123', 'SYSPLUS_COMPANIA' => 'X'];
$set = function (array $v) { foreach ($v as $k => $x) putenv($x === '' ? $k : "$k=$x"); };
$set(array_fill_keys(array_keys($vars), ''));
putenv('SYSPLUS_URL');
SysPlusApi::$wait = 0;
$calls = [];
$answers = [];
SysPlusApi::$transport = function (string $m, string $url, array $h, ?string $body) use (&$calls, &$answers) { $calls[] = [$m, $url, $h, $body]; return array_shift($answers) ?? [500, 'TOKEN-1']; };
$sys = function (array $list) use (&$calls, &$answers): array {
    $calls = []; $answers = $list; $api = new SysPlusApi(); $stats = [];
    $stats = ['requests' => 0, 'pages' => 0];
    try { return [ExternalInventory::collect($api->page(...), $stats), '', $api->requests]; } catch (RuntimeException $e) { return [null, $e->getMessage(), $api->requests]; }
};
$art = fn(array $rows, $next = null, ?int $total = null) => [200, json_encode(['data' => $rows, 'pagination' => ['total' => $total ?? count($rows), 'nextPage' => $next]])];
$x = fn($c, $e = 1, $p = 100) => ['CODIGO' => $c, 'EXISTEN' => $e, 'PRECIO' => $p];
$login = [200, '{"token":"TOKEN-1"}'];

[$r, $err] = $sys([$login]);
ok(!$r && !$calls && str_contains($err, 'SYSPLUS_USER'), 'Sin variables: cero peticiones');
$set($vars);
putenv('SYSPLUS_URL=http://api.dev.sysplus.co/api');
ok(!$sys([$login])[0] && !$calls, 'Sin https: cero peticiones');
foreach (['https://api.real.test/api', ' https://api.real.test/api/ ', 'https://api.real.test/api/login', 'https://api.real.test/api/login/'] as $real) {
    putenv("SYSPLUS_URL=$real");
    ok($sys([$login, $art([$x('A-1')])])[0] && $calls[0][1] === 'https://api.real.test/api/login' && str_starts_with($calls[1][1], 'https://api.real.test/api/traeArticulos?'), "Dirección real «{$real}»: todas las peticiones van ahí");
}
putenv('SYSPLUS_URL');
[$r, , $n] = $sys([$login, $art([$x('A-1', -3)], 2, 2), $art([$x(' B-1')], null, 2)]);
ok($r && $n === 3 && $r['cut'] === null && $r['items'][0] === ['sku' => 'A-1', 'stock' => -3, 'precio' => 100] && $r['items'][1]['sku'] === ' B-1', 'Una sesión y dos páginas; los datos pasan sin tocar');
ok($calls[0][0] === 'POST' && json_decode($calls[0][3], true)['nit'] === '0123' && $calls[1][0] === 'GET' && str_contains($calls[1][1], '/traeArticulos?') && in_array('Authorization: Bearer TOKEN-1', $calls[1][2], true), 'Solo login y traeArticulos; el NIT va como texto');
[$r, , $n] = $sys([$login, [502, ''], $art([$x('A-1')])]);
ok($r && $n === 3, 'Falla temporal: un reintento');
ok($sys([$login, [0, ''], [0, '']])[2] === 3 && $sys([[500, '']])[2] === 1, 'Se detiene tras el reintento; el inicio de sesión no se reintenta');
foreach ([[401, 'CLAVE-SECRETA'], [429, 'TOKEN-1'], [302, 'TOKEN-1'], [200, 'TOKEN-1 no json'], [200, '{"data":[{}],"pagination":{"total":1,"nextPage":null}}'], [200, '{"data":[]}']] as $bad) {
    [$r, $err, $n] = $sys([$login, $bad]);
    ok(!$r && $n === 2 && !preg_match('/CLAVE|TOKEN/', $err), "Respuesta mala ({$bad[0]}): bloqueada, sin insistir ni mostrar secretos");
}
ok(!$sys([[401, '']])[0] && count($calls) === 1, 'Clave rechazada: un solo intento');

// --- Códigos que Google Sheets guardó como fecha ---
$sheetF = [['SKU', 'STOCK'], [2279206, 5], [312, 7], ['A-1', 9]];
$sheetV = [['SKU', 'STOCK'], ['8140-4', '5'], ['312', '7'], ['A-1', '9']];
$got = ExternalInventory::visibleSkus($sheetF, $sheetV);
ok(array_column($got, 0) === ['SKU', '8140-4', '312', 'A-1'] && $got[1][1] === 5, 'Código guardado como fecha: se compara como se ve en la hoja');
foreach (['otra fila' => ['A-2', '9'], 'fila de menos' => null] as $what => $last) {
    try {
        ExternalInventory::visibleSkus($sheetF, $last ? array_replace($sheetV, [3 => $last]) : array_slice($sheetV, 0, 3));
        ok(false, "Hoja cambiada entre lecturas ($what): bloqueada");
    } catch (RuntimeException $e) {
        ok(true, "Hoja cambiada entre lecturas ($what): bloqueada");
    }
}

// --- Código que se volvió fecha y quedó escrito como número (46061 = 8-2) ---
$values = [['SKU', 'NAME', 'PRICE', 'STOCK'], ['8-2', 'ESTUCHE', 35000, 81], ['46061', 'Estuche ', 35000, 81], ['11-92', 'RELOJ', 10000, 5], ['33909', 'RELOJ', 9000, 7],
    ['46242', 'OTRO', 1, 1], ['8-8', 'ESTUCHE', 1, 1], ['46089', 'SOLO', 1, 1]];
$twins = ExternalInventory::dateTwins($values);
ok($twins === [46061 => '8-2', 33909 => '11-92'], 'Se convierte solo si la hoja tiene ese código con el mismo nombre');
$dated = ExternalInventory::sheet($values);
$items = [['sku' => '8-2', 'stock' => 80, 'precio' => 35000], ['sku' => '11-92', 'stock' => 5, 'precio' => 10000]];
$res = ExternalInventory::compare($items, null, $dated);
ok(array_column($res['repaired'], 'to', 'from') === [46061 => '8-2', 33909 => '11-92'] && $res['repaired'][0]['row'] === 3 && $res['absent'] === ['46242', '8-8', '46089'], 'Los códigos dañados ya no salen como faltantes');
ok($res['rows'][0]['stock'] === 'cambio' && $res['rows'][0]['price'] === 'igual' && $res['rows'][0]['stock_old'] === 81, 'Fila repetida con los mismos datos: compara normal, sin sumar');
ok($res['rows'][1]['stock'] === 'revisar' && $res['rows'][1]['price'] === 'revisar' && str_contains($res['rows'][1]['note'], 'fila 5 como 33909, con stock 7 y precio 9000'), 'Fila repetida con otros datos: por revisar');
$res = ExternalInventory::compare([...$items, ['sku' => '46061', 'stock' => 81, 'precio' => 35000]], null, $dated);
ok(count($res['repaired']) === 1 && count($res['rows']) === 3 && $res['rows'][0]['note'] === '', 'Si SYS PLUS tiene ese número como código, no se convierte');

// --- Repetidos, discrepancias de código y categorías ---
$sheetC = ExternalInventory::sheet([['SKU', 'NAME', 'CATEGORY', 'PRICE', 'STOCK'], ['8-2', 'ESTUCHE', 'Económicos', 1, 1], ['46061', 'ESTUCHE', '', 1, 2], ['K6-1', 'A', 'ECONOMICOS', 1, 1],
    ['DUP-1', 'B', 'LUXUR', 1, 1], ['dup-1', 'B', 'LUXUR', 1, 1], ['abc', 'C', '', 1, 1]]);
$res = ExternalInventory::compare([['sku' => '8-2', 'stock' => 1, 'precio' => 1], ['sku' => 'K-6-1', 'stock' => 1, 'precio' => 1], ['sku' => 'ABC', 'stock' => 1, 'precio' => 1],
    ['sku' => 'Z-1', 'stock' => 1, 'precio' => 1], ['sku' => ' Z-1', 'stock' => 1, 'precio' => 1]], null, $sheetC);
$found = array_map(fn($c) => "{$c['kind']}|{$c['sku']}|{$c['other']}|{$c['category']}", $res['codes']);
ok($found === ['danado|8-2|46061|Económicos', 'hoja|dup-1||LUXUR', 'escrito|abc|ABC|Sin categoría', 'sys|Z-1||Solo en SYS PLUS', 'parecido|K6-1|K-6-1|Económicos'], 'Marca todo repetido o discrepancia de código, esté o no en SYS PLUS');
ok($res['categories'] === ['K6-1' => 'Económicos', 'dup-1' => 'LUXUR'] && array_column($res['rows'], 'category') === ['Económicos', 'Sin categoría'], 'Categoría de la Hoja master, sin distinguir tildes ni mayúsculas');

echo $fail ? "\n$fail fallas\n" : "\nTodo bien\n";
exit($fail ? 1 : 0);
