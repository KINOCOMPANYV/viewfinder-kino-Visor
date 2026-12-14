<?php
/**
 * Prueba rápida de la regla foto ↔ código (sin BD): php tests/sku_match_test.php
 * Sale con código 1 si algo falla.
 */
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/helpers.php';

$fails = 0;
function check(string $label, $got, $want): void
{
    global $fails;
    $ok = $got === $want;
    if (!$ok) $fails++;
    echo ($ok ? 'OK   ' : 'FALLA') . " $label" . ($ok ? '' : ' → ' . var_export($got, true) . ' (esperado ' . var_export($want, true) . ')') . "\n";
}

// Solo existen S-640 y S-647: el combinado NO se pega a S-640 (queda libre para «Solo Drive»)
$idx = skuMatchIndex(['S-640', 'S-647', 'X6071']);
check('S-640+S-647-1.jpg sin producto propio', matchFileToProduct('S-640+S-647-1.jpg', $idx), null);
check('S-640.jpg sigue siendo de S-640', matchFileToProduct('S-640.jpg', $idx), ['S-640', 3]);
check('S-640-A.jpg sigue siendo de S-640', matchFileToProduct('S-640-A.jpg', $idx), ['S-640', 2]);
check('X6071+caja.jpg (texto, no código) sigue en X6071', matchFileToProduct('X6071+caja.jpg', $idx), ['X6071', 2]);
check('S-640 + S-647.jpg con espacios sigue en S-640', matchFileToProduct('S-640 + S-647.jpg', $idx), ['S-640', 2]);

// Con el combinado como producto: su foto exacta
$idx = skuMatchIndex(['S-640', 'S-640+S-647-1', 'S-640+S-647']);
check('S-640+S-647-1.jpg → su propio código', matchFileToProduct('S-640+S-647-1.jpg', $idx), ['S-640+S-647-1', 3]);
check('S-640+S-647.jpg → S-640+S-647', matchFileToProduct('S-640+S-647.jpg', $idx), ['S-640+S-647', 3]);
check('S-640+S-647 (2).jpg → S-640+S-647', matchFileToProduct('S-640+S-647 (2).jpg', $idx), ['S-640+S-647', 2]);

// «Solo Drive»: el nombre propone el código combinado
check('driveCodeFromName S-640+S-647-3.jpg', driveCodeFromName('S-640+S-647-3.jpg'), 'S-640+S-647-3');
check('driveCodeFromName C9081BL-2.png', driveCodeFromName('C9081BL-2.png'), 'C9081BL-2');

// Familia: S-640+S-647-2 → padre S-640+S-647-1, base de fotos genéricas S-640+S-647
$parents = computeParentSkuMap(['S-640+S-647-1' => ['sku' => 'S-640+S-647-1', 'name' => 'a'], 'S-640+S-647-2' => ['sku' => 'S-640+S-647-2', 'name' => 'b']]);
check('padre de S-640+S-647-2', $parents['S-640+S-647-2'], 'S-640+S-647-1');
check('base de fotos de la familia', productMediaBase('S-640+S-647-2', $parents), 'S-640+S-647');

// Condenados: condenar S-640 no condena el combinado
$cond = skuMatchIndex(['S-640']);
check('condenado S-640 no toca S-640+S-647-1.jpg', isCondemnedFile('S-640+S-647-1.jpg', $cond), false);
check('condenado S-640 sí toca S-640-A.jpg', isCondemnedFile('S-640-A.jpg', $cond), true);

// Código completo dentro de un nombre descriptivo (2026-12-09): por nombre completo, sin inventar
$idx = skuMatchIndex(['RELOJ', 'M:8445', 'M:8445-1', 'M:8445-3', 'M:8445-30', '1523L-25']);
check('«Reloj bicolor M8445-3 en soporte negro-1.png» → M:8445-3', matchFileToProduct('Reloj bicolor M8445-3 en soporte negro-1.png', $idx), ['M:8445-3', 1]);
check('«Reloj CURREN M_8445-1 sobre soporte negro-2.png» → M:8445-1', matchFileToProduct('Reloj CURREN M_8445-1 sobre soporte negro-2.png', $idx), ['M:8445-1', 1]);
check('«reloj completo.png» no es de RELOJ (sin números)', matchFileToProduct('reloj completo.png', $idx), null);
check('«RELOJ.png» exacto sigue siendo de RELOJ', matchFileToProduct('RELOJ.png', $idx), ['RELOJ', 3]);
check('M8445-3.jpg exacto', matchFileToProduct('M8445-3.jpg', $idx), ['M:8445-3', 3]);
check('M8445-3-A.jpg suffix', matchFileToProduct('M8445-3-A.jpg', $idx), ['M:8445-3', 2]);
check('foto M8445-35 no se pega al padre ni a -30', matchFileToProduct('foto M8445-35 lado.jpg', $idx), null);
check('dos códigos distintos: sin enlace', matchFileToProduct('combo M8445-1 y M8445-3.jpg', $idx), null);
check('Reloj JOEFOX … 1523L-25.png → 1523L-25', matchFileToProduct('Reloj JOEFOX negro con referencia 1523L-25.png', $idx), ['1523L-25', 1]);

echo $fails ? "\n$fails fallas\n" : "\nTodo bien\n";
exit($fails ? 1 : 0);
