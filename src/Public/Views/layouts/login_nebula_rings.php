<?php /* XC_DM v095 — Nebula: the HUD rings turning behind the sign-in panel (decoration). */ ?>
<div class="nb-rings" aria-hidden="true">
    <svg viewBox="0 0 600 600">
        <defs>
            <linearGradient id="nbRingA" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#39d5ff"/><stop offset="1" stop-color="#2f8cff" stop-opacity=".2"/></linearGradient>
            <linearGradient id="nbRingB" x1="1" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffb020"/><stop offset="1" stop-color="#ff7a1a" stop-opacity=".15"/></linearGradient>
        </defs>
        <g class="r1"><circle cx="300" cy="300" r="286" fill="none" stroke="url(#nbRingA)" stroke-width="1.2" stroke-dasharray="2 10"/></g>
        <g class="r2"><circle cx="300" cy="300" r="262" fill="none" stroke="url(#nbRingA)" stroke-width="2" stroke-dasharray="120 40 30 40 200 60"/></g>
        <g class="r3"><circle cx="300" cy="300" r="240" fill="none" stroke="url(#nbRingB)" stroke-width="2.5" stroke-dasharray="60 300 20 120"/></g>
        <g class="r4"><circle cx="300" cy="300" r="222" fill="none" stroke="#39d5ff" stroke-opacity=".25" stroke-width="1" stroke-dasharray="1 6"/></g>
        <g class="r2"><path d="M300 14 l6 12 h-12 z M300 586 l6 -12 h-12 z" fill="#39d5ff" opacity=".7"/></g>
    </svg>
</div>
