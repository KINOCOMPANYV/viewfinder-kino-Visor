<?php
/** v2 · Configuraciones: punto de entrada a las herramientas de v1 (Dashboard, Drive, Hoja master, precios…). */
include __DIR__ . '/partials/config_tools.php';
$v2 = ['nav' => 'gestion', 'sub' => 'todas', 'title' => 'Configuraciones', 'subtitle' => 'Herramientas del sistema anterior'];
include __DIR__ . '/partials/v2_start.php';
$groups = [];
foreach ($configTools as [$href, $label, $desc, $group]) {
    $groups[$group][] = [$href, $label, $desc];
}
$groups['Herramientas de pedido (v1)'] = $configLinks;
// Lo de uso diario va abierto; lo del sistema anterior queda plegado
$v1Groups = ['Panel y listas', 'Herramientas de pedido (v1)'];
?>
<?php foreach ($groups as $group => $items): if (in_array($group, $v1Groups, true)) continue; ?>
    <h2 class="v2-cfg-h"><?= e($group) ?></h2>
    <div class="v2-cfg-grid">
        <?php foreach ($items as [$href, $label, $desc]): ?>
            <a class="v2-card v2-cfg" href="<?= e($href) ?>"><b><?= e($label) ?></b><span><?= e($desc) ?></span></a>
        <?php endforeach; ?>
    </div>
<?php endforeach; ?>
<details class="v2-cfg-v1">
    <summary class="v2-cfg-h" style="cursor:pointer">Herramientas del sistema anterior (v1)</summary>
    <?php foreach ($v1Groups as $group): ?>
    <h3 class="v2-code" style="margin:.8rem 0 .4rem"><?= e($group) ?></h3>
    <div class="v2-cfg-grid">
        <?php foreach ($groups[$group] ?? [] as [$href, $label, $desc]): ?>
            <a class="v2-card v2-cfg" href="<?= e($href) ?>"><b><?= e($label) ?></b><span><?= e($desc) ?></span></a>
        <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
</details>
<?php include __DIR__ . '/partials/v2_end.php'; ?>
