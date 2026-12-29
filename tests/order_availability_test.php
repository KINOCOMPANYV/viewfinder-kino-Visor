<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/services/OrderAvailability.php';

$passed = 0;
function checkAvailability(bool $ok, string $case): void
{
    global $passed;
    if (!$ok) throw new RuntimeException($case);
    echo "OK $case\n";
    $passed++;
}
$line = fn(string $code, int $qty) => compact('code', 'qty');
$balance = fn(?int $stock, int $reserved = 0, int $invoiced = 0) => compact('stock', 'reserved', 'invoiced');
$preview = fn(array $b) => OrderAvailability::preview([$line('312-2', 1)], ['312-2' => $b])[0];

$rows = OrderAvailability::preview(
    [$line('312-2', 1), $line('312-3', 1), $line('312-2', 2)],
    ['312-2' => $balance(3), '312-3' => $balance(0)]
);
checkAvailability($rows === [
    ['code' => '312-2', 'qty' => 3, 'available' => 3, 'status' => 'disponible'],
    ['code' => '312-3', 'qty' => 1, 'available' => 0, 'status' => 'agotado'],
], 'Agrupa por variante y no descuenta el margen web');
checkAvailability($preview($balance(null))['status'] === 'revisar', 'Vacío no es cero');
checkAvailability($preview(['stock' => 8])['available'] === null, 'Falta lectura de compromisos');
checkAvailability($preview($balance(1))['status'] === 'disponible', 'Última unidad libre');
checkAvailability($preview($balance(1, 1))['status'] === 'agotado', 'Última unidad ya reservada');
checkAvailability($preview($balance(5, 1, 2))['available'] === 2, 'Retiene facturado pendiente de SYS');
checkAvailability($preview($balance(3, 1, 0))['available'] === 2, 'SYS conciliado sin descuento doble');
checkAvailability($preview($balance(1, 1, 1))['status'] === 'revisar', 'Compromisos superiores a Master');
checkAvailability($preview($balance(4, -1))['available'] === null, 'Saldo inválido');
$r = OrderAvailability::preview([$line('312-2', 2), $line('312-2', 2)], ['312-2' => $balance(3)]);
checkAvailability($r[0]['status'] === 'faltante' && $r[0]['qty'] === 4, 'Dos líneas superan el saldo juntas');
$r = OrderAvailability::preview([$line('M:8312-2', 1), $line('012', 1), $line('12', 1)], ['M8312-2' => $balance(2), '12' => $balance(1)]);
checkAvailability(array_column($r, 'available') === [null, null, 1] && $r[2]['code'] === '12', 'Respeta separadores y ceros iniciales');
foreach ([[], [$line('', 1)], [$line('A', 0)], [$line('A', -1)], [['code' => 'A', 'qty' => 1.5]], [$line('A', PHP_INT_MAX), $line('A', 1)]] as $i => $bad) {
    try {
        OrderAvailability::preview($bad, []);
        checkAvailability(false, "Entrada inválida $i aceptada");
    } catch (InvalidArgumentException $e) {
        checkAvailability(true, "Entrada inválida $i rechazada");
    }
}
echo "$passed comprobaciones correctas\n";
