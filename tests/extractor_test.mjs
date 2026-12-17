// Prueba del Extractor con una cotización real (texto del PDF 106776, datos del cliente cambiados).
// Uso: node tests/extractor_test.mjs
import { readFileSync } from 'node:fs';
import { looksLikeCode, parseTable, parseOrder, parsePastedList, money, buildLines } from '../assets/js/extractor_core.js';

let fail = 0;
const ok = (cond, msg) => { console.log((cond ? 'OK   ' : 'FALLA') + ' ' + msg); if (!cond) fail++; };

// Códigos con «+» (estuche pareja) cuentan como un solo código; un «+» suelto no
ok(looksLikeCode('S-640+S-647', false), 'S-640+S-647 es código');
ok(!looksLikeCode('S-640+', false), '«S-640+» no es código');
ok(!looksLikeCode('+S-640', false), '«+S-640» no es código');
ok(looksLikeCode('NO.2519A-5', false), 'NO.2519A-5 es código');

// Precios: siempre «$165.000» (punto de miles, sin decimales), sea cual sea la forma de entrada
for (const [i, e] of [['55000,00', '$55.000'], ['55,000.00', '$55.000'], ['55.000', '$55.000'], ['$295,000.00', '$295.000'], ['165.000,00', '$165.000'], ['$12.500,60', '$12.501'], [150000, '$150.000'], ['', '']])
    ok(money(i) === e, 'money(' + JSON.stringify(i) + ') = ' + e + ' (salió ' + money(i) + ')');

const lines = JSON.parse(readFileSync(new URL('./fixtures/cotizacion_106776.json', import.meta.url), 'utf8'));
const r = parseTable(lines);
ok(r !== null, 'se reconoce como cotización en tabla');
const by = Object.fromEntries(r.items.map((it) => [it.code, it]));
ok(by['S-640+S-647'] && by['S-640+S-647'].qty === 10 && by['S-640+S-647'].price === 22000, 'S-640+S-647 × 10 a 22,000');
ok(by['S-640E'] && by['S-640E'].qty === 7, 'S-640E × 7');
ok(by['S-647E'] && by['S-647E'].qty === 8, 'S-647E × 8');
ok(by['NO.2519A-5'] && by['NO.2519A-9'], 'NO.2519A-5 y NO.2519A-9');
ok(r.order.total === 4964000, 'TOTAL del PDF 4,964,000 (leído: ' + r.order.total + ')');
ok(r.order.totalOk === true, 'la suma de las líneas coincide con el TOTAL');
ok(!r.map.some((m) => m.tag === '⚠ línea sin leer'), 'ninguna línea sin leer');

// Recibo c-5921: descripción en dos líneas y la cantidad «1x» en la segunda («1967G-4 (C18) … PLA-» / «1x TA/NEGRO …»)
const L = (text, cells) => ({ page: 1, text, cells: cells || [text], bold: (cells || [text]).map(() => false) });
const rec = parseOrder([
    L('Recibo #c-5921'), L('3 artículos'),
    L('5x 674B-1 POEDAGAR $430,000.00', ['5x 674B-1 POEDAGAR', '$430,000.00']),
    L('1967G-4 (C18) RELOJ JOEFOX BICOLOR PLA-'),
    L('1x TA/NEGRO TIPO INVICTA ANA-DIG METÁLICO $130,000.00', ['1x TA/NEGRO TIPO INVICTA ANA-DIG METÁLICO', '$130,000.00']),
    L('2x 810-C1 RELOJ $100,000.00', ['2x 810-C1 RELOJ', '$100,000.00']),
    L('Total: $660,000.00'), L('Cant: 8'),
]);
const rb = Object.fromEntries(rec.items.map((it) => [it.code, it]));
ok(rb['1967G-4'] && rb['1967G-4'].qty === 1 && rb['1967G-4'].price === 130000, '1967G-4 × 1 a 130,000 (cantidad en la 2.ª línea)');
ok(rec.items.length === 3 && !rb['1x'], '3 artículos, sin código falso «1x»');
ok(rec.order.totalOk === true && rec.warnings.length === 0, 'recibo cuadra sin avisos (' + (rec.warnings.join(' | ') || 'ninguno') + ')');
// Listado pegado (sin PDF): «código cantidad precio», Excel con tabulaciones, «5x CÓDIGO», sin precio, líneas que no son código
const pl = parsePastedList('codigo cantidad precio\nM8291-1 3 45000\nM:8291-2\t\t2\tUNIDAD\t\t$45,000.00\n5x 674B-1\nS-640+S-647, 10, 22000\n\nM8324-4');
const pb = Object.fromEntries(pl.items.map((it) => [it.code, it]));
ok(pl.items.length === 5 && pl.bad.length === 1, 'listado pegado: 5 líneas leídas, 1 encabezado saltado');
ok(pb['M8291-1'].qty === 3 && pb['M8291-1'].price === 45000, 'M8291-1 × 3 a 45000');
ok(pb['M:8291-2'].qty === 2 && pb['M:8291-2'].price === 45000, 'texto de «Copiar resultado» (con UNIDAD) se vuelve a leer');
ok(pb['674B-1'].qty === 5 && pb['674B-1'].price === null, '«5x 674B-1» sin precio');
ok(pb['S-640+S-647'].qty === 10 && pb['S-640+S-647'].price === 22000, 'separado por comas');
ok(pb['M8324-4'].qty === 1, 'sin cantidad = 1');
console.log(r.items.length + ' artículos, ' + r.order.unitsFound + ' unidades. Avisos: ' + (r.warnings.join(' | ') || 'ninguno'));
// (el resultado final se evalúa al terminar el archivo)

// Cantidad pegada a la descripción («HOMBR1 UNIDAD …»): 866B-5 y 866B-4 deben salir
const G = (t) => ({ page: 1, text: t, cells: [t], bold: [false] });
const gl = parseTable([
    G('CODIGO PRODUCTO CANT UNIDAD DESC PRECIO TOTAL'),
    G('302B-1 POEDAGAR CRONOGRAFO HOMBRE 1 UNIDAD 0.00 50,000.00 50,000'),
    G('866B-5 POEDAGAR CRONOGRAFO CUADRADO METAL HOMBR1 UNIDAD 0.00 55,000.00 55,000'),
    G('866B-4 POEDAGAR CRONOGRAFO CUADRADO METAL HOMBR1 UNIDAD 0.00 55,000.00 55,000'),
    G('TOTAL : $160,000.00'),
]);
const gb = Object.fromEntries(gl.items.map((it) => [it.code, it]));
ok(gb['866B-5'] && gb['866B-5'].qty === 1 && gb['866B-4'] && gb['866B-4'].price === 55000, '866B-5 y 866B-4 con cantidad pegada se leen');
ok(gl.order.totalOk === true && gl.warnings.length === 0, 'cuadra sin avisos (' + (gl.warnings.join(' | ') || 'ninguno') + ')');

// 2026-12-09: PDF con guion «‑» (no separable) / «＋» / guion suave en «S-640+S-647»: antes salía «cantidad sin código»
for (const raw of ['3x S\u2011640+S\u2011647 DIGITAL 7L', '3x S-640\uFF0BS-647 DIGITAL 7L', '3x S-640+S-\u00AD647 DIGITAL 7L']) {
    const pl = (str, x, y) => ({ str, x, y, w: str.length * 5, h: 10 });
    const ls = [...buildLines(3, [pl('1 artículos', 0, 300)]), ...buildLines(3, [pl(raw, 0, 200), pl('$132,000.00', 400, 200)]),
        ...buildLines(3, [pl('Total: $132,000.00', 0, 100)])];
    const o = parseOrder(ls);
    ok(o.items.length === 1 && o.items[0].code === 'S-640+S-647' && o.items[0].qty === 3 && o.warnings.length === 0,
        'carácter raro en ' + JSON.stringify(raw) + ' → S-640+S-647 × 3 (' + (o.warnings.join(' | ') || o.items.map((i) => i.code).join(',')) + ')');
}
ok(parsePastedList('S\u2013640+S\u2013647 2').items[0]?.code === 'S-640+S-647', 'listado pegado con guion «–» → S-640+S-647');
// Lista real 2026-12-16: la variante iba separada del código («675B -4») y salía «675B» a -$4
const sp = parsePastedList('675B -4\n839B - 8 2\n825B- 3\n613B-2 1');
ok(sp.items.map((i) => i.code).join() === '675B-4,839B-8,825B-3,613B-2' && sp.items.every((i) => i.price === null),
    '«675B -4» / «839B - 8» / «825B- 3» → código con variante, sin precio negativo (' + sp.items.map((i) => i.code + ':' + i.price).join(' ') + ')');
ok(sp.items[1].qty === 2, '«839B - 8 2» → cantidad 2');
// Lista sin precios (Pedido.pdf 2026-12-17: «Código | Unidades», «Total 13» son unidades): sin avisos de precio ni de suma
const np = parseOrder([L('Código Unidades', ['Código', 'Unidades']), L('C9051L-1 2', ['C9051L-1', '2']), L('M:8329-2 3', ['M:8329-2', '3']), L('312-2 2', ['312-2', '2']), L('Total 7', ['Total', '7'])]);
ok(np.items.length === 3 && np.warnings.length === 0 && np.order.unitsPdf === 7 && np.order.unitsFound === 7, 'lista sin precios: 3 códigos, 7 unidades, sin avisos (' + (np.warnings.join(' | ') || 'ninguno') + ')');
process.exit(fail ? 1 : 0);
