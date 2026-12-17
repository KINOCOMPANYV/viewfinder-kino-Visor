<?php
/** Admin → 🛍 Shopify. Variables: $push, $history, $ready, $configured, $error, $flash, $number (src/controllers/admin_shopify.php). */
$plan = $push['plan'] ?? null;
$statuses = ['preview' => 'Vista previa', 'sending' => 'Enviando', 'sent' => 'Enviado', 'partial' => 'Enviado con errores'];
$isLatest = $push && $history && (int) $push['id'] === (int) ($history[0]['id'] ?? 0);
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Shopify · Admin Sistema Kino Company SAS V1</title>
    <style>body{background:var(--color-bg,#161618);color:var(--color-text,#f5f5f7)} .pb-main table{width:100%;border-collapse:collapse} .pb-main td,.pb-main th{padding:4px 8px;border-bottom:1px solid rgba(128,128,128,.25);text-align:left}</style>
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
        <?php $adminNav = 'shopify'; include __DIR__ . '/partials/nav.php'; ?>
        <h1 class="pb-title">🛍 Enviar a Shopify Poedagar</h1>
        <p class="pb-help">Lleva a la web de Poedagar lo que tiene el visor: <b>existencias</b> (última carga SYS o KYTE; si no hay, STOCK de la Hoja master)
            <?= ShopifySync::reserve() ? 'menos <b>' . (int) ShopifySync::reserve() . '</b> de reserva ' : '' ?>y <b>precio</b> = Precio SYS × <?= e((string) ShopifySync::multiplier()) ?>, sin IVA.
            0 o negativo queda en 0 (agotado, no se despublica). Nunca crea productos en Shopify. Primero vista previa: <b>no cambia nada</b> hasta que confirmes.</p>

        <?php if ($error): ?><p class="pb-empty" style="color:#ff8080">⚠️ <?= e($error) ?></p><?php endif; ?>
        <?php if ($flash): ?><p class="pb-help" style="color:#7ee2a8"><?= e($flash) ?></p><?php endif; ?>
        <?php if (!$ready): ?><p class="pb-help" style="color:#ffb366">Falta la migración 042 (se aplica sola al reiniciar el servicio).</p><?php endif; ?>
        <?php if (!$configured): ?><p class="pb-help" style="color:#ffb366">Faltan las credenciales de Shopify en Railway: <code>SHOPIFY_SHOP</code>, <code>SHOPIFY_CLIENT_ID</code> y <code>SHOPIFY_CLIENT_SECRET</code> (las mismas del servicio V2). Guía: docs/SHOPIFY.md.</p><?php endif; ?>

        <form method="post" class="pb-bar">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="hidden" name="accion" value="previa">
            <button type="submit" class="btn btn-sm btn-primary" <?= ($ready && $configured) ? '' : 'disabled' ?>>Generar vista previa</button>
            <span class="pb-help">Lee Shopify y el visor; puede tardar un minuto.</span>
        </form>

        <?php if ($plan): ?>
            <h2 class="pb-title" style="font-size:1.05rem;margin-top:1.4rem">#<?= (int) $push['id'] ?> · <?= e($statuses[$push['status']] ?? $push['status']) ?> ·
                <?= $number($push['stock_changes']) ?> existencias y <?= $number($push['price_changes']) ?> precios cambiarían</h2>
            <p class="pb-help"><?= $number($plan['variantes_shopify'] ?? 0) ?> variantes en Shopify · <?= $number($plan['same'] ?? 0) ?> ya al día ·
                <?= $number(count($plan['sin_sys'] ?? [])) ?> sin dato en el visor · <?= $number(count($plan['sin_sku'] ?? [])) ?> sin SKU ·
                <?= $number(count($plan['ambiguos'] ?? [])) ?> ambiguos · <?= $number(count($plan['no_rastreado'] ?? [])) ?> sin control de inventario (estos no se tocan).</p>

            <?php foreach ([['stock', 'Existencias que cambiarían'], ['price', 'Precios que cambiarían']] as [$k, $label]): if (empty($plan[$k])) continue; ?>
                <details><summary><b><?= e($label) ?></b> (<?= $number(count($plan[$k])) ?>)</summary>
                    <table><thead><tr><th>SKU</th><th>Producto</th><th>Antes</th><th>Después</th></tr></thead><tbody>
                    <?php foreach (array_slice($plan[$k], 0, 300) as $r): ?><tr><td><b><?= e($r['sku']) ?></b></td><td><?= e($r['titulo']) ?></td><td><?= e((string) $r['antes']) ?></td><td><?= e((string) $r['despues']) ?></td></tr><?php endforeach; ?>
                    </tbody></table><?php if (count($plan[$k]) > 300): ?><p class="pb-help">Se muestran los primeros 300.</p><?php endif; ?>
                </details>
            <?php endforeach; ?>
            <?php foreach ([['sin_sys', 'Para revisar a mano: sin dato en el visor'], ['sin_sku', 'Para revisar a mano: variantes sin SKU'], ['ambiguos', 'Para revisar a mano: código ambiguo']] as [$k, $label]): if (empty($plan[$k])) continue; ?>
                <details><summary><?= e($label) ?> (<?= $number(count($plan[$k])) ?>)</summary>
                    <p class="pb-help"><?= e(implode(' · ', array_map(fn($r) => ($r['sku'] ?? '(sin SKU)') . ' ' . $r['titulo'], array_slice($plan[$k], 0, 200)))) ?></p>
                </details>
            <?php endforeach; ?>

            <?php if ($push['status'] === 'preview'): ?>
                <?php if (!$isLatest): ?><p class="pb-help" style="color:#ffb366">Hay una vista previa más nueva: abre esa.</p>
                <?php elseif ($push['stock_changes'] + $push['price_changes'] === 0): ?><p class="pb-help" style="color:#7ee2a8">Shopify ya está al día. No hay nada que enviar.</p>
                <?php else: ?>
                    <form method="post" class="pb-bar" style="flex-wrap:wrap;gap:10px;margin-top:1rem">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="accion" value="enviar">
                        <input type="hidden" name="envio" value="<?= (int) $push['id'] ?>">
                        <label><input type="checkbox" name="confirmo" value="1" required> Confirmo cambiar <?= $number($push['stock_changes']) ?> existencias y <?= $number($push['price_changes']) ?> precios en la tienda real (se guardan los valores anteriores).</label>
                        <button type="submit" class="btn btn-sm btn-primary">Confirmar y enviar a Shopify</button>
                    </form>
                <?php endif; ?>
            <?php elseif (!empty($push['result'])): $r = $push['result']; ?>
                <p class="pb-help"><b>Resultado:</b> <?= $number($r['stock_ok']) ?> existencias y <?= $number($r['price_ok']) ?> precios actualizados · <?= e((string) $push['sent_at']) ?> UTC.</p>
                <?php if (!empty($r['errores'])): ?><p class="pb-empty" style="color:#ff8080">Errores: <?= e(implode(' | ', $r['errores'])) ?></p><?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($history): ?>
            <h2 class="pb-title" style="font-size:1.05rem;margin-top:1.4rem">Últimos envíos</h2>
            <ul class="pb-help">
                <?php foreach ($history as $h): ?>
                    <li><a href="/admin/shopify?envio=<?= (int) $h['id'] ?>">#<?= (int) $h['id'] ?> · <?= e($statuses[$h['status']] ?? $h['status']) ?></a> · <?= e($h['created_at']) ?> UTC · <?= $number($h['stock_changes'] + $h['price_changes']) ?> cambios</li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </main>
</body>

</html>
