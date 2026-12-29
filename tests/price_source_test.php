<?php
/** Precio público desde la Hoja master. Base de PRUEBAS desechable (borra products), igual que inventory_load_db_test.php. */
if (getenv('KINO_TEST_DB') !== '1' || !str_contains((string) getenv('DB_DATABASE'), 'test')) { echo "SALTADA (sin base de pruebas)\n"; exit(0); }
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/helpers.php';

$db = getDB();
$db->exec("DROP TABLE IF EXISTS products");
$db->exec("CREATE TABLE products (sku VARCHAR(20) PRIMARY KEY, sys_price DECIMAL(12,2) NULL, price_wholesale DECIMAL(12,2) NULL,
    price_suggested DECIMAL(12,2) NULL, price_sheet DECIMAL(12,2) NULL, price_manual TINYINT NOT NULL DEFAULT 0,
    archived TINYINT NOT NULL DEFAULT 0, cover_image_url VARCHAR(50) NOT NULL DEFAULT 'x')");
$db->exec("INSERT INTO products (sku, sys_price, price_wholesale, price_suggested, price_manual) VALUES
    ('SUBE',100,150,200,0), ('BAJA',100,80,200,0), ('IGUAL',100,100,200,0), ('SINHOJA',100,0,200,0), ('NUEVO',0,70,0,0), ('MANUAL',100,150,999,1)");

$fail = 0;
function ok(bool $c, string $what): void { global $fail; echo ($c ? 'OK    ' : 'FALLA ') . $what . "\n"; if (!$c) $fail++; }
$price = fn(string $s) => (float) $db->query("SELECT price_suggested FROM products WHERE sku = '$s'")->fetchColumn();

recomputePublicPrices($db, 2.0, false);
ok($price('SUBE') === 200.0 && $price('NUEVO') === 140.0, 'Sin activar: sigue la regla anterior (SYS y, si falta, PRICE)');
$pv = pricePreview($db, 2.0, true);
ok($pv['total'] === 3 && $pv['suben'] === 1 && $pv['bajan'] === 1 && $pv['quedan_sin'] === 1 && $pv['manuales'] === 1 && $price('SUBE') === 200.0, 'La vista previa cuenta y no escribe');
ok(recomputePublicPrices($db, 2.0, true) === 3 && $price('SUBE') === 300.0 && $price('BAJA') === 160.0 && $price('IGUAL') === 200.0, 'Con la Hoja master: PRICE × multiplicador');
ok($price('SINHOJA') === 0.0 && $price('MANUAL') === 999.0, 'PRICE vacío = sin precio; el editado a mano no se toca');
recomputePublicPrices($db, 2.0, false);
ok($price('SUBE') === 200.0 && $price('SINHOJA') === 200.0, 'Se puede volver a la regla anterior');

echo $fail ? "\n$fail fallas\n" : "\nTodo bien\n";
exit($fail ? 1 : 0);
