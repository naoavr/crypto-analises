<?php
defined('IDDCHAIN') or exit;

/** Etiquetas e sanções para uma lista de endereços: [addr => ['sancao'=>?string,'etq'=>[linhas]]]. As próprias vêm primeiro. */
function identificar(string $fam, array $ends): array {
    $ends = array_values(array_unique(array_map('strval', $ends))); $r = [];
    foreach (array_chunk($ends, 500) as $l) {
        $i = implode(',', array_fill(0, count($l), '?'));
        foreach (linhas("SELECT * FROM etiquetas WHERE fam=? AND addr IN ($i) AND propria IN (0,".dono().") ORDER BY propria DESC", [$fam, ...$l]) as $x) $r[$x['addr']]['etq'][] = $x;
        foreach (linhas("SELECT * FROM sancoes WHERE addr IN ($i)", $l) as $x) { $r[$x['addr']]['sancao'] = $x['ativos']; $r[$x['addr']]['sancao_nome'] = $x['nome']; if (isset($r[$x['addr']]['etq'])) $r[$x['addr']]['etq'] = array_values(array_filter($r[$x['addr']]['etq'], fn($e) => $e['cat'] !== 'sancao_hist')); }
    }
    if ($fam === 'tron' && $ends) foreach (array_chunk($ends, 500) as $l) // congelados: só os que a própria pessoa analisou
        foreach (linhas('SELECT addr FROM enderecos WHERE rede='.TRON.' AND congelado=1 AND id IN '.meus_ends().' AND addr IN ('.implode(',', array_fill(0, count($l), '?')).')', $l) as $x)
            $r[$x['addr']]['etq'][] = ['nome' => 'USDT congelado', 'grupo' => null, 'cat' => 'bloqueado', 'propria' => 0, 'fonte' => 'contrato do USDT'];
    return $r;
}
/** O mesmo para linhas de várias redes: [família => [addr => …]]. $campos: onde estão os endereços em cada linha. */
function identificar_linhas(array $l, string ...$campos): array {
    $por = ['btc' => [], 'evm' => [], 'tron' => []];
    foreach ($l as $x) if (isset($x['rede']) || isset($x['fam'])) foreach ($campos as $c) $por[isset($x['rede']) ? fam_de($x['rede']) : $x['fam']][] = $x[$c];
    foreach ($por as $f => $v) $por[$f] = identificar($f, $v);
    return $por;
}

/** Factos observados, sem pontuação de risco. Cada um: [gravidade, título, explicação, filtro de categoria ou null]. */
function sinais(array $a): array {
    $s = []; $id = $a['id']; $eu = identificar($a['fam'], [$a['addr']])[$a['addr']] ?? [];
    if (isset($eu['sancao'])) $s[] = [2, 'Endereço sancionado'.($eu['sancao_nome'] !== '' ? ': '.$eu['sancao_nome'] : ''), 'Consta da lista OFAC de '.def('ofac_data').'.', null];
    if (!empty($a['congelado'])) $s[] = [2, 'USDT congelado pela Tether', 'O contrato do USDT tem este endereço na lista negra (consultado em '.data($a['atualizado'] ?? null).' UTC). O titular não consegue mover o USDT que aqui está.', null];
    foreach ($eu['etq'] ?? [] as $x) if ($x['fonte'] !== 'contrato do USDT') $s[] = [CATEGORIAS[$x['cat']][1] ?? 0, 'Identificado como: '.$x['nome'],
        (CATEGORIAS[$x['cat']][0] ?? $x['cat']).($x['propria'] ? ' · etiqueta própria' : ' · etiqueta pública, a confirmar na fonte'), null];

    $c = linha("SELECT COUNT(DISTINCT m.outro) n, COUNT(DISTINCT m.txid) t, SUM(m.usd) u, GROUP_CONCAT(DISTINCT REPLACE(s.nome,',','')) q FROM movimentos m JOIN sancoes s ON s.addr=m.outro WHERE m.end_id=? AND m.pos=1 AND m.falhou=0 AND m.dir<>'self'", [$id]);
    if ($c['n']) $s[] = [2, 'Transações diretas com endereços sancionados', "{$c['n']} endereço(s), {$c['t']} transação(ões), ".n_usd($c['u']).quem($c['q']), 'sancao'];
    foreach (linhas("SELECT e.cat, GROUP_CONCAT(DISTINCT REPLACE(e.grupo,',','')) q, COUNT(DISTINCT m.outro) n, COUNT(DISTINCT m.txid) t, TOTAL(CASE WHEN m.dir='in' THEN m.usd END) r, TOTAL(CASE WHEN m.dir='out' THEN m.usd END) v
        FROM movimentos m JOIN (SELECT addr, cat, COALESCE(grupo,nome) grupo, MAX(propria) FROM etiquetas WHERE fam=? AND propria IN (0,".dono().") AND addr IN (SELECT outro FROM movimentos WHERE end_id=?) GROUP BY addr) e ON e.addr=m.outro
        WHERE m.end_id=? AND m.pos=1 AND m.falhou=0 AND m.dir<>'self' GROUP BY e.cat", [$a['fam'], $id, $id]) as $x) {
        $g = CATEGORIAS[$x['cat']] ?? [$x['cat'], 0];
        if (!$g[1] && $x['cat'] !== 'exchange') continue;
        $s[] = [$g[1], 'Transações diretas com: '.$g[0], "{$x['n']} endereço(s), {$x['t']} transação(ões). Recebido ".n_usd($x['r']).', enviado '.n_usd($x['v']).quem($x['q'])
            .($x['cat'] === 'exchange' ? '. As exchanges costumam ter a identidade do cliente.' : ''), $x['cat']];
    }
    if ($rg = array_filter(recorrencias([$id]), fn($x) => $x['regular'])) {
        $p = $rg[array_key_first($rg)];
        $s[] = [0, 'Movimentos regulares', count($rg).' contraparte(s) com ritmo fixo. A principal: '.($p['dir'] === 'out' ? 'envia' : 'recebe').', cadência '.mb_strtolower($p['cadencia']).', '.n_int($p['n']).' vezes. Ver separador Recorrentes.', null];
    }
    if ($a['fam'] === 'btc') {
        $n = (int)valor('SELECT COUNT(DISTINCT txid) FROM movimentos WHERE end_id=? AND coinjoin=1', [$id]);
        if ($n) $s[] = [1, 'Padrão de CoinJoin', "$n transação(ões) com cinco ou mais saídas iguais. A origem dos fundos fica misturada.", null];
        $n = (int)valor('SELECT COUNT(DISTINCT c.addr) FROM cogastos c JOIN sancoes s ON s.addr=c.addr WHERE c.end_id=?', [$id]);
        if ($n) $s[] = [2, 'Assinou em conjunto com endereços sancionados', "$n endereço(s). Indica provável controlo comum.", null];
    } else {
        $n = (int)valor("SELECT COUNT(*) FROM movimentos WHERE end_id=? AND tipo='token' AND pos=0 AND dir='out'", [$id]);
        if ($n >= 3) $s[] = [1, 'Transferências de tokens a zero', "$n. É típico de envenenamento de endereços: terceiros criam registos falsos com endereços parecidos. Não provam envio por este titular.", null];
    }
    usort($s, fn($x, $y) => $y[0] <=> $x[0]);
    return $s;
}

/** Até quatro nomes, para a frase não crescer sem fim. */
function quem(?string $q): string {
    $l = array_values(array_filter(explode(',', (string)$q), 'strlen')); if (!$l) return '';
    return '. '.implode(', ', array_slice($l, 0, 4)).(count($l) > 4 ? ' e mais '.(count($l) - 4) : '');
}
