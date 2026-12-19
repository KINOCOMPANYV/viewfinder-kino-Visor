<?php
/** Pruebas sin acceso a Google ni a los datos del negocio. */
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/services/MasterStock.php';
require __DIR__ . '/../src/services/InventoryImport.php';

function verify(bool $ok, string $case): void
{
    if (!$ok) throw new RuntimeException($case);
    echo "OK $case\n";
}
function rejected(callable $work): bool
{
    try { $work(); } catch (RuntimeException $e) { return true; }
    return false;
}
$sheet = MasterSheet::parse("SKU,STOCK\n815B-1,15\n815B-2,0\n815B-3,\n815B-4,#N/A\n815B-5,8\n815B-5,0\n");
verify(array_column($sheet['rows'], 'stock') === [15, 0, null, null, null], 'Variantes, cero, celda vacía, error y duplicado');
verify(rejected(fn() => MasterSheet::parse("SKU,PRICE\nA,0")), 'Detener hoja sin STOCK');
verify(rejected(fn() => InventoryImport::parseItems([['Código','Stock'],['815B-1','']])), 'Impedir que un Excel vacío publique cero');
$values = [['SKU','STOCK'],['815B-1',15],['815B-2',0]];
MasterStock::validate($values, ['815B-1'=>15,'815B-2'=>0]);
verify(rejected(fn() => MasterStock::validate($values, ['815B-3'=>0])), 'SKU ausente');
verify(rejected(fn() => MasterStock::validate($values, ['815B-1'=>0])), 'La hoja cambió durante el envío');
verify(rejected(fn() => MasterStock::validate([...$values,['815B-1',15]], ['815B-1'=>15])), 'No escribir duplicados');
$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE products(sku TEXT, stock INT, in_sheet INT, committed INT, sys_stock INT, sheet_hash TEXT);
    INSERT INTO products VALUES ('A',15,1,3,99,'a'),('B',0,1,0,99,'b'),('C',NULL,1,0,99,'c'),('D',8,0,0,99,'d')");
$rows = $db->query('SELECT p.*, ' . stockSql('p') . ' AS available FROM products p ORDER BY sku')->fetchAll(PDO::FETCH_ASSOC);
verify(array_column($rows, 'available') === [12,0,null,null], 'Inventario disponible sin recurrir a SYS');
verify(array_map('availableMasterStock', $rows) === array_column($rows, 'available'), 'La ficha y el buscador coinciden');
$db->beginTransaction();
MasterStock::publish($db, ['A'=>7, 'D'=>0]);
verify($db->query('SELECT stock FROM products ORDER BY sku')->fetchAll(PDO::FETCH_COLUMN) === [7,0,null,8], 'Solo se actualizan SKU vigentes y confirmados');
$db->rollBack();
verify((int) $db->query("SELECT stock FROM products WHERE sku='A'")->fetchColumn() === 15, 'Un fallo conserva el último stock');
