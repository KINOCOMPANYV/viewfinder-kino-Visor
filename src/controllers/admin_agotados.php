<?php
/**
 * Admin — Agotados hacia Google Fotos (GET/POST /admin/agotados). Plan: docs/PLAN_AGOTADOS.md (etapa 1).
 * El sistema SABE qué está agotado (stock 0 en la Hoja master, con foto): lista por carpeta con «Mandar» uno por uno,
 * por carpeta, o todos los nuevos por lotes; y «volvieron a tener stock» para devolverlos al álbum (decisión del dueño 2026-12-19).
 * Aparte, a mano: pegar códigos → «Ver previo» → «Mandar». Todo anota en `agotados` y envía a KINO CATÁLOGO CONTROL.
 * POST: uno=CÓDIGO | carpeta=ID | todos=1 | devolver=1 | action=previo|enviar|reintentar (con codes, modo). Todos con csrf_token.
 */
require_once __DIR__ . '/../services/Agotados.php';

/** Códigos que la Hoja master en vivo no respalda (fase 4): no se envían, quedan en «revisar» con el motivo. */
function agotadosRevisarNote(array $r): string
{
    if (empty($r['revisar'])) return '';
    $list = [];
    foreach (array_slice($r['revisar'], 0, 20, true) as $c => $why) $list[] = "$c ($why)";
    return ' ⚠️ No enviados, revisar la Hoja master: ' . implode('; ', $list) . (count($r['revisar']) > 20 ? '…' : '') . '.';
}

$db = getDB();
$msg = null;
$err = null;
$preview = null;
$tableOk = true;

try {
    $db->query('SELECT 1 FROM agotados LIMIT 1');
} catch (\PDOException $e) {
    $tableOk = false;
}

if ($tableOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
    @set_time_limit(180);
    $post = $_POST['action'] ?? '';
    $mode = ($_POST['modo'] ?? '') === 'disponible' ? 'disponible' : 'agotado';
    $codes = Agotados::parseCodes($_POST['codes'] ?? '');
    $sendBatch = function (array $codes, string $action, string $what) use ($db): string {
        $n = Agotados::queue($db, $codes, $action, 'admin', 'admin', $what, $ids);
        $r = Agotados::flushAll($db, (int) ceil($n / Agotados::MAX_BATCH) ?: 1, 25, $ids);
        $label = $action === 'agotado' ? 'agotados' : 'disponibles';
        if ($r['error']) return "Se anotaron {$n} {$label} ({$what}), pero aún no llegaron: " . $r['error'] . ' Se reintenta solo cada 5 minutos.';
        $m = "✅ {$n} {$label} ({$what}): solicitudes enviadas {$r['sent']}" . ($r['pending'] ? ", faltan {$r['pending']} (se mandan solos cada 5 min)" : '') . '.';
        if ($r['not_found']) $m .= ' Sin foto aún en los álbumes: ' . count($r['not_found']) . ' (el robot los quita cuando los aprenda).';
        return $m . agotadosRevisarNote($r);
    };
    if (!verifyCsrf()) {
        $err = 'Token CSRF inválido. Recarga la página.';
    } elseif (isset($_POST['uno']) || isset($_POST['carpeta']) || isset($_POST['todos']) || isset($_POST['devolver'])) {
        if (isset($_POST['devolver'])) {
            $back = array_column(Agotados::backInStock($db), 'sku');
            $msg = $back ? $sendBatch($back, 'disponible', 'volvieron a tener stock') : 'No hay productos para devolver.';
        } elseif (isset($_POST['uno'])) {
            $one = Agotados::parseCodes((string) $_POST['uno']);
            $msg = $one ? $sendBatch($one, 'agotado', $one[0]) : 'Código inválido.';
        } else {
            $all = Agotados::systemList($db);
            $pick = [];
            $fid = isset($_POST['carpeta']) ? (string) $_POST['carpeta'] : null;
            foreach ($all as $r) {
                if ($r['state'] !== 'nuevo') continue;
                if ($fid !== null && (string) ($r['folder_id'] ?? '') !== ($fid === '-' ? '' : $fid)) continue;
                $pick[] = $r['sku'];
            }
            $msg = $pick ? $sendBatch($pick, 'agotado', $fid !== null ? 'carpeta' : 'todos los nuevos') : 'No hay agotados nuevos para mandar.';
        }
    } elseif ($post === 'reintentar') {
        $r = Agotados::flushAll($db, 3, 25);
        $msg = $r['sent'] ? "📤 Se enviaron {$r['sent']} solicitudes." : ($r['error'] ?: ($r['revisar'] ? '' : 'No había nada pendiente.'));
        $msg .= agotadosRevisarNote($r);
    } elseif (!in_array($post, ['previo', 'enviar'], true)) {
        $err = 'Acción desconocida.';
    } elseif (!$codes) {
        $err = 'Pega al menos un código.';
    } elseif (count($codes) > 500) {
        $err = 'Máximo 500 códigos cada vez (pegaste ' . count($codes) . ').';
    } elseif ($post === 'previo') {
        $st = $db->prepare('SELECT sku, name, brand FROM products WHERE sku IN (' . implode(',', array_fill(0, count($codes), '?')) . ')');
        $st->execute($codes);
        $known = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $known[mb_strtoupper($p['sku'])] = $p;
        $preview = ['codes' => $codes, 'mode' => $mode, 'known' => $known];
    } else {
        $n = Agotados::queue($db, $codes, $mode, 'admin', 'admin', '', $ids);
        $r = Agotados::flush($db, 20, $ids);
        $msg = $r['sent'] ? "📤 Solicitud enviada a Google Fotos: {$r['sent']} de {$n} ($mode), sin confirmar en los álbumes." : ($r['error'] ? "Se anotaron {$n} códigos, pero aún no llegaron: " . $r['error'] . ' Se reintenta solo cada 5 minutos.' : "No se mandó ningún código.");
        if ($r['not_found']) $msg .= ' Sin foto en los álbumes (el robot los quitará cuando los aprenda): ' . implode(', ', array_slice($r['not_found'], 0, 30)) . '.';
        $msg .= agotadosRevisarNote($r);
    }
    if ($preview === null) {
        $_SESSION['agotados_flash'] = [$msg, $err];
        redirect('/admin/agotados');
    }
}
[$msg, $err] = $_SESSION['agotados_flash'] ?? [$msg, $err];
unset($_SESSION['agotados_flash']);

$history = [];
$pending = 0;
if ($tableOk) {
    $history = $db->query('SELECT code, action, source, who, status, attempts, response, created_at FROM agotados ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    $pending = (int) $db->query("SELECT COUNT(*) FROM agotados WHERE status = 'pendiente'")->fetchColumn();
}
$configured = Agotados::configured();
// Modo comparación (fase 4): solo lectura, dos ciclos
$cmp = null;
if (isset($_GET['comparar'])) {
    require_once __DIR__ . '/../services/MasterCompare.php';
    try {
        @set_time_limit(180);
        $cmp = MasterCompare::cycles($db, 2);
    } catch (\Throwable $e) {
        $err = 'No se pudo comparar: ' . $e->getMessage();
    }
}
$sys = [];
$byFolder = [];
$back = [];
$counts = ['nuevo' => 0, 'pendiente' => 0, 'enviado' => 0, 'error' => 0];
if ($tableOk) {
    $folderLabel = [];
    try {
        foreach (catalogFolderOptions($db) as $fo) $folderLabel[$fo['id']] = $fo['label'];
        foreach ($db->query("SELECT file_id, name FROM drive_index WHERE is_folder = 1") as $f) $folderLabel += [$f['file_id'] => $f['name']];
    } catch (\Throwable $e) { /* sin índice: todo queda en «Sin carpeta» */ }
    $sys = Agotados::systemList($db);
    foreach ($sys as $r) {
        $counts[$r['state']] = ($counts[$r['state']] ?? 0) + 1;
        $fid = (string) ($r['folder_id'] ?? '');
        $byFolder[$fid] ??= ['label' => $fid !== '' ? ($folderLabel[$fid] ?? 'Carpeta sin nombre') : 'Sin carpeta', 'rows' => [], 'nuevo' => 0];
        $byFolder[$fid]['rows'][] = $r;
        if ($r['state'] === 'nuevo') $byFolder[$fid]['nuevo']++;
    }
    uasort($byFolder, fn($a, $b) => $b['nuevo'] <=> $a['nuevo'] ?: strcmp($a['label'], $b['label']));
    $back = Agotados::backInStock($db);
}
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Agotados · Admin Sistema Kino Company SAS V1</title>
    <style>body{background:var(--color-bg,#161618);color:var(--color-text,#f5f5f7)}</style>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
    <style>
        .ag-card { background:var(--color-surface); border:1px solid var(--color-border); border-radius:var(--radius-lg); padding:1.25rem; margin-bottom:1.25rem; }
        .ag-card p { color:var(--color-text-muted); font-size:0.85rem; }
        .ag-card textarea { width:100%; min-height:110px; margin-top:0.6rem; padding:0.6rem; border-radius:var(--radius-sm); border:1px solid var(--color-border); background:var(--color-surface-2); color:inherit; font-family:inherit; }
        .ag-row { display:flex; gap:0.75rem; flex-wrap:wrap; align-items:center; margin-top:0.75rem; }
        .ag-msg { padding:0.75rem 1rem; border-radius:var(--radius-sm); margin-bottom:1rem; font-size:0.9rem; }
        .ag-msg.ok { background:rgba(52,168,83,0.12); border:1px solid rgba(52,168,83,0.4); }
        .ag-msg.err { background:rgba(248,113,113,0.12); border:1px solid rgba(248,113,113,0.4); color:var(--color-danger); }
        .ag-table { width:100%; border-collapse:collapse; font-size:0.86rem; }
        .ag-table th, .ag-table td { padding:0.5rem 0.6rem; border-bottom:1px solid var(--color-border); text-align:left; vertical-align:top; }
        .ag-table th { color:var(--color-text-muted); font-weight:600; font-size:0.78rem; }
        .ag-table .code { font-weight:700; white-space:nowrap; }
        .ag-table .muted { color:var(--color-text-muted); }
        .ag-st-enviado { color:#34a853; } .ag-st-pendiente { color:#f5a623; } .ag-st-error { color:var(--color-danger); } .ag-st-revisar { color:#f5a623; }
    </style>
</head>

<body>
    <header class="header">
        <div class="container header-inner">
            <a href="/admin" class="logo"><span class="logo-icon">SK</span> Sistema Kino Company SAS V1 · Admin</a>
            <a href="/admin/logout" class="btn btn-sm btn-secondary">Cerrar Sesión</a>
        </div>
    </header>

    <main class="container" style="padding-top:2rem; padding-bottom:3rem;">
        <?php $adminNav = 'agotados'; include __DIR__ . '/../../templates/admin/partials/nav.php'; ?>
        <h1 style="font-size:1.5rem; margin-bottom:1rem;">📸 Agotados → Google Fotos</h1>

        <?php if ($msg): ?><div class="ag-msg ok"><?= e($msg) ?></div><?php endif; ?>
        <?php if ($err): ?><div class="ag-msg err"><?= e($err) ?></div><?php endif; ?>
        <?php if (!$tableOk): ?>
            <div class="ag-msg err">La tabla aún no existe: falta aplicar la migración 042 (se aplica sola al desplegar).</div>
        <?php else: ?>
            <?php if (!$configured): ?>
                <div class="ag-msg err">Falta conectar con el panel de Google Fotos: pon <b>AGOTADOS_API_URL</b> y <b>AGOTADOS_API_TOKEN</b> en las variables de Railway. Mientras tanto los códigos solo se anotan.</div>
            <?php endif; ?>

            <section class="ag-card">
                <p><b>Comparar con la Hoja master</b> (solo mira: no cambia inventario, hoja, precios, Shopify ni Google Fotos).</p>
                <a class="btn btn-sm btn-secondary" href="/admin/agotados?comparar=1">🔎 Comparar ahora (2 ciclos)</a>
                <?php if ($cmp): $last = $cmp['ultimo']; ?>
                    <p><?= $cmp['estable'] ? '✅ Los dos ciclos dieron el mismo resultado.' : '⚠️ El resultado cambió entre ciclos: vuelve a comparar antes de actuar.' ?>
                        <?= number_format($last['leidos'], 0, ',', '.') ?> códigos en la hoja · <b><?= count($last['rows']) ?></b> diferencias.</p>
                    <?php foreach (MasterCompare::TIPOS as $tipo => $label): if (!$last['counts'][$tipo]) continue; ?>
                        <details><summary><?= e($label) ?>: <b><?= (int) $last['counts'][$tipo] ?></b></summary>
                            <table><thead><tr><th>Código</th><th>Hoja master</th><th>Visor</th><th>Nota</th></tr></thead><tbody>
                            <?php foreach (array_slice(array_values(array_filter($last['rows'], fn($x) => $x['tipo'] === $tipo)), 0, 300) as $x): ?>
                                <tr><td><?= e($x['sku']) ?></td><td><?= e((string) ($x['master'] ?? '—')) ?></td><td><?= e((string) ($x['visor'] ?? '—')) ?></td><td><?= e($x['nota']) ?></td></tr>
                            <?php endforeach; ?>
                            </tbody></table>
                        </details>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>

            <form method="post" action="/admin/agotados">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <section class="ag-card">
                    <p>
                        <b>Agotados que el sistema ya conoce</b> (stock 0 en la Hoja master, con foto): <b><?= count($sys) ?></b> en total.
                        <span class="ag-st-pendiente"><?= (int) $counts['nuevo'] ?> nuevos</span> ·
                        <span class="ag-st-enviado"><?= (int) $counts['enviado'] ?> con solicitud enviada</span> ·
                        <span><?= (int) $counts['pendiente'] ?> pendientes</span><?= $counts['error'] ? ' · <span class="ag-st-error">' . (int) $counts['error'] . ' con error</span>' : '' ?>.
                        Mandar <b>pide</b> quitar la foto de Google Fotos (no se borra); el visor no recibe confirmación de que ya se quitó. Las tandas son de 500.
                    </p>
                    <div class="ag-row">
                        <?php if ($counts['nuevo']): ?>
                            <button class="btn btn-primary" type="submit" name="todos" value="1" onclick="return confirm('¿Mandar los <?= (int) $counts['nuevo'] ?> agotados nuevos a Google Fotos, por lotes?\nSe pedirá quitar sus fotos de los álbumes (no se borran).')">🚫 Mandar todos los nuevos (<?= (int) $counts['nuevo'] ?>)</button>
                        <?php else: ?><span class="muted">No hay agotados nuevos por mandar.</span><?php endif; ?>
                        <?php if ($back): ?>
                            <button class="btn btn-secondary" type="submit" name="devolver" value="1" onclick="return confirm('¿Pedir la devolución a los álbumes de los <?= count($back) ?> productos que ya tienen stock otra vez?')">✅ Volvieron a tener stock: devolver <?= count($back) ?></button>
                        <?php endif; ?>
                    </div>
                </section>
                <?php foreach ($byFolder as $fid => $g): ?>
                    <details class="ag-card">
                        <summary style="cursor:pointer;"><b><?= e($g['label']) ?></b> · <?= count($g['rows']) ?> agotados<?= $g['nuevo'] ? ' · <span class="ag-st-pendiente">' . (int) $g['nuevo'] . ' nuevos</span>' : '' ?></summary>
                        <?php if ($g['nuevo']): ?>
                            <div class="ag-row"><button class="btn btn-sm btn-primary" type="submit" name="carpeta" value="<?= e($fid === '' ? '-' : $fid) ?>" onclick="return confirm('¿Mandar los <?= (int) $g['nuevo'] ?> agotados nuevos de esta carpeta?')">🚫 Mandar los <?= (int) $g['nuevo'] ?> de esta carpeta</button></div>
                        <?php endif; ?>
                        <div style="overflow-x:auto;"><table class="ag-table">
                            <thead><tr><th>Código</th><th>Nombre</th><th>Estado</th><th></th></tr></thead>
                            <tbody><?php foreach (array_slice($g['rows'], 0, 300) as $r): ?>
                                <tr>
                                    <td class="code"><?= e($r['sku']) ?></td>
                                    <td><?= e($r['name']) ?></td>
                                    <td class="<?= $r['state'] === 'enviado' ? 'ag-st-enviado' : ($r['state'] === 'error' ? 'ag-st-error' : 'ag-st-pendiente') ?>"><?= e(['nuevo' => 'nuevo', 'pendiente' => 'pendiente', 'enviado' => '📤 solicitud enviada', 'error' => 'error'][$r['state']] ?? $r['state']) ?></td>
                                    <td><?php if ($r['state'] !== 'enviado'): ?><button class="btn btn-sm btn-secondary" type="submit" name="uno" value="<?= e($r['sku']) ?>">🚫 Mandar</button><?php endif; ?></td>
                                </tr>
                            <?php endforeach; ?></tbody>
                        </table></div>
                        <?php if (count($g['rows']) > 300): ?><p>Se muestran 300 de <?= count($g['rows']) ?>; «Mandar los de esta carpeta» manda todos los nuevos.</p><?php endif; ?>
                    </details>
                <?php endforeach; ?>
            </form>

            <section class="ag-card">
                <p>
                    <b>A mano:</b> pega los códigos (uno por línea, o separados por coma o espacio). <b>Agotado</b> pide quitar la foto de los álbumes de Google Fotos;
                    <b>Disponible</b> pide volver a ponerla. Las fotos nunca se borran. Máximo 500 por vez.
                </p>
                <form method="post" action="/admin/agotados">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <textarea name="codes" placeholder="C9102L&#10;C9099L-2" required><?= e($preview ? implode("\n", $preview['codes']) : '') ?></textarea>
                    <div class="ag-row">
                        <label><input type="radio" name="modo" value="agotado" <?= !$preview || $preview['mode'] === 'agotado' ? 'checked' : '' ?>> 🚫 Agotado</label>
                        <label><input type="radio" name="modo" value="disponible" <?= $preview && $preview['mode'] === 'disponible' ? 'checked' : '' ?>> ✅ Disponible</label>
                        <button class="btn btn-secondary" type="submit" name="action" value="previo">👁 Ver previo</button>
                        <?php if ($preview): ?>
                            <button class="btn btn-primary" type="submit" name="action" value="enviar" onclick="return confirm('¿Mandar <?= count($preview['codes']) ?> códigos como <?= $preview['mode'] ?> a Google Fotos?')">📤 Mandar <?= count($preview['codes']) ?></button>
                        <?php endif; ?>
                    </div>
                </form>
                <?php if ($preview): $miss = array_filter($preview['codes'], fn($c) => !isset($preview['known'][mb_strtoupper($c)])); ?>
                    <p style="margin-top:1rem;">
                        <b><?= count($preview['codes']) - count($miss) ?></b> están en el visor<?= $miss ? ' y <b>' . count($miss) . '</b> no' : '' ?>.
                        <?php if ($miss): ?>Los que no están igual se mandan (la foto puede existir en Google Fotos): <?= e(implode(', ', array_slice($miss, 0, 40))) ?><?= count($miss) > 40 ? '…' : '' ?>.<?php endif; ?>
                    </p>
                    <div style="overflow-x:auto;"><table class="ag-table">
                        <thead><tr><th>Código</th><th>Nombre</th><th>Marca</th></tr></thead>
                        <tbody><?php foreach (array_slice($preview['codes'], 0, 100) as $c): $p = $preview['known'][mb_strtoupper($c)] ?? null; ?>
                            <tr><td class="code"><?= e($c) ?></td><td><?= $p ? e($p['name']) : '<span class="muted">no está en el visor</span>' ?></td><td><?= $p ? e($p['brand']) : '' ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                <?php endif; ?>
            </section>

            <section class="ag-card">
                <div class="ag-row" style="margin-top:0;">
                    <b>Historial de solicitudes (últimos 100)</b>
                    <?php if ($pending): ?>
                        <span class="ag-st-pendiente"><?= $pending ?> pendiente<?= $pending === 1 ? '' : 's' ?></span>
                        <form method="post" action="/admin/agotados" style="margin:0;">
                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                            <button class="btn btn-sm btn-secondary" type="submit" name="action" value="reintentar">🔁 Reintentar ahora</button>
                        </form>
                    <?php endif; ?>
                </div>
                <p class="muted">Muestra lo que se pidió, no el estado real de Google Fotos: revísalo en los álbumes.</p>
                <?php if (!$history): ?>
                    <p>Aún no se ha mandado nada.</p>
                <?php else: ?>
                    <div style="overflow-x:auto;"><table class="ag-table">
                        <thead><tr><th>Código</th><th>Acción</th><th>Origen</th><th>Solicitud</th><th>Respuesta del panel</th><th>Fecha</th></tr></thead>
                        <tbody><?php foreach ($history as $h): ?>
                            <tr>
                                <td class="code"><?= e($h['code']) ?></td>
                                <td><?= e(['agotado' => '🚫 Retirar', 'disponible' => '✅ Devolver', 'faltante' => '📋 Faltante físico'][$h['action']] ?? $h['action']) ?></td>
                                <td class="muted"><?= e($h['source'] . ($h['who'] && $h['who'] !== $h['source'] ? ' · ' . $h['who'] : '')) ?></td>
                                <td class="ag-st-<?= e($h['status']) ?>"><?= e($h['action'] === 'faltante' ? 'reporte' : (['enviado' => 'enviada', 'revisar' => 'no enviada: revisar'][$h['status']] ?? $h['status'])) ?><?= $h['status'] !== 'enviado' && $h['attempts'] ? ' (' . (int) $h['attempts'] . ')' : '' ?></td>
                                <td class="muted"><?= e($h['response']) ?></td>
                                <td class="muted"><?= e(substr((string) $h['created_at'], 0, 16)) ?></td>
                            </tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </main>
</body>

</html>
