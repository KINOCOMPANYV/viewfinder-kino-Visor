<?php
/**
 * /api/inventario (permiso de inventario, con KINO_KYTE_INVENTARIO=1). Plan KINO v1.1, fase 2.
 * GET  ?skus=A,B          → ubicaciones con cantidad, «por distribuir» y fecha del último conteo
 * GET  ?historial=SKU     → historial del código
 * POST JSON (cabecera X-CSRF-Token) {accion, op, sku, ...}:
 *   principal {ubicacion, antes}   → UBICACION de la Hoja master (mismo guardado del alistado) y visor
 *   extra {ubicacion} | renombrar {de, a, version} | quitar {ubicacion, version}
 *   trasladar {de, a, cantidad}    → cambia el reparto; el total y la Hoja master no cambian
 *   capturar {conteo, ubicacion, cantidad, marca} | deshacer {conteo, linea}   (conteo desde el celular)
 * Ninguna acción cambia STOCK. Errores: 400 dato inválido, 409 conflicto o regla, 502 Hoja master.
 */
require_once __DIR__ . '/../services/InventoryCount.php';

requirePerm('inventory');
$user = userName();
session_write_close();
header('Cache-Control: no-store');
$db = getDB();

$locsOut = function (array $skus) use ($db): array {
    $st = $db->prepare('SELECT sku, ' . stockSql() . ' AS stock FROM products WHERE sku IN (' . implode(',', array_fill(0, count($skus), '?')) . ')');
    $st->execute($skus);
    $stock = array_column($st->fetchAll(PDO::FETCH_ASSOC), 'stock', 'sku');
    $out = [];
    foreach (InventoryLocations::forSkus($db, $skus) as $sku => $p) {
        $master = isset($stock[$sku]) && $stock[$sku] !== null ? (int) $stock[$sku] : null;
        $out[$sku] = ['main' => $p['main'], 'locs' => $p['locs'], 'porDistribuir' => InventoryLocations::undistributed($master, array_column($p['locs'], 'qty'))];
    }
    return $out;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    if (isset($_GET['historial'])) jsonResponse(['items' => InventoryLocations::history($db, (string) $_GET['historial'])]);
    $skus = array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($_GET['skus'] ?? ''))), 'strlen'))), 0, 200);
    jsonResponse(['items' => $skus ? $locsOut($skus) : (object) []]);
}

if (!hash_equals($_SESSION['csrf_token'] ?? '', (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) jsonResponse(['error' => 'La sesión expiró: recarga la página.'], 403);
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) jsonResponse(['error' => 'Petición inválida.'], 400);
$s = fn(string $k): string => is_scalar($in[$k] ?? null) ? (string) $in[$k] : '';
$sku = trim($s('sku'));
$op = $s('op');
try {
    if ($sku === '') throw new InvalidArgumentException('Falta el código.');
    $r = match ($s('accion')) {
        'principal' => InventoryLocations::setMain($db, $sku, $s('ubicacion'), $user, $op, $s('antes')),
        'extra' => InventoryLocations::addExtra($db, $sku, $s('ubicacion'), $user, $op),
        'renombrar' => InventoryLocations::renameExtra($db, $sku, $s('de'), $s('a'), (int) $s('version'), $user, $op),
        'quitar' => InventoryLocations::removeExtra($db, $sku, $s('ubicacion'), (int) $s('version'), $user, $op),
        'trasladar' => InventoryLocations::transfer($db, $sku, $s('de'), $s('a'), (int) $s('cantidad'), $user, $op),
        'capturar' => InventoryCount::capture($db, (int) $s('conteo'), $op, $sku, $s('ubicacion'),
            $s('cantidad') === '' ? null : (int) $s('cantidad'), $s('marca') ?: 'normal', $user),
        'deshacer' => (function () use ($db, $s) { InventoryCount::undo($db, (int) $s('conteo'), (int) $s('linea')); return ['ok' => true]; })(),
        default => throw new InvalidArgumentException('Acción desconocida.'),
    };
    if (in_array($s('accion'), ['capturar', 'deshacer'], true)) jsonResponse($r);
    $fresh = $locsOut([$sku]);
    jsonResponse($r + ['fila' => reset($fresh) ?: null]);
} catch (InvalidArgumentException $e) {
    jsonResponse(['error' => $e->getMessage()], 400);
} catch (ConflictException | DomainException $e) {
    $fresh = $sku !== '' ? $locsOut([$sku]) : [];
    jsonResponse(['error' => $e->getMessage(), 'conflicto' => $e instanceof ConflictException, 'fila' => reset($fresh) ?: null], 409);
} catch (Throwable $e) {
    // Hoja master o Google: no se guardó nada en el visor (la transacción se deshace)
    jsonResponse(['error' => 'No se pudo guardar: ' . $e->getMessage() . '. No se cambió nada; vuelve a intentar.'], 502);
}
