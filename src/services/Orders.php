<?php
/**
 * Pedidos reales y reservas (plan v1.1, fase 3). El pedido es uno solo: al confirmar nace su fila en warehouse_orders
 * (bodega) y sus reservas en stock_commits, en la misma transacción. Nunca escribe STOCK (ni en la Hoja master ni en products).
 * Toda operación lleva un op_id: repetirla devuelve el mismo pedido. Los precios y la disponibilidad los pone el servidor.
 * $user = ['id' => int (0 = admin de entorno), 'name', 'role' => 'basico'|'dev', 'edit', 'cancel', 'invoice' => bool, 'max_disc' => int].
 * Ver pedidos ajenos pide «see»; editar, cancelar y facturar se conceden por vendedor (el admin los tiene todos).
 * Editar, despachar y cancelar valen solo sobre los pedidos propios, salvo con «others» (pedidos ajenos).
 */
require_once __DIR__ . '/OrderAvailability.php';
require_once __DIR__ . '/Customers.php';

class OrderError extends RuntimeException
{
    public function __construct(string $message, public int $status = 409, public array $rows = [])
    {
        parent::__construct($message);
    }
}

class Orders
{
    public const MAX_LINES = 200;

    public static function isAdmin(array $user): bool
    {
        return ($user['role'] ?? '') === 'dev';
    }

    public static function can(array $user, string $perm): bool
    {
        return self::isAdmin($user) || !empty($user[$perm]);
    }

    public static function need(array $user, string $perm): void
    {
        if (!self::can($user, $perm)) {
            $what = ['edit' => 'crear o editar', 'cancel' => 'cancelar', 'invoice' => 'facturar'][$perm];
            throw new OrderError("Tu cuenta no tiene permiso para $what.", 403);
        }
    }

    /** ¿Puede modificar o cancelar ESTE pedido? (además del permiso de la acción). $order = fila de orders. */
    public static function manages(array $user, array $order): bool
    {
        return self::isAdmin($user) || !empty($user['others']) || (int) $order['seller_user_id'] === $user['id'];
    }

    public static function managesId(PDO $db, int $orderId, ?array $user): bool
    {
        return $user !== null && self::can($user, 'edit') && self::manages($user, self::row($db, $orderId));
    }

    private static function needOwn(array $user, array $order): void
    {
        if (!self::manages($user, $order)) throw new OrderError('Este pedido es de ' . $order['seller_name'] . ': tu cuenta solo modifica sus propios pedidos.', 403);
    }

    public static function maxDiscount(array $user): int
    {
        return self::isAdmin($user) ? 100 : (int) ($user['max_disc'] ?? 0);
    }

    /** Total comercial: subtotal con descuento, redondeado una sola vez, más el envío. Bodega y su PDF usan esta misma cuenta. */
    public static function total(float $subtotal, float $disc, float $delivery): int
    {
        return (int) (round($subtotal * (1 - $disc / 100)) + round($delivery));
    }

    /** Descuento, envío, anticipo, total y saldo del pedido enlazado a bodega. */
    public static function commercial(PDO $db, int $orderId): array
    {
        $o = self::row($db, $orderId);
        return ['disc' => (float) $o['discount_pct'], 'delivery' => (int) round((float) $o['delivery_fee']), 'deposit' => (int) round((float) $o['deposit']),
            'total' => (int) round((float) $o['total']), 'balance' => (int) round((float) $o['total'] - (float) $o['deposit'])];
    }

    /** Horas que se propone mantener una reserva sin facturar. Al vencer solo se avisa: liberar es una decisión de una persona. */
    public static function holdHours(): int
    {
        $n = (int) env('KINO_RESERVA_HORAS', '48');
        return $n > 0 ? $n : 48;
    }

    /** La lectura de la Hoja master vale si la última sincronización buena no supera KINO_STOCK_MAX_HORAS (6). */
    public static function stockIsFresh(PDO $db): bool
    {
        $max = (int) env('KINO_STOCK_MAX_HORAS', '6');
        $s = $db->prepare("SELECT COUNT(*) FROM sync_status WHERE name = 'hoja' AND last_ok_at >= NOW() - INTERVAL ? HOUR");
        $s->execute([$max > 0 ? $max : 6]);
        return (int) $s->fetchColumn() > 0;
    }

    // ── Disponibilidad ──

    /** [sku => {sku, name, price, stock}] de productos vendibles. $lock = bloquear filas (siempre en orden de SKU). */
    private static function products(PDO $db, array $codes, bool $lock): array
    {
        if (!$codes) return [];
        sort($codes, SORT_STRING);
        $s = $db->prepare('SELECT sku, name, price_suggested AS price, ' . stockSql() . ' AS stock FROM products
            WHERE archived = 0 AND sku IN (' . self::marks($codes) . ') ORDER BY sku' . ($lock ? ' FOR UPDATE' : ''));
        $s->execute($codes);
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['sku']] = $r;
        return $out;
    }

    /** Vista previa de OrderAvailability con los saldos actuales; las reservas del pedido $exclude no cuentan. */
    private static function availability(PDO $db, array $items, array $products, int $exclude): array
    {
        $codes = array_values(array_unique(array_column($items, 'code')));
        $held = [];
        $s = $db->prepare("SELECT sku, status, SUM(qty) AS n FROM stock_commits
            WHERE status IN ('reservado', 'facturado') AND order_id <> ? AND sku IN (" . self::marks($codes) . ') GROUP BY sku, status');
        $s->execute(array_merge([$exclude], $codes));
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $held[$r['sku']][$r['status']] = (int) $r['n'];
        $fresh = self::stockIsFresh($db);
        $balances = [];
        foreach ($codes as $c) {
            $stock = $products[$c]['stock'] ?? null;
            $balances[$c] = [
                'stock' => $fresh && $stock !== null ? max(0, (int) $stock) : null, // 0 o negativo en Master = agotado
                'reserved' => $held[$c]['reservado'] ?? 0,
                'invoiced' => $held[$c]['facturado'] ?? 0,
            ];
        }
        return OrderAvailability::preview($items, $balances);
    }

    /** Valida líneas [{code, qty}] y las agrupa por SKU tal como está en el catálogo. */
    private static function lines(mixed $items): array
    {
        if (!is_array($items) || !$items || count($items) > self::MAX_LINES) throw new OrderError('El pedido necesita entre 1 y ' . self::MAX_LINES . ' líneas.', 400);
        $out = [];
        foreach ($items as $i) {
            $code = is_array($i) && is_string($i['code'] ?? null) ? trim($i['code']) : '';
            $qty = is_array($i) ? ($i['qty'] ?? null) : null;
            if ($code === '' || mb_strlen($code) > 100 || !is_int($qty) || $qty < 1 || $qty > 9999) throw new OrderError('Revisa el código y las unidades de cada línea.', 400);
            $k = mb_strtoupper($code);
            $out[$k] = ['code' => $code, 'qty' => $qty + ($out[$k]['qty'] ?? 0)];
        }
        return array_values($out);
    }

    /** Líneas con precio, nombre y SKU canónico + disponibilidad. Para revisar antes de confirmar. */
    public static function preview(PDO $db, mixed $items, int $exclude = 0): array
    {
        $lines = self::lines($items);
        $products = self::products($db, array_column($lines, 'code'), false);
        $lines = self::canonical($lines, $products);
        return self::describe(self::availability($db, $lines, $products, $exclude), $products);
    }

    private static function canonical(array $lines, array $products): array
    {
        $bySku = [];
        foreach ($products as $p) $bySku[mb_strtoupper($p['sku'])] = (string) $p['sku'];
        foreach ($lines as &$l) $l['code'] = $bySku[mb_strtoupper($l['code'])] ?? $l['code'];
        return $lines;
    }

    private static function describe(array $rows, array $products): array
    {
        foreach ($rows as &$r) {
            $p = $products[$r['code']] ?? null;
            $r['name'] = $p ? (string) $p['name'] : '';
            $r['price'] = $p ? max(0, (int) round((float) $p['price'])) : 0;
            if (!$p) $r['status'] = 'no existe';
        }
        return $rows;
    }

    // ── Clientes ──

    public static function phoneKey(string $phone): ?string
    {
        $d = preg_replace('/\D+/', '', $phone);
        if (strlen($d) === 12 && str_starts_with($d, '57')) $d = substr($d, 2);
        return strlen($d) >= 7 ? substr($d, 0, 20) : null;
    }

    public static function customers(PDO $db, string $q): array
    {
        $like = '%' . addcslashes(mb_substr(trim($q), 0, 80), '%_\\') . '%';
        $digits = preg_replace('/\D+/', '', $q);
        $s = $db->prepare('SELECT id, name, phone, city, address, doc_id, note, balance, debt_since FROM customers WHERE name LIKE ? OR (phone_key IS NOT NULL AND ? <> \'\' AND phone_key LIKE ?) ORDER BY name LIMIT 50');
        $s->execute([$like, $digits, '%' . $digits . '%']);
        // balance y days: para avisar en el carrito que el cliente debe
        return array_map(fn($c) => ['balance' => (int) round((float) $c['balance']), 'days' => Customers::days($c)] + $c, $s->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Crea o actualiza una ficha. Se identifica por id o por teléfono, nunca por nombre (hay homónimos). */
    public static function saveCustomer(PDO $db, array $in, array $user): array
    {
        if (!self::can($user, 'invoice')) self::need($user, 'edit'); // quien factura también necesita crear la ficha para la cartera
        $cut = fn(string $k, int $n) => mb_substr(trim((string) (is_scalar($in[$k] ?? '') ? ($in[$k] ?? '') : '')), 0, $n);
        $id = (int) ($in['id'] ?? 0);
        $name = $cut('name', 120);
        if ($name === '') throw new OrderError('Escribe el nombre del cliente.', 400);
        $phone = $cut('phone', 40);
        $key = self::phoneKey($phone);
        $extra = [$cut('doc_id', 40), $cut('city', 80), $cut('address', 255), $cut('note', 1000)];
        if ($key !== null) {
            $s = $db->prepare('SELECT id, name FROM customers WHERE phone_key = ?');
            $s->execute([$key]);
            $same = $s->fetch(PDO::FETCH_ASSOC);
            if ($same && (int) $same['id'] !== $id) throw new OrderError('Ese teléfono ya es del cliente «' . $same['name'] . '». Elígelo de la lista.');
        }
        if ($id) {
            $db->prepare('UPDATE customers SET name = ?, phone = ?, phone_key = ?, doc_id = ?, city = ?, address = ?, note = ? WHERE id = ?')
                ->execute(array_merge([$name, $phone, $key], $extra, [$id]));
        } else {
            $db->prepare('INSERT INTO customers (name, phone, phone_key, doc_id, city, address, note, seller_user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(array_merge([$name, $phone, $key], $extra, [$user['id'] ?: null]));
            $id = (int) $db->lastInsertId();
        }
        return ['id' => $id, 'name' => $name, 'phone' => $phone];
    }

    private static function customer(PDO $db, int $id): array
    {
        $s = $db->prepare('SELECT id, name, phone FROM customers WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: throw new OrderError('Elige un cliente de la lista (o créalo en Clientes).', 400);
    }

    // ── Transacciones ──

    /** READ COMMITTED: tras bloquear las variantes se ven las reservas ya confirmadas por otro vendedor. Reintenta si hay interbloqueo. */
    public static function transaction(PDO $db, callable $fn): mixed
    {
        for ($try = 1; ; $try++) {
            $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $db->beginTransaction();
            try {
                $r = $fn();
                $db->commit();
                return $r;
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $code = $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
                if ($try >= 3 || !in_array($code, [1062, 1205, 1213], true)) throw $e;
            }
        }
    }

    private static function op(mixed $op): string
    {
        if (!is_string($op) || !preg_match('/^[A-Za-z0-9-]{8,64}$/', $op)) throw new OrderError('Falta el identificador de la operación. Recarga la página.', 400);
        return $op;
    }

    /** id del pedido si esta operación ya se hizo. */
    private static function done(PDO $db, string $op): ?int
    {
        $s = $db->prepare('SELECT order_id FROM order_history WHERE op_id = ?');
        $s->execute([$op]);
        $id = $s->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private static function history(PDO $db, int $orderId, ?string $op, string $action, string $note, array $user): void
    {
        $db->prepare('INSERT INTO order_history (order_id, op_id, action, note, user_id, user_name) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$orderId, $op, $action, mb_substr($note, 0, 1000), $user['id'], mb_substr($user['name'], 0, 120)]);
    }

    private static function lockOrder(PDO $db, int $id, array $user): array
    {
        $s = $db->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
        $s->execute([$id]);
        $o = $s->fetch(PDO::FETCH_ASSOC);
        // Las acciones tienen su propio permiso (facturar, despachar…): aquí solo se esconden los borradores ajenos
        if (!$o || ($o['stage'] === 'borrador' && !self::isAdmin($user) && (int) $o['seller_user_id'] !== $user['id'])) throw new OrderError('Ese pedido no existe.', 404);
        return $o;
    }

    /** Listas y detalle: un borrador es solo de quien lo escribe (y del admin); los confirmados, de quien tenga «ver transacciones de otros». */
    private static function canSee(array $o, array $user): bool
    {
        return self::isAdmin($user) || (int) $o['seller_user_id'] === $user['id'] || ($o['stage'] !== 'borrador' && !empty($user['see']));
    }

    // ── Crear, confirmar y editar ──

    /**
     * $in = {op, id?, version?, confirm: bool, customer_id, items: [{code, qty}], disc, delivery, deposit, note}.
     * confirm=false guarda un borrador (sin reserva). Un pedido confirmado se puede editar mientras bodega no lo haya empezado.
     */
    public static function save(PDO $db, array $in, array $user): array
    {
        self::need($user, 'edit');
        $op = self::op($in['op'] ?? null);
        $lines = self::lines($in['items'] ?? null);
        $confirm = !empty($in['confirm']);
        $id = (int) ($in['id'] ?? 0);
        $disc = is_numeric($in['disc'] ?? 0) ? (float) ($in['disc'] ?? 0) : -1;
        if ($disc < 0 || $disc > 100) throw new OrderError('Revisa el descuento.', 400);
        $money = function (string $k) use ($in): int {
            $v = $in[$k] ?? 0;
            if (!is_numeric($v) || $v < 0 || $v > 999999999) throw new OrderError('Revisa el envío y el anticipo.', 400);
            return (int) round((float) $v);
        };
        $delivery = $money('delivery');
        $deposit = $money('deposit');
        $note = mb_substr(trim((string) (is_string($in['note'] ?? null) ? $in['note'] : '')), 0, 1000);

        $orderId = self::transaction($db, function () use ($db, $in, $user, $op, $lines, $confirm, $id, $disc, $delivery, $deposit, $note) {
            if ($prev = self::done($db, $op)) return $prev;
            $old = $id ? self::lockOrder($db, $id, $user) : null;
            if ($old) {
                self::needOwn($user, $old);
                if ($old['stage'] === 'cancelado') throw new OrderError('Este pedido está cancelado.');
                if ((int) ($in['version'] ?? 0) !== (int) $old['version']) throw new OrderError('Otra persona cambió este pedido. Vuelve a abrirlo.');
                if ($old['stage'] === 'confirmado') {
                    if (!$confirm) throw new OrderError('Un pedido confirmado no vuelve a borrador.');
                    $w = self::lockWarehouse($db, (int) $old['warehouse_order_id']);
                    if (!$w || $w['lines_json'] !== null || $w['status'] === 'listo') throw new OrderError('Bodega ya empezó a alistar este pedido: no se puede editar.');
                }
            }
            // Cada vendedor tiene su tope; al editar puede conservar (no subir) un descuento que autorizó el admin.
            $max = max(self::maxDiscount($user), $old ? (float) $old['discount_pct'] : 0);
            if ($disc > $max) throw new OrderError('El descuento permitido es de 0 a ' . (float) $max . ' %.', 403);
            $customer = self::customer($db, (int) ($in['customer_id'] ?? 0));
            $products = self::products($db, array_column($lines, 'code'), true);
            if ($prev = self::done($db, $op)) return $prev; // otro envío de la misma operación terminó mientras se esperaba el bloqueo
            $lines = self::canonical($lines, $products);
            $rows = self::describe(self::availability($db, $lines, $products, $id), $products);
            $bad = array_values(array_filter($rows, fn($r) => $r['status'] === 'no existe'));
            if ($bad) throw new OrderError('No está en el catálogo: ' . implode(', ', array_column($bad, 'code')), 409, $rows);
            if ($confirm) {
                $bad = array_filter($rows, fn($r) => $r['status'] !== 'disponible' || $r['price'] <= 0);
                if ($bad) throw new OrderError('No se puede confirmar: ' . implode('; ', array_map(fn($r) => $r['code'] . ' ' . match (true) {
                    $r['status'] === 'faltante' => 'solo hay ' . $r['available'],
                    $r['status'] === 'agotado' => 'agotado',
                    $r['status'] === 'revisar' => 'sin stock confirmado',
                    default => 'sin precio',
                }, $bad)), 409, $rows);
            }
            $sub = 0;
            foreach ($rows as $r) $sub += $r['qty'] * $r['price'];
            $total = self::total($sub, $disc, $delivery);
            if ($deposit > $total) throw new OrderError('El anticipo no puede ser mayor que el total.', 400);
            $stage = $confirm ? 'confirmado' : 'borrador';
            $data = [$stage, $customer['id'], $customer['name'], $customer['phone'], count($rows), $total, $disc, $delivery, $deposit, $note];
            $sets = 'stage = ?, customer_id = ?, customer_name = ?, customer_phone = ?, items_count = ?, total = ?, discount_pct = ?, delivery_fee = ?, deposit = ?, note = ?';
            if ($old) {
                $oid = $id;
                $db->prepare("UPDATE orders SET $sets, version = version + 1 WHERE id = ?")->execute(array_merge($data, [$oid]));
            } else {
                $db->prepare('INSERT INTO orders (seller_user_id, seller_name) VALUES (?, ?)')->execute([$user['id'], mb_substr($user['name'], 0, 120)]);
                $oid = (int) $db->lastInsertId();
                $db->prepare("UPDATE orders SET $sets, number = ? WHERE id = ?")->execute(array_merge($data, [sprintf('P-%05d', $oid), $oid]));
            }
            $db->prepare('DELETE FROM order_lines WHERE order_id = ?')->execute([$oid]);
            $ins = $db->prepare('INSERT INTO order_lines (order_id, sku, name, qty, price) VALUES (?, ?, ?, ?, ?)');
            foreach ($rows as $r) $ins->execute([$oid, $r['code'], mb_substr($r['name'], 0, 255), $r['qty'], $r['price']]);
            if ($confirm) {
                self::release($db, $oid, 'editado');
                $res = $db->prepare("INSERT INTO stock_commits (order_id, sku, qty, status, created_at) VALUES (?, ?, ?, 'reservado', NOW())");
                foreach ($rows as $r) $res->execute([$oid, $r['code'], $r['qty']]);
                $db->prepare('UPDATE orders SET expires_at = NOW() + INTERVAL ? HOUR WHERE id = ?')->execute([self::holdHours(), $oid]);
                self::toWarehouse($db, $oid);
            }
            self::history($db, $oid, $op, !$confirm ? 'borrador' : ($old && $old['stage'] === 'confirmado' ? 'editado' : 'confirmado'), '', $user);
            return $oid;
        });
        return self::get($db, $orderId, $user);
    }

    /** Fila de bodega del pedido (una sola, order_key fijo), con el mismo formato que envía el Extractor. */
    private static function toWarehouse(PDO $db, int $id): void
    {
        $o = self::row($db, $id);
        $lines = self::orderLines($db, $id);
        $json = json_encode([
            'order' => ['number' => $o['number'], 'client' => $o['customer_name'], 'date' => date('d/m/Y'), 'priceIsLineTotal' => false,
                'itemsPdf' => count($lines), 'unitsPdf' => array_sum(array_column($lines, 'qty'))],
            'items' => array_map(fn($l) => ['code' => $l['sku'], 'desc' => $l['name'], 'qty' => (int) $l['qty'], 'priceText' => priceText($l['price'])], $lines),
            'warnings' => [],
        ], JSON_UNESCAPED_UNICODE);
        $data = [$o['number'], $o['customer_name'], date('d/m/Y'), count($lines), $json];
        if ($o['warehouse_order_id']) {
            $db->prepare('UPDATE warehouse_orders SET number = ?, client = ?, order_date = ?, items_count = ?, order_json = ? WHERE id = ?')
                ->execute(array_merge($data, [$o['warehouse_order_id']]));
            return;
        }
        $db->prepare('INSERT INTO warehouse_orders (number, client, order_date, items_count, order_json, order_key) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(array_merge($data, [sha1('kino-pedido-' . $id)]));
        $db->prepare('UPDATE orders SET warehouse_order_id = ? WHERE id = ?')->execute([(int) $db->lastInsertId(), $id]);
    }

    private static function lockWarehouse(PDO $db, int $id): ?array
    {
        $s = $db->prepare('SELECT id, status, lines_json, invoiced_at FROM warehouse_orders WHERE id = ? FOR UPDATE');
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Hora de Colombia, la misma del corte SYS que escribe la persona (la de MySQL puede ser UTC). */
    private static function now(): string
    {
        return (new DateTime('now', new DateTimeZone('America/Bogota')))->format('Y-m-d H:i:s');
    }

    private static function release(PDO $db, int $orderId, string $reason): void
    {
        $db->prepare("UPDATE stock_commits SET status = 'liberado', reason = ?, released_at = NOW() WHERE order_id = ? AND status = 'reservado'")
            ->execute([$reason, $orderId]);
    }

    // ── Cancelar, facturar, despachar, conciliar ──

    public static function cancel(PDO $db, int $id, string $reason, mixed $op, array $user): array
    {
        self::need($user, 'cancel');
        $op = self::op($op);
        $reason = trim($reason);
        if ($reason === '') throw new OrderError('Escribe el motivo de la cancelación.', 400);
        self::transaction($db, function () use ($db, $id, $reason, $op, $user) {
            if (self::done($db, $op)) return;
            $o = self::lockOrder($db, $id, $user);
            self::needOwn($user, $o);
            if ($o['stage'] === 'cancelado') return;
            if (self::units($db, $id, ['facturado', 'conciliado'])) throw new OrderError('Ya tiene unidades facturadas: quita primero «Facturado» en Pedidos bodega.');
            self::release($db, $id, 'cancelado');
            $db->prepare("UPDATE orders SET stage = 'cancelado', version = version + 1 WHERE id = ?")->execute([$id]);
            if ($o['warehouse_order_id']) $db->prepare('UPDATE warehouse_orders SET deleted_at = NOW() WHERE id = ?')->execute([$o['warehouse_order_id']]);
            self::history($db, $id, $op, 'cancelado', $reason, $user);
        });
        return self::get($db, $id, $user);
    }

    /**
     * Marca o quita «Facturado» de un pedido de bodega enlazado (se llama DENTRO de self::transaction).
     * Se factura lo alistado: esas unidades pasan de reservadas a facturadas; lo que falte sigue reservado (pendiente).
     * Un cambio o agregado de bodega solo entra si hay disponibilidad. Quitar la marca las devuelve a reservadas.
     */
    public static function setInvoiced(PDO $db, int $orderId, int $warehouseId, bool $on, array $user): void
    {
        self::need($user, 'invoice');
        $o = self::lockOrder($db, $orderId, $user);
        if ($o['stage'] !== 'confirmado') throw new OrderError('Este pedido no está activo.');
        $w = self::lockWarehouse($db, $warehouseId);
        if (!$w || $w['status'] !== 'listo') throw new OrderError('Solo se puede marcar como facturado un pedido listo.');
        if ((bool) $w['invoiced_at'] === $on) return;
        $db->prepare('UPDATE warehouse_orders SET invoiced_at = ' . ($on ? 'NOW()' : 'NULL') . ', invoiced_by = ? WHERE id = ?')->execute([$on ? $user['name'] : null, $warehouseId]);
        if (!$on) {
            if (self::units($db, $orderId, ['conciliado'])) throw new OrderError('Ya se concilió con SYS: no se puede quitar «Facturado».');
            if (self::shipped($db, $orderId)) throw new OrderError('Ya tiene despachos: no se puede quitar «Facturado».');
            $db->prepare("UPDATE stock_commits SET status = 'reservado', invoiced_at = NULL WHERE order_id = ? AND status = 'facturado'")->execute([$orderId]);
            self::reprice($db, $orderId, []);
            self::history($db, $orderId, null, 'sin facturar', '', $user);
            return;
        }
        $picked = self::picked($w);
        if (!$picked) throw new OrderError('El pedido no tiene unidades alistadas.');
        $items = [];
        foreach ($picked as $sku => $qty) $items[] = ['code' => (string) $sku, 'qty' => $qty];
        $products = self::products($db, array_column($items, 'code'), true);
        $items = self::canonical($items, $products);
        $reserved = self::units($db, $orderId, ['reservado']);
        $extra = array_values(array_filter($items, fn($i) => $i['qty'] > ($reserved[$i['code']] ?? 0)));
        if ($extra) { // lo que supera la reserva propia debe estar libre
            $bad = array_filter(self::availability($db, $extra, $products, $orderId), fn($r) => $r['status'] !== 'disponible');
            if ($bad) throw new OrderError('Bodega cambió o agregó productos sin disponibilidad: ' . implode(', ', array_column($bad, 'code')));
        }
        $sold = [];
        foreach ($items as $i) $sold[$i['code']] = ($sold[$i['code']] ?? 0) + $i['qty'];
        $db->prepare("UPDATE stock_commits SET status = 'liberado', reason = 'facturado', released_at = NOW() WHERE order_id = ? AND status = 'reservado'")->execute([$orderId]);
        $ins = $db->prepare('INSERT INTO stock_commits (order_id, sku, qty, status, created_at, invoiced_at) VALUES (?, ?, ?, ?, NOW(), ?)');
        foreach ($sold as $sku => $qty) $ins->execute([$orderId, $sku, $qty, 'facturado', self::now()]);
        $swapped = []; // un producto cambiado en bodega ya no queda pendiente: lo reemplazó el otro
        $prices = [];
        foreach (json_decode((string) $w['lines_json'], true) ?: [] as $l) {
            $code = (string) ($l['code'] ?? '');
            if (is_numeric($l['price'] ?? null)) $prices[$code] = (float) $l['price'];
            $base = (string) ($l['base']['code'] ?? '');
            if (!empty($l['orig']) && $base !== '' && $base !== $code) $swapped[$base] = ($swapped[$base] ?? 0) + (int) ($l['origQty'] ?? 0);
        }
        foreach ($reserved as $sku => $qty) { // faltante: queda pendiente
            $left = $qty - ($sold[$sku] ?? 0) - ($swapped[$sku] ?? 0);
            if ($left > 0) $ins->execute([$orderId, $sku, $left, 'reservado', null]);
        }
        self::reprice($db, $orderId, $prices);
        self::history($db, $orderId, null, 'facturado', '', $user);
    }

    /**
     * Deja las líneas y el total del pedido iguales a lo vigente (facturado + pendiente). El precio es el del pedido;
     * para un producto que bodega cambió o agregó, el que quedó en bodega ($prices, puesto por el servidor).
     */
    private static function reprice(PDO $db, int $orderId, array $prices): void
    {
        $known = [];
        $names = [];
        foreach (self::orderLines($db, $orderId) as $l) {
            $known[$l['sku']] = (float) $l['price'];
            $names[$l['sku']] = $l['name'];
        }
        $units = self::units($db, $orderId, ['reservado', 'facturado', 'conciliado']);
        $new = array_map('strval', array_keys(array_diff_key($units, $known)));
        $products = self::products($db, $new, false);
        $db->prepare('DELETE FROM order_lines WHERE order_id = ?')->execute([$orderId]);
        $ins = $db->prepare('INSERT INTO order_lines (order_id, sku, name, qty, price) VALUES (?, ?, ?, ?, ?)');
        $sub = 0;
        foreach ($units as $sku => $qty) {
            $price = $known[$sku] ?? $prices[$sku] ?? (float) ($products[$sku]['price'] ?? 0);
            $ins->execute([$orderId, $sku, mb_substr((string) ($names[$sku] ?? $products[$sku]['name'] ?? ''), 0, 255), $qty, $price]);
            $sub += $qty * $price;
        }
        $o = self::row($db, $orderId);
        $total = $units ? self::total($sub, (float) $o['discount_pct'], (float) $o['delivery_fee']) : 0;
        $db->prepare('UPDATE orders SET total = ?, items_count = ?, version = version + 1 WHERE id = ?')->execute([$total, count($units), $orderId]);
    }

    /** Pedido enlazado a una fila de bodega (null = pedido del Extractor, sin reservas). */
    public static function byWarehouse(PDO $db, int $warehouseId): ?int
    {
        $s = $db->prepare('SELECT id FROM orders WHERE warehouse_order_id = ?');
        $s->execute([$warehouseId]);
        $id = $s->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** [sku => unidades alistadas] según el avance guardado en bodega. */
    private static function picked(array $warehouse): array
    {
        $out = [];
        foreach (json_decode((string) $warehouse['lines_json'], true) ?: [] as $l) {
            $qty = max(0, (int) ($l['qty'] ?? 0));
            if ($qty > 0) $out[(string) ($l['code'] ?? '')] = ($out[(string) ($l['code'] ?? '')] ?? 0) + $qty;
        }
        return $out;
    }

    /** Pasa a facturadas las unidades que quedaron pendientes (segunda entrega). */
    public static function invoicePending(PDO $db, int $id, mixed $op, array $user): array
    {
        self::need($user, 'invoice');
        return self::pendingAction($db, $id, $op, $user, 'facturado', function () use ($db, $id) {
            $db->prepare("UPDATE stock_commits SET status = 'facturado', invoiced_at = ? WHERE order_id = ? AND status = 'reservado'")->execute([self::now(), $id]);
        });
    }

    /** El cliente ya no quiere lo pendiente: se libera la reserva; lo facturado no cambia. */
    public static function releasePending(PDO $db, int $id, mixed $op, array $user): array
    {
        self::need($user, 'cancel');
        return self::pendingAction($db, $id, $op, $user, 'liberado', function () use ($db, $id) {
            self::release($db, $id, 'pendiente anulado');
            self::reprice($db, $id, []);
        });
    }

    private static function pendingAction(PDO $db, int $id, mixed $op, array $user, string $action, callable $fn): array
    {
        $op = self::op($op);
        self::transaction($db, function () use ($db, $id, $op, $user, $action, $fn) {
            if (self::done($db, $op)) return;
            $o = self::lockOrder($db, $id, $user);
            if ($action === 'liberado') self::needOwn($user, $o); // anular es cancelar; facturar lo gobierna su permiso
            if (!self::units($db, $id, ['facturado', 'conciliado']) || !self::units($db, $id, ['reservado'])) throw new OrderError('No hay unidades pendientes después de facturar.');
            $fn();
            self::history($db, $id, $op, $action, 'pendientes', $user);
        });
        return self::get($db, $id, $user);
    }

    /** $items = [{code, qty}] que salen en esta guía; nunca más de lo facturado sin despachar. */
    public static function dispatch(PDO $db, int $id, mixed $items, string $guide, string $carrier, mixed $op, array $user): array
    {
        self::need($user, 'edit');
        $op = self::op($op);
        $lines = self::lines($items);
        $guide = mb_substr(trim($guide), 0, 100);
        if ($guide === '') throw new OrderError('Escribe el número de guía o quién recibió.', 400);
        self::transaction($db, function () use ($db, $id, $lines, $guide, $carrier, $op, $user) {
            if (self::done($db, $op)) return;
            self::needOwn($user, self::lockOrder($db, $id, $user));
            $cap = self::units($db, $id, ['facturado', 'conciliado']);
            foreach (self::shipped($db, $id) as $sku => $n) $cap[$sku] = ($cap[$sku] ?? 0) - $n;
            $ins = $db->prepare('INSERT INTO order_shipments (order_id, sku, qty, guide, carrier, created_by) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($lines as $l) {
                if ($l['qty'] > ($cap[$l['code']] ?? 0)) throw new OrderError($l['code'] . ': solo hay ' . max(0, $cap[$l['code']] ?? 0) . ' facturadas sin despachar.');
                $ins->execute([$id, $l['code'], $l['qty'], $guide, mb_substr(trim($carrier), 0, 100), mb_substr($user['name'], 0, 120)]);
            }
            self::history($db, $id, $op, 'despacho', $guide, $user);
        });
        return self::get($db, $id, $user);
    }

    /**
     * Solo admin: deja de restar las unidades facturadas cuyo SKU figura en una carga SYS CONFIRMADA (aplicada y verificada
     * en la Hoja master) con corte posterior a la factura. Una vista previa, un conteo, una carga revertida o un código
     * creado sin aplicar no sirven. Quien concilia confirma que ese SYS ya refleja la venta.
     */
    public static function reconcile(PDO $db, int $id, mixed $op, array $user): array
    {
        if (!self::isAdmin($user)) throw new OrderError('Solo el admin concilia con SYS.', 403);
        $op = self::op($op);
        // Mismo candado que aplicar y revertir cargas: una carga no se revierte mientras se está conciliando con ella.
        if (!acquireSyncLock($db)) throw new OrderError(SYNC_BUSY_MESSAGE);
        try {
        self::transaction($db, function () use ($db, $id, $op, $user) {
            if (self::done($db, $op)) return;
            self::lockOrder($db, $id, $user);
            // COLLATE: las tablas de cargas no declaran la intercalación
            $s = $db->prepare("SELECT c.id, MAX(l.id) FROM stock_commits c
                JOIN inventory_load_rows r ON r.sku COLLATE utf8mb4_unicode_ci = c.sku AND r.applied = 1
                JOIN inventory_loads l ON l.id = r.load_id AND l.source = 'SYS' AND l.status = 'aplicada' AND l.cut_at > c.invoiced_at
                WHERE c.order_id = ? AND c.status = 'facturado' GROUP BY c.id");
            $s->execute([$id]);
            $found = $s->fetchAll(PDO::FETCH_KEY_PAIR);
            if (!$found) throw new OrderError('Aún no hay una carga SYS confirmada, con corte posterior a la factura, para estos códigos.');
            $up = $db->prepare("UPDATE stock_commits SET status = 'conciliado', released_at = NOW(), reason = 'SYS', load_id = ? WHERE id = ?");
            foreach ($found as $commit => $load) $up->execute([$load, $commit]);
            self::history($db, $id, $op, 'conciliado', count($found) . ' líneas, carga SYS ' . implode(', ', array_unique($found)), $user);
        });
        } finally {
            $db->query("SELECT RELEASE_LOCK('vf_sync')");
        }
        return self::get($db, $id, $user);
    }

    /**
     * Solo admin, con motivo: las unidades conciliadas vuelven a «facturado» (restan disponibilidad otra vez). Es el paso
     * previo para poder revertir la carga SYS con la que se conciliaron.
     */
    public static function unreconcile(PDO $db, int $id, string $reason, mixed $op, array $user): array
    {
        if (!self::isAdmin($user)) throw new OrderError('Solo el admin deshace una conciliación.', 403);
        $op = self::op($op);
        $reason = trim($reason);
        if ($reason === '') throw new OrderError('Escribe el motivo.', 400);
        self::transaction($db, function () use ($db, $id, $reason, $op, $user) {
            if (self::done($db, $op)) return;
            self::lockOrder($db, $id, $user);
            $s = $db->prepare("UPDATE stock_commits SET status = 'facturado', released_at = NULL, reason = '', load_id = NULL WHERE order_id = ? AND status = 'conciliado'");
            $s->execute([$id]);
            if (!$s->rowCount()) throw new OrderError('Este pedido no tiene unidades conciliadas.');
            self::history($db, $id, $op, 'sin conciliar', $reason, $user);
        });
        return self::get($db, $id, $user);
    }

    // ── Lectura ──

    /** [sku => unidades] en esos estados. */
    private static function units(PDO $db, int $orderId, array $statuses): array
    {
        $s = $db->prepare('SELECT sku, SUM(qty) FROM stock_commits WHERE order_id = ? AND status IN (' . self::marks($statuses) . ') GROUP BY sku');
        $s->execute(array_merge([$orderId], $statuses));
        return array_map('intval', $s->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    private static function shipped(PDO $db, int $orderId): array
    {
        $s = $db->prepare('SELECT sku, SUM(qty) FROM order_shipments WHERE order_id = ? GROUP BY sku');
        $s->execute([$orderId]);
        return array_map('intval', $s->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    private static function marks(array $a): string
    {
        return implode(',', array_fill(0, max(1, count($a)), '?'));
    }

    private static function row(PDO $db, int $id): array
    {
        $s = $db->prepare('SELECT * FROM orders WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: throw new OrderError('Ese pedido no existe.', 404);
    }

    private static function orderLines(PDO $db, int $id): array
    {
        $s = $db->prepare('SELECT sku, name, qty, price FROM order_lines WHERE order_id = ? ORDER BY id');
        $s->execute([$id]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    private const SELECT = "SELECT o.*, w.status AS w_status, w.lines_json IS NOT NULL AS w_started, w.invoiced_at AS w_invoiced,
        o.expires_at IS NOT NULL AND o.expires_at < NOW() AS expired,
        (SELECT COALESCE(SUM(qty), 0) FROM stock_commits c WHERE c.order_id = o.id AND c.status = 'reservado') AS reserved,
        (SELECT COALESCE(SUM(qty), 0) FROM stock_commits c WHERE c.order_id = o.id AND c.status IN ('facturado', 'conciliado')) AS invoiced,
        (SELECT COALESCE(SUM(qty), 0) FROM stock_commits c WHERE c.order_id = o.id AND c.status = 'conciliado') AS reconciled,
        (SELECT COALESCE(SUM(qty), 0) FROM order_shipments s WHERE s.order_id = o.id) AS shipped
        FROM orders o LEFT JOIN warehouse_orders w ON w.id = o.warehouse_order_id";

    private static function present(array $o): array
    {
        $reserved = (int) $o['reserved'];
        $invoiced = (int) $o['invoiced'];
        $shipped = (int) $o['shipped'];
        $pending = $reserved + max(0, $invoiced - $shipped);
        $state = match (true) {
            $o['stage'] !== 'confirmado' => $o['stage'],
            $shipped > 0 => $pending > 0 ? 'despacho parcial' : 'despachado',
            $o['w_invoiced'] !== null => 'facturado',
            $o['w_status'] === 'listo' => 'alistado',
            (bool) $o['w_started'] => 'en alistamiento',
            default => 'por alistar',
        };
        return [
            'id' => (int) $o['id'], 'number' => $o['number'], 'state' => $state, 'stage' => $o['stage'], 'version' => (int) $o['version'],
            'customer_id' => (int) $o['customer_id'], 'client' => $o['customer_name'], 'phone' => $o['customer_phone'],
            'seller' => $o['seller_name'], 'items_count' => (int) $o['items_count'],
            'total' => (int) round((float) $o['total']), 'disc' => (float) $o['discount_pct'], 'delivery' => (int) round((float) $o['delivery_fee']),
            'deposit' => (int) round((float) $o['deposit']), 'balance' => (int) round((float) $o['total'] - (float) $o['deposit']),
            'note' => $o['note'], 'date' => $o['created_at'], 'expires' => $reserved && !$invoiced ? $o['expires_at'] : null,
            'expired' => $reserved && !$invoiced && $o['expired'], 'reserved' => $reserved, 'invoiced' => $invoiced, 'shipped' => $shipped, 'reconciled' => (int) $o['reconciled'],
            'pending' => $o['stage'] === 'confirmado' ? $pending : 0, 'warehouse' => $o['warehouse_order_id'] ? (int) $o['warehouse_order_id'] : null,
            'editable' => $o['stage'] === 'borrador' || ($o['stage'] === 'confirmado' && !$o['w_started'] && $o['w_status'] !== 'listo'),
        ];
    }

    public static function get(PDO $db, int $id, array $user): array
    {
        $s = $db->prepare(self::SELECT . ' WHERE o.id = ?');
        $s->execute([$id]);
        $o = $s->fetch(PDO::FETCH_ASSOC);
        if (!$o || !self::canSee($o, $user)) throw new OrderError('Ese pedido no existe.', 404);
        $out = self::present($o);
        $out['manage'] = self::manages($user, $o);
        $out['editable'] = $out['editable'] && $out['manage'] && self::can($user, 'edit');
        $out['lines'] = array_map(fn($l) => ['sku' => $l['sku'], 'name' => $l['name'], 'qty' => (int) $l['qty'], 'price' => (int) round((float) $l['price'])], self::orderLines($db, $id));
        $billed = self::units($db, $id, ['facturado', 'conciliado']);
        $sent = self::shipped($db, $id);
        $reserved = self::units($db, $id, ['reservado']);
        $out['delivery_lines'] = [];
        foreach (array_keys($billed + $reserved) as $sku) {
            $out['delivery_lines'][] = ['sku' => (string) $sku, 'invoiced' => $billed[$sku] ?? 0, 'shipped' => $sent[$sku] ?? 0, 'reserved' => $reserved[$sku] ?? 0];
        }
        $h = $db->prepare('SELECT action, note, user_name, created_at FROM order_history WHERE order_id = ? ORDER BY id');
        $h->execute([$id]);
        $out['history'] = $h->fetchAll(PDO::FETCH_ASSOC);
        return $out;
    }

    public static function all(PDO $db, array $user, int $customerId = 0): array
    {
        $where = "((o.stage <> 'borrador' AND ? = 1) OR o.seller_user_id = ? OR ? = 1)";
        $args = [!empty($user['see']) ? 1 : 0, $user['id'], self::isAdmin($user) ? 1 : 0];
        if ($customerId) {
            $where .= ' AND o.customer_id = ?';
            $args[] = $customerId;
        }
        $s = $db->prepare(self::SELECT . " WHERE $where ORDER BY o.id DESC LIMIT 200");
        $s->execute($args);
        return array_map(fn($o) => self::present($o) + ['manage' => self::manages($user, $o)], $s->fetchAll(PDO::FETCH_ASSOC));
    }
}
