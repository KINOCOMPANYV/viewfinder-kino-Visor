<?php
// php tests/kinotrace_test.php — reglas de seguridad y lectura de códigos de KinoTrace
function env(string $k, string $d = ''): string { return $d; }
require __DIR__ . '/../src/services/KinoTrace.php';
$f = 0;
function t($ok, $n) { global $f; echo ($ok ? 'ok   ' : 'FALLA ') . $n . "\n"; if (!$ok) $f++; }
t(KinoTrace::isPdfUrl('https://kino-trace.com/pdf.php?r=1&e=2&s=3'), 'pdf válido');
t(KinoTrace::isPdfUrl('https://alfa.kino-trace.com/pdf.php?r=1'), 'subdominio válido');
t(!KinoTrace::isPdfUrl('http://kino-trace.com/pdf.php'), 'rechaza http');
t(!KinoTrace::isPdfUrl('https://evilkino-trace.com/pdf.php'), 'rechaza dominio parecido');
t(!KinoTrace::isPdfUrl('https://kino-trace.com@evil.com/pdf.php'), 'rechaza usuario@');
t(!KinoTrace::isPdfUrl('https://kino-trace.com:8080/pdf.php'), 'rechaza puerto');
t(!KinoTrace::isPdfUrl('https://kino-trace.com/otro.php'), 'rechaza otra ruta');
t(!KinoTrace::isPdfUrl('https://169.254.169.254/pdf.php'), 'rechaza IP');
t(KinoTrace::parseCodes("a-1\tx\nA-1\n\nb-2, 5\n") === ['a-1', 'b-2'], 'códigos: 1ª columna, sin duplicados');
t(count(KinoTrace::parseCodes(implode("\n", range(1, 600)))) === 500, 'máx. 500');
t(!KinoTrace::configured(), 'sin clave = cerrado');
exit($f ? 1 : 0);
