<?php
/**
 * Prepara los cambios para la Hoja master a partir de SYS, KYTE y Drive. SOLO LEE: nunca escribe en la hoja ni en la BD.
 *
 *   php scripts/preparar_hoja.php --subidas --hoja-en-vivo --db     (RECOMENDADO, en el servidor: usa lo que se subió a KINO)
 *   php scripts/preparar_hoja.php --hoja HOJA.csv|.xlsx --sys SYS.xlsx [--kyte KYTE.xlsx] [--drive LISTA.txt | --db]
 *   --subidas        SYS y KYTE = las últimas cargas hechas en Admin (Inventario: la última carga SYS aplicada, inventory_loads; en v2,
 *                    inventory_imports; Precios: storage/precios/ultimo.json), no archivos sueltos. Corre donde está la BD.
 *                                 [--salida carpeta] [--limite-filas N] [--fecha AAAA-MM-DD]
 *   --hoja-en-vivo   en vez de --hoja, descarga la Hoja master (MasterSheet::fetchCsv, necesita GOOGLE_SHEET_ID)
 *   --drive FILE     un archivo de Drive por línea ("nombre.jpg" o "MARCA/CARPETA/nombre.jpg"); las rutas con DESACTIVADOS se ignoran
 *   --db             lee la lista de archivos de drive_index (solo SELECT)
 *   --limite-filas   filas totales de la hoja (para avisar si las nuevas no caben)
 *
 * Reglas: SYS = única fuente de precio (PRICE = SYS, PRICE_SUGGESTED = SYS ×2), stock negativo → 0.
 * KYTE solo aporta filas NUEVAS (PRICE = precio KYTE ÷ 2, PRICE_SUGGESTED = precio KYTE, categoría KYTE).
 * Foto = nombre de archivo igual al código (M:, M, M- cuentan igual). Nunca se borra nada.
 * Salidas (.xlsx): Entrar_a_Hoja_master, Cambios_filas_existentes, Fuera_de_la_hoja, Archivos_por_renombrar.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../src/helpers.php';
require_once __DIR__ . '/../src/services/MasterSheet.php';
require_once __DIR__ . '/../src/services/InventoryImport.php';
require_once __DIR__ . '/../src/services/PriceImport.php';
require_once __DIR__ . '/../src/services/XlsxWriter.php';

/** @return array<string,string|bool> */
function opciones(array $argv): array
{
    $o = [];
    for ($i = 1; $i < count($argv); $i++) {
        if (!str_starts_with($argv[$i], '--')) continue;
        $k = substr($argv[$i], 2);
        $o[$k] = (isset($argv[$i + 1]) && !str_starts_with($argv[$i + 1], '--')) ? $argv[++$i] : true;
    }
    return $o;
}

function salir(string $msg): void { fwrite(STDERR, "ERROR: $msg\n"); exit(1); }

/** Quita extensión de archivo pegada al código (".jpg") y puntos finales, solo para comparar. */
function limpiarCodigo(string $c): string
{
    $c = trim(str_replace("\u{00A0}", ' ', $c));
    $c = preg_replace('/\.(jpe?g|png|webp|mp4|mov|psd)$/i', '', $c);
    return rtrim($c, '.-_ ');
}

/** Filas de un CSV (texto) → arrays de celdas */
function csvAFilas(string $csv): array
{
    $h = fopen('php://temp', 'r+'); fwrite($h, $csv); rewind($h);
    $rows = [];
    while (($r = fgetcsv($h)) !== false) $rows[] = $r;
    fclose($h);
    return $rows;
}

function leerFilas(string $path): array
{
    if (!is_file($path)) salir("no existe el archivo $path");
    return InventoryImport::readFile($path, basename($path));
}

function buscar(string $code, array $exact, array $loose): ?int
{
    $e = InventoryImport::exactKey($code);
    if (isset($exact[$e])) return $exact[$e];
    $l = InventoryImport::looseKey($code);
    return $loose[$l] ?? null;
}

// ---------- Entradas ----------
$o = opciones($argv);
$fecha = is_string($o['fecha'] ?? null) ? $o['fecha'] : date('Y-m-d');
$salida = rtrim(is_string($o['salida'] ?? null) ? $o['salida'] : 'storage/preparar_hoja/' . $fecha, '/');
if (empty($o['sys']) && empty($o['subidas'])) salir('falta --subidas (o --sys ARCHIVO_SYS.xlsx)');
if (empty($o['hoja']) && empty($o['hoja-en-vivo'])) salir('falta --hoja HOJA.csv (o --hoja-en-vivo)');
if (!is_dir($salida) && !mkdir($salida, 0775, true)) salir("no pude crear $salida");

$hojaFilas = !empty($o['hoja-en-vivo']) ? csvAFilas(MasterSheet::fetchCsv()) : leerFilas((string) $o['hoja']);
$cab = array_map(fn($x) => trim((string) $x), $hojaFilas[0] ?? []);
$col = array_flip(array_map('strtoupper', $cab));
if (!isset($col['SKU'])) salir('la Hoja master no tiene columna SKU en la primera fila');

$sheetRows = [];      // fila (1 = encabezado) => [sku, stock, price]
$exact = $loose = [];
$ultima = 1;
foreach ($hojaFilas as $i => $r) {
    if ($i === 0) continue;
    $n = $i + 1;
    if (array_filter($r, fn($x) => trim((string) $x) !== '')) $ultima = $n;
    $sku = trim((string) ($r[$col['SKU']] ?? ''));
    if ($sku === '') continue;
    $st = isset($col['STOCK']) && trim((string) ($r[$col['STOCK']] ?? '')) !== '' ? (int) round(MasterSheet::parseNumber((string) $r[$col['STOCK']])) : null;
    $pr = isset($col['PRICE']) && trim((string) ($r[$col['PRICE']] ?? '')) !== '' ? MasterSheet::parseNumber((string) $r[$col['PRICE']]) : null;
    $sheetRows[$n] = ['sku' => $sku, 'stock' => $st, 'price' => $pr];
    $exact[InventoryImport::exactKey($sku)] ??= $n;
    $loose[InventoryImport::looseKey($sku)] ??= $n;
}

$sysEstado = '';
$kyteEstado = '';
$uploadSys = $uploadKyte = null;
$sys = $kyteItems = $kyteCat = $kyteStock = [];
if (!empty($o['subidas'])) {
    // Lo que se subió a KINO: resultado de la última carga SYS (y KYTE). Nunca archivos del PC.
    $uploadSys = null;
    try {
        $r = getDB()->query("SELECT id, file_name, applied_at, summary FROM inventory_loads WHERE source = 'SYS' AND status IN ('aplicada','incompleta') ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($r) { $uploadSys = $r; $sysEstado = $r['file_name'] . ' · ' . $r['applied_at'] . ' (Admin → Inventario)'; }
    } catch (\Throwable $e) { /* sin esa tabla (v2) */ }
    if (!$uploadSys) {
        try {
            $r = getDB()->query("SELECT filename, created_at, result_json FROM inventory_imports WHERE status IN ('applied','partial') ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($r) { $uploadSys = json_decode($r['result_json'], true); $sysEstado = $r['filename'] . ' · ' . $r['created_at'] . ' (inventory_imports)'; }
        } catch (\Throwable $e) { /* sin esa tabla (main) */ }
    }
    if (!$uploadSys || (empty($uploadSys['paste']) && empty($uploadSys['id']))) salir('no hay una carga SYS aplicada en este servidor (Admin → Inventario). Corre el script donde está la BD de KINO, o usa --sys.');
    $f = BASE_DIR . '/storage/precios/ultimo.json';
    if (is_file($f)) { $uploadKyte = json_decode((string) file_get_contents($f), true); $kyteEstado = ($uploadKyte['meta']['archivo'] ?? '?') . ' · ' . ($uploadKyte['meta']['fecha'] ?? '?') . ' (Admin → Precios, ' . ($uploadKyte['meta']['origen'] ?? '?') . ')'; }
    if (!empty($uploadSys['id'])) { // main: filas confirmadas de la carga y códigos que faltaban en la hoja
        $st = getDB()->prepare("SELECT sku, new_stock, new_price FROM inventory_load_rows WHERE load_id = ? AND applied = 1 AND in_sheet = 1");
        $st->execute([$uploadSys['id']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $sys[] = ['line' => 0, 'code' => $p['sku'], 'desc' => '', 'stock' => (int) $p['new_stock'],
                'price' => $p['new_price'] === null ? null : (float) $p['new_price'], 'ya_en_hoja' => true];
        }
        foreach (json_decode((string) $uploadSys['summary'], true)['crear'] ?? [] as $r) {
            $sys[] = ['line' => 0, 'code' => $r['code'], 'desc' => (string) $r['desc'], 'stock' => (int) $r['stock'], 'price' => $r['price']];
        }
    }
    // v2: valor que quedó en la carga (STOCK_nuevo / PRICE_nuevo)
    foreach ($uploadSys['paste'] ?? [] as $p) {
        if (($p['SKU'] ?? '') === '') continue;
        $sys[] = ['line' => $p['fila_hoja'], 'code' => $p['SKU'], 'desc' => '', 'stock' => (int) ($p['STOCK_nuevo'] ?? 0),
            'price' => $p['PRICE_nuevo'] ?? null, 'ya_en_hoja' => true];
    }
    // Códigos de SYS que no estaban en la hoja cuando se subió (con stock)
    foreach ($uploadSys['report'] ?? [] as $r) {
        if (($r['tipo'] ?? '') !== 'solo_inventario') continue;
        $sys[] = ['line' => 0, 'code' => $r['codigo_inventario'], 'desc' => (string) ($r['descripcion'] ?? ''), 'stock' => (int) ($r['stock_inventario'] ?? 0),
            'price' => $r['precio_inventario'] ?? null];
    }
    if ($uploadKyte && ($uploadKyte['meta']['origen'] ?? '') === 'KYTE') {
        foreach ($uploadKyte['report'] ?? [] as $r) {
            if (($r['tipo'] ?? '') !== 'falta_hoja') continue;
            $kyteItems[] = ['line' => 0, 'code' => $r['codigo_archivo'], 'name' => (string) ($r['nombre'] ?? ''), 'price' => (float) ($r['precio_archivo'] ?? 0),
                'category' => '', 'stock' => null];
        }
    }
} else {
    $sys = InventoryImport::parseItems(leerFilas((string) $o['sys']))['items'];
    $sysEstado = basename((string) $o['sys']) . ' (archivo suelto)';
}
if (!empty($o['kyte']) && empty($o['subidas'])) {
    $kRows = leerFilas((string) $o['kyte']);
    $kyteItems = PriceImport::parseItems($kRows)['items'];
    $kyteEstado = basename((string) $o['kyte']) . ' (archivo suelto)';
    // columna Categoría (y existencias) de KYTE, opcional
    $norm = fn($s) => trim(strtolower(strtr((string) $s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n'])));
    $cCat = $cStock = null;
    foreach (array_slice($kRows, 0, 20, true) as $hi => $h) {
        foreach ($h as $i => $x) {
            $x = $norm($x);
            if ($cCat === null && preg_match('/^categoria/', $x)) $cCat = $i;
            if ($cStock === null && preg_match('/^(estoque|stock|existencia|cantidad)/', $x)) $cStock = $i;
        }
        if ($cCat !== null) break;
    }
    foreach ($kyteItems as &$it) {
        $r = $kRows[$it['line'] - 1] ?? [];
        $it['category'] = $cCat !== null ? trim((string) ($r[$cCat] ?? '')) : '';
        $it['stock'] = $cStock !== null && trim((string) ($r[$cStock] ?? '')) !== '' ? max(0, (int) round(MasterSheet::parseNumber((string) $r[$cStock]))) : null;
    }
    unset($it);
}

// ---------- 1) SYS contra la hoja EN VIVO ----------
$cambios = [['Fila', 'SKU', 'Campo', 'Antes (hoja ahora)', 'Debe quedar (SYS subido)', 'Línea SYS']];
$nuevos = [];     // clave floja => fila a entrar
$fuera = [['Código', 'Fuente', 'Clasificación', 'Motivo']];
$vistos = [];     // claves ya procesadas del archivo SYS (duplicados)
$nSysExist = $nSysCambia = 0;
foreach ($sys as $it) {
    $code = limpiarCodigo($it['code']);
    if ($code === '') continue;
    $stock = max(0, (int) $it['stock']);
    $fila = buscar($code, $exact, $loose);
    if ($fila !== null) {
        $nSysExist++;
        $s = $sheetRows[$fila];
        $cambio = false;
        if ($s['stock'] !== $stock) { $cambios[] = [$fila, $s['sku'], 'STOCK', $s['stock'], $stock, $it['line']]; $cambio = true; }
        // precio SYS 0 o vacío no pisa el de la hoja (DESTAPADOR/LOCION)
        if ($it['price'] !== null && $it['price'] > 0 && ($s['price'] === null || abs($s['price'] - $it['price']) > 0.5)) {
            $cambios[] = [$fila, $s['sku'], 'PRICE', $s['price'], $it['price'], $it['line']]; $cambio = true;
        }
        if ($cambio) $nSysCambia++;
        continue;
    }
    if ($stock <= 0 && !empty($uploadSys)) continue; // la carga solo crea códigos con stock
    $k = InventoryImport::looseKey($code);
    if (isset($vistos[$k])) { $fuera[] = [$code, 'SYS', 'Repetición', 'Mismo código que ' . $vistos[$k] . ' dentro del archivo SYS']; continue; }
    $vistos[$k] = $code;
    $nuevos[$k] = ['code' => $code, 'src' => 'SYS', 'name' => $it['desc'], 'stock' => $stock,
        'price' => $it['price'] !== null && $it['price'] > 0 ? $it['price'] : null, 'sugg' => null, 'cat' => ''];
}

// ---------- 2) KYTE: solo filas nuevas ----------
$nKyteExist = 0;
foreach ($kyteItems as $it) {
    $code = limpiarCodigo($it['code']);
    if ($code === '') continue;
    if (buscar($code, $exact, $loose) !== null) { $nKyteExist++; continue; }
    $k = InventoryImport::looseKey($code);
    if (isset($nuevos[$k])) { // ya viene de SYS: KYTE solo completa categoría y nombre vacío
        if ($nuevos[$k]['cat'] === '') $nuevos[$k]['cat'] = $it['category'];
        if ($nuevos[$k]['name'] === '') $nuevos[$k]['name'] = $it['name'];
        $nuevos[$k]['kyte'] = true;
        continue;
    }
    if (isset($vistos['K' . $k])) { $fuera[] = [$code, 'KYTE', 'Repetición', 'Mismo código que ' . $vistos['K' . $k] . ' dentro del archivo KYTE']; continue; }
    $vistos['K' . $k] = $code;
    $nuevos[$k] = ['code' => $code, 'src' => 'KYTE', 'name' => $it['name'], 'stock' => $it['stock'] ?? 0,
        'price' => $it['price'] > 0 ? round($it['price'] / 2) : null, 'sugg' => $it['price'] > 0 ? $it['price'] : null, 'cat' => $it['category']];
}

// ---------- 3) Drive ----------
$archivos = []; // [ruta completa]
if (!empty($o['drive']) && is_string($o['drive'])) {
    if (!is_file($o['drive'])) salir('no existe ' . $o['drive']);
    foreach (file($o['drive'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) $archivos[] = trim($l);
} elseif (!empty($o['db'])) {
    $db = getDB();
    $dirs = [];
    foreach ($db->query("SELECT file_id, name, parent_id FROM drive_index WHERE is_folder = 1") as $d) $dirs[$d['file_id']] = $d;
    foreach ($db->query("SELECT name, parent_id FROM drive_index WHERE is_folder = 0") as $f) {
        $ruta = [$f['name']]; $p = $f['parent_id']; $g = 0;
        while ($p && isset($dirs[$p]) && $g++ < 20) { array_unshift($ruta, $dirs[$p]['name']); $p = $dirs[$p]['parent_id']; }
        $archivos[] = implode('/', $ruta);
    }
}
$renombrar = [['Archivo en Drive', 'Carpeta', 'Código que saca el visor', 'Motivo', 'Código probable']];
$nArch = $nArchOk = 0;
$claves = $loose; // claves flojas de hoja
foreach ($archivos as $ruta) {
    if (preg_match('~(^|/)desactivados(/|$)~i', $ruta)) continue;
    $nombre = basename($ruta);
    $carpeta = trim(dirname($ruta), './');
    $code = driveCodeFromName($nombre); // excluye IMG_/WhatsApp/sin dígitos/.psd lo cubre el filtro de nombre
    if ($code === null || preg_match('/\.psd$/i', $nombre)) continue;
    $nArch++;
    $limpio = limpiarCodigo($code);
    if (buscar($limpio, $exact, $loose) !== null) {
        if (strcasecmp(InventoryImport::exactKey(preg_replace('/\.[A-Za-z0-9]{2,4}$/', '', $nombre)), InventoryImport::exactKey($limpio)) !== 0
            && $limpio !== $code) {
            $renombrar[] = [$nombre, $carpeta, $code, 'Tiene un sufijo o punto de más; coincide con la hoja al limpiarlo', $limpio];
        } else {
            $nArchOk++;
        }
        continue;
    }
    if (isset($nuevos[InventoryImport::looseKey($limpio)])) { $nArchOk++; continue; } // el código entra con las filas nuevas
    // sin producto: ¿se parece a algún código de la hoja? (la hoja es prefijo del nombre, ej. M8324-4-V1)
    $probable = '';
    $kf = InventoryImport::looseKey($limpio);
    foreach ($sheetRows as $s) {
        $ks = InventoryImport::looseKey($s['sku']);
        if (strlen($ks) >= 4 && $ks !== $kf && (str_starts_with($kf, $ks) || str_starts_with($ks, $kf))) { $probable = $s['sku']; break; }
    }
    $fuera[] = [$code, 'Drive', 'Solo Drive', "Archivo $ruta sin código en Hoja master, SYS ni KYTE"];
    $renombrar[] = [$nombre, $carpeta, $code, 'No coincide con ningún código de la hoja', $probable];
}

// ---------- 4) Entrar a la Hoja master ----------
$orden = ['SKU', 'NAME', 'CATEGORY', 'BRAND', 'PRICE', 'PRICE_SUGGESTED', 'STOCK', 'estado'];
$entrar = [$cab]; // encabezados tal cual la hoja, para pegar debajo de la última fila
foreach ($nuevos as $n) {
    $fila = array_fill(0, count($cab), '');
    $est = $n['src'] . ' ' . $fecha;
    $sku = $n['code'];
    $mapa = ['SKU' => $sku, 'NAME' => $n['name'], 'CATEGORY' => $n['cat'], 'BRAND' => $n['cat'],
        'PRICE' => $n['price'] ?? '', 'PRICE_SUGGESTED' => $n['sugg'] ?? ($n['price'] !== null ? $n['price'] * 2 : ''),
        'STOCK' => $n['stock'] ?? 0, 'ESTADO' => $est];
    foreach ($mapa as $c => $v) if (isset($col[strtoupper($c)])) $fila[$col[strtoupper($c)]] = $v;
    $entrar[] = $fila;
    $fuera[] = [$sku, $n['src'] . (!empty($n['kyte']) ? '+KYTE' : ''), 'Entra', 'No está en la Hoja master; fila nueva con estado «' . $est . '»'];
}
$nNuevas = count($entrar) - 1;
$limite = isset($o['limite-filas']) && is_string($o['limite-filas']) ? (int) $o['limite-filas'] : 0;
$aviso = ($limite > 0 && $ultima + $nNuevas > $limite)
    ? "FALTAN FILAS: la hoja usa hasta la fila $ultima, entran $nNuevas y el límite es $limite. Agrega filas antes de pegar." : '';

// ---------- Escribir ----------
$escribe = function (string $archivo, string $pestana, array $filas, array $anchos = []) use ($salida, $fecha) {
    $ruta = "$salida/{$archivo}_$fecha.xlsx";
    file_put_contents($ruta, XlsxWriter::build([$pestana => ['rows' => $filas, 'widths' => $anchos]]));
    return $ruta;
};
$archivosOut = [
    $escribe('Entrar_a_Hoja_master', 'Filas nuevas', $entrar),
    $escribe('Cambios_filas_existentes', 'Cambios', $cambios, [8, 18, 10, 14, 14, 10]),
    $escribe('Fuera_de_la_hoja', 'Fuera', $fuera, [20, 12, 14, 70]),
    $escribe('Archivos_por_renombrar', 'Renombrar', $renombrar, [40, 30, 22, 50, 20]),
];

echo "Hoja master: " . count($sheetRows) . " códigos, última fila usada $ultima (solo lectura, no se escribió nada)\n";
echo "SYS usado: $sysEstado\n";
if ($kyteEstado) echo "KYTE usado: $kyteEstado\n";
echo "SYS: " . count($sys) . " filas; $nSysExist ya están en la hoja; $nSysCambia NO coinciden con lo subido (hoja sin sincronizar)\n";
if ($kyteItems) echo "KYTE: " . count($kyteItems) . " filas; $nKyteExist ya están en la hoja\n";
echo "Filas nuevas para entrar: $nNuevas\n";
if ($archivos) echo "Drive: $nArch archivos con código; $nArchOk coinciden; " . (count($renombrar) - 1) . " por renombrar\n";
if ($aviso) echo "⚠ $aviso\n";
echo "Salidas en $salida:\n";
foreach ($archivosOut as $a) echo "  - " . basename($a) . "\n";
