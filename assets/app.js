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
