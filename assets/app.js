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

/* a rede acerta-se pelo endereço: bc1, 1 e 3 são Bitcoin; 0x são as restantes */
const eBtc = v => /^(bitcoin:)?(bc1|[13][1-9A-HJ-NP-Za-km-z])/i.test(v), e0x = v => /^(ethereum:)?0x/i.test(v);
for (const f of document.querySelectorAll('[data-rede-auto]')) { // listas simples: uma só rede
  const c = f.elements.endereco, s = f.querySelector('select[aria-label=Rede]'); let evm = null; if (!s) continue;
  const acerta = () => {
    const v = c.value.trim(), btc = eBtc(v), ox = e0x(v);
    for (const o of s.options) o.disabled = o.value === '0' ? ox : btc;
    if (btc && s.value !== '0') { evm = s.value; s.value = '0'; }
    if (ox && (s.value === '0' || !s.value)) s.value = evm || [...s.options].find(o => o.value !== '0')?.value || '';
  };
  c.addEventListener('input', acerta); acerta();
}
/* seletor de várias redes: o botão mostra a rede reconhecida ou as escolhidas */
function redes(d) {
  const f = d.closest('form'), livre = 'livre' in d.dataset, c = livre ? null : f.elements.endereco, cx = [...d.querySelectorAll('input')], uteis = cx.filter(x => !x.disabled), marcas = d.querySelector('[data-marcas]'), resumo = d.querySelector('[data-resumo]'), todas = d.querySelector('[data-todas]');
  const marca = (t, k) => { const s = document.createElement('span'); s.className = 'rb rb-' + k; s.textContent = t; return s; };
  let era = '';
  const ver = () => {
    const v = c ? c.value.trim() : '', modo = livre || e0x(v) ? 'evm' : eBtc(v) ? 'btc' : '', on = uteis.filter(x => x.checked), tudo = on.length === uteis.length;
    d.dataset.modo = modo; d.querySelector('summary').ariaDisabled = modo === 'evm' ? null : 'true';
    if (modo === 'evm') { marcas.replaceChildren(...on.slice(0, 3).map(x => x.nextElementSibling.cloneNode(true))); resumo.textContent = !on.length ? 'Escolher' : on.length === 1 ? on[0].closest('label').children[2].textContent : tudo ? `Todas (${on.length})` : on.length + ' redes'; if (!on.length) marcas.replaceChildren(marca('?', 'x')); }
    else { marcas.replaceChildren(modo ? marca('BTC', 0) : marca('?', 'x')); resumo.textContent = !modo ? 'Automática' : 'semBtc' in d.dataset ? 'Bitcoin desativada' : 'Bitcoin'; d.open = false; }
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

/* novo caso: acrescentar e retirar intervenientes */
const inters = document.querySelector('[data-inters]');
if (inters) {
  const lista = inters.querySelector('[data-lista]'), molde = inters.querySelector('template'); let prox = lista.children.length + 1, mudou = false;
  const conta = () => lista.querySelectorAll('[data-num]').forEach((h, k) => { h.textContent = 'Interveniente ' + (k + 1); });
  const mais = foco => { const d = document.createElement('div'); d.innerHTML = molde.innerHTML.replaceAll('i[N]', `i[${prox++}]`); const n = d.firstElementChild; lista.append(n); n.querySelectorAll('[data-redes]').forEach(redes); conta(); if (foco) { n.scrollIntoView({ block: 'nearest' }); n.querySelector('select').focus({ preventScroll: true }); } };
  inters.addEventListener('click', ev => {
    if (ev.target.closest('[data-mais]')) mais(true);
    const t = ev.target.closest('[data-tirar]'); if (!t) return;
    const f = t.closest('[data-inter]'); if ([...f.querySelectorAll('input:not([type=checkbox]),textarea')].some(c => c.value.trim()) && !confirm('Retirar este interveniente do formulário?')) return;
    f.remove(); conta();
  });
  if (!lista.children.length) mais(false); conta();
  // sair a meio perde o que foi escrito: o navegador pergunta
  inters.addEventListener('input', () => { mudou = true; }); inters.addEventListener('submit', () => { mudou = false; });
  addEventListener('beforeunload', ev => { if (mudou) ev.preventDefault(); });
}
