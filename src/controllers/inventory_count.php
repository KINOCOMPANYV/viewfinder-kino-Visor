<?php
/**
 * Conteo físico (plan KINO v1.1, fase 2). Permiso de inventario, con KINO_KYTE_INVENTARIO=1.
 *   /inventario/conteos            → sesiones de conteo; abrir una nueva (zona + responsable)
 *   /inventario/conteos?id=N       → revisión por SKU: cerrar, aprobar (crea la carga CONT), separar, conciliar con SYS, CSV
 *   /inventario/contar?id=N[&sku=] → pantalla de celular para capturar (las capturas van por /api/inventario)
 * Aprobar NO escribe la Hoja master: crea una vista previa «CONT» en Admin → Inventario (respaldo, releer, aplicar, revertir).
 */
require_once __DIR__ . '/../services/InventoryCount.php';

requirePerm('inventory');
$db = getDB();
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$isCount = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/inventario/contar';
$flash = $_SESSION['cnt_flash'] ?? null;
$list = $_SESSION['cnt_list'] ?? [];
unset($_SESSION['cnt_flash'], $_SESSION['cnt_list']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $back = '/inventario/conteos' . ($id ? '?id=' . $id : '');
    try {
        if (!verifyCsrf()) throw new DomainException('La sesión expiró: recarga la página.');
        $acc = (string) ($_POST['accion'] ?? '');
        $skus = array_values(array_filter(array_map('strval', (array) ($_POST['sku'] ?? [])), 'strlen'));
        if ($acc === 'abrir') {
            $id = InventoryCount::open($db, (string) ($_POST['zona'] ?? ''), (string) ($_POST['responsable'] ?? ''), userName());
            header('Location: /inventario/contar?id=' . $id);
            exit;
        } elseif ($acc === 'cerrar') {
            InventoryCount::close($db, $id);
            $_SESSION['cnt_flash'] = '✅ Conteo cerrado: ya no recibe capturas. Revisa y aprueba.';
        } elseif ($acc === 'aprobar') {
            $r = InventoryCount::approve($db, $id, $skus, array_map('strval', (array) ($_POST['motivo'] ?? [])), userName());
            $_SESSION['cnt_flash'] = $r['load']
                ? '✅ Aprobados ' . count($r['approved']) . " códigos. Quedó la vista previa #{$r['load']} en Admin → Inventario: ahí se aplica a la Hoja master (con respaldo) y se puede revertir."
                . (InventoryLoad::canApply('CONT') ? '' : ' Aplicar conteos está apagado hasta terminar el piloto (KINO_CONTEO_APLICAR).')
                : '⚠️ No se aprobó ningún código.';
            $_SESSION['cnt_list'] = $r['skipped'];
        } elseif ($acc === 'separar') {
            $n = InventoryCount::separate($db, $id, $skus, (string) ($_POST['razon'] ?? ''), userName());
            $_SESSION['cnt_flash'] = "✅ Separados $n códigos: no se aplican.";
        } elseif ($acc === 'conciliar') {
            InventoryCount::reconcile($db, $id, (string) ($_POST['codigo'] ?? ''), (string) ($_POST['nota'] ?? ''), userName());
            $_SESSION['cnt_flash'] = '✅ Marcado como conciliado con SYS.';
        }
    } catch (Throwable $e) {
        $_SESSION['cnt_flash'] = '⚠️ ' . $e->getMessage();
    }
    header('Location: ' . $back);
    exit;
}

if ($id && isset($_GET['csv'])) {
    InventoryCount::get($db, $id);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="Conteo_' . $id . '_' . date('Y-m-d') . '.csv"');
    echo InventoryCount::csv($db, $id);
    exit;
}

$cover = fn(string $c, int $s = 160) => $c !== '' ? parseStoredCover($c, $s)['url'] : '';
$states = ['abierta' => 'Abierta (contando)', 'revision' => 'Cerrada: por revisar', 'cerrada' => 'Cerrada'];
$head = function (string $title) { ?><!DOCTYPE html>
<html lang="es" data-default-theme="light"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow"><title><?= e($title) ?> · Kino Company</title>
<script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
<link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>"><link rel="stylesheet" href="/assets/css/vender.css?v=<?= APP_VERSION ?>">
</head>
<?php if (teamUiV2()): $adminNav = 'inventario'; $v2Body = ['ky ky-cnt']; include __DIR__ . '/../../templates/admin/partials/header.php'; else: ?><body class="ky ky-cnt"><?php endif; ?><main class="ky-main">
<?php };
$nav = '<p class="ky-help"><a href="/vender?v=productos&amp;modo=inventario">← Inventario</a> · <a href="/inventario/conteos">Conteos</a> · <a href="/admin/inventario">Cargas (Admin → Inventario)</a></p>';

// ── Pantalla de celular ──
if ($isCount) {
    $c = $id ? InventoryCount::get($db, $id) : null;
    $open = $db->query("SELECT id, zone, responsible, cut_at FROM inventory_counts WHERE status = 'abierta' ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
    $head('Contar');
    if (!$c || $c['status'] !== 'abierta'): ?>
        <header class="ky-top"><h1>Contar</h1></header><?= $nav ?>
        <?php if ($c): ?><p class="ky-note">El conteo #<?= (int) $c['id'] ?> ya se cerró. <a href="/inventario/conteos?id=<?= (int) $c['id'] ?>">Ver revisión</a></p><?php endif; ?>
        <?php foreach ($open as $o): ?><p><a class="ky-btn" href="/inventario/contar?id=<?= (int) $o['id'] ?><?= isset($_GET['sku']) ? '&amp;sku=' . e(rawurlencode((string) $_GET['sku'])) : '' ?>">Seguir conteo #<?= (int) $o['id'] ?> · <?= e($o['zone']) ?> · <?= e($o['responsible']) ?></a></p><?php endforeach; ?>
        <form method="post" action="/inventario/conteos" class="ky-cnt-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="abrir">
            <label>Zona<input name="zona" maxlength="100" required placeholder="Ej. Estantes A y B"></label>
            <label>Responsable<input name="responsable" maxlength="100" required></label>
            <button class="ky-btn">Abrir conteo nuevo</button>
        </form>
    <?php else: ?>
        <header class="ky-top"><h1>Contar</h1><span class="ky-demo">#<?= (int) $c['id'] ?> · <?= e($c['zone']) ?></span></header>
        <div id="cnt" data-id="<?= (int) $c['id'] ?>" data-csrf="<?= e(csrfToken()) ?>" data-sku="<?= e((string) ($_GET['sku'] ?? '')) ?>">
            <p class="ky-help" id="cntState" role="status">Corte <?= e(substr($c['cut_at'], 0, 16)) ?> (Colombia) · Responsable <?= e($c['responsible']) ?></p>
            <label class="ky-cnt-step">1. Estante <input id="cntShelf" maxlength="100" autocomplete="off" placeholder="Escanea o escribe el estante" enterkeyhint="next"></label>
            <label class="ky-cnt-step">2. Código <input id="cntQ" type="search" autocomplete="off" placeholder="Escanea o busca el código" enterkeyhint="search"></label>
            <label class="ky-cnt-unit"><input type="checkbox" id="cntUnit"> Modo por unidad (cada lectura del mismo código suma 1)</label>
            <div id="cntResults" class="ky-cnt-results"></div>
            <section id="cntCard" class="ky-cnt-card" hidden></section>
            <p class="ky-help"><b id="cntPending">0</b> pendientes de sincronizar · <b id="cntDone">0</b> capturas en este equipo · <span id="cntLast"></span></p>
            <p class="ky-help"><a href="/inventario/conteos?id=<?= (int) $c['id'] ?>">Revisar y cerrar este conteo</a></p>
        </div>
        <script src="/assets/js/inventario_contar.js?v=<?= APP_VERSION ?>" defer></script>
    <?php endif; ?>
    </main></body></html><?php
    exit;
}

// ── Lista de sesiones ──
if (!$id) {
    $counts = $db->query("SELECT c.*, (SELECT COUNT(*) FROM inventory_count_lines l WHERE l.count_id = c.id AND l.voided = 0) AS n FROM inventory_counts c ORDER BY c.id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    $head('Conteos'); ?>
    <header class="ky-top"><h1>Conteos físicos</h1></header><?= $nav ?>
    <?php if ($flash): ?><p class="ky-note"><?= e($flash) ?></p><?php endif; ?>
    <p><a class="ky-btn" href="/inventario/contar">Contar desde el celular</a></p>
    <table class="ky-cnt-table"><thead><tr><th>#</th><th>Zona</th><th>Responsable</th><th>Corte</th><th>Capturas</th><th>Estado</th></tr></thead><tbody>
    <?php foreach ($counts as $c): ?><tr><td><a href="/inventario/conteos?id=<?= (int) $c['id'] ?>">#<?= (int) $c['id'] ?></a></td><td><?= e($c['zone']) ?></td><td><?= e($c['responsible']) ?></td>
        <td><?= e(substr($c['cut_at'], 0, 16)) ?></td><td><?= (int) $c['n'] ?></td><td><?= e($states[$c['status']] ?? $c['status']) ?></td></tr><?php endforeach; ?>
    <?php if (!$counts): ?><tr><td colspan="6">Todavía no hay conteos.</td></tr><?php endif; ?>
    </tbody></table>
    </main></body></html><?php
    exit;
}

// ── Revisión de una sesión ──
$rev = InventoryCount::review($db, $id);
$c = $rev['count'];
$loads = array_values(array_unique(array_filter(array_map(fn($r) => (int) ($r['item']['load_id'] ?? 0), $rev['rows']))));
$head('Conteo #' . $id); ?>
<header class="ky-top"><h1>Conteo #<?= $id ?></h1><span class="ky-demo"><?= e($states[$c['status']] ?? $c['status']) ?></span></header><?= $nav ?>
<p class="ky-help">Zona <b><?= e($c['zone']) ?></b> · responsable <?= e($c['responsible']) ?> · corte <?= e(substr($c['cut_at'], 0, 16)) ?> (Colombia) · <?= (int) $rev['captures'] ?> capturas.
    No se muestra la cifra esperada mientras se cuenta; aquí sí.</p>
<?php if ($flash): ?><p class="ky-note"><?= e($flash) ?></p><?php endif; ?>
<?php if ($list): ?><ul class="ky-help"><?php foreach (array_slice($list, 0, 100) as $l): ?><li><?= e($l) ?></li><?php endforeach; ?></ul><?php endif; ?>
<div class="ky-cnt-bar">
    <?php if ($c['status'] === 'abierta'): ?>
        <a class="ky-btn2" href="/inventario/contar?id=<?= $id ?>">Seguir contando</a>
        <form method="post" onsubmit="return confirm('¿Cerrar el conteo? Ya no se podrán agregar capturas.')"><input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="cerrar"><input type="hidden" name="id" value="<?= $id ?>"><button class="ky-btn">Cerrar conteo para revisar</button></form>
    <?php endif; ?>
    <a class="ky-btn2" href="/inventario/conteos?id=<?= $id ?>&amp;csv=1">📥 Descargar CSV (respaldo y diferencias para SYS)</a>
    <?php foreach ($loads as $l): ?><a class="ky-btn2" href="/admin/inventario?carga=<?= $l ?>">Vista previa #<?= $l ?> en Admin → Inventario</a><?php endforeach; ?>
</div>
<form method="post" id="cntReview">
    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="id" value="<?= $id ?>">
    <table class="ky-cnt-table">
        <thead><tr><th></th><th>Foto</th><th>Código</th><th>Por estante (lecturas)</th><th>Contado</th><th>Master al empezar / ahora</th><th>Diferencia</th><th>Estado</th><th>Motivo</th></tr></thead>
        <tbody>
        <?php foreach ($rev['rows'] as $sku => $r): $can = !$r['blockers'] && $r['decision'] === '' && $c['status'] !== 'abierta'; $item = $r['item']; ?>
            <tr class="<?= $r['blockers'] ? 'ky-cnt-block' : '' ?>">
                <td><?php if ($r['decision'] === ''): ?><input type="checkbox" name="sku[]" value="<?= e($sku) ?>"<?= $can ? '' : ' data-blocked="1"' ?> aria-label="Elegir <?= e($sku) ?>"><?php endif; ?></td>
                <td><?php if ($u = $cover((string) $r['cover'])): ?><img src="<?= e($u) ?>" alt="" width="56" height="56" loading="lazy"><?php endif; ?></td>
                <td><b><?= e($sku) ?></b><br><small><?= e((string) $r['name']) ?></small></td>
                <td><?php foreach ($r['byLoc'] as $l): ?><div><?= e($l['location']) ?>: <b><?= $l['qty'] ?? '—' ?></b> <small>(<?= e(implode(' / ', array_map(fn($x) => $x ?? '—', $l['reads']))) ?>)<?= $l['mark'] !== 'normal' ? ' · ' . e(InventoryCount::MARKS[$l['mark']]) : '' ?></small></div><?php endforeach; ?></td>
                <td><b><?= (int) $r['total'] ?></b></td>
                <td><?= $r['master_open'] ?? 'vacío' ?> / <?= $r['master_now'] ?? 'vacío' ?></td>
                <td><?= $r['diff'] === null ? '—' : ($r['diff'] > 0 ? '+' : '') . $r['diff'] ?></td>
                <td><?php if ($r['decision'] === 'aprobado'): ?>✅ Aprobado <?= e((string) $item['approved_qty']) ?> · <a href="/admin/inventario?carga=<?= (int) $item['load_id'] ?>">carga #<?= (int) $item['load_id'] ?></a>
                        <?php if ($item['reconciled_at']): ?><br><small>Conciliado con SYS: <?= e($item['reconciled_note']) ?></small><?php else: ?><br><small>Sin conciliar con SYS</small><?php endif; ?>
                    <?php elseif ($r['decision'] === 'separado'): ?>⏸ Separado: <?= e($item['reason']) ?>
                    <?php elseif ($r['blockers']): ?><small><?= implode('<br>', array_map('e', $r['blockers'])) ?></small>
                    <?php else: ?>Listo para aprobar<?php endif; ?></td>
                <td><?php if ($can && $r['needsReason']): ?><input name="motivo[<?= e($sku) ?>]" maxlength="500" placeholder="Motivo de la diferencia" required form="cntReview" data-motivo><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rev['rows']): ?><tr><td colspan="9">Aún no hay capturas.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <?php if ($c['status'] !== 'abierta' && $rev['rows']): ?>
    <div class="ky-cnt-bar">
        <button class="ky-btn" name="accion" value="aprobar" onclick="return confirm('¿Aprobar los códigos elegidos? Se guardará el reparto por estante y se creará la vista previa para la Hoja master (no se escribe todavía).')">Aprobar elegidos</button>
        <input name="razon" maxlength="500" placeholder="Motivo para separar">
        <button class="ky-btn2" name="accion" value="separar" formnovalidate>Separar elegidos</button>
    </div>
    <?php endif; ?>
</form>
<?php $pend = array_filter($rev['rows'], fn($r) => $r['decision'] === 'aprobado' && empty($r['item']['reconciled_at'])); if ($pend): ?>
<h2>Conciliar con SYS</h2>
<p class="ky-help">Mientras no se concilie, un archivo SYS posterior con otra cantidad para estos códigos queda «por revisar». Si SYS trae la misma cantidad, se concilia solo al aplicar esa carga (la vista previa no concilia).</p>
<form method="post" class="ky-cnt-bar"><input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="accion" value="conciliar">
    <select name="codigo"><?php foreach (array_keys($pend) as $s): ?><option><?= e($s) ?></option><?php endforeach; ?></select>
    <input name="nota" maxlength="255" required placeholder="Cómo se ajustó o explicó en SYS"><button class="ky-btn2">Marcar conciliado</button>
</form>
<?php endif; ?>
<script>document.getElementById('cntReview').addEventListener('submit', function (e) {
    var b = e.submitter; if (!b || b.value !== 'aprobar') return;
    this.querySelectorAll('[data-motivo]').forEach(function (m) { var c = m.closest('tr').querySelector('[name="sku[]"]'); m.required = !!(c && c.checked); });
    if (!this.reportValidity()) e.preventDefault();
});</script>
</main></body></html>
