<?php
/**
 * Página de bienvenida (ruta "/"): logo, título y dos accesos (Catálogo → /catalogo, Sistema KINO → /entrar).
 * Todo va en este archivo (CSS y JS en línea, fondo en SVG) para cargar en una sola petición + el logo.
 * No consulta la base ni Drive. Sin JavaScript se ve completa y los dos accesos funcionan.
 * La sesión la reconoce /entrar (si ya hay sesión, lleva a su inicio); los permisos no cambian.
 */
header('Cache-Control: private, max-age=300');

/** Contorno de un engranaje (dientes trapezoidales) centrado en 0,0, como "d" de un <path>. */
function welcomeGear(int $teeth, float $rOut, float $rIn): string
{
    $pts = [];
    $step = 2 * M_PI / $teeth;
    foreach (range(0, $teeth - 1) as $i) {
        $a = $i * $step;
        foreach ([[0, $rIn], [0.18, $rOut], [0.5, $rOut], [0.68, $rIn]] as [$f, $r]) {
            $pts[] = round($r * cos($a + $f * $step), 1) . ' ' . round($r * sin($a + $f * $step), 1);
        }
    }
    return 'M' . implode('L', $pts) . 'Z';
}

$logo = '/assets/img/marcas/kino-company-oscuro.webp';
$ver = @filemtime(BASE_DIR . $logo) ?: 1;
mt_srand(7); // partículas siempre iguales (la página se puede guardar en caché)
?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#050505">
<meta name="color-scheme" content="dark">
<meta name="robots" content="noindex, nofollow">
<meta name="description" content="Sistema KINO de KINO COMPANY: catálogo de productos y acceso del equipo.">
<title>Bienvenido · Sistema KINO</title>
<?= shareMetaTags(['title' => 'Sistema KINO · KINO COMPANY', 'description' => 'Catálogo de productos y acceso del equipo de Kino Company.', 'url' => publicBaseUrl() . '/']) ?>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='6' fill='%23E30613'/><text x='50%25' y='55%25' dominant-baseline='middle' text-anchor='middle' font-size='15' fill='white' font-weight='bold'>SK</text></svg>">
<link rel="preload" as="image" href="<?= $logo ?>?v=<?= $ver ?>" fetchpriority="high">
<style>
:root{--bg:#050505;--bg2:#111;--red:#E30613;--red-l:#ff2b3a;--white:#fff;--silver:#B5B5B5;--px:0;--py:0;--mx:50vw;--my:40vh;
  --font:"Segoe UI Variable Display","Segoe UI",-apple-system,BlinkMacSystemFont,"SF Pro Display","Helvetica Neue",Roboto,Arial,sans-serif;
  --ease:cubic-bezier(.22,1,.36,1)}
*,*::before,*::after{box-sizing:border-box}
html{background:var(--bg);-webkit-text-size-adjust:100%}
body{margin:0;min-height:100vh;min-height:100svh;background:radial-gradient(120% 90% at 50% 0%,#141010 0%,var(--bg) 55%) var(--bg);
  color:var(--white);font-family:var(--font);overflow-x:hidden;-webkit-font-smoothing:antialiased;-webkit-tap-highlight-color:transparent;
  display:flex;flex-direction:column;
  padding:max(1rem,env(safe-area-inset-top)) max(1rem,env(safe-area-inset-right)) max(.75rem,env(safe-area-inset-bottom)) max(1rem,env(safe-area-inset-left))}
a{color:inherit}

/* ===== Fondo (decorativo, detrás de todo) ===== */
.bg{position:fixed;inset:0;z-index:0;overflow:hidden;pointer-events:none;contain:strict}
.layer{position:absolute;inset:0;transform:translate3d(calc(var(--px) * var(--d,0) * 1px),calc(var(--py) * var(--d,0) * 1px),0);transition:transform .6s var(--ease);will-change:transform}
.glow{position:absolute;border-radius:50%;filter:blur(60px);opacity:0;animation:fadeIn 1.6s .2s var(--ease) forwards,breathe 9s 1.8s ease-in-out infinite}
.glow.g1{width:70vmax;height:70vmax;left:50%;top:38%;margin:-35vmax 0 0 -35vmax;background:radial-gradient(closest-side,rgba(227,6,19,.30),rgba(227,6,19,.08) 55%,transparent)}
.glow.g2{width:55vmax;height:40vmax;right:-20vmax;bottom:-18vmax;background:radial-gradient(closest-side,rgba(227,6,19,.18),transparent);animation-delay:.4s,2.4s}
.glow.g3{width:40vmax;height:40vmax;left:-18vmax;top:-14vmax;background:radial-gradient(closest-side,rgba(255,255,255,.05),transparent)}
.spot{position:absolute;left:0;top:0;width:44vmax;height:44vmax;margin:-22vmax 0 0 -22vmax;border-radius:50%;
  background:radial-gradient(closest-side,rgba(227,6,19,.16),rgba(227,6,19,.05) 50%,transparent);
  transform:translate3d(var(--mx),var(--my),0);opacity:0;transition:opacity .8s}
.has-pointer .spot{opacity:1}
.beam{position:absolute;left:50%;top:-30vh;width:28vmax;height:120vh;margin-left:-14vmax;transform:rotate(18deg);
  background:linear-gradient(180deg,rgba(227,6,19,.10),transparent 70%);filter:blur(30px);opacity:.0;animation:fadeIn 2s .4s forwards}
/* Esfera de reloj y engranajes */
.dial,.hand,.gear{position:absolute;display:block}
.dial,.hand{width:min(118vmin,1120px);height:min(118vmin,1120px);left:50%;top:44%;margin:calc(min(118vmin,1120px) / -2) 0 0 calc(min(118vmin,1120px) / -2)}
.dial{opacity:0;animation:fadeIn 1.4s 0s var(--ease) forwards}
.hand{animation:spin 60s linear infinite}
.gear{opacity:0;animation:fadeIn 1.8s .1s var(--ease) forwards}
.gear svg{display:block;width:100%;height:100%;animation:spin var(--t,120s) linear infinite}
.gear.rev svg{animation-direction:reverse}
.gA{width:min(62vmin,620px);height:min(62vmin,620px);right:calc(min(62vmin,620px) / -2.6);top:calc(min(62vmin,620px) / -3.2)}
.gB{width:min(30vmin,300px);height:min(30vmin,300px);right:calc(min(62vmin,620px) / 2.9);top:calc(min(62vmin,620px) / 2.6)}
.gC{width:min(52vmin,520px);height:min(52vmin,520px);left:calc(min(52vmin,520px) / -2.4);bottom:calc(min(52vmin,520px) / -2.8)}
.gD{width:min(20vmin,200px);height:min(20vmin,200px);left:calc(min(52vmin,520px) / 2.2);bottom:calc(min(52vmin,520px) / 2.6)}
.dots i{position:absolute;width:var(--s);height:var(--s);border-radius:50%;background:var(--c);left:var(--x);top:var(--y);opacity:0;
  box-shadow:0 0 calc(var(--s) * 3) var(--c);animation:float var(--t) var(--dl) ease-in-out infinite}
/* Chispas tenues que suben detrás de los textos */
.sparks i{position:absolute;left:var(--x);top:var(--y);width:2px;height:var(--h);border-radius:2px;opacity:0;
  background:linear-gradient(180deg,#ffd9c2,rgba(255,60,50,.75) 45%,transparent);box-shadow:0 0 7px 1px rgba(227,6,19,.55);
  animation:spark var(--t) var(--dl) linear infinite}
.vignette{position:absolute;inset:0;background:radial-gradient(120% 100% at 50% 45%,transparent 50%,rgba(0,0,0,.75) 100%)}

/* ===== Contenido ===== */
.wl{position:relative;z-index:1;flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;
  width:100%;max-width:1080px;margin:0 auto;gap:clamp(.9rem,2.4vh,1.6rem);transition:opacity .25s ease,transform .3s var(--ease),filter .3s}
.leaving .wl{opacity:0;transform:scale(.985);filter:blur(4px)}
.brand{position:relative;width:min(74vw,400px);aspect-ratio:900/346;opacity:0;animation:logoIn 1s .3s var(--ease) forwards}
.brand-in{position:absolute;inset:0;animation:bob 7s 1.4s ease-in-out infinite}
.brand img{display:block;width:100%;height:100%;transition:filter .5s,transform .6s var(--ease)}
.brand::before{content:"";position:absolute;inset:-35% -10%;z-index:-1;border-radius:50%;
  background:radial-gradient(closest-side,rgba(227,6,19,.22),transparent 70%);filter:blur(18px);opacity:.8;transition:opacity .5s}
.sheen{position:absolute;inset:0;pointer-events:none;
  -webkit-mask:url("<?= $logo ?>?v=<?= $ver ?>") center/contain no-repeat;mask:url("<?= $logo ?>?v=<?= $ver ?>") center/contain no-repeat;
  background:linear-gradient(105deg,transparent 35%,rgba(255,255,255,.95) 48%,rgba(255,220,220,.7) 52%,transparent 65%) no-repeat;
  background-size:250% 100%;background-position:150% 0;animation:sheen 1.5s .55s var(--ease) forwards,sheenLoop 9s 6s ease-in-out infinite}
.brand:hover img{filter:drop-shadow(0 0 18px rgba(227,6,19,.45));transform:scale(1.015)}
.brand:hover::before{opacity:1}
h1{margin:0;font-weight:300;font-size:clamp(1.65rem,4.6vw,3.25rem);line-height:1.08;letter-spacing:-.01em;opacity:0;animation:up .9s .7s var(--ease) forwards}
h1 b{display:inline-block;font-weight:650;background:linear-gradient(100deg,#fff 0%,#d9d9d9 40%,#fff 55%,#9e9e9e 100%);-webkit-background-clip:text;background-clip:text;color:transparent}
h1 b em{font-style:normal;background:linear-gradient(100deg,#ff4a55,var(--red) 60%,#b0000c);-webkit-background-clip:text;background-clip:text}
.sub{margin:0;max-width:38rem;color:var(--silver);font-size:clamp(.94rem,1.6vw,1.12rem);line-height:1.55;opacity:0;animation:up .9s .9s var(--ease) forwards}
.rule{width:72px;height:1px;margin:.1rem auto 0;background:linear-gradient(90deg,transparent,var(--red),transparent);opacity:0;animation:fadeIn 1s .8s forwards}

/* Tarjetas */
.cards{display:grid;grid-template-columns:1fr;gap:.85rem;width:100%;max-width:440px;margin-top:.3rem;perspective:1000px}
.card{--rx:0deg;--ry:0deg;--cx:50%;--cy:0%;--lift:0px;position:relative;display:grid;grid-template-columns:auto 1fr auto;grid-template-areas:"ico head go" "ico desc desc";
  column-gap:1rem;row-gap:.2rem;align-items:center;text-align:left;text-decoration:none;padding:1.05rem 1.1rem;border-radius:20px;isolation:isolate;
  background:linear-gradient(160deg,rgba(255,255,255,.075),rgba(255,255,255,.02) 45%,rgba(17,17,17,.55));
  -webkit-backdrop-filter:blur(14px) saturate(140%);backdrop-filter:blur(14px) saturate(140%);
  box-shadow:inset 0 1px 0 rgba(255,255,255,.08),0 18px 40px -18px rgba(0,0,0,.9);
  transform:rotateX(var(--rx)) rotateY(var(--ry)) translateY(var(--lift));transform-style:preserve-3d;
  transition:transform .45s var(--ease),box-shadow .45s var(--ease),background .45s;
  animation:cardIn .8s var(--dl,1.1s) var(--ease) backwards;outline:none;touch-action:manipulation}
.card:nth-child(2){--dl:1.2s}
/* Borde iluminado: anillo de 1px que se enciende donde está el cursor */
.card::before{content:"";position:absolute;inset:0;border-radius:inherit;padding:1px;z-index:-1;
  background:radial-gradient(240px circle at var(--cx) var(--cy),rgba(255,80,90,.95),rgba(227,6,19,.35) 40%,rgba(255,255,255,.10) 70%),linear-gradient(rgba(255,255,255,.12),rgba(255,255,255,.04));
  -webkit-mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);-webkit-mask-composite:xor;mask:linear-gradient(#000 0 0) content-box exclude,linear-gradient(#000 0 0);
  opacity:.55;transition:opacity .45s}
/* Reflejo de luz dentro de la tarjeta */
.card::after{content:"";position:absolute;inset:0;border-radius:inherit;z-index:-1;pointer-events:none;
  background:radial-gradient(320px circle at var(--cx) var(--cy),rgba(227,6,19,.16),transparent 60%);opacity:0;transition:opacity .45s}
.ico{grid-area:ico;width:54px;height:54px;border-radius:16px;display:grid;place-items:center;color:#fff;
  background:radial-gradient(circle at 30% 25%,rgba(255,90,100,.55),rgba(227,6,19,.85) 45%,#7a0008);
  box-shadow:0 8px 22px -6px rgba(227,6,19,.65),inset 0 1px 0 rgba(255,255,255,.35);transform:translateZ(30px)}
.ico svg{width:26px;height:26px;fill:none;stroke:currentColor;stroke-width:1.7;stroke-linecap:round;stroke-linejoin:round;overflow:visible}
.ico .lid,.ico .shackle,.ico .bagh{transition:transform .45s var(--ease);transform-box:fill-box}
.head{grid-area:head;min-width:0}
.title{display:block;font-size:1.14rem;font-weight:600;letter-spacing:.01em}
.kicker{display:block;margin-top:.12rem;font-size:.82rem;color:var(--silver);letter-spacing:.02em}
.desc{grid-area:desc;margin:.45rem 0 0;font-size:.86rem;line-height:1.5;color:#cfcfcf}
.go{grid-area:go;display:inline-flex;align-items:center;gap:.35rem;font-size:.82rem;font-weight:600;color:#fff;white-space:nowrap;
  padding:.5rem .75rem;border-radius:999px;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.10);transition:background .35s,border-color .35s}
.go i{font-style:normal;display:inline-block;transition:transform .4s var(--ease)}
.go .lbl{display:none}
.card:active{--lift:1px;transition-duration:.12s}
.card:active::after,.card.tap::after{opacity:1}
.card:active::before,.card.tap::before{opacity:1}
.card:focus-visible{box-shadow:0 0 0 2px #050505,0 0 0 4px #fff}

/* Firma */
.sign{position:relative;z-index:1;margin:clamp(.8rem,2vh,1.4rem) auto 0;font-size:.74rem;letter-spacing:.18em;text-transform:uppercase;color:#8a8a8a;opacity:0;animation:fadeIn 1s 1.3s forwards;text-align:center}
.sign b{font-weight:600;color:#c9c9c9;transition:color .4s,text-shadow .4s;background:linear-gradient(90deg,#c9c9c9 0%,#fff 50%,#c9c9c9 100%) 0 0/200% 100%;-webkit-background-clip:text;background-clip:text;color:transparent;animation:shine 6s 2s linear infinite}
.sign b:hover{text-shadow:0 0 14px rgba(227,6,19,.8),0 0 2px rgba(255,255,255,.6);color:#fff;-webkit-text-fill-color:#fff}

/* ===== Computador / tableta horizontal ===== */
@media (min-width:760px){
  .cards{grid-template-columns:1fr 1fr;max-width:860px;gap:1.25rem;margin-top:.6rem}
  .card{grid-template-columns:1fr;grid-template-areas:"ico" "head" "desc" "go";justify-items:start;padding:1.6rem 1.6rem 1.4rem;border-radius:24px;row-gap:.35rem;min-height:250px}
  .ico{width:60px;height:60px;margin-bottom:.6rem}
  .title{font-size:1.4rem}
  .kicker{font-size:.9rem}
  .desc{font-size:.92rem;margin-top:.35rem}
  .go{margin-top:.8rem;align-self:end}
  .go .lbl{display:inline}
}
/* Con mouse: la descripción aparece al pasar el cursor (el espacio ya está reservado: nada salta) */
@media (hover:hover) and (pointer:fine) and (min-width:760px){
  .desc{opacity:0;transform:translateY(6px);transition:opacity .45s var(--ease),transform .45s var(--ease)}
  .card:hover,.card:focus-visible{--lift:-8px;box-shadow:inset 0 1px 0 rgba(255,255,255,.12),0 30px 60px -20px rgba(0,0,0,.95),0 0 50px -12px rgba(227,6,19,.45);
    background:linear-gradient(160deg,rgba(255,255,255,.10),rgba(255,255,255,.03) 45%,rgba(17,17,17,.6))}
  .card:hover::before,.card:focus-visible::before{opacity:1}
  .card:hover::after,.card:focus-visible::after{opacity:1}
  .card:hover .desc,.card:focus-visible .desc{opacity:1;transform:none}
  .card:hover .go,.card:focus-visible .go{background:var(--red);border-color:var(--red-l)}
  .card:hover .go i,.card:focus-visible .go i{transform:translateX(5px)}
  .card:hover .lid{transform:translateY(-1.5px) rotate(-6deg)}
  .card:hover .bagh{transform:translateY(-2px)}
  .card:hover .shackle,.card:focus-visible .shackle{transform:translateY(-3px)}
  .cards:hover .card:not(:hover){opacity:.82}
}
@media (min-width:1600px){.brand{width:460px}.cards{max-width:940px}}
@media (min-width:2400px){html{font-size:22px}.brand{width:620px}.cards{max-width:1240px}.card{min-height:320px}}
/* Celular acostado: texto a la izquierda, accesos a la derecha */
@media (orientation:landscape) and (max-height:560px){
  .wl{display:grid;grid-template-columns:1fr 1fr;grid-template-areas:"brand cards" "h1 cards" "sub cards";column-gap:2rem;row-gap:.5rem;text-align:left;align-content:center;justify-items:start;max-width:980px}
  .brand{grid-area:brand;width:min(36vw,260px)}
  h1{grid-area:h1;font-size:clamp(1.3rem,3.6vw,1.9rem)}
  .sub{grid-area:sub;font-size:.86rem}
  .rule{display:none}
  .cards{grid-area:cards;grid-template-columns:1fr;max-width:none;margin:0;gap:.7rem}
  .card{grid-template-columns:auto 1fr auto;grid-template-areas:"ico head go" "ico desc desc";min-height:0;padding:.85rem 1rem;justify-items:stretch}
  .ico{width:46px;height:46px;margin:0}
  .title{font-size:1.02rem}.desc{font-size:.8rem;margin-top:.2rem;opacity:1;transform:none}.go{margin:0}.go .lbl{display:none}
  .sign{margin-top:.4rem}
}
/* Celulares pequeños (320 × 568, 568 × 320): la descripción usa todo el ancho de la tarjeta */
@media (max-width:360px),(max-height:620px) and (orientation:portrait),(max-height:360px){
  .wl{gap:.45rem}.sub{font-size:.8rem;line-height:1.35}.rule{display:none}
  .card{grid-template-areas:"ico head go" "desc desc desc";padding:.6rem .75rem;column-gap:.6rem;border-radius:16px}
  .ico{width:36px;height:36px;border-radius:11px}.ico svg{width:20px;height:20px}
  .title{font-size:.98rem}.kicker{display:none}.desc{font-size:.74rem;line-height:1.35;margin-top:.2rem}
  .go{padding:.35rem .6rem}.cards{gap:.55rem;margin-top:0}.sign{margin-top:.4rem;font-size:.66rem}
}
@media (max-width:360px) and (orientation:portrait){.brand{width:min(56vw,200px)}h1{font-size:1.45rem}}
@media (max-height:360px) and (orientation:landscape){.wl{column-gap:1rem;grid-template-columns:.8fr 1.2fr}.brand{width:min(30vw,180px)}h1{font-size:1.15rem}.sub{font-size:.74rem}}

/* Equipos lentos o «ahorro de datos»: menos capas en movimiento */
.lite .sparks i:nth-child(even),.lite .dots,.lite .gB,.lite .gD,.lite .beam,.lite .spot{display:none}
.lite .glow{filter:none;animation:fadeIn 1s forwards}
.lite .card{-webkit-backdrop-filter:none;backdrop-filter:none;background:rgba(22,22,22,.92)}
/* Pestaña oculta: todo en pausa */
.paused *,.paused *::before,.paused *::after{animation-play-state:paused!important}

@keyframes fadeIn{to{opacity:1}}
@keyframes breathe{0%,100%{transform:scale(1);opacity:1}50%{transform:scale(1.06);opacity:.78}}
@keyframes spin{to{transform:rotate(360deg)}}
@keyframes float{0%{opacity:0;transform:translate3d(0,0,0)}20%{opacity:var(--o)}80%{opacity:var(--o)}100%{opacity:0;transform:translate3d(var(--dx),-14vh,0)}}
@keyframes logoIn{from{opacity:0;transform:translateY(14px) scale(.96);filter:blur(8px)}to{opacity:1;transform:none;filter:none}}
@keyframes bob{0%,100%{transform:translateY(0)}50%{transform:translateY(-5px)}}
@keyframes sheen{to{background-position:-60% 0}}
@keyframes sheenLoop{0%,88%{background-position:150% 0}100%{background-position:-60% 0}}
@keyframes up{from{opacity:0;transform:translateY(14px)}to{opacity:1;transform:none}}
@keyframes spark{0%{opacity:0;transform:translate3d(0,0,0) rotate(var(--r))}15%{opacity:var(--o)}45%{opacity:calc(var(--o) * .35)}60%{opacity:var(--o)}100%{opacity:0;transform:translate3d(var(--dx),-180px,0) rotate(var(--r))}}
@keyframes cardIn{from{opacity:0;transform:translateY(22px) rotateX(8deg)}}
@keyframes shine{to{background-position:-200% 0}}

/* Movimiento reducido: todo visible y quieto */
@media (prefers-reduced-motion:reduce){
  *,*::before,*::after{animation:none!important;transition:none!important}
  .glow,.dial,.gear,.brand,h1,.sub,.rule,.card,.sign,.beam{opacity:1!important}
  .dots,.sparks,.spot{display:none}
  .sheen{display:none}
  .desc{opacity:1!important;transform:none!important}
}
</style>
<noscript><style>.desc{opacity:1!important;transform:none!important}</style></noscript>
</head>
<body>
<div class="bg" aria-hidden="true">
  <div class="layer" style="--d:-10"><div class="glow g3"></div><div class="beam"></div></div>
  <div class="layer" style="--d:-16"><div class="glow g1"></div><div class="glow g2"></div></div>
  <div class="spot"></div>
  <div class="layer" style="--d:-8">
    <svg class="dial" viewBox="-100 -100 200 200" fill="none" focusable="false">
      <circle r="97" stroke="rgba(255,255,255,.07)" stroke-width=".3"/>
      <circle r="90" stroke="rgba(255,255,255,.05)" stroke-width=".25" stroke-dasharray=".4 1.6"/>
      <circle r="62" stroke="rgba(227,6,19,.10)" stroke-width=".25"/>
      <?php for ($i = 0; $i < 60; $i++): $a = $i * 6; $long = $i % 5 === 0; ?>
      <line x1="0" y1="<?= $long ? -95 : -94.5 ?>" x2="0" y2="<?= $long ? -88 : -92.5 ?>" stroke="<?= $i === 0 ? 'rgba(227,6,19,.45)' : ($long ? 'rgba(255,255,255,.16)' : 'rgba(255,255,255,.07)') ?>" stroke-width="<?= $long ? '.7' : '.3' ?>" transform="rotate(<?= $a ?>)"/>
      <?php endfor; ?>
    </svg>
    <svg class="hand" viewBox="-100 -100 200 200" focusable="false">
      <line x1="0" y1="-60" x2="0" y2="-88" stroke="rgba(227,6,19,.38)" stroke-width=".5" stroke-linecap="round"/>
    </svg>
  </div>
  <div class="layer" style="--d:-26">
    <div class="gear gA"><svg viewBox="-100 -100 200 200" style="--t:140s" focusable="false"><path d="<?= welcomeGear(28, 96, 86) ?>" fill="none" stroke="rgba(255,255,255,.09)" stroke-width=".6"/><circle r="70" fill="none" stroke="rgba(255,255,255,.06)" stroke-width=".5"/><circle r="16" fill="none" stroke="rgba(227,6,19,.25)" stroke-width=".7"/><?php for ($i = 0; $i < 6; $i++): ?><line x1="0" y1="-16" x2="0" y2="-70" stroke="rgba(255,255,255,.05)" stroke-width="3" transform="rotate(<?= $i * 60 ?>)"/><?php endfor; ?></svg></div>
    <div class="gear gB rev"><svg viewBox="-100 -100 200 200" style="--t:60s" focusable="false"><path d="<?= welcomeGear(14, 96, 78) ?>" fill="rgba(227,6,19,.05)" stroke="rgba(227,6,19,.35)" stroke-width="1"/><circle r="22" fill="none" stroke="rgba(227,6,19,.3)" stroke-width="1"/></svg></div>
  </div>
  <div class="layer" style="--d:20">
    <div class="gear gC rev"><svg viewBox="-100 -100 200 200" style="--t:160s" focusable="false"><path d="<?= welcomeGear(24, 96, 85) ?>" fill="none" stroke="rgba(255,255,255,.08)" stroke-width=".6"/><circle r="64" fill="none" stroke="rgba(255,255,255,.05)" stroke-width=".5" stroke-dasharray="2 3"/><circle r="12" fill="none" stroke="rgba(255,255,255,.12)" stroke-width=".6"/><?php for ($i = 0; $i < 5; $i++): ?><line x1="0" y1="-12" x2="0" y2="-64" stroke="rgba(255,255,255,.045)" stroke-width="4" transform="rotate(<?= $i * 72 ?>)"/><?php endfor; ?></svg></div>
    <div class="gear gD"><svg viewBox="-100 -100 200 200" style="--t:50s" focusable="false"><path d="<?= welcomeGear(12, 96, 76) ?>" fill="none" stroke="rgba(227,6,19,.32)" stroke-width="1.4"/><circle r="20" fill="none" stroke="rgba(255,255,255,.14)" stroke-width="1"/></svg></div>
  </div>
  <div class="layer dots" style="--d:34">
    <?php for ($i = 0; $i < 18; $i++): $red = $i % 3 === 0; ?>
    <i style="--x:<?= mt_rand(2, 98) ?>%;--y:<?= mt_rand(20, 100) ?>%;--s:<?= mt_rand(10, 26) / 10 ?>px;--c:<?= $red ? 'rgba(255,40,55,.9)' : 'rgba(255,255,255,.85)' ?>;--o:<?= mt_rand(25, 70) / 100 ?>;--t:<?= mt_rand(9, 18) ?>s;--dl:<?= mt_rand(0, 80) / 10 ?>s;--dx:<?= mt_rand(-40, 40) ?>px"></i>
    <?php endfor; ?>
  </div>
  <div class="layer sparks" style="--d:14">
    <?php for ($i = 0; $i < 34; $i++): $dx = mt_rand(-70, 70); ?>
    <i style="--x:<?= mt_rand(6, 94) ?>%;--y:<?= mt_rand(22, 92) ?>%;--h:<?= mt_rand(6, 16) ?>px;--o:<?= mt_rand(45, 85) / 100 ?>;--t:<?= mt_rand(35, 75) / 10 ?>s;--dl:-<?= mt_rand(0, 70) / 10 ?>s;--dx:<?= $dx ?>px;--r:<?= round(rad2deg(atan($dx / 180)), 1) ?>deg"></i>
    <?php endfor; ?>
  </div>
  <div class="vignette"></div>
</div>

<main class="wl" id="wl">
  <div class="brand">
    <div class="brand-in">
      <img src="<?= $logo ?>?v=<?= $ver ?>" alt="KINO COMPANY" width="900" height="346" fetchpriority="high" decoding="async">
      <span class="sheen" aria-hidden="true"></span>
    </div>
  </div>
  <h1>Bienvenido al <b>Sistema <em>KINO</em></b></h1>
  <div class="rule" aria-hidden="true"></div>
  <p class="sub">Creamos este espacio para ti, para que puedas explorar nuestros productos y gestionar nuestros servicios de forma fácil, rápida y segura.</p>

  <nav class="cards" aria-label="Accesos">
    <a class="card" href="/catalogo">
      <span class="ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path class="bagh" d="M8.5 8V6.5a3.5 3.5 0 0 1 7 0V8"/><path d="M5 8h14l-1.1 11.2a2 2 0 0 1-2 1.8H8.1a2 2 0 0 1-2-1.8z"/><path class="lid" d="M9.5 12.5a2.5 2.5 0 0 0 5 0" opacity=".9"/></svg></span>
      <span class="head"><span class="title">Nuestro Catálogo</span><span class="kicker">Explora nuestros productos</span></span>
      <span class="desc">Descubre todos los productos que tenemos para ti, explora nuestras colecciones y conoce las últimas novedades de nuestra compañía.</span>
      <span class="go"><span class="lbl">Explorar catálogo</span><i aria-hidden="true">→</i></span>
    </a>
    <a class="card" href="/entrar">
      <span class="ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path class="shackle" d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/><rect x="5" y="10.5" width="14" height="10" rx="2.4"/><path d="M12 14.4v2.4"/></svg></span>
      <span class="head"><span class="title">Sistema KINO</span><span class="kicker">Acceso administrativo</span></span>
      <span class="desc">Espacio exclusivo para el equipo de Kino Company. Accede a las herramientas de gestión y administración de nuestra compañía.</span>
      <span class="go"><span class="lbl">Ingresar al sistema</span><i aria-hidden="true">→</i></span>
    </a>
  </nav>
</main>
<footer class="sign">Desarrollado por <b>Kino Genius</b></footer>

<script>
// Marcador guardado de la sección de carpetas, cuando el catálogo estaba en "/"
if (location.hash === '#carpetas') location.replace('/catalogo#carpetas');
(function () {
  var d = document.documentElement, b = document.body;
  var reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
  var c = navigator.connection || {};
  if ((navigator.hardwareConcurrency || 8) <= 4 || (navigator.deviceMemory || 8) <= 2 || c.saveData) b.classList.add('lite');
  document.addEventListener('visibilitychange', function () { b.classList.toggle('paused', document.hidden); });

  // Al salir: fundido corto y luego navega (solo clic normal; Ctrl/Cmd/medio abren aparte como siempre)
  document.querySelectorAll('.card').forEach(function (a) {
    a.addEventListener('click', function (e) {
      if (reduce || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
      e.preventDefault();
      b.classList.add('leaving');
      setTimeout(function () { location.href = a.href; }, 220);
    });
    a.addEventListener('touchstart', function () { a.classList.add('tap'); }, { passive: true });
    a.addEventListener('touchend', function () { setTimeout(function () { a.classList.remove('tap'); }, 250); }, { passive: true });
  });
  // Volver con «Atrás»: la página sale de la caché con el fundido puesto
  addEventListener('pageshow', function (e) { if (e.persisted) b.classList.remove('leaving'); });

  if (reduce || !matchMedia('(hover: hover) and (pointer: fine)').matches || b.classList.contains('lite')) return;
  // Luz que sigue al cursor + profundidad del fondo + inclinación 3D de las tarjetas (un solo cuadro por movimiento)
  var x = 0, y = 0, raf = 0, card = null, cx = 0, cy = 0;
  function paint() {
    raf = 0;
    var w = innerWidth, h = innerHeight;
    d.style.setProperty('--mx', x + 'px');
    d.style.setProperty('--my', y + 'px');
    d.style.setProperty('--px', ((x / w) * 2 - 1).toFixed(3));
    d.style.setProperty('--py', ((y / h) * 2 - 1).toFixed(3));
    if (card) {
      var r = card.getBoundingClientRect(), fx = (cx - r.left) / r.width, fy = (cy - r.top) / r.height;
      card.style.setProperty('--cx', (fx * 100).toFixed(1) + '%');
      card.style.setProperty('--cy', (fy * 100).toFixed(1) + '%');
      card.style.setProperty('--ry', ((fx - .5) * 10).toFixed(2) + 'deg');
      card.style.setProperty('--rx', ((.5 - fy) * 8).toFixed(2) + 'deg');
    }
  }
  addEventListener('pointermove', function (e) {
    if (e.pointerType !== 'mouse') return;
    x = e.clientX; y = e.clientY; cx = x; cy = y;
    if (!b.classList.contains('has-pointer')) b.classList.add('has-pointer');
    if (!raf) raf = requestAnimationFrame(paint);
  }, { passive: true });
  document.querySelectorAll('.card').forEach(function (a) {
    a.addEventListener('pointerenter', function () { card = a; });
    a.addEventListener('pointerleave', function () {
      if (card === a) card = null;
      a.style.setProperty('--rx', '0deg'); a.style.setProperty('--ry', '0deg');
    });
  });
})();
</script>
</body>
</html>
