<?php
/**
 * Admin → 🛍 Shopify (/admin/shopify). Hoja master → web Poedagar: vista previa (solo lee) y envío con confirmación.
 * Único camino que escribe existencias y precios en la web Poedagar (decisión del dueño 2026-12-17). Reglas en docs/SHOPIFY.md.
 */
require_once __DIR__ . '/../services/ShopifySync.php';

header('Cache-Control: no-store');
$db = getDB();
$shop = new ShopifySync($db);
$ready = $shop->ready();
$configured = ShopifySync::configured();
$error = null;
$flash = $_SESSION['shopify_flash'] ?? null;
unset($_SESSION['shopify_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!verifyCsrf()) throw new RuntimeException('La sesión expiró. Recarga la página.');
        if (!$ready) throw new RuntimeException('Falta aplicar la migración 042 (se aplica sola al reiniciar el servicio).');
        if (!$configured) throw new RuntimeException('Faltan las credenciales de Shopify en Railway.');
        set_time_limit(300);
        $user = ['username' => ADMIN_USER];
        $action = (string) ($_POST['accion'] ?? '');
        if ($action === 'previa') {
            $id = $shop->preview($user);
            $_SESSION['shopify_flash'] = 'Vista previa lista. No se cambió nada en Shopify.';
        } elseif ($action === 'enviar') {
            $id = (int) ($_POST['envio'] ?? 0);
            if (($_POST['confirmo'] ?? '') !== '1') throw new RuntimeException('Marca la casilla de confirmación para enviar.');
            $res = $shop->send($id, $user);
            $_SESSION['shopify_flash'] = 'Envío terminado: ' . $res['stock_ok'] . ' existencias y ' . $res['price_ok'] . ' precios actualizados' . ($res['errores'] ? ' (con errores, revisa abajo).' : '.');
        } else {
            throw new RuntimeException('Acción no disponible.');
        }
        redirect('/admin/shopify?envio=' . $id);
    } catch (Throwable $e) {
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'No se pudo completar el proceso. Revisa el Registro.';
        if (!($e instanceof RuntimeException) && class_exists('ErrorLog')) ErrorLog::record('php', 'shopify', $e->getMessage(), __FILE__, __LINE__);
    }
}

$push = $ready ? $shop->load((int) ($_GET['envio'] ?? 0)) : null;
$history = $ready ? $shop->history() : [];
$latest = $shop->latestImport();
$plan = $push['plan'] ?? null;
$number = fn($n) => number_format((float) ($n ?? 0), 0, ',', '.');
$statuses = ['preview' => 'Vista previa', 'sending' => 'Enviando', 'sent' => 'Enviado', 'partial' => 'Enviado con errores'];
$isFresh = $push && strtotime($push['created_at'] . ' UTC') >= time() - 3600;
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
        <?php $adminNav = 'shopify'; include __DIR__ . '/../../templates/admin/partials/nav.php'; ?>
        <h1 class="pb-title">🛍 Enviar a Shopify Poedagar</h1>
        <p class="pb-help">Único camino que cambia existencias y precios de la web Poedagar. Lee la <b>Hoja master</b> en vivo (fuente de verdad; no se modifica) y la compara con Shopify.
            Precio = PRICE (SYS) × <?= e((string) ShopifySync::multiplier()) ?>, sin IVA. Stock web por variante = STOCK − <?= ShopifySync::reserve() ?> (mínimo 0).
            Una variante en 0 sale agotada y el modelo sigue a la venta. STOCK vacío = pendiente de revisión, no se toca.
            Primero sube el SYS en <a href="/admin/inventario">📦 Inventario</a> (escribe la Hoja master). Última carga SYS: <?= $latest ? e($latest['filename'] . ' · ' . $latest['created_at']) : 'ninguna' ?>.</p>

        <?php if ($error): ?><p class="pb-empty" style="color:var(--color-danger,#ff8080)">⚠️ <?= e($error) ?></p><?php endif; ?>
        <?php if ($flash): ?><p class="pb-help" role="status">✅ <?= e($flash) ?></p><?php endif; ?>
        <?php if (!$ready): ?><p class="pb-empty">Falta la migración 042 (se aplica al reiniciar el servicio).</p><?php endif; ?>
        <?php if (!$configured): ?><p class="pb-empty">Faltan credenciales de Shopify en Railway: <code>SHOPIFY_SHOP</code> y <code>SHOPIFY_CLIENT_ID</code> + <code>SHOPIFY_CLIENT_SECRET</code> (o <code>SHOPIFY_ACCESS_TOKEN</code>). Guía: docs/SHOPIFY.md.</p><?php endif; ?>

        <form method="post" class="pb-bar" style="flex-wrap:wrap;gap:10px">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="previa">
            <button type="submit" class="btn btn-sm btn-primary" <?= ($ready && $configured) ? '' : 'disabled' ?>>1 · Generar vista previa (no cambia nada)</button>
            <span class="pb-help">Lee la Hoja master y Shopify; puede tardar un minuto.</span>
        </form>

        <?php if ($plan): ?>
            <h2 class="pb-title" style="font-size:1.2rem">Vista previa #<?= (int) $push['id'] ?> · <?= e($statuses[$push['status']] ?? $push['status']) ?>:
                <?= $number($push['stock_changes']) ?> existencias y <?= $number($push['price_changes']) ?> precios cambiarían</h2>
            <p class="pb-help">Reserva <?= (int) ($plan['reserva'] ?? 0) ?> por variante · <?= $number($plan['filas_hoja'] ?? 0) ?> códigos en la Hoja master · <?= $number($plan['variantes_shopify'] ?? 0) ?> variantes en Shopify · <?= $number($plan['same'] ?? 0) ?> ya al día ·
                <?= $number(count($plan['pendientes'] ?? [])) ?> pendientes · <?= $number(count($plan['sin_sys'] ?? [])) ?> en Shopify y no en la hoja · <?= $number(count($plan['ambiguos'] ?? [])) ?> ambiguos · <?= $number(count($plan['no_rastreado'] ?? [])) ?> sin control de inventario.</p>

            <?php foreach ([['stock', 'Existencias que cambiarían'], ['price', 'Precios que cambiarían']] as [$k, $label]): if (empty($plan[$k])) continue; ?>
                <details open><summary><b><?= e($label) ?></b> (<?= $number(count($plan[$k])) ?>)</summary>
                    <div class="pb-table-wrap"><table class="pb-table"><thead><tr><th>SKU</th><th>Producto</th><?php if ($k === 'stock'): ?><th>STOCK hoja</th><?php endif; ?><th>Antes</th><th>Después</th></tr></thead><tbody>
                    <?php foreach (array_slice($plan[$k], 0, 300) as $r): ?><tr><td data-h="SKU"><b><?= e($r['sku']) ?></b></td><td data-h="Producto"><?= e($r['titulo']) ?></td><?php if ($k === 'stock'): ?><td data-h="STOCK hoja"><?= e((string) ($r['hoja'] ?? '')) ?></td><?php endif; ?><td data-h="Antes"><?= e((string) $r['antes']) ?></td><td data-h="Después"><b><?= e((string) $r['despues']) ?></b></td></tr><?php endforeach; ?>
                    </tbody></table></div><?php if (count($plan[$k]) > 300): ?><p class="pb-help">Se muestran los primeros 300.</p><?php endif; ?></details>
            <?php endforeach; ?>
            <?php foreach ([['pendientes', 'Pendientes de revisión: falta el dato en la Hoja master (no se tocan)'], ['vende_sin_stock', 'Ojo: «Seguir vendiendo sin stock» activo en Shopify (no se verán agotadas)'], ['modelos_agotados', 'Modelos que quedarían agotados (todas sus variantes en 0)'], ['sin_sys', 'En Shopify y no en la Hoja master (no se tocan)'], ['sin_sku', 'Variantes sin SKU (no se tocan)'], ['ambiguos', 'Código ambiguo (no se toca)']] as [$k, $label]): if (empty($plan[$k])) continue; ?>
                <details><summary><b><?= e($label) ?></b> (<?= $number(count($plan[$k])) ?>)</summary>
                    <p class="pb-help"><?= e(implode(' · ', array_map(fn($r) => ($k === 'sin_sku' ? '(sin SKU)' : ($r['sku'] ?? '')) . ' ' . $r['titulo'] . (!empty($r['nota']) ? ' (' . $r['nota'] . ')' : ''), array_slice($plan[$k], 0, 200)))) ?></p></details>
            <?php endforeach; ?>

            <?php if ($push['status'] === 'preview'): ?>
                <?php if (!$isFresh): ?><p class="pb-empty">Esta vista previa tiene más de 1 hora. Genera una nueva para leer la Hoja master al día.</p>
                <?php elseif ($push['stock_changes'] + $push['price_changes'] === 0): ?><p class="pb-help">✅ Shopify ya está al día. No hay nada que enviar.</p>
                <?php else: ?>
                    <form method="post" class="pb-bar" style="flex-wrap:wrap;gap:10px;margin-top:16px">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="accion" value="enviar"><input type="hidden" name="envio" value="<?= (int) $push['id'] ?>">
                        <label><input type="checkbox" name="confirmo" value="1" required> <b>Confirmo escribir en Shopify</b>: <?= $number($push['stock_changes']) ?> existencias y <?= $number($push['price_changes']) ?> precios en la tienda real (se guardan los valores anteriores).</label>
                        <button type="submit" class="btn btn-sm btn-primary">2 · Confirmar y enviar a Shopify</button>
                    </form>
                <?php endif; ?>
            <?php elseif ($push['result']): $r = $push['result']; ?>
                <p class="pb-help"><b>Resultado:</b> <?= $number($r['stock_ok']) ?> existencias y <?= $number($r['price_ok']) ?> precios actualizados · <?= e((string) $push['sent_at']) ?> UTC.</p>
                <?php if (!empty($r['errores'])): ?><p class="pb-empty" style="color:var(--color-danger,#ff8080)">⚠️ <?= e(implode(' | ', $r['errores'])) ?></p><?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($history): ?>
            <h2 class="pb-title" style="font-size:1.2rem">Últimos envíos</h2>
            <ul class="pb-help"><?php foreach ($history as $h): ?><li><a href="/admin/shopify?envio=<?= (int) $h['id'] ?>">#<?= (int) $h['id'] ?> · <?= e($statuses[$h['status']] ?? $h['status']) ?> · <?= e($h['created_at']) ?> UTC · <?= $number($h['stock_changes'] + $h['price_changes']) ?> cambios</a></li><?php endforeach; ?></ul>
        <?php endif; ?>
    </main>
</body>

</html>
