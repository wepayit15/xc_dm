<?php
/**
 * XC_DM v095 — the Nebula sign-in design's scenery (Views/{admin,reseller}/login.php):
 * nebula glow, a particle network (canvas, assets/xcvm/login-nebula.js), the
 * perspective grid and horizon, the HUD rings behind the panel and the side
 * read-outs. Decoration only (aria-hidden); the form is unchanged.
 */
?>
<div class="nb-bg" aria-hidden="true">
    <span class="nb-orb o1"></span><span class="nb-orb o2"></span><span class="nb-orb o3"></span>
    <span class="nb-stars"></span>
    <canvas class="nb-net" id="nbNet"></canvas>
    <span class="nb-grid"></span>
    <span class="nb-horizon"></span>
    <span class="nb-scan"></span>
    <span class="nb-vignette"></span>
</div>
<div class="nb-hud" aria-hidden="true">
    <div class="nb-hud-block tl">
        <div class="nb-hud-row"><i class="nb-dot ok"></i>SYS ONLINE</div>
        <div class="nb-hud-row"><i class="nb-dot ok"></i>CORE LINK <b>ENCRYPTED</b></div>
        <div class="nb-hud-row dim">NODE <b id="nbNode">MAIN-01</b></div>
        <div class="nb-bars"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>
    </div>
    <div class="nb-hud-block tr">
        <div class="nb-hud-clock" id="nbClock">00:00:00</div>
        <div class="nb-hud-row dim" id="nbDate">----.--.--</div>
        <div class="nb-hud-row"><i class="nb-dot warn"></i>AUTH REQUIRED</div>
    </div>
    <div class="nb-hud-block bl"><div class="nb-code" id="nbCode"></div></div>
    <div class="nb-hud-block br">
        <div class="nb-hud-row dim">SIGNAL</div>
        <div class="nb-wave"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>
    </div>
</div>
