<?php
/**
 * Conteo físico (plan KINO v1.1, fase 2, §3). Capturar NO cambia la Hoja master.
 * Flujo: abrir sesión por zona (responsable + hora de corte) → capturas por estante desde el celular → cerrar →
 * revisión por SKU → el supervisor aprueba (o separa) → se crea una carga «CONT» en Admin → Inventario, que usa el mismo
 * InventoryLoad que SYS: releer la Hoja master, respaldo en Drive, escribir solo STOCK, releer, visor, revertir.
 * Aplicar una carga CONT además pide KINO_CONTEO_APLICAR=1 (tras el piloto). KYTE nunca escribe.
 */
require_once __DIR__ . '/InventoryLocations.php';
require_once __DIR__ . '/InventoryLoad.php';

class InventoryCount
{
    public const MARKS = ['normal' => 'Contado', 'cero' => 'Cero confirmado', 'sin_etiqueta' => 'Sin etiqueta', 'dudosa' => 'Variante dudosa', 'danado' => 'Dañado'];
    private const FOR_REVIEW = ['sin_etiqueta', 'dudosa', 'danado'];

    public static function open(PDO $db, string $zone, string $responsible, string $user): int
    {
        $zone = InventoryLocations::clean($zone);
        $responsible = trim(mb_substr($responsible, 0, 100));
        if ($zone === '' || $responsible === '') throw new DomainException('Escribe la zona y el responsable del conteo.');
        $tz = new DateTimeZone('America/Bogota'); // hora de corte en Colombia
        $db->prepare("INSERT INTO inventory_counts (zone, responsible, cut_at, created_by) VALUES (?, ?, ?, ?)")
            ->execute([$zone, $responsible, (new DateTime('now', $tz))->format('Y-m-d H:i:s'), $user]);
        return (int) $db->lastInsertId();
    }

    public static function get(PDO $db, int $id): array
    {
        $st = $db->prepare("SELECT * FROM inventory_counts WHERE id = ?");
        $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) throw new DomainException('No encontré ese conteo.');
        return $c;
    }

    /**
     * Una captura: unidades de un SKU en un estante. Idempotente por op_id (reconexión o doble toque = una sola captura).
     * Cero solo con mark=cero («Confirmar cero»); las marcas de revisión pueden ir sin cantidad.
     */
    public static function capture(PDO $db, int $countId, string $opId, string $sku, string $location, ?int $qty, string $mark, string $user): array
    {
        $opId = InventoryLocations::opId($opId);
        $prev = $db->prepare("SELECT id, sku, location, qty, mark FROM inventory_count_lines WHERE op_id = ?");
        $prev->execute([$opId]);
        if ($done = $prev->fetch(PDO::FETCH_ASSOC)) return ['ok' => true, 'repetida' => true, 'line' => (int) $done['id']];

        if (!isset(self::MARKS[$mark])) throw new DomainException('Marca desconocida.');
        $location = InventoryLocations::clean($location);
        if ($location === '') throw new DomainException('Escanea o escribe el estante primero.');
        if ($mark === 'cero') $qty = 0;
        elseif ($mark === 'normal') {
            if ($qty === null) throw new DomainException('Escribe las unidades.');
            if ($qty === 0) throw new DomainException('Para registrar cero usa «Confirmar cero».');
        }
        if ($qty !== null && ($qty < 0 || $qty > 100000)) throw new DomainException('Cantidad fuera de rango.');

        $db->beginTransaction();
        try {
            $c = $db->prepare("SELECT status FROM inventory_counts WHERE id = ? FOR UPDATE");
            $c->execute([$countId]);
            $status = $c->fetchColumn();
            if ($status === false) throw new DomainException('No encontré ese conteo.');
            if ($status !== 'abierta') throw new DomainException('Este conteo ya se cerró: abre otro.');
            $p = $db->prepare("SELECT sku, in_sheet, " . stockSql() . " AS stock FROM products WHERE sku = ? LIMIT 1");
            $p->execute([$sku]);
            $prod = $p->fetch(PDO::FETCH_ASSOC);
            if (!$prod) throw new DomainException('Ese código no existe en el visor: déjalo aparte para identificarlo (no se crean productos).');
            $sku = $prod['sku'];

            // Foto del SKU la primera vez que se cuenta en esta sesión: stock y ubicaciones al empezar
            $locs = InventoryLocations::forSkus($db, [$sku])[$sku]['locs'] ?? [];
            $db->prepare("INSERT IGNORE INTO inventory_count_items (count_id, sku, master_at_open, locs_at_open, first_at) VALUES (?, ?, ?, ?, NOW())")
                ->execute([$countId, $sku, $prod['stock'] === null ? null : (int) $prod['stock'], mb_substr(json_encode(array_map(fn($l) => [$l['key'], $l['qty']], $locs), JSON_UNESCAPED_UNICODE), 0, 1000)]);
            $db->prepare("INSERT INTO inventory_count_lines (count_id, op_id, sku, location, loc_key, qty, mark, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$countId, $opId, $sku, $location, InventoryLocations::key($location), $qty, $mark, mb_substr($user, 0, 100)]);
            $line = (int) $db->lastInsertId();
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            if (($e->errorInfo[1] ?? 0) === 1062) return ['ok' => true, 'repetida' => true];
            throw $e;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        return ['ok' => true, 'line' => $line, 'sku' => $sku];
    }

    /** Deshacer una captura (no se borra: queda anulada en el historial) */
    public static function undo(PDO $db, int $countId, int $lineId): void
    {
        $st = $db->prepare("UPDATE inventory_count_lines l JOIN inventory_counts c ON c.id = l.count_id SET l.voided = 1
            WHERE l.id = ? AND l.count_id = ? AND c.status = 'abierta'");
        $st->execute([$lineId, $countId]);
        if (!$st->rowCount()) throw new DomainException('No se pudo deshacer: el conteo ya se cerró o esa captura no existe.');
    }

    public static function close(PDO $db, int $id): void
    {
        $db->prepare("UPDATE inventory_counts SET status = 'revision', closed_at = NOW() WHERE id = ? AND status = 'abierta'")->execute([$id]);
    }

    /**
     * Consolida por SKU (función pura, la usan la pantalla y las pruebas).
     * @param array $lines  capturas no anuladas, en orden: {sku, loc_key, location, qty, mark}
     * @param array $items  [sku => {master_at_open, first_at, decision}]
     * @param array $now    [sku => {stock:?int, in_sheet:bool, locs:[loc_key=>qty], moved_after:bool}]
     * @return array [sku => {total, byLoc:[key=>{location, qty, mark, reads:int[]}], master_open, master_now, diff, blockers:string[], needsReason}]
     */
    public static function consolidate(array $lines, array $items, array $now): array
    {
        $out = [];
        foreach ($lines as $l) {
            $s = &$out[$l['sku']];
            $s['byLoc'][$l['loc_key']]['location'] = $l['location'];
            $s['byLoc'][$l['loc_key']]['qty'] = $l['qty'] === null ? null : (int) $l['qty'];
            $s['byLoc'][$l['loc_key']]['mark'] = $l['mark'];
            $s['byLoc'][$l['loc_key']]['reads'][] = $l['qty'] === null ? null : (int) $l['qty'];
            unset($s);
        }
        foreach ($out as $sku => &$s) {
            $it = $items[$sku] ?? [];
            $n = $now[$sku] ?? ['stock' => null, 'in_sheet' => false, 'locs' => [], 'moved_after' => false];
            $b = [];
            $total = 0;
            foreach ($s['byLoc'] as $l) {
                if (in_array($l['mark'], self::FOR_REVIEW, true)) $b[] = self::MARKS[$l['mark']] . " en {$l['location']}: identificar antes de aprobar";
                elseif ($l['qty'] === null) $b[] = "Sin cantidad en {$l['location']}";
                else $total += $l['qty'];
            }
            // Cobertura: todas las ubicaciones conocidas del SKU deben estar contadas (si no, el total no reemplaza)
            $missing = array_diff(array_keys($n['locs'] ?? []), array_keys($s['byLoc']));
            if ($missing) $b[] = 'Faltan ubicaciones por contar: ' . implode(', ', $missing);
            if (empty($n['in_sheet'])) $b[] = 'No está en la Hoja master: no se puede aplicar';
            $open = $it['master_at_open'] ?? null;
            $open = $open === null ? null : (int) $open;
            if ($open !== ($n['stock'] ?? null)) $b[] = 'La Hoja master cambió durante el conteo (' . self::show($open) . ' → ' . self::show($n['stock'] ?? null) . '): volver a contar';
            if (!empty($n['moved_after'])) $b[] = 'Hubo un traslado de este código durante el conteo: volver a contar';
            if ($open === null) $b[] = 'La Hoja master no tiene cantidad: verificar antes de asignar la primera cifra';
            $diff = $open === null ? null : $total - $open;
            // Con diferencia: cada estante debe tener un segundo conteo que coincida con el anterior
            if ($diff) foreach ($s['byLoc'] as $l) {
                $r = $l['reads'];
                if (count($r) < 2 || $r[count($r) - 1] !== $r[count($r) - 2]) { $b[] = "Diferencia: falta un segundo conteo igual en {$l['location']}"; }
            }
            $s += ['total' => $total, 'master_open' => $open, 'master_now' => $n['stock'] ?? null, 'diff' => $diff, 'blockers' => $b,
                'needsReason' => (bool) $diff, 'decision' => $it['decision'] ?? ''];
        }
        unset($s);
        ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    /** Lee todo lo necesario y consolida */
    public static function review(PDO $db, int $id): array
    {
        $count = self::get($db, $id);
        $st = $db->prepare("SELECT sku, loc_key, location, qty, mark FROM inventory_count_lines WHERE count_id = ? AND voided = 0 ORDER BY id");
        $st->execute([$id]);
        $lines = $st->fetchAll(PDO::FETCH_ASSOC);
        $st = $db->prepare("SELECT * FROM inventory_count_items WHERE count_id = ?");
        $st->execute([$id]);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) $items[$i['sku']] = $i;
        $skus = array_keys($items);
        $now = [];
        if ($skus) {
            $in = implode(',', array_fill(0, count($skus), '?'));
            $p = $db->prepare("SELECT sku, in_sheet, " . stockSql() . " AS stock, name, cover_image_url FROM products WHERE sku IN ($in)");
            $p->execute($skus);
            $prods = [];
            foreach ($p->fetchAll(PDO::FETCH_ASSOC) as $r) $prods[$r['sku']] = $r;
            $locs = InventoryLocations::forSkus($db, $skus);
            $mv = $db->prepare("SELECT 1 FROM inventory_moves WHERE sku = ? AND kind = 'traslado' AND created_at >= ? LIMIT 1");
            foreach ($items as $sku => $i) {
                $mv->execute([$sku, $i['first_at']]);
                $keys = [];
                foreach ($locs[$sku]['locs'] ?? [] as $l) $keys[$l['key']] = $l['qty'];
                $now[$sku] = ['stock' => isset($prods[$sku]) && $prods[$sku]['stock'] !== null ? (int) $prods[$sku]['stock'] : null,
                    'in_sheet' => !empty($prods[$sku]['in_sheet']), 'locs' => $keys, 'moved_after' => (bool) $mv->fetchColumn(),
                    'name' => $prods[$sku]['name'] ?? '', 'cover' => $prods[$sku]['cover_image_url'] ?? ''];
            }
        }
        $rows = self::consolidate($lines, $items, $now);
        foreach ($rows as $sku => &$r) $r += ['name' => $now[$sku]['name'] ?? '', 'cover' => $now[$sku]['cover'] ?? '', 'item' => $items[$sku] ?? []];
        unset($r);
        return ['count' => $count, 'rows' => $rows, 'captures' => count($lines)];
    }

    /**
     * Aprueba los SKU elegidos que no tienen bloqueos. Deja el reparto por estante y crea la carga CONT (vista previa) que
     * escribe la Hoja master con el mismo proceso de SYS. @param array $reasons [sku => motivo] (obligatorio si hay diferencia)
     * @return array{approved:string[], skipped:string[], load:int}
     */
    public static function approve(PDO $db, int $id, array $skus, array $reasons, string $user): array
    {
        $rev = self::review($db, $id);
        if ($rev['count']['status'] === 'abierta') throw new DomainException('Cierra el conteo antes de aprobar (así nadie captura mientras revisas).');
        $ok = $skipped = [];
        $shelves = [];
        foreach (array_keys($rev['rows']) as $s) $shelves[$s] = self::shelves($db, (string) $s); // foto de los estantes revisados
        foreach (array_unique($skus) as $sku) {
            $r = $rev['rows'][$sku] ?? null;
            if (!$r) { $skipped[] = "$sku: no está en este conteo"; continue; }
            if ($r['decision'] !== '') { $skipped[] = "$sku: ya se decidió ({$r['decision']})"; continue; }
            if ($r['blockers']) { $skipped[] = "$sku: " . $r['blockers'][0]; continue; }
            $reason = trim(mb_substr((string) ($reasons[$sku] ?? ''), 0, 500));
            if ($r['needsReason'] && $reason === '') { $skipped[] = "$sku: tiene diferencia y falta el motivo"; continue; }
            $ok[$sku] = $r + ['reason' => $reason, 'shelves' => $shelves[$sku]];
        }
        if (!$ok) return ['approved' => [], 'skipped' => $skipped, 'load' => 0];

        // Carga CONT: mismo cruce que SYS contra la Hoja master leída ahora. «expect» = cantidad que tenía al empezar el conteo
        $items = array_map(fn($sku, $r) => ['code' => (string) $sku, 'desc' => 'Conteo #' . $id, 'stock' => $r['total'], 'expect' => $r['master_open']], array_keys($ok), $ok);
        $hash = hash('sha256', 'conteo-' . $id . '-' . implode('|', array_keys($ok)));
        $approved = [];
        $loadId = 0;
        // Aprobación y carga en UNA transacción: si algo falla, no queda ni la carga ni la decisión
        $record = function (int $newLoad, array $planRows) use ($db, $id, $ok, $user, &$approved, &$skipped) {
            $status = [];
            foreach ($planRows as $p) $status[$p['file_code']] = $p;
            // Bloquea las ubicaciones de estos códigos hasta terminar: un traslado espera, y uno que ya pasó se detecta
            $lock = $db->prepare('SELECT id FROM inventory_locations WHERE sku = ? FOR UPDATE');
            $moved = $db->prepare("SELECT id FROM inventory_moves WHERE sku = ? AND kind = 'traslado' AND created_at >= ? LIMIT 1 LOCK IN SHARE MODE");
            foreach ($ok as $sku => $r) {
                $lock->execute([(string) $sku]);
                $lock->fetchAll();
                $moved->execute([(string) $sku, $r['item']['first_at']]);
                if ($moved->fetchColumn() !== false || self::shelves($db, (string) $sku, true) !== $r['shelves']) {
                    throw new DomainException("$sku: hubo un traslado o cambio de estante mientras se aprobaba. No se aprobó nada: volver a contar.");
                }
            }
            $mark = $db->prepare("UPDATE inventory_count_items SET decision = 'aprobado', approved_qty = ?, reason = ?, decided_by = ?, decided_at = NOW(), load_id = ? WHERE count_id = ? AND sku = ? AND decision = ''");
            foreach ($ok as $sku => $r) {
                $p = $status[(string) $sku] ?? null;
                if (!$p || $p['status'] === 'revisar') { $skipped[] = "$sku: " . ($p['note'] ?? 'no está en la Hoja master'); continue; }
                $mark->execute([$r['total'], $r['reason'], $user, $newLoad, $id, $sku]);
                // La condición decision = '' con bloqueo de fila: solo una de dos aprobaciones simultáneas pasa
                if ($mark->rowCount() !== 1) throw new DomainException("$sku: otra persona ya decidió este código. No se aprobó nada: recarga la revisión.");
                InventoryLocations::setCounted($db, (string) $sku, $r['byLoc'], $user);
                InventoryLocations::log($db, 'aprobado', (string) $sku, '', '', $r['total'],
                    "Conteo #{$id}: Master " . self::show($r['master_open']) . " → contado {$r['total']}" . ($r['reason'] !== '' ? " · {$r['reason']}" : '') . " · carga #{$newLoad}", $user);
                $approved[] = (string) $sku;
            }
            if (!$approved) throw new UnderflowException('nada que aprobar'); // deshace la carga vacía
        };
        try {
            $loadId = InventoryLoad::previewItems($db, ['source' => 'CONT', 'items' => $items], "Conteo #{$id} · {$rev['count']['zone']}", $hash, $rev['count']['cut_at'], $user, $record);
        } catch (UnderflowException $e) {
            return ['approved' => [], 'skipped' => $skipped, 'load' => 0];
        }
        if (!$approved) throw new DomainException('Este conteo ya tiene una carga aplicada para esos códigos: recarga la revisión.');
        return ['approved' => $approved, 'skipped' => $skipped, 'load' => $loadId];
    }

    /** [estante => cantidad] de un código. Con $lock lee lo último confirmado (dentro de la transacción de aprobación) */
    private static function shelves(PDO $db, string $sku, bool $lock = false): array
    {
        if (!$lock) return array_column(InventoryLocations::forSkus($db, [$sku])[$sku]['locs'] ?? [], 'qty', 'key');
        $st = $db->prepare('SELECT location FROM products WHERE sku = ? LOCK IN SHARE MODE');
        $st->execute([$sku]);
        $main = (string) $st->fetchColumn();
        $st = $db->prepare('SELECT loc_key, qty FROM inventory_locations WHERE sku = ? ORDER BY id FOR UPDATE');
        $st->execute([$sku]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) $out[$l['loc_key']] = $l['qty'] === null ? null : (int) $l['qty'];
        $mainKey = $main === '' ? '' : InventoryLocations::key($main);
        if ($mainKey !== '') $out = array_key_exists($mainKey, $out) ? [$mainKey => $out[$mainKey]] + $out : [$mainKey => null] + $out;
        return $out;
    }

    /** Aparta SKU dudosos: no se aplican; quedan para identificar o recontar en otra sesión */
    public static function separate(PDO $db, int $id, array $skus, string $reason, string $user): int
    {
        $reason = trim(mb_substr($reason, 0, 500));
        if ($reason === '') throw new DomainException('Escribe por qué se separa.');
        $st = $db->prepare("UPDATE inventory_count_items SET decision = 'separado', reason = ?, decided_by = ?, decided_at = NOW() WHERE count_id = ? AND sku = ? AND decision = ''");
        $n = 0;
        foreach (array_unique($skus) as $sku) {
            $st->execute([$reason, $user, $id, $sku]);
            if ($st->rowCount()) { $n++; InventoryLocations::log($db, 'separado', (string) $sku, '', '', null, "Conteo #{$id}: $reason", $user); }
        }
        return $n;
    }

    /** El responsable de SYS ajustó (o explicó) la diferencia: el conteo deja de frenar las cargas SYS de ese código */
    public static function reconcile(PDO $db, int $id, string $sku, string $note, string $user): void
    {
        $note = trim(mb_substr($note, 0, 255));
        if ($note === '') throw new DomainException('Escribe cómo se concilió con SYS.');
        $st = $db->prepare("UPDATE inventory_count_items SET reconciled_at = NOW(), reconciled_note = ? WHERE count_id = ? AND sku = ? AND decision = 'aprobado' AND reconciled_at IS NULL");
        $st->execute([$note, $id, $sku]);
        if ($st->rowCount()) InventoryLocations::log($db, 'conciliado', $sku, '', '', null, "Conteo #{$id}: $note", $user);
    }

    /** CSV para descargar: capturas + diferencias (listado para el responsable de SYS). Respaldo del conteo. */
    public static function csv(PDO $db, int $id): string
    {
        $rev = self::review($db, $id);
        $f = fopen('php://temp', 'w+');
        fputcsv($f, ['Conteo', 'Zona', 'Responsable', 'Corte (Colombia)', 'Código', 'Estante', 'Unidades', 'Marca', 'Lecturas', 'Total contado', 'Master al empezar', 'Master ahora', 'Diferencia', 'Decisión', 'Motivo', 'Bloqueos', 'Conciliado SYS']);
        foreach ($rev['rows'] as $sku => $r) foreach ($r['byLoc'] as $l) {
            fputcsv($f, [$id, $rev['count']['zone'], $rev['count']['responsible'], $rev['count']['cut_at'], $sku, $l['location'], $l['qty'], self::MARKS[$l['mark']],
                implode(' / ', array_map(fn($x) => $x ?? '—', $l['reads'])), $r['total'], $r['master_open'], $r['master_now'], $r['diff'], $r['decision'], $r['item']['reason'] ?? '',
                implode(' | ', $r['blockers']), $r['item']['reconciled_at'] ?? '']);
        }
        rewind($f);
        return "\u{FEFF}" . stream_get_contents($f);
    }

    private static function show(?int $v): string
    {
        return $v === null ? 'vacío' : (string) $v;
    }
}
