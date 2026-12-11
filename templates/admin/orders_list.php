<?php include __DIR__ . '/partials/v2_start.php'; ?>
<?php if (!empty($flash)): ?><p class="v2-card" role="status" style="padding:.8rem 1rem;color:var(--color-<?= $flash[0] === 'ok' ? 'success' : 'danger' ?>)"><?= e($flash[1]) ?></p><?php endif; ?>
<?php if (!$tableOk): ?><p class="v2-card" style="padding:1rem">Falta aplicar la migración 041 (se aplica sola al desplegar).</p><?php endif; ?>
<div class="v2-card">
    <form class="v2-bar" method="get" action="/pedidos">
        <div class="v2-search"><input name="q" value="<?= e($q) ?>" placeholder="Número, cliente o teléfono"><?php if ($stage !== ''): ?><input type="hidden" name="etapa" value="<?= e($stage) ?>"><?php endif; ?></div>
        <?php if ($mineN > 0 || $mine): ?><a class="v2-chip v2-mine<?= $mine ? ' on' : '' ?>" href="/pedidos<?= $mine ? '' : '?mio=1' ?>">⚡ Me toca a mí <b><?= (int) $mineN ?></b></a><?php endif; ?>
        <a class="v2-chip<?= $stage === '' && !$mine ? ' on' : '' ?>" href="/pedidos<?= $q !== '' ? '?q=' . urlencode($q) : '' ?>">Todos <b><?= array_sum($counts) ?></b></a>
        <?php foreach (Orders::STAGES as $k => $lbl): ?>
            <a class="v2-chip<?= $stage === $k ? ' on' : '' ?>" href="/pedidos?etapa=<?= $k ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>"><?= e($lbl) ?><?php if (!empty($counts[$k])): ?> <b><?= (int) $counts[$k] ?></b><?php endif; ?></a>
        <?php endforeach; ?>
        <span class="v2-spacer"></span>
        <a class="v2-btn" href="/vender">+ Nuevo pedido</a>
        <a class="v2-act" href="/pedidos-alistar">Checklist de bodega</a>
    </form>
    <form class="v2-bar" method="get" action="/pedidos" style="gap:.5rem;flex-wrap:wrap">
        <?php foreach (['q' => $q, 'etapa' => $stage, 'mio' => $mine ? '1' : ''] as $hk => $hv): if ($hv !== ''): ?><input type="hidden" name="<?= $hk ?>" value="<?= e($hv) ?>"><?php endif; endforeach; ?>
        <?php $selSt = 'padding:.45rem .6rem;border-radius:8px;border:1px solid var(--color-border-hover);background:var(--color-bg);color:inherit'; ?>
        <select name="periodo" style="<?= $selSt ?>" aria-label="Período"><option value="">Cualquier fecha</option><?php foreach (['hoy' => 'Hoy', 'ayer' => 'Ayer', 'semana' => 'Esta semana', 'semana_pasada' => 'Semana pasada', '30' => 'Últimos 30 días', 'mes' => 'Este mes', 'mes_pasado' => 'Mes pasado', 'anio' => 'Este año'] as $k => $l): ?><option value="<?= $k ?>"<?= $per === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
        <select name="pago" style="<?= $selSt ?>" aria-label="Forma de pago"><option value="">Cualquier pago</option><?php foreach (Orders::PAY as $k => $l): ?><option value="<?= $k ?>"<?= $payF === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <?php if ($sellers): ?><select name="vendedor" style="<?= $selSt ?>" aria-label="Vendedor"><option value="">Todos los vendedores</option><?php foreach ($sellers as $sid => $sn): ?><option value="<?= (int) $sid ?>"<?= $selF === (int) $sid ? ' selected' : '' ?>><?= e($sn) ?></option><?php endforeach; ?></select><?php endif; ?>
        <button class="v2-chip" type="submit">Filtrar</button>
        <?php if ($per !== '' || $payF !== '' || $selF): ?><a class="v2-chip" href="/pedidos<?= $stage !== '' ? '?etapa=' . urlencode($stage) : '' ?>">✕ Quitar filtros</a><?php endif; ?>
    </form>
    <table class="v2-table v2-list-m">
        <thead><tr><th>Número</th><th>Fotos</th><th>Cliente</th><th class="v2-hide-m">Origen</th><th>Etapa</th><th>Siguiente paso</th><th class="v2-hide-m">Ítems</th><th>Total</th><th class="v2-hide-m">Fecha</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $o): ?>
            <tr onclick="location.href='/pedidos/<?= (int) $o['id'] ?>'" style="cursor:pointer">
                <td><a href="/pedidos/<?= (int) $o['id'] ?>"><b><?= e($o['number']) ?></b></a></td>
                <td><div class="ko-thumbs"><?php foreach (($thumbs[$o['client_order_id']] ?? []) as $tu): ?><img loading="lazy" src="<?= e($tu) ?>" alt=""><?php endforeach; ?></div></td>
                <td><?= e($o['customer_name'] ?: '—') ?><br><small class="v2-code"><?= e($o['customer_phone']) ?></small></td>
                <td class="v2-hide-m"><?= e(['cliente' => 'Cliente', 'extractor' => 'Lista Bodega', 'vendedor' => 'Vendedor'][$o['origin']] ?? $o['origin']) ?></td>
                <?php [$ageTxt, $ageLvl] = Orders::age($o['stage_at'] ?? $o['created_at']); $open = !in_array($o['stage'], ['facturado', 'cancelado', 'eliminado'], true); $na = $open ? Orders::nextAction($role, $o['stage']) : null; ?>
                <td><span class="v2-stage st-<?= e($o['stage']) ?>"><?= e(Orders::label($o['stage'])) ?></span><?php if ($open && $ageTxt !== ''): ?><br><small class="v2-age lvl<?= $ageLvl ?>"><?= $ageLvl ? '⏱ ' : '' ?><?= e($ageTxt) ?></small><?php endif; ?></td>
                <td onclick="event.stopPropagation()"><?php if (!$open): ?><small class="v2-code">—</small>
                    <?php elseif ($na && isset($na['move'])): ?><form method="post" action="/pedidos/<?= (int) $o['id'] ?>"><input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="move"><input type="hidden" name="to" value="<?= e($na['move']) ?>"><input type="hidden" name="back" value="lista"><button class="v2-btn" type="submit"><?= e($na['label']) ?></button></form>
                    <?php elseif ($na): ?><a class="v2-btn" href="/pedidos/<?= (int) $o['id'] ?><?= $na['go'] ?>"><?= e($na['label']) ?></a>
                    <?php else: ?><small class="v2-code">Espera a: <?= e(Orders::TURN[$o['stage']] ?? '') ?></small><?php endif; ?></td>
                <td class="v2-hide-m"><?= (int) $o['items_count'] ?></td>
                <td><?= (float) $o['total'] > 0 ? e(priceText(Orders::finalTotal($o))) : '—' ?></td>
                <td class="v2-hide-m"><?= e(substr($o['created_at'], 0, 16)) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="9" style="text-align:center;padding:2rem;color:var(--color-text-muted)">No hay pedidos<?= $stage !== '' || $q !== '' || $mine || $per !== '' || $payF !== '' || $selF ? ' con ese filtro. <a href="/pedidos">Limpiar filtros</a>' : ' todavía' ?></td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<?php include __DIR__ . '/partials/v2_end.php'; ?>
