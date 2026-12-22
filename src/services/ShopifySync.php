<?php
/**
 * KINO (datos SYS) → Shopify Poedagar. En v2 es SOLO LECTURA (fase 3): el envío lo hace main, Admin → Shopify.
 * Reglas confirmadas: SKU = código · precio = SYS × 2,8 sin IVA · existencias = SYS (0 o negativo → 0, no se despublica)
 * · códigos fuera de SYS y variantes sin SKU no se tocan, solo se listan.
 * Credenciales (variables de Railway): SHOPIFY_SHOP + (SHOPIFY_CLIENT_ID + SHOPIFY_CLIENT_SECRET | SHOPIFY_ACCESS_TOKEN).
 */
require_once __DIR__ . '/InventoryImport.php';

class ShopifySync
{
    public const API_VERSION = '2026-04';

    private PDO $db;
    /** @var callable fn(string $query, array $variables): array — inyectable para pruebas */
    private $gql;

    public function __construct(PDO $db, ?callable $gql = null)
    {
        $this->db = $db;
        $this->gql = $gql ?? [$this, 'request'];
    }

    public static function multiplier(): float
    {
        $m = (float) str_replace(',', '.', env('SHOPIFY_PRICE_MULTIPLIER', '2.8'));
        return $m > 0 ? $m : 2.8;
    }

    public static function shop(): string
    {
        $s = strtolower(trim(env('SHOPIFY_SHOP', '')));
        $s = preg_replace('#^https?://#', '', $s);
        $s = preg_replace('/\.myshopify\.com.*$/', '', $s);
        return preg_match('/^[a-z0-9][a-z0-9-]*$/', $s) ? $s : '';
    }

    public static function configured(): bool
    {
        return self::shop() !== '' && (env('SHOPIFY_ACCESS_TOKEN', '') !== '' || (env('SHOPIFY_CLIENT_ID', '') !== '' && env('SHOPIFY_CLIENT_SECRET', '') !== ''));
    }

    public function ready(): bool
    {
        try { $this->db->query('SELECT id FROM shopify_pushes LIMIT 0'); return true; }
        catch (PDOException $e) { return false; }
    }

    // ---------- Plan (puro, sin red) ----------

    /**
     * @param array $variants [{id, sku, price, productId, productTitle, inventoryItemId, tracked, stock}] de Shopify
     * @param array $products filas de products: sku, sys_stock, sys_price, sys_at
     */
    public static function buildPlan(array $variants, array $products, float $multiplier): array
    {
        $plan = ['stock' => [], 'price' => [], 'same' => 0, 'sin_sys' => [], 'sin_sku' => [], 'no_rastreado' => [], 'ambiguos' => [], 'multiplicador' => $multiplier];
        $withSku = [];
        foreach ($variants as $v) {
            if (trim((string) $v['sku']) === '') { $plan['sin_sku'][] = ['titulo' => $v['productTitle'], 'variante' => $v['id']]; continue; }
            $withSku[] = ['code' => (string) $v['sku'], 'v' => $v];
        }
        $matches = InventoryImport::matchItems($withSku, $products);
        foreach ($matches['missing'] as $m) $plan['sin_sys'][] = ['sku' => $m['code'], 'titulo' => $m['v']['productTitle'], 'nota' => 'No existe en KINO'];
        foreach ($matches['ambiguous'] as $m) $plan['ambiguos'][] = ['sku' => $m['code'], 'titulo' => $m['v']['productTitle']];
        foreach ($matches['assigned'] as $i => $rows) {
            $p = $products[$i];
            foreach ($rows as $row) {
                $v = $row['v'];
                if ($p['sys_at'] === null || $p['sys_stock'] === null) { $plan['sin_sys'][] = ['sku' => $v['sku'], 'titulo' => $v['productTitle'], 'nota' => 'Sin dato SYS']; continue; }
                $changed = false;
                $newStock = max(0, (int) $p['sys_stock']);
                if (!$v['tracked'] || $v['stock'] === null) {
                    $plan['no_rastreado'][] = ['sku' => $v['sku'], 'titulo' => $v['productTitle']];
                } elseif ($v['stock'] !== $newStock) {
                    $plan['stock'][] = ['sku' => $v['sku'], 'titulo' => $v['productTitle'], 'item' => $v['inventoryItemId'], 'antes' => $v['stock'], 'despues' => $newStock];
                    $changed = true;
                }
                if ($p['sys_price'] !== null && (float) $p['sys_price'] > 0) {
                    $newPrice = number_format(round((float) $p['sys_price'] * $multiplier, 2), 2, '.', '');
                    if (abs((float) $v['price'] - (float) $newPrice) >= 0.005) {
                        $plan['price'][] = ['sku' => $v['sku'], 'titulo' => $v['productTitle'], 'variante' => $v['id'], 'producto' => $v['productId'], 'antes' => number_format((float) $v['price'], 2, '.', ''), 'despues' => $newPrice, 'sys' => (float) $p['sys_price']];
                        $changed = true;
                    }
                }
                if (!$changed) $plan['same']++;
            }
        }
        return $plan;
    }

    // ---------- Vista previa y envío ----------

    public function latestImport(): ?array
    {
        return $this->db->query("SELECT id, filename, created_at FROM inventory_imports WHERE status IN ('applied','partial') ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Lee Shopify y KINO, guarda la vista previa y NO escribe nada en Shopify. */
    public function preview(array $user): int
    {
        $import = $this->latestImport();
        if (!$import) throw new RuntimeException('Todavía no hay una carga SYS aplicada en KINO.');
        $variants = $this->fetchVariants();
        $products = $this->db->query('SELECT sku, sys_stock, sys_price, sys_at FROM products')->fetchAll(PDO::FETCH_ASSOC);
        $plan = self::buildPlan($variants, $products, self::multiplier());
        $plan['variantes_shopify'] = count($variants);
        $plan['carga'] = ['id' => (int) $import['id'], 'archivo' => $import['filename'], 'fecha' => $import['created_at']];
        $st = $this->db->prepare('INSERT INTO shopify_pushes (import_id, status, user_name, stock_changes, price_changes, plan_json, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $st->execute([(int) $import['id'], 'preview', self::who($user), count($plan['stock']), count($plan['price']),
            json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s')]);
        return (int) $this->db->lastInsertId();
    }

    public function load(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM shopify_pushes WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $r['plan'] = json_decode($r['plan_json'], true) ?: [];
        $r['result'] = $r['result_json'] ? json_decode($r['result_json'], true) : null;
        return $r;
    }

    public function history(int $limit = 10): array
    {
        return $this->db->query('SELECT id, import_id, status, user_name, stock_changes, price_changes, created_at, sent_at FROM shopify_pushes ORDER BY id DESC LIMIT ' . max(1, min(50, $limit)))->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---------- Shopify ----------

    private function fetchVariants(): array
    {
        $loc = $this->locationId();
        $out = [];
        $after = null;
        $q = 'query($after: String, $loc: ID!) { productVariants(first: 100, after: $after) { pageInfo { hasNextPage endCursor } nodes { id sku price
            product { id title } inventoryItem { id tracked inventoryLevel(locationId: $loc) { quantities(names: ["available"]) { quantity } } } } } }';
        for ($page = 0; $page < 200; $page++) {
            $d = ($this->gql)($q, ['after' => $after, 'loc' => $loc])['productVariants'];
            foreach ($d['nodes'] as $n) {
                $qty = $n['inventoryItem']['inventoryLevel']['quantities'][0]['quantity'] ?? null;
                $out[] = ['id' => $n['id'], 'sku' => (string) ($n['sku'] ?? ''), 'price' => $n['price'], 'productId' => $n['product']['id'], 'productTitle' => $n['product']['title'],
                    'inventoryItemId' => $n['inventoryItem']['id'], 'tracked' => (bool) $n['inventoryItem']['tracked'], 'stock' => $qty === null ? null : (int) $qty];
            }
            if (empty($d['pageInfo']['hasNextPage'])) return $out;
            $after = $d['pageInfo']['endCursor'];
        }
        throw new RuntimeException('Shopify devolvió demasiadas páginas de variantes.');
    }

    private function locationId(): string
    {
        $want = env('SHOPIFY_LOCATION_ID', '');
        if ($want !== '') return str_starts_with($want, 'gid://') ? $want : 'gid://shopify/Location/' . preg_replace('/\D/', '', $want);
        $nodes = ($this->gql)('{ locations(first: 10) { nodes { id name isActive } } }', [])['locations']['nodes'];
        $active = array_values(array_filter($nodes, fn($n) => $n['isActive']));
        if (count($active) !== 1) throw new RuntimeException('La tienda tiene ' . count($active) . ' ubicaciones activas. Define SHOPIFY_LOCATION_ID en Railway.');
        return $active[0]['id'];
    }

    private function token(): string
    {
        if (env('SHOPIFY_ACCESS_TOKEN', '') !== '') return env('SHOPIFY_ACCESS_TOKEN');
        $cache = BASE_DIR . '/storage/shopify_token.json';
        $c = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
        if (!empty($c['token']) && ($c['exp'] ?? 0) > time() + 300 && ($c['shop'] ?? '') === self::shop()) return $c['token'];
        $ch = curl_init('https://' . self::shop() . '.myshopify.com/admin/oauth/access_token');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'client_credentials', 'client_id' => env('SHOPIFY_CLIENT_ID'), 'client_secret' => env('SHOPIFY_CLIENT_SECRET')])]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = json_decode((string) $raw, true);
        if ($code !== 200 || empty($j['access_token'])) throw new RuntimeException('Shopify no aceptó las credenciales (HTTP ' . $code . '). Revisa SHOPIFY_SHOP, SHOPIFY_CLIENT_ID y SHOPIFY_CLIENT_SECRET.');
        @file_put_contents($cache, json_encode(['token' => $j['access_token'], 'exp' => time() + (int) ($j['expires_in'] ?? 3600), 'shop' => self::shop()]), LOCK_EX);
        @chmod($cache, 0600);
        return $j['access_token'];
    }

    private function request(string $query, array $variables): array
    {
        // v2 es de solo lectura sobre Shopify: el único que escribe es main.
        if (str_starts_with(ltrim($query), 'mutation')) throw new RuntimeException('v2 no escribe en Shopify.');
        if (!self::configured()) throw new RuntimeException('Faltan las credenciales de Shopify en Railway.');
        $headers = ['Content-Type: application/json', 'X-Shopify-Access-Token: ' . $this->token()];
        for ($try = 0; $try < 4; $try++) {
            $ch = curl_init('https://' . self::shop() . '.myshopify.com/admin/api/' . self::API_VERSION . '/graphql.json');
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_POSTFIELDS => json_encode(['query' => $query, 'variables' => (object) $variables])]);
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $j = json_decode((string) $raw, true);
            $throttled = $code === 429 || (($j['errors'][0]['extensions']['code'] ?? '') === 'THROTTLED');
            if ($throttled) { sleep(2 + $try * 2); continue; }
            if ($code !== 200 || !is_array($j)) throw new RuntimeException('Shopify respondió HTTP ' . $code . '.');
            if (!empty($j['errors'])) throw new RuntimeException('Shopify: ' . mb_substr((string) ($j['errors'][0]['message'] ?? 'error'), 0, 200));
            return $j['data'] ?? [];
        }
        throw new RuntimeException('Shopify limitó las peticiones. Intenta de nuevo en un minuto.');
    }

    private static function who(array $user): string
    {
        return mb_substr(($user['name'] ?? '') ?: ($user['username'] ?? 'Administrador'), 0, 120);
    }
}
