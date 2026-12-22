<?php
/**
 * Fase 2 (plan KINO v1.1): reglas puras de ubicaciones, traslados y consolidación del conteo. No necesita base.
 *   php tests/inventario_ubicaciones_test.php
 */
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/InventoryCount.php';

$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }

// Estantes
ok(InventoryLocations::key(' b-07 ') === 'B-07' && InventoryLocations::key("B\t-07") !== 'B-07', 'Estante: mayúsculas y espacios no crean otro estante');
ok(InventoryLocations::clean("A\x00 03") === 'A 03', 'Estante: se quitan caracteres de control');
$long = false; try { InventoryLocations::clean(str_repeat('x', 101)); } catch (InvalidArgumentException $e) { $long = true; }
ok($long, 'Estante: más de 100 caracteres se rechaza');

// Traslados: 8 + 4, el total no cambia; bloqueos
$locs = ['A-03' => 8, 'B-07' => 4, 'C-01' => null];
ok(InventoryLocations::transferError($locs, 'A-03', 'B-07', 2) === null, 'Traslado 2 de A-03 a B-07 permitido');
ok(str_contains((string) InventoryLocations::transferError($locs, 'A-03', 'B-07', 9), 'insuficiente'), 'Traslado con saldo insuficiente bloqueado');
ok(InventoryLocations::transferError($locs, 'A-03', 'A-03', 1) !== null, 'Mismo estante de origen y destino bloqueado');
ok(InventoryLocations::transferError($locs, 'A-03', 'B-07', 0) !== null, 'Cantidad 0 bloqueada');
ok(InventoryLocations::transferError($locs, 'C-01', 'B-07', 1) !== null, 'Origen sin cantidad verificada bloqueado');
ok(InventoryLocations::transferError($locs, 'A-03', 'C-01', 1) !== null, 'Destino sin cantidad verificada bloqueado (no se inventa reparto)');
ok(InventoryLocations::transferError($locs, 'A-03', 'Z-99', 1) === null, 'Destino nuevo permitido (se crea como extra)');

// «Por distribuir»
ok(InventoryLocations::undistributed(12, [8, 4]) === null, 'Reparto 8 + 4 = 12: nada por distribuir');
ok(InventoryLocations::undistributed(14, [8, 4]) === 2, 'SYS sube a 14 y el reparto es 12: «Por distribuir» +2');
ok(InventoryLocations::undistributed(12, [8, null]) === null, 'Reparto incompleto: no se inventa cifra');
ok(InventoryLocations::undistributed(12, [null]) === null && InventoryLocations::undistributed(null, [3]) === null, 'Sin reparto o Master vacío: nada');

// Consolidación
$L = fn($sku, $loc, $qty, $mark = 'normal') => ['sku' => $sku, 'loc_key' => $loc, 'location' => $loc, 'qty' => $qty, 'mark' => $mark];
$item = fn($m) => ['master_at_open' => $m, 'first_at' => '2026-12-22 10:00:00', 'decision' => ''];
$now = fn($stock, $locs = [], $moved = false) => ['stock' => $stock, 'in_sheet' => true, 'locs' => $locs, 'moved_after' => $moved];

$r = InventoryCount::consolidate([$L('312-2', 'A-03', 7), $L('312-2', 'B-07', 3)], ['312-2' => $item(12)], ['312-2' => $now(12, ['A-03' => 8, 'B-07' => 4])])['312-2'];
ok($r['total'] === 10 && $r['diff'] === -2 && $r['needsReason'], 'Ejemplo del plan: 7 + 3 = 10 frente a 12 → diferencia −2 con motivo');
ok((bool) array_filter($r['blockers'], fn($b) => str_contains($b, 'segundo conteo')), 'Con diferencia exige segundo conteo igual por estante');
$r = InventoryCount::consolidate([$L('312-2', 'A-03', 7), $L('312-2', 'B-07', 3), $L('312-2', 'A-03', 7), $L('312-2', 'B-07', 3)], ['312-2' => $item(12)], ['312-2' => $now(12, ['A-03' => 8, 'B-07' => 4])])['312-2'];
ok($r['blockers'] === [] && $r['total'] === 10, 'Segundo conteo igual: listo para aprobar');
$r = InventoryCount::consolidate([$L('312-2', 'A-03', 7), $L('312-2', 'A-03', 6)], ['312-2' => $item(12)], ['312-2' => $now(12, ['A-03' => null])])['312-2'];
ok($r['total'] === 6 && $r['blockers'], 'Recuento distinto: vale el último y sigue pidiendo confirmación');
$r = InventoryCount::consolidate([$L('312-2', 'A-03', 12)], ['312-2' => $item(12)], ['312-2' => $now(12, ['A-03' => 8, 'B-07' => 4])])['312-2'];
ok((bool) array_filter($r['blockers'], fn($b) => str_contains($b, 'Faltan ubicaciones')), 'Cobertura parcial (falta B-07): no reemplaza el total');
$r = InventoryCount::consolidate([$L('312-3', 'A-04', 5)], ['312-3' => $item(5)], ['312-3' => $now(5, ['A-04' => null])])['312-3'];
ok($r['blockers'] === [] && $r['diff'] === 0, 'Sin diferencia y un solo conteo: listo');
foreach (['sin_etiqueta', 'dudosa', 'danado'] as $m) {
    $r = InventoryCount::consolidate([$L('X-1', 'A', null, $m)], ['X-1' => $item(3)], ['X-1' => $now(3)])['X-1'];
    ok((bool) $r['blockers'], "Marca «{$m}»: queda para revisión, cero escrituras");
}
$r = InventoryCount::consolidate([$L('X-1', 'A', 0, 'cero')], ['X-1' => $item(0)], ['X-1' => $now(0)])['X-1'];
ok($r['blockers'] === [] && $r['total'] === 0, 'Cero confirmado sobre Master 0: aprobable');
$r = InventoryCount::consolidate([$L('X-1', 'A', 4)], ['X-1' => $item(4)], ['X-1' => $now(6)])['X-1'];
ok((bool) array_filter($r['blockers'], fn($b) => str_contains($b, 'cambió durante')), 'Master cambió durante el conteo (venta o SYS): volver a contar');
$r = InventoryCount::consolidate([$L('X-1', 'A', 4)], ['X-1' => $item(4)], ['X-1' => $now(4, [], true)])['X-1'];
ok((bool) array_filter($r['blockers'], fn($b) => str_contains($b, 'traslado')), 'Traslado durante el conteo: volver a contar');
$r = InventoryCount::consolidate([$L('X-1', 'A', 4)], ['X-1' => $item(null)], ['X-1' => $now(null)])['X-1'];
ok((bool) array_filter($r['blockers'], fn($b) => str_contains($b, 'no tiene cantidad')), 'Master vacío: verificar antes de la primera cifra');
$r = InventoryCount::consolidate([$L('X-1', 'A', 4)], ['X-1' => $item(4)], ['X-1' => ['in_sheet' => false] + $now(4)])['X-1'];
ok((bool) array_filter($r['blockers'], fn($b) => str_contains($b, 'Hoja master')), 'Producto fuera de la Hoja master: no se aplica');

echo $fail ? "\n$fail fallas\n" : "\nTodo bien\n";
exit($fail ? 1 : 0);
