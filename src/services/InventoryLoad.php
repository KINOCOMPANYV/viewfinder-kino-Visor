<?php
/**
 * Carga de inventario SYS o KYTE (Admin → Inventario). Plan docs/PLAN_UNIFICACION_KINO.md, fase 1.
 * Orden: comparar (no escribe) → aplicar: releer la Hoja master → escribir → releer → solo entonces el visor.
 * Reglas: la Hoja master manda; vacío ≠ 0 («Por revisar»); negativo → 0; gana el corte más reciente; cada variante va sola.
 * KYTE aporta solo stock. SYS aporta stock y precio (PRICE / sys_price, como antes).
 */
require_once __DIR__ . '/InventoryImport.php';
require_once __DIR__ . '/MasterSheet.php';
require_once __DIR__ . '/SheetWriter.php';

class InventoryLoad
{
    /** Reconoce el archivo por sus encabezados. @return array{source:string, items:array, skipped:array<string,int>} */
    public static function detect(array $rows): array
    {
        $norm = fn($s) => trim(strtolower(strtr((string) $s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u'])));
        foreach (array_slice($rows, 0, 20, true) as $hi => $header) {
            $h = array_flip(array_map($norm, $header));
            if (isset($h['nombre*'], $h['codigo'], $h['stock actual'])) {
                $items = [];
                $skipped = ['sin_codigo' => 0, 'sin_control' => 0];
                foreach (array_slice($rows, $hi + 1, null, true) as $ri => $r) {
                    $code = trim(str_replace("\u{00A0}", ' ', (string) ($r[$h['codigo']] ?? '')));
                    $name = trim((string) ($r[$h['nombre*']] ?? ''));
                    if (!preg_match('/\d/', $code)) { if ($code !== '' || $name !== '') $skipped['sin_codigo']++; continue; } // vacío, «null» o sin números: no es un código
                    if (isset($h['controlar stock']) && strtoupper(trim((string) ($r[$h['controlar stock']] ?? ''))) === 'N') { $skipped['sin_control']++; continue; }
                    $items[] = ['line' => $ri + 1, 'code' => $code, 'desc' => $name, 'stock' => MasterSheet::stockValue((string) ($r[$h['stock actual']] ?? '')), 'price' => null];
                }
                return ['source' => 'KYTE', 'items' => $items, 'skipped' => $skipped];
            }
            if (isset($h['articulo']) && preg_grep('/^exist/', array_keys($h))) {
                $items = array_map(fn($i) => ['stock' => MasterSheet::stockValue($i['stock_raw'])] + $i, InventoryImport::parseItems($rows)['items']);
                return ['source' => 'SYS', 'items' => $items, 'skipped' => []];
            }
        }
        throw new RuntimeException('No reconozco el archivo: debe ser el de SYS (Artículo, Exist. unidades) o el de productos de KYTE (Nombre*, Código, Stock actual).');
    }

    /** Valores de la Hoja master (API) → [SKU tal como está => {stock:?int, price:?float, name, count}] */
    public static function sheetMap(array $values): array
    {
        $head = array_map(fn($x) => strtoupper(trim((string) $x)), $values[0] ?? []);
        $col = [];
        foreach (['SKU', 'STOCK'] as $need) {
            $found = array_keys($head, $need, true);
            if (count($found) !== 1) throw new RuntimeException("La Hoja master debe tener una sola columna {$need}.");
            $col[$need] = $found[0];
        }
        $price = array_search('PRICE', $head, true);
        $name = array_search('NAME', $head, true);
        $map = [];
        foreach (array_slice($values, 1) as $r) {
            $sku = trim((string) ($r[$col['SKU']] ?? ''));
            if ($sku === '') continue;
            $p = $price === false ? '' : trim((string) ($r[$price] ?? ''));
            $map[$sku] = ['stock' => MasterSheet::stockValue((string) ($r[$col['STOCK']] ?? '')), 'price' => $p === '' ? null : MasterSheet::parseNumber($p),
                'name' => $name === false ? '' : trim((string) ($r[$name] ?? '')), 'count' => ($map[$sku]['count'] ?? 0) + 1];
        }
        if (!$map) throw new RuntimeException('La Hoja master llegó sin filas: no se hace nada.');
        return $map;
    }

    /**
     * Cruce sin escribir nada.
     * @param array $sheet   resultado de sheetMap()
     * @param array $solo    productos fuera de la hoja: [SKU => stock actual]
     * @param array $cuts    [clave exacta => cut_at 'Y-m-d H:i:s'] de la última carga aplicada por código
     * @return array{rows: array, missing: array} status: cambio | igual | revisar
     */
    public static function plan(string $source, array $items, string $cut, array $sheet, array $solo = [], array $cuts = []): array
    {
        $targets = [];
        foreach ($sheet as $sku => $s) $targets[] = ['sku' => (string) $sku, 'in_sheet' => 1, 'stock' => $s['stock'], 'price' => $s['price'], 'count' => $s['count']];
        foreach ($solo as $sku => $stock) $targets[] = ['sku' => (string) $sku, 'in_sheet' => 0, 'stock' => $stock, 'price' => null, 'count' => 1];
        $keys = [];
        foreach ($targets as $t) $keys[InventoryImport::exactKey($t['sku'])] = ($keys[InventoryImport::exactKey($t['sku'])] ?? 0) + $t['count'];

        $rows = [];
        $add = function (array $t, array $item, string $status, ?int $new, string $note) use (&$rows) {
            $rows[] = ['sku' => $t['sku'], 'file_code' => $item['code'], 'in_sheet' => $t['in_sheet'], 'status' => $status,
                'old_stock' => $t['stock'], 'new_stock' => $new, 'old_price' => $t['price'], 'new_price' => $t['price'], 'sys_price' => null, 'note' => $note];
        };
        $none = ['sku' => '', 'in_sheet' => 1, 'stock' => null, 'price' => null];

        // El mismo código varias veces en el archivo: si no coinciden, a revisión (no se suma ni se escoge)
        $groups = [];
        foreach ($items as $it) $groups[InventoryImport::exactKey($it['code'])][] = $it;
        $unique = [];
        foreach ($groups as $g) {
            if (count(array_unique(array_map(fn($i) => var_export([$i['stock'], $i['price']], true), $g))) > 1) {
                $add(['sku' => $g[0]['code']] + $none, $g[0], 'revisar', null, 'Repetido en el archivo con datos distintos');
                continue;
            }
            $unique[] = $g[0];
        }

        $m = InventoryImport::matchItems($unique, $targets);
        foreach ($m['ambiguous'] as $it) $add(['sku' => $it['code']] + $none, $it, 'revisar', null, 'Código ambiguo: se parece a varias referencias');
        foreach ($m['assigned'] as $i => $its) {
            $t = $targets[$i];
            $it = $its[0];
            $key = InventoryImport::exactKey($t['sku']);
            if ($keys[$key] > 1) { $add($t, $it, 'revisar', null, 'Código repetido en la Hoja master'); continue; }
            if (count(array_unique(array_map(fn($x) => var_export([$x['stock'], $x['price']], true), $its))) > 1) { $add($t, $it, 'revisar', null, 'Varias filas del archivo caen en este código'); continue; }
            if ($it['stock'] === null) { $add($t, $it, 'revisar', null, 'Stock vacío o ilegible en el archivo'); continue; }
            $new = max(0, $it['stock']);
            $last = $cuts[$key] ?? null;
            if ($last !== null && ($cut < $last || ($cut === $last && $new !== $t['stock']))) {
                $add($t, $it, 'revisar', $new, 'Ya se aplicó un corte igual o más reciente (' . substr($last, 0, 16) . ')');
                continue;
            }
            $add($t, $it, 'igual', $new, $it['stock'] < 0 ? 'Negativo en el archivo → 0' : '');
            $row = &$rows[count($rows) - 1];
            if ($source === 'SYS' && ($it['price'] ?? 0) > 0) {
                $row['sys_price'] = $it['price'];
                if ($t['in_sheet'] && ($t['price'] === null || abs($t['price'] - $it['price']) > 0.005)) $row['new_price'] = $it['price'];
            }
            if ($new !== $t['stock'] || $row['new_price'] !== $row['old_price']) $row['status'] = 'cambio';
            unset($row);
        }
        return ['rows' => $rows, 'missing' => $m['missing']];
    }

    /** Vista previa: lee la Hoja master, compara y guarda el plan. No escribe en la hoja ni en los productos. @return int id de la carga */
    public static function preview(PDO $db, array $rows, string $fileName, string $hash, string $cut, string $user): int
    {
        $file = self::detect($rows);
        if (!$file['items']) throw new RuntimeException('El archivo no tiene artículos con código.');
        $st = $db->prepare("SELECT id FROM inventory_loads WHERE file_hash = ? AND status = 'aplicada' LIMIT 1");
        $st->execute([$hash]);
        if ($id = $st->fetchColumn()) return (int) $id; // el mismo archivo ya se aplicó: se muestra ese resultado

        $sheet = self::sheetMap(SheetWriter::read($db)['values']);
        $solo = [];
        foreach ($db->query("SELECT sku, sys_stock FROM products WHERE in_sheet = 0") as $p) {
            if (!isset($sheet[$p['sku']])) $solo[$p['sku']] = $p['sys_stock'] === null ? null : (int) $p['sys_stock'];
        }
        $cuts = [];
        foreach ($db->query("SELECT sku, cut_at FROM inventory_sku_cuts") as $c) $cuts[InventoryImport::exactKey($c['sku'])] = $c['cut_at'];
        $plan = self::plan($file['source'], $file['items'], $cut, $sheet, $solo, $cuts);

        // Solo SYS: códigos con existencias que no están en la Hoja master (botón «Crear»)
        $crear = [];
        if ($file['source'] === 'SYS') {
            $family = [];
            foreach ($sheet as $sku => $_) if (($k = InventoryImport::familyKey((string) $sku)) !== '') $family[$k] ??= (string) $sku;
            $condemned = function_exists('condemnedIndex') ? condemnedIndex($db) : [];
            foreach ($plan['missing'] as $it) {
                if (($it['stock'] ?? 0) <= 0 || ($condemned && isCondemnedCode($it['code'], $condemned))) continue;
                $crear[InventoryImport::exactKey($it['code'])] = ['code' => $it['code'], 'desc' => $it['desc'], 'stock' => $it['stock'], 'price' => $it['price'],
                    'familia' => $family[InventoryImport::familyKey($it['code'])] ?? ''];
            }
        }
        $summary = ['articulos' => count($file['items']), 'no_estan' => count($plan['missing']), 'crear' => array_values($crear),
            'faltan' => array_slice(array_column($plan['missing'], 'code'), 0, 2000)] + $file['skipped'];

        $db->beginTransaction();
        try {
            $db->prepare("INSERT INTO inventory_loads (source, file_name, file_hash, cut_at, created_by, summary) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$file['source'], mb_substr($fileName, 0, 255), $hash, $cut, $user, json_encode($summary, JSON_UNESCAPED_UNICODE)]);
            $id = (int) $db->lastInsertId();
            $cols = ['sku', 'file_code', 'in_sheet', 'status', 'old_stock', 'new_stock', 'old_price', 'new_price', 'sys_price', 'note'];
            $ins = $db->prepare("INSERT INTO inventory_load_rows (load_id, " . implode(', ', $cols) . ") VALUES (?" . str_repeat(', ?', count($cols)) . ")");
            foreach ($plan['rows'] as $r) {
                $r['sku'] = mb_substr($r['sku'], 0, 100);
                $r['file_code'] = mb_substr($r['file_code'], 0, 100);
                $ins->execute(array_merge([$id], array_map(fn($c) => $r[$c], $cols)));
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $id;
    }

    /**
     * Aplica una carga revisada. Si la Hoja master cambió desde la vista previa, no escribe nada y devuelve las diferencias.
     * @return array{ok:bool, diffs:string[], applied:int}
     */
    public static function apply(PDO $db, int $id): array
    {
        if (!acquireSyncLock($db)) throw new RuntimeException(SYNC_BUSY_MESSAGE);
        $load = self::load($db, $id);
        if (!in_array($load['status'], ['revision', 'incompleta'], true)) throw new RuntimeException('Esta carga ya se aplicó o se revirtió.');
        $st = $db->prepare("SELECT * FROM inventory_load_rows WHERE load_id = ? AND status <> 'revisar' AND applied = 0");
        $st->execute([$id]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $cuts = $db->query("SELECT sku, cut_at, load_id FROM inventory_sku_cuts")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $sheet = self::sheetMap(SheetWriter::read($db)['values']);

        $diffs = [];
        $write = ['STOCK' => [], 'PRICE' => []];
        foreach ($rows as $r) {
            $sku = $r['sku'];
            if (isset($cuts[$sku]) && $cuts[$sku]['cut_at'] > $load['cut_at']) { $diffs[] = "$sku: se aplicó un corte más reciente"; continue; }
            if (!$r['in_sheet']) continue;
            $now = $sheet[$sku] ?? null;
            if (!$now || $now['count'] > 1) { $diffs[] = "$sku: ya no está (o quedó repetido) en la Hoja master"; continue; }
            // «ya tiene el valor nuevo» se acepta: es un reintento tras un corte a mitad de camino
            $stock = self::int($r['new_stock']);
            if ($now['stock'] !== self::int($r['old_stock']) && $now['stock'] !== $stock) $diffs[] = "$sku: stock era " . self::show($r['old_stock']) . ' y ahora es ' . self::show($now['stock']);
            elseif ($now['stock'] !== $stock) $write['STOCK'][$sku] = $stock;
            if (!self::same($r['new_price'], $r['old_price'])) {
                if (!self::same($now['price'], $r['old_price']) && !self::same($now['price'], $r['new_price'])) $diffs[] = "$sku: el precio cambió en la Hoja master";
                elseif (!self::same($now['price'], $r['new_price'])) $write['PRICE'][$sku] = (float) $r['new_price'];
            }
        }
        if ($diffs) return ['ok' => false, 'diffs' => $diffs, 'applied' => 0];

        $write = array_filter($write);
        if ($write) {
            SheetWriter::writeColumns($db, $write);
            $sheet = self::sheetMap(SheetWriter::read($db)['values']); // releer: solo cuenta lo que la hoja confirma
        }
        $done = [];
        foreach ($rows as $r) {
            $now = $sheet[$r['sku']] ?? null;
            if (!$r['in_sheet'] || ($now && $now['stock'] === self::int($r['new_stock']) && (self::same($r['new_price'], $r['old_price']) || self::same($now['price'], $r['new_price'])))) $done[] = $r;
            else $diffs[] = "{$r['sku']}: la Hoja master no confirmó el cambio";
        }

        $db->beginTransaction();
        try {
            $old = $db->prepare("SELECT sys_price, sys_stock FROM products WHERE sku = ?");
            $mark = $db->prepare("UPDATE inventory_load_rows SET applied = 1, old_sys_price = ?, old_sys_stock = ?, prev_cut_at = ?, prev_cut_load = ? WHERE id = ?");
            $cutSet = $db->prepare("REPLACE INTO inventory_sku_cuts (sku, cut_at, load_id) VALUES (?, ?, ?)");
            foreach ($done as $r) {
                $old->execute([$r['sku']]);
                $p = $old->fetch(PDO::FETCH_ASSOC) ?: ['sys_price' => null, 'sys_stock' => null];
                if ($r['in_sheet']) $db->prepare("UPDATE products SET stock = ?, sheet_hash = NULL WHERE sku = ?")->execute([self::int($r['new_stock']), $r['sku']]);
                // Solo Drive: su stock público es sys_stock. SYS guarda además su precio (precio público = Precio SYS × multiplicador)
                if ($load['source'] === 'SYS') $db->prepare("UPDATE products SET sys_stock = ?, sys_price = COALESCE(?, sys_price), sys_at = NOW() WHERE sku = ?")->execute([self::int($r['new_stock']), $r['sys_price'], $r['sku']]);
                elseif (!$r['in_sheet']) $db->prepare("UPDATE products SET sys_stock = ? WHERE sku = ?")->execute([self::int($r['new_stock']), $r['sku']]);
                $mark->execute([$p['sys_price'], $p['sys_stock'], $cuts[$r['sku']]['cut_at'] ?? null, $cuts[$r['sku']]['load_id'] ?? null, $r['id']]);
                $cutSet->execute([$r['sku'], $load['cut_at'], $id]);
            }
            $db->prepare("UPDATE inventory_loads SET status = ?, applied_at = NOW() WHERE id = ?")->execute([$diffs ? 'incompleta' : 'aplicada', $id]);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        if ($load['source'] === 'SYS') recomputePublicPrices($db);
        return ['ok' => !$diffs, 'diffs' => $diffs, 'applied' => count($done)];
    }

    /**
     * Devuelve los valores anteriores de una carga, solo donde nadie los cambió después.
     * @return array{reverted:int, skipped:string[]}
     */
    public static function revert(PDO $db, int $id): array
    {
        if (!acquireSyncLock($db)) throw new RuntimeException(SYNC_BUSY_MESSAGE);
        $load = self::load($db, $id);
        if (!in_array($load['status'], ['aplicada', 'incompleta', 'parcial'], true)) throw new RuntimeException('Esta carga no se puede revertir.');
        $st = $db->prepare("SELECT * FROM inventory_load_rows WHERE load_id = ? AND applied = 1");
        $st->execute([$id]);
        $cuts = $db->query("SELECT sku, load_id FROM inventory_sku_cuts")->fetchAll(PDO::FETCH_KEY_PAIR);
        $sheet = self::sheetMap(SheetWriter::read($db)['values']);

        $todo = $skipped = [];
        $write = ['STOCK' => [], 'PRICE' => []];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sku = $r['sku'];
            if ((int) ($cuts[$sku] ?? 0) !== $id) { $skipped[] = "$sku: una carga posterior lo cambió"; continue; }
            if ($r['in_sheet']) {
                $now = $sheet[$sku] ?? null;
                if (!$now || $now['count'] > 1 || $now['stock'] !== self::int($r['new_stock']) || (!self::same($r['new_price'], $r['old_price']) && !self::same($now['price'], $r['new_price']))) {
                    $skipped[] = "$sku: la Hoja master cambió después de la carga";
                    continue;
                }
                if (self::int($r['old_stock']) !== self::int($r['new_stock'])) $write['STOCK'][$sku] = self::int($r['old_stock']) ?? '';
                if (!self::same($r['new_price'], $r['old_price'])) $write['PRICE'][$sku] = $r['old_price'] === null ? '' : (float) $r['old_price'];
            }
            $todo[] = $r;
        }
        $write = array_filter($write);
        if ($write) {
            SheetWriter::writeColumns($db, $write);
            $sheet = self::sheetMap(SheetWriter::read($db)['values']);
        }

        $n = 0;
        $db->beginTransaction();
        try {
            foreach ($todo as $r) {
                if ($r['in_sheet'] && ($sheet[$r['sku']]['stock'] ?? null) !== self::int($r['old_stock'])) { $skipped[] = "{$r['sku']}: la Hoja master no confirmó la reversión"; continue; }
                if ($r['in_sheet']) $db->prepare("UPDATE products SET stock = ?, sheet_hash = NULL WHERE sku = ?")->execute([self::int($r['old_stock']), $r['sku']]);
                if ($load['source'] === 'SYS' || !$r['in_sheet']) $db->prepare("UPDATE products SET sys_stock = ?, sys_price = ? WHERE sku = ?")->execute([self::int($r['old_sys_stock']), $r['old_sys_price'], $r['sku']]);
                if ($r['prev_cut_at'] === null) $db->prepare("DELETE FROM inventory_sku_cuts WHERE sku = ?")->execute([$r['sku']]);
                else $db->prepare("UPDATE inventory_sku_cuts SET cut_at = ?, load_id = ? WHERE sku = ?")->execute([$r['prev_cut_at'], $r['prev_cut_load'], $r['sku']]);
                $db->prepare("UPDATE inventory_load_rows SET applied = 0, note = 'Revertido' WHERE id = ?")->execute([$r['id']]);
                $n++;
            }
            // Si algo no se pudo devolver, queda «revertida en parte» y se puede volver a intentar
            $db->prepare("UPDATE inventory_loads SET status = IF((SELECT COUNT(*) FROM inventory_load_rows WHERE load_id = ? AND applied = 1) > 0, 'parcial', 'revertida'), reverted_at = NOW() WHERE id = ?")->execute([$id, $id]);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        if ($load['source'] === 'SYS') recomputePublicPrices($db);
        return ['reverted' => $n, 'skipped' => $skipped];
    }

    public static function load(PDO $db, int $id): array
    {
        $st = $db->prepare("SELECT * FROM inventory_loads WHERE id = ?");
        $st->execute([$id]);
        $load = $st->fetch(PDO::FETCH_ASSOC);
        if (!$load) throw new RuntimeException('No encontré esa carga.');
        return $load;
    }

    private static function int($v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    private static function same($a, $b): bool
    {
        return $a === null || $b === null ? $a === $b : abs((float) $a - (float) $b) < 0.005;
    }

    private static function show($v): string
    {
        return $v === null ? 'vacío' : (string) $v;
    }
}
