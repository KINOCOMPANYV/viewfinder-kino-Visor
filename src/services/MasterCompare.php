<?php
/**
 * Fase 4 del plan de unificación: comparación Hoja master ↔ visor ↔ Google Fotos, SOLO LECTURA.
 * No escribe en MySQL, en la hoja, en Shopify ni en Google Fotos. Ver docs/AUDITORIA_FASE4.md.
 *
 * Reglas (docs/PLAN_UNIFICACION_KINO.md §2):
 *  - Cada código es independiente: un agotado no agota a las variantes de su familia (cruce por código exacto, sin raíz).
 *  - STOCK vacío, fórmula o ilegible = «revisar», nunca 0.
 *  - Código repetido en la Hoja master = «revisar» (no se adivina cuál fila vale).
 */
require_once __DIR__ . '/InventoryImport.php';
require_once __DIR__ . '/InventoryLoad.php';
require_once __DIR__ . '/SheetWriter.php';

final class MasterCompare
{
    /** Tipos de diferencia, en el orden en que se muestran. */
    public const TIPOS = [
        'distinto' => 'Visor ≠ Hoja master',
        'vacio' => 'Hoja master sin dato (vacío, fórmula o ilegible)',
        'duplicado' => 'Código repetido en la Hoja master',
        'falta_visor' => 'En la Hoja master, no en el visor',
        'solo_visor' => 'En el visor como de la hoja, ya no está en la hoja',
        'retirar' => 'Agotado en la Hoja master, sin solicitud de retiro',
        'devolver' => 'Retiro solicitado (sin confirmar), pero la Hoja master tiene stock',
        'fotos_revisar' => 'Movimiento de Google Fotos sobre un código sin dato confiable',
    ];

    /** Índice por clave exacta (mayúsculas, sin espacios) de sheetMap(); count > 1 = repetido. */
    public static function sheetIndex(array $sheet): array
    {
        $out = [];
        foreach ($sheet as $sku => $r) {
            $k = InventoryImport::exactKey((string) $sku);
            if (isset($out[$k])) { $out[$k]['count'] = max($out[$k]['count'], 2); continue; }
            $out[$k] = ['sku' => (string) $sku, 'stock' => $r['stock'], 'count' => (int) ($r['count'] ?? 1), 'raw' => $r['raw'] ?? ''];
        }
        return $out;
    }

    /**
     * Stock confiable de un código según la hoja: int, o null si falta, está vacío o repetido.
     * @return array{0: ?int, 1: string} [stock, motivo si es null]
     */
    public static function trusted(array $index, string $code): array
    {
        $r = $index[InventoryImport::exactKey($code)] ?? null;
        if (!$r) return [null, 'no está en la Hoja master'];
        if ($r['count'] > 1) return [null, 'código repetido en la Hoja master'];
        if ($r['stock'] === null) return [null, 'STOCK vacío o ilegible en la Hoja master'];
        return [(int) $r['stock'], ''];
    }

    /**
     * Cruce puro (sin E/S).
     * @param array $sheet  InventoryLoad::sheetMap()
     * @param array $visor  filas de products con in_sheet = 1: sku, stock, has_photo
     * @param array $fotos  Agotados::lastStates(): [CÓDIGO => [action, status]]
     * @return array{rows: array, counts: array, total: int, fingerprint: string}
     */
    public static function compare(array $sheet, array $visor, array $fotos): array
    {
        $index = self::sheetIndex($sheet);
        foreach ($fotos as $code => $l) $fotos[InventoryImport::exactKey((string) $code)] = $l;
        $rows = [];
        $add = function (string $tipo, string $sku, $master, $visor, string $nota) use (&$rows) {
            $rows[] = ['tipo' => $tipo, 'sku' => $sku, 'master' => $master, 'visor' => $visor, 'nota' => $nota];
        };
        $seen = [];
        foreach ($visor as $p) {
            $k = InventoryImport::exactKey((string) $p['sku']);
            $seen[$k] = $p;
            $v = $p['stock'] === null ? null : (int) $p['stock'];
            $m = $index[$k] ?? null;
            if (!$m) { $add('solo_visor', $p['sku'], null, $v, 'El próximo sync de la hoja lo corrige.'); continue; }
            if ($m['count'] > 1) { $add('duplicado', $p['sku'], null, $v, 'Dejar una sola fila en la Hoja master.'); continue; }
            if ($m['stock'] === null) {
                $add('vacio', $p['sku'], (string) $m['raw'], $v, 'Por revisar: no cuenta como 0.');
                continue;
            }
            if ($v !== (int) $m['stock']) $add('distinto', $p['sku'], (int) $m['stock'], $v, 'El sync de la hoja lo corrige; si persiste, revisar.');
        }
        foreach ($index as $k => $m) {
            if (!isset($seen[$k])) $add('falta_visor', $m['sku'], $m['stock'], null, 'Sync de la hoja pendiente.');
        }
        // Google Fotos: solo lo que el robot ya conoce (último movimiento) o un agotado con foto aún no enviado
        foreach ($seen as $k => $p) {
            [$stock, $why] = self::trusted($index, (string) $p['sku']);
            $last = $fotos[$k] ?? null;
            $retirado = $last && $last['action'] === 'agotado' && in_array($last['status'], ['enviado', 'pendiente'], true);
            if ($stock === null) {
                if ($last && $last['status'] === 'pendiente') $add('fotos_revisar', $p['sku'], null, null, 'Pendiente de ' . $last['action'] . ' pero ' . $why . ': no se enviará.');
                continue;
            }
            if ($stock <= 0 && !$retirado && !empty($p['has_photo'])) $add('retirar', $p['sku'], $stock, null, 'Mandar desde Admin → Agotados.');
            if ($stock > 0 && $retirado) $add('devolver', $p['sku'], $stock, null, '«Volvieron a tener stock» en Admin → Agotados.');
        }
        $order = array_flip(array_keys(self::TIPOS));
        usort($rows, fn($a, $b) => [$order[$a['tipo']], $a['sku']] <=> [$order[$b['tipo']], $b['sku']]);
        $counts = array_fill_keys(array_keys(self::TIPOS), 0);
        foreach ($rows as $r) $counts[$r['tipo']]++;
        return ['rows' => $rows, 'counts' => $counts, 'total' => count($rows), 'leidos' => count($index),
            'fingerprint' => hash('sha256', json_encode($rows))];
    }

    /** Lee la hoja (API, render FORMULA), el visor y Google Fotos y compara. Solo SELECT. */
    public static function run(PDO $db): array
    {
        require_once __DIR__ . '/Agotados.php';
        $sheet = InventoryLoad::sheetMap(SheetWriter::read($db, 'FORMULA')['values']);
        $visor = $db->query("SELECT sku, stock, cover_image_url > '' AS has_photo FROM products WHERE in_sheet = 1")->fetchAll(PDO::FETCH_ASSOC);
        try {
            $fotos = Agotados::lastStates($db);
        } catch (\PDOException $e) {
            $fotos = []; // tabla agotados aún no creada
        }
        return self::compare($sheet, $visor, $fotos) + ['at' => date('Y-m-d H:i:s')];
    }

    /**
     * Ciclos seguidos de comparación sin escribir nada. Estable = mismas diferencias en todos (nada inexplicado se mueve solo).
     * @return array{ciclos: array, estable: bool, ultimo: array}
     */
    public static function cycles(PDO $db, int $n = 2, int $pause = 0, ?callable $runner = null): array
    {
        $runner ??= fn() => self::run($db);
        $out = [];
        for ($i = 0; $i < max(1, $n); $i++) {
            if ($i && $pause > 0) sleep($pause);
            $r = $runner();
            $out[] = ['at' => $r['at'] ?? date('Y-m-d H:i:s'), 'total' => $r['total'], 'counts' => $r['counts'], 'fingerprint' => $r['fingerprint']];
        }
        return ['ciclos' => $out, 'estable' => count(array_unique(array_column($out, 'fingerprint'))) === 1, 'ultimo' => $r];
    }
}
