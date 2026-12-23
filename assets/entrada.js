'use strict';
/* Grafo de transações em fundo. De tempos a tempos, um rasto âmbar segue os fundos de endereço em endereço até ao destino. */
(() => {
  const tela = document.querySelector('canvas'), c = tela.getContext('2d'), quieto = matchMedia('(prefers-reduced-motion: reduce)');
  const hex = '0123456789abcdef', alea = Math.random, falso = () => '0x' + Array.from({ length: 4 }, () => hex[alea() * 16 | 0]).join('') + '…' + Array.from({ length: 4 }, () => hex[alea() * 16 | 0]).join('');
  let L, A, cols, fios, grelha, rasto, rato = { x: -999, y: -999 }, ant = 0;

  function montar() {
    const d = Math.min(2, devicePixelRatio || 1); L = innerWidth; A = innerHeight; tela.width = L * d; tela.height = A * d; c.setTransform(d, 0, 0, d, 0, 0);
    const n = Math.max(4, Math.round(L / 190)), m = Math.max(5, Math.round(A / 118)); cols = [];
    for (let i = 0; i <= n; i++) cols.push(Array.from({ length: m }, (_, j) => ({ i, j, x: (i + (alea() - .5) * .5) * L / n, y: (j + .5 + (i % 2 ? .25 : -.25) + (alea() - .5) * .5) * A / m, r: 2.5 + alea() * alea() * 5, luz: 0, sai: [] })));
    grelha = cols.flat(); fios = [];
    for (let i = 0; i < n; i++) for (const a of cols[i]) {
      const perto = [...cols[i + 1]].sort((p, q) => Math.abs(p.y - a.y) - Math.abs(q.y - a.y)), k = 1 + (alea() * 2.4 | 0);
      for (const b of perto.slice(0, k)) { const f = { a, b, v: .05 + alea() * .12, t: alea(), g: .6 + alea() * 1.1, luz: 0 }; fios.push(f); a.sai.push(f); }
    }
    novoRasto();
  }
  function novoRasto() {
    // tenta vários caminhos e fica com o que mais se afasta do centro, onde está o texto
    let melhor, nota = -Infinity;
    for (let t = 0; t < 40; t++) {
      let no = cols[0][alea() * cols[0].length | 0]; const cam = []; let s = 0;
      while (no.sai.length) { const f = no.sai[alea() * no.sai.length | 0]; cam.push(f); no = f.b; s += Math.abs(no.y / A - .5) + Math.abs(no.y - f.a.y) / A * .5; if ((no.y < 130 && no.x < 380) || no.y < 24 || no.y > A - 24) s -= 3; }
      if (s > nota) { nota = s; melhor = cam; }
    }
    rasto = { cam: melhor, p: 0, espera: 0, nomes: melhor.map(falso) };
  }
  const pt = (f, t) => { const u = 1 - t, mx = (f.a.x + f.b.x) / 2; return [u * u * u * f.a.x + 3 * u * u * t * mx + 3 * u * t * t * mx + t * t * t * f.b.x, u * u * u * f.a.y + 3 * u * u * t * f.a.y + 3 * u * t * t * f.b.y + t * t * t * f.b.y]; };
  function fio(f, ate = 1) {
    c.beginPath(); c.moveTo(f.a.x, f.a.y);
    if (ate >= 1) { const mx = (f.a.x + f.b.x) / 2; c.bezierCurveTo(mx, f.a.y, mx, f.b.y, f.b.x, f.b.y); } else for (let t = .04; t < ate; t += .04) c.lineTo(...pt(f, t));
    if (ate < 1) c.lineTo(...pt(f, ate)); c.stroke();
  }
  function disco(x, y, r) { c.beginPath(); c.arc(x, y, r, 0, 7); c.fill(); }

  function pintar(dt) {
    c.fillStyle = '#05201b'; c.fillRect(0, 0, L, A);
    for (const f of fios) {
      const d = Math.min(Math.hypot(f.a.x - rato.x, f.a.y - rato.y), Math.hypot(f.b.x - rato.x, f.b.y - rato.y)); f.luz += ((d < 170 ? 1 : 0) - f.luz) * Math.min(1, dt * 6);
      c.lineWidth = f.g; c.strokeStyle = `rgba(92,196,172,${.17 + f.luz * .5})`; fio(f);
      f.t = (f.t + f.v * dt) % 1; c.fillStyle = `rgba(150,226,206,${.55 * Math.sin(f.t * Math.PI) + f.luz * .3})`; disco(...pt(f, f.t), 1.7);
    }
    for (const n of grelha) { const d = Math.hypot(n.x - rato.x, n.y - rato.y); n.luz += ((d < 170 ? 1 - d / 220 : 0) - n.luz) * Math.min(1, dt * 6); c.fillStyle = `rgb(${32 + n.luz * 92 | 0},${104 + n.luz * 112 | 0},${90 + n.luz * 96 | 0})`; disco(n.x, n.y, n.r + n.luz * 2.5); }

    const r = rasto, tot = r.cam.length, fim = r.p >= tot, op = fim ? Math.max(0, Math.min(1, (4.2 - r.espera) / .9)) : 1;
    c.globalAlpha = op; c.strokeStyle = '#ffb733'; c.lineCap = 'round';
    r.cam.forEach((f, i) => {
      const q = Math.min(1, r.p - i); if (q <= 0) return;
      c.lineWidth = 9; c.globalAlpha = op * .13; fio(f, q); c.lineWidth = 2.6; c.globalAlpha = op; fio(f, q);
    });
    c.font = '12.5px ui-monospace,"Cascadia Mono",Menlo,Consolas,monospace';
    r.cam.forEach((f, i) => {
      if (r.p < i) return; const v = Math.min(1, (r.p - i) * 3); c.globalAlpha = op * v; c.fillStyle = '#ffb733'; disco(f.a.x, f.a.y, 5.5);
      if (f.a.x > 20 && f.a.x < L - 130) { c.fillStyle = 'rgba(255,214,140,.85)'; c.fillText(r.nomes[i], f.a.x + 11, f.a.y - 11); }
    });
    c.globalAlpha = op;
    if (!fim) { const f = r.cam[r.p | 0], [x, y] = pt(f, r.p % 1); c.fillStyle = 'rgba(255,183,51,.25)'; disco(x, y, 12); c.fillStyle = '#fff3d6'; disco(x, y, 4.5); r.p += dt * .85; }
    else { const b = r.cam[tot - 1].b, x = Math.min(b.x, L - 26), k = Math.min(1, r.espera * 2.5); c.fillStyle = '#05201b'; disco(x, b.y, 13 * k); c.lineWidth = 6; c.beginPath(); c.arc(x, b.y, 13 * k, 0, 7); c.stroke(); r.espera += dt; if (r.espera > 4.2 && !quieto.matches) novoRasto(); }
    c.globalAlpha = 1;
  }
  function ciclo(t) { const dt = Math.min(.05, (t - ant) / 1000 || 0); ant = t; pintar(dt); if (!quieto.matches) requestAnimationFrame(ciclo); }
  function parado() { rasto.p = rasto.cam.length; rasto.espera = 1; pintar(0); }
  montar(); quieto.matches ? parado() : requestAnimationFrame(ciclo);
  let espera; addEventListener('resize', () => { clearTimeout(espera); espera = setTimeout(() => { montar(); if (quieto.matches) parado(); }, 150); });
  addEventListener('pointermove', e => { rato = { x: e.clientX, y: e.clientY }; }); document.addEventListener('pointerleave', () => { rato = { x: -999, y: -999 }; });
})();
