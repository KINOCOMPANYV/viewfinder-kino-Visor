<?php
/**
 * GET /api/vender: productos para la pantalla /vender. Solo lee MySQL.
 *   q, marca[], cat[], genero, pmin, pmax, stock=con|sin, oprecio|ocodigo=asc|desc, p=página
 *   skus=A,B         → datos actuales de esos códigos (carrito)
 *   modo=inventario  → solo admin: incluye productos sin foto, cantidad de la Hoja master y ubicación; ubic=sin, foto=con|sin,
 *                      extra=códigos (se suman a la búsqueda), solo=códigos (filtra a esos)
 * El público ve «In Stock / Out stock» sin cantidad (decisión del dueño 2026-11-20).
 */
require_once __DIR__ . '/../services/DriveIndex.php';
require_once __DIR__ . '/../services/SearchIndex.php';

$admin = isAdminLoggedIn();
$inv = ($_GET['modo'] ?? '') === 'inventario';
if ($inv) requireAdmin();
session_write_close();
header('Cache-Control: no-store');

$db = getDB();
$cols = 'p.sku, p.name, p.category, p.cover_image_url, p.price_suggested, p.location, p.in_sheet, ' . stockSql('p') . ' AS stock';
$public = "p.archived = 0 AND p.cover_image_url > ''";
$map = function (array $r) use ($admin, $inv): array {
    $cover = (string) $r['cover_image_url'] !== '' ? parseStoredCover($r['cover_image_url'], 400)['url'] : '';
    $stock = $r['stock'] === null ? null : (int) $r['stock'];
    $out = [
        'sku' => $r['sku'],
        'name' => (string) $r['name'] === $r['sku'] ? '' : (string) $r['name'],
        'category' => trim((string) $r['category']),
        'cover' => $cover,
        'price' => max(0, (int) round((float) $r['price_suggested'])),
        'in' => $stock === null ? null : $stock > 0,
    ];
    if ($admin) $out['stock'] = $stock;
    if ($inv) {
        $out['location'] = (string) $r['location'];
        $out['inSheet'] = !empty($r['in_sheet']);
    }
    return $out;
};

if (isset($_GET['skus'])) {
    $codes = array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $_GET['skus'])), 'strlen'))), 0, 200);
    $items = [];
    if ($codes) {
        $st = $db->prepare("SELECT $cols FROM products p WHERE $public AND p.sku IN (" . implode(',', array_fill(0, count($codes), '?')) . ')');
        $st->execute($codes);
        $items = array_map($map, $st->fetchAll(PDO::FETCH_ASSOC));
    }
    jsonResponse(['items' => $items]);
}

$per = 48;
$page = max(1, min(500, (int) ($_GET['p'] ?? 1)));
$q = mb_substr(trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : ''), 0, 80, 'UTF-8');
$f = catalogFiltersFromRequest($_GET);
$f['foto'] = false;
[$parts, $params] = catalogWordsSql(preg_split('/\s+/u', trim(preg_replace('/\.\w{2,4}$/i', '', $q))) ?: []);
[$fSql, $fParams] = catalogFilterSql($db, $f);
$where = $inv ? '1' : $public;
if ($parts) {
    $match = implode(' AND ', $parts);
    if ($inv) { // en inventario también se busca por ubicación; «extra» = códigos cuya ubicación de demostración coincide
        $match = "($match) OR p.location LIKE ?";
        $params[] = '%' . addcslashes($q, '%_\\') . '%';
        $extra = array_slice(array_filter(explode(',', (string) ($_GET['extra'] ?? '')), 'strlen'), 0, 200);
        if ($extra) {
            $match .= ' OR p.sku IN (' . implode(',', array_fill(0, count($extra), '?')) . ')';
            array_push($params, ...$extra);
        }
    }
    $where .= " AND ($match)";
}
$where .= $fSql;
$params = array_merge($params, $fParams);
if ($inv && isset($_GET['solo'])) { // «con ubicación extra»: solo esos códigos
    $solo = array_slice(array_filter(explode(',', (string) $_GET['solo']), 'strlen'), 0, 200) ?: [''];
    $where .= ' AND p.sku IN (' . implode(',', array_fill(0, count($solo), '?')) . ')';
    array_push($params, ...$solo);
}
if (in_array($_GET['genero'] ?? '', ['hombre', 'mujer', 'unisex'], true)) {
    $where .= ' AND p.gender = ?';
    $params[] = $_GET['genero'];
}
if ($inv) {
    if (($_GET['ubic'] ?? '') === 'sin') $where .= " AND p.location = ''";
    if (($_GET['foto'] ?? '') === 'con') $where .= " AND p.cover_image_url > ''";
    if (($_GET['foto'] ?? '') === 'sin') $where .= " AND COALESCE(p.cover_image_url, '') = ''";
}

$order = $f['oprecio'] === 'desc' ? 'p.price_suggested DESC, p.sku'
    : ($f['oprecio'] === 'asc' ? '(COALESCE(p.price_suggested, 0) = 0), p.price_suggested, p.sku'
    : ($f['ocodigo'] === 'desc' ? 'p.sku DESC' : 'p.sku'));
$orderArgs = [];
if ($q !== '') { // el código exacto primero
    $forms = skuExactForms($q) ?: [''];
    $order = 'CASE WHEN ' . skuSearchSql('p.sku') . ' IN (' . implode(',', array_fill(0, count($forms), '?')) . ") THEN 0 ELSE 1 END, $order";
    $orderArgs = $forms;
}

$cnt = $db->prepare("SELECT COUNT(*) FROM products p WHERE $where");
$cnt->execute($params);
$total = (int) $cnt->fetchColumn();
$st = $db->prepare("SELECT $cols FROM products p WHERE $where ORDER BY $order LIMIT $per OFFSET " . (($page - 1) * $per));
$st->execute(array_merge($params, $orderArgs));

$out = ['items' => array_map($map, $st->fetchAll(PDO::FETCH_ASSOC)), 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $per))];
if (!empty($_GET['facets'])) {
    $o = searchFilterOptions($db);
    $out['facets'] = ['brands' => $o['brands'], 'categories' => $o['categories']];
}
jsonResponse($out);
