<?php
/**
 * /pedidos/{id}/editar — el personal edita un pedido como en KYTE (detalle → «Editar» → Vender con el carrito del pedido →
 * «Guardar pedido»). Solo mientras está «Recibido» (en KYTE: solo «Pendiente»). Guardar NO cambia la etapa.
 * GET: abre Vender en modo edición. POST JSON {csrf, items, name, phone, note, pay}: reemplaza líneas y datos, deja historial.
 * Las líneas que ya estaban conservan su precio; las nuevas toman el precio del catálogo.
 */
require_once __DIR__ . '/../services/Orders.php';
$db = getDB();
$role = currentRole();
$me = sessionUser();
[$visSql, $visArgs] = Orders::visibility($role, $me);
$st = $db->prepare("SELECT o.* FROM orders o WHERE o.id = ? AND $visSql");
$st->execute(array_merge([$orderId], $visArgs));
$order = $st->fetch(PDO::FETCH_ASSOC);
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$why = !$order ? 'Ese pedido no existe o no es de tus clientes.'
    : ($order['stage'] !== 'recibido' ? 'El pedido ya está «' . Orders::label($order['stage']) . '»: solo se edita en «Recibido». Usa «Devolver a una etapa anterior».'
    : (!$order['client_order_id'] ? 'Este pedido vino de otra herramienta (Extractor/bodega) y no se edita aquí.'
    : (!Orders::canEdit($role, $order) ? 'Tu perfil no edita pedidos.' : null)));
if ($why) {
    if ($isPost) jsonResponse(['error' => $why], $order ? 409 : 404);
    $_SESSION['orders_flash'] = ['err', $why];
    redirect($order ? '/pedidos/' . $orderId : '/pedidos');
}
$co = $db->prepare('SELECT * FROM client_orders WHERE id = ?');
$co->execute([$order['client_order_id']]);
$co = $co->fetch(PDO::FETCH_ASSOC) ?: [];
$cur = $db->prepare('SELECT sku, name, qty, unit_price FROM client_order_items WHERE order_id = ? ORDER BY id');
$cur->execute([$order['client_order_id']]);
$cur = $cur->fetchAll(PDO::FETCH_ASSOC);

if (!$isPost) {
    $moStaff = true;
    $moEdit = ['id' => (int) $order['id'], 'number' => (string) $order['number'], 'name' => (string) $order['customer_name'], 'phone' => (string) $order['customer_phone'],
        'note' => (string) ($co['note'] ?? $order['note']), 'pay' => (string) ($co['pay_method'] ?? ''), 'fee' => (int) $order['delivery_fee'], 'cash' => (int) $order['cash_received'], 'noteOnReceipt' => (bool) $order['note_on_receipt'],
        'items' => array_map(fn($r) => ['sku' => (string) $r['sku'], 'qty' => (int) $r['qty']], $cur)];
    include __DIR__ . '/../../templates/client/make_order.php';
    exit;
}

$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in) || !hash_equals($_SESSION['csrf_token'] ?? '', (string) ($in['csrf'] ?? ''))) {
    jsonResponse(['error' => 'Tu sesión terminó. Recarga la página y vuelve a intentarlo.'], 403);
}
$want = [];
foreach ((array) ($in['items'] ?? []) as $x) {
    $sku = trim((string) ($x['sku'] ?? ''));
    $qty = max(1, min(999, (int) ($x['qty'] ?? 1)));
    if ($sku !== '' && mb_strlen($sku) <= 100) $want[$sku] = ($want[$sku] ?? 0) + $qty;
}
if (!$want || count($want) > 200) jsonResponse(['error' => $want ? 'Máximo 200 referencias por pedido.' : 'El pedido quedó vacío. Si no va, cancélalo desde el detalle.'], 422);
$name = mb_substr(trim((string) ($in['name'] ?? $order['customer_name'])), 0, 120, 'UTF-8');
$phone = mb_substr(trim((string) ($in['phone'] ?? $order['customer_phone'])), 0, 40, 'UTF-8');
$note = mb_substr(trim((string) ($in['note'] ?? '')), 0, 500, 'UTF-8');
$pay = isset(Orders::PAY[$in['pay'] ?? '']) ? (string) $in['pay'] : (string) ($co['pay_method'] ?? '');
$fee = max(0, min(99999999, (int) ($in['fee'] ?? $order['delivery_fee'])));
$cash = $pay === 'efectivo' ? max(0, min(999999999, (int) ($in['cash'] ?? 0))) : 0;
$onRec = !empty($in['noteOnReceipt']) ? 1 : 0;
if ($name === '' || Orders::phoneKey($phone) === null) jsonResponse(['error' => 'Escribe el nombre y un WhatsApp válido del cliente.'], 422);

// Vendedor: no puede pasar el pedido a un cliente de la cartera de otro vendedor (misma regla que al crear).
if ($role === 'vendedor' && Orders::phoneKey($phone) !== Orders::phoneKey((string) $order['customer_phone'])) {
    $cs = $db->prepare('SELECT seller_user_id FROM customers WHERE phone_key = ?');
    $cs->execute([Orders::phoneKey($phone)]);
    $owner = $cs->fetchColumn();
    if ($owner && (int) $owner !== (int) ($me['id'] ?? 0)) jsonResponse(['error' => 'Ese cliente pertenece a otro vendedor. Pide a Facturación o Administración que lo reasigne.'], 403);
}

$old = [];
foreach ($cur as $r) $old[$r['sku']] = $r;
$newSkus = array_values(array_diff(array_keys($want), array_keys($old)));
$found = [];
if ($newSkus) {
    $ph = implode(',', array_fill(0, count($newSkus), '?'));
    $s = $db->prepare("SELECT sku, name, price_suggested FROM products WHERE sku IN ($ph)");
    $s->execute($newSkus);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $found[$r['sku']] = $r;
    $missing = array_values(array_diff($newSkus, array_keys($found)));
    if ($missing) jsonResponse(['error' => 'Estos códigos no existen: ' . implode(', ', array_slice($missing, 0, 5)) . '.'], 422);
}

$lines = [];
$total = 0.0;
foreach ($want as $sku => $qty) {
    $price = isset($old[$sku]) ? (float) $old[$sku]['unit_price'] : (float) $found[$sku]['price_suggested'];
    $nm = isset($old[$sku]) ? (string) $old[$sku]['name'] : (string) $found[$sku]['name'];
    $lines[] = [$sku, mb_substr($nm, 0, 255, 'UTF-8'), $qty, $price];
    $total += $qty * $price;
}
// Qué cambió (para el historial), como «TGM201-2: 2 → 3 · + M8363-3 ×1 · − S-640»
$chg = [];
foreach ($want as $sku => $qty) {
    if (!isset($old[$sku])) $chg[] = '+ ' . $sku . ' ×' . $qty;
    elseif ((int) $old[$sku]['qty'] !== $qty) $chg[] = $sku . ': ' . (int) $old[$sku]['qty'] . ' → ' . $qty;
}
foreach ($old as $sku => $r) if (!isset($want[$sku])) $chg[] = '− ' . $sku;
if ($name !== $order['customer_name'] || $phone !== $order['customer_phone']) $chg[] = 'Cliente: ' . $name . ' ' . $phone;
if ($note !== (string) ($co['note'] ?? '')) $chg[] = 'Observación cambiada';
if ($pay !== (string) ($co['pay_method'] ?? '')) $chg[] = 'Pago: ' . (Orders::payLabel($pay) ?: '—');
if ($fee !== (int) $order['delivery_fee']) $chg[] = 'Entrega: ' . ($fee ? priceText($fee) : 'sin costo');
if ($cash !== (int) $order['cash_received']) $chg[] = 'Valor recibido: ' . ($cash ? priceText($cash) : '—');
if ($onRec !== (int) $order['note_on_receipt']) $chg[] = $onRec ? 'Observación en el recibo' : 'Observación fuera del recibo';
if (!$chg) jsonResponse(['ok' => true, 'number' => $order['number'], 'id' => (int) $order['id'], 'same' => true]);

try {
    $db->beginTransaction();
    $cid = (int) $order['client_order_id'];
    $db->prepare('DELETE FROM client_order_items WHERE order_id = ?')->execute([$cid]);
    $ins = $db->prepare('INSERT INTO client_order_items (order_id, sku, name, qty, unit_price) VALUES (?, ?, ?, ?, ?)');
    foreach ($lines as $l) $ins->execute(array_merge([$cid], $l));
    try {
        $db->prepare('UPDATE client_orders SET total = ?, note = ?, customer_name = ?, customer_phone = ?, pay_method = ? WHERE id = ?')->execute([$total, $note, $name, $phone, $pay, $cid]);
    } catch (\PDOException $e) { // migración 043 pendiente: sin forma de pago
        $db->prepare('UPDATE client_orders SET total = ?, note = ?, customer_name = ?, customer_phone = ? WHERE id = ?')->execute([$total, $note, $name, $phone, $cid]);
    }
    $custId = Orders::customer($db, $name, $phone);
    // solo si sigue «Recibido» (si alguien lo confirmó mientras tanto, no se pisa)
    $u = $db->prepare("UPDATE orders SET total = ?, items_count = ?, note = ?, customer_name = ?, customer_phone = ?, customer_id = ?, delivery_fee = ?, cash_received = ?, note_on_receipt = ? WHERE id = ? AND stage = 'recibido'");
    $u->execute([$total, count($lines), $note, $name, $phone, $custId, $fee, $cash, $onRec, $order['id']]);
    $stNow = $db->prepare('SELECT stage FROM orders WHERE id = ?');
    $stNow->execute([$order['id']]);
    if ($stNow->fetchColumn() !== 'recibido') {
        $db->rollBack();
        jsonResponse(['error' => 'El pedido acaba de pasar a otra etapa y ya no se puede editar.'], 409);
    }
    $db->prepare("INSERT INTO order_history (order_id, stage_from, stage_to, note, user_id, user_name) VALUES (?, 'recibido', 'recibido', ?, ?, ?)")
        ->execute([$order['id'], mb_substr('Pedido editado: ' . implode(' · ', $chg), 0, 1000), $me['id'] ?? null, $me ? ($me['name'] ?: $me['username']) : 'admin']);
    $db->commit();
} catch (\Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    jsonResponse(['error' => 'No se pudo guardar. Intenta de nuevo en unos minutos.'], 500);
}
jsonResponse(['ok' => true, 'number' => $order['number'], 'id' => (int) $order['id']]);
