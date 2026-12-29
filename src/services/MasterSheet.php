<?php
/**
 * Hoja MAESTRA de productos — única fuente de los datos de cada producto.
 * Env: GOOGLE_SHEET_ID (la hoja, compartida como "cualquiera con el enlace") y,
 * opcional, GOOGLE_SHEET_GID (pestaña; sin él se usa la primera, "Master").
 *
 * La hoja manda en los datos (nombre, color, marca, precios, stock, materiales…).
 * Nunca toca is_active (solo el admin activa/desactiva) ni la portada.
 * Lo usan admin_sync_sheets.php (sync completo) y webhook_sheets.php (por SKU).
 */
class MasterSheet
{
    // MySQL compara los SKU sin distinguir mayúsculas. Conservamos el código
    // original para escritura y presentación, incluidos separadores y variantes.
    private static function skuKey(string $sku): string
    {
        return mb_strtoupper($sku, 'UTF-8');
    }

    /** Devuelve las filas solicitadas y los códigos ausentes de Master. */
    public static function matchSkus(array $rows, array $skus): array
    {
        $missing = array_fill_keys(array_map([self::class, 'skuKey'], $skus), true);
        $matched = [];
        foreach ($rows as $sku => $row) {
            $key = self::skuKey((string) $sku);
            if (isset($missing[$key])) {
                $matched[$sku] = $row;
                unset($missing[$key]);
            }
        }
        return [$matched, array_values(array_filter($skus,
            static fn($sku) => isset($missing[self::skuKey((string) $sku)])))];
    }

    /** Encabezado de la hoja (normalizado por headerKey) → columna de products */
    private const COLUMNS = [
        'sku' => 'sku', 'codigo' => 'sku',
        'name' => 'name', 'nombre' => 'name',
        'color' => 'color',
        'category' => 'category', 'categoria' => 'category',
        'gender' => 'gender', 'genero' => 'gender',
        'movement' => 'movement', 'movimiento' => 'movement',
        // Precio que muestra el visor = PRICE_SUGGESTED (ahí se pega el precio KYTE). PRICE = precio SYS, no público.
        // (decisión del dueño 2026-11-20: la columna «PRECIO KYTE» ya no se usa; si sigue en la hoja, se ignora)
        'price_suggested' => 'price_suggested', 'precio_sugerido' => 'price_suggested',
        'price' => 'price_wholesale', 'precio' => 'price_wholesale',
        'stock' => 'stock',
        'description' => 'description', 'descripcion' => 'description',
        'brand' => 'brand', 'marca' => 'brand',
        'material_de_caja' => 'case_material', 'material_caja' => 'case_material',
        'material_pulsera' => 'strap_material', 'material_de_pulsera' => 'strap_material',
        'status' => 'sheet_status', 'estado' => 'sheet_status',
        // Ubicación en bodega: no va en FIELDS; syncLocations() la guarda solo si la hoja tiene esta columna
        'ubicacion' => 'location',
    ];

    /** Columnas de products que escribe la hoja (además de sku, sheet_row, sheet_hash, in_sheet) */
    public const FIELDS = [
        'name', 'color', 'category', 'gender', 'movement', 'price_suggested', 'price_wholesale',
        'stock', 'description', 'brand', 'case_material', 'strap_material', 'sheet_status',
    ];

    /** Campo de products → qué es en el visor (para Admin → Hoja master) */
    public const FIELD_LABELS = [
        'sku' => 'Código (búsqueda y foto)', 'name' => 'Nombre del producto', 'color' => 'Color',
        'category' => 'Categoría (filtro)', 'gender' => 'Género (filtro)', 'movement' => 'Movimiento',
        'price_suggested' => 'Precio del visor (KYTE)',
        'price_wholesale' => 'Precio SYS (no público)', 'stock' => 'Stock', 'description' => 'Descripción',
        'brand' => 'Marca (filtro)', 'case_material' => 'Material de caja', 'strap_material' => 'Material pulsera',
        'sheet_status' => 'Estado (solo informativo)', 'location' => 'Ubicación en bodega',
    ];

    /**
     * Previo de la hoja tal cual viene: encabezados con el campo del visor que alimentan y las filas crudas.
     * $filter: texto que debe contener alguna celda (vacío = primeras filas).
     * @return array{headers: array<int, array{name:string, field:?string, label:?string}>, rows: array<int, array{line:int, cells:string[]}>, total:int, matched:int}
     */
    public static function preview(string $csv, int $limit = 50, string $filter = ''): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        $header = fgetcsv($handle) ?: [];
        $headers = [];
        foreach ($header as $h) {
            $field = self::COLUMNS[self::headerKey((string) $h)] ?? null;
            $headers[] = ['name' => trim(str_replace("\xEF\xBB\xBF", '', (string) $h)), 'field' => $field, 'label' => $field ? (self::FIELD_LABELS[$field] ?? $field) : null];
        }
        $needle = mb_strtolower(trim($filter));
        $rows = [];
        $total = 0;
        $matched = 0;
        for ($line = 2; ($r = fgetcsv($handle)) !== false; $line++) {
            if (!array_filter($r, fn($v) => trim((string) $v) !== '')) continue;
            $total++;
            if ($needle !== '' && !str_contains(mb_strtolower(implode("\t", $r)), $needle)) continue;
            $matched++;
            if (count($rows) < $limit) {
                $cells = [];
                foreach ($headers as $i => $_) $cells[] = trim((string) ($r[$i] ?? ''));
                $rows[] = ['line' => $line, 'cells' => $cells];
            }
        }
        fclose($handle);
        return ['headers' => $headers, 'rows' => $rows, 'total' => $total, 'matched' => $matched];
    }

    /** Descarga la hoja como CSV. @throws RuntimeException */
    public static function fetchCsv(int $timeout = 30): string
    {
        $sheetId = env('GOOGLE_SHEET_ID', '');
        if ($sheetId === '') {
            throw new RuntimeException('Variable GOOGLE_SHEET_ID no configurada en Railway.');
        }
        $url = "https://docs.google.com/spreadsheets/d/" . rawurlencode($sheetId) . "/export?format=csv";
        $gid = env('GOOGLE_SHEET_GID', '');
        if ($gid !== '') {
            $url .= '&gid=' . rawurlencode($gid);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'ViewfinderKino/1.0',
        ]);
        $csv = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($httpCode !== 200 || !is_string($csv) || $csv === '') {
            $msg = $curlError ?: "Google Sheets respondió con código HTTP {$httpCode}";
            throw new RuntimeException("No se pudo descargar la hoja: {$msg}. Verifica que esté compartida como 'Cualquier persona con el enlace'.");
        }
        return $csv;
    }

    /**
     * CSV → filas por SKU (si un SKU se repite, gana la última fila).
     * @return array{rows: array<string, array>, duplicates: array<string, int>, columns: string[], skipped: int}
     * @throws RuntimeException si falta la columna SKU
     */
    public static function parse(string $csv): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        $header = fgetcsv($handle) ?: [];

        $colMap = []; // índice → columna de products
        foreach ($header as $idx => $h) {
            $key = self::headerKey((string) $h);
            if (isset(self::COLUMNS[$key])) {
                $colMap[$idx] = self::COLUMNS[$key];
            }
        }
        if (!in_array('sku', $colMap, true)) {
            fclose($handle);
            throw new RuntimeException('No se encontró la columna "SKU" en la hoja. Columnas: ' . implode(', ', $header));
        }

        if (count(array_keys($colMap, 'stock', true)) > 1) {
            fclose($handle);
            throw new RuntimeException('La hoja tiene más de una columna STOCK. Se conserva la última sincronización.');
        }
        $rows = [];
        $duplicates = [];
        $skipped = 0;
        for ($line = 2; ($r = fgetcsv($handle)) !== false; $line++) {
            $raw = [];
            foreach ($colMap as $idx => $col) {
                $value = trim((string) ($r[$idx] ?? ''));
                $prev = $raw[$col] ?? '';
                // STATUS y estado van a la misma columna: se juntan los dos textos
                $raw[$col] = ($prev !== '' && $value !== '' && $value !== $prev) ? "{$prev} / {$value}" : ($value !== '' ? $value : $prev);
            }
            $sku = $raw['sku'] ?? '';
            if ($sku === '') {
                if (array_filter($raw)) $skipped++;
                continue;
            }
            if (isset($rows[$sku])) {
                $duplicates[$sku] = ($duplicates[$sku] ?? 1) + 1;
            }
            $rows[$sku] = self::normalizeRow($raw, $line);
        }
        fclose($handle);
        // «815b-2» y «815B-2» son el mismo código para MySQL: también cuentan como repetido
        $byKey = [];
        foreach (array_keys($rows) as $sku) $byKey[mb_strtoupper((string) $sku)][] = $sku;
        foreach ($byKey as $same) {
            if (count($same) > 1) foreach ($same as $sku) $duplicates[$sku] ??= count($same);
        }
        foreach ($duplicates as $sku => $_) $rows[$sku]['stock'] = null; // repetido: no se adivina su stock
        $priceFrom = self::fillMissingPrices($rows);

        return ['rows' => $rows, 'duplicates' => $duplicates, 'price_from' => $priceFrom, 'columns' => array_values(array_unique($colMap)), 'skipped' => $skipped,
            'price_column' => 'PRICE_SUGGESTED'];
    }

    /**
     * Precio del visor cuando una fila no tiene PRICE_SUGGESTED (decisión del dueño 2026-11-14: precio en todas las referencias):
     * el PRICE_SUGGESTED de su familia (computeParentSkuMap), si toda la familia que lo tiene usa el mismo;
     * si no, queda sin precio («Sin precio en tabla»).
     * @return array{propio:int, familia:int, sin_precio:int}
     */
    private static function fillMissingPrices(array &$rows): array
    {
        $stats = ['propio' => 0, 'familia' => 0, 'sin_precio' => 0];
        $parent = function_exists('computeParentSkuMap')
            ? computeParentSkuMap(array_map(fn($r) => ['sku' => $r['sku'], 'name' => $r['name']], $rows)) : [];
        $famPrices = [];
        foreach ($rows as $sku => $r) {
            if ($r['price_suggested'] > 0 && !empty($parent[(string) $sku])) $famPrices[$parent[(string) $sku]][(string) $r['price_suggested']] = true;
        }
        foreach ($rows as $sku => &$r) {
            if ($r['price_suggested'] > 0) { $stats['propio']++; continue; }
            $fam = $famPrices[$parent[(string) $sku] ?? ''] ?? [];
            if (count($fam) === 1) { $r['price_suggested'] = (float) array_key_first($fam); $stats['familia']++; }
            else $stats['sin_precio']++;
        }
        unset($r);
        return $stats;
    }

    /**
     * Guarda filas de la hoja en products (insert o update). Solo escribe las que
     * cambiaron (sheet_hash). Marca in_sheet = 1. No toca is_active ni la portada.
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public static function upsert(PDO $db, array $rows, bool $dryRun = false): array
    {
        $stats = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'condemned' => 0];
        // Códigos condenados (Admin → 🚫 Condenados): la hoja no los crea ni los actualiza; si ya estaban, se borran
        $condemned = condemnedIndex($db);
        foreach ($rows as $sku => $row) {
            if (isCondemnedCode((string) $sku, $condemned)) { unset($rows[$sku]); $stats['condemned']++; }
        }
        if (!$dryRun && $condemned) purgeCondemnedProducts($db);
        $existing = [];
        foreach (array_chunk(array_keys($rows), 500) as $chunk) {
            $stmt = $db->prepare("SELECT sku, sheet_hash, in_sheet FROM products WHERE sku IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll() as $r) {
                $existing[self::skuKey($r['sku'])] = $r;
            }
        }

        $changed = [];
        foreach ($rows as $sku => $row) {
            $hash = self::rowHash($row);
            $current = $existing[self::skuKey((string) $sku)] ?? null;
            if ($current !== null) {
                // La posición en la hoja no cuenta como cambio, pero un código que vuelve a la hoja sí
                if ($current['sheet_hash'] === $hash && (int) $current['in_sheet'] === 1) {
                    $stats['unchanged']++;
                    continue;
                }
                $stats['updated']++;
            } else {
                $stats['inserted']++;
            }
            $changed[] = $row + ['_hash' => $hash];
        }
        if ($dryRun) return $stats;
        if (!$changed) { self::syncLocations($db, $rows); recomputePublicPrices($db); return $stats; }

        $cols = array_merge(['sku'], self::FIELDS, ['sheet_row', 'sheet_hash']);
        // Un precio editado en el admin (price_manual = 1) no se pisa; price_sheet siempre guarda el de la Hoja master.
        // Cuando la Hoja master ya trae ese mismo precio (p. ej. tras pegar la columna de Admin → Precios), se quita la marca
        // y la Hoja master vuelve a mandar.
        $updates = 'price_sheet = VALUES(price_suggested), '
            . 'price_manual = IF(price_manual = 1 AND price_suggested <=> VALUES(price_suggested), 0, price_manual), ' . implode(', ', array_map(
            fn($c) => $c === 'price_suggested' ? "price_suggested = IF(price_manual = 1, price_suggested, VALUES(price_suggested))" : "{$c} = VALUES({$c})",
            array_merge(self::FIELDS, ['sheet_row', 'sheet_hash'])
        ));
        $rowPh = '(' . implode(',', array_fill(0, count($cols), '?')) . ', 1)';
        $db->beginTransaction();
        try {
            foreach (array_chunk($changed, 300) as $chunk) {
                $params = [];
                foreach ($chunk as $row) {
                    $params[] = $row['sku'];
                    foreach (self::FIELDS as $f) $params[] = $row[$f];
                    $params[] = $row['sheet_row'];
                    $params[] = $row['_hash'];
                }
                $db->prepare(
                    "INSERT INTO products (" . implode(', ', $cols) . ", in_sheet)
                     VALUES " . implode(', ', array_fill(0, count($chunk), $rowPh)) . "
                     ON DUPLICATE KEY UPDATE {$updates}, in_sheet = 1, updated_at = NOW()"
                )->execute($params);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        self::syncLocations($db, $rows);
        recomputePublicPrices($db);
        return $stats;
    }

    /** Ubicación: la Hoja master manda, pero solo si trae la columna UBICACION (si no, no se toca lo guardado). */
    private static function syncLocations(PDO $db, array $rows): void
    {
        $want = [];
        foreach ($rows as $sku => $r) {
            if (($r['location'] ?? null) !== null) $want[(string) $sku] = $r['location'];
        }
        if (!$want) return;
        $upd = $db->prepare('UPDATE products SET location = ? WHERE sku = ? AND location <> ?');
        foreach ($want as $sku => $loc) $upd->execute([$loc, $sku, $loc]);
    }

    /** "MATERIAL DE CAJA" → "material_de_caja", "Categoría" → "categoria" */
    private static function headerKey(string $h): string
    {
        $h = trim(str_replace(["\xEF\xBB\xBF", '"', "'"], '', $h));
        $h = strtr(mb_strtolower($h), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
        return trim(preg_replace('/[^a-z0-9]+/', '_', $h), '_');
    }

    private static function normalizeRow(array $raw, int $line): array
    {
        $sku = $raw['sku'];
        return [
            'sku' => $sku,
            'name' => mb_substr(($raw['name'] ?? '') !== '' ? $raw['name'] : $sku, 0, 255),
            'color' => mb_substr($raw['color'] ?? '', 0, 100),
            'category' => categoriaKyte($raw['category'] ?? ''), // solo categorías KYTE (KYTE_CATEGORIAS)
            'gender' => self::normalizeGender($raw['gender'] ?? ''),
            'movement' => mb_substr($raw['movement'] ?? '', 0, 100),
            // Decisión del dueño 2026-11-24: el precio público sale de SYS × multiplicador (recomputePublicPrices), no de PRICE_SUGGESTED
            'price_suggested' => 0.0,
            'price_wholesale' => self::parseNumber($raw['price_wholesale'] ?? ''),
            'stock' => self::stockValue($raw['stock'] ?? ''),
            'description' => $raw['description'] ?? '',
            'brand' => mb_substr($raw['brand'] ?? '', 0, 100),
            'case_material' => mb_substr($raw['case_material'] ?? '', 0, 150),
            'strap_material' => mb_substr($raw['strap_material'] ?? '', 0, 150),
            'sheet_status' => mb_substr($raw['sheet_status'] ?? '', 0, 100),
            'sheet_row' => $line,
            'location' => isset($raw['location']) ? mb_substr($raw['location'], 0, 100) : null, // null = la hoja no tiene la columna
        ];
    }

    /** Existencias de una celda: entero o null («Por revisar»). Vacío, fracción o error de fórmula nunca son 0. */
    public static function stockValue(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '' || !preg_match('/^-?(?:\d+|\d{1,3}(?:[.,]\d{3})+)(?:[.,]0+)?$/D', $raw)) return null;
        $value = self::parseNumber($raw);
        return abs($value) <= 2147483647 && floor($value) === (float) $value ? (int) $value : null;
    }

    private static function rowHash(array $row): string
    {
        unset($row['sheet_row'], $row['_hash'], $row['location']);
        return md5(json_encode($row, JSON_UNESCAPED_UNICODE));
    }

    private static function normalizeGender(string $g): string
    {
        $g = mb_strtolower(trim($g));
        if (in_array($g, ['hombre', 'caballero', 'masculino', 'men', 'man'], true)) return 'hombre';
        if (in_array($g, ['mujer', 'dama', 'femenino', 'women', 'woman'], true)) return 'mujer';
        return 'unisex';
    }

    /** "60000", "$60.000", "60,000", "1.234,50" → número */
    public static function parseNumber(string $v): float
    {
        $v = preg_replace('/[^0-9.,-]/', '', $v);
        if ($v === '' || $v === '-') return 0.0;
        if (str_contains($v, '.') && str_contains($v, ',')) {
            // El último separador es el decimal
            $v = strrpos($v, ',') > strrpos($v, '.')
                ? str_replace(['.', ','], ['', '.'], $v)
                : str_replace(',', '', $v);
        } elseif (preg_match('/^-?\d{1,3}([.,]\d{3})+$/', $v)) {
            $v = str_replace(['.', ','], '', $v); // separador de miles
        } else {
            $v = str_replace(',', '.', $v);
        }
        return (float) $v;
    }
}
