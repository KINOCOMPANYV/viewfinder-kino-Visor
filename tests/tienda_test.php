<?php
// php tests/tienda_test.php · SQLite en memoria exclusivamente, sin credenciales.
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../src/helpers.php';
function getDB(): PDO { global $db; return $db; }
if (isset($argv[1])) {
    $db = new PDO('sqlite::memory:');
    $db->exec("CREATE TABLE products(sku TEXT, name TEXT, archived INT, is_active INT, in_sheet INT, stock INT, cover_image_url TEXT, price_suggested INT, category TEXT, brand TEXT, gender TEXT, color TEXT)");
    $ins = $db->prepare("INSERT INTO products VALUES(?, 'Reloj', ?, ?, ?, ?, ?, ?, 'Dama', 'POEDAGAR','mujer','Azul')");
    foreach ([
        ['312-2',0,1,1,8,'foto',120000], ['312-3',0,1,1,1,'foto',0],
        ['vacio',0,1,1,null,'foto',100], ['agotado',0,1,1,0,'foto',100],
        ['oculto',1,1,1,6,'foto',100], ['inactivo',0,0,1,6,'foto',100],
        ['drive',0,1,0,6,'foto',100], ['sin-foto',0,1,1,1,'',100],
    ] as $row) $ins->execute($row);
    $db->exec('PRAGMA query_only=ON');
    $uri = '/api/tienda';
    parse_str($argv[1], $_GET);
    require __DIR__ . '/../src/controllers/tienda.php';
    exit;
}
foreach (['' => ['312-2','312-3'], 'q=312-3'=>['312-3'], 'pmin=50000'=>['312-2'],
    'marca[]=OTRA'=>[], 'skus[]=drive&skus[]=312-3&skus[]=vacio'=>['312-3'], 'facets=1'=>['POEDAGAR']] as $q=>$want) {
    $raw = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($q));
    $d = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $got = $d['facets']['brands'] ?? array_column($d['items'],'sku');
    if ($got !== $want || isset($d['items'][0]['stock'])) throw new Exception('Fallo en '.$q);
    echo "OK $q\n";
}
