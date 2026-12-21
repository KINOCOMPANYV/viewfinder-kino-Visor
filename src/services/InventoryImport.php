<?php
/**
 * Lectura de archivos de inventario (Excel/CSV) y cruce de códigos. La carga SYS/KYTE está en InventoryLoad.
 * Nombres del dueño: «Hoja master» = hoja maestra; «SYS» = sistema contable.
 * Cruce de códigos: primero el código exacto (sin espacios, mayúsculas), luego la clave
 * normalizada (sin espacios, el separador tras las letras iniciales no cuenta: M:8291-1 = M8291-1 = M-8291-1,
 * punto final fuera). Así NO:610-1 y NO610-1, que existen las dos en la hoja, no se mezclan.
 */
class InventoryImport
{
    private const HEADERS = [
        'code' => '/^(articulo|codigo|cod\.?|sku|referencia|ref\.?|item)$/',
        'stock' => '/(exist|stock|saldo|disponible|cantidad)/',
        'price' => '/^(precio|price|valor)/',
        'desc' => '/^(descripcion|nombre|producto|detalle)/',
    ];

    /** Archivo subido → filas (arrays de celdas como texto). @throws RuntimeException */
    public static function readFile(string $path, string $origName): array
    {
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $head = (string) file_get_contents($path, false, null, 0, 4);
        if ($ext === 'xlsx' || $head === "PK\x03\x04") return self::readXlsx($path);
        if ($ext === 'xls') throw new RuntimeException('El formato .xls (Excel 97) no se puede leer: guárdalo como .xlsx o .csv.');
        return self::readCsv($path);
    }

    private static function readCsv(string $path): array
    {
        $text = (string) file_get_contents($path);
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        $first = strtok($text, "\n");
        $delims = [';' => substr_count($first, ';'), ',' => substr_count($first, ','), "\t" => substr_count($first, "\t")];
        arsort($delims);
        $d = array_key_first($delims);
        $h = fopen('php://temp', 'r+');
        fwrite($h, $text);
        rewind($h);
        $rows = [];
        while (($r = fgetcsv($h, 0, $d)) !== false) $rows[] = array_map(fn($v) => (string) $v, $r);
        fclose($h);
        return $rows;
    }

    /** XLSX sin librerías: lee el ZIP a mano (zlib) y la primera hoja con SimpleXML */
    private static function readXlsx(string $path): array
    {
        $files = self::unzip($path, ['xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/sharedStrings.xml'], '#^xl/worksheets/sheet\d+\.xml$#');
        $sheetPath = null;
        if (isset($files['xl/workbook.xml'], $files['xl/_rels/workbook.xml.rels'])) {
            $wb = @simplexml_load_string($files['xl/workbook.xml']);
            $rels = @simplexml_load_string($files['xl/_rels/workbook.xml.rels']);
            if ($wb && $rels && isset($wb->sheets->sheet[0])) {
                $rid = (string) $wb->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                foreach ($rels->Relationship as $rel) {
                    if ((string) $rel['Id'] === $rid) {
                        $t = ltrim((string) $rel['Target'], '/');
                        $sheetPath = str_starts_with($t, 'xl/') ? $t : 'xl/' . $t;
                    }
                }
            }
        }
        if (!$sheetPath || !isset($files[$sheetPath])) {
            $sheets = array_values(array_filter(array_keys($files), fn($k) => str_starts_with($k, 'xl/worksheets/')));
            natsort($sheets);
            $sheetPath = reset($sheets) ?: null;
        }
        if (!$sheetPath) throw new RuntimeException('El Excel no tiene hojas legibles.');

        $shared = [];
        if (isset($files['xl/sharedStrings.xml'])) {
            $sx = simplexml_load_string($files['xl/sharedStrings.xml']);
            foreach ($sx->si as $si) {
                if (isset($si->t)) { $shared[] = (string) $si->t; continue; }
                $s = '';
                foreach ($si->r as $r) $s .= (string) $r->t;
                $shared[] = $s;
            }
        }
        $sheet = simplexml_load_string($files[$sheetPath]);
        if (!$sheet) throw new RuntimeException('No se pudo leer la hoja del Excel.');
        $rows = [];
        foreach ($sheet->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $col = self::colIndex(preg_replace('/\d+/', '', (string) $c['r']));
                $type = (string) $c['t'];
                if ($type === 's') $v = $shared[(int) $c->v] ?? '';
                elseif ($type === 'inlineStr') $v = (string) $c->is->t;
                else $v = (string) $c->v;
                $cells[$col] = $v;
            }
            if (!$cells) continue;
            $line = array_fill(0, max(array_keys($cells)) + 1, '');
            foreach ($cells as $i => $v) $line[$i] = $v;
            $rows[] = $line;
        }
        return $rows;
    }

    private static function colIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split(strtoupper($letters)) as $ch) $n = $n * 26 + (ord($ch) - 64);
        return max(0, $n - 1);
    }

    /** Extrae del ZIP los archivos pedidos (por nombre o patrón). @throws RuntimeException */
    private static function unzip(string $path, array $names, string $pattern): array
    {
        $data = (string) file_get_contents($path);
        $eocd = strrpos($data, "PK\x05\x06");
        if ($eocd === false) throw new RuntimeException('El archivo no es un Excel válido (.xlsx).');
        $e = unpack('vdisk/vcdisk/ventries/vtotal/Vsize/Voffset', substr($data, $eocd + 4, 16));
        $p = $e['offset'];
        $out = [];
        for ($i = 0; $i < $e['total']; $i++) {
            if (substr($data, $p, 4) !== "PK\x01\x02") break;
            $h = unpack('vmethod/Vtime/Vcrc/Vcsize/Vusize/vnlen/velen/vclen', substr($data, $p + 10, 24));
            $local = unpack('Voff', substr($data, $p + 42, 4))['off'];
            $name = substr($data, $p + 46, $h['nlen']);
            $p += 46 + $h['nlen'] + $h['elen'] + $h['clen'];
            if (!in_array($name, $names, true) && !preg_match($pattern, $name)) continue;
            $l = unpack('vnlen/velen', substr($data, $local + 26, 4));
            $raw = substr($data, $local + 30 + $l['nlen'] + $l['elen'], $h['csize']);
            $content = $h['method'] === 8 ? @gzinflate($raw) : ($h['method'] === 0 ? $raw : false);
            if ($content === false) throw new RuntimeException("No se pudo descomprimir {$name} del Excel.");
            $out[$name] = $content;
        }
        return $out;
    }

    /**
     * Filas → artículos [{line, code, desc, stock, price}]. Busca la fila de encabezados en las primeras 20.
     * @return array{items: array, columns: array<string,string>} @throws RuntimeException
     */
    public static function parseItems(array $rows): array
    {
        $norm = fn($s) => trim(strtolower(strtr((string) $s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'ñ' => 'n'])));
        foreach (array_slice($rows, 0, 20, true) as $hi => $header) {
            $map = [];
            foreach ($header as $i => $h) {
                $h = $norm($h);
                foreach (self::HEADERS as $field => $re) {
                    if (!isset($map[$field]) && $h !== '' && preg_match($re, $h)) { $map[$field] = $i; break; }
                }
            }
            if (isset($map['code'], $map['stock'])) break;
            $map = [];
        }
        if (!$map) throw new RuntimeException('No encontré las columnas de código (Artículo/Código/SKU) y de existencias (Exist./Stock/Cantidad) en las primeras 20 filas.');

        $columns = [];
        foreach ($map as $field => $i) $columns[$field] = trim((string) $rows[$hi][$i]);
        $items = [];
        foreach (array_slice($rows, $hi + 1, null, true) as $ri => $r) {
            $code = trim(str_replace("\u{00A0}", ' ', (string) ($r[$map['code']] ?? '')));
            if ($code === '') continue;
            $stockRaw = trim((string) ($r[$map['stock']] ?? ''));
            $priceRaw = isset($map['price']) ? trim((string) ($r[$map['price']] ?? '')) : '';
            $items[] = [
                'line' => $ri + 1,
                'code' => $code,
                'desc' => isset($map['desc']) ? trim((string) ($r[$map['desc']] ?? '')) : '',
                'stock' => $stockRaw === '' ? 0 : (int) round(MasterSheet::parseNumber($stockRaw)),
                'price' => $priceRaw === '' ? null : MasterSheet::parseNumber($priceRaw),
                'stock_raw' => $stockRaw,
            ];
        }
        return ['items' => $items, 'columns' => $columns];
    }

    /** Cruce único por código: exacto primero; normalizado solo si hay UN candidato (uno ambiguo nunca se adivina). */
    public static function matchItems(array $items, array $targets): array
    {
        $exact = $loose = [];
        foreach ($targets as $i => $target) {
            $sku = (string) $target['sku'];
            if ($sku === '') continue;
            $exact['s:' . self::exactKey($sku)] ??= $i;
            $loose['s:' . self::looseKey($sku)][] = $i;
        }
        $assigned = $missing = $ambiguous = [];
        foreach ($items as $item) {
            $i = $exact['s:' . self::exactKey($item['code'])] ?? null;
            $candidates = $loose['s:' . self::looseKey($item['code'])] ?? [];
            if ($i === null && count($candidates) === 1) $i = $candidates[0];
            if ($i !== null) $assigned[$i][] = $item;
            elseif ($candidates) $ambiguous[] = $item;
            else $missing[] = $item;
        }
        return ['assigned' => $assigned, 'missing' => $missing, 'ambiguous' => $ambiguous];
    }

    /** Clave de familia de un código: raíz sin el último segmento tras guion (992-1 → 992); '' si no tiene familia (raíz de 1-2 dígitos o sin guion) */
    public static function familyKey(string $code): string
    {
        $root = extractCandidateRootSku(trim($code));
        if ($root === trim($code) || preg_match('/^\d{1,2}$/', $root)) return '';
        return self::looseKey($root);
    }

    /** Clave exacta: sin espacios, mayúsculas */
    public static function exactKey(string $code): string
    {
        return strtoupper(preg_replace('/\s+/u', '', $code));
    }

    /** Clave normalizada: además el separador tras las letras iniciales no cuenta y sin punto final */
    public static function looseKey(string $code): string
    {
        $k = self::exactKey($code);
        if (preg_match('/^([A-Z]+)[:\-._]?(\d.*)$/', $k, $m)) $k = $m[1] . $m[2];
        return rtrim($k, '.');
    }
}
