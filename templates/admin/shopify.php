<?php
$v2 = ['nav' => 'inventario', 'title' => 'Historial de Shopify', 'subtitle' => 'Solo lectura. El envío se hace desde el visor principal.', 'styles' => ['/assets/css/inventory.css']];
include __DIR__ . '/partials/v2_start.php';
$plan = $push['plan'] ?? null;
$statuses = ['preview' => 'Vista previa', 'sending' => 'Enviando', 'sent' => 'Enviado', 'partial' => 'Enviado con errores'];
$isLatest = $push && $latest && (int) $push['import_id'] === (int) $latest['id'];
?>
<div class="inv-page">
    <div class="inv-notice inv-notice--warning" role="alert"><b>Apagado en v2</b><p>Desde el 2026-12-17 el envío a Shopify Poedagar se hace solo desde el visor principal: Admin → 🛍 Shopify. Aquí solo se ve el historial.</p></div>
    <?php if ($error): ?><div class="inv-notice inv-notice--error" role="alert"><b>No se completó.</b><p><?= e($error) ?></p></div><?php endif; ?>
    <?php if ($flash): ?><p class="inv-notice" role="status"><?= e($flash) ?></p><?php endif; ?>
    <?php if (!$ready): ?><div class="inv-notice inv-notice--warning"><b>Preparación pendiente</b><p>Falta la migración 048.</p></div><?php endif; ?>
    <?php if ($plan): ?>
    <section class="inv-panel inv-result">
        <header class="inv-panel-head"><span class="inv-eyebrow">VISTA PREVIA #<?= (int) $push['id'] ?> · <?= e($statuses[$push['status']] ?? $push['status']) ?></span>
            <h2><?= $number($push['stock_changes']) ?> existencias y <?= $number($push['price_changes']) ?> precios en la vista previa</h2>
            <p>Carga SYS #<?= (int) $push['import_id'] ?> · <?= $number($plan['variantes_shopify'] ?? 0) ?> variantes en Shopify · <?= $number($plan['same'] ?? 0) ?> ya están al día.</p></header>
        <div class="inv-stats"><div><b><?= $number(count($plan['sin_sys'] ?? [])) ?></b><span>en Shopify sin dato SYS (no se tocan)</span></div><div><b><?= $number(count($plan['sin_sku'] ?? [])) ?></b><span>variantes sin SKU (no se tocan)</span></div><div><b><?= $number(count($plan['ambiguos'] ?? [])) ?></b><span>códigos ambiguos (no se tocan)</span></div><div><b><?= $number(count($plan['no_rastreado'] ?? [])) ?></b><span>sin control de inventario</span></div></div>
        <div class="inv-result-body">
        <?php foreach ([['stock', 'Existencias que cambiarían'], ['price', 'Precios que cambiarían']] as [$k, $label]): if (empty($plan[$k])) continue; ?>
            <details class="inv-report"><summary><?= e($label) ?> <span><?= $number(count($plan[$k])) ?></span></summary>
            <table class="inv-table"><thead><tr><th>SKU</th><th>Producto</th><th>Antes</th><th>Después</th></tr></thead><tbody>
            <?php foreach (array_slice($plan[$k], 0, 100) as $r): ?><tr><td data-label="SKU"><b><?= e($r['sku']) ?></b></td><td data-label="Producto"><?= e($r['titulo']) ?></td><td data-label="Antes"><?= e((string) $r['antes']) ?></td><td data-label="Después"><?= e((string) $r['despues']) ?></td></tr><?php endforeach; ?>
            </tbody></table><?php if (count($plan[$k]) > 100): ?><p class="inv-help">Se muestran los primeros 100.</p><?php endif; ?></details>
        <?php endforeach; ?>
        <?php foreach ([['sin_sys', 'Para revisar a mano: en Shopify sin dato SYS'], ['sin_sku', 'Para revisar a mano: variantes sin SKU'], ['ambiguos', 'Para revisar a mano: código ambiguo']] as [$k, $label]): if (empty($plan[$k])) continue; ?>
            <details class="inv-report"><summary><?= e($label) ?> <span><?= $number(count($plan[$k])) ?></span></summary>
            <p class="inv-help"><?= e(implode(' · ', array_map(fn($r) => ($r['sku'] ?? '(sin SKU)') . ' ' . $r['titulo'], array_slice($plan[$k], 0, 150)))) ?></p></details>
        <?php endforeach; ?>

        <?php if ($push['result']): $r = $push['result']; ?>
            <p class="inv-notice"><b>Resultado:</b> <?= $number($r['stock_ok']) ?> existencias y <?= $number($r['price_ok']) ?> precios actualizados · <?= e($push['sent_by']) ?> · <?= e((string) $push['sent_at']) ?> UTC.</p>
            <?php if (!empty($r['errores'])): ?><div class="inv-notice inv-notice--error"><b>Errores</b><p><?= e(implode(' | ', $r['errores'])) ?></p></div><?php endif; ?>
        <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($history): ?><section class="inv-panel"><header class="inv-panel-head"><span class="inv-eyebrow">HISTORIAL</span><h2>Últimos envíos</h2></header>
        <ol class="inv-history"><?php foreach ($history as $h): ?><li><a href="/admin/shopify?envio=<?= (int) $h['id'] ?>"><span class="inv-history-number">#<?= (int) $h['id'] ?></span><span class="inv-history-main"><b><?= e($statuses[$h['status']] ?? $h['status']) ?></b><small><?= e($h['created_at']) ?> UTC · <?= e($h['user_name']) ?></small></span><span class="inv-history-count"><?= $number($h['stock_changes'] + $h['price_changes']) ?><small>cambios</small></span></a></li><?php endforeach; ?></ol></section><?php endif; ?>
</div>
<script src="<?= e(assetVersion('/assets/js/inventory.js')) ?>" defer></script>
<?php include __DIR__ . '/partials/v2_end.php'; ?>
