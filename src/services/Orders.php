<?php
/**
 * Pedido núcleo (v2 módulo 3, migración 041). Un pedido = número único + etapa + historial.
 * Une el pedido del cliente (client_orders) y el checklist de bodega (warehouse_orders) sin cambiar sus tablas.
 */
class Orders
{
    /** Total final de un pedido (con su descuento). Es el único importe que se muestra en listas, ficha del cliente y detalle. */
    public static function finalTotal(array $o): float
    {
        return round((float) ($o['total'] ?? 0) * (1 - (float) ($o['discount_pct'] ?? 0) / 100) + (float) ($o['delivery_fee'] ?? 0), 2); // la entrega se suma después del descuento
    }

    public const STAGES = [
        'recibido'  => 'Recibido',
        'por_alistar' => 'Por preparar',
        'en_alistamiento' => 'En preparación',
        'listo_facturar' => 'Listo para facturar',
        'facturado' => 'Facturado',
        'cancelado' => 'Cancelado',
        'eliminado' => 'Eliminado',
    ];
    /** Quién puede pasar a cada etapa (dev/admin siempre). Matriz etapa × rol aprobada 2026-11-27 (docs/AVANCES.md). */
    private const WHO = [
        'por_alistar' => ['vendedor', 'facturacion'],
        'en_alistamiento' => ['bodega'],
        'listo_facturar' => ['bodega'],
        'facturado' => ['facturacion'],
        'cancelado' => ['facturacion'], // regla 5: solo Admin o Facturación
    ];
    /** Acciones dentro del pedido (dev/admin siempre). El servidor las valida en orders_v2.php y warehouse_orders.php. */
    private const CAN = [
        'alistar' => ['bodega'],              // cantidades, «Alistado», nota, finalizar
        'desbloquear' => ['facturacion'],     // abrir un producto ya alistado (con su contraseña)
        'facturar' => ['facturacion'],        // marcar / quitar «Facturado»
        'descuento' => ['vendedor', 'facturacion'],
    ];
    /** Formas de pago (como en KYTE «Ir al pago»). Se guardan en client_orders.pay_method. */
    public const PAY = ['efectivo' => 'Efectivo', 'transferencia' => 'Transferencia', 'contra_entrega' => 'Contra entrega', 'credito' => 'Crédito', 'otro' => 'Otro'];
    /** Editar un pedido (productos, cliente, observación, pago): quien lo confirma (Vendedor, Facturación, Admin), solo en «Recibido». */
    public static function canEdit(string $role, array $o): bool
    {
        return $o['stage'] === 'recibido' && !empty($o['client_order_id']) && self::canMove($role, 'por_alistar');
    }
    public static function payLabel(string $p): string { return self::PAY[$p] ?? ''; }

    public const MAX_SELLER_DISCOUNT = 10.0; // regla 4: más de esto solo Admin

    public static function can(string $role, string $action): bool
    {
        if (in_array($role, ['admin', 'dev'], true)) return true;
        return in_array($role, self::CAN[$action] ?? [], true);
    }

    /** Descuento máximo del rol (null = sin límite, 0 = no puede). */
    public static function maxDiscount(string $role): ?float
    {
        if (in_array($role, ['admin', 'dev'], true)) return null;
        return self::can($role, 'descuento') ? self::MAX_SELLER_DISCOUNT : 0.0;
    }

    public static function label(string $s): string { return self::STAGES[$s] ?? $s; }

    public static function phoneKey(string $phone): ?string
    {
        $d = preg_replace('/\D+/', '', $phone) ?: '';
        return strlen($d) >= 7 ? substr($d, -10) : null;
    }

    public static function canMove(string $role, string $to): bool
    {
        if (in_array($role, ['admin', 'dev'], true)) return true;
        return in_array($role, self::WHO[$to] ?? [], true);
    }

    /** Etapas a las que se puede pasar desde la actual (hacia delante, o cancelar). */
    public static function nextStages(string $from): array
    {
        $order = array_keys(self::STAGES);
        $i = array_search($from, $order, true);
        if ($i === false || in_array($from, ['facturado', 'cancelado', 'eliminado'], true)) return [];
        return [$order[$i + 1], 'cancelado'];
    }

    /** Quién tiene que actuar en cada etapa (texto para la lista). */
    public const TURN = ['recibido' => 'Vendedor / Facturación', 'por_alistar' => 'Bodega', 'en_alistamiento' => 'Bodega', 'listo_facturar' => 'Facturación'];

    /** Siguiente paso que le toca a este rol: ['move'=>etapa,'label'=>…] (botón directo), ['go'=>'#alistar','label'=>…] (abre el pedido) o null. */
    public static function nextAction(string $role, string $stage): ?array
    {
        if ($stage === 'recibido' && self::canMove($role, 'por_alistar')) return ['move' => 'por_alistar', 'label' => 'Confirmar pedido'];
        if (in_array($stage, ['por_alistar', 'en_alistamiento'], true) && self::can($role, 'alistar')) return ['go' => '#alistar', 'label' => $stage === 'por_alistar' ? 'Empezar a alistar' : 'Seguir alistando'];
        if ($stage === 'listo_facturar' && self::canMove($role, 'facturado')) return ['go' => '', 'label' => 'Facturar'];
        return null;
    }

    /** «hace 3 h» / «hace 2 d» desde una fecha MySQL; y nivel: 0 normal, 1 > 1 día, 2 > 3 días. */
    public static function age(?string $since): array
    {
        $t = $since ? strtotime($since) : false;
        if (!$t) return ['', 0];
        $m = max(0, (int) ((time() - $t) / 60));
        $txt = $m < 60 ? 'hace ' . max(1, $m) . ' min' : ($m < 1440 ? 'hace ' . intdiv($m, 60) . ' h' : 'hace ' . intdiv($m, 1440) . ' d');
        return [$txt, $m > 4320 ? 2 : ($m > 1440 ? 1 : 0)];
    }

    /** Ficha del cliente por WhatsApp (se crea sola, regla 1). */
    public static function customer(PDO $db, string $name, string $phone): ?int
    {
        $key = self::phoneKey($phone);
        if ($key === null) return null;
        $s = $db->prepare('SELECT id FROM customers WHERE phone_key = ?');
        $s->execute([$key]);
        if ($id = $s->fetchColumn()) return (int) $id;
        $db->prepare('INSERT INTO customers (name, phone, phone_key) VALUES (?, ?, ?)')->execute([$name, $phone, $key]);
        return (int) $db->lastInsertId();
    }

    private static function addHistory(PDO $db, int $id, string $from, string $to, string $note, ?array $user): void
    {
        $name = $user ? ($user['name'] !== '' ? $user['name'] : $user['username']) : '';
        $db->prepare('INSERT INTO order_history (order_id, stage_from, stage_to, note, user_id, user_name) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $from, $to, mb_substr($note, 0, 1000), $user['id'] ?? null, $name]);
    }

    /** Crea el pedido núcleo y le pone número P-00001. $f: stage, origin, customer_*, client_order_id, warehouse_order_id, items_count, total, seller_user_id, created_by. */
    public static function create(PDO $db, array $f): int
    {
        $stage = $f['stage'] ?? 'recibido';
        $custId = self::customer($db, (string) ($f['customer_name'] ?? ''), (string) ($f['customer_phone'] ?? ''));
        $seller = $f['seller_user_id'] ?? null;
        if (!$seller && $custId) {
            $s = $db->prepare('SELECT seller_user_id FROM customers WHERE id = ?');
            $s->execute([$custId]);
            $seller = $s->fetchColumn() ?: null;
        } elseif ($seller && $custId) { // cliente nuevo o sin asignar: queda en la cartera del vendedor que vendió
            $db->prepare('UPDATE customers SET seller_user_id = ? WHERE id = ? AND seller_user_id IS NULL')->execute([(int) $seller, $custId]);
        }
        $db->prepare('INSERT INTO orders (stage, origin, customer_id, customer_name, customer_phone, seller_user_id, client_order_id, warehouse_order_id, items_count, total, note, created_by, stage_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$stage, $f['origin'] ?? 'cliente', $custId, mb_substr((string) ($f['customer_name'] ?? ''), 0, 255), mb_substr((string) ($f['customer_phone'] ?? ''), 0, 40),
                $seller, $f['client_order_id'] ?? null, $f['warehouse_order_id'] ?? null, (int) ($f['items_count'] ?? 0), (float) ($f['total'] ?? 0),
                mb_substr((string) ($f['note'] ?? ''), 0, 1000), mb_substr((string) ($f['created_by'] ?? ''), 0, 120)]);
        $id = (int) $db->lastInsertId();
        $db->prepare('UPDATE orders SET number = ? WHERE id = ?')->execute([sprintf('P-%05d', $id), $id]);
        self::addHistory($db, $id, '', $stage, 'Pedido creado (' . ($f['origin'] ?? 'cliente') . ')', $f['user'] ?? null);
        return $id;
    }

    /** Cambia de etapa con historial. Devuelve mensaje de error o null. */
    public static function move(PDO $db, int $id, string $to, string $note, ?array $user, string $role): ?string
    {
        if (!isset(self::STAGES[$to])) return 'Etapa no válida.';
        $s = $db->prepare('SELECT stage FROM orders WHERE id = ?');
        $s->execute([$id]);
        $from = $s->fetchColumn();
        if ($from === false) return 'Pedido no encontrado.';
        if (!in_array($to, self::nextStages($from), true)) return 'No se puede pasar de «' . self::label($from) . '» a «' . self::label($to) . '».';
        if (!self::canMove($role, $to)) return 'Tu perfil no puede pasar el pedido a «' . self::label($to) . '».';
        if ($to === 'cancelado' && trim($note) === '') return 'Para cancelar escribe el motivo.';
        if (in_array($to, ['listo_facturar', 'facturado'], true)) {
            // El alistamiento es obligatorio: solo se pasa a facturar cuando la bodega finalizó su checklist.
            $w = $db->prepare("SELECT w.status FROM orders o LEFT JOIN warehouse_orders w ON w.id = o.warehouse_order_id WHERE o.id = ?");
            $w->execute([$id]);
            if ($w->fetchColumn() !== 'listo') return 'Primero hay que terminar el alistamiento: marca todos los productos y toca «Finalizar alistamiento».';
        }
        $db->prepare('UPDATE orders SET stage = ?, stage_at = NOW(), responsible_user_id = ? WHERE id = ?')->execute([$to, $user['id'] ?? null, $id]);
        if ($to === 'por_alistar') self::toWarehouse($db, $id);
        self::addHistory($db, $id, $from, $to, $note, $user);
        require_once __DIR__ . '/StockCommit.php';
        StockCommit::sync($db, $id);
        return null;
    }

    /** Etapas a las que se puede devolver un pedido desde `$from` (hacia atrás, sin pasar por «Recibido»). */
    public static function backStages(string $from): array
    {
        $line = ['por_alistar', 'en_alistamiento', 'listo_facturar', 'facturado'];
        $i = array_search($from, $line, true);
        return $i === false ? [] : array_slice($line, 0, $i);
    }

    /**
     * Devuelve el pedido a una etapa anterior (Admin, Dev o Facturación, motivo obligatorio). Si estaba facturado, quita la marca;
     * si vuelve a alistamiento, reabre el checklist de bodega (los productos ya alistados siguen marcados y se desbloquean con clave).
     * Queda en el historial. Devuelve mensaje de error o null.
     */
    public static function revert(PDO $db, int $id, string $to, string $reason, ?array $user, string $role): ?string
    {
        if (!self::canDelete($role)) return 'Tu perfil no puede devolver pedidos. Lo hace Facturación o Administración.';
        if (trim($reason) === '') return 'Escribe el motivo para devolver el pedido.';
        $s = $db->prepare('SELECT stage, warehouse_order_id FROM orders WHERE id = ?');
        $s->execute([$id]);
        $o = $s->fetch(PDO::FETCH_ASSOC);
        if (!$o) return 'Pedido no encontrado.';
        if (!in_array($to, self::backStages($o['stage']), true)) return 'No se puede devolver de «' . self::label($o['stage']) . '» a «' . self::label($to) . '».';
        if (!$o['warehouse_order_id']) return 'Este pedido no tiene checklist de bodega.';
        $db->beginTransaction();
        try {
            $sets = 'invoiced_at = NULL';
            if ($to !== 'listo_facturar') $sets .= ", status = 'pendiente', finished_at = NULL";
            $db->prepare("UPDATE warehouse_orders SET $sets WHERE id = ? AND deleted_at IS NULL")->execute([$o['warehouse_order_id']]);
            $db->prepare('UPDATE orders SET stage = ?, stage_at = NOW() WHERE id = ?')->execute([$to, $id]);
            self::addHistory($db, $id, $o['stage'], $to, 'Devuelto: ' . $reason, $user);
            $db->commit();
            require_once __DIR__ . '/StockCommit.php';
            StockCommit::sync($db, $id);
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return null;
    }

    /** Quién puede eliminar un pedido (aunque esté facturado): Admin, Dev y Facturación. */
    public static function canDelete(string $role): bool
    {
        return in_array($role, ['admin', 'dev', 'facturacion'], true);
    }

    /** ¿La clave de borrado (env PEDIDOS_DELETE_PASSWORD) es la correcta? Sin variable, borrar está apagado. */
    public static function deletePasswordOk(string $given): ?string
    {
        $pass = (string) env('PEDIDOS_DELETE_PASSWORD', '');
        if ($pass === '') return 'Borrar está apagado: falta la variable PEDIDOS_DELETE_PASSWORD en Railway.';
        return hash_equals($pass, $given) ? null : 'Contraseña incorrecta.';
    }

    /**
     * «Borrar» = pasar a «Eliminado» con motivo en el historial; nada se destruye. Si tiene checklist de bodega, también lo oculta
     * (deleted_at) y cambia su huella para poder volver a crear el mismo pedido. Devuelve mensaje de error o null.
     * Con $byWarehouseId se busca el pedido núcleo por su checklist.
     */
    public static function softDelete(PDO $db, int $id, string $reason, ?array $user, string $role, bool $byWarehouseId = false): ?string
    {
        if (!self::canDelete($role)) return 'Tu perfil no puede eliminar pedidos. Lo hace Facturación o Administración.';
        if (trim($reason) === '') return 'Escribe el motivo para eliminar el pedido.';
        $st = $db->prepare('SELECT id, stage, warehouse_order_id FROM orders WHERE ' . ($byWarehouseId ? 'warehouse_order_id' : 'id') . ' = ?');
        $st->execute([$id]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        if (!$o) {
            if (!$byWarehouseId) return 'Pedido no encontrado.';
            $o = ['id' => 0, 'stage' => '', 'warehouse_order_id' => $id];
        }
        if ($o['stage'] === 'eliminado') return 'Ese pedido ya estaba eliminado.';
        $db->beginTransaction();
        try {
            if ((int) $o['id'] > 0) {
                $db->prepare("UPDATE orders SET stage = 'eliminado', stage_at = NOW() WHERE id = ?")->execute([$o['id']]);
                self::addHistory($db, (int) $o['id'], $o['stage'], 'eliminado', $reason, $user);
            }
            if ($o['warehouse_order_id']) {
                $db->prepare('UPDATE warehouse_orders SET deleted_at = NOW(), order_key = SHA1(CONCAT(order_key, id, \'del\')) WHERE id = ? AND deleted_at IS NULL')
                    ->execute([$o['warehouse_order_id']]);
            }
            $db->commit();
            if ((int) $o['id'] > 0) {
                require_once __DIR__ . '/StockCommit.php';
                StockCommit::sync($db, (int) $o['id']);
            }
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return null;
    }

    /** Al pasar a «Por alistar», un pedido de cliente crea su checklist de bodega (warehouse_orders) con los mismos productos. */
    private static function toWarehouse(PDO $db, int $id): void
    {
        $o = $db->prepare('SELECT * FROM orders WHERE id = ?');
        $o->execute([$id]);
        $o = $o->fetch(PDO::FETCH_ASSOC);
        if (!$o || $o['warehouse_order_id'] || !$o['client_order_id']) return;
        $it = $db->prepare('SELECT sku, name, qty, unit_price FROM client_order_items WHERE order_id = ? ORDER BY id');
        $it->execute([$o['client_order_id']]);
        $items = [];
        foreach ($it->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $items[] = ['code' => $r['sku'], 'desc' => $r['name'], 'qty' => (int) $r['qty'], 'priceText' => (string) (float) $r['unit_price']];
        }
        if (!$items) return;
        $order = ['order' => ['number' => $o['number'], 'client' => $o['customer_name'], 'date' => date('d/m/Y')], 'items' => $items, 'priceIsLineTotal' => false, 'docType' => 'pedido'];
        $db->prepare('INSERT INTO warehouse_orders (order_key, number, client, order_date, items_count, order_json) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([sha1('v2|' . $o['number']), $o['number'], mb_substr($o['customer_name'], 0, 255), date('d/m/Y'), count($items), json_encode($order, JSON_UNESCAPED_UNICODE)]);
        $db->prepare('UPDATE orders SET warehouse_order_id = ? WHERE id = ?')->execute([(int) $db->lastInsertId(), $id]);
    }

    /** Lo llama Pedidos bodega al crear/guardar/facturar: refleja su avance en la etapa del pedido núcleo. */
    public static function syncWarehouse(PDO $db, int $whId, ?array $user = null, string $role = ''): void
    {
        try {
            $w = $db->prepare('SELECT * FROM warehouse_orders WHERE id = ?');
            $w->execute([$whId]);
            $w = $w->fetch(PDO::FETCH_ASSOC);
            if (!$w) return;
            $o = $db->prepare('SELECT id, stage FROM orders WHERE warehouse_order_id = ?');
            $o->execute([$whId]);
            $o = $o->fetch(PDO::FETCH_ASSOC);
            if (!$o) {
                $id = self::create($db, ['stage' => 'por_alistar', 'origin' => 'extractor', 'customer_name' => $w['client'], 'warehouse_order_id' => $whId,
                    'items_count' => $w['items_count'], 'created_by' => 'Lista Bodega' . ($user ? ' · ' . ($user['name'] !== '' ? $user['name'] : $user['username']) : ''),
                    'seller_user_id' => ($role === 'vendedor' && $user) ? (int) $user['id'] : null, 'user' => $user]);
                $o = ['id' => $id, 'stage' => 'por_alistar'];
            }
            $to = $w['invoiced_at'] ? 'facturado' : ($w['status'] === 'listo' ? 'listo_facturar' : ((int) $w['checked_count'] > 0 ? 'en_alistamiento' : 'por_alistar'));
            $order = array_keys(self::STAGES);
            if (in_array($o['stage'], ['cancelado', 'eliminado'], true) || array_search($to, $order, true) <= array_search($o['stage'], $order, true)) {
                if ($w['total_final'] !== null) $db->prepare('UPDATE orders SET total = ? WHERE id = ?')->execute([$w['total_final'], $o['id']]);
                return;
            }
            $db->prepare('UPDATE orders SET stage = ?, stage_at = NOW(), items_count = ?, total = COALESCE(?, total) WHERE id = ?')
                ->execute([$to, $w['items_count'], $w['total_final'], $o['id']]);
            self::addHistory($db, (int) $o['id'], $o['stage'], $to, 'Desde Pedidos bodega', null);
            require_once __DIR__ . '/StockCommit.php';
            StockCommit::sync($db, (int) $o['id']);
        } catch (\Throwable $e) { /* migración 041 pendiente: no frenar bodega */ }
    }

    /** Condición SQL de lo que ve el usuario (regla 3): vendedor = sus clientes y pedidos; los demás todo. */
    public static function visibility(string $role, ?array $user, string $alias = 'o'): array
    {
        if ($role === 'vendedor' && $user) return ["($alias.seller_user_id = ?)", [(int) $user['id']]];
        return ['1=1', []];
    }
}
