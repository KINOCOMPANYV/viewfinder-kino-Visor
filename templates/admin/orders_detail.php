<?php include __DIR__ . '/partials/v2_start.php'; ?>
<?php if (!$order): ?>
    <p class="v2-card" style="padding:1rem">Ese pedido no existe o no es de tus clientes. <a href="/pedidos">Volver</a></p>
<?php else: $next = Orders::nextStages($order['stage']); $csrf = csrfToken(); ?>
    <?php if ($flash): ?><p class="v2-card" style="padding:.8rem 1rem;color:var(--color-<?= $flash[0] === 'ok' ? 'success' : 'danger' ?>)"><?= e($flash[1]) ?></p><?php endif; ?>
    <?php $pct = (float) $order['discount_pct']; $total = (float) $order['total']; $fee = (float) ($order['delivery_fee'] ?? 0); $cash = (float) ($order['cash_received'] ?? 0); $canEdit = Orders::canEdit($role, $order);
        $final = $total * (1 - $pct / 100) + $fee; $pubUrl = !empty($order['progress_token']) ? ((rtrim((string) (env('APP_URL') ?: ''), '/') ?: ('https://' . ($_SERVER['HTTP_HOST'] ?? ''))) . '/pedido/' . $order['progress_token']) : '';
        $cpDigits = preg_replace('/\D+/', '', (string) $order['customer_phone']); if (strlen($cpDigits) === 10) $cpDigits = '57' . $cpDigits; ?>
    <script>window.ORD_FEE = <?= (int) $fee ?>;</script>
    <div class="ko-bar">
        <div class="ko-bar-info">
            <span class="ko-lbl">Estado:</span> <span class="v2-stage st-<?= e($order['stage']) ?>"><?= e(Orders::label($order['stage'])) ?></span>
            <?php if ($pubUrl !== ''): ?>
            <div class="ko-prog v2-noprint"><b>Página de progreso del pedido</b>
                <span class="ko-url"><?= e(preg_replace('#^https?://#', '', $pubUrl)) ?></span>
                <button type="button" class="ko-link" data-copy="<?= e($pubUrl) ?>" onclick="navigator.clipboard.writeText(this.dataset.copy).then(()=>{this.textContent='✓ Enlace copiado'})">Copiar enlace</button></div>
            <?php endif; ?>
        </div>
        <?php $first = null; if ($next) foreach ($next as $to) { if ($to !== 'cancelado' && $to !== 'listo_facturar' && Orders::canMove($role, $to)) { $first = $to; break; } } ?>
        <?php if ($first): ?><form method="post" class="ko-bar-go v2-noprint"><input type="hidden" name="csrf_token" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="move"><input type="hidden" name="note" value="">
            <button class="ko-primary" name="to" value="<?= e($first) ?>"><?= $first === 'por_alistar' ? '✓ Confirmar pedido' : 'Pasar a «' . e(Orders::label($first)) . '»' ?></button></form><?php endif; ?>
        <div class="ko-meta"><span>🗓 <?= e(substr($order['created_at'], 0, 16)) ?></span><span>Origen: <?= e($order['origin']) ?></span></div>
    </div>
    <div class="ko-grid">
    <div class="ko-col">
        <section class="ko-card"><header><h3>Cliente</h3></header>
            <?php if ($order['customer_name'] || $order['customer_phone']): ?>
            <div class="ko-client"><b><?= e($order['customer_name'] ?: 'Sin nombre') ?></b>
                <?php if ($order['customer_phone'] !== ''): ?><a href="https://wa.me/<?= e($cpDigits) ?>" target="_blank" rel="noopener">💬 <?= e($order['customer_phone']) ?></a><?php endif; ?></div>
            <?php else: ?><p class="ko-empty">Sin cliente</p><?php endif; ?>
            <?php if ($order['client_order_id'] && $cpDigits !== '') { $tk = getDB()->prepare('SELECT edit_token FROM client_orders WHERE id = ?'); $tk->execute([$order['client_order_id']]); $tk = (string) $tk->fetchColumn(); if ($tk !== ''): ?>
                <a class="v2-act v2-noprint" target="_blank" rel="noopener" href="https://wa.me/<?= e($cpDigits) ?>?text=<?= rawurlencode('Hola ' . $order['customer_name'] . ', recibimos tu pedido ' . $order['number'] . ' en Kino Company. Aquí están tus productos con fotos: ' . publicBaseUrl() . '/pedido/' . $tk) ?>">📲 Enviar resumen con fotos por WhatsApp</a>
            <?php endif; } ?>
        </section>
        <section class="ko-card"><header><h3>Observación</h3><?php if ($canEdit): ?><a class="ko-link v2-noprint" href="/pedidos/<?= (int) $order['id'] ?>/editar">Editar</a><?php endif; ?></header>
            <?php if ($order['note'] !== ''): ?><div class="ko-note <?= empty($order['note_on_receipt']) ? 'v2-noreceipt' : '' ?>">⚠ <?= e($order['note']) ?><?php if (!empty($order['note_on_receipt'])): ?> <small>(sale en el recibo)</small><?php endif; ?></div>
            <?php else: ?><p class="ko-empty">Sin observación</p><?php endif; ?>
        </section>
    <?php if (!empty($whData)): $closed = in_array($order['stage'], ['cancelado', 'eliminado'], true); ?>
    <div class="ko-card" id="alistar" data-wh='<?= e(json_encode($whData, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS)) ?>' data-csrf="<?= e($csrf) ?>" data-readonly="<?= ($whData['status'] === 'listo' || $closed || !Orders::can($role, 'alistar') || !in_array($order['stage'], ['por_alistar', 'en_alistamiento'], true)) ? '1' : '0' ?>">
        <b>📦 Alistamiento</b> <small class="v2-code">obligatorio antes de facturar</small>
        <div id="alMsg" class="v2-code" style="margin:.4rem 0"></div><div id="alList"></div>
        <div id="alFoot" style="display:flex;gap:.6rem;flex-wrap:wrap;align-items:center;margin-top:.8rem"></div>
    </div>
    <script src="/assets/js/v2_alistar.js?v=<?= @filemtime(BASE_DIR . '/assets/js/v2_alistar.js') ?>" defer></script>
    <?php elseif (in_array($order['stage'], ['recibido'], true)): ?>
    <p class="v2-card" style="padding:.8rem 1rem">Al pasar a «Por preparar» se arma aquí la lista para la bodega.</p>
    <?php endif; ?>
    <?php if ($items): ?>
    <section class="ko-card ko-items"><header><h3><?= count($items) ?> ítems</h3><?php if (!empty($canEdit)): ?><a class="ko-link v2-noprint" href="/pedidos/<?= (int) $order['id'] ?>/editar">Editar</a><?php endif; ?></header><table class="v2-table"><thead><tr><th>Producto</th><th>Cant.</th><th>Precio c/u</th></tr></thead><tbody>
        <?php $lc = null; foreach ($items as $it): $ic = trim((string) ($it['category'] ?? '')); if ($ic !== $lc): $lc = $ic; ?><tr class="v2-cathead"><td colspan="3"><?= e($ic !== '' ? $ic : 'Sin categoría') ?></td></tr><?php endif; ?><tr>
            <td><div class="v2-prod"><?php if (!empty($it['cover_image_url'])): $cv = parseStoredCover($it["cover_image_url"], 200); ?><img class="v2-thumb" loading="lazy" src="<?= e($cv["url"]) ?>" alt=""><?php endif; ?>
                <div><div class="v2-name"><?= e($it['name']) ?></div><a class="v2-code" href="/producto/<?= e(rawurlencode($it['sku'])) ?>"><?= e($it['sku']) ?></a></div></div></td>
            <td><?= (int) $it['qty'] ?></td><td><?= e(priceText($it['unit_price'])) ?></td></tr><?php endforeach; ?>
    </tbody></table></section>
    <?php endif; ?>
    </div>
    <div class="ko-col">
        <section class="ko-card"><header><h3>Resumen del pedido</h3><?php if ($canEdit): ?><a class="ko-link v2-noprint" href="/pedidos/<?= (int) $order['id'] ?>/editar">Editar</a><?php endif; ?></header>
            <div class="ko-row"><span>Subtotal de productos</span><span><?= $total > 0 ? e(priceText($total)) : '—' ?></span></div>
            <?php if ($pct > 0): ?><div class="ko-row"><span>Descuento (<?= e(rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.')) ?>%)</span><span>− <?= e(priceText($total * $pct / 100)) ?></span></div><?php endif; ?>
            <?php if ($fee > 0): ?><div class="ko-row"><span>🚚 Entrega</span><span><?= e(priceText($fee)) ?></span></div><?php endif; ?>
            <div class="ko-row ko-total"><span>Total</span><b id="ordTotal"><?= $total > 0 ? e(priceText($final)) : '—' ?></b></div>
            <?php if ($cash > 0): ?><div class="ko-row"><span>💵 Valor recibido</span><span><?= e(priceText($cash)) ?></span></div><?php $chg = $cash - Orders::finalTotal($order); if ($chg > 0): ?><div class="ko-row"><span>Devuelta</span><span><?= e(priceText($chg)) ?></span></div><?php endif; endif; ?>
        </section>
        <section class="ko-card"><header><h3>Métodos de pago</h3><?php if ($canEdit): ?><a class="ko-link v2-noprint" href="/pedidos/<?= (int) $order['id'] ?>/editar">Editar</a><?php endif; ?></header>
            <?php if (($order['pay_method'] ?? '') !== ''): ?><span class="ko-chip">💳 <?= e(Orders::payLabel($order['pay_method'])) ?>: <b><?= $total > 0 ? e(priceText($final)) : '—' ?></b></span><?php else: ?><p class="ko-empty">Sin forma de pago</p><?php endif; ?>
        </section>
        <section class="ko-card"><header><h3>Recibo</h3></header>
            <div class="ko-recibo v2-noprint"><button type="button" class="v2-act" onclick="window.print()" title="Imprime o guarda en PDF desde el navegador">🖨 Imprimir / PDF</button>
                <?php if ($pubUrl !== ''): ?><a class="v2-act" target="_blank" rel="noopener" href="<?= e($pubUrl) ?>">👁 Ver como lo ve el cliente</a><?php endif; ?></div>
        </section>
        <section class="ko-card v2-noprint"><header><h3>Más acciones</h3></header>
        <style>@media print{.v2-noreceipt{display:none!important}.v2-side,.v2-top,.v2-more,.v2-noprint,#alistar,details.v2-card,details.ko-hist,form{display:none!important}.ko-grid{display:block!important}.ko-bar{box-shadow:none!important;border:0!important}.v2-main{margin:0!important;padding:0!important}.v2-card{box-shadow:none!important;border:0!important}body{background:#fff!important;color:#000!important}}</style>
        <?php // Compartir (listo para facturar / facturado): pasa cliente y líneas (cantidad alistada, precio del pedido) a Remisión y a Enviar fotos con lista
        $shareLines = [];
        if (in_array($order['stage'], ['listo_facturar', 'facturado'], true)) {
            if (!empty($whData['lines'])) {
                foreach ($whData['lines'] as $l) { if ((int) ($l['qty'] ?? 0) > 0 && (string) ($l['code'] ?? '') !== '') $shareLines[] = ['code' => (string) $l['code'], 'qty' => (int) $l['qty'], 'desc' => (string) ($l['name'] ?? ''), 'priceText' => isset($l['price']) && $l['price'] !== null ? (string) $l['price'] : ''];
                }
            } else {
                foreach ($items as $it) { if ((int) $it['qty'] > 0) $shareLines[] = ['code' => (string) $it['sku'], 'qty' => (int) $it['qty'], 'desc' => (string) $it['name'], 'priceText' => (string) (float) $it['unit_price']]; }
            }
        }
        ?>
        <p style="margin:.9rem 0 0"><?php if ($shareLines): ?><button type="button" class="v2-act v2-noprint" id="btnManif" title="Trae de KINO TRACE el PDF único de manifiestos con los códigos de este pedido resaltados">📑 Manifiestos unificados y resaltados</button><?php endif; ?></p>
        <details class="v2-more" open><summary class="v2-act" style="cursor:pointer">Compartir, descuento, devolver, eliminar…</summary>
        <?php if ($shareLines): $sharePayload = ['order' => ['number' => $order['number'], 'client' => (string) $order['customer_name'], 'date' => date('d/m/Y'), 'phone' => (string) $order['customer_phone']], 'docType' => 'remision', 'discountPct' => $pct, 'discountCols' => $pct > 0, 'items' => $shareLines, 'warnings' => []]; ?>
        <div class="v2-noprint" style="margin-top:.6rem;display:flex;gap:.5rem;flex-wrap:wrap;align-items:center" id="shareBox" data-doc='<?= e(json_encode($sharePayload, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS)) ?>'>
            <b>Compartir:</b>
            <button type="button" class="v2-act" data-share="pdf" title="Abre la Remisión/Cotización con este cliente y estos productos">📄 Cotización / Remisión PDF</button>
            <button type="button" class="v2-act" data-share="fotos" title="Abre Enviar fotos con lista con los códigos del pedido (ahí también está el catálogo PDF)">📤 Fotos para compartir</button>
        </div>
        <script>(function(){var b=document.getElementById('shareBox');if(!b)return;var d=JSON.parse(b.dataset.doc);b.addEventListener('click',function(ev){var t=ev.target.closest('[data-share]');if(!t)return;try{if(t.dataset.share==='manifiestos'){sessionStorage.setItem('kinoManifiestosCodes',d.items.map(function(i){return i.code;}).join('\n'));sessionStorage.setItem('kinoManifiestosFrom',d.order.number||'');location.href='/manifiestos';}else if(t.dataset.share==='pdf'){sessionStorage.setItem('kinoPedido',JSON.stringify(d));location.href='/lista-pedido';}else{sessionStorage.setItem('kinoCsText',d.items.map(function(i){return i.code;}).join('\n'));location.href='/enviar-catalogo';}}catch(e){alert('No se pudo pasar el pedido en este dispositivo.');}});})();</script>
        <?php endif; ?>
        <?php if ($shareLines): ?><script>(function(){var b=document.getElementById('btnManif');if(!b)return;var d=JSON.parse(document.getElementById('shareBox').dataset.doc);b.addEventListener('click',function(){try{sessionStorage.setItem('kinoManifiestosCodes',d.items.map(function(i){return i.code;}).join('\n'));sessionStorage.setItem('kinoManifiestosFrom',d.order.number||'');sessionStorage.setItem('kinoManifiestosMode','unificado');location.href='/manifiestos';}catch(e){alert('No se pudo pasar el pedido en este dispositivo.');}});})();</script><?php endif; ?>
        <?php $maxDisc = Orders::maxDiscount($role); if ($next && $maxDisc !== 0.0): ?>
        <form method="post" style="display:flex;gap:.5rem;margin-top:.6rem;align-items:center">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="discount">
            <label>Descuento %</label><input name="pct" value="<?= e((string) $pct) ?>" size="4" inputmode="decimal" style="padding:.45rem;border-radius:8px;border:1px solid var(--color-border-hover);background:var(--color-bg);color:inherit">
            <button class="v2-chip" type="submit">Aplicar</button><small class="v2-code"><?= $maxDisc === null ? 'Sin límite (Administración)' : 'Tu perfil: hasta ' . (int) $maxDisc . '%' ?></small>
        </form>
        <?php endif; ?>
        <?php $back = Orders::canDelete($role) ? Orders::backStages($order['stage']) : []; if ($back && $order['warehouse_order_id']): ?>
        <details style="margin-top:.9rem"><summary class="v2-act" style="cursor:pointer">↩ Devolver a una etapa anterior</summary>
            <form method="post" style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.6rem;align-items:center" onsubmit="return confirm('¿Devolver este pedido? Queda en el historial.')">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="revert">
                <select name="to" style="padding:.55rem .7rem;border-radius:8px;border:1px solid var(--color-border-hover);background:var(--color-bg);color:inherit"><?php foreach ($back as $b): ?><option value="<?= e($b) ?>"><?= e(Orders::label($b)) ?></option><?php endforeach; ?></select>
                <input name="note" required placeholder="Motivo (obligatorio)" style="flex:1 1 240px;padding:.55rem .7rem;border-radius:8px;border:1px solid var(--color-border-hover);background:var(--color-bg);color:inherit">
                <button class="v2-btn" type="submit">Devolver</button>
            </form>
            <small class="v2-code">Si estaba facturado se quita la marca. Al volver a alistamiento se reabre el checklist; los productos alistados se cambian con la clave de desbloqueo. Después avanza normal.</small>
        </details>
        <?php endif; ?>
        <?php if ($next && in_array('cancelado', $next, true) && Orders::canMove($role, 'cancelado')): ?>
        <details style="margin-top:.9rem"><summary class="v2-act" style="cursor:pointer">✕ Cancelar pedido</summary>
            <form method="post" style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.6rem;align-items:center">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="move"><input type="hidden" name="to" value="cancelado">
                <input name="note" required placeholder="Motivo (obligatorio)" style="flex:1 1 200px;padding:.55rem .7rem;border-radius:8px;border:1px solid var(--color-border-hover);background:var(--color-bg);color:inherit">
                <button class="v2-btn" type="submit" style="background:var(--color-danger);color:#fff">Cancelar pedido</button>
            </form></details>
        <?php endif; ?>
        <?php if ($order['stage'] === 'eliminado'): ?>
        <p style="margin:.8rem 0 0;color:var(--color-text-muted)">🗑 Pedido eliminado. Solo se conserva para consulta: el motivo y quién lo eliminó están en el historial.</p>
        <?php elseif (Orders::canDelete($role)): ?>
        <details style="margin-top:.9rem"><summary class="v2-act" style="cursor:pointer">🗑 Eliminar pedido</summary>
            <form method="post" style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.6rem;align-items:center" onsubmit="return confirm('¿Eliminar este pedido? Queda en el historial como Eliminado.')">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="delete">
                <input name="note" required placeholder="Motivo (obligatorio)" style="flex:1 1 240px;padding:.55rem .7rem;border-radius:8px;border:1px solid var(--color-border-hover);background:var(--color-bg);color:inherit">
                <input name="password" type="password" required autocomplete="off" placeholder="Clave de borrado" style="padding:.55rem .7rem;border-radius:8px;border:1px solid var(--color-border-hover);background:var(--color-bg);color:inherit">
                <button class="v2-btn" type="submit" style="background:var(--color-danger);color:#fff">Eliminar</button>
            </form>
            <small class="v2-code">Funciona aunque esté facturado. No se borra: queda en «Eliminado» con el historial.</small>
        </details>
        <?php endif; ?>
        </details>
        </section>
    <details class="ko-card ko-hist"><summary style="cursor:pointer"><b>Historial</b></summary>
        <ul class="v2-hist"><?php foreach ($history as $h): ?>
            <li><span class="v2-code"><?= e(substr($h['created_at'], 0, 16)) ?></span> · <?= $h['stage_from'] !== '' && $h['stage_from'] !== $h['stage_to'] ? e(Orders::label($h['stage_from'])) . ' → ' : '' ?><b><?= e(Orders::label($h['stage_to'])) ?></b>
                <?php if ($h['user_name'] !== ''): ?> · <?= e($h['user_name']) ?><?php endif; ?><?php if ($h['note'] !== ''): ?> — <?= e($h['note']) ?><?php endif; ?></li>
        <?php endforeach; ?></ul></details>
    </div>
    </div>
<?php endif; ?>
<?php include __DIR__ . '/partials/v2_end.php'; ?>
