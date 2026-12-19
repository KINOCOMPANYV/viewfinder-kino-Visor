<?php
require_once __DIR__ . '/MasterSheet.php';

/** Solo datos confirmados por Google Sheets. Nunca sustituirlos con la carga SYS. */
final class MasterStock
{
    /** Validar la tabla de la API antes y después de una escritura por SKU. */
    public static function validate(array $values, array $expected): void
    {
        $headers = array_map(fn($h) => strtoupper(trim((string) $h)), $values[0] ?? []);
        $codes = array_keys($headers, 'SKU', true);
        $units = array_keys($headers, 'STOCK', true);
        if (count($codes) !== 1 || count($units) !== 1) {
            throw new RuntimeException('Revisa los encabezados SKU y STOCK de Master.');
        }
        $seen = [];
        foreach ($values as $i => $row) {
            if (!$i) continue;
            $sku = trim((string) ($row[$codes[0]] ?? ''));
            if (!array_key_exists($sku, $expected)) continue;
            $raw = $row[$units[0]] ?? '';
            $stock = MasterSheet::stockValue((string) $raw);
            if (isset($seen[$sku]) || $stock !== $expected[$sku] || ($stock === null && trim((string) $raw) !== '')) {
                throw new RuntimeException("Master tiene un valor distinto, inválido o duplicado para $sku. Sincroniza y revisa antes de continuar.");
            }
            $seen[$sku] = true;
        }
        if (array_diff_key($expected, $seen)) throw new RuntimeException('Faltan referencias en Master. Sincroniza y revisa el lote.');
    }

    /** Actualiza la copia local dentro de la misma transacción que el historial y los compromisos. */
    public static function publish(PDO $db, array $confirmed): void
    {
        if (!$db->inTransaction()) throw new LogicException('La publicación requiere una transacción.');
        foreach (array_chunk($confirmed, 250, true) as $batch) {
            $case = str_repeat('WHEN ? THEN ? ', count($batch));
            $in = implode(',', array_fill(0, count($batch), '?'));
            $args = [];
            foreach ($batch as $sku => $units) {
                $args[] = (string) $sku;
                $args[] = $units;
            }
            $db->prepare("UPDATE products SET stock = CASE sku $case ELSE stock END, sheet_hash = NULL
                WHERE in_sheet = 1 AND sku IN ($in)")->execute(array_merge($args, array_map('strval', array_keys($batch))));
        }
    }

    /** No ejecutar envíos externos si no hay una lectura válida de Master. */
    public static function live(): array
    {
        $sheet = MasterSheet::parse(MasterSheet::fetchCsv());
        if (!$sheet['rows']) throw new RuntimeException('Master sin filas. Se detuvo el envío.');
        return array_column($sheet['rows'], 'stock', 'sku');
    }
}
