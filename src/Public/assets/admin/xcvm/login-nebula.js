/* XC_DM v095 — Nebula sign-in design: the particle network, the clock and the
   scrolling code of the side read-outs. Decoration only; stops for "reduce motion". */
(function () {
	"use strict";
	var reduce = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;

	function pad(n) { return (n < 10 ? "0" : "") + n; }
	var clock = document.getElementById("nbClock"), date = document.getElementById("nbDate");
	function tick() {
		var d = new Date();
		if (clock) { clock.textContent = pad(d.getHours()) + ":" + pad(d.getMinutes()) + ":" + pad(d.getSeconds()); }
		if (date) { date.textContent = d.getFullYear() + "." + pad(d.getMonth() + 1) + "." + pad(d.getDate()); }
	}
	tick();
	setInterval(tick, 1000);

	var code = document.getElementById("nbCode");
	if (code) {
		var hex = "0123456789ABCDEF", lines = [];
		var line = function () {
			var s = "0x";
			for (var i = 0; i < 4; i++) { s += hex[Math.floor(Math.random() * 16)]; }
			s += "  ";
			for (var j = 0; j < 8; j++) { s += hex[Math.floor(Math.random() * 16)]; }
			return s + "  " + ["OK", "SYNC", "ACK", "TLS", "RX", "TX"][Math.floor(Math.random() * 6)];
		};
		for (var k = 0; k < 6; k++) { lines.push(line()); }
		code.textContent = lines.join("\n");
		if (!reduce) {
			setInterval(function () { lines.shift(); lines.push(line()); code.textContent = lines.join("\n"); }, 900);
		}
	}

	var canvas = document.getElementById("nbNet");
	if (!canvas || !canvas.getContext) { return; }
	var ctx = canvas.getContext("2d"), dpr = Math.min(window.devicePixelRatio || 1, 2), w = 0, h = 0, pts = [];
	function size() {
		w = canvas.clientWidth; h = canvas.clientHeight;
		canvas.width = w * dpr; canvas.height = h * dpr;
		ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
		var n = Math.max(28, Math.min(90, Math.round(w * h / 16000)));
		pts = [];
		for (var i = 0; i < n; i++) {
			pts.push({ x: Math.random() * w, y: Math.random() * h, vx: (Math.random() - 0.5) * 0.25, vy: (Math.random() - 0.5) * 0.25, o: Math.random() < 0.18 });
		}
	}
	function draw() {
		ctx.clearRect(0, 0, w, h);
		for (var i = 0; i < pts.length; i++) {
			var p = pts[i];
			if (!reduce) {
				p.x += p.vx; p.y += p.vy;
				if (p.x < 0 || p.x > w) { p.vx *= -1; }
				if (p.y < 0 || p.y > h) { p.vy *= -1; }
			}
			for (var j = i + 1; j < pts.length; j++) {
				var q = pts[j], dx = p.x - q.x, dy = p.y - q.y, d2 = dx * dx + dy * dy;
				if (d2 < 140 * 140) {
					var a = 1 - Math.sqrt(d2) / 140;
					ctx.strokeStyle = "rgba(70,160,255," + (a * 0.35).toFixed(3) + ")";
					ctx.lineWidth = 1;
					ctx.beginPath(); ctx.moveTo(p.x, p.y); ctx.lineTo(q.x, q.y); ctx.stroke();
				}
			}
			ctx.fillStyle = p.o ? "rgba(255,150,60,0.9)" : "rgba(120,200,255,0.85)";
			ctx.beginPath(); ctx.arc(p.x, p.y, p.o ? 1.8 : 1.4, 0, Math.PI * 2); ctx.fill();
		}
		if (!reduce) { window.requestAnimationFrame(draw); }
	}
	size();
	window.addEventListener("resize", size);
	draw();
})();
