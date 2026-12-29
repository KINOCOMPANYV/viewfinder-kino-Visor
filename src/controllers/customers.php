<?php
/**
 * /clientes y /clientes/{id} (etapa 4): fichas y cartera. Solo con sesión (admin o empleado). Crear y editar fichas pide
 * «alistar y editar» o «facturar»; la cartera la cambia solo quien tiene «ventas a crédito». $customerId viene de index.php (0 = lista).
 */
require_once __DIR__ . '/../services/Orders.php';
require_once __DIR__ . '/../services/Customers.php';

$user = currentUser();
if (!$user) denyAccess();
$db = getDB();
$canData = userCan('edit') || userCan('invoice');
$canMoney = userCan('credit');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = '/clientes' . ($customerId ? '/' . $customerId : '');
    $action = (string) ($_POST['action'] ?? '');
    $field = fn(string $k) => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    try {
        if (!verifyCsrf()) throw new InvalidArgumentException('La página venció. Intenta de nuevo.');
        if ($action === 'ficha' && $canData) {
            $saved = Orders::saveCustomer($db, ['id' => $customerId] + array_combine(
                $keys = ['name', 'phone', 'doc_id', 'city', 'address', 'note'], array_map($field, $keys)
            ), $user);
            $back = '/clientes/' . $saved['id'];
            $msg = $customerId ? 'Datos guardados.' : 'Cliente creado.';
        } elseif ($action === 'cartera' && $canMoney && $customerId) {
            $balance = Customers::pesos($field('balance'));
            if ($balance === null) throw new InvalidArgumentException('Escribe el saldo solo en números, sin signo.');
            Customers::setBalance($db, $customerId, $balance, $field('debt_since'), $field('balance_note'), userName());
            $msg = $balance > 0 ? 'Cartera guardada: debe ' . priceText($balance) . '.' : 'Cartera guardada: al día.';
        } else {
            throw new InvalidArgumentException('Tu usuario no tiene permiso para esto.');
        }
        $_SESSION['cli_flash'] = ['ok', $msg];
    } catch (InvalidArgumentException | OrderError $e) {
        // Si falló una ficha, lo escrito vuelve al formulario
        $_SESSION['cli_flash'] = ['bad', $e->getMessage(), $action === 'ficha' ? array_map($field, ['name' => 'name', 'phone' => 'phone', 'doc_id' => 'doc_id', 'city' => 'city', 'address' => 'address', 'note' => 'note']) : null];
    }
    redirect($back);
}

$q = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$filter = in_array($_GET['cartera'] ?? '', Customers::FILTERS, true) ? (string) $_GET['cartera'] : '';
$customer = null;
$orders = [];
if ($customerId) {
    $customer = Customers::find($db, $customerId);
    if (!$customer) redirect('/clientes');
    $log = Customers::log($db, $customerId);
    if (kyteOrdersEnabled()) $orders = Orders::all($db, $user, $customerId);
} else {
    $list = Customers::search($db, $q, $filter);
    $summary = Customers::summary($db);
}

include __DIR__ . '/../../templates/admin/customers.php';
