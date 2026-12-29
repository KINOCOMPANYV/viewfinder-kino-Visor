<?php
// Catálogo V2 adaptado a la Master de main. Solo lectura, sin datos de bodega.
require_once __DIR__ . '/../services/SearchIndex.php';
$db = getDB();
$visible = "p.archived = 0 AND p.is_active = 1 AND p.sku <> '' AND p.cover_image_url > ''
    AND p.cover_image_url NOT LIKE '[VIDEO]%' AND " . stockSql('p') . ' > 0';
if ($uri === '/tienda') {
    $photo = function (string $brand) use ($db, $visible) {
        $s = $db->prepare("SELECT p.sku,p.cover_image_url FROM products p WHERE $visible
            AND (p.brand = ? OR p.category = ?) ORDER BY p.sku LIMIT 1");
        $s->execute([$brand, $brand]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ? ['url' => coverUrlAtSize($r['cover_image_url'], 900), 'alt' => $r['sku']] : null;
    };
    $joefoxPhoto = $photo('JOEFOX');
    $poedagarPhoto = $photo('POEDAGAR');
    $hero = $poedagarPhoto ?? $joefoxPhoto;
    include __DIR__ . '/../../templates/client/tienda.php';
    return;
}
if (isset($_GET['facets'])) {
    $brands = $db->query("SELECT DISTINCT p.brand FROM products p WHERE $visible AND p.brand <> '' ORDER BY p.brand")->fetchAll(PDO::FETCH_COLUMN);
    $rows = $db->query("SELECT p.category, MIN(p.cover_image_url) AS cover FROM products p
        WHERE $visible AND p.category <> '' GROUP BY p.category ORDER BY p.category")->fetchAll(PDO::FETCH_ASSOC);
    $cats = array_map(fn($r) => ['name' => $r['category'], 'cover' => coverUrlAtSize($r['cover'], 200)], $rows);
    jsonResponse(['facets' => compact('brands', 'cats')]);
}
$map = fn($r) => [
    'sku' => $r['sku'], 'name' => $r['name'], 'category' => $r['category'],
    'cover' => coverUrlAtSize($r['cover_image_url'], 400),
    'price' => max(0, (int) round((float) $r['price_suggested'])),
];
$cols = 'p.sku,p.name,p.category,p.cover_image_url,p.price_suggested';
if (isset($_GET['skus'])) {
    $codes = array_slice(array_values(array_filter((array) $_GET['skus'], 'is_string')), 0, 100);
    if (!$codes) jsonResponse(['items' => []]);
    $in = implode(',', array_fill(0, count($codes), '?'));
    $s = $db->prepare("SELECT $cols FROM products p WHERE $visible AND p.sku IN ($in)");
    $s->execute($codes);
    jsonResponse(['items' => array_map($map, $s->fetchAll(PDO::FETCH_ASSOC))]);
}
$q = mb_substr(trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : ''), 0, 80);
$f = catalogFiltersFromRequest(array_intersect_key($_GET, array_flip(['marca','cat','pmin','pmax','oprecio','ocodigo'])));
[$parts, $args] = catalogWordsSql(preg_split('/\s+/u', $q) ?: []);
$brand = $f['marca'][0] ?? '';
$f['marca'] = [];
[$filter, $params] = catalogFilterSql($db, $f);
if ($brand !== '') {
    $filter .= ' AND (p.brand = ? OR p.category = ?)';
    array_push($params, $brand, $brand);
}
$where = $visible . ($parts ? ' AND ' . implode(' AND ', $parts) : '') . $filter;
$args = array_merge($args, $params);
if (in_array($_GET['genero'] ?? '', ['hombre','mujer','unisex'], true)) {
    $where .= ' AND p.gender = ?';
    $args[] = $_GET['genero'];
}
$page = min(500, max(1, (int) ($_GET['p'] ?? 1)));
$s = $db->prepare("SELECT COUNT(*) FROM products p WHERE $where");
$s->execute($args);
$total = (int) $s->fetchColumn();
$order = match ($f['oprecio']) {
    'asc' => 'p.price_suggested ASC,p.sku',
    'desc' => 'p.price_suggested DESC,p.sku',
    default => $f['ocodigo'] === 'desc' ? 'p.sku DESC' : 'p.category,p.sku',
};
if ($q !== '') {
    $order = "CASE WHEN p.sku = ? THEN 0 ELSE 1 END, $order";
    $args[] = $q;
}
$s = $db->prepare("SELECT $cols FROM products p WHERE $where ORDER BY $order LIMIT 24 OFFSET " . (($page-1)*24));
$s->execute($args);
jsonResponse(['items' => array_map($map, $s->fetchAll(PDO::FETCH_ASSOC)), 'total' => $total, 'pages' => (int) ceil($total / 24)]);
