<?php
// Ejecutar con php tests/master_sku_case_test.php (PDO SQLite y mbstring).
require __DIR__ . '/../src/services/MasterSheet.php';

function condemnedIndex(PDO $db): array { return []; }
function isCondemnedCode(string $sku, array $index): bool { return false; }
function recomputePublicPrices(PDO $db): void {}
function verify(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE products (sku TEXT PRIMARY KEY COLLATE NOCASE, sheet_hash TEXT, in_sheet INTEGER)');
$insert = $db->prepare('INSERT INTO products VALUES (?, ?, 1)');
$rows = [];
foreach (['1948DG-2', '1523L-9', 'ETN122G-6', 'ETN130G-6', '001', '123'] as $sku) {
    $rows[$sku] = ['sku' => $sku, 'stock' => 7];
    $insert->execute([strtolower($sku), md5(json_encode($rows[$sku]))]);
}
$codes = $db->query('SELECT sku FROM products')->fetchAll(PDO::FETCH_COLUMN);
[, $removed] = MasterSheet::matchSkus($rows, $codes);
verify(!$removed, 'No debe ocultar variantes por mayúsculas');
[$selected, $absent] = MasterSheet::matchSkus($rows, ['1523l-9', '1523L-8', '1523L9', '1']);
verify(array_keys($selected) === ['1523L-9'] && $absent === ['1523L-8', '1523L9', '1'], 'El webhook debe conservar las variantes');
foreach ([true, false, false] as $preview) {
    $stats = MasterSheet::upsert($db, $rows, $preview);
    verify($stats['unchanged'] === 6 && !$stats['inserted'] && !$stats['updated'], 'La sincronización debe ser estable');
}
$db->exec("UPDATE products SET in_sheet = 0 WHERE sku = '1948dg-2'");
$rows['1523L-9']['stock'] = 0;
$rows['NEW-1'] = ['sku' => 'NEW-1'];
$stats = MasterSheet::upsert($db, $rows, true);
verify($stats['updated'] === 2 && $stats['inserted'] === 1, 'Debe reconocer reactivación, cambio y alta');
echo "OK Master SKU\n";
