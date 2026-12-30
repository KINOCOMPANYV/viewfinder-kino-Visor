<?php
/**
 * Cambiar el stock de un producto a mano (POST /admin/products/stock, header X-CSRF-TOKEN; permiso «Stock»).
 *   sku=CODIGO & stock=12
 * La Hoja master manda en el stock: se escribe primero su columna STOCK y luego el visor (si la hoja falla, no se guarda nada).
 * Queda registro en inventory_moves (kind «manual»: quién, antes y ahora). La próxima carga de SYS o conteo puede volver a cambiarlo.
 */
$csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrfHeader)) {
    jsonResponse(['error' => 'Token CSRF inválido. Recarga la página.'], 403);
}
$sku = trim((string) ($_POST['sku'] ?? ''));
$raw = trim((string) ($_POST['stock'] ?? ''));
if ($sku === '' || !preg_match('/^\d{1,6}$/', $raw)) {
    jsonResponse(['error' => 'Escribe el stock en números enteros (0 o más).'], 400);
}
$new = (int) $raw;
$db = getDB();
$st = $db->prepare('SELECT sku, in_sheet, stock FROM products WHERE sku = ? LIMIT 1');
$st->execute([$sku]);
$p = $st->fetch(PDO::FETCH_ASSOC);
if (!$p) jsonResponse(['error' => 'Ese código no existe en el visor.'], 404);
if ((int) $p['in_sheet'] !== 1) jsonResponse(['error' => 'Ese producto no está en la Hoja master (es «Solo Drive»): su stock no se puede editar aquí.'], 409);
$old = $p['stock'] === null ? null : (int) $p['stock'];
if ($old === $new) jsonResponse(['ok' => true, 'stock' => $new, 'message' => 'Sin cambios']);

require_once __DIR__ . '/../services/SheetWriter.php';
try {
    SheetWriter::writeColumns($db, ['STOCK' => [$sku => $new]]);
} catch (\Throwable $e) {
    jsonResponse(['error' => 'No se pudo escribir en la Hoja master: ' . $e->getMessage()], 502);
}
$db->prepare('UPDATE products SET stock = ?, updated_at = NOW() WHERE sku = ?')->execute([$new, $sku]);
try {
    $db->prepare("INSERT INTO inventory_moves (op_id, kind, sku, qty, detail, created_by) VALUES (?, 'manual', ?, ?, ?, ?)")
        ->execute([bin2hex(random_bytes(16)), $sku, $new, 'Stock a mano: antes ' . ($old ?? 'vacío') . ', ahora ' . $new,
            userName() !== '' ? userName() : 'Admin']);
} catch (\Throwable $e) {
    error_log('stock manual (registro): ' . $e->getMessage());
}
jsonResponse(['ok' => true, 'stock' => $new, 'message' => '📦 ' . $sku . ': stock ' . ($old ?? 'vacío') . ' → ' . $new . ' (guardado en la Hoja master)']);
