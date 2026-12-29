<?php
/**
 * Pedidos bodega (tabla warehouse_orders, migración 035). JSON; acceso con requireBodega() (admin, empleado o clave de bodega), POST con X-CSRF-TOKEN.
 * $woAction: 'list' (GET) | 'create' (POST {order}) | 'get' (GET, $woId) | 'save' (POST {lines, who, checked, total, done}, $woId)
 *   | 'delete' (POST {password}, $woId): borra el pedido si la clave coincide con env PEDIDOS_DELETE_PASSWORD (sin valor por defecto: si falta, no se borra).
 *   | 'invoice' (POST {on}, $woId): marca (on=true) o quita la marca «Facturado» (invoiced_at) de un pedido listo.
 *   | 'agotado' (POST {codes[], action: agotado|disponible|faltante, source: alistador|lista, who, order}): anota y envía a Google Fotos (Agotados.php).
 *   | 'lock' / 'unlock': sin efecto (el bloqueo se quitó 2026-12-12; rutas dejadas por compatibilidad).
 * El checklist y el PDF siguen en el dispositivo (assets/js/warehouse_order.js); aquí solo se guarda el pedido y su avance.
 */
$db = getDB();
require_once __DIR__ . '/../services/Orders.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$woAction = $woAction ?? 'list';
$woId = (int) ($woId ?? 0);
const WO_MAX_JSON = 2000000; // ~2 MB por pedido
const WO_LOCK_TTL = 900; // segundos sin latido para que un bloqueo venza (15 min)
// Identificador del celular (lo genera el navegador): solo hexadecimal, 40 como máximo
$woDevice = substr(preg_replace('/[^a-f0-9]/', '', strtolower((string) ($_GET['device'] ?? ''))), 0, 40);

if ($woAction === 'getloc' && isset($_GET['token'])) { // token CSRF fresco de la sesión actual (si la página quedó abierta mucho rato)
    jsonResponse(['csrf' => csrfToken()]);
}
if (in_array($woAction, ['create', 'save', 'delete', 'invoice', 'lock', 'unlock', 'setloc', 'agotado'], true)) {
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_GET['csrf'] ?? ''); // «Soltar» al cerrar la página usa sendBeacon (sin cabeceras)
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
        jsonResponse(['error' => 'Token inválido. Recarga la página.'], 403);
    }
}
session_write_close();
// Empleado con usuario propio: valen SUS permisos. Un equipo que solo tiene la clave de bodega sigue como siempre.
$woNeed = ['save' => ['edit', 'alistar ni cambiar pedidos'], 'invoice' => ['invoice', 'marcar facturado'], 'delete' => ['cancel', 'borrar pedidos']][$woAction] ?? null;
if ($woNeed && staffUser() && !userCan($woNeed[0])) {
    jsonResponse(['error' => "Tu usuario no tiene permiso para {$woNeed[1]}."], 403);
}

$woRow = function (array $r, bool $full = false) use (&$woDevice): array {
    $out = [
        'id' => (int) $r['id'],
        'number' => $r['number'],
        'client' => $r['client'],
        'date' => $r['order_date'],
        'items' => (int) $r['items_count'],
        'checked' => (int) $r['checked_count'],
        'status' => $r['status'],
        'who' => $r['checked_by'],
        'total' => $r['total_final'] === null ? null : (float) $r['total_final'],
        'created' => (int) $r['created_ts'],
        'updated' => (int) $r['updated_ts'],
        'finished' => $r['finished_ts'] === null ? null : (int) $r['finished_ts'],
        'invoiced' => $r['invoiced_ts'] === null ? null : (int) $r['invoiced_ts'],
        'invoiced_by' => $r['invoiced_ts'] === null ? null : $r['invoiced_by'],
        'lock' => null,
    ];
    if ($full) {
        $out['order'] = json_decode($r['order_json'], true);
        $out['lines'] = $r['lines_json'] ? json_decode($r['lines_json'], true) : null;
        $out['md5'] = md5((string) $r['lines_json']); // huella del avance guardado: el celular detecta si otro lo cambió mientras no tenía señal
    }
    return $out;
};
$cols = 'id, number, client, order_date, items_count, checked_count, status, checked_by, total_final, invoiced_by,
         UNIX_TIMESTAMP(created_at) AS created_ts, UNIX_TIMESTAMP(updated_at) AS updated_ts, UNIX_TIMESTAMP(finished_at) AS finished_ts, UNIX_TIMESTAMP(invoiced_at) AS invoiced_ts, locked_by, locked_device, UNIX_TIMESTAMP(locked_at) AS locked_ts,
         (locked_at IS NOT NULL AND locked_device <> \'\' AND locked_at > NOW() - INTERVAL ' . WO_LOCK_TTL . ' SECOND) AS lock_active';

if ($woAction === 'getloc') { // GET ?codes=A,B → {codes: {A: 'Estante 3', B: ''}} (ubicación en bodega, máx. 100 códigos)
    $codes = array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($_GET['codes'] ?? '')))))), 0, 100);
    $out = [];
    if ($codes) {
        $st = $db->prepare('SELECT sku, location FROM products WHERE sku IN (' . implode(',', array_fill(0, count($codes), '?')) . ')');
        $st->execute($codes);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['sku']] = (string) $r['location'];
    }
    jsonResponse(['codes' => $out]);
}

if ($woAction === 'list') {
    $rows = $db->query("SELECT $cols FROM warehouse_orders WHERE deleted_at IS NULL
        ORDER BY status = 'listo', CASE WHEN status = 'listo' THEN finished_at END DESC, created_at DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
    jsonResponse(['orders' => array_map($woRow, $rows)]);
}

if ($woAction === 'get') {
    $st = $db->prepare("SELECT $cols, order_json, lines_json FROM warehouse_orders WHERE id = ? AND deleted_at IS NULL");
    $st->execute([$woId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        jsonResponse(['error' => 'Ese pedido no existe.'], 404);
    }
    $out = $woRow($r, true);
    // Pedido de Vender: mismos valores comerciales en bodega y su PDF (solo para quien ya puede abrirlo).
    if ($orderId = Orders::byWarehouse($db, $woId)) $out['commercial'] = Orders::commercial($db, $orderId);
    jsonResponse($out);
}

$raw = file_get_contents('php://input');
if (strlen($raw) > WO_MAX_JSON) {
    jsonResponse(['error' => 'El pedido es demasiado grande.'], 413);
}
$input = json_decode($raw, true);
if (!is_array($input)) {
    jsonResponse(['error' => 'Datos inválidos.'], 400);
}
$cut = fn($v, int $n) => mb_substr(trim((string) ($v ?? '')), 0, $n);
// Pedido nacido en Vender (fase 3): tiene reservas, así que se cancela desde Pedidos y solo un usuario con sesión lo factura.
$linked = in_array($woAction, ['save', 'delete', 'invoice'], true) ? Orders::byWarehouse($db, $woId) : null;
if ($linked && $woAction === 'delete') {
    jsonResponse(['error' => 'Este pedido viene de Vender: cancélalo en Vender → Pedidos.'], 409);
}

if ($woAction === 'agotado') { // el alistador o una lista manda agotados al robot de Google Fotos (decisión del dueño 2026-12-19: directo, sin confirmar)
    require_once __DIR__ . '/../services/Agotados.php';
    $codes = Agotados::parseCodes($input['codes'] ?? []);
    $act = ($input['action'] ?? '') === 'disponible' ? 'disponible' : 'agotado';
    $src = ($input['source'] ?? '') === 'lista' ? 'lista' : 'alistador';
    if (!$codes || count($codes) > 200) {
        jsonResponse(['error' => 'Manda entre 1 y 200 códigos.'], 400);
    }
    if (($input['action'] ?? '') === 'faltante') { // reporte aparte: no cambia cantidades ni pide nada a Google Fotos
        jsonResponse(['ok' => true, 'reported' => Agotados::reportShortage($db, $codes, $cut($input['who'] ?? '', 100), $cut($input['order'] ?? '', 80))]);
    }
    Agotados::queue($db, $codes, $act, $src, $cut($input['who'] ?? '', 100), $cut($input['order'] ?? '', 80), $ids);
    $r = Agotados::flush($db, 6, $ids); // solo esta solicitud; lo pendiente de otros pedidos lo envía el reintento
    $results = Agotados::results($db, $ids, $r);
    jsonResponse(['ok' => true, 'queued' => count($ids), 'results' => (object) $results, 'error' => $r['error'], 'not_found' => $r['not_found']]);
}
if ($woAction === 'setloc') { // POST {code, ubicacion}: escribe en la Hoja master y luego en el visor (si la hoja falla, no se guarda nada)
    $code = trim((string) ($input['code'] ?? ''));
    $loc = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($input['ubicacion'] ?? '')));
    if ($code === '' || mb_strlen($loc) > 100) {
        jsonResponse(['error' => 'Código o ubicación inválidos (máximo 100 caracteres).'], 400);
    }
    $st = $db->prepare('SELECT in_sheet, location FROM products WHERE sku = ? LIMIT 1');
    $st->execute([$code]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) jsonResponse(['error' => 'Ese código no existe en el visor.'], 404);
    if ((int) $p['in_sheet'] !== 1) jsonResponse(['error' => 'Ese producto no está en la Hoja master (es «Solo Drive»): no se puede guardar su ubicación.'], 409);
    if ((string) $p['location'] !== $loc) {
        require_once __DIR__ . '/../services/SheetWriter.php';
        try {
            SheetWriter::writeColumns($db, ['UBICACION' => [$code => $loc]]);
        } catch (\Throwable $e) {
            jsonResponse(['error' => 'No se pudo escribir en la Hoja master: ' . $e->getMessage()], 502);
        }
        $db->prepare('UPDATE products SET location = ? WHERE sku = ?')->execute([$loc, $code]);
    }
    jsonResponse(['ok' => true, 'ubicacion' => $loc]);
}
if ($woDevice === '' && isset($input['device'])) {
    $woDevice = substr(preg_replace('/[^a-f0-9]/', '', strtolower((string) $input['device'])), 0, 40);
}

if ($woAction === 'create') {
    $order = $input['order'] ?? null;
    if (!is_array($order) || !is_array($order['items'] ?? null) || !$order['items']) {
        jsonResponse(['error' => 'No hay productos en el pedido.'], 400);
    }
    $info = is_array($order['order'] ?? null) ? $order['order'] : [];
    $sig = $cut($info['number'] ?? '', 100) . '|' . $cut($info['client'] ?? '', 255) . '|'
        . implode(',', array_map(fn($i) => (is_array($i) ? ($i['code'] ?? '') . ':' . ($i['qty'] ?? '') : ''), $order['items']));
    $key = sha1($sig);
    $st = $db->prepare('SELECT id FROM warehouse_orders WHERE order_key = ?');
    $st->execute([$key]);
    if ($id = $st->fetchColumn()) {
        jsonResponse(['id' => (int) $id, 'existing' => true]);
    }
    $st = $db->prepare('INSERT INTO warehouse_orders (order_key, number, client, order_date, items_count, order_json) VALUES (?, ?, ?, ?, ?, ?)');
    $st->execute([$key, $cut($info['number'] ?? '', 100), $cut($info['client'] ?? '', 255), $cut($info['date'] ?? '', 100),
        count($order['items']), json_encode($order, JSON_UNESCAPED_UNICODE)]);
    jsonResponse(['id' => (int) $db->lastInsertId(), 'existing' => false]);
}

if ($woAction === 'delete') {
    $pass = (string) env('PEDIDOS_DELETE_PASSWORD', '');
    if ($pass === '') { // sin clave por defecto: hay que definirla en Railway
        jsonResponse(['error' => 'Borrar está apagado: falta la variable PEDIDOS_DELETE_PASSWORD en Railway.'], 403);
    }
    if (!hash_equals($pass, (string) ($input['password'] ?? ''))) {
        jsonResponse(['error' => 'Contraseña incorrecta.'], 403);
    }
    $st = $db->prepare('DELETE FROM warehouse_orders WHERE id = ?');
    $st->execute([$woId]);
    if ($st->rowCount() === 0) {
        jsonResponse(['error' => 'Ese pedido no existe.'], 404);
    }
    jsonResponse(['ok' => true]);
}

if ($woAction === 'invoice') {
    // Solo un pedido listo (verde) se puede marcar; quitar la marca lo devuelve a verde.
    $on = !empty($input['on']);
    if ($linked) {
        $user = kinoUser();
        if (!$user) jsonResponse(['error' => 'Para facturar un pedido de ventas entra con tu usuario en /entrar.'], 403);
        if (!Orders::can($user, 'invoice')) jsonResponse(['error' => 'Tu cuenta no tiene permiso para facturar.'], 403);
        try {
            Orders::transaction($db, fn() => Orders::setInvoiced($db, $linked, $woId, $on, $user));
        } catch (OrderError $e) {
            jsonResponse(['error' => $e->getMessage()], $e->status);
        }
        $st = $db->prepare("SELECT $cols FROM warehouse_orders WHERE id = ?");
        $st->execute([$woId]);
        jsonResponse(['ok' => true, 'order' => $woRow($st->fetch(PDO::FETCH_ASSOC))]);
    }
    // invoiced_by antes que invoiced_at: MySQL asigna en orden y solo se anota a quien lo marcó primero
    $st = $db->prepare("UPDATE warehouse_orders SET invoiced_by = IF(? = 1, IF(invoiced_at IS NULL, ?, invoiced_by), NULL),
        invoiced_at = IF(? = 1, COALESCE(invoiced_at, NOW()), NULL) WHERE id = ? AND status = 'listo'");
    $st->execute([$on ? 1 : 0, userName() ?: null, $on ? 1 : 0, $woId]);
    $st = $db->prepare("SELECT $cols FROM warehouse_orders WHERE id = ?");
    $st->execute([$woId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        jsonResponse(['error' => 'Ese pedido no existe.'], 404);
    }
    if ($r['status'] !== 'listo') {
        jsonResponse(['error' => 'Solo se puede marcar como facturado un pedido listo.'], 409);
    }
    jsonResponse(['ok' => true, 'order' => $woRow($r)]);
}

if ($woAction === 'lock' || $woAction === 'unlock') { // sin bloqueo (2026-12-12): se deja la ruta por compatibilidad con páginas ya abiertas
    jsonResponse(['ok' => true]);
}

if ($woAction === 'save') {
    $lines = $input['lines'] ?? null;
    if (!is_array($lines)) {
        jsonResponse(['error' => 'Datos inválidos.'], 400);
    }
    $done = !empty($input['done']);
    $linePrices = [];
    // Un vendedor sin la clave de bodega solo cambia el alistado de sus propios pedidos (lo alistado es lo que se factura).
    if ($linked && !isAdminLoggedIn() && !hasBodegaKey() && !Orders::managesId($db, $linked, kinoUser())) {
        jsonResponse(['error' => 'Ese pedido es de otro vendedor: para alistarlo usa la clave de bodega.'], 403);
    }
    if ($linked) { // el guardado y una edición del vendedor no se pisan: ambos bloquean esta fila
        $db->beginTransaction(); // si algo sale por jsonResponse, MySQL deshace solo al cerrar la conexión
        $cur = $db->prepare('SELECT order_json, invoiced_at, deleted_at FROM warehouse_orders WHERE id = ? FOR UPDATE');
        $cur->execute([$woId]);
        $c = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$c || $c['deleted_at'] !== null) jsonResponse(['error' => 'Ese pedido fue cancelado.'], 409);
        if ($c['invoiced_at'] !== null) jsonResponse(['error' => 'Ya está facturado: quita «Facturado» para cambiarlo.'], 409);
        $want = [];
        foreach (json_decode($c['order_json'], true)['items'] ?? [] as $it) {
            $want[$it['code']] = ($want[$it['code']] ?? 0) + (int) $it['qty'];
            $linePrices[$it['code']] = (float) preg_replace('/\D+/', '', (string) $it['priceText']);
        }
        $got = [];
        foreach ($lines as $l) {
            if (!is_array($l) || empty($l['orig'])) continue;
            $k = (string) ($l['base']['code'] ?? $l['code'] ?? '');
            $got[$k] = ($got[$k] ?? 0) + (int) ($l['origQty'] ?? 0);
        }
        $com = Orders::commercial($db, $linked);
        ksort($want);
        ksort($got);
        if ($want !== $got) jsonResponse(['error' => 'El vendedor cambió el pedido. Recarga la página.'], 409);
    }
    $lk = $db->prepare('SELECT status FROM warehouse_orders WHERE id = ? AND deleted_at IS NULL');
    $lk->execute([$woId]);
    $lr = $lk->fetch(PDO::FETCH_ASSOC);
    if (!$lr) {
        jsonResponse(['error' => 'Ese pedido no existe.'], 404);
    }
    // Precios bloqueados: el alistador no los cambia. Se conserva el precio ya guardado (o el original si
    // deshace un cambio); un código nuevo toma el precio del visor. Solo se acepta la reparación del #112
    // (precio viejo ÷ 100 y/o ÷ cantidad pedida).
    $prevSt = $db->prepare('SELECT lines_json FROM warehouse_orders WHERE id = ?');
    $prevSt->execute([$woId]);
    $prevJson = $prevSt->fetchColumn();
    $prev = [];
    foreach (($prevJson ? (json_decode($prevJson, true) ?: []) : []) as $pl) {
        if (is_array($pl) && isset($pl['id'])) {
            $prev[(string) $pl['id']] = $pl;
        }
    }
    $visorSt = $db->prepare('SELECT price_suggested FROM products WHERE sku = ? AND archived = 0 AND price_suggested > 0 LIMIT 1');
    $visorPrice = function ($code) use ($visorSt) {
        $visorSt->execute([(string) $code]);
        $v = $visorSt->fetchColumn();
        return $v === false ? null : (float) $v;
    };
    $num = fn($v) => is_numeric($v) ? (float) $v : null;
    $total = 0.0;
    foreach ($lines as $i => $l) {
        if (!is_array($l)) {
            jsonResponse(['error' => 'Datos inválidos.'], 400);
        }
        $code = (string) ($l['code'] ?? '');
        $in = $num($l['price'] ?? null);
        $p = $prev[(string) ($l['id'] ?? '')] ?? null;
        if ($p === null) {
            // Primera vez que se guarda: precios leídos del pedido. Después, un ítem nuevo = precio del visor.
            $price = $linked ? ($linePrices[$code] ?? $visorPrice($code)) : ($prev ? $visorPrice($code) : $in);
        } else {
            $base = is_array($p['base'] ?? null) ? $p['base'] : null;
            if ($code === (string) ($p['code'] ?? '')) {
                $old = $num($p['price'] ?? null);
                $q = max(1, (int) ($p['origQty'] ?? 1));
                $fix = $old !== null && $in !== null && in_array(round($in), [round($old / 100), round($old / $q), round($old / 100 / $q)], false);
                $price = $fix ? $in : ($old ?? $visorPrice($code));
            } elseif ($base && $code === (string) ($base['code'] ?? '')) {
                $price = $num($base['price'] ?? null) ?? $visorPrice($code);
            } else {
                $price = $visorPrice($code);
            }
            if ($base) {
                $bOld = $num($base['price'] ?? null);
                $bIn = is_array($l['base'] ?? null) ? $num($l['base']['price'] ?? null) : null;
                $q = max(1, (int) ($p['origQty'] ?? 1));
                if ($bOld !== null && $bIn !== null && in_array(round($bIn), [round($bOld / 100), round($bOld / $q), round($bOld / 100 / $q)], false)) {
                    $base['price'] = $bIn;
                }
                $l['base'] = $base;
            }
        }
        $l['price'] = $price;
        $l['note'] = $cut($l['note'] ?? '', 1000);
        $lines[$i] = $l;
        $qty = max(0, (int) ($l['qty'] ?? 0));
        if ($price !== null && $qty > 0) {
            $total += $price * $qty;
        }
    }
    if ($linked) $total = Orders::total($total, $com['disc'], $com['delivery']);
    $st = $db->prepare("UPDATE warehouse_orders SET lines_json = ?, checked_by = ?, checked_count = ?, items_count = ?, total_final = ?,
        finished_at = IF(? = 1 AND status <> 'listo', NOW(), finished_at), status = IF(? = 1, 'listo', status) WHERE id = ?");
    $st->execute([json_encode($lines, JSON_UNESCAPED_UNICODE), $cut($input['who'] ?? '', 80), max(0, (int) ($input['checked'] ?? 0)),
        count($lines), $total, $done ? 1 : 0, $done ? 1 : 0, $woId]);
    if ($linked) $db->commit();
    $chk = $db->prepare('SELECT status, lines_json FROM warehouse_orders WHERE id = ?');
    $chk->execute([$woId]);
    $row = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        jsonResponse(['error' => 'Ese pedido no existe.'], 404);
    }
    jsonResponse(['ok' => true, 'status' => $row['status'], 'md5' => md5((string) $row['lines_json'])]);
}

jsonResponse(['error' => 'Acción desconocida.'], 400);
