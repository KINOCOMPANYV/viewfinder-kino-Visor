<?php
/**
 * Admin → Inventario externo (/admin/inventario-externo). SYS PLUS, apagado por defecto: simulación o solo lectura.
 * Muestra las diferencias de stock y precio; no hay botón ni ruta para aplicarlas. La lógica está en ExternalInventory.
 */
require_once __DIR__ . '/../services/ExternalInventory.php';

$db = getDB();
$error = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!verifyCsrf()) throw new RuntimeException('La sesión expiró: recarga la página.');
        if (($_POST['accion'] ?? '') === 'modo') {
            ExternalInventory::setMode($db, (string) ($_POST['modo'] ?? ''));
            redirect('/admin/inventario-externo');
        }
        if (($_POST['accion'] ?? '') === 'consultar') {
            @set_time_limit(240); // la lectura completa tarda unos 10 s; con reintento, más
            redirect('/admin/inventario-externo?consulta=' . ExternalInventory::run($db, (string) ($_POST['modo'] ?? ''), (string) ($_POST['caso'] ?? ''), ADMIN_USER));
        }
        throw new RuntimeException('Acción desconocida.');
    } catch (\Throwable $e) {
        $error = $e instanceof RuntimeException && !$e instanceof PDOException ? $e->getMessage() : 'No se pudo guardar. Si el visor se acaba de actualizar, espera un minuto (migración 049).';
    }
}

$mode = ExternalInventory::mode($db);
$history = [];
$last = $run = null;
try {
    $history = ExternalInventory::history($db);
    $last = ExternalInventory::lastOk($db);
    $id = (int) ($_GET['consulta'] ?? 0);
    $run = $id ? ExternalInventory::find($db, $id) : null;
    if ($id && !$run) $error ??= 'No encontré esa consulta.';
} catch (PDOException $e) {
    $error ??= 'Falta la tabla de consultas (migración 049): se crea al reiniciar el visor.';
}
$result = $run ? json_decode((string) $run['result_json'], true) : null;
$num = fn($x) => $x === null ? '—' : number_format((float) $x, 0, ',', '.');
$money = fn($x) => $x === null ? '—' : '$' . number_format((float) $x, 0, ',', '.');
$labels = ['cambio' => 'Cambia', 'igual' => 'Igual', 'revisar' => 'Por revisar'];
$count = fn(string $field, string $status) => count(array_filter($result['rows'] ?? [], fn($r) => $r[$field] === $status));
$when = fn($d) => $d ? substr($d, 0, 16) : '—';
$fake = !$run || $run['mode'] === 'simulacion';
// Por defecto, el resumen por categoría de la Hoja master; las consultas viejas no la tienen
$codes = $result['codes'] ?? [];
$catOf = fn($r) => $r['category'] ?? ExternalInventory::NO_CATEGORY;
$views = ['categorias' => 'Por categoría', 'pendiente' => 'Cambia o por revisar', 'stock' => 'Cambia el stock', 'precio' => 'Cambia el precio', 'revisar' => 'Por revisar',
    'codigos' => 'Repetidos y códigos', 'faltan' => 'No están en SYS PLUS', 'solo' => ExternalInventory::ONLY_SYS, 'todo' => 'Todo'];
$summary = []; // [categoría => cantidades]
$add = function (string $cat, string $what) use (&$summary) {
    $summary[$cat] ??= ['total' => 0, 'stock' => 0, 'price' => 0, 'revisar' => 0, 'codigos' => 0, 'faltan' => 0];
    $summary[$cat][$what]++;
};
foreach ($result['rows'] ?? [] as $r) {
    $add($catOf($r), 'total');
    foreach (['stock', 'price'] as $f) if ($r[$f] === 'cambio') $add($catOf($r), $f);
    if ($r['stock'] === 'revisar' || $r['price'] === 'revisar') $add($catOf($r), 'revisar');
}
$absent = array_map(fn($sku) => ['sku' => (string) $sku, 'category' => $result['categories'][$sku] ?? ExternalInventory::NO_CATEGORY], $result['absent'] ?? []);
foreach ($absent as $r) { $add($r['category'], 'total'); $add($r['category'], 'faltan'); }
$only = array_map(fn($sku) => ['sku' => (string) $sku, 'category' => ExternalInventory::ONLY_SYS], $result['unknown'] ?? []);
foreach ($only as $r) $add($r['category'], 'total');
foreach ($codes as $r) $add($r['category'], 'codigos');
uksort($summary, fn($a, $b) => [$a === ExternalInventory::ONLY_SYS, $a === ExternalInventory::NO_CATEGORY, mb_strtoupper((string) $a)] <=> [$b === ExternalInventory::ONLY_SYS, $b === ExternalInventory::NO_CATEGORY, mb_strtoupper((string) $b)]);

$cat = is_string($_GET['cat'] ?? null) && isset($summary[$_GET['cat']]) ? $_GET['cat'] : '';
$view = is_string($_GET['ver'] ?? null) && isset($views[$_GET['ver']]) ? $_GET['ver'] : ($cat === '' ? 'categorias' : 'pendiente');
$rows = match ($view) {
    'categorias' => [],
    'codigos' => $codes,
    'faltan' => $absent,
    'solo' => $only,
    default => array_filter($result['rows'] ?? [], fn($r) => match ($view) {
        'stock' => $r['stock'] === 'cambio',
        'precio' => $r['price'] === 'cambio',
        'revisar' => $r['stock'] === 'revisar' || $r['price'] === 'revisar',
        'todo' => true,
        default => $r['stock'] !== 'igual' || $r['price'] !== 'igual',
    }),
};
$rows = array_values(array_filter($rows, fn($r) => $cat === '' || $catOf($r) === $cat));
$order = array_flip(array_keys($summary));
usort($rows, fn($a, $b) => $order[$catOf($a)] <=> $order[$catOf($b)]); // estable: dentro de la categoría queda el orden de la consulta
$flagged = []; // [código => tipos] para marcarlo en todas las vistas
foreach ($codes as $c) $flagged[$c['sku']][$c['kind']] = ExternalInventory::CODE_KINDS[$c['kind']];
$mark = fn($sku) => isset($flagged[$sku]) ? '<br><small style="color:var(--color-warning)">⚠️ ' . e(implode(' · ', $flagged[$sku])) . '</small>' : '';
$plain = in_array($view, ['faltan', 'solo'], true); // solo la lista de códigos
$pages = max(1, (int) ceil(count($rows) / 300));
$page = min($pages, max(1, (int) ($_GET['p'] ?? 1)));
$link = fn(string $ver, int $p = 1, ?string $c = null) => e('/admin/inventario-externo?' . http_build_query(['consulta' => (int) $run['id'], 'ver' => $ver, 'p' => $p] + (($c ?? $cat) !== '' ? ['cat' => $c ?? $cat] : [])));
$missing = SysPlusApi::missing();
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventario externo · Admin Sistema Kino Company SAS V1</title>
    <style>body{background:var(--color-bg,#161618);color:var(--color-text,#f5f5f7)}</style>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
</head>

<body>
    <header class="header">
        <div class="container header-inner">
            <a href="/admin" class="logo"><span class="logo-icon">SK</span> Sistema Kino Company SAS V1 · Admin</a>
            <a href="/admin/logout" class="btn btn-sm btn-secondary">Cerrar Sesión</a>
        </div>
    </header>

    <main class="container pb-main">
        <?php $adminNav = 'externo'; include __DIR__ . '/../../templates/admin/partials/nav.php'; ?>
        <h1 class="pb-title">🔌 Inventario externo (SYS PLUS)</h1>
        <p class="pb-help">Compara el <b>stock</b> y los <b>precios</b> de SYS PLUS con la Hoja master. <b>Solo compara:</b> no cambia la Hoja master,
            el visor ni SYS PLUS. La <b>simulación</b> usa datos ficticios; <b>solo lectura</b> consulta SYS PLUS y la Hoja master cuando tú lo pides.</p>
        <?php if ($error): ?><p class="pb-help" style="color:var(--color-danger)">⚠️ <?= e($error) ?></p><?php endif; ?>

        <p class="pb-help">Modo: <b><?= e(ExternalInventory::MODES[$mode]) ?></b> · Última consulta completa: <b><?= e($when($last['created_at'] ?? null)) ?></b>
            · Corte de los datos: <b><?= e($when($last['cut_at'] ?? null)) ?></b> · Consultas automáticas: <b>apagadas</b></p>

        <div class="pb-bar" style="justify-content:flex-start">
            <form method="post" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="modo">
                <label>Modo <select name="modo" class="form-input" style="width:auto">
                    <?php foreach (ExternalInventory::MODES as $k => $label): ?><option value="<?= $k ?>"<?= $k === $mode ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                </select></label>
                <button type="submit" class="btn btn-sm btn-secondary">Cambiar modo</button>
            </form>
            <?php if ($mode === 'simulacion' || ($mode === 'lectura' && !$missing)): ?>
                <form method="post" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Consultando…'">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="consultar"><input type="hidden" name="modo" value="<?= $mode ?>">
                    <?php if ($mode === 'simulacion'): ?>
                        <label>Caso <select name="caso" class="form-input" style="width:auto">
                            <?php foreach (ExternalInventory::SCENARIOS as $k => $label): ?><option value="<?= $k ?>"><?= e($label) ?></option><?php endforeach; ?>
                        </select></label>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-sm btn-primary">Consultar ahora</button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($mode === 'lectura'): ?>
            <p class="pb-help">Conexión: <b><?= e((string) parse_url(SysPlusApi::url(), PHP_URL_HOST)) ?></b><?= SysPlusApi::url() === SysPlusApi::SANDBOX ? ' (entorno de pruebas de SYS PLUS)' : '' ?> ·
                <?= $missing ? '<b style="color:var(--color-danger)">Faltan variables en Railway: ' . e(implode(', ', $missing)) . '</b>' : 'acceso configurado. La consulta tarda unos 15 segundos.' ?></p>
        <?php endif; ?>

        <?php if ($run): ?>
            <h2 class="pb-title" style="font-size:1.05rem;margin-top:1.4rem">Consulta #<?= (int) $run['id'] ?> (<?= $fake ? 'datos ficticios' : 'SYS PLUS' ?>)</h2>
            <?php if (!$result): ?>
                <p class="pb-help" style="color:var(--color-danger)">⛔ Bloqueada: <?= e($run['error']) ?> No se comparó nada.</p>
            <?php else: ?>
                <p class="pb-help">Corte <?= e($when($run['cut_at'])) ?> · <?= $num($run['received']) ?> artículos recibidos.<br>
                    Stock: <b><?= $count('stock', 'cambio') ?></b> cambian, <?= $count('stock', 'igual') ?> iguales, <b><?= $count('stock', 'revisar') ?></b> por revisar.<br>
                    Precio: <b><?= $count('price', 'cambio') ?></b> cambian, <?= $count('price', 'igual') ?> iguales, <b><?= $count('price', 'revisar') ?></b> por revisar.</p>
                <?php if (!$run['cut_at']): ?><p class="pb-help" style="color:var(--color-warning)">⚠️ SYS PLUS no manda la fecha de corte: estas diferencias sirven para comparar, no para actualizar la Hoja master.</p><?php endif; ?>
                <?php if (!empty($result['repaired'])): ?><p class="pb-help">Códigos dañados por el formato de fecha, convertidos en esta comparación: <b><?= $num(count($result['repaired'])) ?></b>. Son filas repetidas: no se suman, y si su stock o precio no coincide queda «Por revisar».</p><?php endif; ?>
                <?php if ($result['absent']): ?><p class="pb-help">En la Hoja master pero no en SYS PLUS (conservan sus datos): <?= $num(count($result['absent'])) ?> (<?= e(implode(', ', array_slice($result['absent'], 0, 20))) ?><?= count($result['absent']) > 20 ? '…' : '' ?>).</p><?php endif; ?>
                <?php if ($result['unknown']): ?><p class="pb-help">En SYS PLUS pero no en la Hoja master (no se crean): <?= $num(count($result['unknown'])) ?> (<?= e(implode(', ', array_slice($result['unknown'], 0, 20))) ?><?= count($result['unknown']) > 20 ? '…' : '' ?>).</p><?php endif; ?>
                <?php if ($codes): ?><p class="pb-help" style="color:var(--color-warning)">⚠️ Repetidos y discrepancias de código: <b><?= $num(count($codes)) ?></b> (<a href="<?= $link('codigos', 1, '') ?>">ver la lista</a>).</p><?php endif; ?>
                <div class="pb-tabs"><?php foreach ($views as $k => $label): ?><a href="<?= $link($k, 1, $k === 'categorias' ? '' : null) ?>"<?= $k === $view ? ' class="active"' : '' ?>><?= e($label) ?></a><?php endforeach; ?></div>
                <?php if ($view === 'categorias'): ?>
                    <div class="pb-table-wrap">
                        <table class="pb-table">
                            <thead><tr><th>Categoría</th><th>Códigos</th><th>Cambia el stock</th><th>Cambia el precio</th><th>Por revisar</th><th>Repetidos y códigos</th><th>No están en SYS PLUS</th></tr></thead>
                            <tbody>
                                <?php foreach ($summary as $name => $n): $name = (string) $name; ?>
                                    <tr>
                                        <td data-h="Categoría"><a href="<?= $link($name === ExternalInventory::ONLY_SYS ? 'solo' : 'todo', 1, $name) ?>"><?= e($name) ?></a></td>
                                        <td data-h="Códigos"><?= $num($n['total']) ?></td>
                                        <?php foreach (['stock' => ['stock', 'Cambia el stock'], 'price' => ['precio', 'Cambia el precio'], 'revisar' => ['revisar', 'Por revisar'], 'codigos' => ['codigos', 'Repetidos y códigos'], 'faltan' => ['faltan', 'No están en SYS PLUS']] as $f => [$ver, $h]): ?>
                                            <td data-h="<?= $h ?>"><?= $n[$f] ? '<a href="' . $link($ver, 1, $name) . '">' . $num($n[$f]) . '</a>' : '0' ?></td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <form method="get" class="pb-help">
                        <input type="hidden" name="consulta" value="<?= (int) $run['id'] ?>"><input type="hidden" name="ver" value="<?= e($view) ?>">
                        <label>Categoría <select name="cat" class="form-input" style="width:auto" onchange="this.form.submit()">
                            <option value="">Todas</option>
                            <?php foreach (array_keys($summary) as $name): $name = (string) $name; ?><option value="<?= e($name) ?>"<?= $name === $cat ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
                        </select></label>
                    </form>
                    <p class="pb-help"><?= $num(count($rows)) ?> códigos · página <?= $page ?> de <?= $pages ?>
                        <?php if ($page > 1): ?> <a href="<?= $link($view, $page - 1) ?>">← Anterior</a><?php endif; ?>
                        <?php if ($page < $pages): ?> <a href="<?= $link($view, $page + 1) ?>">Siguiente →</a><?php endif; ?></p>
                    <div class="pb-table-wrap">
                        <table class="pb-table">
                            <thead><tr><th>Categoría</th><th>Código</th><?php if ($view === 'codigos'): ?><th>Otro código</th><th>Qué pasa</th><th>Detalle</th><?php elseif (!$plain): ?><th>Stock Hoja master</th><th>Stock SYS PLUS</th><th>Stock</th><th>Precio Hoja master</th><th>Precio SYS PLUS</th><th>Precio</th><th>Nota</th><?php endif; ?></tr></thead>
                            <tbody>
                                <?php foreach (array_slice($rows, ($page - 1) * 300, 300) as $r): ?>
                                    <tr>
                                        <td data-h="Categoría"><?= e($catOf($r)) ?></td>
                                        <td data-h="Código"><?= e($r['sku']) ?><?= $view === 'codigos' ? '' : $mark($r['sku']) ?></td>
                                        <?php if ($view === 'codigos'): ?>
                                            <td data-h="Otro código"><?= e($r['other'] !== '' ? $r['other'] : '—') ?></td>
                                            <td data-h="Qué pasa"><?= e(ExternalInventory::CODE_KINDS[$r['kind']]) ?></td>
                                            <td data-h="Detalle"><?= e($r['note']) ?></td>
                                        <?php elseif (!$plain): ?>
                                            <td data-h="Stock Hoja master"><?= $num($r['stock_old']) ?></td>
                                            <td data-h="Stock SYS PLUS"><?= $num($r['stock_new']) ?></td>
                                            <td data-h="Stock"><?= e($labels[$r['stock']]) ?></td>
                                            <td data-h="Precio Hoja master"><?= $money($r['price_old']) ?></td>
                                            <td data-h="Precio SYS PLUS"><?= $money($r['price_new']) ?></td>
                                            <td data-h="Precio"><?= e($labels[$r['price']]) ?></td>
                                            <td data-h="Nota"><?= e($r['note']) ?></td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($history): ?>
            <h2 class="pb-title" style="font-size:1.05rem;margin-top:1.4rem">Historial de consultas</h2>
            <div class="pb-table-wrap">
                <table class="pb-table">
                    <thead><tr><th>Consulta</th><th>Fecha (Colombia)</th><th>Caso</th><th>Peticiones</th><th>Resultado</th></tr></thead>
                    <tbody>
                        <?php foreach ($history as $h): ?>
                            <tr>
                                <td data-h="Consulta"><a href="/admin/inventario-externo?consulta=<?= (int) $h['id'] ?>">#<?= (int) $h['id'] ?></a></td>
                                <td data-h="Fecha"><?= e($when($h['created_at'])) ?> · <?= e($h['created_by']) ?></td>
                                <td data-h="Caso"><?= $h['mode'] === 'lectura' ? 'Lectura de SYS PLUS' : 'Simulación: ' . e(ExternalInventory::SCENARIOS[$h['scenario']] ?? $h['scenario']) ?></td>
                                <td data-h="Peticiones"><?= (int) $h['requests'] ?></td>
                                <td data-h="Resultado"><?= $h['status'] === 'completa' ? 'Completa' : 'Bloqueada: ' . e($h['error']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </main>
</body>

</html>
