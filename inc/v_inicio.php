<?php defined('IDDCHAIN') or exit; $titulo = 'Endereços · nao crypto análises';
$l = linhas('SELECT * FROM enderecos WHERE id IN '.meus_ends().' ORDER BY id DESC LIMIT 200');
$sem = def('evm_chave') === ''; $pago = def('evm_fonte', 'blockscout') === 'etherscan' ? PAGO_ETHERSCAN : SEM_BLOCKSCOUT; ?>
<form method="post" data-rede-auto action="<?= url('analisar') ?>" class="pesquisa"><?= campo_csrf() ?>
<label for="end">Endereço a analisar</label><div class="linha"><input id="end" name="endereco" class="mono" placeholder="bc1…, 1…, 3… ou 0x…" autocomplete="off" spellcheck="false" required autofocus><button>Analisar</button></div>
<?php if (redes_evm()) { ?><fieldset class="redes"><legend>Redes</legend><?php foreach ($rs = redes_evm() as $k => $r) echo '<label><input type="checkbox" name="redes[]" value="'.$k.'"'.($k === array_key_first($rs) ? ' checked' : '').'> '.e($r[0]).(in_array($k, $pago, true) ? ' <small>(chave paga)</small>' : '').'</label>'; ?></fieldset><?php } ?>
<?php if ($sem && redes_evm()) echo '<p class="dica">Bitcoin funciona já. Para as redes 0x falta uma '.(e_admin() ? '<a href="'.url('definicoes', ['sec' => 'ligacoes']).'">chave de API gratuita</a>.' : 'chave de API, que o administrador tem de configurar.').'</p>'; ?></form>
<?php if (def('etiquetas_pos') !== 'fim') echo '<p class="aviso" data-tick="0">A carregar as etiquetas públicas. Demora alguns minutos e só acontece uma vez; pode começar a trabalhar.</p>'; ?>
<h2>Endereços analisados</h2>
<?php if (!$l) echo '<p class="vazio">Ainda não há análises. Introduza um endereço acima para começar.</p>'; else {
    $id = ['btc' => identificar('btc', array_column(array_filter($l, fn($x) => $x['fam'] === 'btc'), 'addr')), 'evm' => identificar('evm', array_column(array_filter($l, fn($x) => $x['fam'] === 'evm'), 'addr'))]; ?>
<div class="tab"><table><thead><tr><th>Endereço<th>Rede<th>Identificação<th class="n">Saldo<th class="n">Transações<th>Última atividade (UTC)<th>Estado</thead><tbody>
<?php foreach ($l as $x) { $i = $id[$x['fam']][$x['addr']] ?? []; ?>
<tr><td><a class="mono" href="<?= url('ver', ['id' => $x['id']]) ?>" title="<?= e($x['addr']) ?>"><?= e(curto($x['addr'])) ?></a><td><?= e(REDES[$x['rede']][0]) ?><td><?= marcas($i) ?: '–' ?>
<td class="n"><?= n_qtd($x['saldo']).' '.e(REDES[$x['rede']][1]) ?><td class="n"><?= n_int($x['tx_lidas']).($x['completo'] ? '' : '+') ?><td><?= data($x['ultima']) ?><td><?= estado($x) ?></tr>
<?php } ?></tbody></table></div><?php } ?>
