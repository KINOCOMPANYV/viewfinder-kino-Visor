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
    public const NO_CATEGORY = 'Sin categoría';
    public const ONLY_SYS = 'Solo en SYS PLUS';
    public const CODE_KINDS = ['danado' => 'Código dañado por fecha', 'hoja' => 'Repetido en la Hoja master', 'sys' => 'Repetido en SYS PLUS',
        'escrito' => 'Escrito distinto', 'parecido' => 'Parecido, por confirmar'];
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
     * @return array{rows:array, absent:string[], unknown:string[], repaired:array} absent = códigos de la Hoja master que no
     *         llegaron (conservan sus datos); unknown = códigos de SYS PLUS que no están en la Hoja master (no se crean);
     *         repaired = filas repetidas con el código dañado (ver dateTwins()): no se suman ni reemplazan a la fila correcta;
     *         codes = todo repetido o discrepancia de código, esté o no en SYS PLUS; categories = [código de absent => categoría]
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
        // Código dañado (46061 = 8-2): se convierte, salvo que SYS PLUS también tenga ese número como código
        $repaired = $twins = $codes = [];
        $category = fn(string $sku) => $sheet[$sku]['category'] ?? self::NO_CATEGORY;
        $flag = function (string $kind, string $sku, string $other, string $note, string $cat) use (&$codes) { $codes[] = compact('kind', 'sku', 'other', 'note') + ['category' => $cat]; };
        foreach ($sheet as $bad => $t) {
            $key = InventoryImport::exactKey((string) $bad);
            if (!isset($t['twin']) || isset($groups[$key])) continue;
            $repaired[] = ['from' => (string) $bad, 'to' => $t['twin'], 'row' => $t['row'] + 1];
            $twins[$t['twin']][$bad] = $t;
            unset($byKey[$key]);
            $good = $sheet[$t['twin']];
            $diff = self::twinDiff($t, $good);
            $flag('danado', $t['twin'], (string) $bad, 'Fila ' . ($t['row'] + 1) . ' repite la fila ' . ($good['row'] + 1) . ($diff ? ', con ' . implode(' y ', $diff) : ', con el mismo stock y precio'), $category($t['twin']));
        }
        foreach ($byKey as $sku) if (($sheet[$sku]['count'] ?? 1) > 1) $flag('hoja', $sku, '', "Está {$sheet[$sku]['count']} veces en la Hoja master", $category($sku));
        foreach ($groups as $key => $g) {
            $key = (string) $key;
            $sku = trim($g[0]['sku']);
            $known = $byKey[$key] ?? null;
            $cat = $known === null ? self::ONLY_SYS : $category($known);
            if (count($g) > 1) $flag('sys', $sku, '', 'En SYS PLUS: ' . implode(' y ', array_map(fn($x) => "«{$x['sku']}»", $g)), $cat);
            if ($known === null) { $unknown[] = $sku; continue; }
            if (!isset($sheet[$sku])) $flag('escrito', $known, $sku, 'Mismo código, escrito distinto en SYS PLUS', $cat);
            $problem = match (true) {
                ($sheet[$byKey[$key]]['count'] ?? 1) > 1 => 'Código repetido en la Hoja master',
                count($g) > 1 => 'Código repetido en SYS PLUS: ' . implode(' y ', array_map(fn($x) => "«{$x['sku']}»", array_slice($g, 0, 3))),
                !isset($sheet[$sku]) => "En la Hoja master está escrito distinto: {$byKey[$key]}",
                default => '',
            };
            if ($problem !== '') { $rows[] = ['sku' => $sku, 'note' => $problem, 'category' => $cat] + $blank; continue; }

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

            foreach ($twins[$sku] ?? [] as $bad => $d) {
                $diff = self::twinDiff($d, $t);
                if (isset($diff['stock'])) $row['stock'] = 'revisar';
                if (isset($diff['price'])) $row['price'] = 'revisar';
                $notes[] = 'Repetido en la fila ' . ($d['row'] + 1) . " como $bad" . ($diff ? ', con ' . implode(' y ', $diff) : '');
            }

            $rows[] = ['sku' => $sku, 'note' => implode(' · ', $notes), 'category' => $cat] + $row;
        }
        $absent = array_values(array_diff_key($byKey, $groups));

        // Parecidos: iguales sin signos (K6-1 y K-6-1). Solo se avisa: pueden ser productos distintos
        $bare = fn(string $x) => preg_replace('/[^A-Z0-9]/', '', InventoryImport::exactKey($x));
        $like = [];
        foreach ($unknown as $sku) $like[$bare($sku)][] = $sku;
        foreach ($absent as $sku) {
            $near = $like[$bare($sku)] ?? [];
            if ($near) $flag('parecido', $sku, implode(', ', $near), 'Se parece a un código que solo está en SYS PLUS', $category($sku));
        }
        return ['rows' => $rows, 'absent' => $absent, 'unknown' => $unknown, 'repaired' => $repaired, 'codes' => $codes,
            'categories' => array_combine($absent, array_map($category, $absent))];
    }

    /** Lo que no coincide entre la fila repetida y la correcta. @return array{stock?:string, price?:string} */
    private static function twinDiff(array $bad, array $good): array
    {
        $diff = [];
        if ($bad['stock'] !== $good['stock']) $diff['stock'] = 'stock ' . ($bad['stock'] ?? 'vacío');
        if (self::price($bad['price'] ?? null) !== self::price($good['price'] ?? null)) $diff['price'] = 'precio ' . (trim((string) ($bad['price'] ?? '')) ?: 'vacío');
        return $diff;
    }

    /** Hoja master lista para compare(): sheetMap() más la categoría y el código correcto de las filas dañadas */
    public static function sheet(array $values): array
    {
        $sheet = InventoryLoad::sheetMap($values);
        foreach (self::dateTwins($values) as $bad => $good) $sheet[$bad]['twin'] = $good;
        $head = array_map(fn($x) => strtoupper(trim((string) $x)), $values[0] ?? []);
        $col = array_search('CATEGORY', $head, true);
        $skuCol = array_search('SKU', $head, true);
        $labels = [];
        foreach ($col === false ? [] : array_slice($values, 1) as $r) {
            $label = trim((string) ($r[$col] ?? ''));
            $sku = trim((string) ($r[$skuCol] ?? ''));
            if ($label === '' || !isset($sheet[$sku])) continue;
            // «Smart» y «SMART», «ECONOMICOS» y «ECONÓMICOS» son la misma categoría: queda la primera escritura
            $key = strtr(mb_strtoupper(preg_replace('/\s+/u', ' ', $label)), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);
            $sheet[$sku]['category'] = $labels[$key] ??= $label;
        }
        return $sheet;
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
        return ['sheet' => self::sheet($values), 'cuts' => InventoryLoad::lastCuts($db)];
    }

    /**
     * Filas cuyo código se volvió fecha y quedó escrito como número: 46061 es el 8 de febrero de 2026, o sea 8-2.
     * Un número también puede ser un código real: solo cuenta si la hoja tiene además ese código, en una sola opción y con el
     * mismo nombre de producto. @return array<int|string, string> [código dañado => código correcto]
     */
    public static function dateTwins(array $values): array
    {
        $head = array_map(fn($x) => strtoupper(trim((string) $x)), $values[0] ?? []);
        $sku = array_search('SKU', $head, true);
        $name = array_search('NAME', $head, true);
        if ($sku === false || $name === false) return [];
        $names = [];
        foreach (array_slice($values, 1) as $r) $names[trim((string) ($r[$sku] ?? ''))] = mb_strtoupper(trim((string) ($r[$name] ?? '')));
        $twins = [];
        foreach ($names as $code => $title) {
            if ($title === '' || !preg_match('/^\d{4,7}$/', (string) $code)) continue;
            $d = new DateTimeImmutable("1899-12-30 +$code days"); // día 0 de Google Sheets
            $options = [$d->format('j-n')]; // 8-2 = 8 de febrero
            if ($d->format('j') === '1') array_push($options, $d->format('n-y'), $d->format('Y-n')); // 11-92 y 2017-3 = día 1 del mes
            $same = array_values(array_filter(array_unique($options), fn($o) => ($names[$o] ?? null) === $title));
            if (count($same) === 1) $twins[$code] = $same[0];
        }
        return $twins;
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
            'sheet' => self::sheet([['SKU', 'PRICE', 'STOCK', 'CATEGORY'],
                ['SIM-613-C2', 50000, 20, 'POEDAGAR'], ['SIM-613-C3', 55000, 7, 'POEDAGAR'], ['M:9999-2', 72000, 12, 'CURREN'], ['SIM-650M', 38000, 6, 'JOEFOX'],
                ['SIM-700-1', 40000, 5, 'JOEFOX'], ['SIM-700-2', 40000, 3, 'JOEFOX'], ['SIM-700-3', 40000, 2, 'JOEFOX'], ['SIM-800-1', 30000, 8], ['SIM-900-1', 60000, 15, 'CURREN']]),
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
