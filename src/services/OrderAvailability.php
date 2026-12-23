<?php
declare(strict_types=1);

/** Vista previa interna. No crea reservas ni escribe en Master. */
final class OrderAvailability
{
    /**
     * Recibe líneas de bodega ya validadas y una lectura por SKU exacto.
     * reserved incluye solo reservas comerciales vigentes sin facturar.
     * invoiced incluye solo unidades facturadas aún sin conciliar con SYS.
     * Sin lectura fiable, usar null. Nunca incluir el margen web de Shopify.
     *
     * @param list<array{code:string,qty:int}> $items
     * @param array<string|int,array{stock:?int,reserved:?int,invoiced:?int}> $balances
     * @return list<array{code:string,qty:int,available:?int,status:string}>
     */
    public static function preview(array $items, array $balances): array
    {
        if (!$items) throw new InvalidArgumentException('El pedido está vacío.');
        $requested = [];
        foreach ($items as $item) {
            $code = $item['code'] ?? null;
            $qty = $item['qty'] ?? null;
            if (!is_string($code) || trim($code) === '' || trim($code) !== $code) {
                throw new InvalidArgumentException('Revisa el código de la variante.');
            }
            $previous = $requested[$code] ?? 0;
            if (!is_int($qty) || $qty < 1 || $qty > PHP_INT_MAX - $previous) {
                throw new InvalidArgumentException('Revisa las unidades de ' . $code);
            }
            $requested[$code] = $previous + $qty;
        }

        $rows = [];
        foreach ($requested as $key => $qty) {
            $code = (string) $key;
            $available = self::available($balances[$key] ?? []);
            $status = match (true) {
                $available === null => 'revisar',
                $available === 0 => 'agotado',
                $available < $qty => 'faltante',
                default => 'disponible',
            };
            $rows[] = compact('code', 'qty', 'available', 'status');
        }
        return $rows;
    }

    private static function available(array $balance): ?int
    {
        foreach (['stock', 'reserved', 'invoiced'] as $field) {
            if (!is_int($balance[$field] ?? null) || $balance[$field] < 0) return null;
        }
        $free = $balance['stock'] - $balance['reserved'];
        if ($free < $balance['invoiced']) return null;
        return $free - $balance['invoiced'];
    }
}
