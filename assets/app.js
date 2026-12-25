'use strict';
document.addEventListener('click', async ev => {
  const b = ev.target.closest('[data-copiar]');
  if (!b) return;
  try { await navigator.clipboard.writeText(b.dataset.copiar); } catch {
    const t = document.createElement('textarea'); t.value = b.dataset.copiar; document.body.append(t); t.select(); document.execCommand('copy'); t.remove();
  }
  const x = b.textContent; b.textContent = 'Copiado'; setTimeout(() => { b.textContent = x; }, 1200);
});
document.addEventListener('submit', ev => { const m = ev.target.dataset.confirmar; if (m && !confirm(m)) ev.preventDefault(); });

document.addEventListener('click', ev => {
  const a = ev.target.closest('[data-abre]'); if (a) document.getElementById(a.dataset.abre).showModal();
  if (ev.target.closest('[data-fecha]') || ev.target.tagName === 'DIALOG') ev.target.closest('dialog').close();
});
/* assinalar transação: uma só janela, preenchida a partir do botão */
const jtx = document.getElementById('janela-tx');
if (jtx) {
  const f = jtx.querySelector('form').elements, novo = jtx.querySelector('[data-novo-caso]'), junta = jtx.querySelector('[data-juntar]'), padrao = f.para_caso.value;
  const ver = () => { novo.hidden = f.para_caso.value !== 'novo'; f.titulo.required = !novo.hidden; };
  f.para_caso.addEventListener('change', ver);
  document.addEventListener('click', ev => {
    const b = ev.target.closest('[data-assinalar]'); if (!b) return;
    const d = b.dataset, edita = 'motivo' in d;
    f.txid.value = d.assinalar; f.txid.readOnly = !!d.assinalar; f.rede.value = d.rede; f.end.value = d.end; f.motivo.value = d.motivo || 'relevante'; f.nota.value = d.nota || '';
    f.para_caso.value = d.caso || padrao; if (f.para_caso.selectedIndex < 0) f.para_caso.value = 'novo';
    junta.hidden = edita; f.juntar.checked = !edita; ver(); jtx.showModal(); (d.assinalar ? f.motivo : f.txid).focus();
  });
}
document.querySelector('[data-imprimir]')?.addEventListener('click', () => print());

const caixa = document.querySelector('[data-tick]');
if (caixa) (async () => {
  const id = caixa.dataset.tick, caso = caixa.dataset.caso; let falhas = 0, antes = '';
  while (falhas < 5) {
    try {
      const r = await fetch('index.php?p=tick', { method: 'POST', body: new URLSearchParams(caso ? { csrf: document.body.dataset.csrf, caso } : { csrf: document.body.dataset.csrf, id }) });
      if (r.status === 401) { location.reload(); return; }
      if (!r.ok) throw 0;
      const j = await r.json(); falhas = 0;
      if (caso) {
        const fim = !Number(j.faltam) && !Number(j.rastreios), agora = j.total + '/' + j.faltam;
        caixa.textContent = fim ? 'Recolha concluída' : (Number(j.faltam) ? j.faltam + ' endereço(s) em recolha, ' + Number(j.lidas).toLocaleString('pt-PT') + ' transações lidas' : 'Rastreio em curso');
        // o grafo atualiza-se no lugar, para não perder o que se está a fazer; as outras páginas recarregam no fim
        if (window.recarregarGrafo && caixa.dataset.aba === 'grafo') { if (agora !== antes) window.recarregarGrafo(); }
        else if (fim && caixa.dataset.aba !== 'dados' && caixa.dataset.aba !== 'relatorio') { location.reload(); return; }
        antes = agora; if (fim) return;
      } else if (id !== '0') {
        if (j.estado === 'pronto' || j.estado === 'erro') { location.reload(); return; }
        caixa.querySelector('[data-lidas]').textContent = Number(j.tx_lidas).toLocaleString('pt-PT');
        caixa.querySelector('[data-aviso]').textContent = j.aviso || '';
      }
    } catch { falhas++; }
    await new Promise(k => setTimeout(k, 1500));
  }
})();

/* contador de alertas no menu e no título, para se notar mesmo noutro separador */
(() => {
  const m = document.querySelector('[data-novos]'); if (!m) return;
  const base = document.title, mostra = n => { m.textContent = n; m.hidden = !n; document.title = n ? `(${n}) ${base}` : base; };
  mostra(Number(m.textContent));
  setInterval(async () => { try { const r = await fetch('index.php?p=novos'); if (r.ok && !r.redirected) mostra((await r.json()).n); } catch {} }, 60000);
})();

/* a rede acerta-se pelo endereço: bc1, 1 e 3 são Bitcoin; T é Tron; 0x são as restantes */
const eBtc = v => /^(bitcoin:)?(bc1|[13][1-9A-HJ-NP-Za-km-z])/i.test(v), e0x = v => /^(ethereum:)?0x/i.test(v), eTron = v => /^(tron:)?T[1-9A-HJ-NP-Za-km-z]/.test(v), TRON = '195';
for (const f of document.querySelectorAll('[data-rede-auto]')) { // listas simples: uma só rede
  const c = f.elements.endereco, s = f.querySelector('select[aria-label=Rede]'); let evm = null; if (!s) continue;
  const acerta = () => {
    const v = c.value.trim(), ox = e0x(v), so = eBtc(v) ? '0' : eTron(v) ? TRON : null, umaSo = x => x === '0' || x === TRON;
    for (const o of s.options) o.disabled = so !== null ? o.value !== so : ox && umaSo(o.value);
    if (so !== null && s.value !== so) { if (s.value && !umaSo(s.value)) evm = s.value; s.value = so; }
    if (ox && (umaSo(s.value) || !s.value)) s.value = evm || [...s.options].find(o => !umaSo(o.value))?.value || '';
  };
  c.addEventListener('input', acerta); acerta();
}
/* seletor de várias redes: o botão mostra a rede reconhecida ou as escolhidas */
function redes(d) {
  const f = d.closest('form'), livre = 'livre' in d.dataset, c = livre ? null : f.elements.endereco, cx = [...d.querySelectorAll('input')], uteis = cx.filter(x => !x.disabled), marcas = d.querySelector('[data-marcas]'), resumo = d.querySelector('[data-resumo]'), todas = d.querySelector('[data-todas]');
  const marca = (t, k) => { const s = document.createElement('span'); s.className = 'rb rb-' + k; s.textContent = t; return s; };
  let era = '';
  const ver = () => {
    const v = c ? c.value.trim() : '', modo = livre || e0x(v) ? 'evm' : eBtc(v) ? 'btc' : eTron(v) ? 'tron' : '', on = uteis.filter(x => x.checked), tudo = on.length === uteis.length;
    d.dataset.modo = modo; d.querySelector('summary').ariaDisabled = modo === 'evm' ? null : 'true';
    if (modo === 'evm') { marcas.replaceChildren(...on.slice(0, 3).map(x => x.nextElementSibling.cloneNode(true))); resumo.textContent = !on.length ? 'Escolher' : on.length === 1 ? on[0].closest('label').children[2].textContent : tudo ? `Todas (${on.length})` : on.length + ' redes'; if (!on.length) marcas.replaceChildren(marca('?', 'x')); }
    else { marcas.replaceChildren(modo === 'btc' ? marca('BTC', 0) : modo ? marca('TRX', TRON) : marca('?', 'x')); resumo.textContent = !modo ? 'Automática' : modo === 'tron' ? ('semTron' in d.dataset ? 'Tron desativada' : 'Tron') : 'semBtc' in d.dataset ? 'Bitcoin desativada' : 'Bitcoin'; d.open = false; }
    todas.hidden = uteis.length < 2; todas.textContent = tudo ? 'Só ' + uteis[0]?.closest('label').children[2].textContent : 'Escolher todas';
    if (modo === 'evm' && era !== 'evm' && 'abreRedes' in f.dataset && innerWidth > 700 && document.activeElement === c) d.open = true;
    era = modo;
  };
  c?.addEventListener('input', ver); d.addEventListener('change', ver);
  d.addEventListener('click', ev => {
    if (ev.target.closest('summary') && d.dataset.modo !== 'evm') { ev.preventDefault(); c.focus(); }
    if (ev.target.closest('[data-todas]')) { const t = uteis.every(x => x.checked); uteis.forEach((x, k) => { x.checked = !t || !k; }); ver(); }
  });
  d.addEventListener('keydown', ev => { if (ev.key === 'Escape' && d.open) { ev.stopPropagation(); ev.preventDefault(); d.open = false; d.querySelector('summary').focus(); } });
  if (!livre) f.addEventListener('submit', ev => { if (d.dataset.modo === 'evm' && !uteis.some(x => x.checked)) { ev.preventDefault(); d.open = true; uteis[0]?.focus(); } });
  ver();
}
document.querySelectorAll('[data-redes]').forEach(redes);
document.addEventListener('click', ev => document.querySelectorAll('[data-redes][open]').forEach(d => { if (!d.contains(ev.target) && !d.closest('form').elements.endereco?.contains(ev.target)) d.open = false; }));

/* só o painel da direita desliza: recebe o foco para o teclado e recupera a posição quando a página é recarregada */
document.querySelector('.lateral nav [aria-current]')?.scrollIntoView({ block: 'nearest', inline: 'center' });
const palco = document.querySelector('.palco');
if (palco) {
  const k = 'pos:' + location.search, tipo = performance.getEntriesByType('navigation')[0]?.type;
  try { if ((tipo === 'reload' || tipo === 'back_forward') && !location.hash) palco.scrollTop = Number(sessionStorage.getItem(k)) || 0; addEventListener('pagehide', () => sessionStorage.setItem(k, palco.scrollTop)); } catch {}
  if (document.activeElement === document.body) palco.focus({ preventScroll: true });
}

/* carteiras em linhas, com reconhecimento imediato; o texto continua no campo original, que é o que segue no formulário */
const cria = (t, cl, txt, ...f) => { const n = document.createElement(t); if (cl) n.className = cl; if (txt != null) n.textContent = txt; n.append(...f); return n; };
function carteiras(g) {
  const campo = g.querySelector('textarea'), sel = g.querySelector('[data-redes]'), linhas = cria('div', 'cart-l'), mais = cria('button', 'leve', 'Acrescentar carteira'); mais.type = 'button';
  const guarda = () => { const v = [...linhas.children].map(l => (l.end.value.trim() + ' ' + l.desc.value.trim()).trim()).filter(Boolean); campo.value = v.join('\n'); if (sel) sel.hidden = ![...linhas.children].some(l => e0x(l.end.value.trim())); };
  const mostra = (l, x) => {
    l.info = x; const m = l.querySelector('.rb'), s = l.querySelector('.cart-s'); m.className = 'rb rb-' + (x?.k === '0' ? 0 : x?.k === 'T' ? TRON : x?.k === '0x' ? 1 : 'x'); m.textContent = !x ? '?' : x.k === '0' ? 'BTC' : x.k === 'T' ? 'TRX' : x.k === '0x' ? '0x' : !x.ok ? '!' : '✓';
    l.classList.toggle('mal', !!x && !x.ok); s.replaceChildren(); if (!x) return;
    if (x.rede) s.append(cria('b', '', x.rede), ' '); if (x.marcas) { const t = cria('span'); t.innerHTML = x.marcas; s.append(t); } // já vem escapado do servidor
    if (x.outros?.length) s.append(cria('span', 'marca-e g1', 'Também em: ' + x.outros.join(', ')), ' '); if (x.msg) s.append(cria('span', '', x.msg));
  };
  const linha = (a = '', d = '') => {
    const l = cria('div', 'cart-i'); l.end = cria('input', 'mono'); l.desc = cria('input'); l.end.value = a; l.desc.value = d; l.end.placeholder = 'bc1…, 1…, 3…, 0x… ou T…'; l.desc.placeholder = 'Descrição (opcional)'; l.end.setAttribute('aria-label', 'Endereço da carteira'); l.desc.setAttribute('aria-label', 'Descrição da carteira'); l.end.spellcheck = false; l.end.autocomplete = l.desc.autocomplete = 'off'; l.desc.maxLength = 120;
    const x = cria('button', 'leve t2', 'Retirar'); x.type = 'button'; const st = cria('p', 'cart-s'); st.setAttribute('role', 'status'); l.append(cria('span', 'rb rb-x', '?'), l.end, l.desc, x, st);
    x.addEventListener('click', () => { l.remove(); if (!linhas.children.length) linha(); guarda(); });
    l.end.addEventListener('input', () => { guarda(); mostra(l, null); clearTimeout(l.t); if (l.end.value.trim()) l.t = setTimeout(g.reconhece, 350); }); l.desc.addEventListener('input', guarda);
    l.end.addEventListener('paste', ev => { const t = ev.clipboardData.getData('text').split(/\r?\n/).map(z => z.trim()).filter(Boolean); if (t.length < 2) return; ev.preventDefault(); poe(t, l); });
    linhas.append(l); return l;
  };
  const poe = (t, em) => { t.forEach((z, k) => { const m = z.match(/^([^\s;,]+)[\s;,]*(.*)$/), seed = z.split(/\s+/).length >= 11, l = !k && em ? em : linha(); l.end.value = seed ? z : m[1]; l.desc.value = seed ? '' : m[2]; }); guarda(); g.reconhece(); };
  g.reconhece = async () => {
    const l = [...linhas.children].filter(x => x.end.value.trim() && !x.info); if (!l.length) return true;
    const p = new URLSearchParams({ csrf: document.body.dataset.csrf }); l.forEach(x => p.append('a[]', x.end.value.trim()));
    try { const r = await fetch('index.php?p=reconhecer', { method: 'POST', body: p }); if (r.status === 401) { location.reload(); return false; } const j = await r.json(); for (const x of l) { const i = j.find(y => y.a === x.end.value.trim()); if (i) mostra(x, i); } } catch { return true; } // sem resposta, o servidor valida ao criar
    return true;
  };
  g.linhas = () => [...linhas.children].filter(l => l.end.value.trim());
  campo.closest('label').hidden = true; g.prepend(linhas, mais); mais.addEventListener('click', () => linha().end.focus());
  const t = campo.value.split('\n').map(z => z.trim()).filter(Boolean); if (t.length) poe(t); else { linha(); guarda(); }
}

/* processo novo, passo a passo. Sem JavaScript fica tudo numa só página */
const assist = document.querySelector('[data-assistente]');
if (assist) {
  const $ = s => assist.querySelector(s), secs = [...assist.querySelectorAll('[data-p]')], passos = $('.passos'), bots = [...passos.querySelectorAll('button')], lista = $('[data-lista]'), tit = $('[data-titulares]'), molde = assist.querySelector('template'), soltas = $('[data-soltas] [data-cart]'), dicas = bots.map(b => b.querySelector('small').textContent);
  const volta = $('[data-volta]'), segue = $('[data-segue]'), fim = $('[data-cria]'); let em = 0, longe = 0, mudou = false, prox = lista.children.length + 1;
  const pessoas = () => [...lista.children], q = (f, k) => f.querySelector(`[name$="[${k}]"]`), nome = f => q(f, 'nome').value.trim() || q(f, 'alcunha').value.trim(), papel = f => q(f, 'qualidade').selectedOptions[0].text;
  const tom = f => ({ vitima: 't-vitima', suspeito: 't-suspeito', arguido: 't-suspeito' })[q(f, 'qualidade').value] || 't-carteira', letras = n => n.split(/\s+/).filter(Boolean).map(x => x[0]).filter((x, i, l) => !i || i === l.length - 1).join('').toUpperCase() || '?';
  const rosto = (n, cl) => { const a = cria('span', 'avatar ' + cl, letras(n)); a.ariaHidden = 'true'; return a; };
  const pinta = f => { const n = nome(f); for (const a of [f.querySelector('[data-avatar]'), f.cartao.querySelector('.avatar')]) { a.className = 'avatar ' + tom(f); a.textContent = letras(n); } f.querySelector('[data-nome]').textContent = f.cartao.querySelector('b').textContent = n || 'Novo interveniente'; f.querySelector('[data-papel]').textContent = f.cartao.querySelector('small').textContent = papel(f) + (q(f, 'tipo').value === 'coletiva' ? ', pessoa coletiva' : ''); };
  const abre = f => { for (const x of pessoas()) { const a = x === f; x.classList.toggle('aberta', a); x.querySelector('[data-corpo]').hidden = !a; x.querySelector('[data-editar]').hidden = a; } };
  const erro = (f, t) => { const e = f.querySelector('[data-erro]'); e.textContent = t; e.hidden = !t; };
  const pronta = f => { // valida uma pessoa antes de a recolher
    if (!nome(f)) { abre(f); erro(f, 'Indique o nome ou a alcunha.'); q(f, 'nome').focus(); return false; }
    const m = [...f.querySelectorAll('[data-corpo] input')].find(x => !x.checkValidity()); if (m) { abre(f); m.closest('details')?.setAttribute('open', ''); m.reportValidity(); return false; }
    erro(f, ''); return true;
  };
  const liga = f => {
    const g = f.querySelector('[data-cart]'); f.cart = g; f.cartao = cria('div', 'titular-c', null, cria('div', 'inter-h', null, rosto('', ''), cria('span', 'inter-n', null, cria('b'), cria('small'))), g); tit.append(f.cartao); carteiras(g);
    f.addEventListener('input', () => { pinta(f); if (nome(f)) erro(f, ''); }); f.addEventListener('change', () => pinta(f));
    f.querySelector('[data-editar]').addEventListener('click', () => { if (pessoas().filter(x => x.classList.contains('aberta')).every(pronta)) { abre(f); q(f, 'nome').focus(); } });
    f.querySelector('[data-tirar]').addEventListener('click', () => { if ((nome(f) || g.linhas().length) && !confirm('Retirar este interveniente e as carteiras dele?')) return; f.cartao.remove(); f.remove(); resumos(); });
    const n = f.querySelector('[data-nif]'), av = cria('small', 't2', 'Não passa na verificação. Confirme o número.'); av.hidden = true; n.after(av);
    const ve = () => { const v = n.value.replace(/[\s.]/g, ''); let s = 0; for (let i = 0; i < 8; i++) s += (9 - i) * v[i]; const r = s % 11; av.hidden = !/^\d{9}$/.test(v) || +v[8] === (r < 2 ? 0 : 11 - r); }; n.addEventListener('input', ve); ve(); pinta(f);
  };
  const conta = (n, um, dois) => n + ' ' + (n === 1 ? um : dois), todas = () => [...pessoas().flatMap(f => f.cart.linhas()), ...soltas.linhas()];
  const resumos = () => { const t = [$('[name=titulo]').value.trim(), pessoas().length ? conta(pessoas().length, 'interveniente', 'intervenientes') : '', todas().length ? conta(todas().length, 'carteira', 'carteiras') : '']; bots.forEach((b, i) => { b.querySelector('small').textContent = t[i] || (i && i < 3 && longe > i ? 'Nenhum' + (i === 2 ? 'a' : '') + ' por agora' : dicas[i]); }); };
  const rever = () => {
    const r = $('[data-resumo-final]'), muda = i => { const b = cria('button', 'leve', 'Alterar'); b.type = 'button'; b.addEventListener('click', () => vai(i)); return b; };
    const cart = l => { const u = cria('ul', 'rev-c'); for (const x of l) { const m = x.querySelector('.rb').cloneNode(true), t = cria('span', '', null, cria('span', 'mono', x.end.value.trim())); if (x.desc.value.trim()) t.append(cria('small', '', x.desc.value.trim())); const s = cria('span', 'rev-m'); s.innerHTML = x.info?.marcas || ''; u.append(cria('li', '', null, m, t, s)); } return u; };
    const p = cria('div', 'rev', null, cria('div', 'cab-sec', null, cria('h3', '', 'Processo'), muda(0)), cria('p', 'rev-t', $('[name=titulo]').value.trim()), cria('p', 'dica', $('[name=ref]').value.trim() || 'Referência automática')); if ($('[name=descricao]').value.trim()) p.append(cria('p', 'texto', $('[name=descricao]').value.trim()));
    const i = cria('div', 'rev', null, cria('div', 'cab-sec', null, cria('h3', '', 'Intervenientes e carteiras'), muda(1)));
    for (const f of pessoas()) { const l = f.cart.linhas(); i.append(cria('div', 'rev-p', null, cria('div', 'inter-h', null, rosto(nome(f), tom(f)), cria('span', 'inter-n', null, cria('b', '', nome(f)), cria('small', '', papel(f)))), l.length ? cart(l) : cria('p', 'dica', 'Sem carteiras conhecidas'))); }
    if (soltas.linhas().length) i.append(cria('div', 'rev-p', null, cria('div', 'inter-h', null, rosto('?', ''), cria('span', 'inter-n', null, cria('b', '', 'Sem titular conhecido'))), cart(soltas.linhas())));
    if (i.children.length < 2) i.append(cria('p', 'dica', 'Nada indicado. Pode acrescentar mais tarde, dentro do processo.')); r.replaceChildren(p, i);
  };
  const mostra = foco => { secs.forEach((s, i) => { s.hidden = i !== em; }); bots.forEach((b, i) => { b.disabled = i > longe; b.toggleAttribute('aria-current', i === em); if (i === em) b.setAttribute('aria-current', 'step'); b.classList.toggle('feito', i < longe && i !== em); }); volta.hidden = !em; segue.hidden = em === 3; fim.hidden = em !== 3; segue.textContent = em === 1 && !pessoas().length ? 'Continuar sem intervenientes' : em === 2 && !todas().length ? 'Continuar sem carteiras' : 'Continuar'; if (em === 3) rever(); resumos(); if (foco) { palco.scrollTop = 0; secs[em].querySelector('h2').focus({ preventScroll: true }); } };
  const valida = async i => {
    if (i === 0) { const t = $('[name=titulo]'); if (!t.value.trim()) t.value = ''; return t.reportValidity(); }
    if (i === 1) return pessoas().every(pronta) && (abre(null), true);
    if (i === 2) { const gs = [...pessoas().map(f => f.cart), soltas]; for (const g of gs) { if (!await g.reconhece()) return false; const m = g.linhas().find(l => l.info && !l.info.ok); if (m) { m.end.focus(); return false; } const s = g.querySelector('[data-redes]'); if (s && !s.hidden && !s.querySelector('input:checked')) { s.open = true; s.querySelector('input:not(:disabled)')?.focus(); return false; } } const t = soltas.linhas().find(l => l.info?.k === 'x' && l.info.ok); if (t) { t.querySelector('.cart-s').replaceChildren('Esta rede ainda não tem análise. Para a guardar, associe-a a um interveniente.'); t.classList.add('mal'); t.end.focus(); return false; } }
    return true;
  };
  let ocupado = false;
  const vai = async (i, foco = true) => { if (ocupado) return; ocupado = true; try { for (let k = em; k < i; k++) if (!await valida(k)) { if (k !== em) { em = k; mostra(false); } return; } em = i; longe = Math.max(longe, i); mostra(foco); } finally { ocupado = false; } };
  passos.hidden = false; $('[data-tiles]').hidden = false; carteiras(soltas); pessoas().forEach(liga); abre(null);
  bots.forEach((b, i) => b.addEventListener('click', () => vai(i))); volta.addEventListener('click', () => { em--; mostra(true); }); segue.addEventListener('click', () => vai(em + 1));
  $('[data-tiles]').addEventListener('click', ev => {
    const b = ev.target.closest('[data-novo]'); if (!b || !pessoas().every(pronta)) return;
    const d = document.createElement('div'); d.innerHTML = molde.innerHTML.replaceAll('i[N]', `i[${prox++}]`); const f = d.firstElementChild; lista.append(f); q(f, 'qualidade').value = b.dataset.novo; f.querySelectorAll('[data-redes]').forEach(redes); liga(f); abre(f); mostra(false); q(f, 'nome').focus(); f.scrollIntoView({ block: 'nearest' });
  });
  assist.addEventListener('submit', ev => { if (em < 3) { ev.preventDefault(); vai(em + 1); } else mudou = false; });
  assist.addEventListener('input', () => { mudou = true; resumos(); if (em) segue.textContent = em === 2 && !todas().length ? 'Continuar sem carteiras' : segue.textContent.startsWith('Continuar sem') && em === 2 ? 'Continuar' : segue.textContent; });
  addEventListener('beforeunload', ev => { if (mudou) ev.preventDefault(); });
  em = longe = Number(assist.dataset.passo) - 1; if (em) longe = 3; assist.classList.add('js'); requestAnimationFrame(() => { mostra(false); if (!em) $('[name=titulo]').focus(); });
}

/* pesquisa de processos: a lista acompanha o que se escreve */
const pesq = document.querySelector('[data-pesquisa]');
if (pesq) {
  const campo = pesq.elements.pesquisa, id = pesq.dataset.pesquisa; let feito = campo.value.trim(), vez = 0, espera;
  const busca = async () => {
    const v = campo.value.trim(); clearTimeout(espera); if (v === feito) return; const n = ++vez; feito = v; history.replaceState({ pesq: v }, '');
    try {
      const r = await fetch(pesq.action, { method: 'POST', body: new URLSearchParams(new FormData(pesq)) }); const d = new DOMParser().parseFromString(await r.text(), 'text/html').getElementById(id);
      if (n !== vez) return; if (!d) { location.reload(); return; } document.getElementById(id).replaceChildren(...d.childNodes);
    } catch { if (n === vez) feito = null; }
  };
  campo.addEventListener('input', () => { clearTimeout(espera); espera = setTimeout(busca, 250); });
  pesq.addEventListener('submit', ev => { ev.preventDefault(); busca(); });
  if (history.state?.pesq && !feito) { campo.value = history.state.pesq; busca(); } // ao voltar atrás, a pesquisa mantém-se
}
