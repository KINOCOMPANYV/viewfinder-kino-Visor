<?php
/**
 * Admin → Inventario externo (/admin/inventario-externo). SYS PLUS, etapa 1: solo simulación, apagada por defecto.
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
            redirect('/admin/inventario-externo?consulta=' . ExternalInventory::run($db, (string) ($_POST['caso'] ?? ''), ADMIN_USER));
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
            el visor ni SYS PLUS. Por ahora trabaja con <b>datos ficticios</b>; la conexión real llega en la siguiente etapa.</p>
        <?php if ($error): ?><p class="pb-help" style="color:var(--color-danger)">⚠️ <?= e($error) ?></p><?php endif; ?>

        <p class="pb-help">Modo: <b><?= e(ExternalInventory::MODES[$mode]) ?></b> · Última consulta completa: <b><?= e($when($last['created_at'] ?? null)) ?></b>
            · Corte de los datos: <b><?= e($when($last['cut_at'] ?? null)) ?></b> · Consultas automáticas: <b>apagadas</b></p>

        <div class="pb-bar" style="justify-content:flex-start">
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="modo">
                <input type="hidden" name="modo" value="<?= $mode === 'desactivado' ? 'simulacion' : 'desactivado' ?>">
                <button type="submit" class="btn btn-sm btn-secondary"><?= $mode === 'desactivado' ? 'Activar simulación' : 'Desactivar' ?></button>
            </form>
            <?php if ($mode === 'simulacion'): ?>
                <form method="post" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="consultar">
                    <label>Caso <select name="caso" class="form-input" style="width:auto">
                        <?php foreach (ExternalInventory::SCENARIOS as $k => $label): ?><option value="<?= $k ?>"><?= e($label) ?></option><?php endforeach; ?>
                    </select></label>
                    <button type="submit" class="btn btn-sm btn-primary">Consultar ahora</button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($run): ?>
            <h2 class="pb-title" style="font-size:1.05rem;margin-top:1.4rem">Consulta #<?= (int) $run['id'] ?> (datos ficticios)</h2>
            <?php if (!$result): ?>
                <p class="pb-help" style="color:var(--color-danger)">⛔ Bloqueada: <?= e($run['error']) ?> No se comparó nada.</p>
            <?php else: ?>
                <p class="pb-help">Corte <?= e($when($run['cut_at'])) ?> · <?= $num($run['received']) ?> datos recibidos en <?= $num($run['requests']) ?> consultas a SYS PLUS (simuladas).<br>
                    Stock: <b><?= $count('stock', 'cambio') ?></b> cambian, <?= $count('stock', 'igual') ?> iguales, <b><?= $count('stock', 'revisar') ?></b> por revisar.<br>
                    Precio: <b><?= $count('price', 'cambio') ?></b> cambian, <?= $count('price', 'igual') ?> iguales, <b><?= $count('price', 'revisar') ?></b> por revisar.</p>
                <?php if (!$run['cut_at']): ?><p class="pb-help" style="color:var(--color-warning)">⚠️ SYS PLUS no mandó una fecha de corte clara: estas diferencias no servirían para actualizar la Hoja master.</p><?php endif; ?>
                <?php if ($result['absent']): ?><p class="pb-help">No llegaron en la respuesta y conservan sus datos: <?= count($result['absent']) ?> (<?= e(implode(', ', array_slice($result['absent'], 0, 20))) ?>).</p><?php endif; ?>
                <div class="pb-table-wrap">
                    <table class="pb-table">
                        <thead><tr><th>Código</th><th>Stock Hoja master</th><th>Stock SYS PLUS</th><th>Stock</th><th>Precio Hoja master</th><th>Precio SYS PLUS</th><th>Precio</th><th>Nota</th></tr></thead>
                        <tbody>
                            <?php foreach ($result['rows'] as $r): ?>
                                <tr>
                                    <td data-h="Código"><?= e($r['sku']) ?></td>
                                    <td data-h="Stock Hoja master"><?= $num($r['stock_old']) ?></td>
                                    <td data-h="Stock SYS PLUS"><?= $num($r['stock_new']) ?></td>
                                    <td data-h="Stock"><?= e($labels[$r['stock']]) ?></td>
                                    <td data-h="Precio Hoja master"><?= $money($r['price_old']) ?></td>
                                    <td data-h="Precio SYS PLUS"><?= $money($r['price_new']) ?></td>
                                    <td data-h="Precio"><?= e($labels[$r['price']]) ?></td>
                                    <td data-h="Nota"><?= e($r['note']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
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
                                <td data-h="Caso"><?= e(ExternalInventory::SCENARIOS[$h['scenario']] ?? $h['scenario']) ?></td>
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
