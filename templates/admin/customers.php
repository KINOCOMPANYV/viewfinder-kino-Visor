<?php
/** Clientes y cartera (ver src/controllers/customers.php). Lista o ficha según $customer. */
$money = fn($v) => '$' . number_format((float) $v, 0, '.', ',');
$date = fn(?string $d) => $d ? substr($d, 8, 2) . '/' . substr($d, 5, 2) . '/' . substr($d, 0, 4) : '';
$badge = function (array $c) use ($money): string {
    if ((float) $c['balance'] <= 0) return '<span class="v2-stage cli-ok">Al día</span>';
    $days = Customers::days($c);
    $tone = $days > Customers::LATE_DAYS ? 'late' : ($days > Customers::WARN_DAYS ? 'warn' : 'owes');
    return '<span class="v2-stage cli-' . $tone . '">Debe ' . $money($c['balance']) . '</span>'
        . ($days ? '<small class="cli-days cli-' . $tone . '">' . ($days === 1 ? 'hace 1 día' : "hace $days días") . '</small>' : '');
};
$wa = function (string $phone): string {
    $key = Orders::phoneKey($phone);
    return $key === null ? '' : 'https://wa.me/' . (strlen($key) === 10 ? '57' : '') . $key;
};
$flash = $_SESSION['cli_flash'] ?? null;
unset($_SESSION['cli_flash']);
$old = $flash[2] ?? null; // ficha que no se pudo guardar
$fields = function (array $c): void {
    foreach (['name' => ['Nombre', 120], 'phone' => ['Teléfono', 40], 'doc_id' => ['Cédula o NIT', 40], 'city' => ['Ciudad', 80], 'address' => ['Dirección', 255]] as $k => [$label, $max]): ?>
        <label><?= $label ?><input name="<?= $k ?>" maxlength="<?= $max ?>" value="<?= e($c[$k] ?? '') ?>"<?= $k === 'name' ? ' required' : '' ?><?= $k === 'phone' ? ' inputmode="tel"' : '' ?>></label>
    <?php endforeach; ?>
    <label class="cli-wide">Nota<textarea name="note" rows="2" maxlength="1000"><?= e($c['note'] ?? '') ?></textarea></label>
<?php };
?><!DOCTYPE html>
<html lang="es" data-default-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($customer['name'] ?? 'Clientes') ?> · Sistema Kino V1</title>
    <script src="/assets/js/theme.js?v=<?= APP_VERSION ?>"></script>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= APP_VERSION ?>">
</head>
<?php $adminNav = 'clientes'; include __DIR__ . '/partials/header.php'; ?>
<main class="container cli">
    <?php if ($flash): ?><p class="inv-msg <?= $flash[0] === 'ok' ? 'ok' : 'bad' ?>" role="status"><?= e($flash[1]) ?></p><?php endif; ?>

    <?php if (!$customer): ?>
    <div class="v2-head"><h1>Clientes</h1></div>
    <div class="v2-stats">
        <div><b><?= $summary['clients'] ? $money($summary['total']) : 'Sin dato' ?></b><span>Cartera por cobrar</span></div>
        <div><b><?= $summary['clients'] ? $summary['owing'] : 'Sin dato' ?></b><span>Clientes que deben</span></div>
        <div><b><?= $summary['clients'] ?></b><span>Clientes</span></div>
    </div>
    <?php if ($canData): ?>
    <details class="cli-box cli-new"<?= $old === null && ($list || $q !== '' || $filter !== '') ? '' : ' open' ?>>
        <summary class="btn btn-primary">+ Cliente</summary>
        <form method="post" action="/clientes" class="cli-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="ficha">
            <?php $fields($old ?? []); ?>
            <button class="btn btn-primary">Guardar cliente</button>
        </form>
    </details>
    <?php endif; ?>
    <div class="v2-card">
        <form class="v2-bar" method="get" action="/clientes" role="search">
            <input type="search" class="v2-search" name="q" value="<?= e($q) ?>" placeholder="Buscar cliente" aria-label="Buscar cliente por nombre, teléfono, cédula o ciudad">
            <?php if ($filter !== ''): ?><input type="hidden" name="cartera" value="<?= e($filter) ?>"><?php endif; ?>
            <button class="btn btn-secondary">Buscar</button>
            <nav class="v2-chips" aria-label="Cartera">
                <?php foreach (['' => ['Todos', $summary['clients']], 'debe' => ['Deben', $summary['owing']], '20' => ['Más de 20 días', $summary['over20']], '40' => ['Más de 40 días', $summary['over40']]] as $k => [$label, $n]): $k = (string) $k; ?>
                    <a class="v2-chip<?= $filter === $k ? ' on' : '' ?>" href="/clientes?<?= e(http_build_query(array_filter(['cartera' => $k, 'q' => $q], 'strlen'))) ?>"<?= $filter === $k ? ' aria-current="true"' : '' ?>><?= $label ?> <b><?= $n ?></b></a>
                <?php endforeach; ?>
            </nav>
        </form>
        <?php if ($list): ?>
        <ul class="cli-list">
            <?php foreach ($list as $c): ?>
                <li><a href="/clientes/<?= (int) $c['id'] ?>"><span class="cli-who"><b><?= e($c['name']) ?></b><small><?= e(implode(' · ', array_filter([$c['phone'], $c['city']]))) ?></small></span><span class="cli-money"><?= $badge($c) ?></span></a></li>
            <?php endforeach; ?>
        </ul>
        <?php if (count($list) === 200): ?><p class="v2-hint cli-pad">Se muestran 200. Busca por nombre o teléfono para ver los demás.</p><?php endif; ?>
        <?php else: ?>
            <p class="cli-empty"><?= $summary['clients'] ? 'Ningún cliente con ese filtro. <a href="/clientes">Ver todos</a>' : 'Todavía no hay clientes. Crea el primero con «+ Cliente».' ?></p>
        <?php endif; ?>
    </div>

    <?php else: ?>
    <a class="v2-back" href="/clientes">Clientes</a>
    <div class="v2-head">
        <h1><?= e($customer['name']) ?></h1>
        <span class="cli-acts">
            <?php if ($wa((string) $customer['phone']) !== ''): ?><a class="btn btn-secondary" href="<?= e($wa((string) $customer['phone'])) ?>" target="_blank" rel="noopener">WhatsApp</a><?php endif; ?>
        </span>
    </div>
    <section class="cli-box">
        <h2>Cartera</h2>
        <p class="cli-now"><?= $badge($customer) ?><?= $customer['debt_since'] ? ' <span class="cli-muted">desde el ' . $date($customer['debt_since']) . '</span>' : '' ?></p>
        <?php if ($customer['balance_note'] !== ''): ?><p class="cli-muted"><?= e($customer['balance_note']) ?></p><?php endif; ?>
        <?php if ($canMoney): ?>
        <form method="post" action="/clientes/<?= (int) $customer['id'] ?>" class="cli-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="cartera">
            <label>Saldo que debe ($)<input name="balance" inputmode="numeric" value="<?= number_format((float) $customer['balance'], 0, '.', ',') ?>"></label>
            <label>Debe desde<input type="date" name="debt_since" max="<?= Customers::today()->format('Y-m-d') ?>" value="<?= e((string) $customer['debt_since']) ?>"></label>
            <label class="cli-wide">Nota<input name="balance_note" maxlength="255" value="<?= e($customer['balance_note']) ?>" placeholder="Ej.: factura 1234, abonó el 20"></label>
            <button class="btn btn-primary">Guardar cartera</button>
            <small class="cli-muted">0 = al día. Sin fecha, cuenta desde hoy.</small>
        </form>
        <?php endif; ?>
        <?php if ($log): ?>
        <details class="cli-log"><summary>Cambios de la cartera (<?= count($log) ?>)</summary>
            <ul><?php foreach ($log as $l): ?><li><span><?= e((new DateTime($l['created_at']))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y H:i')) ?> · <?= e($l['user_name']) ?><?= $l['note'] !== '' ? ' · ' . e($l['note']) : '' ?></span><b><?= $money($l['balance_before']) ?> → <?= $money($l['balance_after']) ?></b></li><?php endforeach; ?></ul>
        </details>
        <?php endif; ?>
    </section>
    <?php if (kyteOrdersEnabled()): ?>
    <section class="cli-box">
        <h2>Pedidos</h2>
        <?php if ($orders): ?>
            <ul class="cli-orders"><?php foreach (array_slice($orders, 0, 20) as $o): ?><li><a href="/vender?v=pedidos&amp;cliente=<?= (int) $customer['id'] ?>&amp;abrir=<?= (int) $o['id'] ?>"><span><?= e($o['number']) ?> · <?= e($date($o['date'])) ?> · <?= e(ucfirst($o['state'])) ?></span><b><?= $money($o['total']) ?></b></a></li><?php endforeach; ?></ul>
        <?php else: ?><p class="cli-muted">Todavía no tiene pedidos.</p><?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($canData): ?>
    <details class="cli-box"<?= $old === null ? '' : ' open' ?>><summary><h2>Datos del cliente</h2></summary>
        <form method="post" action="/clientes/<?= (int) $customer['id'] ?>" class="cli-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="ficha">
            <?php $fields($old ?? $customer); ?>
            <button class="btn btn-primary">Guardar datos</button>
        </form>
    </details>
    <?php else: ?>
    <section class="cli-box"><h2>Datos del cliente</h2><p><?= e(implode(' · ', array_filter([$customer['phone'], $customer['doc_id'], $customer['city'], $customer['address']]))) ?: '<span class="cli-muted">Sin datos.</span>' ?></p></section>
    <?php endif; ?>
    <?php endif; ?>
</main>
</body>
</html>
