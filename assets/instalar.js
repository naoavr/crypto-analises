'use strict';
(async () => {
  const f = document.querySelector('[data-instalar]'), b = f.querySelector('button'), v = document.querySelector('[data-ver-senha]');
  v.closest('label').hidden = false;
  v.addEventListener('change', () => { f.senha.type = v.checked ? 'text' : 'password'; });
  f.addEventListener('submit', () => { f.senha.type = 'password'; b.disabled = true; b.textContent = 'A instalar…'; });
  const l = document.querySelector('[data-ligacoes]'), t = l.querySelector('span');
  try {
    const r = await (await fetch('instalar.php?p=ligacoes')).json(), mal = Object.keys(r).filter(k => !r[k]);
    l.className = mal.length ? 'aten' : 'sim';
    t.textContent = mal.length ? `Sem resposta: ${mal.join(', ')}. Pode instalar, mas confirme a saída HTTPS do servidor.` : 'Bitcoin, redes EVM, preços e atualizações';
  } catch { l.className = 'aten'; t.textContent = 'Não foi possível verificar. Pode instalar na mesma.'; }
})();
