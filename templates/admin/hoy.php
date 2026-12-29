<?php
/**
 * «Hoy»: inicio de Administración con KINO_UI_V2=1 (adaptado de v2 a las tablas de main). Solo lee.
 * Cada tarjeta abre su lista. Si una consulta falla o no hay registro se dice «Sin dato», nunca 0; un módulo apagado no sale.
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

// [título, texto, botón, ruta, número|null, tono si hay pendientes]
$todo = [
    ['Por alistar', 'Pedidos que la bodega debe preparar.', 'Preparar', '/pedidos-alistar',
        $count("SELECT COUNT(*) FROM warehouse_orders WHERE deleted_at IS NULL AND status <> 'listo'"), 'warn'],
    ['Listos para facturar', 'Ya alistados, falta marcarlos como facturados.', 'Ver listos', '/pedidos-alistar?tab=listo',
        $count("SELECT COUNT(*) FROM warehouse_orders WHERE deleted_at IS NULL AND status = 'listo' AND invoiced_at IS NULL"), 'warn'],
    ['Agotados por enviar', 'Códigos en cola para retirar o devolver en Google Fotos.', 'Revisar', '/admin/agotados',
        $count("SELECT COUNT(*) FROM agotados WHERE status = 'pendiente'"), 'warn'],
];
if (kyteOrdersEnabled()) {
    $todo[] = ['Reservas vencidas', 'Pedidos confirmados cuya reserva ya venció.', 'Revisar', '/vender?v=pedidos',
        $count("SELECT COUNT(*) FROM orders o WHERE o.stage = 'confirmado' AND o.expires_at < NOW()
            AND EXISTS (SELECT 1 FROM stock_commits c WHERE c.order_id = o.id AND c.status = 'reservado')
            AND NOT EXISTS (SELECT 1 FROM stock_commits c WHERE c.order_id = o.id AND c.status IN ('facturado', 'conciliado'))"), 'bad'];
}
$catalog = [
    ['Sin foto', 'Productos activos sin portada: no salen en el catálogo.', 'Ver lista', '/admin/products?estado=sinportada', $products('sinportada'), 'plain'],
    ['Sin precio', 'Productos sin precio en la tabla.', 'Ver lista', '/admin/products?estado=sinprecio', $products('sinprecio'), 'plain'],
];

$load = null; $loadErr = false;
try {
    $load = $db->query("SELECT source, UNIX_TIMESTAMP(applied_at) AS ts, TIMESTAMPDIFF(HOUR, applied_at, NOW()) AS h FROM inventory_loads
        WHERE applied_at IS NOT NULL AND reverted_at IS NULL ORDER BY applied_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $e) { $loadErr = true; }
$review = $count("SELECT COUNT(*) FROM inventory_loads WHERE status = 'revision'");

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
    <title>Hoy · Admin Sistema Kino V1</title>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
</head>
<?php $adminNav = 'hoy'; include __DIR__ . '/partials/header.php'; ?>
<main class="container">
    <form class="v2-find" action="/admin/products" method="get" role="search">
        <input type="search" name="q" placeholder="Buscar producto por código o nombre" aria-label="Buscar producto por código o nombre">
        <button class="btn btn-primary">Buscar</button>
    </form>
    <div class="v2-news" id="v2News" hidden>
        <p><b>Qué hay de nuevo.</b> Este es el nuevo inicio: arriba está lo pendiente y cada tarjeta abre su lista.
            Las pantallas de siempre siguen en el menú<span class="v2-solo-cel"> («Más»)</span>.
            Si prefieres lo de antes, usa «Volver a la vista anterior».</p>
        <button type="button" class="btn btn-sm btn-secondary">Entendido</button>
    </div>
    <h1 class="v2-h">Lo que toca ahora</h1>
    <div class="v2-hoy"><?php foreach ($todo as $c) $card($c); ?></div>
    <h2 class="v2-h">Inventario y catálogo</h2>
    <div class="v2-hoy">
        <a class="v2-hoy-card tone-<?= $load ? ($load['h'] >= 24 ? 'warn' : 'ok') : 'none' ?>" href="/admin/inventario">
            <span class="v2-hoy-num sin"><?= $load ? e((new DateTime('@' . (int) $load['ts']))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y H:i')) : 'Sin dato' ?></span>
            <b>Última carga de inventario</b>
            <span class="v2-hoy-text"><?= $load ? 'Origen: ' . e($load['source']) . '.' . ($load['h'] >= 24 ? ' Hace ' . intdiv((int) $load['h'], 24) . ' día(s).' : '')
                : ($loadErr ? 'No se pudo leer el historial.' : 'Aún no hay cargas aplicadas en este historial.') ?><?= $review ? ' ' . $review . ' por revisar.' : '' ?></span>
            <span class="v2-hoy-go">Ver inventario ›</span>
        </a>
        <?php foreach ($catalog as $c) $card($c); ?>
    </div>
</main>
<script>
(function () { // aviso de una sola vez por navegador
    var n = document.getElementById('v2News'), k = 'kinoNuevoHoy';
    try { if (localStorage.getItem(k)) return; } catch (e) { return; }
    n.hidden = false;
    n.querySelector('button').addEventListener('click', function () { localStorage.setItem(k, '1'); n.hidden = true; });
})();
</script>
</body>
</html>
