'use strict';
(() => {
  const caixa = document.querySelector('[data-grafo]');
  if (!caixa) return;
  const caso = caixa.dataset.grafo, fixo = 'estatico' in caixa.dataset, painel = document.querySelector('[data-painel]');
  const filtros = document.querySelector('[data-filtros]'), resumo = document.querySelector('[data-resumo]');
  const NS = 'http://www.w3.org/2000/svg', L = 206, A = 48, DX = 346, DY = 72;
  const el = (t, a = {}, pai, txt) => { const e = document.createElementNS(NS, t); for (const k in a) e.setAttribute(k, a[k]); if (txt != null) e.textContent = txt; pai?.append(e); return e; };
  const curto = a => a.length > 22 ? a.slice(0, 9) + '…' + a.slice(-8) : a;
  const corta = (s, n) => s.length > n ? s.slice(0, n - 1) + '…' : s;
  const usd = v => v >= 1e6 ? (v / 1e6).toLocaleString('pt-PT', { maximumFractionDigits: 1 }) + ' M$' : v >= 1e4 ? (v / 1e3).toLocaleString('pt-PT', { maximumFractionDigits: 1 }) + ' k$' : v.toLocaleString('pt-PT', { maximumFractionDigits: 0 }) + ' $';
  let dados, nos = new Map(), vista = { x: 0, y: 0, z: 1 }, svg, mundo, sel = null, primeira = true;

  /* Disposição por níveis: origens à esquerda, destinos à direita. Só mexe em nós sem posição guardada. */
  function dispor() {
    const viz = new Map(dados.nos.map(n => [n.k, []]));
    for (const l of dados.lig) { viz.get(l.de).push([l.para, 1, l.usd]); viz.get(l.para).push([l.de, -1, l.usd]); }
    for (const c of dados.conj) { viz.get(c.x).push([c.y, 0, 0]); viz.get(c.y).push([c.x, 0, 0]); }
    const nivel = new Map(), grupo = new Map(); let g = 0;
    const raizes = [...dados.nos.filter(n => n.raiz), ...dados.nos];
    for (const r of raizes) {
      if (nivel.has(r.k)) continue;
      nivel.set(r.k, 0); grupo.set(r.k, g); const fila = [r.k];
      while (fila.length) {
        const k = fila.shift();
        for (const [v, d] of viz.get(k).sort((a, b) => b[2] - a[2])) if (!nivel.has(v)) { nivel.set(v, nivel.get(k) + d); grupo.set(v, g); fila.push(v); }
      }
      g++;
    }
    let base = 0;
    for (let i = 0; i < g; i++) {
      const col = new Map();
      for (const n of dados.nos) if (grupo.get(n.k) === i) { const c = nivel.get(n.k); if (!col.has(c)) col.set(c, []); col.get(c).push(n.k); }
      const ord = new Map(); for (const l of col.values()) l.forEach((k, j) => ord.set(k, j - (l.length - 1) / 2));
      const cols = [...col.keys()].sort((a, b) => a - b);
      for (let s = 0; s < 12; s++) for (const c of s % 2 ? [...cols].reverse() : cols) {
        const l = col.get(c), m = new Map(l.map(k => { const v = viz.get(k).filter(x => nivel.get(x[0]) !== c); return [k, v.length ? v.reduce((t, x) => t + ord.get(x[0]), 0) / v.length : ord.get(k)]; }));
        l.sort((a, b) => m.get(a) - m.get(b));
        let ant = -Infinity; const p = l.map(k => ant = Math.max(m.get(k), ant + 1)); const desvio = l.reduce((t, k, j) => t + p[j] - m.get(k), 0) / l.length;
        l.forEach((k, j) => ord.set(k, p[j] - desvio));
      }
      // um nível com muitos endereços reparte-se por várias colunas, para o grafo caber no ecrã
      const MAX = 12, larg = c => Math.ceil(col.get(c).length / MAX) * (L + 34) - 34, x0 = new Map([[0, 0]]), xs = new Map();
      for (const c of cols.filter(c => c > 0)) x0.set(c, x0.get(c - 1) + larg(c - 1) + DX - L);
      for (const c of cols.filter(c => c < 0).reverse()) x0.set(c, x0.get(c + 1) - (DX - L) - larg(c));
      for (const c of cols) {
        const l = col.get(c), q = Math.ceil(l.length / MAX), lin = Math.ceil(l.length / q), meio = l.reduce((t, k) => t + ord.get(k), 0) / l.length;
        l.forEach((k, j) => { xs.set(k, x0.get(c) + j % q * (L + 34)); if (q > 1) ord.set(k, meio + Math.floor(j / q) - (lin - 1) / 2 + (j % q) / q); });
      }
      const ys = [...ord.values()], min = Math.min(...ys), max = Math.max(...ys);
      for (const [k, y] of ord) { const n = nos.get(k); if (n.x == null) { n.x = xs.get(k); n.y = base + (y - min) * DY; } }
      base += (max - min + 1.6) * DY;
    }
  }
  function curva(l) {
    const a = nos.get(l.de), b = nos.get(l.para), dir = b.x > a.x + L ? 1 : b.x + L < a.x ? -1 : 0;
    if (!dir) { // mesma coluna: sai e entra pelo mesmo lado
      const s = l.de < l.para ? 1 : -1, x1 = a.x + (s > 0 ? L : 0), x2 = b.x + (s > 0 ? L : 0), y1 = a.y + A / 2, y2 = b.y + A / 2, c = s * (50 + Math.abs(y2 - y1) / 8);
      return { d: `M${x1} ${y1}C${x1 + c} ${y1} ${x2 + c} ${y2} ${x2 + s * 7} ${y2}`, mx: (x1 + x2) / 2 + c * .75, my: (y1 + y2) / 2 };
    }
    const volta = dados.lig.some(o => o.de === l.para && o.para === l.de) ? (dir > 0 ? -9 : 9) : 0;
    const x1 = a.x + (dir > 0 ? L : 0), x2 = b.x + (dir > 0 ? 0 : L) - dir * 7, y1 = a.y + A / 2 + volta, y2 = b.y + A / 2 + volta, c = dir * Math.max(40, Math.abs(x2 - x1) / 2);
    return { d: `M${x1} ${y1}C${x1 + c} ${y1} ${x2 - c} ${y2} ${x2} ${y2}`, ...ponto(l, x1, y1, x1 + c, y1, x2 - c, y2, x2, y2) };
  }
  // o valor fica junto da ponta onde há menos ligações, para não se sobrepor aos vizinhos
  function ponto(l, ax, ay, bx, by, cx, cy, dx, dy) {
    const sai = dados.lig.filter(o => o.de === l.de).length, entra = dados.lig.filter(o => o.para === l.para).length, t = sai > entra ? .74 : sai < entra ? .26 : .5, u = 1 - t;
    const f = (a, b, c, d) => u * u * u * a + 3 * u * u * t * b + 3 * u * t * t * c + t * t * t * d;
    return { mx: f(ax, bx, cx, dx), my: f(ay, by, cy, dy) };
  }
  const ICONES = { sancao: 'M12 4a8 8 0 1 0 0 16 8 8 0 0 0 0-16zM6.5 6.5l11 11', ameaca: 'M12 4l9 15.5H3zM12 10v4M12 16.8v.1', atencao: 'M12 4l9 15.5H3zM12 10v4M12 16.8v.1', mixer: 'M4 7h3.5l9 10H20M4 17h3.5l2.6-2.9M13.9 9.9L16.5 7H20M18 5l2 2-2 2M18 15l2 2-2 2',
    exchange: 'M4 9h15M15.5 5.5L19 9M20 15H5M8.5 18.5L5 15', servico: 'M4 20h16M6 20V9l6-5 6 5v11M10 20v-5h4v5', suspeito: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4.5 20c.8-3.8 3.8-5.5 7.500-5.500s6.700 1.700 7.500 5.500', vitima: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4.5 20c.8-3.8 3.8-5.5 7.500-5.500s6.700 1.700 7.500 5.500',
    carteira: 'M4 7.500h16v11H4zM4 7.500l11-3v3M15.500 13h.1', novo: 'M9 9.500a3 3 0 1 1 4.300 2.700c-.9.500-1.300 1-1.300 2M12 17.500v.1' };
  const classe = n => 't-' + n.tipo;

  function desenhar() {
    caixa.replaceChildren();
    if (!dados.nos.length) { const p = document.createElement('p'); p.className = 'vazio'; p.textContent = 'Sem endereços para mostrar com estes filtros.'; caixa.append(p); return; }
    svg = el('svg', { role: 'group', 'aria-label': 'Grafo de fluxos de fundos' }, caixa);
    const defs = el('defs', {}, svg);
    for (const [id, c] of [['seta', 'ponta'], ['setas', 'ponta s']]) { const m = el('marker', { id, viewBox: '0 0 8 8', refX: 1, refY: 4, markerWidth: 8, markerHeight: 8, markerUnits: 'userSpaceOnUse', orient: 'auto' }, defs); el('path', { d: 'M0 0L8 4L0 8z', class: c }, m); }
    mundo = el('g', {}, svg);
    const maxU = Math.max(1, ...dados.lig.map(l => l.usd)), cam = el('g', {}, mundo), cn = el('g', {}, mundo);
    for (const c of dados.conj) { c.el = el('path', { class: 'conj' }, cam); }
    for (const l of dados.lig) {
      l.g = el('g', { class: 'lig' + (l.troco ? ' troco' : '') + (l.sin ? ' assinalada' : ''), tabindex: fixo ? -1 : 0, role: 'button', 'aria-label': `Ligação de ${l.usd} USD` }, cam);
      l.alvo = el('path', { class: 'alvo' }, l.g);
      l.p = el('path', { class: 'fio', 'stroke-width': (1.2 + 4.8 * Math.sqrt(l.usd / maxU)).toFixed(1), 'marker-end': 'url(#seta)' }, l.g);
      l.t = el('text', { 'text-anchor': 'middle' }, l.g, (l.sin ? '★ ' : '') + usd(l.usd));
      el('title', {}, l.g, `${l.txt}\n${l.n} transação(ões), ${l.a} a ${l.b}${l.troco ? '\nPossível troco' : ''}${l.sin ? `\n${l.sin} assinalada(s) neste caso` : ''}`);
      if (!fixo) l.g.addEventListener('click', () => escolher(l.g, 'ligacao', { de: l.de, para: l.para }));
    }
    for (const n of dados.nos) {
      const nome = n.nome || n.papel;
      n.el = el('g', { class: 'no ' + classe(n) + (n.caso ? ' caso' : ''), tabindex: fixo ? -1 : 0, role: 'button', 'aria-label': (nome || 'Endereço') + ' ' + n.addr }, cn);
      el('rect', { class: 'cx', width: L, height: A, rx: 5 }, n.el); el('path', { class: 'tira', d: `M5 0H34V${A}H5A5 5 0 0 1 0 ${A - 5}V5A5 5 0 0 1 5 0z` }, n.el); el('path', { class: 'ic', d: ICONES[n.tipo], transform: `translate(6 ${A / 2 - 11}) scale(.92)` }, n.el);
      if (n.addr === 'coinbase') el('text', { x: 43, y: 29, class: 'nome' }, n.el, n.nome);
      else {
        el('text', { x: 43, y: nome ? 20 : 29, class: nome ? 'nome' : 'mono' }, n.el, nome ? corta(nome, 22) : curto(n.addr));
        if (nome) el('text', { x: 43, y: 37, class: 'mono' }, n.el, curto(n.addr));
      }
      el('title', {}, n.el, [n.addr, n.rede, n.cat, n.papel, n.caso ? { pronto: n.parcial ? 'Análise parcial' : 'Analisado', erro: 'Erro na recolha' }[n.estado] || 'A recolher' : 'Por analisar'].filter(Boolean).join('\n'));
      if (n.estado === 'pendente' || n.estado === 'a_recolher') el('circle', { cx: L - 12, cy: 12, r: 4, class: 'gira' }, n.el);
      if (!fixo) { arrastar(n); n.el.addEventListener('keydown', ev => { if (ev.key === 'Enter') escolher(n.el, 'no', { k: n.k }); }); }
    }
    colocar(); if (primeira || fixo) ajustar(); else ver(); primeira = false;
    if (fixo) return;
    svg.addEventListener('wheel', ev => { ev.preventDefault(); zoom(Math.exp(-ev.deltaY * .0015), ev.clientX, ev.clientY); }, { passive: false });
    svg.addEventListener('pointerdown', ev => {
      if (ev.target !== svg) return;
      svg.setPointerCapture(ev.pointerId); const o = { x: ev.clientX - vista.x, y: ev.clientY - vista.y };
      const mv = e => { vista.x = e.clientX - o.x; vista.y = e.clientY - o.y; ver(); };
      svg.addEventListener('pointermove', mv); svg.addEventListener('pointerup', () => svg.removeEventListener('pointermove', mv), { once: true });
    });
    if (sel) { const n = sel.k && nos.get(sel.k); if (n) n.el.classList.add('sel'); }
  }
  function colocar() {
    for (const n of dados.nos) n.el.setAttribute('transform', `translate(${n.x} ${n.y})`);
    for (const l of dados.lig) { const c = curva(l); l.p.setAttribute('d', c.d); l.alvo.setAttribute('d', c.d); l.t.setAttribute('x', c.mx); l.t.setAttribute('y', c.my - 5); }
    for (const c of dados.conj) { const a = nos.get(c.x), b = nos.get(c.y); c.el.setAttribute('d', `M${a.x + L / 2} ${a.y + A / 2}L${b.x + L / 2} ${b.y + A / 2}`); }
  }
  function ver() { mundo.setAttribute('transform', `translate(${vista.x} ${vista.y}) scale(${vista.z})`); }
  function limites() { const xs = dados.nos.map(n => n.x), ys = dados.nos.map(n => n.y); return [Math.min(...xs) - 20, Math.min(...ys) - 20, Math.max(...xs) + L + 20, Math.max(...ys) + A + 20]; }
  function ajustar() {
    const [a, b, c, d] = limites();
    if (fixo) { const w = Math.max(c - a, 900), h = Math.max(d - b, 260); svg.setAttribute('viewBox', `${(a + c - w) / 2} ${(b + d - h) / 2} ${w} ${h}`); return; } // poucos nós não crescem sem limite
    const r = caixa.getBoundingClientRect(); vista.z = Math.min(1.1, r.width / (c - a), r.height / (d - b)); vista.x = (r.width - (a + c) * vista.z) / 2; vista.y = (r.height - (b + d) * vista.z) / 2; ver();
  }
  function zoom(f, cx, cy) {
    const r = caixa.getBoundingClientRect(), x = (cx ?? r.left + r.width / 2) - r.left, y = (cy ?? r.top + r.height / 2) - r.top, z = Math.max(.08, Math.min(3, vista.z * f));
    vista.x = x - (x - vista.x) * z / vista.z; vista.y = y - (y - vista.y) * z / vista.z; vista.z = z; ver();
  }
  function arrastar(n) {
    n.el.addEventListener('pointerdown', ev => {
      if (ev.button) return; ev.stopPropagation(); n.el.setPointerCapture(ev.pointerId);
      const o = { x: ev.clientX, y: ev.clientY, nx: n.x, ny: n.y }; let mexeu = false;
      const mv = e => { const dx = e.clientX - o.x, dy = e.clientY - o.y; if (!mexeu && Math.hypot(dx, dy) < 4) return; mexeu = true; n.x = o.nx + dx / vista.z; n.y = o.ny + dy / vista.z; colocar(); };
      n.el.addEventListener('pointermove', mv);
      n.el.addEventListener('pointerup', () => { n.el.removeEventListener('pointermove', mv); mexeu ? guardar() : escolher(n.el, 'no', { k: n.k }); }, { once: true });
    });
  }
  // ao mover um nó guardam-se todos, para o desenho não mudar quando entrarem endereços novos
  const envia = pos => fetch('index.php?p=grafo_pos', { method: 'POST', body: new URLSearchParams({ csrf: document.body.dataset.csrf, caso, pos: JSON.stringify(pos) }) });
  const guardar = () => envia(Object.fromEntries(dados.nos.map(n => [n.k, [Math.round(n.x), Math.round(n.y)]])));

  async function escolher(alvo, p, par) {
    svg.querySelectorAll('.sel').forEach(x => x.classList.remove('sel')); svg.querySelectorAll('.lig .fio').forEach(x => x.setAttribute('marker-end', 'url(#seta)'));
    alvo.classList.add('sel'); alvo.querySelector('.fio')?.setAttribute('marker-end', 'url(#setas)'); sel = par;
    if (par.k) for (const l of dados.lig) if (l.de === par.k || l.para === par.k) { l.g.classList.add('sel'); l.p.setAttribute('marker-end', 'url(#setas)'); }
    const r = await fetch('index.php?' + new URLSearchParams({ p, caso, ...par }));
    if (r.status === 401 || r.redirected) { location.reload(); return; }
    if (sel === par) { painel.innerHTML = r.ok ? await r.text() : '<p class="aviso erro">Não foi possível abrir o detalhe.</p>'; painel.scrollTop = 0; }
  }
  async function carregar() {
    const q = new URLSearchParams({ p: 'grafo', caso, ...(fixo ? { top: 0 } : {}) }); if (filtros) for (const [k, v] of new FormData(filtros)) q.set(k, v);
    const r = await fetch('index.php?' + q); if (!r.ok) return;
    const d = await r.json(); dados = d; nos = new Map(d.nos.map(n => [n.k, n]));

    if (d.nos.length) dispor(); desenhar();
    if (resumo) resumo.textContent = [`${d.nos.length} endereços`, d.fora > 0 && `${d.fora.toLocaleString('pt-PT')} contrapartes menores fora do grafo`, d.ocultos && `${d.ocultos} escondidos`].filter(Boolean).join(' · ');
  }
  window.recarregarGrafo = carregar;
  filtros?.addEventListener('submit', ev => { ev.preventDefault(); primeira = true; carregar(); });
  document.querySelector('[data-ajustar]')?.addEventListener('click', () => dados?.nos.length && ajustar());
  document.querySelectorAll('[data-zoom]').forEach(b => b.addEventListener('click', () => dados?.nos.length && zoom(b.dataset.zoom === '+' ? 1.3 : 1 / 1.3)));
  document.querySelector('[data-reorganizar]')?.addEventListener('click', async () => { await envia([]); primeira = true; carregar(); });
  if (!caixa.querySelector('.vazio')) carregar();
})();
