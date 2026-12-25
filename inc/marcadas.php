<?php
defined('IDDCHAIN') or exit;

/* Transações assinaladas: o analista associa uma transação a um processo, com motivo e nota. Os dados essenciais ficam copiados, para não dependerem da análise. */

const MOTIVOS_TX = ['relevante' => 'Relevante', 'vitima' => 'Pagamento da vítima', 'suspeito' => 'Pagamento suspeito', 'divisao' => 'Divisão de fundos', 'mistura' => 'Passagem por mixer', 'saida' => 'Saída para exchange', 'chave' => 'Transação-chave', 'afastada' => 'Analisada e afastada'];

/** Resumo de uma transação: procura nas análises, depois nos alertas e, na Bitcoin, na própria rede. Null se não for encontrada. */
function dados_tx(string $txid, ?int $rede = null, int $end = 0, bool $fora = true): ?array {
    foreach ($end ? [$end, 0] : [0] as $so) {
        $l = linhas("SELECT e.rede, e.addr, m.end_id, m.dir, m.ativo, m.contrato, MAX(m.preco_id) pid, somadec(m.qtd) qtd, SUM(m.usd) usd, MIN(m.quando) quando, COUNT(DISTINCT m.outro) n FROM movimentos m JOIN enderecos e ON e.id=m.end_id
            WHERE m.txid=? AND m.pos=1 AND m.end_id IN ".meus_ends()."".($rede !== null ? ' AND e.rede='.$rede : '').($so ? ' AND m.end_id='.$so : '').' GROUP BY m.end_id, m.dir, m.ativo, m.contrato', [$txid]);
        if (!$l) continue;
        usort($l, fn($a, $b) => [$b['dir'] !== 'self', $b['pid'] !== null, (float)$b['usd']] <=> [$a['dir'] !== 'self', $a['pid'] !== null, (float)$a['usd']]); $m = $l[0];
        $m['outro'] = (string)valor('SELECT outro FROM movimentos WHERE end_id=? AND txid=? AND dir=? AND contrato=? ORDER BY CAST(qtd AS REAL) DESC LIMIT 1', [$m['end_id'], $txid, $m['dir'], $m['contrato']]);
        return ['conf' => 1] + $m;
    }
    $a = linha('SELECT a.*, e.rede, e.addr, v.end_id FROM alertas a JOIN vigias v ON v.id=a.vigia_id JOIN enderecos e ON e.id=v.end_id WHERE v.user_id='.dono().' AND a.txid=?'.($rede !== null ? ' AND e.rede='.$rede : '').' ORDER BY v.end_id='.$end.' DESC, a.usd DESC LIMIT 1', [$txid]);
    if ($a) { $o = explode(' ', $a['outros']); return ['outro' => $o[0], 'n' => count($o), 'conf' => $a['estado'] === 'confirmada' ? 1 : 0] + $a; }
    if (!$fora || !preg_match('/^[0-9a-f]{64}$/', $txid)) return null;
    if (!rede_ativa(0)) return null;
    $t = null; foreach (preg_split('/[\s,]+/', trim(def('esplora', 'https://blockstream.info/api, https://mempool.space/api'))) as $f) try { $t = obter_json(rtrim($f, '/').'/tx/'.$txid); break; } catch (RuntimeException) {}
    if (!isset($t['vin'], $t['vout'])) return null;
    $de = []; foreach ($t['vin'] as $i) if ($x = $i['prevout']['scriptpubkey_address'] ?? '') $de[$x] = ($de[$x] ?? 0) + $i['prevout']['value'];
    $para = []; foreach ($t['vout'] as $o) if (($x = $o['scriptpubkey_address'] ?? '') && !isset($de[$x])) $para[$x] = ($para[$x] ?? 0) + $o['value'];
    if (!$de || !$para) return null;
    arsort($de); arsort($para); $ok = !empty($t['status']['confirmed']); $qtd = sat(array_sum($para)); $dia = $ok ? gmdate('Y-m-d', $t['status']['block_time']) : null;
    $px = $dia && $dia < gmdate('Y-m-d') ? valor("SELECT usd FROM precos WHERE preco_id='bitcoin' AND dia=?", [$dia]) : preco_atual('bitcoin'); // sem preço do dia guardado, fica por preencher até a análise o obter
    return ['rede' => 0, 'addr' => (string)array_key_first($de), 'end_id' => 0, 'dir' => 'out', 'ativo' => 'BTC', 'qtd' => $qtd, 'usd' => $px === null || $px === false ? null : round((float)$qtd * $px, 2), 'quando' => $ok ? gmdate('Y-m-d H:i:s', $t['status']['block_time']) : agora(), 'outro' => (string)array_key_first($para), 'n' => count($para), 'conf' => $ok ? 1 : 0];
}

function assinalar(int $caso, string $txid, array $d, string $motivo, string $nota): bool {
    $nova = !valor('SELECT 1 FROM caso_tx WHERE caso_id=? AND rede=? AND txid=?', [$caso, $d['rede'], $txid]);
    q('INSERT INTO caso_tx (caso_id,rede,txid,quando,dir,addr,outro,n,ativo,qtd,usd,conf,motivo,nota,quem,criado) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(caso_id,rede,txid) DO UPDATE SET motivo=excluded.motivo, nota=excluded.nota',
        [$caso, $d['rede'], $txid, $d['quando'], $d['dir'], $d['addr'], $d['outro'], $d['n'], $d['ativo'], $d['qtd'], $d['usd'], $d['conf'], isset(MOTIVOS_TX[$motivo]) ? $motivo : 'relevante', mb_substr(trim($nota), 0, 4000), $_SESSION['nome'] ?? '', agora()]);
    return $nova;
}

/** Transações assinaladas de um processo, por data. Completa as que ainda estavam por confirmar ou sem valor em USD. */
function assinaladas(int $caso): array {
    foreach (linhas('SELECT * FROM caso_tx WHERE caso_id=? AND (conf=0 OR usd IS NULL)', [$caso]) as $x) {
        $e = (int)valor('SELECT id FROM enderecos WHERE rede=? AND addr=?', [$x['rede'], $x['addr']]);
        $d = dados_tx($x['txid'], (int)$x['rede'], $e, false);
        if ($d && $d['addr'] === $x['addr'] && $d['dir'] === $x['dir'] && $d['ativo'] === $x['ativo'] && $d['conf']) q('UPDATE caso_tx SET conf=1, quando=?, usd=COALESCE(?,usd) WHERE id=?', [$d['quando'], $d['usd'], $x['id']]);
    }
    return linhas('SELECT * FROM caso_tx WHERE caso_id=? ORDER BY quando, id', [$caso]);
}

/** Processos em que cada transação está assinalada: [rede|txid => [linhas]]. */
function onde_assinaladas(array $txids): array {
    $r = []; $txids = array_values(array_unique($txids));
    foreach (array_chunk($txids, 400) as $l)
        foreach (linhas('SELECT t.*, c.ref FROM caso_tx t JOIN casos c ON c.id=t.caso_id WHERE c.user_id='.dono().' AND t.txid IN ('.implode(',', array_fill(0, count($l), '?')).') ORDER BY t.id', $l) as $x) $r[$x['rede'].'|'.$x['txid']][] = $x;
    return $r;
}
function marcador(array $onde, int $rede, string $txid, int $end = 0): string {
    $h = '';
    foreach ($onde["$rede|$txid"] ?? [] as $x) $h .= '<a class="marca-e assinalada" href="'.url('caso', ['caso' => $x['caso_id'], 'aba' => 'transacoes']).'" title="'.e(MOTIVOS_TX[$x['motivo']].($x['nota'] !== '' ? ': '.$x['nota'] : '')).'">★ '.e(mb_strimwidth($x['ref'], 0, 22, '…')).'</a> ';
    return '<div class="assinalar">'.$h.'<button type="button" class="ligacao" data-assinalar="'.e($txid).'" data-rede="'.$rede.'" data-end="'.$end.'">'.($h ? 'Outro processo' : 'Assinalar').'</button></div>';
}

function tabela_assinaladas(array $l, int $caso, bool $papel = false): string {
    $por = ['btc' => [], 'evm' => []]; foreach ($l as $x) array_push($por[$x['rede'] ? 'evm' : 'btc'], $x['addr'], $x['outro']);
    $i = ['btc' => identificar('btc', $por['btc']), 'evm' => identificar('evm', $por['evm'])];
    $h = '<div class="tab"><table class="assinaladas"><thead><tr><th>Data (UTC)<th>De<th>Para<th class="n">Valor<th>Motivo e nota<th>Transação'.($papel ? '' : '<th>').'</thead><tbody>';
    foreach ($l as $x) {
        $f = $x['rede'] ? 'evm' : 'btc'; $id = $x['rede'] ? null : 0;
        $lado = function (string $a, int $mais) use ($i, $f, $papel) { return '<span class="mono'.($papel ? ' quebra' : '').'" title="'.e($a).'">'.e($papel ? $a : curto($a)).'</span>'.($mais > 0 ? ' e mais '.$mais : '').(($m = marcas($i[$f][$a] ?? [])) !== '' ? '<small>'.$m.'</small>' : ''); };
        $eu = $lado($x['addr'], 0); $ele = $lado($x['outro'], $x['n'] - 1);
        $h .= '<tr'.($x['motivo'] === 'afastada' ? ' class="falhou"' : '').'><td>'.data($x['quando']).($x['conf'] ? '' : '<small>por confirmar</small>').'<td>'.($x['dir'] === 'in' ? $ele : $eu).'<td>'.($x['dir'] === 'in' ? $eu : $ele).'<td class="n">'.n_qtd($x['qtd']).' '.e($x['ativo']).'<small>'.n_usd($x['usd']).'</small><td class="quebra nota-tx"><b>'.e(MOTIVOS_TX[$x['motivo']]).'</b>'.($x['nota'] !== '' ? '<small>'.nl2br(e($x['nota'])).'</small>' : '').'<small class="t3">'.e($x['quem']).', '.data($x['criado']).'</small>'
            .'<td><a class="mono'.($papel ? ' quebra' : '').'" href="'.e(link_tx((int)$x['rede'], $x['txid'])).'" target="_blank" rel="noreferrer noopener" title="'.e($x['txid']).'">'.e($papel ? $x['txid'] : substr($x['txid'], 0, 12).'…').'</a><small>'.e(REDES[$x['rede']][0]).'</small>'
            .($papel ? '' : '<td class="acoes pilha"><button type="button" class="leve" data-assinalar="'.e($x['txid']).'" data-rede="'.$x['rede'].'" data-end="0" data-caso="'.$caso.'" data-motivo="'.e($x['motivo']).'" data-nota="'.e($x['nota']).'">Editar</button><form method="post" action="'.url('caso_acao').'" data-confirmar="Retirar esta transação do processo?">'.campo_csrf().'<input type="hidden" name="caso" value="'.$caso.'"><input type="hidden" name="tx" value="'.$x['id'].'"><button class="leve t2" name="acao" value="desassinalar">Retirar</button></form>').'</tr>';
    }
    return $h.'</tbody></table></div>';
}

/** Janela única para assinalar, usada em todas as listas. */
function janela_assinalar(?int $atual): string {
    $c = linhas("SELECT id,ref,titulo FROM casos WHERE estado='aberto' AND user_id=? ORDER BY id DESC", [dono()]); $o = '';
    foreach ($c as $x) $o .= '<option value="'.$x['id'].'"'.($x['id'] === $atual ? ' selected' : '').'>'.e(mb_strimwidth($x['ref'].' · '.$x['titulo'], 0, 60, '…')).'</option>';
    $m = ''; foreach (MOTIVOS_TX as $k => $t) $m .= '<option value="'.$k.'">'.$t.'</option>';
    return '<dialog id="janela-tx" aria-labelledby="t-tx"><form method="post" class="form" action="'.url('assinalar').'">'.campo_csrf().'<input type="hidden" name="rede"><input type="hidden" name="end"><input type="hidden" name="volta" value="'.e($_SERVER['QUERY_STRING'] ?? '').'"><div class="cab-sec"><h2 id="t-tx">Assinalar transação</h2><div class="acoes"><button type="button" class="leve" data-fecha>Cancelar</button><button>Assinalar</button></div></div>'
        .'<label>Transação (hash)<input name="txid" class="mono" autocomplete="off" spellcheck="false" required></label><label>Processo<select name="para_caso">'.$o.'<option value="novo"'.($c ? '' : ' selected').'>Criar um processo novo…</option></select></label>'
        .'<div class="linha" data-novo-caso'.($c ? ' hidden' : '').'><label>Título do processo novo<input name="titulo" maxlength="200"></label><label>N.º do processo<input name="ref" maxlength="60" placeholder="Automático"></label></div>'
        .'<label>Motivo<select name="motivo">'.$m.'</select></label><label>Nota<textarea name="nota" rows="3" maxlength="4000" placeholder="Porque é que esta transação interessa ao processo?"></textarea></label><label class="caixa" data-juntar><input type="checkbox" name="juntar" value="1" checked> Juntar também o endereço ao processo, para guardar as provas</label></form></dialog>';
}
function csv_assinaladas($f, int $caso): void {
    fwrite($f, "\xEF\xBB\xBF"); linha_csv($f, ['Data UTC', 'Rede', 'Transação', 'De', 'Para', 'Outros participantes', 'Ativo', 'Quantidade', 'USD à data', 'Confirmada', 'Motivo', 'Nota', 'Assinalada por', 'Assinalada em (UTC)']);
    foreach (assinaladas($caso) as $x) { [$de, $pa] = $x['dir'] === 'in' ? [$x['outro'], $x['addr']] : [$x['addr'], $x['outro']];
        linha_csv($f, [$x['quando'], REDES[$x['rede']][0], $x['txid'], $de, $pa, max(0, $x['n'] - 1), $x['ativo'], str_replace('.', ',', rtrim(rtrim($x['qtd'], '0'), '.')), $x['usd'] === null ? '' : number_format($x['usd'], 2, ',', ''), $x['conf'] ? 'sim' : 'não', MOTIVOS_TX[$x['motivo']], $x['nota'], $x['quem'], $x['criado']]); }
}
