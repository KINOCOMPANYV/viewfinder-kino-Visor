<?php
/** Recibo de un pedido (ver src/controllers/order_receipt.php). Es un comprobante interno, no una factura. */
$money = fn($v) => '$' . number_format((float) $v, 0, ',', '.');
$sub = array_sum(array_map(fn($l) => $l['qty'] * $l['price'], $order['lines']));
$discount = (int) round($sub * $order['disc'] / 100);
$date = substr((string) $order['date'], 8, 2) . '/' . substr((string) $order['date'], 5, 2) . '/' . substr((string) $order['date'], 0, 4);
$draft = $order['stage'] !== 'confirmado';
?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Recibo <?= e($order['number']) ?> · Sistema Kino V1</title>
    <style>
        body { margin: 0; padding: 1.2rem; font: 14px/1.45 'Segoe UI', system-ui, sans-serif; color: #171d27; background: #fff; }
        main { max-width: 720px; margin: 0 auto; }
        header { display: flex; justify-content: space-between; gap: 1rem; border-bottom: 3px solid #b91f31; padding-bottom: .7rem; }
        h1 { margin: 0; font-size: 1.15rem; } p { margin: .2rem 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 1rem; }
        th, td { text-align: left; padding: .4rem .3rem; border-bottom: 1px solid #dde2e8; vertical-align: top; }
        .n { text-align: right; white-space: nowrap; }
        .totals { margin: .8rem 0 0 auto; width: min(320px, 100%); }
        .totals p { display: flex; justify-content: space-between; gap: 1rem; }
        .totals .big { font-size: 1.15rem; font-weight: 700; }
        .mark { color: #b91f31; font-weight: 700; text-transform: uppercase; }
        small { color: #5d6b7e; }
        button { min-height: 44px; padding: 0 1.2rem; border: 0; border-radius: 8px; background: #b91f31; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
        @media print { button { display: none; } body { padding: 0; } }
    </style>
</head>
<body>
<main>
    <p><button type="button" onclick="window.print()">Imprimir o guardar en PDF</button></p>
    <header>
        <div><h1>KINO COMPANY S.A.S</h1><p>Recibo de pedido</p></div>
        <div class="n"><h1><?= e($order['number']) ?></h1><p><?= e($date) ?></p><?php if ($draft): ?><p class="mark"><?= e($order['state']) ?></p><?php endif; ?></div>
    </header>
    <p><b><?= e($order['client']) ?></b></p>
    <p><?= e(implode(' · ', array_filter([$customer['doc_id'] ?? '', $order['phone'], $customer['city'] ?? '', $customer['address'] ?? '']))) ?></p>
    <p><small>Vendedor: <?= e($order['seller']) ?></small></p>
    <table>
        <thead><tr><th>Código</th><th>Producto</th><th class="n">Cant.</th><th class="n">Precio</th><th class="n">Valor</th></tr></thead>
        <tbody>
        <?php foreach ($order['lines'] as $l): ?>
            <tr><td><?= e($l['sku']) ?></td><td><?= e($l['name']) ?></td><td class="n"><?= $l['qty'] ?></td><td class="n"><?= $money($l['price']) ?></td><td class="n"><?= $money($l['qty'] * $l['price']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="totals">
        <p><span>Subtotal</span><span><?= $money($sub) ?></span></p>
        <?php if ($discount): ?><p><span>Descuento <?= e((string) $order['disc']) ?> %</span><span>−<?= $money($discount) ?></span></p><?php endif; ?>
        <?php if ($order['delivery']): ?><p><span>Envío</span><span><?= $money($order['delivery']) ?></span></p><?php endif; ?>
        <p class="big"><span>Total</span><span><?= $money($order['total']) ?></span></p>
        <?php if ($order['deposit']): ?><p><span>Anticipo</span><span><?= $money($order['deposit']) ?></span></p>
        <p class="big"><span><?= $order['balance'] < 0 ? 'Saldo a favor' : 'Saldo' ?></span><span><?= $money(abs($order['balance'])) ?></span></p><?php endif; ?>
    </div>
    <?php if ($order['note'] !== ''): ?><p><?= nl2br(e($order['note'])) ?></p><?php endif; ?>
    <p><small>Este recibo no es una factura.</small></p>
</main>
</body>
</html>
