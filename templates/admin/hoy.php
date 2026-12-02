<?php
/** v2 · «Hoy»: inicio por rol. Tarjetas grandes con conteo y un botón por tarea; lo que no toca al rol no se muestra. */
require_once __DIR__ . '/../../src/services/Orders.php';
$db = getDB();
$role = currentRole();
$me = sessionUser();
$counts = [];
try {
    [$visSql, $visArgs] = Orders::visibility($role, $me);
    $st = $db->prepare("SELECT o.stage, COUNT(*) FROM orders o WHERE $visSql GROUP BY o.stage");
    $st->execute($visArgs);
    $counts = $st->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Throwable $e) { /* migración 041 aún sin aplicar */ }
$n = fn(string ...$k) => array_sum(array_map(fn($s) => (int) ($counts[$s] ?? 0), $k));
$isAdm = in_array($role, ['admin', 'dev'], true);
$name = $me ? ($me['name'] !== '' ? $me['name'] : $me['username']) : 'Admin';
$v2 = ['nav' => 'hoy', 'title' => 'Hoy', 'subtitle' => 'Hola, ' . $name . '. Esto es lo que toca ahora.'];
include __DIR__ . '/partials/v2_start.php';

// [tono, número|null, título, texto, botón, ruta]  tono: ok | warn | info | bad | plain
$cards = [];
if ($isAdm || $role === 'vendedor') {
    $cards[] = ['plain', null, 'Nuevo pedido', 'Elige cliente, toca los productos y listo.', 'Empezar', '/vender'];
}
if ($isAdm || $role === 'vendedor' || $role === 'facturacion') {
    $cards[] = ['info', $n('recibido'), 'Recibidos', 'Pedidos nuevos esperando pasar a alistar.', 'Revisar', '/pedidos?etapa=recibido'];
}
if ($isAdm || $role === 'bodega') {
    $cards[] = ['warn', $n('por_alistar', 'en_alistamiento'), 'Por preparar', 'Pedidos que la bodega debe preparar.', 'Preparar', '/pedidos?mio=1'];
}
if ($isAdm || $role === 'facturacion') {
    $cards[] = ['ok', $n('listo_facturar'), 'Listos para facturar', 'Ya alistados, falta facturarlos.', 'Facturar', '/pedidos?etapa=listo_facturar'];
}
if ($isAdm || in_array($role, ['vendedor', 'facturacion'], true)) {
    $cards[] = [$v2Cobro[1] ? 'bad' : ($v2Cobro[0] ? 'warn' : 'plain'), $v2Cobro[0], 'Por cobrar', $v2Cobro[0] ? 'Clientes con deuda de más de 20 días.' : 'Nadie debe más de 20 días.', 'Ver clientes', '/clientes?cartera=20'];
}
if ($isAdm || $role === 'facturacion') {
    $stale = $v2Inv && $v2Inv['stale'];
    $cards[] = [$stale ? 'bad' : 'ok', null, 'Inventario SYS', $stale ? 'Está sin actualizar. Súbelo para que el stock sea real.' : 'Al día.', $stale ? 'Subir archivo' : 'Ver inventario', '/admin/inventario'];
}
?>
<div class="v2-hoy">
    <?php foreach ($cards as [$tone, $num, $title, $text, $btn, $href]): ?>
    <a class="v2-card v2-hoy-card tone-<?= e($tone) ?>" href="<?= e($href) ?>">
        <span class="v2-hoy-num"><?= $num === null ? '' : (int) $num ?></span>
        <b><?= e($title) ?></b>
        <span class="v2-hoy-text"><?= e($text) ?></span>
        <span class="v2-btn"><?= e($btn) ?></span>
    </a>
    <?php endforeach; ?>
    <?php if (!$cards): ?><p class="v2-card" style="padding:1.2rem">Tu perfil no tiene tareas aquí todavía.</p><?php endif; ?>
</div>
<?php include __DIR__ . '/partials/v2_end.php'; ?>
