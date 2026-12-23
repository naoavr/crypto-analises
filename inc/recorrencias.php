<?php
defined('IDDCHAIN') or exit;

/* Movimentos recorrentes: contrapartes com três ou mais transações no mesmo sentido, e o ritmo e o valor com que se repetem. */

function mediana(array $v): float { sort($v); $n = count($v); return $n ? ($n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2) : 0.0; }
/** Parte dos valores que fica a menos de $tol (relativa) da mediana. */
function concentra(array $v, float $med, float $tol, float $min = 0): float { return $v ? count(array_filter($v, fn($x) => abs($x - $med) <= max($med * $tol, $min))) / count($v) : 0; }

function cadencia(float $d): string {
    foreach ([['Várias por dia', 0, .7], ['Diária', .7, 1.4], ['Semanal', 6, 8.1], ['Quinzenal', 13, 17], ['Mensal', 27, 34], ['Bimestral', 57, 65], ['Trimestral', 85, 97], ['Semestral', 175, 190], ['Anual', 355, 375]] as [$n, $a, $b]) if ($d >= $a && $d < $b) return $n;
    return 'A cada '.n_int(max(2, round($d))).' dias';
}

/** $ends: ids de endereços analisados. Regulares primeiro, depois por número de transações. */
function recorrencias(array $ends, int $max = 200): array {
    if (!$ends) return [];
    $in = implode(',', array_map('intval', $ends)); $r = [];
    $base = "FROM movimentos m WHERE m.pos=1 AND m.falhou=0 AND m.coinjoin=0 AND m.troco=0 AND m.dir<>'self' AND m.preco_id IS NOT NULL AND m.outro NOT IN ('coinbase','desconhecido','outros','')";
    foreach (linhas("SELECT m.end_id, m.outro, m.dir, m.ativo, m.contrato, COUNT(DISTINCT m.txid) n $base AND m.end_id IN ($in) GROUP BY 1,2,3,4,5 HAVING n>=3 ORDER BY n DESC LIMIT 600") as $g) {
        $l = linhas("SELECT m.quando, SUM(CAST(m.qtd AS REAL)) q, SUM(m.usd) u $base AND m.end_id=? AND m.outro=? AND m.dir=? AND m.ativo=? AND m.contrato=? GROUP BY m.txid ORDER BY m.quando DESC LIMIT 1000", [$g['end_id'], $g['outro'], $g['dir'], $g['ativo'], $g['contrato']]);
        $l = array_reverse($l); $t = array_map(fn($x) => strtotime($x['quando'].' UTC'), $l); $gap = [];
        for ($i = 1; $i < count($t); $i++) $gap[] = ($t[$i] - $t[$i - 1]) / 86400;
        $md = mediana($gap); $q = array_column($l, 'q'); $u = array_filter(array_column($l, 'u'), fn($x) => $x !== null); $mq = mediana($q); $mu = mediana($u);
        // regular: pelo menos quatro transações, com 70% dos intervalos a 25% (ou um dia) da mediana
        $reg = count($l) >= 4 && $md >= .7 && concentra($gap, $md, .25, $md >= 5 ? 1.5 : .3) >= .7;
        $fixo = concentra($q, $mq, .02) >= .7 ? 'ativo' : (count($u) >= 3 && concentra($u, $mu, .05) >= .7 ? 'usd' : '');
        $prox = $reg ? end($t) + (int)($md * 86400) : null; $fim = $reg && time() > end($t) + 2.5 * $md * 86400;
        $r[] = $g + ['regular' => $reg, 'dias' => $md, 'cadencia' => $reg ? cadencia($md) : '', 'fixo' => $fixo, 'med_q' => number_format($mq, 18, '.', ''), 'med_u' => $u ? $mu : null, 'total' => $u ? array_sum($u) : null,
            'a' => $l[0]['quando'], 'b' => end($l)['quando'], 'prox' => $prox && !$fim ? gmdate('Y-m-d', $prox) : null, 'parou' => $fim, 'marcas' => $t];
    }
    usort($r, fn($x, $y) => [$y['regular'], (bool)$y['fixo'], $y['n'], $y['total']] <=> [$x['regular'], (bool)$x['fixo'], $x['n'], $x['total']]);
    return array_slice($r, 0, $max);
}

/** Linha do tempo mínima: um traço por transação, entre a primeira e a última data da tabela. */
function linha_tempo(array $marcas, int $ini, int $fim): string {
    $h = '<svg class="ritmo" viewBox="0 0 220 22" role="img" aria-label="'.count($marcas).' transações no tempo"><path class="eixo" d="M0 11H220"/><path class="m" d="';
    $v = []; foreach ($marcas as $t) $v[(string)round(2 + 216 * ($t - $ini) / max(1, $fim - $ini), 1)] = 1;
    foreach (array_keys($v) as $x) $h .= "M$x 4V18";
    return $h.'"/></svg>';
}

function tabela_recorrencias(array $l, array $a_por_id, bool $caso, int $lim = 200, bool $papel = false): string {
    $ini = PHP_INT_MAX; $fim = 0; $por = ['btc' => [], 'evm' => []];
    foreach ($l as $x) { $ini = min($ini, $x['marcas'][0]); $fim = max($fim, end($x['marcas'])); $por[$a_por_id[$x['end_id']]['fam']][] = $x['outro']; }
    $id = ['btc' => identificar('btc', $por['btc']), 'evm' => identificar('evm', $por['evm'])];
    $h = '<div class="tab"><table><thead><tr>'.($caso ? '<th>Endereço do processo' : '').'<th>Sentido<th>Contraparte<th>Identificação<th>Ritmo'.($papel ? '' : '<th>No tempo').'<th class="n">Trans.<th class="n">Valor habitual<th class="n">Total (USD)<th>Período</thead><tbody>';
    foreach (array_slice($l, 0, $lim) as $x) {
        $e = $a_por_id[$x['end_id']];
        $h .= '<tr>'.($caso ? '<td'.($papel ? ' class="quebra"' : '').'><a class="mono" href="'.url('ver', ['id' => $x['end_id'], 'aba' => 'recorrentes']).'" title="'.e($e['addr']).'">'.e($papel ? $e['addr'] : curto($e['addr'])).'</a>' : '').'<td>'.($x['dir'] === 'out' ? '<span class="sai">Envia</span>' : '<span class="entra">Recebe</span>')
            .'<td'.($papel ? ' class="quebra"' : '').'><a class="mono" href="'.e(url('ver', ['id' => $x['end_id'], 'aba' => 'movimentos', 'com' => $x['outro'], 'todos' => 1])).'" title="'.e($x['outro']).'">'.e($papel ? $x['outro'] : curto($x['outro'])).'</a><td>'.(marcas($id[$e['fam']][$x['outro']] ?? []) ?: '–')
            .'<td>'.($x['regular'] ? '<b>'.e($x['cadencia']).'</b><small>'.($x['parou'] ? 'parou depois de '.data($x['b'], false) : 'próxima prevista: '.$x['prox']).'</small>' : 'Irregular').($papel ? '' : '<td>'.linha_tempo($x['marcas'], $ini, $fim)).'<td class="n">'.n_int($x['n'])
            .'<td class="n">'.n_qtd(arredondar($x['med_q'])).' '.e($x['ativo']).'<small>'.['ativo' => 'quase sempre igual', 'usd' => 'sempre perto de '.n_usd($x['med_u']), '' => 'varia'][$x['fixo']].'</small><td class="n">'.n_usd($x['total']).'<td>'.data($x['a'], false).'<br>'.data($x['b'], false).'</tr>';
    }
    return $h.'</tbody></table></div>';
}
const NOTA_RECORRENCIAS = 'Contrapartes com três ou mais transações no mesmo sentido. "Regular" exige pelo menos quatro, com intervalos semelhantes. Um ritmo fixo pode ser salário, renda, comissão ou pagamento automático: a causa tem de ser apurada por outros meios. Trocos e CoinJoin ficam de fora.';
