<?php
/** /pedido-recibo?id=N — recibo imprimible de un pedido (etapa 4). Solo con sesión y con la misma regla de quién puede verlo. */
require_once __DIR__ . '/../services/Orders.php';
require_once __DIR__ . '/../services/Customers.php';

$user = kinoUser();
if (!$user) denyAccess();
$db = getDB();
try {
    $order = Orders::get($db, (int) ($_GET['id'] ?? 0), $user);
} catch (OrderError $e) {
    http_response_code(404);
    exit(e($e->getMessage()));
}
$customer = Customers::find($db, $order['customer_id']) ?? [];

include __DIR__ . '/../../templates/client/order_receipt.php';
