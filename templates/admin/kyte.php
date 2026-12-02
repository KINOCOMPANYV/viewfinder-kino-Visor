<?php
$v2 = ['nav' => 'gestion', 'sub' => 'todas', 'title' => 'Importar desde KYTE', 'subtitle' => 'Excel de KYTE: qué se muestra y en qué categoría.', 'styles' => ['/assets/css/inventory.css']];
include __DIR__ . '/partials/v2_start.php';
?>
<div class="inv-page">
    <?php if ($error): ?><div class="inv-notice inv-notice--error" role="alert"><b>No se completó.</b><p><?= e($error) ?></p></div><?php endif; ?>
    <?php if ($flash): ?><p class="inv-notice" role="status"><?= e($flash) ?></p><?php endif; ?>

    <section class="inv-panel">
        <header class="inv-panel-head"><span class="inv-eyebrow">PASO 1</span><h2>Subir el Excel de KYTE</h2>
            <p>Solo se lee y se muestra una vista previa. No se cambia nada hasta pulsar «Aplicar».</p></header>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="analizar">
            <input type="file" name="archivo" accept=".xlsx,.csv" required>
            <button type="submit" class="v2-chip">Ver vista previa</button>
        </form>
    </section>

    <?php if ($plan): ?>
    <section class="inv-panel">
        <header class="inv-panel-head"><span class="inv-eyebrow">PASO 2</span><h2>Vista previa</h2><p>Archivo: <?= e($data['file'] ?? '') ?></p></header>
        <ul>
            <li><b><?= $number($plan['kyte_total']) ?></b> productos únicos en KYTE; <b><?= $number($plan['matched']) ?></b> ya existen en el sistema.</li>
            <li>Se <b>prenden</b> (KYTE dice S y hoy están apagados): <b><?= $number(count($plan['catalog_on'])) ?></b>.</li>
            <li>Se <b>apagan</b> (KYTE dice N y hoy están prendidos): <b><?= $number(count($plan['catalog_off'])) ?></b>.</li>
            <li>Quedan <b>solo de consulta</b> (KYTE no los tiene, hoy prendidos): <b><?= $number(count($plan['consulta'])) ?></b>.</li>
            <li>Cambian de <b>categoría</b>: <b><?= $number(count($plan['cat'])) ?></b>.</li>
            <li>Se <b>suben a la Hoja master</b> (están en KYTE y no en la hoja): <b><?= $number(count($plan['append'])) ?></b>, sin stock (manda SYS).</li>
        </ul>
        <p class="inv-help">La tienda sigue mostrando solo productos con Catálogo prendido, foto y stock mayor que 0.</p>
        <table class="inv-table"><thead><tr><th>Categoría KYTE</th><th>S</th><th>N</th></tr></thead><tbody>
            <?php ksort($plan['cats']); foreach ($plan['cats'] as $c => $v): ?><tr><td><?= e($c) ?></td><td><?= $number($v['S'] ?? 0) ?></td><td><?= $number($v['N'] ?? 0) ?></td></tr><?php endforeach; ?>
        </tbody></table>
        <p><a class="v2-chip" href="/admin/kyte?descargar=1">⬇ Descargar el previo en Excel</a></p>
    </section>

    <section class="inv-panel">
        <header class="inv-panel-head"><span class="inv-eyebrow">PASO 3</span><h2>Aplicar</h2>
            <p>Escribe en la Hoja master y en la base de datos. Haz un respaldo de la base antes (Railway → MySQL → Backups).</p></header>
        <form method="post" onsubmit="return confirm('¿Aplicar los cambios del previo?')">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="aplicar">
            <label><input type="checkbox" name="confirmo" value="1" required> Revisé el previo y quiero aplicarlo</label>
            <button type="submit" class="v2-chip">Aplicar</button>
        </form>
    </section>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/partials/v2_end.php'; ?>
