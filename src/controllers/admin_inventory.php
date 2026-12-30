<?php
/**
 * Admin → Inventario (/admin/inventario). Subir el archivo de SYS o de KYTE en dos pasos:
 *   1. Vista previa: compara con la Hoja master y muestra qué cambia y qué queda «Por revisar» (no escribe nada).
 *   2. Aplicar: escribe la Hoja master, la relee y solo entonces actualiza el visor. Cada carga se puede revertir.
 * La lógica está en InventoryLoad.
 */
require_once __DIR__ . '/../services/InventoryLoad.php';
require_once __DIR__ . '/../services/XlsxWriter.php';

$error = null;
$id = (int) ($_POST['id'] ?? $_GET['carga'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!verifyCsrf()) throw new RuntimeException('La sesión expiró: recarga la página.');
        @set_time_limit(180);
        $db = getDB();
        $accion = $_POST['accion'] ?? '';
        if ($accion === 'aplicar') {
            $r = InventoryLoad::apply($db, $id);
            $status = InventoryLoad::load($db, $id)['status']; // el mensaje dice cómo quedó la carga, no solo este intento
            $_SESSION['inv_flash'] = match ($status) {
                'aplicada' => "✅ Aplicada y sincronizada: {$r['applied']} códigos confirmados en la Hoja master y el visor.",
                'pendiente' => "⚠️ Aplicada en Master, pendiente de sincronización: " . count($r['missing']) . " códigos NO están en el visor (corre Admin → Sincronizar → hoja).",
                'incompleta' => "⚠️ Incompleta: {$r['applied']} códigos confirmados en este intento. Revisa lo siguiente:",
                default => '⚠️ No se cambió nada: la Hoja master cambió desde la vista previa. Vuelve a subir el archivo.',
            };
            $_SESSION['inv_diffs'] = array_slice(array_merge($r['diffs'], array_map(fn($s) => "$s: no está en el visor", $r['missing'])), 0, 100);
        } elseif ($accion === 'revertir') {
            $r = InventoryLoad::revert($db, $id);
            $_SESSION['inv_flash'] = $r['skipped']
                ? "⚠️ Reversión INCOMPLETA: {$r['reverted']} códigos devueltos y " . count($r['skipped']) . ' siguen sin restaurar:'
                : "✅ Carga revertida: {$r['reverted']} códigos.";
            $_SESSION['inv_diffs'] = array_slice($r['skipped'], 0, 100);
        } elseif ($accion === 'crear') {
            // Agrega a la Hoja master los códigos SYS con existencias que faltan (acción explícita, solo del admin)
            if (!isAdminLoggedIn()) throw new RuntimeException('Crear productos en la Hoja master es solo del administrador.');
            $summary = json_decode((string) InventoryLoad::load($db, $id)['summary'], true);
            if (empty($summary['crear'])) throw new RuntimeException('No hay códigos pendientes por crear.');
            if (!acquireSyncLock($db)) throw new RuntimeException(SYNC_BUSY_MESSAGE);
            $r = SheetWriter::appendProducts($db, array_map(fn($c) => ['price' => null] + $c, $summary['crear']));
            $load = InventoryLoad::load($db, $id);
            $cutNew = $db->prepare("INSERT IGNORE INTO inventory_sku_cuts (sku, cut_at, load_id) VALUES (?, ?, ?)");
            foreach ($summary['crear'] as $c) $cutNew->execute([mb_substr(InventoryImport::exactKey($c['code']), 0, 100), $load['cut_at'], $id]);
            $summary['crear'] = [];
            $db->prepare("UPDATE inventory_loads SET summary = ? WHERE id = ?")->execute([json_encode($summary, JSON_UNESCAPED_UNICODE), $id]);
            $_SESSION['inv_flash'] = "✅ Creados en la Hoja master: {$r['creados']} códigos" . ($r['existentes'] ? " ({$r['existentes']} ya estaban)" : '')
                . ($r['sin_familia'] ? '. Sin categoría (complétala en la hoja): ' . implode(', ', array_slice($r['sin_familia'], 0, 15)) : '')
                . '. Ahora corre Admin → Sincronizar → hoja.';
        } else {
            $up = $_FILES['archivo'] ?? null;
            if (!$up || $up['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Elige el archivo de SYS o de KYTE (.xlsx o .csv).');
            // Fecha de corte: la escribe la persona (los archivos no traen una fecha fiable). Hora de Colombia.
            $tz = new DateTimeZone('America/Bogota');
            $cut = DateTime::createFromFormat('Y-m-d\TH:i', (string) ($_POST['corte'] ?? ''), $tz);
            if (!$cut || $cut->format('Y-m-d\TH:i') !== $_POST['corte']) throw new RuntimeException('Escribe la fecha y hora de corte: cuándo se sacó el archivo del sistema.');
            if ($cut > new DateTime('+10 minutes', $tz)) throw new RuntimeException('La fecha de corte está en el futuro.');
            $id = InventoryLoad::preview($db, InventoryImport::readFile($up['tmp_name'], $up['name']), $up['name'],
                hash_file('sha256', $up['tmp_name']), $cut->format('Y-m-d H:i:00'), userName());
        }
        redirect('/admin/inventario?carga=' . $id);
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }
}

$flash = $_SESSION['inv_flash'] ?? null;
$diffs = $_SESSION['inv_diffs'] ?? [];
unset($_SESSION['inv_flash'], $_SESSION['inv_diffs']);

$db = getDB();
InventoryLoad::syncState($db); // lo que ya llegó al visor deja de figurar como pendiente
$load = null;
$rows = [];
$count = ['cambio' => 0, 'igual' => 0, 'revisar' => 0];
if ($id) {
    try {
        $load = InventoryLoad::load($db, $id);
        $st = $db->prepare("SELECT * FROM inventory_load_rows WHERE load_id = ? ORDER BY FIELD(status, 'revisar', 'cambio', 'igual'), sku");
        $st->execute([$id]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) $count[$r['status']]++;
    } catch (\Throwable $e) {
        $error ??= $e->getMessage();
    }
}
$summary = $load ? (json_decode((string) $load['summary'], true) ?: []) : [];
$v = fn($x) => $x === null || $x === '' ? '—' : number_format((float) $x, 0, '.', ',');
$labels = ['revisar' => 'Por revisar', 'cambio' => 'Cambia', 'igual' => 'Igual'];
$states = ['revision' => 'Por revisar (sin aplicar)', 'aplicada' => 'Aplicada y sincronizada', 'pendiente' => 'Aplicada en Master, pendiente de sincronización', 'incompleta' => 'Incompleta', 'revertida' => 'Revertida', 'parcial' => 'Revertida en parte', 'escribiendo' => 'Interrumpida: aplicar o revertir', 'descartada' => 'Descartada'];

if ($load && isset($_GET['descargar'])) {
    $sheet = [['Código', 'Código en el archivo', 'Resultado', 'Stock antes', 'Stock nuevo', 'Diferencia', 'Nota']];
    foreach ($rows as $r) $sheet[] = [$r['sku'], $r['file_code'], $labels[$r['status']], $r['old_stock'], $r['new_stock'], $r['old_stock'] === null || $r['new_stock'] === null ? null : $r['new_stock'] - $r['old_stock'], $r['note']];
    $missing = [['Código del archivo que no está en la Hoja master']];
    foreach ($summary['faltan'] ?? [] as $code) $missing[] = [$code];
    $bin = XlsxWriter::build(['Carga' => ['rows' => $sheet, 'widths' => [18, 18, 14, 12, 12, 12, 55]], 'No están' => ['rows' => $missing, 'widths' => [46]]]);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="Carga_' . $load['source'] . '_' . $load['id'] . '.xlsx"');
    header('Content-Length: ' . strlen($bin));
    echo $bin;
    exit;
}
$history = $db->query("SELECT id, source, file_name, cut_at, status, created_by, created_at FROM inventory_loads ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
$only = isset($labels[$_GET['ver'] ?? '']) ? $_GET['ver'] : '';
$filtered = $only ? array_values(array_filter($rows, fn($r) => $r['status'] === $only)) : $rows;
$pages = max(1, (int) ceil(count($filtered) / 500));
$page = min($pages, max(1, (int) ($_GET['p'] ?? 1)));
$shown = array_slice($filtered, ($page - 1) * 500, 500);
$dif = fn($r) => $r['old_stock'] === null || $r['new_stock'] === null ? '—' : sprintf('%+d', $r['new_stock'] - $r['old_stock']);
?>
<!DOCTYPE html>
<html lang="es"<?= adminUiV2() ? ' data-default-theme="light"' : '' ?>>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventario · Admin Sistema Kino V1</title>
    <style>body{background:var(--color-bg,#161618);color:var(--color-text,#f5f5f7)}</style>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
</head>

<?php $adminNav = 'inventario'; include __DIR__ . '/../../templates/admin/partials/header.php'; ?>

    <main class="container pb-main">
        <?php $adminNav = 'inventario'; include __DIR__ . '/../../templates/admin/partials/nav.php'; ?>
        <?php $ui2 = adminUiV2(); ?>
        <h1 class="pb-title"><?= $ui2 ? '' : '📦 ' ?>Cargar inventario (SYS actualiza · KYTE solo compara)</h1>
        <p class="pb-help">Primero sale una <b>vista previa</b>: no cambia nada hasta que le des <b>Aplicar</b>. Solo cambia el <b>stock</b>
            de la Hoja master; ningún precio. Lo vacío, repetido o dudoso queda <b>Por revisar</b> y no se toca.</p>

        <form method="post" enctype="multipart/form-data" class="pb-bar inv-up" style="flex-wrap:wrap;gap:10px">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="file" name="archivo" accept=".xlsx,.csv,.txt" required>
            <label>Fecha de corte del archivo <input type="datetime-local" name="corte" required></label>
            <button type="submit" class="btn btn-sm btn-primary">Ver vista previa</button>
        </form>
        <?php if ($error): ?><p class="pb-empty inv-msg bad" style="color:#ff8080">⚠️ <?= e($error) ?></p><?php endif; ?>
        <?php if ($flash): ?><p class="pb-help inv-msg <?= str_starts_with($flash, '✅') ? 'ok' : 'warn' ?>" style="color:<?= str_starts_with($flash, '✅') ? '#7ee2a8' : '#ffb366' ?>"><?= e($flash) ?></p><?php endif; ?>
        <?php if ($diffs): ?><ul class="pb-help"><?php foreach ($diffs as $d): ?><li><?= e($d) ?></li><?php endforeach; ?></ul><?php endif; ?>

        <?php if ($load): ?>
            <section class="inv-load">
            <p class="pb-help">Archivo <b><?= e($load['source']) ?></b>: <?= e($load['file_name']) ?> · corte <?= e(substr($load['cut_at'], 0, 16)) ?> · <b><?= e($states[$load['status']]) ?></b></p>
            <?php if ($ui2): ?>
            <div class="v2-stats">
                <div><b><?= $v($count['cambio']) ?></b>cambian</div><div><b><?= $v($count['igual']) ?></b>quedan igual</div>
                <div<?= $count['revisar'] ? ' class="warn"' : '' ?>><b><?= $v($count['revisar']) ?></b>por revisar</div><div><b><?= $v($summary['no_estan'] ?? 0) ?></b>no están en la Hoja master</div>
                <?php if (!empty($summary['sin_codigo'])): ?><div><b><?= $v($summary['sin_codigo']) ?></b>sin código</div><?php endif; ?>
                <?php if (!empty($summary['sin_control'])): ?><div><b><?= $v($summary['sin_control']) ?></b>sin control de stock</div><?php endif; ?>
            </div>
            <?php else: ?>
            <p class="pb-help"><b><?= $v($count['cambio']) ?></b> cambian · <?= $v($count['igual']) ?> quedan igual · <b><?= $v($count['revisar']) ?></b> por revisar ·
                <?= $v($summary['no_estan'] ?? 0) ?> no están en la Hoja master<?= !empty($summary['sin_codigo']) ? ' · ' . $v($summary['sin_codigo']) . ' sin código' : '' ?><?= !empty($summary['sin_control']) ? ' · ' . $v($summary['sin_control']) . ' sin control de stock' : '' ?></p>
            <?php endif; ?>
            <div class="pb-bar" style="flex-wrap:wrap;gap:10px">
                <?php if ($load['source'] === 'KYTE'): ?>
                    <p class="pb-help"><b>KYTE solo compara:</b> no cambia existencias (plan v1.1). Para corregir el stock usa el archivo de SYS o un conteo físico aprobado.</p>
                <?php elseif (!InventoryLoad::canApply($load['source'])): ?>
                    <p class="pb-help"><b>Conteo aprobado en vista previa.</b> Escribirlo en la Hoja master está apagado hasta terminar el piloto (variable <code>KINO_CONTEO_APLICAR=1</code>).</p>
                <?php endif; ?>
                <?php if (InventoryLoad::canApply($load['source']) && in_array($load['status'], ['revision', 'incompleta', 'escribiendo'], true) && $count['cambio'] + $count['igual']): ?>
                    <form method="post" onsubmit="return confirm('¿Aplicar <?= $count['cambio'] ?> cambios en la Hoja master y el visor?')">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="aplicar"><input type="hidden" name="id" value="<?= $id ?>">
                        <button type="submit" class="btn btn-sm btn-primary">Aplicar <?= $v($count['cambio']) ?> cambios</button>
                    </form>
                <?php endif; ?>
                <?php if (in_array($load['status'], ['aplicada', 'pendiente', 'incompleta', 'parcial', 'escribiendo'], true)): ?>
                    <form method="post" onsubmit="return confirm('¿Devolver los valores anteriores de esta carga? Lo que se haya cambiado después no se toca.')">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="revertir"><input type="hidden" name="id" value="<?= $id ?>">
                        <button type="submit" class="btn btn-sm btn-secondary">Revertir esta carga</button>
                    </form>
                <?php endif; ?>
                <a class="btn btn-sm btn-secondary" href="/admin/inventario?carga=<?= $id ?>&descargar=1">📥 Descargar en Excel</a>
            </div>
            <?php if (!empty($summary['crear'])): $cr = $summary['crear']; ?>
                <div class="pb-help inv-new" style="border:1px solid #c9a24a;border-radius:8px;padding:10px">
                    <b><?= $v(count($cr)) ?> códigos de SYS tienen existencias y no están en la Hoja master.</b>
                    Ejemplos: <?= e(implode(', ', array_map(fn($c) => $c['code'] . ' (' . $c['stock'] . ')', array_slice($cr, 0, 8)))) ?>…
                    <?php if (!isAdminLoggedIn()): ?>Avísale al administrador: solo esa cuenta puede crearlos.<?php else: ?><form method="post" style="margin-top:8px" onsubmit="return confirm('¿Agregar <?= count($cr) ?> filas nuevas a la Hoja master?')">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="crear"><input type="hidden" name="id" value="<?= $id ?>">
                        <button type="submit" class="btn btn-sm btn-primary">➕ Crear <?= $v(count($cr)) ?> en la Hoja master</button>
                    </form><?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($ui2): ?>
            <nav class="v2-chips inv-ver" aria-label="Ver">
                <?php foreach (['' => 'Todo'] + $labels as $k => $label): ?><a class="v2-chip<?= $k === $only ? ' on' : '' ?>" href="/admin/inventario?carga=<?= $id ?>&ver=<?= $k ?>"><?= e($label) ?><b><?= $v($k === '' ? count($rows) : $count[$k]) ?></b></a><?php endforeach; ?>
                <?php if ($pages > 1): ?><span class="inv-pag"><?php if ($page > 1): ?><a class="btn btn-sm btn-secondary" href="/admin/inventario?carga=<?= $id ?>&ver=<?= $only ?>&p=<?= $page - 1 ?>">← Anterior</a><?php endif; ?>
                    Página <?= $page ?> de <?= $pages ?>
                    <?php if ($page < $pages): ?><a class="btn btn-sm btn-secondary" href="/admin/inventario?carga=<?= $id ?>&ver=<?= $only ?>&p=<?= $page + 1 ?>">Siguiente →</a><?php endif; ?></span><?php endif; ?>
            </nav>
            <?php else: ?>
            <p class="pb-help">Ver:
                <?php foreach (['' => 'Todo'] + $labels as $k => $label): ?> <a href="/admin/inventario?carga=<?= $id ?>&ver=<?= $k ?>"<?= $k === $only ? ' style="font-weight:700"' : '' ?>><?= e($label) ?></a> ·<?php endforeach; ?>
                página <?= $page ?> de <?= $pages ?>
                <?php if ($page > 1): ?> <a href="/admin/inventario?carga=<?= $id ?>&ver=<?= $only ?>&p=<?= $page - 1 ?>">← Anterior</a><?php endif; ?>
                <?php if ($page < $pages): ?> <a href="/admin/inventario?carga=<?= $id ?>&ver=<?= $only ?>&p=<?= $page + 1 ?>">Siguiente →</a><?php endif; ?></p>
            <?php endif; ?>
            <?php if ($shown): ?>
                <div class="pb-table-wrap">
                    <table class="pb-table">
                        <thead><tr><th>Código</th><th>Resultado</th><th>Stock antes</th><th>Stock nuevo</th><th>Diferencia</th><th>Nota</th></tr></thead>
                        <tbody>
                            <?php foreach ($shown as $r): ?>
                                <tr>
                                    <td data-h="Código"><?= e($r['sku']) ?></td>
                                    <td data-h="Resultado"><?php if ($ui2): ?><span class="v2-stage inv-<?= e($r['status']) ?>"><?= e($labels[$r['status']]) ?></span><?php else: ?><?= e($labels[$r['status']]) ?><?php endif; ?></td>
                                    <td data-h="Stock antes"><?= $v($r['old_stock']) ?></td>
                                    <td data-h="Stock nuevo"><?= $v($r['new_stock']) ?></td>
                                    <td data-h="Diferencia"><?= $dif($r) ?></td>
                                    <td data-h="Nota"><?= e($r['note']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($history): ?>
            <h2 class="pb-title" style="font-size:1.05rem;margin-top:1.4rem">Historial de cargas</h2>
            <div class="pb-table-wrap">
                <table class="pb-table">
                    <thead><tr><th>Carga</th><th>Archivo</th><th>Corte</th><th>Subida</th><th>Estado</th></tr></thead>
                    <tbody>
                        <?php foreach ($history as $h): ?>
                            <tr>
                                <td data-h="Carga"><a href="/admin/inventario?carga=<?= (int) $h['id'] ?>">#<?= (int) $h['id'] ?> <?= e($h['source']) ?></a></td>
                                <td data-h="Archivo"><?= e($h['file_name']) ?></td>
                                <td data-h="Corte"><?= e(substr($h['cut_at'], 0, 16)) ?></td>
                                <td data-h="Subida"><?= e($h['created_by']) ?> · <?= e(substr($h['created_at'], 0, 16)) ?> (UTC)</td>
                                <td data-h="Estado"><?= e($states[$h['status']]) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </main>
</body>

</html>
