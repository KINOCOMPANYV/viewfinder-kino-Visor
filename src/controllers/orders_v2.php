<?php
/**
 * /pedidos (lista por etapa) y /pedidos/{id} (detalle, historial, cambio de etapa). Solo personal (requireStaff).
 * POST action=move (to, note) | revert (to, note: devolver a etapa anterior) | delete | discount (pct) con csrf_token. Reglas del dueño 2026-11-26: ver docs/AVANCES.md.
 */
require_once __DIR__ . '/../services/Orders.php';
$db = getDB();
$role = currentRole();
$me = sessionUser();
[$visSql, $visArgs] = Orders::visibility($role, $me);
$flash = $_SESSION['orders_flash'] ?? (isset($_GET['guardado']) ? ['ok', 'Pedido guardado. Sigue en «Recibido»; los cambios quedan en el historial.'] : null);
unset($_SESSION['orders_flash']);
$tableOk = true;

if ($orderId > 0) {
    $st = $db->prepare("SELECT o.* FROM orders o WHERE o.id = ? AND $visSql");
    $st->execute(array_merge([$orderId], $visArgs));
    $order = $st->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        http_response_code(404);
        $order = null;
    }
    if ($order && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = (string) ($_POST['action'] ?? '');
        $err = null;
        if (!verifyCsrf()) {
            $err = 'Tu sesión terminó. Recarga la página y vuelve a intentarlo.';
        } elseif ($act === 'move') {
            $err = Orders::move($db, $orderId, (string) ($_POST['to'] ?? ''), trim((string) ($_POST['note'] ?? '')), $me, $role);
        } elseif ($act === 'revert') {
            $err = Orders::revert($db, $orderId, (string) ($_POST['to'] ?? ''), trim((string) ($_POST['note'] ?? '')), $me, $role);
        } elseif ($act === 'delete') {
            $err = Orders::deletePasswordOk((string) ($_POST['password'] ?? ''))
                ?? Orders::softDelete($db, $orderId, trim((string) ($_POST['note'] ?? '')), $me, $role);
            if (!$err) {
                $_SESSION['orders_flash'] = ['ok', 'Pedido eliminado. Queda en el filtro «Eliminado» con su historial.'];
                redirect('/pedidos/' . $orderId);
            }
        } elseif ($act === 'discount') {
            $pct = max(0.0, min(100.0, (float) str_replace(',', '.', (string) ($_POST['pct'] ?? '0'))));
            $max = Orders::maxDiscount($role);
            if ($max === 0.0) {
                $err = 'Tu perfil no puede dar descuentos.';
            } elseif ($max !== null && $pct > $max) {
                $err = 'Tu perfil da hasta ' . $max . '%; más lo autoriza un Administrador.';
            } elseif (in_array($order['stage'], ['facturado', 'cancelado', 'eliminado'], true)) {
                $err = 'Este pedido ya está cerrado.';
            } else {
                $db->prepare('UPDATE orders SET discount_pct = ? WHERE id = ?')->execute([$pct, $orderId]);
                $db->prepare("INSERT INTO order_history (order_id, stage_from, stage_to, note, user_id, user_name) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$orderId, $order['stage'], $order['stage'], 'Descuento ' . rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . '%', $me['id'] ?? null, $me['username'] ?? 'admin']);
            }
        }
        $_SESSION['orders_flash'] = $err ? ['err', $err] : ['ok', 'Listo: ' . $order['number'] . ' ' . (($_POST['action'] ?? '') === 'move' ? 'pasó a «' . Orders::label((string) ($_POST['to'] ?? '')) . '».' : 'actualizado.')];
        redirect(($_POST['back'] ?? '') === 'lista' ? '/pedidos' : '/pedidos/' . $orderId);
    }
    $items = [];
    $history = [];
    if ($order) {
        if ($order['client_order_id']) {
            try { $s = $db->prepare('SELECT pay_method, edit_token FROM client_orders WHERE id = ?'); $s->execute([$order['client_order_id']]); $pm = $s->fetch(PDO::FETCH_ASSOC) ?: []; $order['pay_method'] = (string) ($pm['pay_method'] ?? ''); $order['progress_token'] = (string) ($pm['edit_token'] ?? ''); } catch (\Throwable $e) { /* migración 043 pendiente */ }
            $s = $db->prepare('SELECT i.sku, i.name, i.qty, i.unit_price, p.cover_image_url, p.category FROM client_order_items i LEFT JOIN products p ON CONVERT(p.sku USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(i.sku USING utf8mb4) COLLATE utf8mb4_unicode_ci WHERE i.order_id = ? ORDER BY ' . categoryOrderSql($db, 'p.category') . ', i.id');
            $s->execute([$order['client_order_id']]);
            $items = $s->fetchAll(PDO::FETCH_ASSOC);
        }
        $wh = null;
        if ($order['warehouse_order_id']) {
            $s = $db->prepare('SELECT id, status, checked_by, order_json, lines_json FROM warehouse_orders WHERE id = ?');
            $s->execute([$order['warehouse_order_id']]);
            $wh = $s->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($wh) {
                $wo = json_decode($wh['order_json'], true) ?: [];
                $lineTotal = !empty($wo['priceIsLineTotal']);
                $lines = $wh['lines_json'] ? (json_decode($wh['lines_json'], true) ?: []) : [];
                if (!$lines) {
                    $n = 0;
                    foreach (($wo['items'] ?? []) as $it) {
                        $q = isset($it['qty']) && $it['qty'] !== null ? (int) $it['qty'] : 1;
                        $p = is_numeric($it['priceText'] ?? null) ? (float) $it['priceText'] : null;
                        if ($p !== null && $lineTotal && $q > 0) $p = round($p / $q);
                        $code = (string) ($it['code'] ?? '');
                        $name = (string) ($it['desc'] ?? '');
                        $lines[] = ['id' => ++$n, 'code' => $code, 'name' => $name, 'price' => $p, 'orig' => true, 'origQty' => $q, 'qty' => $q,
                            'checked' => false, 'note' => '', 'photo' => null, 'base' => ['code' => $code, 'name' => $name, 'price' => $p, 'photo' => null]];
                    }
                }
                $covers = [];
                $cats = [];
                if ($lines) {
                    $skus = array_values(array_unique(array_map(fn($l) => (string) ($l['code'] ?? ''), $lines)));
                    $in = implode(',', array_fill(0, count($skus), '?'));
                    $cs = $db->prepare("SELECT sku, cover_image_url, category FROM products WHERE sku IN ($in)");
                    $cs->execute($skus);
                    foreach ($cs->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $cats[$r['sku']] = trim((string) $r['category']);
                        if ($r['cover_image_url']) $covers[$r['sku']] = parseStoredCover($r['cover_image_url'], 200)['url'];
                    }
                }
                $pr = promoCategories($db); $rest = array_values(array_diff(array_unique(array_filter($cats, 'strlen')), $pr)); sort($rest, SORT_NATURAL | SORT_FLAG_CASE);
                $catOrder = array_values(array_merge(array_values(array_intersect($pr, $cats)), $rest));
                $whData = ['id' => (int) $wh['id'], 'status' => $wh['status'], 'pct' => (float) $order['discount_pct'], 'client' => (string) $order['customer_name'], 'number' => (string) $order['number'], 'who' => $wh['checked_by'] ?: ($me['name'] ?? $me['username'] ?? ''), 'lines' => $lines, 'covers' => $covers, 'cats' => $cats, 'catOrder' => $catOrder, 'md5' => md5((string) $wh['lines_json']), 'ts' => time()]; // md5: huella del avance guardado (sin señal: el celular detecta si otro lo cambió)
            }
        }
        $s = $db->prepare('SELECT * FROM order_history WHERE order_id = ? ORDER BY id DESC');
        $s->execute([$orderId]);
        $history = $s->fetchAll(PDO::FETCH_ASSOC);
    }
    $v2 = ['nav' => 'pedidos', 'title' => $order ? 'Pedido ' . $order['number'] : 'Pedido no encontrado'];
    include __DIR__ . '/../../templates/admin/orders_detail.php';
    exit;
}

// Lista
$stage = (string) ($_GET['etapa'] ?? '');
$q = trim((string) ($_GET['q'] ?? ''));
$where = [$visSql];
$args = $visArgs;
if (isset(Orders::STAGES[$stage])) { $where[] = 'o.stage = ?'; $args[] = $stage; }
else { $where[] = "o.stage <> 'eliminado'"; }
$mine = !empty($_GET['mio']);
if ($mine) { // «Me toca a mí»: se filtra en la consulta (antes del LIMIT) para que una tarea vieja no quede fuera
    $mineSt = array_values(array_filter(array_keys(Orders::STAGES), fn($k) => !in_array($k, ['facturado', 'cancelado', 'eliminado'], true) && Orders::nextAction($role, $k)));
    $where[] = $mineSt ? 'o.stage IN (' . implode(',', array_map(fn($k) => "'" . $k . "'", $mineSt)) . ')' : '1=0';
}
// Filtros como en KYTE: período, forma de pago, vendedor (el vendedor ya ve solo lo suyo)
$per = (string) ($_GET['periodo'] ?? '');
$perSql = ['hoy' => 'DATE(o.created_at) = CURDATE()', 'ayer' => 'DATE(o.created_at) = CURDATE() - INTERVAL 1 DAY',
    'semana' => 'YEARWEEK(o.created_at, 1) = YEARWEEK(CURDATE(), 1)', 'semana_pasada' => 'YEARWEEK(o.created_at, 1) = YEARWEEK(CURDATE() - INTERVAL 7 DAY, 1)',
    '30' => 'o.created_at >= NOW() - INTERVAL 30 DAY', 'mes' => "DATE_FORMAT(o.created_at, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')",
    'mes_pasado' => "DATE_FORMAT(o.created_at, '%Y-%m') = DATE_FORMAT(CURDATE() - INTERVAL 1 MONTH, '%Y-%m')", 'anio' => 'YEAR(o.created_at) = YEAR(CURDATE())'];
if (isset($perSql[$per])) $where[] = $perSql[$per]; else $per = '';
$payF = (string) ($_GET['pago'] ?? '');
if (isset(Orders::PAY[$payF])) { $where[] = 'o.client_order_id IN (SELECT id FROM client_orders WHERE pay_method = ?)'; $args[] = $payF; } else $payF = '';
$selF = (int) ($_GET['vendedor'] ?? 0);
if ($selF > 0 && $role !== 'vendedor') { $where[] = 'o.seller_user_id = ?'; $args[] = $selF; } else $selF = 0;
$sellers = [];
if ($role !== 'vendedor') { try { $sellers = $db->query("SELECT id, COALESCE(NULLIF(name, ''), username) AS n FROM users WHERE role IN ('basico', 'admin') AND is_active = 1 ORDER BY n")->fetchAll(PDO::FETCH_KEY_PAIR); } catch (\Throwable $e) {} }
if ($q !== '') {
    $where[] = '(o.number LIKE ? OR o.customer_name LIKE ? OR o.customer_phone LIKE ?)';
    $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
    array_push($args, $like, $like, $like);
}
$rows = [];
$counts = [];
$mineN = 0;
try {
    $st = $db->prepare("SELECT o.stage FROM orders o WHERE $visSql AND o.stage NOT IN ('facturado','cancelado','eliminado')");
    $st->execute($visArgs);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sg) if (Orders::nextAction($role, $sg)) $mineN++;
    $st = $db->prepare('SELECT o.* FROM orders o WHERE ' . implode(' AND ', $where) . ' ORDER BY o.id DESC LIMIT 200');
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    // Fotos del pedido (hasta 3 por fila): la foto es lo primero que se mira
    $thumbs = [];
    $coIds = array_values(array_filter(array_map(fn($r) => (int) ($r['client_order_id'] ?? 0), $rows)));
    if ($coIds) {
        $in = implode(',', array_fill(0, count($coIds), '?'));
        $ts = $db->prepare("SELECT i.order_id, p.cover_image_url FROM client_order_items i JOIN products p ON CONVERT(p.sku USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(i.sku USING utf8mb4) COLLATE utf8mb4_unicode_ci WHERE i.order_id IN ($in) AND p.cover_image_url > '' ORDER BY i.id");
        $ts->execute($coIds);
        foreach ($ts->fetchAll(PDO::FETCH_ASSOC) as $tr) {
            if (count($thumbs[$tr['order_id']] ?? []) < 3) $thumbs[$tr['order_id']][] = parseStoredCover($tr['cover_image_url'], 200)['url'];
        }
    }
    $st = $db->prepare("SELECT o.stage, COUNT(*) FROM orders o WHERE $visSql GROUP BY o.stage");
    $st->execute($visArgs);
    $counts = $st->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (\Throwable $e) {
    $tableOk = false;
}
$v2 = ['nav' => 'pedidos', 'title' => 'Pedidos', 'subtitle' => 'Del pedido recibido a la factura'];
include __DIR__ . '/../../templates/admin/orders_list.php';
