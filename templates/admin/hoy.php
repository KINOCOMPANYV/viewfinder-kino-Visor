<?php
/**
 * «Hoy»: inicio de Administración con KINO_UI_V2=1 (adaptado de v2 a las tablas de main). Solo lee.
 * También es el inicio de cada empleado (/hoy), con solo las tarjetas de sus permisos. Cada tarjeta abre su lista. Si una consulta falla o no hay registro se dice «Sin dato», nunca 0; un módulo apagado no sale.
 */
$db = getDB();
$count = function (string $sql, array $p = []) use ($db): ?int {
    try { $st = $db->prepare($sql); $st->execute($p); return (int) $st->fetchColumn(); }
    catch (Throwable $e) { error_log('hoy: ' . $e->getMessage()); return null; }
};
$products = function (string $estado) use ($count): ?int { // mismo filtro que la lista a la que enlaza
    try { [$w, $p] = adminProductFilter(['estado' => $estado]); } catch (Throwable $e) { return null; }
    return $count("SELECT COUNT(*) FROM products WHERE $w", $p);
};

$staff = staffUser();
// [título, texto, botón, ruta, número|null, tono si hay pendientes]
$todo = [];
if (userCan('edit')) $todo[] = ['Por alistar', 'Pedidos que la bodega debe preparar.', 'Preparar', '/pedidos-alistar',
    $count("SELECT COUNT(*) FROM warehouse_orders WHERE deleted_at IS NULL AND status <> 'listo'"), 'warn'];
if (userCan('invoice')) $todo[] = ['Listos para facturar', 'Ya alistados, falta marcarlos como facturados.', 'Ver listos', '/pedidos-alistar?tab=listo',
    $count("SELECT COUNT(*) FROM warehouse_orders WHERE deleted_at IS NULL AND status = 'listo' AND invoiced_at IS NULL"), 'warn'];
if (userCan('invoice')) {
    require_once __DIR__ . '/../../src/services/Customers.php';
    try { $cartera = Customers::summary($db); } catch (Throwable $e) { error_log('hoy: ' . $e->getMessage()); $cartera = null; }
    $todo[] = ['Cobros vencidos', 'Clientes que deben hace más de ' . Customers::WARN_DAYS . ' días.', 'Ver clientes', '/clientes?cartera=20',
        $cartera && $cartera['clients'] ? $cartera['over20'] : null, 'bad'];
}
if (!$staff) $todo[] = ['Agotados por enviar', 'Códigos en cola para retirar o devolver en Google Fotos.', 'Revisar', '/admin/agotados',
    $count("SELECT COUNT(*) FROM agotados WHERE status = 'pendiente'"), 'warn'];
if (kyteOrdersEnabled() && userCan('edit')) {
    $todo[] = ['Reservas vencidas', 'Pedidos confirmados cuya reserva ya venció.', 'Revisar', '/vender?v=pedidos',
        $count("SELECT COUNT(*) FROM orders o WHERE o.stage = 'confirmado' AND o.expires_at < NOW()
            AND EXISTS (SELECT 1 FROM stock_commits c WHERE c.order_id = o.id AND c.status = 'reservado')
            AND NOT EXISTS (SELECT 1 FROM stock_commits c WHERE c.order_id = o.id AND c.status IN ('facturado', 'conciliado'))"), 'bad'];
}
$catalog = $staff ? [] : [
    ['Sin foto', 'Productos activos sin portada: no salen en el catálogo.', 'Ver lista', '/admin/products?estado=sinportada', $products('sinportada'), 'plain'],
    ['Sin precio', 'Productos sin precio en la tabla.', 'Ver lista', '/admin/products?estado=sinprecio', $products('sinprecio'), 'plain'],
];

$load = null; $loadErr = false;
$inv = userCan('inventory');
if ($inv) try {
    $load = $db->query("SELECT source, UNIX_TIMESTAMP(applied_at) AS ts, TIMESTAMPDIFF(HOUR, applied_at, NOW()) AS h FROM inventory_loads
        WHERE applied_at IS NOT NULL AND reverted_at IS NULL ORDER BY applied_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $e) { $loadErr = true; }
$review = !$inv ? null : $count("SELECT COUNT(*) FROM inventory_loads WHERE status = 'revision'");

$card = function (array $c): void {
    [$title, $text, $btn, $href, $n, $tone] = $c;
    $tone = $n === null ? 'none' : ($n > 0 ? $tone : 'ok'); ?>
    <a class="v2-hoy-card tone-<?= $tone ?>" href="<?= e($href) ?>">
        <span class="v2-hoy-num<?= $n === null ? ' sin' : '' ?>"><?= $n === null ? 'Sin dato' : number_format($n, 0, ',', '.') ?></span>
        <b><?= e($title) ?></b><span class="v2-hoy-text"><?= e($text) ?></span><span class="v2-hoy-go"><?= e($btn) ?> ›</span>
    </a>
<?php };
?>
<!DOCTYPE html>
<html lang="es" data-default-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Hoy · Sistema Kino V1</title>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
</head>
<?php $adminNav = 'hoy'; include __DIR__ . '/partials/header.php'; ?>
<main class="container">
    <?php if ($staff): ?><p class="v2-hola">Hola, <b><?= e($staff['name']) ?></b></p><?php endif; ?>
    <?php if (!empty($_SESSION['staff_flash'])): ?><div class="alert alert-error" role="alert"><?= e($_SESSION['staff_flash']) ?></div><?php unset($_SESSION['staff_flash']); endif; ?>
    <form class="v2-find" action="<?= $staff ? '/buscar' : '/admin/products' ?>" method="get" role="search">
        <input type="search" name="q" placeholder="Buscar producto por código o nombre" aria-label="Buscar producto por código o nombre">
        <button class="btn btn-primary">Buscar</button>
    </form>
    <?php if (!$staff): ?><div class="v2-news" id="v2News" hidden>
        <p><b>Qué hay de nuevo.</b> Este es el nuevo inicio: arriba está lo pendiente y cada tarjeta abre su lista.
            Las pantallas de siempre siguen en el menú<span class="v2-solo-cel"> («Más»)</span>.
            Si prefieres lo de antes, usa «Volver a la vista anterior».</p>
        <button type="button" class="btn btn-sm btn-secondary">Entendido</button>
    </div><?php endif; ?>
    <h1 class="v2-h">Lo que toca ahora</h1>
    <?php if ($todo): ?><div class="v2-hoy"><?php foreach ($todo as $c) $card($c); ?></div>
    <?php elseif (!$inv): ?><p>Tu usuario todavía no tiene permisos. Pídele al administrador que te los encienda.</p><?php endif; ?>
    <?php if ($inv): ?><h2 class="v2-h"><?= $staff ? 'Inventario' : 'Inventario y catálogo' ?></h2>
    <div class="v2-hoy">
        <a class="v2-hoy-card tone-<?= $load ? ($load['h'] >= 24 ? 'warn' : 'ok') : 'none' ?>" href="/admin/inventario">
            <span class="v2-hoy-num sin"><?= $load ? e((new DateTime('@' . (int) $load['ts']))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y H:i')) : 'Sin dato' ?></span>
            <b>Última carga de inventario</b>
            <span class="v2-hoy-text"><?= $load ? 'Origen: ' . e($load['source']) . '.' . ($load['h'] >= 24 ? ' Hace ' . intdiv((int) $load['h'], 24) . ' día(s).' : '')
                : ($loadErr ? 'No se pudo leer el historial.' : 'Aún no hay cargas aplicadas en este historial.') ?><?= $review ? ' ' . $review . ' por revisar.' : '' ?></span>
            <span class="v2-hoy-go">Ver inventario ›</span>
        </a>
        <?php foreach ($catalog as $c) $card($c); ?>
    </div><?php endif; ?>
</main>
<script>
(function () { // aviso de una sola vez por navegador
    var n = document.getElementById('v2News'), k = 'kinoNuevoHoy';
    if (!n) return;
    try { if (localStorage.getItem(k)) return; } catch (e) { return; }
    n.hidden = false;
    n.querySelector('button').addEventListener('click', function () { localStorage.setItem(k, '1'); n.hidden = true; });
})();
</script>
</body>
</html>
