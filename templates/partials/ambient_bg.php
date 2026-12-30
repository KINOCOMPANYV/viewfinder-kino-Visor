<?php
/**
 * Fondo animado de la bienvenida (engranajes y chispas), versión suave para el catálogo público.
 * Solo decorativo: detrás de todo, no recibe clics, se oculta en modo claro y con «reducir movimiento».
 * Estilos: bloque «Fondo animado del catálogo» al final de assets/css/style.css.
 */
if (!function_exists('ambientGear')) {
    /** Contorno de un engranaje centrado en 0,0 (mismo dibujo que welcome.php). */
    function ambientGear(int $teeth, float $rOut, float $rIn): string
    {
        $pts = [];
        $step = 2 * M_PI / $teeth;
        for ($i = 0; $i < $teeth; $i++) {
            $a = $i * $step;
            foreach ([[0, $rIn], [0.18, $rOut], [0.5, $rOut], [0.68, $rIn]] as [$f, $r]) {
                $pts[] = round($r * cos($a + $f * $step), 1) . ' ' . round($r * sin($a + $f * $step), 1);
            }
        }
        return 'M' . implode('L', $pts) . 'Z';
    }
}
mt_srand(11); // siempre igual (páginas en caché)
?>
<div class="k-amb" aria-hidden="true">
  <div class="k-amb-gear k-amb-g1"><svg viewBox="-100 -100 200 200" focusable="false"><path d="<?= ambientGear(28, 96, 86) ?>" fill="none" stroke="rgba(255,255,255,.10)" stroke-width=".6"/><circle r="70" fill="none" stroke="rgba(255,255,255,.06)" stroke-width=".5"/><circle r="16" fill="none" stroke="rgba(227,6,19,.30)" stroke-width=".7"/><?php for ($i = 0; $i < 6; $i++): ?><line x1="0" y1="-16" x2="0" y2="-70" stroke="rgba(255,255,255,.05)" stroke-width="3" transform="rotate(<?= $i * 60 ?>)"/><?php endfor; ?></svg></div>
  <div class="k-amb-gear k-amb-g2 rev"><svg viewBox="-100 -100 200 200" focusable="false"><path d="<?= ambientGear(14, 96, 78) ?>" fill="rgba(227,6,19,.05)" stroke="rgba(227,6,19,.38)" stroke-width="1"/><circle r="22" fill="none" stroke="rgba(227,6,19,.3)" stroke-width="1"/></svg></div>
  <div class="k-amb-gear k-amb-g3 rev"><svg viewBox="-100 -100 200 200" focusable="false"><path d="<?= ambientGear(24, 96, 85) ?>" fill="none" stroke="rgba(255,255,255,.09)" stroke-width=".6"/><circle r="64" fill="none" stroke="rgba(255,255,255,.05)" stroke-width=".5" stroke-dasharray="2 3"/><circle r="12" fill="none" stroke="rgba(255,255,255,.12)" stroke-width=".6"/></svg></div>
  <div class="k-amb-gear k-amb-g4"><svg viewBox="-100 -100 200 200" focusable="false"><path d="<?= ambientGear(12, 96, 76) ?>" fill="none" stroke="rgba(227,6,19,.34)" stroke-width="1.4"/><circle r="20" fill="none" stroke="rgba(255,255,255,.14)" stroke-width="1"/></svg></div>
  <div class="k-amb-sparks">
    <?php for ($i = 0; $i < 22; $i++): $dx = mt_rand(-70, 70); ?>
    <i style="--x:<?= mt_rand(3, 97) ?>%;--y:<?= mt_rand(30, 98) ?>%;--h:<?= mt_rand(6, 15) ?>px;--o:<?= mt_rand(35, 70) / 100 ?>;--t:<?= mt_rand(50, 95) / 10 ?>s;--dl:-<?= mt_rand(0, 90) / 10 ?>s;--dx:<?= $dx ?>px;--r:<?= round(rad2deg(atan($dx / 180)), 1) ?>deg"></i>
    <?php endfor; ?>
  </div>
</div>
