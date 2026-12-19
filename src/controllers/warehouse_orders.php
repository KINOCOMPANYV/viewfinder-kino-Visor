<?php
/**
 * Pedidos bodega (tabla warehouse_orders, migración 035). JSON, solo personal (requireStaff en index.php; vendedor = solo su cartera), POST con X-CSRF-TOKEN.
 * $woAction: 'list' (GET) | 'create' (POST {order}) | 'get' (GET, $woId) | 'save' (POST {lines, who, checked, total, done}, $woId)
 *   | 'delete' (POST {password, reason}, $woId): marca el pedido «Eliminado» (Admin/Dev/Facturación) si la clave coincide con env PEDIDOS_DELETE_PASSWORD (sin valor por defecto: si falta, no se borra).
 *   | 'invoice' (POST {on}, $woId): marca (on=true) o quita la marca «Facturado» (invoiced_at) de un pedido listo.
 * El checklist y el PDF siguen en el dispositivo (assets/js/warehouse_order.js); aquí solo se guarda el pedido y su avance.
 */
$db = getDB();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$woAction = $woAction ?? 'list';
$woId = (int) ($woId ?? 0);
const WO_MAX_JSON = 2000000; // ~2 MB por pedido

if ($woAction === 'getloc' && isset($_GET['token'])) { // token CSRF fresco de la sesión actual (si la página quedó abierta mucho rato)
    jsonResponse(['csrf' => csrfToken()]);
}
if (in_array($woAction, ['create', 'save', 'delete', 'invoice', 'setloc'], true)) {
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
        jsonResponse(['error' => 'Token inválido. Recarga la página.'], 403);
    }
}
// Permisos por rol (matriz 2026-11-27): alistar = Bodega/Admin; marcar facturado = Facturación/Admin.
require_once __DIR__ . '/../services/Orders.php';
if ($woAction === 'save' && !Orders::can(currentRole(), 'alistar')) {
    jsonResponse(['error' => 'Tu perfil no puede alistar. Lo hace Bodega o Administración.'], 403);
}
if ($woAction === 'setloc' && !Orders::can(currentRole(), 'alistar')) { // escribe en la Hoja master: solo quien alista
    jsonResponse(['error' => 'Tu perfil no puede cambiar ubicaciones. Lo hace Bodega o Administración.'], 403);
}
if ($woAction === 'invoice' && !Orders::can(currentRole(), 'facturar')) {
    jsonResponse(['error' => 'Tu perfil no puede marcar facturado. Lo hace Facturación o Administración.'], 403);
}
session_write_close();

$woRow = function (array $r, bool $full = false): array {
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
    ];
    if ($full) {
        $out['order'] = json_decode($r['order_json'], true);
        $out['lines'] = $r['lines_json'] ? json_decode($r['lines_json'], true) : null;
        $out['md5'] = md5((string) $r['lines_json']); // huella del avance: el celular detecta si otro lo cambió mientras no tenía señal
    }
    return $out;
};
$cols = 'id, number, client, order_date, items_count, checked_count, status, checked_by, total_final,
         UNIX_TIMESTAMP(created_at) AS created_ts, UNIX_TIMESTAMP(updated_at) AS updated_ts, UNIX_TIMESTAMP(finished_at) AS finished_ts, UNIX_TIMESTAMP(invoiced_at) AS invoiced_ts';

// Vendedor: solo los pedidos de su cartera (pedido núcleo con seller_user_id = él). Los demás perfiles ven todo.
$woMine = 'deleted_at IS NULL';
$woMineArgs = [];
if (currentRole() === 'vendedor') {
    $woMine = 'deleted_at IS NULL AND id IN (SELECT warehouse_order_id FROM orders WHERE seller_user_id = ? AND warehouse_order_id IS NOT NULL)';
    $woMineArgs = [(int) (sessionUser()['id'] ?? 0)];
}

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
    $st = $db->prepare("SELECT $cols FROM warehouse_orders WHERE $woMine
        ORDER BY status = 'listo', CASE WHEN status = 'listo' THEN finished_at END DESC, created_at DESC LIMIT 300");
    $st->execute($woMineArgs);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    jsonResponse(['orders' => array_map($woRow, $rows)]);
}

if ($woAction === 'get') {
    $st = $db->prepare("SELECT $cols, order_json, lines_json FROM warehouse_orders WHERE id = ? AND $woMine");
    $st->execute(array_merge([$woId], $woMineArgs));
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        jsonResponse(['error' => 'Ese pedido no existe.'], 404);
    }
    jsonResponse($woRow($r, true));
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

if ($woAction === 'create') {
    $order = $input['order'] ?? null;
    if (!is_array($order) || !is_array($order['items'] ?? null) || !$order['items']) {
        jsonResponse(['error' => 'No hay productos en el pedido.'], 400);
    }
    $info = is_array($order['order'] ?? null) ? $order['order'] : [];
    $sig = $cut($info['number'] ?? '', 100) . '|' . $cut($info['client'] ?? '', 255) . '|'
        . implode(',', array_map(fn($i) => (is_array($i) ? ($i['code'] ?? '') . ':' . ($i['qty'] ?? '') : ''), $order['items']));
    $key = sha1($sig);
    $st = $db->prepare('SELECT id FROM warehouse_orders WHERE order_key = ? AND deleted_at IS NULL');
    $st->execute([$key]);
    if ($id = $st->fetchColumn()) {
        jsonResponse(['id' => (int) $id, 'existing' => true]);
    }
    $st = $db->prepare('INSERT INTO warehouse_orders (order_key, number, client, order_date, items_count, order_json) VALUES (?, ?, ?, ?, ?, ?)');
    $st->execute([$key, $cut($info['number'] ?? '', 100), $cut($info['client'] ?? '', 255), $cut($info['date'] ?? '', 100),
        count($order['items']), json_encode($order, JSON_UNESCAPED_UNICODE)]);
    $newId = (int) $db->lastInsertId();
    require_once __DIR__ . '/../services/Orders.php';
    // Quien lo envía queda registrado; si es vendedor, el pedido entra a su cartera (así lo sigue viendo).
    Orders::syncWarehouse($db, $newId, sessionUser(), currentRole());
    jsonResponse(['id' => $newId, 'existing' => false]);
}

if ($woAction === 'delete') {
    // «Borrar» = Eliminado con motivo e historial (Admin, Dev o Facturación + clave); el checklist se oculta, no se destruye.
    $err = Orders::deletePasswordOk((string) ($input['password'] ?? ''));
    if ($err) {
        jsonResponse(['error' => $err], str_contains($err, 'apagado') ? 403 : 403);
    }
    $st = $db->prepare('SELECT id FROM warehouse_orders WHERE id = ? AND deleted_at IS NULL');
    $st->execute([$woId]);
    if (!$st->fetchColumn()) {
        jsonResponse(['error' => 'Ese pedido no existe.'], 404);
    }
    $err = Orders::softDelete($db, $woId, $cut($input['reason'] ?? '', 500), sessionUser(), currentRole(), true);
    if ($err) {
        jsonResponse(['error' => $err], 403);
    }
    jsonResponse(['ok' => true]);
}

if ($woAction === 'invoice') {
    // Solo un pedido listo (verde) se puede marcar; quitar la marca lo devuelve a verde.
    $on = !empty($input['on']);
    $st = $db->prepare("UPDATE warehouse_orders SET invoiced_at = IF(? = 1, COALESCE(invoiced_at, NOW()), NULL) WHERE id = ? AND status = 'listo'");
    $st->execute([$on ? 1 : 0, $woId]);
    $st = $db->prepare("SELECT $cols FROM warehouse_orders WHERE id = ?");
    $st->execute([$woId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        jsonResponse(['error' => 'Ese pedido no existe.'], 404);
    }
    if ($r['status'] !== 'listo') {
        jsonResponse(['error' => 'Solo se puede marcar como facturado un pedido listo.'], 409);
    }
    require_once __DIR__ . '/../services/Orders.php';
    if (!$on) { // «Quitar facturado»: el pedido núcleo vuelve a «Listo para facturar» y se reintegra el stock comprometido
        $oc = $db->prepare("SELECT id FROM orders WHERE warehouse_order_id = ? AND stage = 'facturado'");
        $oc->execute([$woId]);
        if ($ocId = $oc->fetchColumn()) {
            Orders::revert($db, (int) $ocId, 'listo_facturar', 'Quitar facturado desde Pedidos bodega', sessionUser(), currentRole());
        }
    }
    Orders::syncWarehouse($db, $woId);
    jsonResponse(['ok' => true, 'order' => $woRow($r)]);
}

if ($woAction === 'save') {
    $lines = $input['lines'] ?? null;
    if (!is_array($lines)) {
        jsonResponse(['error' => 'Datos inválidos.'], 400);
    }
    $done = !empty($input['done']);
    // Candado: un producto ya «Alistado» (o todo el pedido, si está listo) solo cambia con la clave de un usuario
    // Administrador, Desarrollador o Facturación (el de bodega no puede). La clave llega en `unlock` y se valida aquí.
    $lockSt = $db->prepare('SELECT lines_json, status FROM warehouse_orders WHERE id = ?');
    $lockSt->execute([$woId]);
    $lockRow = $lockSt->fetch(PDO::FETCH_ASSOC);
    if (!$lockRow) {
        jsonResponse(['error' => 'Ese pedido no existe.'], 404);
    }
    // Un pedido cancelado, eliminado o facturado ya no se alista por ninguna ruta.
    $coreSt = $db->prepare('SELECT stage, number FROM orders WHERE warehouse_order_id = ? LIMIT 1');
    $coreSt->execute([$woId]);
    $coreRow = $coreSt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($coreRow && in_array($coreRow['stage'], ['cancelado', 'eliminado', 'facturado'], true)) {
        jsonResponse(['error' => 'Este pedido está «' . Orders::label($coreRow['stage']) . '»: ya no se puede cambiar su alistamiento.'], 409);
    }
    $oldLines = $lockRow['lines_json'] ? (json_decode($lockRow['lines_json'], true) ?: []) : [];
    $newById = [];
    foreach ($lines as $l) {
        if (is_array($l) && isset($l['id'])) {
            $newById[(string) $l['id']] = $l;
        }
    }
    $touched = false;
    $unlockBy = '';
    foreach ($oldLines as $ol) {
        if (!is_array($ol) || !isset($ol['id']) || (empty($ol['checked']) && $lockRow['status'] !== 'listo')) {
            continue;
        }
        $nl = $newById[(string) $ol['id']] ?? null;
        $key = fn($x) => [(string) ($x['code'] ?? ''), (int) ($x['qty'] ?? 0), (string) ($x['note'] ?? ''), !empty($x['checked'])];
        if ($nl === null || $key($nl) !== $key($ol)) {
            $touched = true;
            break;
        }
    }
    if ($touched) {
        $pw = (string) (($input['unlock']['password'] ?? ''));
        $ok = false;
        if ($pw !== '') {
            try {
                $us = $db->query("SELECT username, name, password_hash, role FROM users WHERE is_active = 1");
                foreach ($us->fetchAll(PDO::FETCH_ASSOC) as $u) {
                    if (Orders::can((string) $u['role'], 'desbloquear') && password_verify($pw, (string) $u['password_hash'])) {
                        $ok = true;
                        $unlockBy = (string) ($u['name'] ?: $u['username']);
                        break;
                    }
                }
            } catch (\PDOException $e) {
            }
        }
        if (!$ok) {
            sleep(1);
            jsonResponse(['error' => $pw === '' ? 'Este producto ya está alistado. Solo Administración o Facturación pueden cambiarlo con su contraseña.' : 'Contraseña incorrecta.', 'locked' => true], 403);
        }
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
            $price = $prev ? $visorPrice($code) : $in;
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
    // El avance y el cierre los calcula el servidor: no se confía en lo que diga el navegador.
    $pendingN = 0;
    $checkedN = 0;
    foreach ($lines as $l) {
        if (!empty($l['checked'])) $checkedN++;
        elseif ((int) ($l['qty'] ?? 0) > 0) $pendingN++;
    }
    if ($done && $pendingN > 0) {
        jsonResponse(['error' => 'Faltan ' . $pendingN . ' producto(s) por revisar. Márcalos y vuelve a finalizar.'], 422);
    }
    $input['checked'] = $checkedN;
    $st = $db->prepare("UPDATE warehouse_orders SET lines_json = ?, checked_by = ?, checked_count = ?, items_count = ?, total_final = ?,
        finished_at = IF(? = 1 AND status <> 'listo', NOW(), finished_at), status = IF(? = 1, 'listo', status) WHERE id = ?");
    $st->execute([json_encode($lines, JSON_UNESCAPED_UNICODE), $cut($input['who'] ?? '', 80), max(0, (int) ($input['checked'] ?? 0)),
        count($lines), $total, $done ? 1 : 0, $done ? 1 : 0, $woId]);
    $chk = $db->prepare('SELECT status FROM warehouse_orders WHERE id = ?');
    $chk->execute([$woId]);
    $status = $chk->fetchColumn();
    if ($status === false) {
        jsonResponse(['error' => 'Ese pedido no existe.'], 404);
    }
    require_once __DIR__ . '/../services/Orders.php';
    if ($unlockBy !== '' && $coreRow) { // queda escrito quién autorizó el cambio de un producto ya alistado
        $me = sessionUser();
        $db->prepare('INSERT INTO order_history (order_id, stage_from, stage_to, note, user_id, user_name) SELECT id, stage, stage, ?, ?, ? FROM orders WHERE warehouse_order_id = ?')
            ->execute(['Cambio de un producto alistado, autorizado por ' . $unlockBy, $me['id'] ?? null, $me['username'] ?? 'admin', $woId]);
    }
    Orders::syncWarehouse($db, $woId);
    $m5 = $db->prepare('SELECT lines_json FROM warehouse_orders WHERE id = ?');
    $m5->execute([$woId]);
    jsonResponse(['ok' => true, 'status' => $status, 'md5' => md5((string) $m5->fetchColumn())]);
}

jsonResponse(['error' => 'Acción desconocida.'], 400);
