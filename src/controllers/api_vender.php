<?php
/**
 * GET /api/vender: productos para la pantalla /vender. Solo lee MySQL. Pide sesión (index.php).
 *   q, marca[], cat[], genero, pmin, pmax, stock=con|sin, oprecio|ocodigo=asc|desc, p=página
 *   Sin búsqueda ni una sola categoría, sale agrupado por categoría («grouped»), como KYTE; el orden vale dentro de cada grupo.
 *   skus=A,B         → datos actuales de esos códigos (carrito: precio al día)
 *   modo=inventario  → permiso de inventario: incluye productos sin foto, cantidad de la Hoja master, color y ubicaciones con cantidad
 *                      (fase 2, inventory_locations). Busca también por cualquier ubicación. Filtros: ubic=sin|extra,
 *                      foto=con|sin, color=texto, conteo=sin (nunca contado), dif=1 (reparto ≠ Master o «por distribuir»)
 */
require_once __DIR__ . '/../services/DriveIndex.php';
require_once __DIR__ . '/../services/SearchIndex.php';
require_once __DIR__ . '/../services/InventoryLocations.php';

$inv = ($_GET['modo'] ?? '') === 'inventario';
if ($inv) requirePerm('inventory');
session_write_close();
header('Cache-Control: no-store');

$db = getDB();
$cols = 'p.sku, p.name, p.category, p.color, p.cover_image_url, p.price_suggested, p.location, p.in_sheet, ' . stockSql('p') . ' AS stock';
$public = "p.archived = 0 AND p.cover_image_url > ''";
$map = function (array $r) use ($inv): array {
    $cover = (string) $r['cover_image_url'] !== '' ? parseStoredCover($r['cover_image_url'], 400)['url'] : '';
    $stock = $r['stock'] === null ? null : (int) $r['stock'];
    $out = [
        'sku' => $r['sku'],
        'name' => (string) $r['name'] === $r['sku'] ? '' : (string) $r['name'],
        'category' => trim((string) $r['category']),
        'cover' => $cover,
        'price' => max(0, (int) round((float) $r['price_suggested'])),
        'in' => $stock === null ? null : $stock > 0,
        'stock' => $stock,
    ];
    if ($inv) {
        $out['location'] = (string) $r['location'];
        $out['inSheet'] = !empty($r['in_sheet']);
        $out['color'] = (string) $r['color'];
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
    if ($inv) { // en inventario también se busca por cualquier ubicación (principal o extra); EXISTS = el código sale una sola vez
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $match = "($match) OR p.location LIKE ? OR EXISTS (SELECT 1 FROM inventory_locations il WHERE il.sku = p.sku AND il.location LIKE ?)";
        array_push($params, $like, $like);
    }
    $where .= " AND ($match)";
}
$where .= $fSql;
$params = array_merge($params, $fParams);
if (in_array($_GET['genero'] ?? '', ['hombre', 'mujer', 'unisex'], true)) {
    $where .= ' AND p.gender = ?';
    $params[] = $_GET['genero'];
}
if ($inv) {
    if (($_GET['ubic'] ?? '') === 'sin') $where .= " AND p.location = '' AND NOT EXISTS (SELECT 1 FROM inventory_locations il WHERE il.sku = p.sku)";
    if (($_GET['ubic'] ?? '') === 'extra') $where .= " AND EXISTS (SELECT 1 FROM inventory_locations il WHERE il.sku = p.sku AND il.loc_key <> UPPER(p.location))";
    if (is_string($_GET['color'] ?? null) && trim($_GET['color']) !== '') {
        $where .= ' AND p.color LIKE ?';
        $params[] = '%' . addcslashes(mb_substr(trim($_GET['color']), 0, 50), '%_\\') . '%';
    }
    if (($_GET['conteo'] ?? '') === 'sin') $where .= " AND NOT EXISTS (SELECT 1 FROM inventory_locations il WHERE il.sku = p.sku AND il.counted_at IS NOT NULL)";
    if (($_GET['dif'] ?? '') === '1') { // hay reparto verificado y no cuadra con la Hoja master
        $where .= " AND EXISTS (SELECT 1 FROM inventory_locations il WHERE il.sku = p.sku AND il.qty IS NOT NULL)
            AND COALESCE(" . stockSql('p') . ", -1) <> (SELECT COALESCE(SUM(il.qty), 0) FROM inventory_locations il WHERE il.sku = p.sku)";
    }
    if (($_GET['foto'] ?? '') === 'con') $where .= " AND p.cover_image_url > ''";
    if (($_GET['foto'] ?? '') === 'sin') $where .= " AND COALESCE(p.cover_image_url, '') = ''";
}

$order = $f['oprecio'] === 'desc' ? 'p.price_suggested DESC, p.sku'
    : ($f['oprecio'] === 'asc' ? '(COALESCE(p.price_suggested, 0) = 0), p.price_suggested, p.sku'
    : ($f['ocodigo'] === 'desc' ? 'p.sku DESC' : 'p.sku'));
$orderArgs = [];
$grouped = $q === '' && count($f['cat']) !== 1;
// Primero POEDAGAR, JOEFOX y CURREN (brandFirstSql); si se elige un orden de precio o código y no hay grupos, manda ese orden
if ($grouped) $order = "COALESCE(p.category, '') = '', " . brandFirstSql('p') . ", p.category, $order"; // «Sin categoría» al final
elseif ($f['oprecio'] === '' && $f['ocodigo'] === '') $order = brandFirstSql('p') . ", $order";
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

$items = array_map($map, $st->fetchAll(PDO::FETCH_ASSOC));
if ($inv && $items) { // ubicaciones con cantidad (fase 2): principal primero
    $locs = InventoryLocations::forSkus($db, array_column($items, 'sku'));
    foreach ($items as &$it) {
        $it['locs'] = $locs[$it['sku']]['locs'] ?? [];
        $it['porDistribuir'] = InventoryLocations::undistributed($it['stock'], array_column($it['locs'], 'qty'));
    }
    unset($it);
}
$out = ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $per)), 'grouped' => $grouped];
if (!empty($_GET['facets'])) {
    $o = searchFilterOptions($db);
    $out['facets'] = ['brands' => $o['brands'], 'categories' => $o['categories']];
}
jsonResponse($out);
