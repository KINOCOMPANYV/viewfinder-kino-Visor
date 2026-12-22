<?php
/**
 * Ubicaciones por variante (plan KINO v1.1, fase 2). NUNCA cambia STOCK de la Hoja master.
 * - Principal = UBICACION de la Hoja master (products.location); se escribe con el mismo SheetWriter::writeColumns del alistado.
 * - Extra = filas de inventory_locations cuyo estante no es el principal. Una fila por variante y estante (loc_key).
 * - qty por estante = reparto verificado (conteo aprobado o traslado). NULL = sin verificar; nunca se suma a la Hoja master.
 * - Cada operación lleva op_id: si llega dos veces (reintento, doble toque) devuelve el primer resultado sin repetirla.
 * - version por fila: si otra persona la cambió entre que se leyó y se guardó → conflicto, no se pisa.
 */
require_once __DIR__ . '/SheetWriter.php';

class InventoryLocations
{
    public const MAX_EXTRA = 10;

    /** Texto de estante limpio (sin controles, espacios simples, máx. 100) */
    public static function clean(string $loc): string
    {
        $loc = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $loc)));
        if (mb_strlen($loc) > 100) throw new InvalidArgumentException('La ubicación tiene más de 100 caracteres.');
        return $loc;
    }

    /** Clave para comparar estantes: «b-07 », «B-07» y «B 07»… «b-07» y «B-07» son el mismo */
    public static function key(string $loc): string
    {
        return mb_strtoupper(self::clean($loc), 'UTF-8');
    }

    /**
     * Valida un traslado sin tocar nada. @param array $locs [loc_key => qty|null] @return string|null motivo del bloqueo
     */
    public static function transferError(array $locs, string $from, string $to, int $qty): ?string
    {
        if ($qty <= 0) return 'La cantidad a trasladar debe ser mayor que 0.';
        if ($from === '' || $to === '') return 'Elige el estante de origen y el de destino.';
        if ($from === $to) return 'El origen y el destino son el mismo estante.';
        if (!array_key_exists($from, $locs)) return 'El estante de origen no está en este producto.';
        if ($locs[$from] === null) return 'El estante de origen no tiene cantidad verificada: cuenta primero.';
        if ($locs[$from] < $qty) return "Saldo insuficiente: en el origen hay {$locs[$from]}.";
        if (array_key_exists($to, $locs) && $locs[$to] === null) return 'El destino no tiene cantidad verificada: cuenta primero.';
        return null;
    }

    /** «Por distribuir»: Master − suma de estantes, solo si hay algún reparto verificado. null = nada que mostrar */
    public static function undistributed(?int $master, array $qtys): ?int
    {
        $known = array_filter($qtys, fn($q) => $q !== null);
        if ($master === null || !$known) return null;
        if (count($known) < count($qtys)) return null; // reparto incompleto: no se inventan cantidades
        $d = $master - array_sum($known);
        return $d === 0 ? null : $d;
    }

    /** [sku => ['main' => texto, 'locs' => [{id, location, key, qty, counted_at, version, main}]]] */
    public static function forSkus(PDO $db, array $skus): array
    {
        $skus = array_values(array_unique(array_filter($skus, 'strlen')));
        if (!$skus) return [];
        $in = implode(',', array_fill(0, count($skus), '?'));
        $out = [];
        $st = $db->prepare("SELECT sku, location FROM products WHERE sku IN ($in)");
        $st->execute($skus);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $out[$p['sku']] = ['main' => (string) $p['location'], 'locs' => []];
        $st = $db->prepare("SELECT id, sku, location, loc_key, qty, counted_at, version FROM inventory_locations WHERE sku IN ($in) ORDER BY id");
        $st->execute($skus);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sku = self::canonical($out, $r['sku']);
            if ($sku === null) continue;
            $out[$sku]['locs'][] = ['id' => (int) $r['id'], 'location' => $r['location'], 'key' => $r['loc_key'], 'qty' => $r['qty'] === null ? null : (int) $r['qty'],
                'counted_at' => $r['counted_at'], 'version' => (int) $r['version'], 'main' => false];
        }
        foreach ($out as &$p) {
            $mainKey = $p['main'] === '' ? '' : self::key($p['main']);
            $hasMain = false;
            foreach ($p['locs'] as &$l) if ($l['key'] === $mainKey) { $l['main'] = $hasMain = true; $l['location'] = $p['main']; }
            unset($l);
            if (!$hasMain && $mainKey !== '') array_unshift($p['locs'], ['id' => 0, 'location' => $p['main'], 'key' => $mainKey, 'qty' => null, 'counted_at' => null, 'version' => 0, 'main' => true]);
            usort($p['locs'], fn($a, $b) => $b['main'] <=> $a['main']); // principal primero, luego en orden de creación
        }
        return $out;
    }

    /**
     * Cambia la ubicación principal: primero la Hoja master (UBICACION), luego el visor. El saldo del estante viaja con el nombre.
     * @return array resultado para el navegador
     */
    public static function setMain(PDO $db, string $sku, string $loc, string $user, string $opId, string $expected): array
    {
        $loc = self::clean($loc);
        return self::once($db, $opId, 'ubicacion', $sku, function () use ($db, $sku, $loc, $user, $expected) {
            $p = self::product($db, $sku);
            if ((int) $p['in_sheet'] !== 1) throw new DomainException('Ese producto no está en la Hoja master (es «Solo Drive»): no se puede guardar su ubicación principal.');
            $old = (string) $p['location'];
            if ($old === $loc) return ['ok' => true, 'from' => $old, 'to' => $loc];
            if ($old !== $expected) throw new ConflictException("Otra persona cambió la ubicación principal a «{$old}». Revisa y vuelve a guardar.");
            $newKey = $loc === '' ? '' : self::key($loc);
            $oldKey = $old === '' ? '' : self::key($old);
            if ($newKey !== '' && $newKey !== $oldKey && self::row($db, $sku, $newKey)) throw new DomainException("«{$loc}» ya es una ubicación extra de este producto: quítala o traslada su saldo primero.");
            if ($loc === '' && $oldKey !== '' && ($r = self::row($db, $sku, $oldKey)) && (int) $r['qty'] > 0) throw new DomainException('No se puede dejar sin ubicación: ese estante tiene saldo. Trasládalo primero.');
            SheetWriter::writeColumns($db, ['UBICACION' => [$p['sku'] => $loc]]); // lanza si la hoja falla: entonces no se guarda nada
            $db->prepare('UPDATE products SET location = ? WHERE sku = ?')->execute([$loc, $p['sku']]);
            if ($oldKey !== '' && $newKey !== '') {
                $db->prepare('UPDATE inventory_locations SET location = ?, loc_key = ?, version = version + 1, updated_by = ? WHERE sku = ? AND loc_key = ?')
                    ->execute([$loc, $newKey, $user, $p['sku'], $oldKey]);
            }
            return ['ok' => true, 'from' => $old, 'to' => $loc];
        }, $user, fn($r) => [$r['from'] ?? '', $r['to'] ?? '', null]);
    }

    /** Agrega una ubicación extra (sin cantidad: «sin verificar»). */
    public static function addExtra(PDO $db, string $sku, string $loc, string $user, string $opId): array
    {
        $loc = self::clean($loc);
        if ($loc === '') throw new DomainException('Escribe el estante.');
        return self::once($db, $opId, 'extra', $sku, function () use ($db, $sku, $loc, $user) {
            $p = self::product($db, $sku);
            $key = self::key($loc);
            if ((string) $p['location'] !== '' && self::key((string) $p['location']) === $key) throw new DomainException('Ese estante ya es la ubicación principal.');
            if (self::row($db, $p['sku'], $key)) throw new DomainException('Ese estante ya está en este producto.');
            $n = $db->prepare('SELECT COUNT(*) FROM inventory_locations WHERE sku = ?');
            $n->execute([$p['sku']]);
            if ((int) $n->fetchColumn() >= self::MAX_EXTRA + 1) throw new DomainException('Máximo ' . self::MAX_EXTRA . ' ubicaciones extra por producto.');
            $db->prepare('INSERT INTO inventory_locations (sku, location, loc_key, updated_by) VALUES (?, ?, ?, ?)')->execute([$p['sku'], $loc, $key, $user]);
            return ['ok' => true, 'to' => $loc];
        }, $user, fn($r) => ['', $r['to'] ?? '', null]);
    }

    /** Renombra una ubicación extra (corrige el nombre del estante; el saldo se queda con ella). */
    public static function renameExtra(PDO $db, string $sku, string $from, string $to, int $version, string $user, string $opId): array
    {
        $to = self::clean($to);
        if ($to === '') return self::removeExtra($db, $sku, $from, $version, $user, $opId);
        return self::once($db, $opId, 'renombrar', $sku, function () use ($db, $sku, $from, $to, $version, $user) {
            $p = self::product($db, $sku);
            $fromKey = self::key($from);
            $toKey = self::key($to);
            $r = self::row($db, $p['sku'], $fromKey, true);
            if (!$r) throw new ConflictException('Esa ubicación ya no existe: otra persona la cambió.');
            if ((int) $r['version'] !== $version) throw new ConflictException('Otra persona cambió esta ubicación. Revisa y vuelve a guardar.');
            if ($toKey !== $fromKey && (self::row($db, $p['sku'], $toKey) || ((string) $p['location'] !== '' && self::key((string) $p['location']) === $toKey))) {
                throw new DomainException('Ese estante ya está en este producto.');
            }
            $db->prepare('UPDATE inventory_locations SET location = ?, loc_key = ?, version = version + 1, updated_by = ? WHERE id = ?')->execute([$to, $toKey, $user, $r['id']]);
            return ['ok' => true, 'from' => $r['location'], 'to' => $to];
        }, $user, fn($r) => [$r['from'] ?? '', $r['to'] ?? '', null]);
    }

    /** Quita una ubicación extra. Bloqueado si tiene saldo (primero se traslada). */
    public static function removeExtra(PDO $db, string $sku, string $loc, int $version, string $user, string $opId): array
    {
        return self::once($db, $opId, 'quitar', $sku, function () use ($db, $sku, $loc, $version) {
            $p = self::product($db, $sku);
            $r = self::row($db, $p['sku'], self::key($loc), true);
            if (!$r) return ['ok' => true, 'from' => $loc]; // ya no estaba
            if ((int) $r['version'] !== $version) throw new ConflictException('Otra persona cambió esta ubicación. Revisa y vuelve a intentar.');
            if ((int) $r['qty'] > 0) throw new DomainException("No se puede quitar: «{$r['location']}» tiene {$r['qty']} unidades. Trasládalas primero.");
            $db->prepare('DELETE FROM inventory_locations WHERE id = ?')->execute([$r['id']]);
            return ['ok' => true, 'from' => $r['location']];
        }, $user, fn($r) => [$r['from'] ?? '', '', null]);
    }

    /**
     * Traslado interno: cambia el reparto entre estantes y deja igual el total y la Hoja master.
     * Si el destino no existe se crea como ubicación extra.
     */
    public static function transfer(PDO $db, string $sku, string $from, string $to, int $qty, string $user, string $opId): array
    {
        $to = self::clean($to);
        return self::once($db, $opId, 'traslado', $sku, function () use ($db, $sku, $from, $to, $qty, $user) {
            $p = self::product($db, $sku);
            $fromKey = self::key($from);
            $toKey = $to === '' ? '' : self::key($to);
            $rows = $db->prepare('SELECT * FROM inventory_locations WHERE sku = ? FOR UPDATE');
            $rows->execute([$p['sku']]);
            $locs = $byKey = [];
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) { $locs[$r['loc_key']] = $r['qty'] === null ? null : (int) $r['qty']; $byKey[$r['loc_key']] = $r; }
            if ($err = self::transferError($locs, $fromKey, $toKey, $qty)) throw new DomainException($err);
            $db->prepare('UPDATE inventory_locations SET qty = qty - ?, version = version + 1, updated_by = ? WHERE id = ?')->execute([$qty, $user, $byKey[$fromKey]['id']]);
            if (isset($byKey[$toKey])) {
                $db->prepare('UPDATE inventory_locations SET qty = qty + ?, version = version + 1, updated_by = ? WHERE id = ?')->execute([$qty, $user, $byKey[$toKey]['id']]);
            } else {
                $mainKey = (string) $p['location'] === '' ? '' : self::key((string) $p['location']);
                $db->prepare('INSERT INTO inventory_locations (sku, location, loc_key, qty, updated_by) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$p['sku'], $toKey === $mainKey ? (string) $p['location'] : $to, $toKey, $qty, $user]);
            }
            return ['ok' => true, 'from' => $byKey[$fromKey]['location'], 'to' => $to, 'qty' => $qty,
                'fromQty' => $locs[$fromKey] - $qty, 'toQty' => ($locs[$toKey] ?? 0) + $qty];
        }, $user, fn($r) => [$r['from'] ?? '', $r['to'] ?? '', $r['qty'] ?? null]);
    }

    /** Deja el reparto que dio un conteo aprobado (cantidad por estante y fecha). Lo llama InventoryCount dentro de su transacción. */
    public static function setCounted(PDO $db, string $sku, array $byLoc, string $user): void
    {
        $p = self::product($db, $sku);
        $mainKey = (string) $p['location'] === '' ? '' : self::key((string) $p['location']);
        $up = $db->prepare('INSERT INTO inventory_locations (sku, location, loc_key, qty, counted_at, updated_by) VALUES (?, ?, ?, ?, NOW(), ?)
            ON DUPLICATE KEY UPDATE qty = VALUES(qty), counted_at = NOW(), version = version + 1, updated_by = VALUES(updated_by)');
        foreach ($byLoc as $key => $l) $up->execute([$p['sku'], $key === $mainKey ? (string) $p['location'] : $l['location'], $key, $l['qty'], $user]);
    }

    /** Historial de un código (más reciente primero) */
    public static function history(PDO $db, string $sku, int $limit = 50): array
    {
        $st = $db->prepare("SELECT kind, from_loc, to_loc, qty, detail, created_by, created_at FROM inventory_moves WHERE sku = ? ORDER BY id DESC LIMIT " . max(1, min(200, $limit)));
        $st->execute([$sku]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Registra en el historial algo que no pasa por once() (conteo, aprobación, conciliación) */
    public static function log(PDO $db, string $kind, string $sku, string $from, string $to, ?int $qty, string $detail, string $user, ?string $opId = null): void
    {
        $db->prepare('INSERT INTO inventory_moves (op_id, kind, sku, from_loc, to_loc, qty, detail, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$opId ?? ('srv-' . bin2hex(random_bytes(12))), $kind, mb_substr($sku, 0, 100), mb_substr($from, 0, 100), mb_substr($to, 0, 100), $qty, mb_substr($detail, 0, 500), mb_substr($user, 0, 100)]);
    }

    /**
     * Ejecuta $fn una sola vez por op_id, en transacción, y lo deja en el historial.
     * Un op_id repetido devuelve el resultado guardado (no repite la operación). Si falla, no queda nada.
     */
    private static function once(PDO $db, string $opId, string $kind, string $sku, callable $fn, string $user, callable $describe): array
    {
        $opId = self::opId($opId);
        $prev = $db->prepare('SELECT result FROM inventory_moves WHERE op_id = ?');
        $prev->execute([$opId]);
        if (($done = $prev->fetchColumn()) !== false) return (json_decode((string) $done, true) ?: ['ok' => true]) + ['repetida' => true];
        $db->beginTransaction();
        try {
            $r = $fn();
            [$from, $to, $qty] = $describe($r);
            $db->prepare('INSERT INTO inventory_moves (op_id, kind, sku, from_loc, to_loc, qty, result, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$opId, $kind, mb_substr($sku, 0, 100), mb_substr((string) $from, 0, 100), mb_substr((string) $to, 0, 100), $qty, json_encode($r, JSON_UNESCAPED_UNICODE), mb_substr($user, 0, 100)]);
            $db->commit();
            return $r;
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            if (($e->errorInfo[1] ?? 0) === 1062) { // otro intento con el mismo op_id ganó la carrera
                $prev->execute([$opId]);
                if (($done = $prev->fetchColumn()) !== false) return (json_decode((string) $done, true) ?: ['ok' => true]) + ['repetida' => true];
                throw new ConflictException('Ese estante ya está en este producto o la operación ya se hizo. Recarga la fila.');
            }
            throw $e;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function opId(string $opId): string
    {
        if (!preg_match('/^[A-Za-z0-9-]{8,64}$/', $opId)) throw new InvalidArgumentException('Falta el identificador de la operación.');
        return $opId;
    }

    private static function product(PDO $db, string $sku): array
    {
        $st = $db->prepare('SELECT sku, location, in_sheet, ' . stockSql() . ' AS stock FROM products WHERE sku = ? LIMIT 1');
        $st->execute([$sku]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) throw new DomainException('Ese código no existe en el visor.');
        return $p;
    }

    private static function row(PDO $db, string $sku, string $key, bool $lock = false): ?array
    {
        $st = $db->prepare('SELECT * FROM inventory_locations WHERE sku = ? AND loc_key = ?' . ($lock ? ' FOR UPDATE' : ''));
        $st->execute([$sku, $key]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** El SKU de products que corresponde (la base compara sin mayúsculas) */
    private static function canonical(array $out, string $sku): ?string
    {
        if (isset($out[$sku])) return $sku;
        foreach ($out as $k => $_) if (mb_strtoupper((string) $k) === mb_strtoupper($sku)) return (string) $k;
        return null;
    }
}

/** Otra persona cambió el dato entre la lectura y el guardado (HTTP 409) */
class ConflictException extends RuntimeException {}
