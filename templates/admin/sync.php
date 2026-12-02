<?php
/**
 * Admin — Sincronizar: hoja maestra (datos de productos) y Drive (fotos, carpetas y portadas).
 */
$db = getDB();
$syncStatus = [];
try {
    foreach ($db->query("SELECT * FROM sync_status WHERE name IN ('hoja', 'drive')") as $row) $syncStatus[$row['name']] = $row;
} catch (\PDOException $e) { /* migración 025 pendiente */ }
// Qué hay cargado: de la hoja vs "Solo Drive" (y datos que faltan en la hoja)
$loaded = $db->query(
    "SELECT SUM(in_sheet = 1) AS hoja,
            SUM(in_sheet = 1 AND archived = 0) AS hoja_visibles,
            SUM(in_sheet = 1 AND (price_suggested IS NULL OR price_suggested <= 0)) AS hoja_sin_precio,
            SUM(in_sheet = 1 AND name = sku) AS hoja_sin_nombre,
            SUM(in_sheet = 0 AND from_drive = 1) AS solo_drive,
            SUM(in_sheet = 0 AND from_drive = 1 AND archived = 0) AS solo_drive_visibles,
            SUM(archived = 0) AS visibles
     FROM products"
)->fetch();
$fmtDate = fn($d) => $d ? date('d/m/Y H:i', strtotime($d)) : '—';
$lastDriveSync = null;
try {
    $lastDriveSync = $db->query("SELECT MAX(synced_at) FROM drive_index")->fetchColumn();
} catch (\PDOException $e) { /* índice aún no creado */ }
$sheetId = env('GOOGLE_SHEET_ID', '');
// Último éxito, qué cambió y (si es más reciente) el último error con botón Reintentar
$statusBlock = function (string $name, string $retryJs) use ($syncStatus, $fmtDate): string {
    $st = $syncStatus[$name] ?? [];
    $html = 'Última sincronización con éxito: <strong>' . $fmtDate($st['last_ok_at'] ?? null) . '</strong>';
    if (!empty($st['last_ok_message'])) $html .= '<br><small>' . e($st['last_ok_message']) . '</small>';
    if (!empty($st['last_error_at']) && $st['last_error_at'] > ($st['last_ok_at'] ?? '')) {
        $html .= '<br><strong style="color:var(--color-danger);">Último intento falló (' . $fmtDate($st['last_error_at']) . '): '
            . e($st['last_error']) . '</strong> <button class="btn btn-sm btn-secondary" onclick="' . $retryJs . '">🔁 Reintentar</button>';
    }
    return $html;
};
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sincronizar · Admin Sistema Kino Company SAS V1</title>
    <style>body{background:var(--color-bg,#161618);color:var(--color-text,#f5f5f7)}</style>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
    <style>
        .sync-card { background:var(--color-surface); border:1px solid var(--color-border); border-radius:var(--radius-lg); padding:1.5rem; margin-bottom:1.5rem; }
        .sync-card h2 { font-size:1.15rem; margin-bottom:0.35rem; }
        .sync-card p { color:var(--color-text-muted); font-size:0.85rem; margin-bottom:1rem; }
        .sync-actions { display:flex; gap:0.75rem; flex-wrap:wrap; }
        .sync-result { margin-top:1rem; font-size:0.85rem; display:none; padding:0.9rem; border-radius:var(--radius-sm); background:var(--color-surface-2); }
        .sync-result.ok { border:1px solid rgba(52,168,83,0.35); }
        .sync-result.warn { border:1px solid rgba(251,191,36,0.4); }
        .sync-result.error { border:1px solid rgba(220,53,69,0.4); color:var(--color-danger); }
        .sync-loaded { display:grid; gap:0.35rem; font-size:0.85rem; margin-bottom:1rem; padding:0.75rem 0.9rem; background:var(--color-surface-2); border-radius:var(--radius-sm); }
        .sync-loaded small { color:var(--color-text-muted); }
        .sync-loaded .warn { color:var(--color-warning); }
        .sync-result .skus { max-height:120px; overflow-y:auto; margin-top:0.5rem; padding:0.5rem; background:rgba(0,0,0,0.25); border-radius:4px; font-family:monospace; font-size:0.78rem; }
    </style>
</head>

<body>
    <header class="header">
        <div class="container header-inner">
            <a href="/admin" class="logo"><span class="logo-icon">SK</span> Sistema Kino Company SAS V1 · Admin</a>
            <a href="/admin/logout" class="btn btn-sm btn-secondary">Cerrar Sesión</a>
        </div>
    </header>

    <main class="container" style="padding-top:2rem; padding-bottom:3rem; max-width:860px;">
        <?php $adminNav = 'sync'; include __DIR__ . '/partials/nav.php'; ?>
        <h1 style="font-size:1.5rem; margin-bottom:1.5rem;">Sincronizar</h1>

        <section class="sync-card">
            <h2>📋 Hoja maestra de productos</h2>
            <p>
                Trae nombre, color, marca, categoría, precios, stock y materiales tal cual están en la hoja.
                Los códigos que ya no estén en la hoja se ocultan (no se borran). Activar o desactivar se hace solo en
                <a href="/admin/products" style="color:var(--color-primary);">Productos</a>; la hoja no lo cambia.
                <?php if ($sheetId): ?>
                    · <a href="https://docs.google.com/spreadsheets/d/<?= e($sheetId) ?>/edit" target="_blank" rel="noopener" style="color:var(--color-primary);">Abrir la hoja ↗</a>
                <?php else: ?>
                    <br><strong style="color:var(--color-danger);">Falta la variable GOOGLE_SHEET_ID en Railway.</strong>
                <?php endif; ?>
                <br><?= $statusBlock('hoja', 'syncSheet(false, this)') ?>
            </p>
            <div class="sync-loaded">
                <div><b><?= number_format((int) $loaded['hoja']) ?></b> códigos de la hoja <small>(<?= number_format((int) $loaded['hoja_visibles']) ?> visibles)</small></div>
                <div><b><?= number_format((int) $loaded['solo_drive']) ?></b> "Solo Drive" <small>(foto sin fila en la hoja · <?= number_format((int) $loaded['solo_drive_visibles']) ?> visibles · sin precio)</small></div>
                <div><b><?= number_format((int) $loaded['visibles']) ?></b> visibles en el portal</div>
                <?php if ($loaded['hoja_sin_precio'] || $loaded['hoja_sin_nombre']): ?>
                    <div class="warn">En la hoja: <?= (int) $loaded['hoja_sin_precio'] ?> sin precio (PRICE_SUGGESTED) y <?= (int) $loaded['hoja_sin_nombre'] ?> sin NAME (salen sin precio o con el código como nombre).</div>
                <?php endif; ?>
            </div>
            <div class="sync-actions">
                <button class="btn btn-secondary" onclick="syncSheet(true, this)">👁️ Vista previa</button>
                <a class="btn btn-secondary" href="/admin/hoja">📋 Ver tabla de la hoja</a>
                <button class="btn btn-primary" onclick="syncSheet(false, this)">🔄 Sincronizar hoja</button>
            </div>
            <div class="sync-result" id="sheetResult"></div>
        </section>

        <section class="sync-card">
            <h2>🖼️ Drive: fotos, carpetas y portadas</h2>
            <p>
                Copia el árbol de Drive, elige una foto al azar para cada carpeta y asigna la portada de los productos
                que no tienen (la foto se llama como el código). "Reasignar todas" vuelve a elegir la portada de todos.
                <br><?= $statusBlock('drive', 'syncDrive(false, this)') ?>
                <br><small>Última copia del índice de Drive: <?= $fmtDate($lastDriveSync) ?>. Solo corre una sincronización a la vez
                (hoja o Drive); si ya hay una, el botón avisa y no hace nada.</small>
            </p>
            <div class="sync-actions">
                <button class="btn btn-primary" onclick="syncDrive(false, this)">🔄 Sincronizar portadas</button>
                <button class="btn btn-secondary" onclick="if (confirm('¿Reasignar la portada de TODOS los productos?')) syncDrive(true, this)">♻️ Reasignar todas</button>
            </div>
            <div class="sync-result" id="driveResult"></div>
        </section>

        <?php
        require_once BASE_DIR . '/src/services/ImageSearch.php';
        $imgStatus = null;
        if (ImageSearch::enabled()) {
            try { $imgStatus = ImageSearch::status($db); } catch (\PDOException $e) { /* migración 028 pendiente */ }
        }
        ?>
        <section class="sync-card">
            <h2>📸 Búsqueda por foto</h2>
            <p>
                <?php if (!ImageSearch::enabled()): ?>
                    Apagada. Para activarla, pon la variable <code>JINA_API_KEY</code> en Railway (clave de jina.ai).
                <?php elseif ($imgStatus): ?>
                    <b><?= number_format($imgStatus['indexadas']) ?></b> de <?= number_format($imgStatus['fotos']) ?> portadas listas para comparar.
                    <?php $imgRun = ImageSearch::lastRun(); if ($imgRun): ?>
                        <br><small>Última vuelta: <?= e($imgRun['at'] ?? '') ?> · <?= (int) ($imgRun['indexadas_ahora'] ?? 0) ?> preparadas
                        · <?= (int) ($imgRun['fallidas'] ?? 0) ?> fotos que no bajaron (se reintentan mañana)</small>
                        <?php if (!empty($imgRun['error'])): ?>
                            <br><small style="color:#e5484d;">⚠️ Jina respondió con error: <?= e($imgRun['error']) ?>.
                            Si habla de saldo o tokens, recarga en jina.ai (misma clave).</small>
                        <?php endif; ?>
                    <?php endif; ?>
                    <br><small>Se preparan solas cada 5 minutos hasta terminar; después, solo las fotos nuevas (logs de Railway: "Búsqueda por foto").</small>
                <?php else: ?>
                    Esperando la migración 028 (se aplica al reiniciar el contenedor).
                <?php endif; ?>
            </p>
        </section>

        <section class="sync-card">
            <h2>🔎 ¿Por qué no sale la foto?</h2>
            <p>Escribe un código y verás sus fotos en Drive, dónde están y qué las oculta.</p>
            <form class="sync-actions" onsubmit="checkPhoto(event)">
                <input type="text" id="photoSku" class="form-input" placeholder="Ej: 1514G-12" required value="<?= e($_GET['sku'] ?? '') ?>"
                       style="flex:1; min-width:160px; padding:0.55rem 0.75rem; border-radius:8px; border:1px solid var(--color-border); background:var(--color-surface-2, #16161f); color:inherit;">
                <button class="btn btn-primary" type="submit">Revisar</button>
            </form>
            <div class="sync-result" id="photoResult"></div>
        </section>
    </main>

    <script>
        const CSRF = '<?= csrfToken() ?>';

        function showResult(id, cls, html) {
            const box = document.getElementById(id);
            box.className = 'sync-result ' + cls;
            box.style.display = 'block';
            box.innerHTML = html;
        }

        function esc(s) {
            return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        }

        async function postJson(url) {
            const res = await fetch(url, { method: 'POST', headers: { 'X-CSRF-TOKEN': CSRF } });
            const text = await res.text();
            try {
                return { status: res.status, data: JSON.parse(text) };
            } catch (_) {
                throw new Error(`Respuesta inesperada del servidor (HTTP ${res.status}). Recarga la página e intenta de nuevo.`);
            }
        }

        async function syncSheet(dryRun, btn, force = false) {
            const label = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '⏳ ' + (dryRun ? 'Calculando...' : 'Sincronizando...');
            showResult('sheetResult', '', '⏳ Descargando la hoja maestra...');
            try {
                const q = dryRun ? '?dry_run=1' : (force ? '?force=1' : '');
                const { status, data } = await postJson('/admin/sync-sheets' + q);
                if (status === 409) {
                    showResult('sheetResult', 'warn', '⚠️ ' + esc(data.error) +
                        ` <button class="btn btn-sm btn-secondary" style="margin-left:0.5rem;" onclick="syncSheet(false, this, true)">Sincronizar igual</button>`);
                } else if (data.busy) {
                    showResult('sheetResult', 'warn', '⏳ ' + esc(data.error));
                } else if (data.error) {
                    showResult('sheetResult', 'error', '❌ ' + esc(data.error));
                } else {
                    let html = `<strong>${esc(data.message)}</strong><div style="margin-top:0.4rem; color:var(--color-text-muted);">📄 ${data.total} códigos en la hoja · columnas leídas: ${esc(data.columns.join(', '))}</div>`;
                    if (data.removed_skus_preview.length) {
                        html += `<div class="skus">${data.removed_from_sheet > data.removed_skus_preview.length ? 'Primeros ' + data.removed_skus_preview.length + ' de ' + data.removed_from_sheet + ' que no están en la hoja: ' : 'No están en la hoja: '}${esc(data.removed_skus_preview.join(', '))}</div>`;
                    }
                    if (data.duplicate_skus.length) {
                        html += `<div class="skus">Repetidos en la hoja: ${esc(data.duplicate_skus.join(', '))}</div>`;
                    }
                    if (data.dry_run) {
                        html += `<button class="btn btn-sm btn-primary" style="margin-top:0.75rem;" onclick="syncSheet(false, this)">✅ Sincronizar de verdad</button>`;
                    }
                    showResult('sheetResult', data.dry_run ? 'warn' : 'ok', html);
                }
            } catch (e) {
                showResult('sheetResult', 'error', '❌ ' + esc(e.message));
            }
            btn.disabled = false;
            btn.innerHTML = label;
        }

        // Desde Problemas (?sku=…): revisar ese código al abrir
        document.addEventListener('DOMContentLoaded', () => {
            if (document.getElementById('photoSku').value) checkPhoto({ preventDefault() {} });
        });

        async function checkPhoto(ev) {
            ev.preventDefault();
            const sku = document.getElementById('photoSku').value.trim();
            if (!sku) return;
            showResult('photoResult', '', '⏳ Revisando...');
            try {
                const res = await fetch('/admin/photo-check?sku=' + encodeURIComponent(sku));
                const data = await res.json();
                if (data.error) return showResult('photoResult', 'error', '❌ ' + esc(data.error));
                const p = data.product;
                let html = p
                    ? `<strong>${esc(data.sku)}</strong> · ${esc(p.name || '')}<div style="margin-top:0.3rem; color:var(--color-text-muted);">`
                      + `${p.active ? '✅ Activo' : '⏸️ Desactivado'} · ${p.in_sheet ? 'en la hoja' : 'no está en la hoja'} · familia: ${esc(p.parent_sku || '—')} · `
                      + `${p.has_cover ? 'tiene portada' : 'sin portada'} · la ficha muestra <strong>${data.visible_count}</strong> archivo(s)</div>`
                    : `<strong>${esc(data.sku)}</strong>`;
                if (data.problem) html += `<div style="margin-top:0.5rem;">⚠️ ${esc(data.problem)}</div>`;
                if (data.files.length) {
                    html += '<ul style="margin:0.6rem 0 0; padding-left:1.1rem;">' + data.files.map(f =>
                        `<li style="margin-bottom:0.35rem;">${f.image ? '🖼️' : '🎥'} <a href="https://drive.google.com/file/d/${esc(f.id)}/view" target="_blank" rel="noopener" style="color:var(--color-primary);">${esc(f.name)}</a>`
                        + `<div style="font-size:0.8rem; color:var(--color-text-muted);">${esc(f.path || '(raíz)')}</div>`
                        + (f.problem ? `<div style="font-size:0.85rem; color:var(--color-warning);">🚫 ${esc(f.problem)}`
                            + (f.switch_folder_id ? ` · <a href="/admin/folders?id=${encodeURIComponent(f.switch_folder_id)}" style="color:var(--color-primary);">ir a la carpeta</a>` : '') + '</div>'
                          : '<div style="font-size:0.85rem; color:var(--color-success);">✅ Se muestra</div>')
                        + '</li>').join('') + '</ul>';
                }
                if (data.last_drive_sync) html += `<div style="margin-top:0.5rem; font-size:0.8rem; color:var(--color-text-muted);">Copia de Drive: ${esc(data.last_drive_sync)}</div>`;
                showResult('photoResult', data.problem ? 'warn' : 'ok', html);
            } catch (e) {
                showResult('photoResult', 'error', '❌ ' + esc(e.message));
            }
        }

        async function syncDrive(force, btn) {
            const label = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '⏳ Sincronizando...';
            showResult('driveResult', '', '⏳ Recorriendo Drive (puede tardar uno o dos minutos)...');
            try {
                const { data } = await postJson('/admin/media/sync-covers' + (force ? '?force=1' : ''));
                if (data.busy) {
                    showResult('driveResult', 'warn', '⏳ ' + esc(data.error));
                } else if (!data.ok) {
                    showResult('driveResult', 'error', '❌ ' + esc(data.error || data.message || 'Error al sincronizar'));
                } else {
                    let html = `<strong>${esc(data.message || 'Listo')}</strong>`;
                    if (data.folders) {
                        html += `<div style="margin-top:0.4rem; color:var(--color-text-muted);">📂 ${data.folders.covers} carpetas con portada · ${data.folders.hidden} elementos ocultos</div>`;
                    }
                    showResult('driveResult', 'ok', html);
                }
            } catch (e) {
                showResult('driveResult', 'error', '❌ ' + esc(e.message));
            }
            btn.disabled = false;
            btn.innerHTML = label;
        }
    </script>
</body>

</html>
