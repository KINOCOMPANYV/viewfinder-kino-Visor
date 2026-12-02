<?php
/**
 * Importar desde KYTE (v2): el Excel de productos de KYTE manda en tres cosas.
 *  1) «Mostrar en el catálogo»: S → Catálogo prendido (is_active = 1), N → apagado.
 *  2) «Categoría» reemplaza la categoría (y por lo tanto las marcas de la tienda). Se escribe en la Hoja master.
 *  3) Un producto que KYTE no tiene queda «solo de consulta»: Catálogo apagado, no se borra.
 * Códigos de KYTE que no están en la Hoja master se agregan a la Hoja master (sin stock: manda SYS).
 * Código de la fila = primera palabra del Nombre (la columna «Código» de KYTE viene vacía o repetida).
 * analyze() solo lee; apply() escribe y solo se llama desde el botón «Aplicar» tras la vista previa.
 */
require_once __DIR__ . '/InventoryImport.php';

class KyteImport
{
    private static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', '*' => '', '?' => '']);
    }

    /** Filas del Excel → [{code,name,cat,show}] (códigos repetidos: se prende si alguna fila dice S). @throws RuntimeException */
    public static function parseRows(array $rows): array
    {
        $head = [];
        foreach ($rows[0] ?? [] as $i => $h) $head[trim(self::norm((string) $h))] = $i;
        foreach (['nombre', 'categoria', 'mostrar en el catalogo'] as $need) {
            if (!isset($head[$need])) throw new RuntimeException('No es el Excel de productos de KYTE: falta la columna «' . $need . '».');
        }
        $out = [];
        foreach (array_slice($rows, 1) as $r) {
            $name = trim((string) ($r[$head['nombre']] ?? ''));
            if ($name === '') continue;
            $code = (string) (preg_split('/\s+/u', $name)[0] ?? '');
            if ($code === '' && isset($head['codigo'])) $code = trim((string) ($r[$head['codigo']] ?? ''));
            if ($code === '') continue;
            $key = InventoryImport::looseKey($code);
            $show = strtoupper(trim((string) ($r[$head['mostrar en el catalogo']] ?? ''))) === 'S';
            $cat = trim((string) ($r[$head['categoria']] ?? ''));
            if (isset($out[$key])) { $out[$key]['show'] = $out[$key]['show'] || $show; if ($out[$key]['cat'] === '') $out[$key]['cat'] = $cat; $out[$key]['dups']++; continue; }
            $rest = trim(mb_substr($name, mb_strlen($code)));
            $out[$key] = ['code' => $code, 'name' => $rest !== '' ? $rest : $name, 'cat' => $cat, 'show' => $show, 'dups' => 0];
        }
        if (!$out) throw new RuntimeException('El Excel no trae productos.');
        return $out;
    }

    /** Vista previa: no escribe nada. */
    public static function analyze(PDO $db, array $kyte): array
    {
        $prods = $db->query('SELECT sku, category, is_active, in_sheet, from_drive FROM products')->fetchAll(PDO::FETCH_ASSOC);
        $byKey = [];
        foreach ($prods as $p) $byKey[InventoryImport::looseKey($p['sku'])][] = $p;
        $plan = ['catalog_on' => [], 'catalog_off' => [], 'cat' => [], 'append' => [], 'consulta' => [], 'cats' => [], 'kyte_total' => count($kyte), 'matched' => 0, 'on_now' => 0, 'off_now' => 0];
        $seen = [];
        foreach ($kyte as $key => $k) {
            $plan['cats'][$k['cat'] !== '' ? $k['cat'] : '(sin categoría)'][$k['show'] ? 'S' : 'N'] = ($plan['cats'][$k['cat'] !== '' ? $k['cat'] : '(sin categoría)'][$k['show'] ? 'S' : 'N'] ?? 0) + 1;
            $rows = $byKey[$key] ?? [];
            $seen[$key] = 1;
            if (!$rows) { $plan['append'][] = ['code' => $k['code'], 'name' => $k['name'], 'category' => $k['cat'], 'show' => $k['show']]; continue; }
            $plan['matched']++;
            $inSheet = false;
            foreach ($rows as $p) {
                if ((int) $p['in_sheet'] === 1) $inSheet = true;
                if ($k['show'] && !(int) $p['is_active']) $plan['catalog_on'][] = $p['sku'];
                if (!$k['show'] && (int) $p['is_active']) $plan['catalog_off'][] = $p['sku'];
                if ($k['show'] === (bool) (int) $p['is_active']) { /* sin cambio */ }
                if ($k['cat'] !== '' && $p['category'] !== $k['cat']) $plan['cat'][$p['sku']] = $k['cat'];
            }
            if (!$inSheet) $plan['append'][] = ['code' => $k['code'], 'name' => $k['name'], 'category' => $k['cat'], 'show' => $k['show'], 'drive' => true];
        }
        foreach ($byKey as $key => $rows) {
            if (isset($seen[$key])) continue;
            foreach ($rows as $p) if ((int) $p['is_active']) $plan['consulta'][] = $p['sku'];
        }
        $plan['on_after'] = $plan['matched'] ? null : 0;
        return $plan;
    }

    /** Aplica el plan (ya visto por el admin). Orden: Hoja master → sincronizar hoja → base de datos. */
    public static function apply(PDO $db, array $kyte, array $plan): array
    {
        $msg = [];
        // 1) Hoja master: categorías de los que ya están y filas nuevas (sin stock)
        $sheetCats = [];
        $existing = $db->query('SELECT sku FROM products WHERE in_sheet = 1')->fetchAll(PDO::FETCH_COLUMN);
        $inSheet = array_flip($existing);
        foreach ($plan['cat'] as $sku => $cat) if (isset($inSheet[$sku])) $sheetCats[$sku] = $cat;
        $sheetNote = '';
        try {
            if ($sheetCats) {
                $r = SheetWriter::writeColumns($db, ['CATEGORY' => $sheetCats]);
                $sheetNote .= $r['celdas'] . ' categorías escritas en la Hoja master. ';
            }
            if ($plan['append']) {
                $rows = array_map(fn($a) => ['code' => $a['code'], 'desc' => $a['name'], 'stock' => null, 'price' => 0, 'category' => $a['category']], $plan['append']);
                $c = SheetWriter::appendProducts($db, $rows);
                $sheetNote .= $c['creados'] . ' productos agregados a la Hoja master. ';
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'msg' => 'No se escribió en la Hoja master (' . $e->getMessage() . '). No se cambió nada más.'];
        }
        // 2) Traer la hoja a la base de datos
        try {
            require_once __DIR__ . '/DriveIndex.php';
            $sheet = MasterSheet::parse(MasterSheet::fetchCsv());
            if (!$sheet['rows']) throw new RuntimeException('La Hoja master no devolvió productos.');
            MasterSheet::upsert($db, $sheet['rows']);
            recomputeParentSkus($db);
            DriveIndex::relink($db);
        } catch (Throwable $e) {
            $msg[] = 'Hoja master escrita, pero falló traerla: ' . $e->getMessage() . '. Usa Sincronizar hoja y vuelve a aplicar.';
        }
        // 3) Interruptor Catálogo y categoría (solo base de datos), con la clave suelta de cada código
        $prods = $db->query('SELECT id, sku, category, is_active FROM products')->fetchAll(PDO::FETCH_ASSOC);
        $upA = $db->prepare('UPDATE products SET is_active = ? WHERE id = ?');
        $upC = $db->prepare('UPDATE products SET category = ? WHERE id = ?');
        $on = $off = $cat = $cons = 0;
        $db->beginTransaction();
        try {
            foreach ($prods as $p) {
                $k = $kyte[InventoryImport::looseKey($p['sku'])] ?? null;
                $want = $k ? ($k['show'] ? 1 : 0) : 0; // KYTE no lo tiene → solo consulta
                if ((int) $p['is_active'] !== $want) {
                    $upA->execute([$want, $p['id']]);
                    if (!$k) $cons++; elseif ($want) $on++; else $off++;
                }
                if ($k && $k['cat'] !== '' && $p['category'] !== $k['cat']) { $upC->execute([$k['cat'], $p['id']]); $cat++; }
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'msg' => 'Falló al guardar en la base: ' . $e->getMessage()];
        }
        refreshProductVisibility($db);
        return ['ok' => true, 'msg' => trim($sheetNote . "Catálogo prendido en $on, apagado en $off (KYTE dice N), $cons quedaron solo de consulta; $cat categorías cambiadas. " . implode(' ', $msg))];
    }

    /** Excel del previo (para revisar fuera de la pantalla) */
    public static function reportXlsx(array $plan, array $kyte): string
    {
        require_once __DIR__ . '/XlsxWriter.php';
        $cats = [['Categoría KYTE', 'Mostrar S', 'Mostrar N', 'Total']];
        ksort($plan['cats']);
        foreach ($plan['cats'] as $c => $v) $cats[] = [$c, $v['S'] ?? 0, $v['N'] ?? 0, ($v['S'] ?? 0) + ($v['N'] ?? 0)];
        $list = fn(array $skus) => array_merge([['Código']], array_map(fn($s) => [$s], $skus));
        return XlsxWriter::build([
            'Categorías' => ['rows' => $cats, 'widths' => [28, 12, 12, 12]],
            'Se prenden' => ['rows' => $list($plan['catalog_on']), 'widths' => [24]],
            'Se apagan (N)' => ['rows' => $list($plan['catalog_off']), 'widths' => [24]],
            'Solo consulta' => ['rows' => $list($plan['consulta']), 'widths' => [24]],
            'Subir a la hoja' => ['rows' => array_merge([['Código', 'Nombre', 'Categoría', 'Mostrar']], array_map(fn($a) => [$a['code'], $a['name'], $a['category'], $a['show'] ? 'S' : 'N'], $plan['append'])), 'widths' => [22, 50, 24, 10]],
        ]);
    }
}
