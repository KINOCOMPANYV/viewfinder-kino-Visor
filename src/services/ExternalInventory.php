<?php
/**
 * Inventario externo (SYS PLUS): leer stock y precios y compararlos con la Hoja master. SOLO COMPARA:
 * no escribe en la Hoja master, en productos ni en SYS PLUS. Consulta solo cuando el admin lo pide.
 * Modos: desactivado (por defecto) | simulacion (respuestas y Hoja master ficticias) | lectura (SYS PLUS y Hoja master, sin escribir).
 */
require_once __DIR__ . '/InventoryImport.php';
require_once __DIR__ . '/InventoryLoad.php';
require_once __DIR__ . '/SysPlusApi.php';

class ExternalInventory
{
    public const MODES = ['desactivado' => 'Desactivado', 'simulacion' => 'Simulación (datos ficticios)', 'lectura' => 'Solo lectura (SYS PLUS)'];
    public const SCENARIOS = [
        'normal' => 'Lectura normal',
        'falla_pagina' => 'Falla la segunda página',
        'vacia' => 'Respuesta vacía',
        'sin_corte' => 'Respuesta sin fecha de corte',
    ];
    private const SETTING = 'external_inventory_mode';
    private const MAX_PAGES = 500;

    /** Se lee siempre de la base (sin caché). Sin valor, valor raro o migración pendiente = desactivado. */
    public static function mode(PDO $db): string
    {
        try {
            $st = $db->prepare("SELECT value FROM app_settings WHERE name = ?");
            $st->execute([self::SETTING]);
            $mode = (string) $st->fetchColumn();
        } catch (PDOException $e) {
            return 'desactivado';
        }
        return isset(self::MODES[$mode]) ? $mode : 'desactivado';
    }

    public static function setMode(PDO $db, string $mode): void
    {
        if (!isset(self::MODES[$mode])) throw new RuntimeException('Modo no disponible.');
        setAppSetting($db, self::SETTING, $mode);
    }

    /**
     * Junta todas las páginas de una lectura. Cualquier duda sobre la lectura completa la bloquea (excepción).
     * @param callable(?string):array $fetch recibe la página pedida (null = primera) y devuelve {corte, productos: [{sku, stock, precio}], siguiente_pagina, total?}
     * @param array{requests:int, pages:int} $stats se le suma, para conservar el conteo aunque falle
     * @return array{cut:?string, items:array} cut en hora de Colombia; null = el proveedor no la mandó o no es clara
     */
    public static function collect(callable $fetch, array &$stats): array
    {
        $items = [];
        $first = true;
        $asked = 0;
        $seen = [];
        $rawCut = $total = null;
        $page = null;
        do {
            if (++$asked > self::MAX_PAGES) throw new RuntimeException('Demasiadas páginas: lectura detenida.');
            $stats['requests']++;
            $r = $fetch($page);
            if (!is_array($r['productos'] ?? null) || !array_is_list($r['productos'])) throw new RuntimeException('La respuesta no tiene el formato esperado.');
            if (!array_key_exists('siguiente_pagina', $r)) throw new RuntimeException('La respuesta no dice si hay más páginas.');
            if (!$r['productos']) throw new RuntimeException('Página vacía: no se puede confirmar que la lectura esté completa.');
            $cut = $r['corte'] ?? null;
            if (!$first && $cut !== $rawCut) throw new RuntimeException('Las páginas tienen fechas de corte distintas.');
            if (!$first && ($r['total'] ?? null) !== $total) throw new RuntimeException('El total de artículos cambió durante la lectura.');
            $total = $r['total'] ?? null;
            $rawCut = $cut;
            $first = false;
            $stats['pages']++;
            array_push($items, ...$r['productos']);

            $next = $r['siguiente_pagina'];
            if ($next !== null && !is_string($next) && !is_int($next)) throw new RuntimeException('Página siguiente inválida.');
            $page = $next === null ? null : (string) $next;
            if ($page !== null) {
                if ($page === '' || isset($seen[$page])) throw new RuntimeException('Las páginas se repiten: lectura detenida.');
                $seen[$page] = true;
            }
        } while ($page !== null);
        if ($total !== null && $total !== count($items)) throw new RuntimeException("Lectura incompleta: llegaron " . count($items) . " de $total artículos.");
        return ['cut' => self::cut($rawCut), 'items' => $items];
    }

    /** Fecha de corte con zona horaria → 'Y-m-d H:i:s' de Colombia; sin zona, ilegible o futura = null */
    private static function cut($raw): ?string
    {
        if (!is_string($raw)) return null;
        $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $raw);
        if (!$d || DateTimeImmutable::getLastErrors() || $d > new DateTimeImmutable('+10 minutes')) return null;
        return $d->setTimezone(new DateTimeZone('America/Bogota'))->format('Y-m-d H:i:s');
    }

    /**
     * Compara por código escrito igual (solo se ignoran los espacios de los extremos: SYS PLUS manda « 1315M»).
     * Stock y precio van por separado: un dato dudoso no frena el otro.
     * @param array $items  [{sku, stock, precio}]
     * @param array $sheet  resultado de InventoryLoad::sheetMap()
     * @param array $cuts   [clave exacta => 'Y-m-d H:i:s'] del último corte ya aplicado (carga o conteo)
     * @return array{rows:array, absent:string[], unknown:string[]} absent = códigos de la Hoja master que no llegaron (conservan
     *         sus datos); unknown = códigos de SYS PLUS que no están en la Hoja master (no se crean)
     */
    public static function compare(array $items, ?string $cut, array $sheet, array $cuts = []): array
    {
        $blank = ['stock_old' => null, 'stock_new' => null, 'stock' => 'revisar', 'price_old' => null, 'price_new' => null, 'price' => 'revisar'];
        $byKey = [];
        foreach ($sheet as $sku => $_) $byKey[InventoryImport::exactKey((string) $sku)] = (string) $sku;

        $rows = $unknown = $groups = [];
        foreach ($items as $it) {
            $sku = is_array($it) ? ($it['sku'] ?? null) : null;
            if (!is_string($sku) || trim($sku) === '') { $rows[] = ['sku' => is_scalar($sku) ? (string) $sku : '', 'note' => 'Código vacío o no es texto'] + $blank; continue; }
            $groups[InventoryImport::exactKey($sku)][] = $it;
        }
        foreach ($groups as $key => $g) {
            $key = (string) $key;
            $sku = trim($g[0]['sku']);
            if (!isset($byKey[$key])) { $unknown[] = $sku; continue; }
            $problem = match (true) {
                ($sheet[$byKey[$key]]['count'] ?? 1) > 1 => 'Código repetido en la Hoja master',
                count($g) > 1 => 'Código repetido en SYS PLUS: ' . implode(' y ', array_map(fn($x) => "«{$x['sku']}»", array_slice($g, 0, 3))),
                !isset($sheet[$sku]) => "En la Hoja master está escrito distinto: {$byKey[$key]}",
                default => '',
            };
            if ($problem !== '') { $rows[] = ['sku' => $sku, 'note' => $problem] + $blank; continue; }

            $t = $sheet[$sku];
            $row = $blank;
            $notes = [];

            $raw = $g[0]['stock'] ?? null;
            $row['stock_old'] = $t['stock'];
            $row['stock_new'] = $new = self::stock($raw);
            $last = $cuts[$key] ?? null;
            if ($new === null) $notes[] = is_numeric($raw) && $raw < 0 ? "Stock negativo en SYS PLUS ($raw)" : 'Stock vacío o inválido';
            elseif ($t['formula']) $notes[] = 'El stock de la Hoja master es una fórmula';
            elseif ($last !== null && $new !== $t['stock'] && ($cut === null || $cut <= $last)) $notes[] = 'Ya hay un corte igual o más reciente (' . substr($last, 0, 16) . ')';
            else $row['stock'] = $new === $t['stock'] ? 'igual' : 'cambio';

            $oldRaw = $t['price'] ?? null;
            $row['price_old'] = $old = self::price($oldRaw);
            $row['price_new'] = $new = self::price($g[0]['precio'] ?? null);
            if ($new === null) $notes[] = 'Precio vacío, en cero o inválido';
            elseif ($old === null && trim((string) $oldRaw) !== '') $notes[] = 'Precio ilegible en la Hoja master';
            else $row['price'] = $new === $old ? 'igual' : 'cambio';

            $rows[] = ['sku' => $sku, 'note' => implode(' · ', $notes)] + $row;
        }
        return ['rows' => $rows, 'absent' => array_values(array_diff_key($byKey, $groups)), 'unknown' => $unknown];
    }

    /** Entero de 0 en adelante; cualquier otra cosa = null (nunca se supone 0) */
    private static function stock($v): ?int
    {
        if (is_float($v) && $v === floor($v) && abs($v) < 1e9) $v = (int) $v;
        if (is_string($v) && preg_match('/^\d{1,9}$/', $v)) $v = (int) $v;
        return is_int($v) && $v >= 0 ? $v : null;
    }

    /** Número mayor que 0 con punto decimal; textos con formato («55.000,00») = null hasta conocer el formato real */
    private static function price($v): ?float
    {
        if (is_string($v) && preg_match('/^\d{1,12}(\.\d{1,2})?$/', $v)) $v = (float) $v;
        return (is_int($v) || is_float($v)) && $v > 0 ? round((float) $v, 2) : null;
    }

    /**
     * Una consulta manual completa, guardada en el historial. @return int id de la consulta
     * @param string $expected modo que veía la persona: si alguien lo cambió, no se consulta
     */
    public static function run(PDO $db, string $expected, string $scenario, string $user): int
    {
        $mode = self::mode($db);
        if ($mode === 'desactivado') throw new RuntimeException('La integración está desactivada: no se hizo ninguna consulta.');
        if ($mode !== $expected) throw new RuntimeException('El modo cambió mientras tanto: recarga la página. No se hizo ninguna consulta.');
        $real = $mode === 'lectura';
        if ($real) $scenario = '';
        elseif (!isset(self::SCENARIOS[$scenario])) throw new RuntimeException('Caso de simulación desconocido.');
        if ((int) $db->query("SELECT GET_LOCK('vf_externo', 0)")->fetchColumn() !== 1) throw new RuntimeException('Ya hay una consulta en curso.');
        try {
            $stats = ['requests' => 0, 'pages' => 0];
            $read = ['cut' => null, 'items' => []];
            $result = null;
            $error = '';
            $api = new SysPlusApi();
            try {
                // La Hoja master primero: si falla, no se gasta una consulta a SYS PLUS
                $master = $real ? self::masterSheet($db) : self::simulatedSheet();
                $read = self::collect($real ? $api->page(...) : self::simulator($scenario), $stats);
                $result = self::compare($read['items'], $read['cut'], $master['sheet'], $master['cuts']);
            } catch (RuntimeException $e) {
                if ($e instanceof PDOException) throw $e;
                $error = $e->getMessage();
            }
            $db->prepare("INSERT INTO external_inventory_runs (mode, scenario, status, created_by, created_at, cut_at, requests, pages, received, error, result_json)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute([$mode, $scenario, $result ? 'completa' : 'bloqueada', $user,
                (new DateTime('now', new DateTimeZone('America/Bogota')))->format('Y-m-d H:i:s'), $read['cut'], $real ? $api->requests : $stats['requests'], $stats['pages'],
                count($read['items']), mb_substr($error, 0, 255), $result ? json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null]);
            return (int) $db->lastInsertId();
        } finally {
            $db->query("SELECT RELEASE_LOCK('vf_externo')");
        }
    }

    /** Hoja master real (solo lectura) y último corte aplicado de cada código */
    private static function masterSheet(PDO $db): array
    {
        $values = self::visibleSkus(SheetWriter::read($db, 'FORMULA')['values'], SheetWriter::read($db, 'FORMATTED_VALUE')['values']);
        return ['sheet' => InventoryLoad::sheetMap($values), 'cuts' => InventoryLoad::lastCuts($db)];
    }

    /**
     * Google Sheets guardó como fecha códigos como 8140-4 y la lectura con fórmulas los entrega como 2279206.
     * Cambia esos SKU numéricos por el texto que se ve en la hoja. Lanza si la hoja cambió entre las dos lecturas.
     */
    public static function visibleSkus(array $values, array $visible): array
    {
        $col = array_search('SKU', array_map(fn($x) => strtoupper(trim((string) $x)), $values[0] ?? []), true);
        if ($col === false) return $values; // sheetMap() explica qué columna falta
        $changed = (bool) array_filter(array_slice($visible, count($values)), fn($r) => trim((string) ($r[$col] ?? '')) !== '');
        foreach ($values as $i => $r) {
            $sku = $r[$col] ?? '';
            $text = trim((string) ($visible[$i][$col] ?? ''));
            if (is_int($sku) || is_float($sku)) {
                if ($text === '') $changed = true;
                else $values[$i][$col] = $text;
            } elseif (!str_starts_with((string) $sku, '=') && trim((string) $sku) !== $text) $changed = true;
        }
        if ($changed) throw new RuntimeException('La Hoja master cambió mientras se leía. Repite la consulta.');
        return $values;
    }

    /** Proveedor ficticio, con los casos que se vieron en SYS PLUS: negativos, espacio al inicio, códigos repetidos y precio en 0. */
    public static function simulator(string $scenario): callable
    {
        $cut = $scenario === 'sin_corte' ? null : (new DateTime('today 00:00', new DateTimeZone('America/Bogota')))->format(DATE_ATOM);
        $pages = array_map(fn($p) => array_map(fn($d) => ['sku' => $d[0], 'stock' => $d[1], 'precio' => $d[2]], $p), [
            [['SIM-613-C2', 25, 55000], ['SIM-613-C3', 0, 55000], ['M:9999-2', 12, 72000], [' SIM-650M', 6, 38000], ['SIM-700-1', 4, 40000]],
            [[' SIM-700-1', 6, 40000], ['SIM-700-2', null, 41000], ['SIM-700-3', -2, 0], ['SIM-800-1', 9, 30000], ['SIM-NUEVO-1', 3, 20000]],
        ]);
        return function (?string $page) use ($scenario, $cut, $pages): array {
            if ($scenario === 'vacia') return ['corte' => $cut, 'productos' => [], 'siguiente_pagina' => null];
            if ($page === null) return ['corte' => $cut, 'productos' => $pages[0], 'siguiente_pagina' => '2'];
            if ($scenario === 'falla_pagina') throw new RuntimeException('Falló la página 2: lectura incompleta.');
            return ['corte' => $cut, 'productos' => $pages[1], 'siguiente_pagina' => null];
        };
    }

    /** Hoja master ficticia para la simulación: la real no se lee. SIM-800-1 tiene un conteo posterior al corte. */
    private static function simulatedSheet(): array
    {
        return [
            'sheet' => InventoryLoad::sheetMap([['SKU', 'PRICE', 'STOCK'],
                ['SIM-613-C2', 50000, 20], ['SIM-613-C3', 55000, 7], ['M:9999-2', 72000, 12], ['SIM-650M', 38000, 6], ['SIM-700-1', 40000, 5],
                ['SIM-700-2', 40000, 3], ['SIM-700-3', 40000, 2], ['SIM-800-1', 30000, 8], ['SIM-900-1', 60000, 15]]),
            'cuts' => ['SIM-800-1' => (new DateTime('+1 day', new DateTimeZone('America/Bogota')))->format('Y-m-d H:i:s')],
        ];
    }

    public static function find(PDO $db, int $id): ?array
    {
        $st = $db->prepare("SELECT * FROM external_inventory_runs WHERE id = ?");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function history(PDO $db): array
    {
        return $db->query("SELECT id, mode, scenario, status, created_by, created_at, cut_at, requests, pages, received, error FROM external_inventory_runs ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function lastOk(PDO $db): ?array
    {
        return $db->query("SELECT id, created_at, cut_at FROM external_inventory_runs WHERE status = 'completa' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
