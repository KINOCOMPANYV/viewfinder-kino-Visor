<?php
/**
 * Hoja master → Shopify Poedagar (Admin → Shopify). Plan docs/PLAN_UNIFICACION_KINO.md, fase 2; reglas en docs/SHOPIFY.md.
 * Orden: vista previa (solo lee) → confirmar → releer la Hoja master → enviar por lotes → releer Shopify.
 * Las existencias llegan a la Hoja master por las cargas SYS/KYTE (InventoryLoad); aquí solo se leen. No escribe en la hoja ni en products.
 * Estado de cada cambio (st): '' sin enviar · omitido (algo cambió; ver motivo) · pendiente (en cola, sin procesar) · enviando (sin respuesta)
 * · ok (Shopify lo aceptó) · rechazado · revertido. «movido» = se vio otro valor después de enviarlo: ya no se revierte.
 */
require_once __DIR__ . '/InventoryLoad.php';
require_once __DIR__ . '/ShopifyApi.php';

class ShopifySync
{
    private const PREVIEW_TTL = 3600;
    private const CHUNK = 100;

    public static function multiplier(): float
    {
        $m = (float) str_replace(',', '.', env('SHOPIFY_PRICE_MULTIPLIER', '2.8'));
        return $m > 0 ? $m : 2.8;
    }

    /** Unidades por variante que no se publican (decisión del dueño). La Hoja master no se modifica. */
    public static function reserve(): int
    {
        $r = env('SHOPIFY_STOCK_RESERVE', '3');
        return ctype_digit((string) $r) ? (int) $r : 3;
    }

    /** Enviar y revertir solo con SHOPIFY_ENVIO=1: así una copia de pruebas con credenciales reales no publica nada. */
    public static function writeEnabled(): bool
    {
        return env('SHOPIFY_ENVIO', '0') === '1';
    }

    // ---------- Plan (puro, sin red) ----------

    /** PRICE de la Hoja master; vacío, 0, fórmula o texto raro = null (no se toca el precio). */
    public static function masterPrice($raw): ?float
    {
        $s = str_replace(['$', ' ', "\u{00A0}"], '', trim((string) $raw));
        if (!preg_match('/^(\d+|\d{1,3}([.,]\d{3})+)([.,]\d{1,2})?$/D', $s)) return null;
        $n = MasterSheet::parseNumber($s);
        return $n > 0 ? (float) $n : null;
    }

    /** Valor a publicar para una fila de la Hoja master; null = no se publica (nunca 0 por falta de dato). */
    private static function target(string $kind, array $row, float $multiplier, int $reserve)
    {
        if ($kind === 'stock') return $row['stock'] === null ? null : max(0, $row['stock'] - $reserve);
        $p = self::masterPrice($row['price'] ?? null);
        return $p === null ? null : number_format(round($p * $multiplier, 2), 2, '.', '');
    }

    private static function same(string $kind, $a, $b): bool
    {
        return $kind === 'stock' ? (int) $a === (int) $b : abs((float) $a - (float) $b) < 0.005;
    }

    /**
     * @param array $variants ShopifyApi::variants()
     * @param array $sheet    InventoryLoad::sheetMap()
     * @param array $blocked  [clave exacta => motivo] de cargas de inventario sin confirmar
     * @param string[] $only  piloto: solo estos códigos ([] = todos)
     */
    public static function buildPlan(array $variants, array $sheet, float $multiplier, int $reserve, array $blocked = [], array $only = []): array
    {
        $plan = ['changes' => [], 'same' => 0, 'variantes' => count($variants), 'codigos' => count($sheet), 'multiplicador' => $multiplier, 'reserva' => $reserve,
            'pendientes' => [], 'sin_hoja' => [], 'sin_sku' => [], 'ambiguos' => [], 'no_rastreado' => [], 'vende_sin_stock' => []];
        $only = array_flip(array_map([InventoryImport::class, 'exactKey'], $only));
        $items = [];
        $wanted = fn(array $v) => !$only || isset($only[InventoryImport::exactKey($v['sku'])]);
        foreach ($variants as $v) { // se cruza el catálogo completo: el piloto se filtra después de ver las ambigüedades
            if ($v['sku'] === '') { if (!$only) $plan['sin_sku'][] = ['sku' => '', 'titulo' => $v['title']]; continue; }
            $items[] = ['code' => $v['sku'], 'v' => $v];
        }
        $targets = [];
        foreach ($sheet as $sku => $s) $targets[] = ['sku' => (string) $sku] + $s;
        $m = InventoryImport::matchItems($items, $targets);
        $note = fn(array $v, string $why = '') => ['sku' => $v['sku'], 'titulo' => $v['title'], 'nota' => $why];
        foreach ($m['missing'] as $x) if ($wanted($x['v'])) $plan['sin_hoja'][] = $note($x['v']);
        foreach ($m['ambiguous'] as $x) if ($wanted($x['v'])) $plan['ambiguos'][] = $note($x['v'], 'Se parece a varios códigos de la Hoja master');
        foreach ($m['assigned'] as $i => $list) {
            $row = $targets[$i];
            foreach ($list as $x) {
                $v = $x['v'];
                if (!$wanted($v)) continue;
                if (count($list) > 1) { $plan['ambiguos'][] = $note($v, 'Varias variantes de Shopify con este código'); continue; }
                if ($row['count'] > 1) { $plan['ambiguos'][] = $note($v, 'Código repetido en la Hoja master'); continue; }
                if ($why = $blocked[InventoryImport::exactKey($row['sku'])] ?? '') { $plan['pendientes'][] = $note($v, $why); continue; }
                if ($v['policy'] === 'CONTINUE') $plan['vende_sin_stock'][] = $note($v);
                $base = ['sku' => $v['sku'], 'hoja' => $row['sku'], 'titulo' => $v['title'], 'variant' => $v['id'], 'product' => $v['product'], 'item' => $v['item'], 'st' => ''];
                $changed = $pending = false;
                $stock = self::target('stock', $row, $multiplier, $reserve);
                if ($stock === null) { $plan['pendientes'][] = $note($v, $row['formula'] ? 'STOCK con fórmula' : 'STOCK vacío o ilegible'); $pending = true; }
                elseif (!$v['tracked'] || $v['stock'] === null) { $plan['no_rastreado'][] = $note($v); $pending = true; }
                elseif ($v['stock'] !== $stock) { $plan['changes'][] = $base + ['kind' => 'stock', 'from' => $v['stock'], 'to' => $stock, 'master' => $row['stock']]; $changed = true; }
                $price = self::target('price', $row, $multiplier, $reserve);
                if ($price !== null && !self::same('price', $v['price'], $price)) {
                    $plan['changes'][] = $base + ['kind' => 'price', 'from' => number_format((float) $v['price'], 2, '.', ''), 'to' => $price, 'master' => self::masterPrice($row['price'])];
                    $changed = true;
                }
                if (!$changed && !$pending) $plan['same']++;
            }
        }
        return $plan;
    }

    // ---------- Vista previa, envío, comprobación y reversión ----------

    /** Lee la Hoja master y Shopify y guarda el plan. No cambia nada fuera de shopify_sends. */
    public static function preview(PDO $db, ShopifyApi $api, string $user, array $only = []): int
    {
        return self::locked($db, function () use ($db, $api, $user, $only) {
            $sheet = self::sheet($db);
            $location = $api->locationId();
            $plan = self::buildPlan($api->variants($location), $sheet, self::multiplier(), self::reserve(), self::blocked($db), $only);
            $plan += ['location' => $location, 'shop' => ShopifyApi::shop(), 'piloto' => count($only)];
            $db->prepare("INSERT INTO shopify_sends (status, user_name, plan_json, created_at) VALUES ('preview', ?, ?, ?)")
                ->execute([mb_substr($user, 0, 100), self::json($plan), gmdate('Y-m-d H:i:s')]);
            return (int) $db->lastInsertId();
        });
    }

    /** Envía lo que mostró la vista previa (los precios solo si se pide). Antes relee la Hoja master; después relee Shopify. */
    public static function send(PDO $db, ShopifyApi $api, int $id, string $user, bool $prices): array
    {
        return self::locked($db, function () use ($db, $api, $id, $user, $prices) {
            self::assertCanWrite();
            $row = self::load($db, $id);
            if ($row['status'] !== 'preview') throw new RuntimeException('Esta vista previa ya se usó. Genera una nueva.');
            if ((int) $db->query('SELECT MAX(id) FROM shopify_sends')->fetchColumn() !== $id) throw new RuntimeException('Hay una vista previa más nueva: envía esa.');
            if (strtotime($row['created_at'] . ' UTC') < time() - self::PREVIEW_TTL) throw new RuntimeException('La vista previa tiene más de 1 hora. Genera una nueva.');
            $plan = $row['plan'];
            if ($plan['shop'] !== ShopifyApi::shop()) throw new RuntimeException('La tienda configurada cambió desde la vista previa. Genera una nueva.');

            self::assertLocation($api, $plan);

            $sheet = self::sheet($db);
            $blocked = self::blocked($db);
            $variants = $api->variants($plan['location']); // SKU, producto, inventario y precio de ahora
            $byId = array_column($variants, null, 'id');
            $fresh = [];
            foreach (self::buildPlan($variants, $sheet, $plan['multiplicador'], $plan['reserva'], $blocked)['changes'] as $f) $fresh[$f['variant'] . '|' . $f['kind']] = $f;
            $todo = [];
            $skipped = 0;
            foreach ($plan['changes'] as $i => &$c) {
                if ($c['kind'] === 'price' && !$prices) continue;
                $why = self::stale($c, $sheet, $blocked, $byId[$c['variant']] ?? null, $fresh[$c['variant'] . '|' . $c['kind']] ?? null, $plan);
                if ($why !== '') { $c['st'] = 'omitido'; $c['motivo'] = $why; $skipped++; }
                else { $c['st'] = 'pendiente'; $todo[] = $i; }
            }
            unset($c);
            if (!$todo && !$skipped) throw new RuntimeException('No hay nada que enviar. Genera una nueva vista previa.');
            $plan['precios'] = $prices;
            // Estado y cola se guardan juntos: si el proceso muere, lo no procesado queda como «pendiente».
            $db->prepare("UPDATE shopify_sends SET status = 'sending', sent_by = ?, sent_at = ?, plan_json = ? WHERE id = ?")
                ->execute([mb_substr($user, 0, 100), gmdate('Y-m-d H:i:s'), self::json($plan), $id]);
            $errors = self::push($db, $api, $id, $plan, $todo, false);
            return self::finish($db, $api, $id, $plan, $errors);
        });
    }

    /** Solo lee Shopify y anota cómo quedó cada cambio. Sirve para cerrar un envío interrumpido. */
    public static function verify(PDO $db, ShopifyApi $api, int $id): array
    {
        return self::locked($db, function () use ($db, $api, $id) {
            $row = self::load($db, $id);
            if (in_array($row['status'], ['preview', 'reverted'], true)) throw new RuntimeException('No hay un envío que comprobar.');
            // Un envío ya confirmado no se degrada porque después haya ventas: la comprobación solo anota lo visto.
            return self::finish($db, $api, $id, $row['plan'], [], str_starts_with($row['status'], 'revert'), $row['status'] === 'sent');
        });
    }

    /** Devuelve el valor anterior solo donde Shopify aceptó este envío y todavía conserva el valor enviado. */
    public static function revert(PDO $db, ShopifyApi $api, int $id): array
    {
        return self::locked($db, function () use ($db, $api, $id) {
            self::assertCanWrite();
            $row = self::load($db, $id);
            if (!in_array($row['status'], ['sending', 'sent', 'partial', 'revert_partial'], true)) throw new RuntimeException('Este envío no se puede revertir.');
            $plan = $row['plan'];
            if ($plan['shop'] !== ShopifyApi::shop()) throw new RuntimeException('Ese envío fue a otra tienda.');
            self::assertLocation($api, $plan);
            $later = self::sentAfter($db, $id);
            $current = self::current($api, $plan);
            $todo = [];
            foreach ($plan['changes'] as $i => &$c) {
                if ($c['st'] !== 'ok') continue;
                unset($c['intento'], $c['motivo']);
                if (isset($later[$c['variant'] . '|' . $c['kind']])) $c['motivo'] = 'hay un envío posterior';
                elseif (!empty($c['movido']) || !isset($current[$i]) || !self::same($c['kind'], $current[$i], $c['to'])) { $c['movido'] = true; $c['motivo'] = 'Shopify tuvo movimientos'; }
                else { $c['intento'] = true; $todo[] = $i; }
            }
            unset($c);
            self::save($db, $id, $plan);
            $db->prepare("UPDATE shopify_sends SET status = 'revert_partial', reverted_at = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s'), $id]);
            $errors = self::push($db, $api, $id, $plan, $todo, true);
            return self::finish($db, $api, $id, $plan, $errors, true);
        });
    }

    /** Envía por lotes. Antes de cada lote deja constancia; un fallo de red detiene el resto. @return string[] errores */
    private static function push(PDO $db, ShopifyApi $api, int $id, array &$plan, array $todo, bool $back): array
    {
        $batches = $byProduct = [];
        $stock = array_filter($todo, fn($i) => $plan['changes'][$i]['kind'] === 'stock');
        foreach (array_chunk($stock, self::CHUNK) as $b) $batches[] = ['stock', '', $b];
        foreach ($todo as $i) if ($plan['changes'][$i]['kind'] === 'price') $byProduct[$plan['changes'][$i]['product']][] = $i;
        foreach ($byProduct as $product => $list) foreach (array_chunk($list, self::CHUNK) as $b) $batches[] = ['price', (string) $product, $b];

        $errors = [];
        foreach ($batches as [$kind, $product, $batch]) {
            $list = array_map(function ($i) use ($plan, $back) {
                $c = $plan['changes'][$i];
                return $back ? ['from' => $c['to'], 'to' => $c['from']] + $c : $c;
            }, $batch);
            if (!$back) { foreach ($batch as $i) $plan['changes'][$i]['st'] = 'enviando'; self::save($db, $id, $plan); }
            try {
                $err = $kind === 'stock'
                    ? $api->setStock($plan['location'], $list, "kino://visor/shopify/$id", "kino-$id-" . ($back ? 'r' : 's') . '-' . md5(self::json($list)))
                    : $api->setPrices($product, $list);
            } catch (Throwable $e) {
                $errors[] = 'Envío interrumpido: ' . mb_substr($e->getMessage(), 0, 200);
                break;
            }
            foreach ($err as $m) $errors[] = ($kind === 'stock' ? 'Existencias: ' : 'Precio: ') . $m;
            foreach ($batch as $i) {
                if (!$back) $plan['changes'][$i]['st'] = $err ? 'rechazado' : 'ok';
                elseif (!$err) $plan['changes'][$i]['st'] = 'revertido';
            }
            self::save($db, $id, $plan);
        }
        return $errors;
    }

    /** Relee Shopify, guarda lo visto y decide el estado del envío. */
    private static function finish(PDO $db, ShopifyApi $api, int $id, array $plan, array $errors, bool $back = false, bool $keep = false): array
    {
        try {
            $current = self::current($api, $plan);
        } catch (Throwable $e) {
            $current = null;
            $errors[] = 'No se pudo releer Shopify: usa «Comprobar en Shopify».';
        }
        $n = ['ok' => 0, 'distinto' => 0, 'sin_confirmar' => 0, 'pendiente' => 0, 'rechazado' => 0, 'omitido' => 0, 'revertido' => 0];
        foreach ($plan['changes'] as $i => &$c) {
            if ($current !== null) $c['visto'] = $current[$i] ?? null;
            // Si al revertir se perdió la respuesta pero Shopify ya tiene el valor anterior, quedó revertido.
            if ($back && !empty($c['intento']) && $c['st'] === 'ok' && isset($current[$i]) && self::same($c['kind'], $current[$i], $c['from'])) $c['st'] = 'revertido';
            if ($c['st'] === 'ok' && $current !== null && (!isset($current[$i]) || !self::same($c['kind'], $current[$i], $c['to']))) $c['movido'] = true;
            $expected = $c['st'] === 'revertido' ? $c['from'] : $c['to'];
            if (in_array($c['st'], ['ok', 'revertido'], true) && $current !== null && (!isset($current[$i]) || !self::same($c['kind'], $current[$i], $expected))) $n['distinto']++;
            if (isset($n[$c['st']])) $n[$c['st']]++;
            if ($c['st'] === 'enviando') $n['sin_confirmar']++;
        }
        unset($c);
        $clean = $current !== null && !$errors && !$n['distinto'] && !$n['sin_confirmar'] && !$n['pendiente'] && !$n['rechazado'] && !$n['omitido'];
        $status = $back ? (!$n['ok'] && !$n['sin_confirmar'] && $current !== null && !$errors ? 'reverted' : 'revert_partial') : ($keep || $clean ? 'sent' : 'partial');
        $result = $n + ['errores' => array_slice(array_values(array_unique($errors)), 0, 30), 'releido' => $current !== null];
        self::save($db, $id, $plan);
        $db->prepare('UPDATE shopify_sends SET status = ?, result_json = ? WHERE id = ?')->execute([$status, self::json($result), $id]);
        return ['status' => $status] + $result;
    }

    /** Motivo por el que un cambio de la vista previa ya no se puede enviar; '' = sigue igual. */
    private static function stale(array $c, array $sheet, array $blocked, ?array $v, ?array $now, array $plan): string
    {
        $row = $sheet[$c['hoja']] ?? null;
        $target = $row && $row['count'] === 1 && !isset($blocked[InventoryImport::exactKey($c['hoja'])])
            ? self::target($c['kind'], $row, $plan['multiplicador'], $plan['reserva']) : null;
        if ($target === null || !self::same($c['kind'], $target, $c['to'])) return 'cambió en la Hoja master';
        if (!$v || !self::sameItem($c, $v)) return 'la variante cambió en Shopify (SKU, producto o inventario)';
        if ($c['kind'] === 'price' && !self::same('price', $v['price'], $c['from'])) return 'el precio cambió en Shopify';
        if (!$now || $now['hoja'] !== $c['hoja']) return 'ahora es ambiguo, no tiene control de inventario o ya tiene ese valor';
        return '';
    }

    private static function sameItem(array $c, array $v): bool
    {
        return $v['sku'] === $c['sku'] && $v['product'] === $c['product'] && $v['item'] === $c['item'];
    }

    private static function assertLocation(ShopifyApi $api, array $plan): void
    {
        if ($api->locationId() !== $plan['location']) throw new RuntimeException('La ubicación de Shopify cambió desde la vista previa. Genera una nueva.');
    }

    /** [variante|tipo] que un envío posterior escribió o pudo escribir */
    private static function sentAfter(PDO $db, int $id): array
    {
        $st = $db->prepare('SELECT plan_json FROM shopify_sends WHERE id > ? AND sent_at IS NOT NULL');
        $st->execute([$id]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $json) {
            foreach (json_decode($json, true)['changes'] as $c) {
                if (!in_array($c['st'], ['', 'omitido', 'rechazado'], true)) $out[$c['variant'] . '|' . $c['kind']] = true;
            }
        }
        return $out;
    }

    /** [índice del cambio => valor que tiene Shopify ahora]; sin valor si la variante ya no es la misma */
    private static function current(ShopifyApi $api, array $plan): array
    {
        $byId = [];
        foreach ($api->variants($plan['location']) as $v) $byId[$v['id']] = $v;
        $out = [];
        foreach ($plan['changes'] as $i => $c) {
            $v = $byId[$c['variant']] ?? null;
            $value = $v && self::sameItem($c, $v) ? $v[$c['kind']] : null;
            if ($value !== null) $out[$i] = $value;
        }
        return $out;
    }

    public static function load(PDO $db, int $id): array
    {
        $st = $db->prepare('SELECT * FROM shopify_sends WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('No encontré ese envío.');
        $row['plan'] = json_decode($row['plan_json'], true);
        $row['result'] = json_decode((string) $row['result_json'], true);
        return $row;
    }

    public static function history(PDO $db): array
    {
        return $db->query('SELECT id, status, user_name, created_at, sent_at, sent_by, reverted_at FROM shopify_sends ORDER BY id DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function sheet(PDO $db): array
    {
        return InventoryLoad::sheetMap(SheetWriter::read($db, 'FORMULA')['values']);
    }

    /** Códigos con una carga SYS/KYTE sin confirmar: su STOCK en la Hoja master no es de fiar. */
    private static function blocked(PDO $db): array
    {
        $out = [];
        $q = "SELECT r.sku FROM inventory_load_rows r JOIN inventory_loads l ON l.id = r.load_id WHERE r.applied = 3 OR (l.status = 'escribiendo' AND r.status = 'cambio')";
        foreach ($db->query($q) as $r) $out[InventoryImport::exactKey($r['sku'])] = 'Carga de inventario sin confirmar (revísala en Inventario)';
        return $out;
    }

    private static function assertCanWrite(): void
    {
        if (!self::writeEnabled()) throw new RuntimeException('El envío está apagado. Se activa con SHOPIFY_ENVIO=1 en Railway.');
    }

    /** El mismo candado de las cargas y la sincronización: la Hoja master no cambia por el visor mientras tanto. */
    private static function locked(PDO $db, callable $f)
    {
        if ((int) $db->query("SELECT GET_LOCK('vf_sync', 0)")->fetchColumn() !== 1) throw new RuntimeException(SYNC_BUSY_MESSAGE);
        try {
            return $f();
        } finally {
            $db->query("SELECT RELEASE_LOCK('vf_sync')");
        }
    }

    private static function save(PDO $db, int $id, array $plan): void
    {
        $db->prepare('UPDATE shopify_sends SET plan_json = ? WHERE id = ?')->execute([self::json($plan), $id]);
    }

    private static function json($v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
