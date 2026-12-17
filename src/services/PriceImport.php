<?php
/**
 * Importar precios KYTE (Admin → 💲 Precios). Lee el Excel/CSV de productos de KYTE (ID, Nombre*, Código, Precio*, …)
 * y lo cruza con PRICE_SUGGESTED de la «Hoja master» (el precio que muestra el visor; decisión del dueño 2026-11-20).
 * Arma: lista de cambios, avisos (repetidos, faltantes) y la columna PRICE_SUGGESTED para pegar en la Hoja master.
 * El archivo SYS va en Admin → 📦 Inventario (su precio va a PRICE y no se muestra).
 * Al subir el archivo se aplica solo en el visor (applyToVisor): precio editado (price_manual = 1); cuando la Hoja
 * master ya tiene ese mismo precio, el sync quita la marca sola (MasterSheet::upsert) y la Hoja master vuelve a mandar.
 *
 * Código: columna Código; si está vacía (KYTE), la primera palabra del Nombre («K-001-4 RELOJ KARDOO…» → K-001-4), solo si tiene números («RELOJ JESOU…» queda en `sin_codigo`).
 * Cruce: código exacto, luego clave normalizada («M:», «M», «M-» iguales) — InventoryImport::exactKey/looseKey.
 */
require_once __DIR__ . '/InventoryImport.php';

class PriceImport
{
    public const TYPES = [
        'cambia' => ['Precio cambia', 'El precio del archivo es distinto al de la Hoja master.', 'Se aplica al pegar la columna en la Hoja master (o con «Aplicar en el visor»).'],
        'nuevo' => ['Sin precio en Hoja master', 'La Hoja master no tenía precio y el archivo sí trae.', 'Igual que «Precio cambia».'],
        'conflicto' => ['Precios repetidos distintos', 'Varias filas del archivo caen en el mismo código con precios distintos.', 'No se cambia: corregir el archivo y volver a subirlo.'],
        'sospechoso' => ['Cambio grande', 'El precio nuevo es menos de la mitad o más del doble del actual.', 'No se cambia (puede ser un error de digitación): si es correcto, ponerlo a mano en la Hoja master.'],
        'falta_hoja' => ['Falta en Hoja master', 'El código del archivo no existe en la Hoja master.', 'Si se vende, agregarlo a la Hoja master.'],
        'stock_kyte' => ['Stock KYTE aplicado', 'El stock del archivo KYTE es distinto al de la Hoja master.', 'Se escribió en STOCK de la Hoja master y en el visor (decisión del dueño 2026-12-16). Negativo → 0.'],
        'stock_kyte_conflicto' => ['Stock KYTE repetido distinto', 'El mismo código sale varias veces en KYTE con stock distinto.', 'No se cambia: corregir en KYTE y volver a subir.'],
        'disc_precio' => ['KYTE ≠ SYS en precio', 'El precio KYTE es distinto a Precio SYS × multiplicador (lo que ve el público).', 'No se cambia nada: corregir en KYTE o en SYS y volver a subir. SYS manda.'],
        'falta_archivo' => ['Falta en el archivo', 'Está en la Hoja master pero no en el archivo.', 'Se deja el precio que tenía.'],
    ];

    private const HEADERS = [
        'code' => '/^(codigo|cod\.?|sku|referencia|ref\.?|articulo|item)\*?$/',
        'name' => '/^(nombre|descripcion|producto)\*?$/',
        'price' => '/^(precio|price|precio de venta|valor)\*?$/',
        'catalog' => '/^mostrar en el catalogo/',
        'stock' => '/^(estoque|stock|existencia|cantidad|inventario)/',
        'control' => '/^(controlar|controla) (stock|estoque|inventario)/',
    ];

    /** Filas del archivo → [{line, code, from_name, name, price, catalog}], origen (KYTE/SYS/otro). @throws RuntimeException */
    public static function parseItems(array $rows): array
    {
        $norm = fn($s) => trim(strtolower(strtr((string) $s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'ñ' => 'n'])));
        $map = [];
        foreach (array_slice($rows, 0, 20, true) as $hi => $header) {
            $map = [];
            foreach ($header as $i => $h) {
                $h = $norm($h);
                foreach (self::HEADERS as $field => $re) {
                    if (!isset($map[$field]) && $h !== '' && preg_match($re, $h)) { $map[$field] = $i; break; }
                }
            }
            if (isset($map['price']) && (isset($map['code']) || isset($map['name']))) break;
            $map = [];
        }
        if (!$map) throw new RuntimeException('No encontré las columnas de código (Código/SKU/Artículo) y de precio (Precio) en las primeras 20 filas.');
        $headers = array_map($norm, $rows[$hi]);
        $source = isset($map['catalog']) || in_array('nombre*', $headers, true) ? 'KYTE'
            : (preg_grep('/^exist/', $headers) || in_array('articulo', $headers, true) ? 'SYS' : 'archivo');

        $items = [];
        $sinCodigo = []; // filas KYTE sin código cuya 1.ª palabra no es un código («RELOJ JESOU…»): se revisan a mano
        foreach (array_slice($rows, $hi + 1, null, true) as $ri => $r) {
            $name = isset($map['name']) ? trim((string) ($r[$map['name']] ?? '')) : '';
            $code = isset($map['code']) ? trim(str_replace("\u{00A0}", ' ', (string) ($r[$map['code']] ?? ''))) : '';
            $fromName = false;
            if ($code === '' && $name !== '') {
                $code = preg_split('/\s+/', $name)[0]; $fromName = true;
                // Un código sin números («RELOJ», «KIT», «CARA») no es un código: no se inventa (2026-12-09)
                if (!preg_match('/\d/', $code)) { $sinCodigo[] = ['line' => $ri + 1, 'name' => $name]; continue; }
            }
            $raw = trim((string) ($r[$map['price']] ?? ''));
            if ($code === '' || $raw === '') continue;
            $items[] = ['line' => $ri + 1, 'code' => $code, 'from_name' => $fromName, 'name' => $name,
                'price' => MasterSheet::parseNumber($raw),
                'catalog' => isset($map['catalog']) ? strtoupper(trim((string) ($r[$map['catalog']] ?? ''))) : '',
                'control' => isset($map['control']) ? strtoupper(trim((string) ($r[$map['control']] ?? ''))) : '',
                'stock' => isset($map['stock']) && trim((string) ($r[$map['stock']] ?? '')) !== '' ? (int) round(MasterSheet::parseNumber((string) $r[$map['stock']])) : null];
        }
        return ['items' => $items, 'source' => $source, 'sin_codigo' => $sinCodigo];
    }

    /** Filas de la Hoja master en orden: [{row, sku, name, price}] con PRICE_SUGGESTED (precio del visor). Hoja en vivo; si no, la BD. */
    public static function sheetRows(PDO $db): array
    {
        try {
            $csv = MasterSheet::fetchCsv();
            $h = fopen('php://temp', 'r+');
            fwrite($h, $csv);
            rewind($h);
            $col = array_flip(array_map(fn($x) => strtoupper(trim((string) $x)), fgetcsv($h) ?: []));
            $pc = 'PRICE_SUGGESTED';
            if (!isset($col['SKU'], $col[$pc])) throw new RuntimeException('la Hoja master no tiene SKU / ' . $pc);
            $rows = [];
            for ($line = 2; ($r = fgetcsv($h)) !== false; $line++) {
                $p = trim((string) ($r[$col[$pc]] ?? ''));
                $rows[] = ['row' => $line, 'sku' => trim((string) ($r[$col['SKU']] ?? '')), 'name' => trim((string) ($r[$col['NAME'] ?? -1] ?? '')),
                    'price' => $p === '' ? null : MasterSheet::parseNumber($p)];
            }
            fclose($h);
            return ['rows' => $rows, 'source' => 'Hoja master en vivo', 'column' => $pc];
        } catch (\Throwable $e) {
            $rows = [];
            foreach ($db->query("SELECT sheet_row, sku, name, price_sheet FROM products WHERE in_sheet = 1 ORDER BY sheet_row") as $p) {
                $rows[] = ['row' => (int) $p['sheet_row'], 'sku' => $p['sku'], 'name' => (string) $p['name'],
                    'price' => $p['price_sheet'] === null ? null : (float) $p['price_sheet']];
            }
            return ['rows' => $rows, 'source' => 'copia de la BD (no se pudo leer la Hoja master: ' . $e->getMessage() . ')', 'column' => 'precio de la Hoja master'];
        }
    }

    /** Cruza archivo y Hoja master. @return array{summary, report, paste, changes} */
    public static function compare(array $items, array $sheet): array
    {
        $exact = $loose = [];
        foreach ($sheet as $i => $s) {
            if ($s['sku'] === '') continue;
            $exact[InventoryImport::exactKey($s['sku'])] ??= $i;
            $loose[InventoryImport::looseKey($s['sku'])][] = $i;
        }
        $report = [];
        $add = function (string $t, string $code, string $sku, string $name, ?float $old, ?float $new, string $note) use (&$report) {
            $report[] = ['tipo' => $t, 'codigo_archivo' => $code, 'codigo_hoja' => $sku, 'nombre' => $name,
                'precio_hoja' => $old, 'precio_archivo' => $new, 'nota' => $note];
        };

        $assign = [];
        $missing = $missPrices = [];
        foreach ($items as $it) {
            $hits = isset($exact[InventoryImport::exactKey($it['code'])]) ? [$exact[InventoryImport::exactKey($it['code'])]] : ($loose[InventoryImport::looseKey($it['code'])] ?? []);
            if (!$hits) {
                $lk = InventoryImport::looseKey($it['code']);
                $missing[$lk] ??= $it;
                $missPrices[$lk][(string) $it['price']] = true;
                continue;
            }
            foreach ($hits as $i) $assign[$i][] = $it;
        }
        foreach ($missing as $it) {
            $add('falta_hoja', $it['code'], '', $it['name'], null, $it['price'], ($it['from_name'] ? 'Código tomado del nombre' : '') . ($it['catalog'] === 'S' ? ($it['from_name'] ? ' · ' : '') . 'Visible en el catálogo del archivo' : ''));
        }

        $paste = $changes = [];
        $c = ['iguales' => 0, 'cambian' => 0, 'nuevos' => 0, 'conflictos' => 0, 'falta_archivo' => 0, 'grandes' => 0];
        foreach ($sheet as $i => $s) {
            $its = $assign[$i] ?? [];
            $new = $s['price'];
            if (!$its) {
                if ($s['sku'] !== '') { $c['falta_archivo']++; $add('falta_archivo', '', $s['sku'], $s['name'], $s['price'], null, ''); }
            } else {
                // Varias filas: gana la que trae el código escrito igual en la columna Código
                $best = array_values(array_filter($its, fn($it) => !$it['from_name'] && InventoryImport::exactKey($it['code']) === InventoryImport::exactKey($s['sku'])));
                $pool = $best ?: $its;
                $prices = array_values(array_unique(array_map(fn($it) => (string) $it['price'], $pool)));
                $codes = implode(' + ', array_unique(array_column($pool, 'code')));
                if (count($prices) > 1) {
                    $c['conflictos']++;
                    $add('conflicto', $codes, $s['sku'], $s['name'], $s['price'], null, 'Precios en el archivo: ' . implode(' / ', array_map(fn($p) => priceText((float) $p), $prices)) . ' — no se cambia');
                } else {
                    $p = (float) $prices[0];
                    if ($p <= 0) {
                        // precio 0 en el archivo: no se toca
                    } elseif ($s['price'] !== null && abs($p - $s['price']) < 0.5) {
                        $c['iguales']++;
                    } else {
                        if ($s['price'] && ($p / $s['price'] > 2 || $p / $s['price'] < 0.5)) {
                            // Más del doble o menos de la mitad: probable error de digitación, no se cambia
                            $c['grandes']++;
                            $add('sospechoso', $codes, $s['sku'], $s['name'], $s['price'], $p, 'Cambio de ' . round(($p / $s['price'] - 1) * 100) . '% — no se cambia');
                        } else {
                            $type = $s['price'] === null ? 'nuevo' : 'cambia';
                            $c[$type === 'nuevo' ? 'nuevos' : 'cambian']++;
                            $add($type, $codes, $s['sku'], $s['name'], $s['price'], $p, '');
                            $new = $p;
                            $changes[$s['sku']] = $p;
                        }
                    }
                }
            }
            $paste[] = ['fila_hoja' => $s['row'], 'SKU' => $s['sku'], 'antes' => $s['price'], 'nuevo' => $new];
        }
        $order = array_flip(array_keys(self::TYPES));
        usort($report, fn($a, $b) => [$order[$a['tipo']], $a['codigo_hoja'] ?: $a['codigo_archivo']] <=> [$order[$b['tipo']], $b['codigo_hoja'] ?: $b['codigo_archivo']]);
        return [
            'summary' => ['filas_archivo' => count($items), 'filas_hoja' => count($sheet), 'encontrados' => count($assign),
                'iguales' => $c['iguales'], 'cambian' => $c['cambian'], 'nuevos' => $c['nuevos'], 'conflictos' => $c['conflictos'],
                'grandes' => $c['grandes'], 'falta_archivo' => $c['falta_archivo'], 'falta_hoja' => count($missing)],
            'report' => $report, 'paste' => $paste, 'changes' => $changes,
            // Códigos que no están en la Hoja master (clave normalizada → precio único > 0): para productos «Solo Drive»
            'outside' => array_map('floatval', array_map('array_key_first', array_filter($missPrices, fn($ps) => count($ps) === 1 && (float) array_key_first($ps) > 0))),
        ];
    }

    /**
     * Precio KYTE contra SYS (solo informa, no cambia nada): precio del archivo KYTE frente a sys_price × multiplicador.
     * El stock KYTE sí se aplica (kyteStock, decisión del dueño 2026-12-16).
     * @return array<int, array> filas de reporte (tipo disc_precio)
     */
    public static function discrepancias(PDO $db, array $items): array
    {
        $by = $byExact = [];
        foreach ($db->query("SELECT sku, name, sys_stock, sys_price FROM products WHERE sys_at IS NOT NULL") as $p) {
            $byExact[InventoryImport::exactKey($p['sku'])] ??= $p;
            $by[InventoryImport::looseKey($p['sku'])] ??= $p;
        }
        $mult = priceMultiplier();
        $out = [];
        foreach ($items as $it) {
            $p = $byExact[InventoryImport::exactKey($it['code'])] ?? $by[InventoryImport::looseKey($it['code'])] ?? null;
            if (!$p) continue;
            $esperado = $p['sys_price'] > 0 ? round($p['sys_price'] * $mult) : 0;
            if ($esperado > 0 && $it['price'] > 0 && abs($it['price'] - $esperado) > 0.5) {
                $out[] = ['tipo' => 'disc_precio', 'codigo_archivo' => $it['code'], 'codigo_hoja' => $p['sku'], 'nombre' => $it['name'],
                    'precio_hoja' => (float) $esperado, 'precio_archivo' => (float) $it['price'], 'nota' => 'Esperado según SYS: ' . $esperado . ' · KYTE: ' . $it['price']];
            }
        }
        return $out;
    }

    /**
     * Stock KYTE → Hoja master (decisión del dueño 2026-12-16: KYTE también actualiza el inventario, como SYS).
     * Solo filas con Código real (no el sacado del nombre) y con «Controlar stock» distinto de N; un código repetido con
     * stock distinto no toca nada; negativo → 0. Cruce: código exacto, luego normalizado solo si hay un candidato.
     * @param array $sheet filas de InventoryImport::sheetRows (row, sku, name, stock)
     * @return array{stock: array<string,int>, report: array} stock = [SKU de la hoja => nuevo] solo lo que cambia
     */
    public static function kyteStock(array $items, array $sheet): array
    {
        $groups = [];
        foreach ($items as $it) {
            if ($it['from_name'] || $it['stock'] === null || ($it['control'] ?? '') === 'N') continue;
            $groups[InventoryImport::looseKey($it['code'])][] = $it;
        }
        $ok = $report = [];
        foreach ($groups as $g) {
            if (count(array_unique(array_map(fn($i) => max(0, (int) $i['stock']), $g))) > 1) {
                $report[] = ['tipo' => 'stock_kyte_conflicto', 'codigo_archivo' => implode(' / ', array_column($g, 'code')), 'codigo_hoja' => '',
                    'nombre' => $g[0]['name'], 'precio_hoja' => null, 'precio_archivo' => null,
                    'nota' => 'Stocks: ' . implode(', ', array_map(fn($i) => $i['stock'], $g))];
                continue;
            }
            $ok[] = $g[0];
        }
        $m = InventoryImport::matchItems($ok, $sheet);
        $stock = [];
        foreach ($m['assigned'] as $i => $its) {
            $new = max(0, (int) $its[0]['stock']);
            if (count($its) > 1 && count(array_unique(array_map(fn($x) => max(0, (int) $x['stock']), $its))) > 1) continue;
            $s = $sheet[$i];
            if ($s['stock'] !== null && (int) $s['stock'] === $new) continue;
            $stock[$s['sku']] = $new;
            $report[] = ['tipo' => 'stock_kyte', 'codigo_archivo' => $its[0]['code'], 'codigo_hoja' => $s['sku'], 'nombre' => $its[0]['name'],
                'precio_hoja' => null, 'precio_archivo' => null, 'nota' => 'Stock ' . ($s['stock'] ?? '—') . ' → ' . $new];
        }
        return ['stock' => $stock, 'report' => $report];
    }

    /** Pone en el visor el stock que se escribió en la Hoja master (stock y sys_stock, que es lo que ve el público). */
    public static function applyStockToVisor(PDO $db, array $stock): int
    {
        $st = $db->prepare("UPDATE products SET stock = ?, sys_stock = ?, updated_at = NOW() WHERE sku = ?");
        $n = 0;
        $db->beginTransaction();
        try {
            foreach ($stock as $sku => $v) { $st->execute([$v, $v, (string) $sku]); $n += $st->rowCount(); }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $n;
    }

    /**
     * Guarda los precios nuevos en el visor como precio editado, y pone precio a los productos «Solo Drive»
     * (fuera de la Hoja master) que están en el archivo. @return int productos actualizados
     */
    public static function applyToVisor(PDO $db, array $changes, array $outside = []): int
    {
        $st = $db->prepare("UPDATE products SET price_suggested = ?, price_manual = 1, updated_at = NOW() WHERE sku = ? AND in_sheet = 1");
        $so = $db->prepare("UPDATE products SET price_suggested = ?, updated_at = NOW() WHERE id = ? AND in_sheet = 0 AND NOT (price_suggested <=> ?)");
        $n = 0;
        $db->beginTransaction();
        foreach ($changes as $sku => $p) { $st->execute([$p, (string) $sku]); $n += $st->rowCount(); }
        if ($outside) {
            foreach ($db->query("SELECT id, sku FROM products WHERE in_sheet = 0") as $r) {
                $p = $outside[InventoryImport::looseKey($r['sku'])] ?? null;
                if ($p) { $so->execute([$p, $r['id'], $p]); $n += $so->rowCount(); }
            }
        }
        $db->commit();
        return $n;
    }

    public static function reportXlsx(array $result): string
    {
        $m = $result['meta'] ?? [];
        $readme = [['Tipo (pestaña)', 'Cantidad', 'Qué significa', 'Qué hacer']];
        $byType = [];
        foreach ($result['report'] as $r) $byType[$r['tipo']][] = $r;
        foreach (self::TYPES as $k => [$label, $what, $todo]) if (!empty($byType[$k])) $readme[] = [$label, count($byType[$k]), $what, $todo];
        $readme[] = [];
        $readme[] = ['Archivo', '', ($m['archivo'] ?? '') . ' (' . ($m['origen'] ?? '') . ')'];
        $readme[] = ['Fecha', '', $m['fecha'] ?? ''];
        $readme[] = ['Columna de la Hoja master', '', 'PRICE_SUGGESTED (precio que muestra el visor)'];
        $readme[] = ['Cómo se cruzan', '', 'Código exacto; si no está, el mismo código con o sin «M:», «M», «M-». Si la columna Código está vacía, se usa la primera palabra del Nombre.'];
        $readme[] = ['Para actualizar', '', 'Descarga la columna PRICE_SUGGESTED y pega «nuevo» en esa columna de la Hoja master desde la fila 2.'];
        $sheets = ['Léeme' => ['rows' => $readme, 'widths' => [28, 10, 60, 60]]];
        foreach (self::TYPES as $k => [$label]) {
            if (empty($byType[$k])) continue;
            $rows = [['Código archivo', 'Código Hoja master', 'Nombre', 'Precio Hoja master antes', 'Precio archivo', 'Nota']];
            foreach ($byType[$k] as $r) $rows[] = [$r['codigo_archivo'], $r['codigo_hoja'], $r['nombre'], $r['precio_hoja'], $r['precio_archivo'], $r['nota']];
            $sheets[$label] = ['rows' => $rows, 'widths' => [18, 18, 44, 16, 16, 50]];
        }
        return XlsxWriter::build($sheets);
    }

    public static function pasteXlsx(array $result): string
    {
        $rows = [['Fila Hoja master', 'SKU', 'PRICE_SUGGESTED antes', 'PRICE_SUGGESTED nuevo (copiar esta columna)']];
        foreach ($result['paste'] as $p) $rows[] = [$p['fila_hoja'], $p['SKU'], $p['antes'], $p['nuevo']];
        return XlsxWriter::build(['PRICE_SUGGESTED' => ['rows' => $rows, 'widths' => [14, 22, 20, 40]]]);
    }
}
