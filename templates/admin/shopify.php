<?php
/** Admin → 🛍 Shopify. Variables: $send, $history, $ready, $error, $flash (src/controllers/admin_shopify.php). */
$plan = $send['plan'] ?? null;
$result = $send['result'] ?? null;
$status = $send['status'] ?? '';
$statuses = ['preview' => 'Vista previa', 'sending' => 'Enviando o interrumpido', 'sent' => 'Enviado', 'partial' => 'Enviado incompleto',
    'reverted' => 'Revertido', 'revert_partial' => 'Revertido en parte'];
$states = ['' => '', 'ok' => '✅ aceptado', 'omitido' => 'omitido', 'pendiente' => '⚠️ sin procesar', 'enviando' => '⚠️ sin respuesta', 'rechazado' => '❌ rechazado', 'revertido' => '↩ revertido'];
$fresh = $send && $status === 'preview' && $history && (int) $history[0]['id'] === (int) $send['id'] && strtotime($send['created_at'] . ' UTC') >= time() - 3600;
$canWrite = ShopifySync::writeEnabled();
$hidden = fn(string $action) => '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '"><input type="hidden" name="accion" value="' . $action . '"><input type="hidden" name="id" value="' . (int) ($send['id'] ?? 0) . '">';
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Shopify · Admin Sistema Kino Company SAS V1</title>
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
        <?php $adminNav = 'shopify'; include __DIR__ . '/partials/nav.php'; ?>
        <h1 class="pb-title">🛍 Shopify Poedagar</h1>
        <p class="pb-help">Publica lo que dice la <b>Hoja master</b>: existencias = STOCK − <?= ShopifySync::reserve() ?> (mínimo 0) por variante; precio (opcional) = PRICE × <?= e((string) ShopifySync::multiplier()) ?>.
            STOCK vacío, repetido o dudoso <b>no se toca</b>. Para actualizar el STOCK usa <a href="/admin/inventario">📦 Inventario</a>.</p>

        <?php if ($error): ?><p class="pb-empty" style="color:var(--color-danger,#ff8080)">⚠️ <?= e($error) ?></p><?php endif; ?>
        <?php if ($flash): ?><p class="pb-help" role="status"><?= e($flash) ?></p><?php endif; ?>
        <?php if (!$ready): ?><p class="pb-empty">Falta la migración 044 (se aplica al reiniciar el servicio).</p><?php endif; ?>
        <?php if (!ShopifyApi::configured()): ?><p class="pb-empty">Faltan las credenciales de Shopify en Railway (ver docs/SHOPIFY.md).</p><?php endif; ?>
        <?php if (!$canWrite): ?><p class="pb-help">🔒 Envío apagado: solo vista previa. Se activa con <code>SHOPIFY_ENVIO=1</code>.</p><?php endif; ?>

        <form method="post" class="pb-bar" style="flex-wrap:wrap;gap:10px">
            <?= $hidden('previa') ?>
            <input type="text" name="piloto" placeholder="Piloto: solo estos códigos (vacío = todos)" style="min-width:280px">
            <button type="submit" class="btn btn-sm btn-primary" <?= ($ready && ShopifyApi::configured()) ? '' : 'disabled' ?>>Generar vista previa (no cambia nada)</button>
        </form>

        <?php if ($plan):
            $count = ['stock' => 0, 'price' => 0];
            foreach ($plan['changes'] as $c) $count[$c['kind']]++; ?>
            <h2 class="pb-title" style="font-size:1.2rem">#<?= (int) $send['id'] ?> · <?= e($statuses[$status] ?? $status) ?><?= !empty($plan['piloto']) ? ' · piloto' : '' ?></h2>
            <p class="pb-help"><?= $count['stock'] ?> existencias y <?= $count['price'] ?> precios distintos · <?= (int) $plan['same'] ?> ya al día · <?= (int) $plan['variantes'] ?> variantes en Shopify · tienda <?= e($plan['shop']) ?></p>
            <?php foreach ($result['errores'] ?? [] as $msg): ?><p class="pb-help" style="color:var(--color-danger,#ff8080)"><?= e($msg) ?></p><?php endforeach; ?>

            <?php if ($fresh && $plan['changes'] && $canWrite): ?>
                <form method="post" class="pb-bar" style="flex-wrap:wrap;gap:10px">
                    <?= $hidden('enviar') ?>
                    <label><input type="checkbox" name="precios" value="1"> Incluir también los <?= $count['price'] ?> precios</label>
                    <label><input type="checkbox" name="confirmo" value="1" required> Revisé la vista previa y quiero cambiar la tienda real</label>
                    <button type="submit" class="btn btn-sm btn-primary">Enviar a Shopify</button>
                </form>
            <?php elseif ($status === 'preview' && !$fresh): ?><p class="pb-empty">Vista previa vencida o reemplazada: genera una nueva.</p><?php endif; ?>

            <?php if (!in_array($status, ['preview', 'reverted'], true)): ?>
                <div class="pb-bar" style="flex-wrap:wrap;gap:10px">
                    <form method="post"><?= $hidden('comprobar') ?><button type="submit" class="btn btn-sm btn-secondary">Comprobar en Shopify (solo lee)</button></form>
                    <?php if ($canWrite): ?><form method="post"><?= $hidden('revertir') ?><label><input type="checkbox" name="confirmo" value="1" required> Volver a los valores anteriores</label> <button type="submit" class="btn btn-sm btn-secondary">Revertir</button></form><?php endif; ?>
                </div>
            <?php endif; ?>

            <?php foreach ([['stock', 'Existencias'], ['price', 'Precios']] as [$kind, $label]): if (!$count[$kind]) continue; ?>
                <details <?= $kind === 'stock' ? 'open' : '' ?>><summary><b><?= $label ?></b> (<?= $count[$kind] ?>)</summary>
                    <div class="pb-table-wrap"><table class="pb-table"><thead><tr><th>SKU</th><th>Producto</th><th>Hoja master</th><th>Antes</th><th>Nuevo</th><th>Estado</th></tr></thead><tbody>
                    <?php foreach ($plan['changes'] as $c): if ($c['kind'] !== $kind) continue; ?>
                        <tr><td data-h="SKU"><b><?= e($c['sku']) ?></b></td><td data-h="Producto"><?= e($c['titulo']) ?></td><td data-h="Hoja master"><?= e((string) $c['master']) ?></td><td data-h="Antes"><?= e((string) $c['from']) ?></td><td data-h="Nuevo"><b><?= e((string) $c['to']) ?></b></td>
                            <td data-h="Estado"><?= e(($states[$c['st']] ?? $c['st']) . (!empty($c['motivo']) ? ': ' . $c['motivo'] : '')) ?><?= $c['st'] !== '' && isset($c['visto']) ? ' · en Shopify: ' . e((string) $c['visto']) : '' ?></td></tr>
                    <?php endforeach; ?>
                    </tbody></table></div></details>
            <?php endforeach; ?>

            <?php foreach (['pendientes' => 'Pendientes: falta un dato confiable (no se tocan)', 'ambiguos' => 'Código ambiguo (no se toca)', 'sin_hoja' => 'En Shopify y no en la Hoja master (no se tocan)',
                'sin_sku' => 'Variantes sin SKU (no se tocan)', 'no_rastreado' => 'Sin control de inventario en Shopify', 'vende_sin_stock' => 'Ojo: «Seguir vendiendo sin stock» activo'] as $k => $label): if (empty($plan[$k])) continue; ?>
                <details><summary><b><?= e($label) ?></b> (<?= count($plan[$k]) ?>)</summary>
                    <p class="pb-help"><?php foreach ($plan[$k] as $r): ?><?= e(($r['sku'] !== '' ? $r['sku'] : '(sin SKU)') . ' ' . $r['titulo'] . (!empty($r['nota']) ? ' (' . $r['nota'] . ')' : '')) ?><br><?php endforeach; ?></p></details>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($history): ?>
            <h2 class="pb-title" style="font-size:1.2rem">Historial</h2>
            <div class="pb-table-wrap"><table class="pb-table"><thead><tr><th>#</th><th>Vista previa (UTC)</th><th>Estado</th><th>Envió</th><th>Revertido</th></tr></thead><tbody>
            <?php foreach ($history as $h): ?><tr><td data-h="#"><a href="/admin/shopify?envio=<?= (int) $h['id'] ?>">#<?= (int) $h['id'] ?></a></td><td data-h="Fecha"><?= e($h['created_at']) ?></td><td data-h="Estado"><?= e($statuses[$h['status']] ?? $h['status']) ?></td><td data-h="Envió"><?= e($h['sent_at'] ? $h['sent_by'] . ' · ' . $h['sent_at'] : '—') ?></td><td data-h="Revertido"><?= e($h['reverted_at'] ?? '—') ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </main>
</body>

</html>
