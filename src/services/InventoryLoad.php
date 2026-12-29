<?php
/**
 * Carga de inventario SYS o KYTE (Admin → Inventario). Plan docs/PLAN_UNIFICACION_KINO.md, fase 1.
 * Orden: comparar (no escribe) → aplicar: releer la Hoja master → escribir → releer → solo entonces el visor.
 * Reglas: la Hoja master es la única fuente de existencias; vacío ≠ 0 («Por revisar»); negativo → 0; gana el corte más
 * reciente; cada variante va sola. Fase 1: SOLO stock, ningún precio.
 * Estados: revision (por revisar) → escribiendo → aplicada (Hoja master y visor) | pendiente (en la Hoja master, falta en el
 * visor) | incompleta; revertida | parcial (revertida en parte); descartada.
 * Fila applied: 0 sin confirmar · 1 de esta carga · 2 ya estaba (no se sabe quién) · 3 enviada por esta carga pero la Hoja
 * master quedó ambigua (repetido o fórmula): no cuenta como aplicada ni registra corte hasta revalidarla.
 */
require_once __DIR__ . '/InventoryImport.php';
require_once __DIR__ . '/MasterSheet.php';
require_once __DIR__ . '/SheetWriter.php';

class InventoryLoad
{
    private const NOT_IN_VISOR = 'En la Hoja master; falta en el visor: sincroniza la hoja';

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
                    $items[] = ['line' => $ri + 1, 'code' => $code, 'desc' => $name, 'stock' => MasterSheet::stockValue((string) ($r[$h['stock actual']] ?? ''))];
                }
                return ['source' => 'KYTE', 'items' => $items, 'skipped' => $skipped];
            }
            if (isset($h['articulo']) && preg_grep('/^exist/', array_keys($h))) {
                $items = array_map(fn($i) => ['code' => $i['code'], 'desc' => $i['desc'], 'stock' => MasterSheet::stockValue($i['stock_raw'])], InventoryImport::parseItems($rows)['items']);
                return ['source' => 'SYS', 'items' => $items, 'skipped' => []];
            }
        }
        throw new RuntimeException('No reconozco el archivo: debe ser el de SYS (Artículo, Exist. unidades) o el de productos de KYTE (Nombre*, Código, Stock actual).');
    }

    /** Valores de la Hoja master (render FORMULA) → [SKU tal como está => {stock:?int, raw, formula, row, col, count, price}] */
    public static function sheetMap(array $values): array
    {
        $head = array_map(fn($x) => strtoupper(trim((string) $x)), $values[0] ?? []);
        $col = [];
        foreach (['SKU', 'STOCK'] as $need) {
            $found = array_keys($head, $need, true);
            if (count($found) !== 1) throw new RuntimeException("La Hoja master debe tener una sola columna {$need}.");
            $col[$need] = $found[0];
        }
        $price = array_keys($head, 'PRICE', true); // solo la usa el envío a Shopify; sin columna única = sin precio
        $map = $times = [];
        foreach ($values as $i => $r) {
            $sku = trim((string) ($r[$col['SKU']] ?? ''));
            if (!$i || $sku === '') continue;
            $raw = $r[$col['STOCK']] ?? '';
            $formula = is_string($raw) && str_starts_with($raw, '=');
            $map[$sku] = ['stock' => $formula ? null : MasterSheet::stockValue((string) $raw), 'raw' => $raw, 'formula' => $formula,
                'row' => $i, 'col' => $col['STOCK'], 'price' => count($price) === 1 ? ($r[$price[0]] ?? '') : null];
            $k = InventoryImport::exactKey($sku);
            $times[$k] = ($times[$k] ?? 0) + 1;
        }
        // repetido = mismo código sin contar mayúsculas ni espacios
        foreach ($map as $sku => &$row) $row['count'] = $times[InventoryImport::exactKey((string) $sku)];
        unset($row);
        if (!$map) throw new RuntimeException('La Hoja master llegó sin filas: no se hace nada.');
        return $map;
    }

    /**
     * Cruce sin escribir nada. Solo referencias de la Hoja master.
     * @param array $sheet resultado de sheetMap()
     * @param array $cuts  [clave exacta => cut_at 'Y-m-d H:i:s'] de la última carga aplicada por código
     * @return array{rows: array, missing: array} status: cambio | igual | revisar
     */
    public static function plan(array $items, string $cut, array $sheet, array $cuts = [], array $holds = []): array
    {
        $targets = [];
        foreach ($sheet as $sku => $s) $targets[] = ['sku' => (string) $sku] + $s;
        $rows = [];
        $add = function (?array $t, array $item, string $status, ?int $new, string $note) use (&$rows) {
            $rows[] = ['sku' => $t['sku'] ?? $item['code'], 'file_code' => $item['code'], 'status' => $status, 'old_stock' => $t['stock'] ?? null,
                'new_stock' => $new, 'old_raw' => json_encode($t['raw'] ?? '', JSON_UNESCAPED_UNICODE), 'note' => $note];
        };

        // El mismo código varias veces en el archivo: si no coinciden, a revisión (no se suma ni se escoge)
        $groups = [];
        foreach ($items as $it) $groups[InventoryImport::exactKey($it['code'])][] = $it;
        $unique = [];
        foreach ($groups as $g) {
            if (count($g) > 1) { $add(null, $g[0], 'revisar', null, 'Código repetido en el archivo'); continue; }
            $unique[] = $g[0];
        }

        $m = InventoryImport::matchItems($unique, $targets);
        foreach ($m['ambiguous'] as $it) $add(null, $it, 'revisar', null, 'Código ambiguo: se parece a varias referencias');
        foreach ($m['assigned'] as $i => $its) {
            $t = $targets[$i];
            $it = $its[0];
            $key = InventoryImport::exactKey($t['sku']);
            if ($t['count'] > 1) { $add($t, $it, 'revisar', null, 'Código repetido en la Hoja master'); continue; }
            if (count($its) > 1) { $add($t, $it, 'revisar', null, 'Varias filas del archivo caen en este código'); continue; }
            if ($t['formula']) { $add($t, $it, 'revisar', null, 'La celda STOCK de la Hoja master tiene una fórmula'); continue; }
            if ($it['stock'] === null) { $add($t, $it, 'revisar', null, 'Stock vacío o ilegible en el archivo'); continue; }
            // Conteo físico: solo el SKU escrito exactamente igual (sin mayúsculas, espacios ni parecidos)
            if (array_key_exists('expect', $it) && $t['sku'] !== (string) $it['code']) {
                $add($t, $it, 'revisar', null, "El código de la Hoja master ({$t['sku']}) no es exactamente {$it['code']}: corregir antes de aplicar");
                continue;
            }
            // Conteo físico: la Hoja master debe seguir con la cantidad que tenía al empezar a contar ese código
            if (array_key_exists('expect', $it) && $t['stock'] !== $it['expect']) {
                $add($t, $it, 'revisar', null, 'La Hoja master tiene ' . self::show($t['stock']) . ' y al empezar el conteo tenía ' . self::show($it['expect']) . ': volver a contar');
                continue;
            }
            $new = max(0, $it['stock']);
            $last = $cuts[$key] ?? null;
            if ($last !== null && ($cut < $last || ($cut === $last && $new !== $t['stock']))) {
                $add($t, $it, 'revisar', $new, 'Ya se aplicó un corte igual o más reciente (' . substr($last, 0, 16) . ')');
                continue;
            }
            $hold = $holds[$key] ?? null;
            if ($hold && $cut > $hold['cut_at'] && $new !== $hold['qty']) {
                $add($t, $it, 'revisar', $new, "Conteo físico #{$hold['count']} aprobado dejó {$hold['qty']}: conciliar con SYS antes de cambiarlo");
                continue;
            }
            $add($t, $it, $new === $t['stock'] ? 'igual' : 'cambio', $new, $it['stock'] < 0 ? 'Negativo en el archivo → 0' : '');
        }
        return ['rows' => $rows, 'missing' => $m['missing']];
    }

    /** Vista previa: lee la Hoja master, compara y guarda el plan. No escribe en la hoja ni en los productos. @return int id de la carga */
    public static function preview(PDO $db, array $rows, string $fileName, string $hash, string $cut, string $user): int
    {
        $file = self::detect($rows);
        if (!$file['items']) throw new RuntimeException('El archivo no tiene artículos con código.');
        return self::previewItems($db, $file, $fileName, $hash, $cut, $user);
    }

    /**
     * Vista previa a partir de artículos ya leídos. La usan el archivo (SYS/KYTE) y el conteo físico aprobado (CONT, fase 2).
     * @param array{source:string, items:array, skipped?:array} $file
     */
    public static function previewItems(PDO $db, array $file, string $fileName, string $hash, string $cut, string $user, ?callable $inside = null): int
    {
        $file += ['skipped' => []];
        self::lock($db);
        if ($id = self::usedBy($db, $hash)) return $id; // el mismo archivo ya está aplicado: se muestra ese resultado

        $sheet = self::sheetMap(SheetWriter::read($db, 'FORMULA')['values']);
        $cuts = self::lastCuts($db);
        // Conteos aprobados sin conciliar: un SYS posterior que diga otra cosa queda «por revisar» (plan v1.1, §3 paso 5)
        $holds = $file['source'] === 'SYS' ? self::countHolds($db) : [];
        $plan = self::plan($file['items'], $cut, $sheet, $cuts, $holds);

        // Solo SYS: códigos con existencias que no están en la Hoja master (botón «Crear», sin precio)
        $crear = [];
        if ($file['source'] === 'SYS') {
            $family = [];
            foreach ($sheet as $sku => $_) if (($k = InventoryImport::familyKey((string) $sku)) !== '') $family[$k] ??= (string) $sku;
            $condemned = function_exists('condemnedIndex') ? condemnedIndex($db) : [];
            foreach ($plan['missing'] as $it) {
                if (($it['stock'] ?? 0) <= 0 || ($condemned && isCondemnedCode($it['code'], $condemned))) continue;
                $crear[InventoryImport::exactKey($it['code'])] = ['code' => $it['code'], 'desc' => $it['desc'], 'stock' => $it['stock'], 'price' => null,
                    'familia' => $family[InventoryImport::familyKey($it['code'])] ?? ''];
            }
        }
        $summary = ['articulos' => count($file['items']), 'no_estan' => count($plan['missing']), 'crear' => array_values($crear),
            'faltan' => array_slice(array_column($plan['missing'], 'code'), 0, 2000)] + $file['skipped'];

        $db->beginTransaction();
        try {
            // Solo la vista previa más nueva de un archivo se puede aplicar
            $db->prepare("UPDATE inventory_loads SET status = 'descartada' WHERE file_hash = ? AND status = 'revision'")->execute([$hash]);
            $db->prepare("INSERT INTO inventory_loads (source, file_name, file_hash, cut_at, created_by, summary) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$file['source'], mb_substr($fileName, 0, 255), $hash, $cut, $user, json_encode($summary, JSON_UNESCAPED_UNICODE)]);
            $id = (int) $db->lastInsertId();
            $cols = ['sku', 'file_code', 'status', 'old_stock', 'new_stock', 'old_raw', 'note'];
            $ins = $db->prepare("INSERT INTO inventory_load_rows (load_id, " . implode(', ', $cols) . ") VALUES (?" . str_repeat(', ?', count($cols)) . ")");
            foreach ($plan['rows'] as $r) {
                $r['sku'] = mb_substr($r['sku'], 0, 100);
                $r['file_code'] = mb_substr($r['file_code'], 0, 100);
                if (mb_strlen($r['old_raw']) > 255) { $r['status'] = 'revisar'; $r['old_raw'] = '""'; $r['note'] = 'Texto demasiado largo en STOCK'; }
                $ins->execute(array_merge([$id], array_map(fn($c) => $r[$c], $cols)));
            }
            // Lo que el llamador necesita guardar junto con la carga (aprobación del conteo): todo o nada
            if ($inside) $inside($id, $plan['rows']);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $id;
    }

    /**
     * Aplica una carga revisada. Si la Hoja master cambió desde la vista previa, no escribe nada y devuelve las diferencias.
     * @return array{ok:bool, diffs:string[], applied:int, missing:string[]} missing = escritos en la hoja que no están en el visor
     */
    public static function apply(PDO $db, int $id): array
    {
        self::lock($db);
        $load = self::load($db, $id);
        self::assertCanApply($load['source']);
        if (!in_array($load['status'], ['revision', 'escribiendo', 'incompleta'], true)) throw new RuntimeException('Esta vista previa ya no está vigente (se aplicó, se revirtió o hay una más nueva).');
        if (($other = self::usedBy($db, $load['file_hash'])) && $other !== $id) throw new RuntimeException("Este archivo ya se aplicó en la carga #{$other}.");
        $rows = self::rows($db, $id, "status <> 'revisar' AND applied IN (0, 3)");
        if ($load['source'] === 'CONT') { // solo lo efectivamente aprobado: mismo SKU exacto y misma cantidad
            $st = $db->prepare("SELECT sku, approved_qty FROM inventory_count_items WHERE load_id = ? AND decision = 'aprobado'");
            $st->execute([$id]);
            $approved = array_column($st->fetchAll(PDO::FETCH_ASSOC), 'approved_qty', 'sku');
            $rows = array_values(array_filter($rows, fn($r) => isset($approved[$r['sku']]) && (int) $approved[$r['sku']] === self::int($r['new_stock'])));
            if (!$rows) throw new RuntimeException('Esta carga de conteo no tiene códigos aprobados para aplicar.');
        }
        $cuts = self::cuts($db);                  // confirmados: son los que se guardan para poder revertir
        $guard = self::withPending($db, $cuts);   // y además lo pendiente de otras cargas: no se pisa con algo más viejo
        $holds = $load['source'] === 'SYS' ? self::countHolds($db) : [];

        $sent = [];      // [id de fila => true] celdas que van en el envío
        $marked = false;
        $posted = false; // ¿llegó a salir el envío?
        $build = function (array $values) use ($rows, $guard, $holds, $load, $id, &$sent) {
            $sheet = self::sheetMap($values);
            $diffs = $cells = $sent = [];
            foreach ($rows as $r) {
                $sku = $r['sku'];
                $now = $sheet[$sku] ?? null;
                $new = self::int($r['new_stock']);
                $last = $guard[InventoryImport::exactKey($sku)] ?? null;
                $hold = $holds[InventoryImport::exactKey($sku)] ?? null;
                if ($last && $last['cut_at'] > $load['cut_at']) $diffs[] = "$sku: se aplicó un corte más reciente";
                elseif ($hold && $load['cut_at'] > $hold['cut_at'] && $new !== $hold['qty']) $diffs[] = "$sku: el conteo físico #{$hold['count']} dejó {$hold['qty']}; conciliar antes de aplicar SYS";
                elseif (!$now || $now['count'] > 1 || $now['formula']) $diffs[] = "$sku: ya no está, quedó repetido o tiene fórmula en la Hoja master";
                elseif ($last && $last['cut_at'] === $load['cut_at'] && (int) $last['load_id'] !== $id && $now['stock'] !== $new) $diffs[] = "$sku: otra carga con la misma fecha de corte dejó otra cantidad";
                elseif ($now['stock'] === $new && ($r['intent'] || self::int($r['old_stock']) === $new)) continue; // ya está (reintento o sin cambio)
                elseif (self::raw($now['raw']) !== $r['old_raw']) $diffs[] = "$sku: stock era " . self::show($r['old_stock']) . ' y ahora es ' . self::show($now['stock']);
                else { $cells[] = [$now['row'], $now['col'], $new]; $sent[$r['id']] = true; }
            }
            return ['diffs' => $diffs, 'cells' => $cells];
        };
        $restore = function (array $list, string $status) use ($db, $id) {
            $undo = $db->prepare("UPDATE inventory_load_rows SET intent = ? WHERE id = ?");
            foreach ($list as $r) $undo->execute([$r['intent'], $r['id']]);
            $db->prepare("UPDATE inventory_loads SET status = ? WHERE id = ?")->execute([$status, $id]);
        };
        $error = null;
        try {
            $write = SheetWriter::writeChecked($db, $build, 'antes-de-carga-' . $id, true, function () use ($db, $id, $rows, $cuts, &$marked) {
                // Constancia ANTES de enviar: si algo se cae a mitad de camino, se sabe qué se intentó
                $db->beginTransaction();
                $mark = $db->prepare("UPDATE inventory_load_rows SET intent = 1, prev_cut_at = ?, prev_cut_load = ? WHERE id = ? AND intent = 0");
                foreach ($rows as $r) {
                    $last = $cuts[InventoryImport::exactKey($r['sku'])] ?? null;
                    $mark->execute([$last['cut_at'] ?? null, $last['load_id'] ?? null, $r['id']]);
                }
                $db->prepare("UPDATE inventory_loads SET status = 'escribiendo' WHERE id = ?")->execute([$id]);
                $db->commit();
                $marked = true;
            }, fn() => $restore($rows, $load['status']), function () use (&$posted) { $posted = true; });
            if ($write['diffs']) return ['ok' => false, 'diffs' => $write['diffs'], 'applied' => 0, 'missing' => []];
        } catch (Throwable $e) {
            if (!$posted) { // no salió nada: la carga queda como estaba y no hay nada que revertir
                if ($db->inTransaction()) $db->rollBack();
                if ($marked) $restore($rows, $load['status']);
                throw $e;
            }
            $error = $e->getMessage();
        }

        // Releer de inmediato, haya fallado o no el envío: solo cuenta lo que la hoja confirma ahora
        $sheet = self::sheetMap(SheetWriter::read($db, 'FORMULA')['values']);
        $diffs = $error === null ? [] : ["El envío falló: $error"];
        $untouched = $missing = $confirmed = [];
        $done = 0;
        $doubt = false; // quedó algo ambiguo: la carga no vuelve a «por revisar»
        $db->beginTransaction();
        try {
            $stock = $db->prepare("UPDATE products SET stock = ?, sheet_hash = NULL WHERE sku = ? AND in_sheet = 1");
            $mark = $db->prepare("UPDATE inventory_load_rows SET applied = ?, note = ? WHERE id = ?");
            $inVisor = $db->prepare("SELECT 1 FROM products WHERE sku = ? AND in_sheet = 1 LIMIT 1");
            $cutSet = $db->prepare("REPLACE INTO inventory_sku_cuts (sku, cut_at, load_id) VALUES (?, ?, ?)");
            foreach ($rows as $r) {
                $now = $sheet[$r['sku']] ?? null;
                // Solo es «de esta carga» lo que iba en un envío que Google confirmó (ahora o en un intento anterior)
                $ours = ($error === null && isset($sent[$r['id']])) || (int) $r['applied'] === 3;
                // Se valida ANTES de dar la fila por aplicada: ni marca, ni corte, ni visor mientras sea ambigua
                if ($now && ($now['count'] > 1 || $now['formula'])) {
                    $doubt = true;
                    if ($ours) $mark->execute([3, 'Enviada a la Hoja master; pendiente: código repetido o fórmula', $r['id']]);
                    $diffs[] = "{$r['sku']}: quedó repetido (o con fórmula) en la Hoja master. Corrígelo y vuelve a «Aplicar»; el visor no se cambió";
                    continue;
                }
                if (($now['stock'] ?? null) !== self::int($r['new_stock'])) {
                    if ($error === null) $diffs[] = "{$r['sku']}: la Hoja master no confirmó el cambio";
                    else $untouched[] = $r;
                    continue;
                }
                $owner = $ours || self::int($r['old_stock']) === self::int($r['new_stock']) ? 1 : 2; // 2 = no se puede asegurar quién lo puso
                $inVisor->execute([$r['sku']]);
                $found = (bool) $inVisor->fetchColumn();
                if ($found) $stock->execute([self::int($r['new_stock']), $r['sku']]);
                else $missing[] = $r['sku'];
                $mark->execute([$owner, $found ? '' : self::NOT_IN_VISOR, $r['id']]);
                $cutSet->execute([InventoryImport::exactKey($r['sku']), $load['cut_at'], $id]);
                $confirmed[] = $r;
                $done++;
            }
            // SYS confirmado en la Hoja master con la misma cantidad del conteo = SYS ya lo incorporó: se concilia (nunca en la vista previa)
            if ($holds && $confirmed) self::reconcileCounts($db, $confirmed, $holds, $load['cut_at']);
            if ($error !== null && !$done && !$doubt) $restore($untouched, $load['status']);
            else {
                if ($untouched) $restore($untouched, 'incompleta');
                // «pendiente» hasta comprobar (syncState) que todo lo aplicado está en el visor
                $db->prepare("UPDATE inventory_loads SET status = ?, applied_at = NOW() WHERE id = ?")->execute([$diffs ? 'incompleta' : 'pendiente', $id]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        self::syncState($db);
        return ['ok' => !$diffs, 'diffs' => $diffs, 'applied' => $done, 'missing' => $missing];
    }

    /** Pasa a «aplicada» las cargas «pendiente» cuyas referencias ya están todas en el visor y con la cantidad de la carga. */
    public static function syncState(PDO $db): void
    {
        // Sin JOIN con products: sus textos pueden tener otra intercalación (error 1267 de MySQL)
        $st = $db->prepare("SELECT id, sku, new_stock FROM inventory_load_rows WHERE applied > 0 AND note = ?");
        $st->execute([self::NOT_IN_VISOR]);
        $inVisor = $db->prepare("SELECT stock FROM products WHERE sku = ? AND in_sheet = 1 LIMIT 1");
        $clear = $db->prepare("UPDATE inventory_load_rows SET note = '' WHERE id = ?");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $inVisor->execute([$r['sku']]);
            $stock = $inVisor->fetchColumn(); // false = no está; NULL = sin dato (no es 0)
            if ($stock !== false && self::int($stock) === self::int($r['new_stock'])) $clear->execute([$r['id']]);
        }
        $left = $db->prepare("UPDATE inventory_loads l SET l.status = 'aplicada' WHERE l.status = 'pendiente' AND NOT EXISTS (
            SELECT 1 FROM inventory_load_rows r WHERE r.load_id = l.id AND r.applied > 0 AND r.note = ?)");
        $left->execute([self::NOT_IN_VISOR]);
    }

    /**
     * Devuelve las celdas a su contenido anterior exacto, solo las que ESTA carga confirmó haber escrito y nadie cambió después.
     * Lo que no se pueda devolver deja la carga «revertida en parte» y se puede reintentar.
     * @return array{reverted:int, skipped:string[]}
     */
    public static function revert(PDO $db, int $id): array
    {
        self::lock($db);
        $load = self::load($db, $id);
        if (!in_array($load['status'], ['aplicada', 'pendiente', 'incompleta', 'parcial', 'escribiendo'], true)) throw new RuntimeException('Esta carga no se puede revertir.');
        self::assertNotReconciled($db, $id);
        $rows = self::rows($db, $id, '(applied > 0 OR intent = 1)');
        $cuts = self::cuts($db);

        $skipped = $todo = [];
        SheetWriter::writeChecked($db, function (array $values) use ($rows, $cuts, $id, &$skipped, &$todo) {
            $sheet = self::sheetMap($values);
            $skipped = $todo = $cells = [];
            foreach ($rows as $r) {
                $sku = $r['sku'];
                $owner = (int) ($cuts[InventoryImport::exactKey($sku)]['load_id'] ?? 0);
                $now = $sheet[$sku] ?? null;
                if ($owner !== (in_array((int) $r['applied'], [1, 2], true) ? $id : (int) $r['prev_cut_load'])) $skipped[] = "$sku: una carga posterior lo cambió";
                elseif (self::int($r['old_stock']) === self::int($r['new_stock'])) $todo[] = $r; // esta carga no cambió la celda
                elseif (!$now || $now['count'] > 1) $skipped[] = "$sku: ya no está o quedó repetido en la Hoja master";
                elseif (self::raw($now['raw']) === $r['old_raw']) $todo[] = $r; // ya tiene lo anterior
                elseif (!in_array((int) $r['applied'], [1, 3], true)) $skipped[] = "$sku: no se puede asegurar que esta carga escribió la celda (antes " . self::show($r['old_stock']) . ', ahora ' . self::show($now['stock']) . '): revísala a mano';
                elseif ($now['formula'] || $now['stock'] !== self::int($r['new_stock'])) $skipped[] = "$sku: la Hoja master cambió después de la carga";
                else { $todo[] = $r; $cells[] = [$now['row'], $now['col'], json_decode($r['old_raw'], true)]; }
            }
            return ['diffs' => [], 'cells' => $cells];
        }, 'antes-de-revertir-carga-' . $id, false, fn() => null, fn() => null);

        $sheet = self::sheetMap(SheetWriter::read($db, 'FORMULA')['values']);
        $n = 0;
        $db->beginTransaction();
        try {
            foreach ($todo as $r) {
                if (self::int($r['old_stock']) !== self::int($r['new_stock'])) {
                    $now = $sheet[$r['sku']] ?? null;
                    if (!$now || $now['count'] > 1 || self::raw($now['raw']) !== $r['old_raw']) { $skipped[] = "{$r['sku']}: la Hoja master no confirmó la reversión"; continue; }
                    $db->prepare("UPDATE products SET stock = ?, sheet_hash = NULL WHERE sku = ? AND in_sheet = 1")->execute([self::int($r['old_stock']), $r['sku']]);
                }
                if (in_array((int) $r['applied'], [1, 2], true)) { // solo estas registraron corte
                    $key = InventoryImport::exactKey($r['sku']);
                    if ($r['prev_cut_at'] === null) $db->prepare("DELETE FROM inventory_sku_cuts WHERE sku = ?")->execute([$key]);
                    else $db->prepare("UPDATE inventory_sku_cuts SET cut_at = ?, load_id = ? WHERE sku = ?")->execute([$r['prev_cut_at'], $r['prev_cut_load'], $key]);
                }
                $db->prepare("UPDATE inventory_load_rows SET applied = 0, intent = 0, note = 'Revertido' WHERE id = ?")->execute([$r['id']]);
                $n++;
            }
            $db->prepare("UPDATE inventory_loads SET status = IF((SELECT COUNT(*) FROM inventory_load_rows WHERE load_id = ? AND (applied > 0 OR intent = 1)) > 0, 'parcial', 'revertida'), reverted_at = NOW() WHERE id = ?")->execute([$id, $id]);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return ['reverted' => $n, 'skipped' => $skipped];
    }

    /**
     * Fuentes que pueden escribir STOCK (plan v1.1): SYS y el conteo físico aprobado. KYTE solo compara: se bloquea aquí, en el
     * servidor, también para vistas previas viejas o reintentos. El conteo además pide KINO_CONTEO_APLICAR=1 (tras el piloto).
     */
    public static function canApply(string $source): bool
    {
        return $source === 'SYS' || ($source === 'CONT' && env('KINO_CONTEO_APLICAR', '0') === '1');
    }

    private static function assertCanApply(string $source): void
    {
        if ($source === 'KYTE') throw new RuntimeException('KYTE solo sirve para comparar: no cambia existencias. Usa el archivo de SYS o un conteo aprobado.');
        if (!self::canApply($source)) throw new RuntimeException('Escribir conteos en la Hoja master está apagado (falta KINO_CONTEO_APLICAR=1). El conteo quedó aprobado y en vista previa.');
    }

    /** [clave exacta => {qty, cut_at, count}] de conteos aprobados, ya escritos en la Hoja master y sin conciliar con SYS */
    public static function countHolds(PDO $db): array
    {
        if (!self::hasTable($db, 'inventory_count_items')) return [];
        $out = [];
        $applied = $db->prepare("SELECT applied FROM inventory_load_rows WHERE load_id = ? AND sku = ? ORDER BY id DESC LIMIT 1");
        $items = $db->query("SELECT i.count_id, i.sku, i.approved_qty, i.load_id, c.cut_at FROM inventory_count_items i JOIN inventory_counts c ON c.id = i.count_id
            WHERE i.decision = 'aprobado' AND i.reconciled_at IS NULL AND i.load_id IS NOT NULL");
        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $i) {
            $applied->execute([$i['load_id'], $i['sku']]); // sin JOIN: inventory_load_rows puede tener otra intercalación
            if (!in_array((int) $applied->fetchColumn(), [1, 2], true)) continue;
            $k = InventoryImport::exactKey($i['sku']);
            if (!isset($out[$k]) || $out[$k]['cut_at'] < $i['cut_at']) $out[$k] = ['qty' => (int) $i['approved_qty'], 'cut_at' => $i['cut_at'], 'count' => (int) $i['count_id']];
        }
        return $out;
    }

    /** Filas de un SYS posterior ya confirmadas en la Hoja master con la misma cantidad que el conteo: quedan conciliadas */
    private static function reconcileCounts(PDO $db, array $rows, array $holds, string $cut): void
    {
        $st = $db->prepare("UPDATE inventory_count_items SET reconciled_at = NOW(), reconciled_note = ? WHERE count_id = ? AND sku = ? AND reconciled_at IS NULL");
        foreach ($rows as $r) {
            $h = $holds[InventoryImport::exactKey($r['sku'])] ?? null;
            if ($h && $cut > $h['cut_at'] && self::int($r['new_stock']) === $h['qty']) {
                $st->execute(['SYS con corte ' . substr($cut, 0, 16) . ' trae la misma cantidad', $h['count'], $r['sku']]);
            }
        }
    }

    private static function hasTable(PDO $db, string $table): bool
    {
        try { $db->query("SELECT 1 FROM $table LIMIT 0"); return true; } catch (PDOException $e) { return false; }
    }

    public static function load(PDO $db, int $id): array
    {
        $st = $db->prepare("SELECT * FROM inventory_loads WHERE id = ?");
        $st->execute([$id]);
        $load = $st->fetch(PDO::FETCH_ASSOC);
        if (!$load) throw new RuntimeException('No encontré esa carga.');
        return $load;
    }

    /** Candado obligatorio: el mismo de la sincronización. Sin candado no se toca el inventario. */
    /** Una carga con la que se conciliaron pedidos no se revierte: antes hay que deshacer esas conciliaciones (Vender → Pedidos). */
    private static function assertNotReconciled(PDO $db, int $id): void
    {
        try {
            $s = $db->prepare("SELECT DISTINCT o.number FROM stock_commits c JOIN orders o ON o.id = c.order_id WHERE c.load_id = ? AND c.status = 'conciliado' ORDER BY o.number");
            $s->execute([$id]);
        } catch (PDOException $e) {
            if ($e->getCode() === '42S02') return; // sin tablas de pedidos no hay conciliaciones
            throw $e; // cualquier otra duda: no revertir
        }
        if ($orders = $s->fetchAll(PDO::FETCH_COLUMN)) {
            throw new RuntimeException('No se puede revertir: hay ventas conciliadas con esta carga (' . implode(', ', array_slice($orders, 0, 20)) . '). En Vender → Pedidos usa «Deshacer conciliación» y vuelve a intentar.');
        }
    }

    private static function lock(PDO $db): void
    {
        if ((int) $db->query("SELECT GET_LOCK('vf_sync', 0)")->fetchColumn() !== 1) throw new RuntimeException(SYNC_BUSY_MESSAGE);
    }

    /** Carga que ya tiene aplicado (entera o en parte) este mismo archivo; 0 si ninguna */
    private static function usedBy(PDO $db, string $hash): int
    {
        $st = $db->prepare("SELECT id FROM inventory_loads WHERE file_hash = ? AND status IN ('escribiendo', 'incompleta', 'pendiente', 'aplicada', 'parcial') ORDER BY id LIMIT 1");
        $st->execute([$hash]);
        return (int) $st->fetchColumn();
    }

    private static function rows(PDO $db, int $id, string $where): array
    {
        $st = $db->prepare("SELECT * FROM inventory_load_rows WHERE load_id = ? AND $where");
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** [clave sin mayúsculas ni espacios => último corte aplicado] */
    private static function cuts(PDO $db): array
    {
        $out = [];
        foreach ($db->query("SELECT sku, cut_at, load_id FROM inventory_sku_cuts") as $c) $out[InventoryImport::exactKey($c['sku'])] = $c;
        return $out;
    }

    /** Suma a los cortes confirmados lo que otra carga envió y sigue ambiguo (applied = 3), si es más reciente */
    private static function withPending(PDO $db, array $cuts): array
    {
        foreach ($db->query("SELECT r.sku, l.cut_at, l.id AS load_id FROM inventory_load_rows r JOIN inventory_loads l ON l.id = r.load_id WHERE r.applied = 3") as $p) {
            $k = InventoryImport::exactKey($p['sku']);
            if (!isset($cuts[$k]) || $cuts[$k]['cut_at'] < $p['cut_at']) $cuts[$k] = $p;
        }
        return $cuts;
    }

    /** [clave exacta => 'Y-m-d H:i:s'] del último corte escrito por código, con conteos y envíos ambiguos. Solo lectura. */
    public static function lastCuts(PDO $db): array
    {
        return array_map(fn($c) => $c['cut_at'], self::withPending($db, self::cuts($db)));
    }

    private static function raw($v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE);
    }

    private static function int($v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    private static function show($v): string
    {
        return $v === null ? 'vacío' : (string) $v;
    }
}
