<?php defined('IDDCHAIN') or exit;
$rede = (int)$a['rede']; $moeda = REDES[$rede][1]; $titulo = curto($a['addr']).' · nao crypto análises'; $id = (int)$a['id'];
$ativo = in_array($a['estado'], ['pendente', 'a_recolher'], true);
$abas = ['contrapartes' => 'Contrapartes', 'recorrentes' => 'Recorrentes', 'movimentos' => 'Movimentos'] + ($a['fam'] === 'btc' ? ['conjunto' => 'Mesma entidade'] : ['tokens' => 'Tokens']) + ['atividade' => 'Atividade', 'provas' => 'Provas'];
$aba = isset($abas[$_GET['aba'] ?? '']) ? $_GET['aba'] : 'contrapartes'; $pag = max(1, (int)($_GET['pag'] ?? 1)); $por = 50; $ini = ($pag - 1) * $por;
$cat = (string)($_GET['cat'] ?? ''); if ($cat !== 'sancao' && !isset(CATEGORIAS[$cat])) $cat = '';
$todos = !empty($_GET['todos']); $so = (string)($_GET['com'] ?? '');
$arg = array_filter(['id' => $id, 'aba' => $aba, 'cat' => $cat, 'todos' => $todos ? 1 : null, 'com' => $so]);
$px = linha('SELECT usd,dia FROM precos WHERE preco_id=? AND dia>=? ORDER BY dia DESC LIMIT 1', [REDES[$rede][2], gmdate('Y-m-d', time() - 2 * 86400)]);
$so_moeda = $rede === TRON ? "contrato='".USDT_TRON."'" : "tipo<>'token'"; // na Tron o dinheiro anda em USDT
$t = linha("SELECT TOTAL(CASE WHEN dir='in' THEN usd END) r, TOTAL(CASE WHEN dir='out' THEN usd END) v, somadec(CASE WHEN dir='in' AND $so_moeda THEN qtd END) rn, somadec(CASE WHEN dir='out' AND $so_moeda THEN qtd END) vn, COUNT(*) n FROM movimentos WHERE end_id=? AND falhou=0", [$id]);
if (!$t['n']) $t = ['r' => null, 'v' => null, 'rn' => null, 'vn' => null]; // nada lido: '–', não zero
$tron = $rede === TRON; $irmaos = $a['fam'] === 'evm' ? linhas('SELECT id,rede FROM enderecos WHERE addr=? AND fam=? AND id IN '.meus_ends().' ORDER BY rede', [$a['addr'], 'evm']) : [];
$conta = $a['fam'] === 'btc' ? (int)valor('SELECT COUNT(DISTINCT addr) FROM cogastos WHERE end_id=?', [$id]) : (int)valor('SELECT COUNT(*) FROM tokens WHERE end_id=?', [$id]);
?>
<section class="cab"><div><p class="sub"><?php if ($caso) echo '<a href="'.url('caso', ['caso' => $cid]).'">Processo '.e($caso['ref']).'</a>'; if (count($irmaos) > 1) foreach ($irmaos as $x) echo '<a href="'.url('ver', ['id' => $x['id']]).'"'.($x['id'] == $id ? ' aria-current="page"' : '').'>'.e(REDES[$x['rede']][0]).'</a> '; else echo e(REDES[$rede][0]); ?></p>
<h1 class="mono"><?= e($a['addr']) ?></h1></div>
<div class="acoes"><button class="leve" data-copiar="<?= e($a['addr']) ?>">Copiar</button><a class="leve" href="<?= e(link_end($rede, $a['addr'])) ?>" target="_blank" rel="noreferrer noopener">Explorador</a><a class="leve" href="<?= url('csv', ['id' => $id]) ?>">Exportar CSV</a>
<?php if ($cs = linhas("SELECT id,ref,titulo FROM casos WHERE estado='aberto' AND user_id=".dono()." AND id NOT IN (SELECT caso_id FROM caso_enderecos WHERE end_id=?) ORDER BY id DESC", [$id])) { ?><form method="post" class="juntar" action="<?= url('acao', ['id' => $id]) ?>"><?= campo_csrf() ?><input type="hidden" name="acao" value="juntar"><select name="novo_caso" aria-label="Processo"><?php foreach ($cs as $x) echo '<option value="'.$x['id'].'">'.e(mb_strimwidth($x['ref'].' '.$x['titulo'], 0, 40, '…')).'</option>'; ?></select><button class="leve">Juntar ao processo</button></form><?php } ?>
<?php if ($vg = linha('SELECT * FROM vigias WHERE end_id=? AND user_id=? AND ativa=1', [$id, dono()])) echo '<a class="leve" href="'.url('vigilancia', ['v' => $vg['id']]).'"><span class="ponto">Em vigilância</span></a>'; else echo '<form method="post" action="'.url('vigiar').'">'.campo_csrf().'<input type="hidden" name="acao" value="nova"><input type="hidden" name="endereco" value="'.e($a['addr']).'"><input type="hidden" name="rede" value="'.$rede.'"><input type="hidden" name="intervalo" value="'.($a['fam'] === 'evm' ? 15 : 5).'"><input type="hidden" name="ficha" value="'.$id.'"><button class="leve">Vigiar</button></form>'; ?>
<form method="post" action="<?= url('acao', ['id' => $id]) ?>" data-confirmar="Apagar esta análise, a nota e a vigilância? As etiquetas mantêm-se."><?= campo_csrf() ?><input type="hidden" name="acao" value="apagar"><button class="leve t2">Apagar</button></form>
<form method="post" action="<?= url('acao', ['id' => $id]) ?>"><?= campo_csrf() ?><button name="acao" value="atualizar"<?= $ativo ? ' disabled' : '' ?>><?= $a['estado'] === 'erro' ? 'Tentar de novo' : 'Atualizar' ?></button></form></div></section>

<?php if ($ativo) { ?><p class="aviso" data-tick="<?= $id ?>" role="status">A recolher transações: <b data-lidas><?= n_int($a['tx_lidas']) ?></b><?= $a['tx_total'] !== null ? ' de '.n_int(min($a['tx_total'], $a['limite'])) : '' ?>. <span data-aviso><?= e($a['aviso']) ?></span></p><?php }
elseif ($a['estado'] === 'erro') echo '<p class="aviso erro">A recolha parou. '.e($a['aviso']).'</p>';
elseif ($a['aviso']) echo '<p class="aviso erro">'.e($a['aviso']).'</p>';
if ($a['estado'] === 'pronto' && !$a['completo']) { ?><form method="post" class="aviso erro linha" action="<?= url('acao', ['id' => $id]) ?>"><?= campo_csrf() ?><span><b>Análise parcial.</b> Foram lidas as <?= n_int($a['tx_lidas']) ?> transações mais recentes<?= $a['tx_total'] !== null ? ' de '.n_int($a['tx_total']) : '' ?>. Totais e contrapartes referem-se só a essas.</span><button class="leve" name="acao" value="mais">Ler mais 2000</button></form><?php } ?>

<dl class="nums"><div><dt>Saldo atual<dd><?= $tron && $a['usdt'] !== null ? saldo($a) : n_qtd($a['saldo']).' '.e($moeda).'<small>'.($px && $a['saldo'] !== null ? n_usd($a['saldo'] * $px['usd']) : 'sem preço atual').'</small>' ?></div>
<div><dt>Recebido<dd><?= n_qtd($t['n'] ?? 0 ? $t['rn'] ?? '0' : null).' '.($tron ? 'USDT' : e($moeda)) ?><small><?= n_usd($t['r']) ?> à data<?= $tron ? ', com TRX' : ($rede ? ', com tokens' : '') ?></small></div>
<div><dt>Enviado<dd><?= n_qtd($t['n'] ?? 0 ? $t['vn'] ?? '0' : null).' '.($tron ? 'USDT' : e($moeda)) ?><small><?= n_usd($t['v']) ?> à data<?= $tron ? ', com TRX' : ($rede ? ', com tokens' : '') ?></small></div>
<div><dt>Transações<dd><?= n_int($a['tx_total'] ?? $a['tx_lidas']).($a['tx_total'] === null && !$a['completo'] ? '+' : '') ?><small><?= n_int($a['tx_lidas']) ?> lidas</small></div>
<div><dt>Primeira atividade<dd><?= data($a['primeira'], false) ?><small><?= $a['primeira'] ? substr($a['primeira'], 11, 5).' UTC' : 'desconhecida' ?></small></div>
<div><dt>Última atividade<dd><?= data($a['ultima'], false) ?><small><?= $a['ultima'] ? substr($a['ultima'], 11, 5).' UTC' : '–' ?></small></div></dl>

<div class="duas"><section><h2>Sinais</h2><?php $s = sinais($a);
if (!$s) echo '<p class="vazio">Sem ligações diretas a endereços sancionados ou etiquetados'.($ativo ? ' até agora' : '').'. Não significa que os fundos sejam limpos: só se verificam ligações diretas e endereços já conhecidos.</p>';
else { echo '<ul class="sinais">'; foreach ($s as [$g, $x, $y, $c]) echo '<li class="g'.$g.'"><b>'.e($x).'</b><span>'.e($y).'</span>'.($c ? '<a href="'.e(url('ver', ['id' => $id, 'cat' => $c, 'todos' => 1])).'">Ver quais</a>' : '').'</li>'; echo '</ul>'; } ?></section>
<section><form method="post" class="form" action="<?= url('acao', ['id' => $id]) ?>"><?= campo_csrf() ?><div class="cab-sec"><h2 id="t-nota">Nota</h2><button class="leve" name="acao" value="nota">Guardar nota</button></div><textarea name="nota" rows="2" aria-labelledby="t-nota"><?= e(valor('SELECT nota FROM meus_enderecos WHERE user_id=? AND end_id=?', [dono(), $id])) ?></textarea></form>
<form method="post" class="form sep" action="<?= url('etiquetas') ?>"><?= campo_csrf() ?><div class="cab-sec"><h2>Etiqueta</h2><button class="leve">Guardar etiqueta</button></div><input type="hidden" name="voltar" value="<?= $id ?>"><?= $caso ? '<input type="hidden" name="caso" value="'.$cid.'">' : '' ?><input type="hidden" name="endereco" value="<?= e($a['addr']) ?>">
<div class="linha"><label>Nome<input name="nome" maxlength="120" required></label><label>Categoria<select name="cat"><?php foreach (CATEGORIAS as $k => $x) echo "<option value=\"$k\"".($k === 'pessoa' ? ' selected' : '').'>'.e($x[0]).'</option>'; ?></select></label></div></form></section></div>

<nav class="abas"><?php foreach ($abas as $k => $x) echo '<a href="'.url('ver', ['id' => $id, 'aba' => $k]).'"'.($k === $aba ? ' aria-current="page"' : '').">$x".(in_array($k, ['conjunto', 'tokens']) ? ' <small>'.n_int($conta).'</small>' : '').'</a>'; ?></nav>
<?php
$filtro = "m.end_id=?"; $val = [$id];
if (!$todos) $filtro .= " AND m.pos=1 AND m.falhou=0 AND (m.tipo<>'token' OR m.preco_id IS NOT NULL)";
if ($cat === 'sancao') $filtro .= ' AND m.outro IN (SELECT addr FROM sancoes)';
elseif ($cat) { $filtro .= ' AND m.outro IN (SELECT addr FROM etiquetas WHERE fam=? AND cat=?)'; array_push($val, $a['fam'], $cat); }
if ($so !== '') { $filtro .= ' AND m.outro=?'; $val[] = $so; }

if ($aba === 'contrapartes' || $aba === 'movimentos') {
    echo '<div class="filtros">';
    if ($cat || $so) echo '<span>Filtro: '.e($cat === 'sancao' ? 'sancionados' : ($cat ? CATEGORIAS[$cat][0] : curto($so))).'</span><a href="'.url('ver', ['id' => $id, 'aba' => $aba]).'">Limpar</a>';
    elseif ($rede) echo '<span>'.($todos ? 'A mostrar tudo, incluindo tokens não verificados, valores a zero e transações falhadas.' : 'Ocultos: tokens não verificados, valores a zero e transações falhadas.').'</span><a href="'.url('ver', ['id' => $id, 'aba' => $aba] + ($todos ? [] : ['todos' => 1])).'">'.($todos ? 'Ocultar' : 'Mostrar tudo').'</a>';
    else echo '<span>Em transações com várias entradas, o valor é repartido em proporção. Os envios podem incluir troco devolvido ao próprio titular.</span>';
    echo '</div>';
}
if ($aba === 'contrapartes') {
    $base = "FROM movimentos m WHERE $filtro AND m.dir<>'self'";
    $total = (int)valor("SELECT COUNT(*) FROM (SELECT 1 $base GROUP BY m.outro,m.ativo,m.contrato) z", $val);
    $l = linhas("SELECT m.outro,m.ativo,m.contrato,MAX(m.preco_id) pid,somadec(CASE WHEN m.dir='in' THEN m.qtd END) r,somadec(CASE WHEN m.dir='out' THEN m.qtd END) v,SUM(CASE WHEN m.dir='in' THEN m.usd END) ru,SUM(CASE WHEN m.dir='out' THEN m.usd END) vu,
        COUNT(DISTINCT m.txid) n,MIN(m.quando) a,MAX(m.quando) b,MIN(m.troco) tr $base GROUP BY m.outro,m.ativo,m.contrato ORDER BY SUM(m.usd) DESC,n DESC,m.outro,m.contrato LIMIT $por OFFSET $ini", $val);
    $i = identificar($a['fam'], array_column($l, 'outro'));
    if (!$l) echo '<p class="vazio">Sem contrapartes para mostrar.</p>'; else { ?>
<div class="tab"><table><thead><tr><th>Contraparte<th>Identificação<th><th>Ativo<th class="n">Recebido de<th class="n">Enviado para<th class="n">Trans.<th>Primeira<th>Última</thead><tbody><?php
    foreach ($l as $x) echo '<tr>'.celula_outro($a, $x['outro'], $i).'<td>'.ativo($x, $x['pid']).($x['tr'] ? ' <span class="marca-e">possível troco</span>' : '')
        .'<td class="n">'.par($x['r'], $x['ru']).'<td class="n">'.par($x['v'], $x['vu']).'<td class="n"><a href="'.e(url('ver', ['id' => $id, 'aba' => 'movimentos', 'com' => $x['outro'], 'todos' => 1])).'">'.n_int($x['n']).'</a><td>'.data($x['a'], false).'<td>'.data($x['b'], false).'</tr>';
    echo '</tbody></table></div>'.paginas($total, $por, $pag, $arg); }
} elseif ($aba === 'movimentos') {
    $total = (int)valor("SELECT COUNT(*) FROM movimentos m WHERE $filtro", $val);
    $l = linhas("SELECT m.* FROM movimentos m WHERE $filtro ORDER BY m.quando DESC,m.id DESC LIMIT $por OFFSET $ini", $val); $i = identificar($a['fam'], array_column($l, 'outro')); $on = onde_assinaladas(array_column($l, 'txid'));
    if (!$l) echo '<p class="vazio">Sem movimentos para mostrar.</p>'; else { ?>
<div class="tab"><table><thead><tr><th>Data (UTC)<th>Sentido<th>Contraparte<th>Identificação<th><th>Ativo<th class="n">Valor<th>Transação</thead><tbody><?php
    foreach ($l as $x) echo '<tr'.($x['falhou'] ? ' class="falhou"' : '').'><td>'.data($x['quando']).'<td>'.['in' => 'Recebido', 'out' => 'Enviado', 'self' => 'Próprio'][$x['dir']].($x['falhou'] ? ' <span class="marca-e g1">falhou</span>' : '')
        .celula_outro($a, $x['outro'], $i).'<td>'.ativo($x, $x['preco_id']).($x['coinjoin'] ? ' <span class="marca-e g1">CoinJoin</span>' : '').($x['troco'] ? ' <span class="marca-e">possível troco</span>' : '')
        .'<td class="n">'.par($x['qtd'], $x['usd']).'<td><a class="mono" href="'.e(link_tx($rede, $x['txid'])).'" target="_blank" rel="noreferrer noopener" title="'.e($x['txid']).'">'.e(substr($x['txid'], 0, 12)).'…</a>'.marcador($on, $rede, $x['txid'], $id).'</tr>';
    echo '</tbody></table></div>'.paginas($total, $por, $pag, $arg); }
} elseif ($aba === 'conjunto') {
    $l = linhas("SELECT c.addr outro,COUNT(*) n FROM cogastos c WHERE c.end_id=? GROUP BY c.addr ORDER BY n DESC,c.addr LIMIT $por OFFSET $ini", [$id]); $i = identificar('btc', array_column($l, 'outro'));
    echo '<div class="filtros"><span>Endereços que assinaram transações em conjunto com este. Indica provável controlo pela mesma entidade, mas não é prova. As transações CoinJoin estão excluídas.</span></div>';
    if (!$l) echo '<p class="vazio">Nenhum endereço assinou em conjunto com este.</p>'; else {
        echo '<div class="tab"><table><thead><tr><th>Endereço<th>Identificação<th><th class="n">Transações em conjunto</thead><tbody>';
        foreach ($l as $x) echo '<tr>'.celula_outro($a, $x['outro'], $i).'<td class="n">'.n_int($x['n']).'</tr>';
        echo '</tbody></table></div>'.paginas($conta, $por, $pag, $arg); }
} elseif ($aba === 'recorrentes') {
    $l = recorrencias([$id]); echo '<div class="filtros"><span>'.e(NOTA_RECORRENCIAS).(!$a['completo'] ? ' <b>Análise parcial: podem faltar repetições mais antigas.</b>' : '').'</span></div>';
    echo $l ? tabela_recorrencias($l, [$id => $a], false) : '<p class="vazio">Nenhuma contraparte se repete três ou mais vezes no mesmo sentido.</p>';
} elseif ($aba === 'atividade') require __DIR__.'/v_atividade.php';
elseif ($aba === 'provas') {
    $tp = (int)valor('SELECT COUNT(*) FROM provas WHERE end_id=?', [$id]); $l = linhas("SELECT id,quando,url,bytes,sha256 FROM provas WHERE end_id=? ORDER BY id DESC LIMIT $por OFFSET $ini", [$id]);
    echo '<div class="filtros linha"><span>Respostas das fontes, guardadas tal como foram recebidas. A chave da API é omitida da origem.</span><form method="post" action="'.url('acao', ['id' => $id]).'">'.campo_csrf().'<button class="leve" name="acao" value="refazer"'.($ativo ? ' disabled' : '').'>Recolher de novo</button></form></div>';
    if (!$l) echo '<p class="vazio">Sem originais guardados. Esta análise é anterior à versão 0.3.0; use "Recolher de novo".</p>'; else {
        echo '<div class="tab"><table><thead><tr><th class="n">N.º<th>Recolhido em (UTC)<th>Origem<th class="n">Tamanho<th>SHA-256</thead><tbody>';
        foreach ($l as $x) echo '<tr><td class="n">'.$x['id'].'<td>'.e($x['quando']).'<td class="mono quebra">'.e($x['url']).'<td class="n">'.n_int(max(1, $x['bytes'] / 1024)).' KB<td class="mono quebra">'.$x['sha256'].'</tr>';
        echo '</tbody></table></div>'.paginas($tp, $por, $pag, $arg); }
} else {
    $l = linhas('SELECT * FROM tokens WHERE end_id=? ORDER BY simbolo LIMIT 500', [$id]);
    usort($l, fn($x, $y) => isset(TOKENS[$rede][$y['contrato']]) <=> isset(TOKENS[$rede][$x['contrato']]));
    if (!$l) echo '<p class="vazio">'.($tron || def('evm_fonte', 'blockscout') === 'blockscout' ? 'Sem tokens nesta carteira.' : 'O saldo de tokens só está disponível com a Blockscout como fonte.').'</p>'; else {
        echo '<div class="tab"><table><thead><tr><th>Token<th>Nome<th>Contrato<th class="n">Saldo</thead><tbody>';
        foreach ($l as $x) echo '<tr><td>'.ativo(['ativo' => $x['simbolo'], 'contrato' => $x['contrato']], TOKENS[$rede][$x['contrato']] ?? null).'<td>'.e($x['nome']).'<td><a class="mono" href="'.e(link_end($rede, $x['contrato'])).'" target="_blank" rel="noreferrer noopener">'.e($x['contrato']).'</a><td class="n">'.n_qtd($x['qtd']).'</tr>';
        echo '</tbody></table></div>'; }
} ?>
