<?php
$v2 = ['nav' => 'inventario', 'title' => 'Enviar a Shopify', 'subtitle' => 'Hoja master → web Poedagar. Único camino que cambia la tienda. Primero vista previa.', 'styles' => ['/assets/css/inventory.css']];
include __DIR__ . '/partials/v2_start.php';
$plan = $push['plan'] ?? null;
$statuses = ['preview' => 'Vista previa', 'sending' => 'Enviando', 'sent' => 'Enviado', 'partial' => 'Enviado con errores'];
$isFresh = $push && strtotime($push['created_at'] . ' UTC') >= time() - 3600;
?>
<div class="inv-page">
    <?php if ($error): ?><div class="inv-notice inv-notice--error" role="alert"><b>No se completó.</b><p><?= e($error) ?></p></div><?php endif; ?>
    <?php if ($flash): ?><p class="inv-notice" role="status"><?= e($flash) ?></p><?php endif; ?>
    <?php if (!$ready): ?><div class="inv-notice inv-notice--warning"><b>Preparación pendiente</b><p>Falta la migración 048.</p></div><?php endif; ?>
    <?php if (!$configured): ?><div class="inv-notice inv-notice--warning"><b>Faltan credenciales de Shopify</b><p>Agrega en Railway (servicio v2): <code>SHOPIFY_SHOP</code>, <code>SHOPIFY_CLIENT_ID</code> y <code>SHOPIFY_CLIENT_SECRET</code>. Guía: docs/SHOPIFY.md.</p></div><?php endif; ?>

    <section class="inv-panel">
        <header class="inv-panel-head"><span class="inv-eyebrow">PASO 1</span><h2>Vista previa</h2>
            <p>Lee la <b>Hoja master</b> en vivo (fuente de verdad) y la compara con Shopify. <b>No cambia nada en Shopify.</b> Precio = PRICE (SYS) × <?= e((string) ShopifySync::multiplier()) ?>, sin IVA. Stock web por variante = STOCK − <?= ShopifySync::reserve() ?> (mínimo 0; la Hoja master no cambia). Una variante en 0 sale agotada y el modelo sigue a la venta. STOCK vacío = pendiente, no se toca. Última carga SYS: <?= $latest ? e($latest['filename']) . ' · #' . (int) $latest['id'] : 'ninguna' ?>.</p></header>
        <form method="post" data-inventory-form><input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="previa">
            <button class="v2-btn" type="submit" <?= ($ready && $configured) ? '' : 'disabled' ?>>Generar vista previa</button>
            <p class="inv-progress" data-inventory-progress hidden>Leyendo Hoja master y Shopify… puede tardar un minuto.</p></form>
    </section>

    <?php if ($plan): ?>
    <section class="inv-panel inv-result">
        <header class="inv-panel-head"><span class="inv-eyebrow">VISTA PREVIA #<?= (int) $push['id'] ?> · <?= e($statuses[$push['status']] ?? $push['status']) ?></span>
            <h2><?= $number($push['stock_changes']) ?> existencias y <?= $number($push['price_changes']) ?> precios cambiarían</h2>
            <p>Reserva <?= (int) ($plan['reserva'] ?? 0) ?> por variante · <?= $number($plan['filas_hoja'] ?? 0) ?> códigos en la Hoja master · <?= $number($plan['variantes_shopify'] ?? 0) ?> variantes en Shopify · <?= $number($plan['same'] ?? 0) ?> ya están al día.</p></header>
        <div class="inv-stats"><div><b><?= $number(count($plan['pendientes'] ?? [])) ?></b><span>pendientes de revisión (STOCK vacío, no se tocan)</span></div><div><b><?= $number(count($plan['sin_sys'] ?? [])) ?></b><span>en Shopify y no en la Hoja master (no se tocan)</span></div><div><b><?= $number(count($plan['sin_sku'] ?? [])) ?></b><span>variantes sin SKU (no se tocan)</span></div><div><b><?= $number(count($plan['ambiguos'] ?? [])) ?></b><span>códigos ambiguos (no se tocan)</span></div><div><b><?= $number(count($plan['no_rastreado'] ?? [])) ?></b><span>sin control de inventario</span></div></div>
        <div class="inv-result-body">
        <?php foreach ([['stock', 'Existencias que cambiarían'], ['price', 'Precios que cambiarían']] as [$k, $label]): if (empty($plan[$k])) continue; ?>
            <details class="inv-report"><summary><?= e($label) ?> <span><?= $number(count($plan[$k])) ?></span></summary>
            <table class="inv-table"><thead><tr><th>SKU</th><th>Producto</th><th>Antes</th><th>Después</th></tr></thead><tbody>
            <?php foreach (array_slice($plan[$k], 0, 100) as $r): ?><tr><td data-label="SKU"><b><?= e($r['sku']) ?></b></td><td data-label="Producto"><?= e($r['titulo']) ?></td><td data-label="Antes"><?= e((string) $r['antes']) ?></td><td data-label="Después"><?= e((string) $r['despues']) ?></td></tr><?php endforeach; ?>
            </tbody></table><?php if (count($plan[$k]) > 100): ?><p class="inv-help">Se muestran los primeros 100.</p><?php endif; ?></details>
        <?php endforeach; ?>
        <?php foreach ([['pendientes', 'Pendientes de revisión: falta el dato en la Hoja master'], ['vende_sin_stock', 'Ojo: «Seguir vendiendo sin stock» activado en Shopify (no se verán agotadas)'], ['modelos_agotados', 'Modelos que quedarían agotados (todas sus variantes en 0)'], ['sin_sys', 'Para revisar a mano: en Shopify y no en la Hoja master'], ['sin_sku', 'Para revisar a mano: variantes sin SKU'], ['ambiguos', 'Para revisar a mano: código ambiguo']] as [$k, $label]): if (empty($plan[$k])) continue; ?>
            <details class="inv-report"><summary><?= e($label) ?> <span><?= $number(count($plan[$k])) ?></span></summary>
            <p class="inv-help"><?= e(implode(' · ', array_map(fn($r) => ($k === 'sin_sku' ? '(sin SKU)' : ($r['sku'] ?? '')) . ' ' . $r['titulo'] . (!empty($r['nota']) ? ' (' . $r['nota'] . ')' : ''), array_slice($plan[$k], 0, 150)))) ?></p></details>
        <?php endforeach; ?>

        <?php if ($push['status'] === 'preview'): ?>
            <?php if (!$isFresh): ?><p class="inv-notice inv-notice--warning">Esta vista previa tiene más de 1 hora. Genera una nueva para leer la Hoja master al día.</p>
            <?php elseif ($push['stock_changes'] + $push['price_changes'] === 0): ?><p class="inv-notice">Shopify ya está al día. No hay nada que enviar.</p>
            <?php else: ?>
            <form method="post" class="inv-upload" data-inventory-form><input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="enviar"><input type="hidden" name="envio" value="<?= (int) $push['id'] ?>">
                <label class="inv-option"><input type="checkbox" name="confirmo" value="1" required><span><b>Confirmo escribir en Shopify</b><small>Cambia <?= $number($push['stock_changes']) ?> existencias y <?= $number($push['price_changes']) ?> precios en la tienda real. Se guardan los valores anteriores.</small></span></label>
                <button class="v2-btn inv-submit" type="submit">Confirmar y enviar a Shopify</button>
                <p class="inv-progress" data-inventory-progress hidden>Enviando a Shopify. No cierres esta página…</p></form>
            <?php endif; ?>
        <?php elseif ($push['result']): $r = $push['result']; ?>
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
