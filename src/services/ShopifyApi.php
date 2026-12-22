<?php
/**
 * Lo mínimo de la API de Shopify (GraphQL Admin) para ShopifySync: ubicación, variantes, existencias y precios.
 * Variables de Railway: SHOPIFY_SHOP + (SHOPIFY_CLIENT_ID y SHOPIFY_CLIENT_SECRET, o SHOPIFY_ACCESS_TOKEN). El token no se guarda en disco.
 */
class ShopifyApi
{
    public const VERSION = '2026-04';

    /** @var callable fn(string $query, array $variables): array — inyectable para pruebas */
    private $gql;
    private ?string $token = null;

    public function __construct(?callable $gql = null)
    {
        $this->gql = $gql ?? [$this, 'request'];
    }

    public static function shop(): string
    {
        $s = preg_replace(['#^https?://#', '/\.myshopify\.com.*$/'], '', strtolower(trim(env('SHOPIFY_SHOP', ''))));
        return preg_match('/^[a-z0-9][a-z0-9-]*$/D', $s) ? $s : '';
    }

    public static function configured(): bool
    {
        return self::shop() !== '' && (env('SHOPIFY_ACCESS_TOKEN', '') !== '' || (env('SHOPIFY_CLIENT_ID', '') !== '' && env('SHOPIFY_CLIENT_SECRET', '') !== ''));
    }

    public function locationId(): string
    {
        $want = env('SHOPIFY_LOCATION_ID', '');
        if ($want !== '') return str_starts_with($want, 'gid://') ? $want : 'gid://shopify/Location/' . preg_replace('/\D/', '', $want);
        $nodes = ($this->gql)('{ locations(first: 10) { nodes { id isActive } } }', [])['locations']['nodes'] ?? [];
        $active = array_values(array_filter($nodes, fn($n) => $n['isActive']));
        if (count($active) !== 1) throw new RuntimeException('La tienda tiene ' . count($active) . ' ubicaciones activas. Define SHOPIFY_LOCATION_ID en Railway.');
        return $active[0]['id'];
    }

    /** @return array<int, array{id:string, sku:string, price:string, policy:string, product:string, title:string, item:string, tracked:bool, stock:?int}> */
    public function variants(string $location): array
    {
        $q = 'query($after: String, $loc: ID!) { productVariants(first: 100, after: $after) { pageInfo { hasNextPage endCursor } nodes { id sku price inventoryPolicy
            product { id title } inventoryItem { id tracked inventoryLevel(locationId: $loc) { quantities(names: ["available"]) { quantity } } } } } }';
        $out = [];
        $after = null;
        for ($page = 0; $page < 200; $page++) {
            $d = ($this->gql)($q, ['after' => $after, 'loc' => $location])['productVariants'] ?? null;
            if (!$d) throw new RuntimeException('Shopify no devolvió las variantes.');
            foreach ($d['nodes'] as $n) {
                $qty = $n['inventoryItem']['inventoryLevel']['quantities'][0]['quantity'] ?? null;
                $out[] = ['id' => $n['id'], 'sku' => trim((string) ($n['sku'] ?? '')), 'price' => (string) $n['price'], 'policy' => (string) ($n['inventoryPolicy'] ?? 'DENY'),
                    'product' => $n['product']['id'], 'title' => $n['product']['title'], 'item' => $n['inventoryItem']['id'],
                    'tracked' => (bool) $n['inventoryItem']['tracked'], 'stock' => $qty === null ? null : (int) $qty];
            }
            if (empty($d['pageInfo']['hasNextPage'])) return $out;
            $after = $d['pageInfo']['endCursor'];
        }
        throw new RuntimeException('Shopify devolvió demasiadas páginas de variantes.');
    }

    /**
     * Existencias con comprobación: Shopify rechaza el lote entero si alguna ya no vale $from (p. ej. hubo una venta).
     * @param array $list [{item, from, to}]
     * @return string[] errores de Shopify ([] = aceptado)
     */
    public function setStock(string $location, array $list, string $ref, string $key): array
    {
        $quantities = array_map(fn($c) => ['inventoryItemId' => $c['item'], 'locationId' => $location, 'quantity' => (int) $c['to'], 'changeFromQuantity' => (int) $c['from']], $list);
        $d = ($this->gql)('mutation($input: InventorySetQuantitiesInput!, $k: String!) { inventorySetQuantities(input: $input) @idempotent(key: $k) { userErrors { field message } } }',
            ['input' => ['name' => 'available', 'reason' => 'correction', 'referenceDocumentUri' => $ref, 'quantities' => $quantities], 'k' => $key]);
        return $this->errors($d, 'inventorySetQuantities');
    }

    /** @param array $list [{variant, to}] de un mismo producto. @return string[] */
    public function setPrices(string $product, array $list): array
    {
        $d = ($this->gql)('mutation($p: ID!, $v: [ProductVariantsBulkInput!]!) { productVariantsBulkUpdate(productId: $p, variants: $v) { userErrors { field message } } }',
            ['p' => $product, 'v' => array_map(fn($c) => ['id' => $c['variant'], 'price' => (string) $c['to']], $list)]);
        return $this->errors($d, 'productVariantsBulkUpdate');
    }

    private function errors(array $data, string $field): array
    {
        if (!isset($data[$field]['userErrors'])) throw new RuntimeException('Shopify no confirmó el cambio.');
        return array_map(fn($e) => (string) ($e['message'] ?? 'error'), $data[$field]['userErrors']);
    }

    // ---------- Red ----------

    private function post(string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $body]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, json_decode((string) $raw, true)];
    }

    private function token(): string
    {
        if (env('SHOPIFY_ACCESS_TOKEN', '') !== '') return env('SHOPIFY_ACCESS_TOKEN');
        if ($this->token !== null) return $this->token;
        [$code, $j] = $this->post('https://' . self::shop() . '.myshopify.com/admin/oauth/access_token', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'client_credentials', 'client_id' => env('SHOPIFY_CLIENT_ID'), 'client_secret' => env('SHOPIFY_CLIENT_SECRET')]));
        if ($code !== 200 || empty($j['access_token'])) throw new RuntimeException('Shopify no aceptó las credenciales (HTTP ' . $code . '). Revisa las variables SHOPIFY_* en Railway.');
        return $this->token = $j['access_token'];
    }

    private function request(string $query, array $variables): array
    {
        if (!self::configured()) throw new RuntimeException('Faltan las credenciales de Shopify en Railway.');
        $headers = ['Content-Type: application/json', 'X-Shopify-Access-Token: ' . $this->token()];
        for ($try = 0; $try < 4; $try++) {
            [$code, $j] = $this->post('https://' . self::shop() . '.myshopify.com/admin/api/' . self::VERSION . '/graphql.json', $headers,
                json_encode(['query' => $query, 'variables' => (object) $variables]));
            if ($code === 429 || ($j['errors'][0]['extensions']['code'] ?? '') === 'THROTTLED') { sleep(2 + $try * 2); continue; }
            if ($code !== 200 || !is_array($j)) throw new RuntimeException('Shopify respondió HTTP ' . $code . '.');
            if (!empty($j['errors'])) throw new RuntimeException('Shopify: ' . mb_substr((string) ($j['errors'][0]['message'] ?? 'error'), 0, 200));
            return $j['data'] ?? [];
        }
        throw new RuntimeException('Shopify limitó las peticiones. Intenta de nuevo en un minuto.');
    }
}
