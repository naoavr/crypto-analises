<?php
defined('IDDCHAIN') or exit;

/* ---------- fila ---------- */

/** Executa trabalho durante $seg segundos. Só corre um processo de cada vez. */
function trabalhar(int $seg): void {
    $fim = microtime(true) + $seg;
    $tranca = fopen(BASE_DADOS.'.lock', 'c');
    if (!$tranca || !flock($tranca, LOCK_EX | LOCK_NB)) return;
    try {
        do {
            if (!passo_vigia() && !passo_avisos() && !passo_dados($fim) && !passo_rastreio()) {
                $a = linha("SELECT * FROM enderecos WHERE estado IN ('pendente','a_recolher') AND tentar_em<=? ORDER BY tentar_em,id LIMIT 1", [agora()]);
                if (!$a) return;
                passo_endereco($a);
                usleep(350_000);
            }
        } while (microtime(true) < $fim);
    } finally {
        fclose($tranca);
    }
}

function passo_endereco(array $a): void {
    if (!rede_ativa((int)$a['rede'])) { falhar($a, 'Rede desativada pelo administrador.'); return; }
    $p = json_decode($a['passo'] ?? '', true) ?: ['fase' => 'resumo'];
    try {
        $p = match ($a['fam']) { 'btc' => passo_btc($a, $p), 'tron' => passo_tron($a, $p), default => passo_evm($a, $p) };
        unset($p['falhas']);
        if ($p['fase'] === 'fim') {
            fechar($a, $p);
        } else {
            q("UPDATE enderecos SET estado='a_recolher', passo=?, aviso=NULL, tentar_em=?,
               tx_lidas=(SELECT COUNT(DISTINCT txid) FROM movimentos WHERE end_id=?) WHERE id=?", [json_encode($p), agora(), $a['id'], $a['id']]);
        }
    } catch (Temporario $x) {
        $p['falhas'] = ($p['falhas'] ?? 0) + 1;
        $p['fonte'] = ($p['fonte'] ?? 0) + 1; // fica na fonte que responder
        if ($p['falhas'] > 12) { falhar($a, $x->getMessage()); return; }
        // havendo segunda fonte, tenta logo nela
        $espera = $a['fam'] === 'btc' && $p['falhas'] % 2 ? 2 : $x->espera;
        q("UPDATE enderecos SET estado='a_recolher', passo=?, aviso=?, tentar_em=? WHERE id=?", [json_encode($p), mb_substr($x->getMessage(), 0, 390), agora($espera), $a['id']]);
    } catch (Throwable $x) { // inclui erros de tipo: uma resposta estranha não pode bloquear a fila
        if ($x instanceof PDOException || $x instanceof Error) error_log('nao crypto análises: '.$x->getMessage());
        falhar($a, $x instanceof Error ? 'Resposta inesperada da fonte ('.$x->getMessage().')' : $x->getMessage());
    }
}
function falhar(array $a, string $m): void {
    q("UPDATE enderecos SET estado='erro', aviso=? WHERE id=?", [mb_substr($m, 0, 390), $a['id']]);
}
function fechar(array $a, array $p): void {
    $r = linha('SELECT COUNT(DISTINCT txid) n, MIN(quando) a, MAX(quando) b FROM movimentos WHERE end_id=?', [$a['id']]);
    $total = $a['fam'] === 'btc' ? valor('SELECT tx_total FROM enderecos WHERE id=?', [$a['id']]) : null;
    $completo = $a['fam'] === 'btc' ? (int)($r['n'] >= $total) : (int)$p['completo'];
    $prim = $completo ? $r['a'] : ($p['primeira'] ?? $a['primeira'] ?? null);
    q("UPDATE enderecos SET estado='pronto', passo=NULL, aviso=?, tx_lidas=?, primeira=?, ultima=?, completo=?, atualizado=? WHERE id=?",
        [$p['aviso'] ?? null, $r['n'], $prim, $r['b'], $completo, agora(), $a['id']]);
}

/** Coloca na fila. $mais: transações a acrescentar ao limite. */
function pedir_recolha(int $id, int $mais = 0): void {
    $a = linha('SELECT * FROM enderecos WHERE id=?', [$id]);
    if (!$a || in_array($a['estado'], ['pendente', 'a_recolher'], true)) return;
    // se a recolha anterior ficou contínua desde a transação mais recente, basta ir até ao que já se conhece
    $passo = ['fase' => 'resumo', 'curta' => $a['estado'] === 'pronto' && !$mais, 'era_completo' => (int)$a['completo']];
    q("UPDATE enderecos SET estado='pendente', passo=?, aviso=NULL, tentar_em=?, limite=limite+? WHERE id=?", [json_encode($passo), agora(), $mais, $id]);
}

/** Grava movimentos; devolve quantos eram novos. */
function gravar_movimentos(int $id, array $movs): int {
    $novos = 0;
    foreach (array_chunk($movs, 200) as $lote) {
        $v = [];
        foreach ($lote as $m) array_push($v, $id, $m['uid'], $m['txid'], $m['bloco'], $m['quando'], $m['dir'], $m['outro'], $m['tipo'], $m['ativo'],
            $m['contrato'] ?? '', $m['qtd'], (int)(trim($m['qtd'], '0.') !== ''), $m['preco_id'] ?? null, $m['falhou'] ?? 0, $m['coinjoin'] ?? 0, $m['troco'] ?? 0);
        $novos += q('INSERT INTO movimentos (end_id,uid,txid,bloco,quando,dir,outro,tipo,ativo,contrato,qtd,pos,preco_id,falhou,coinjoin,troco) VALUES '
            .implode(',', array_fill(0, count($lote), '(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')).' ON CONFLICT DO NOTHING', $v)->rowCount();
    }
    return $novos;
}

/* ---------- Bitcoin (API Esplora) ---------- */

function sat(int|float $s): string { return de_unidades((string)max(0, (int)round($s)), 8); }

function passo_btc(array $a, array $p): array {
    $fontes = preg_split('/[\s,]+/', trim(def('esplora', 'https://blockstream.info/api, https://mempool.space/api')));
    $base = rtrim($fontes[($p['fonte'] ?? 0) % count($fontes)], '/').'/address/'.$a['addr'];
    if ($p['fase'] === 'resumo') {
        $s = obter_json($base, (int)$a['id'])['chain_stats'] ?? throw new Temporario('Resposta inesperada da fonte Bitcoin');
        q('UPDATE enderecos SET saldo=?, tx_total=? WHERE id=?', [sat($s['funded_txo_sum'] - $s['spent_txo_sum']), $s['tx_count'], $a['id']]);
        return ['fase' => $s['tx_count'] ? 'txs' : 'fim', 'lidas' => 0] + $p;
    }
    if ($p['fase'] === 'txs') {
        $txs = obter_json($base.'/txs/chain'.(isset($p['cursor']) ? '/'.$p['cursor'] : ''), (int)$a['id']);
        $movs = $co = [];
        foreach ($txs as $t) { [$m, $c] = ler_tx_btc($t, $a['addr']); array_push($movs, ...$m); foreach ($c as $x) $co[] = [$a['id'], $x, $t['txid']]; }
        $novos = gravar_movimentos((int)$a['id'], $movs);
        foreach (array_chunk($co, 300) as $l)
            q('INSERT OR IGNORE INTO cogastos (end_id,addr,txid) VALUES '.implode(',', array_fill(0, count($l), '(?,?,?)')), array_merge(...$l));
        $p['lidas'] += count($txs);
        if ($txs) $p['cursor'] = end($txs)['txid'];
        if (count($txs) < 25 || $p['lidas'] >= $a['limite'] || (!empty($p['curta']) && !$novos)) $p['fase'] = 'precos';
        return $p;
    }
    return passo_precos($a, $p);
}

/** Uma transação UTXO vista a partir de um endereço: [movimentos, endereços que assinaram em conjunto]. */
function ler_tx_btc(array $t, string $eu): array {
    $ent = $sai = $tipo = $iguais = []; $te = 0; $meu_tipo = null;
    foreach ($t['vin'] as $v) {
        $k = !empty($v['is_coinbase']) ? 'coinbase' : ($v['prevout']['scriptpubkey_address'] ?? 'desconhecido');
        $val = $v['prevout']['value'] ?? 0;
        $ent[$k] = ($ent[$k] ?? 0) + $val; $te += $val;
        if ($k === $eu) $meu_tipo = $v['prevout']['scriptpubkey_type'] ?? null;
    }
    foreach ($t['vout'] as $v) {
        if (!$v['value']) continue;
        $k = $v['scriptpubkey_address'] ?? 'desconhecido';
        $sai[$k] = ($sai[$k] ?? 0) + $v['value'];
        $tipo[$k] = $v['scriptpubkey_type'] ?? null;
        $iguais[$v['value']] = ($iguais[$v['value']] ?? 0) + 1;
    }
    $cj = count($t['vin']) >= 5 && $iguais && max($iguais) >= 5;
    $gastei = $ent[$eu] ?? 0; $recebi = $sai[$eu] ?? 0;
    $partes = []; $co = []; $troco = null;
    if (isset($ent[$eu])) {
        $dir = 'out'; $quota = $te ? $gastei / $te : 0;
        foreach ($sai as $k => $v) if ((string)$k !== $eu) $partes[$k] = $v * $quota;
        if (!$cj) {
            $co = array_values(array_diff(array_map('strval', array_keys($ent)), [$eu, 'coinbase', 'desconhecido']));
            // troco provável: uma única saída com o mesmo tipo de endereço da origem, sem devolução ao próprio
            if (!$recebi && count($sai) >= 2) { $mesmo = array_keys($tipo, $meu_tipo, true); if (count($mesmo) === 1) $troco = (string)$mesmo[0]; }
        }
    } else {
        $dir = 'in';
        foreach ($ent as $k => $v) $partes[$k] = $te ? $recebi * $v / $te : $recebi / count($ent);
    }
    if (!$partes) { $dir = 'self'; $partes = [$eu => $recebi]; }
    arsort($partes);
    if (count($partes) > 60) { $resto = array_sum(array_slice($partes, 60, null, true)); $partes = array_slice($partes, 0, 60, true); $partes['outros'] = $resto; }
    $m = [];
    foreach ($partes as $k => $v) $m[] = [
        'uid' => sha1("{$t['txid']}|$dir|$k"), 'txid' => $t['txid'], 'bloco' => $t['status']['block_height'] ?? null,
        'quando' => gmdate('Y-m-d H:i:s', $t['status']['block_time'] ?? time()), 'dir' => $dir, 'outro' => (string)$k, 'tipo' => 'utxo', 'ativo' => 'BTC',
        'qtd' => sat($v), 'preco_id' => 'bitcoin', 'coinjoin' => (int)$cj, 'troco' => (int)((string)$k === $troco)];
    return [$m, $co];
}

/* ---------- Redes EVM (API compatível com a Etherscan) ---------- */

function pedir_evm(int $rede, array $par, int $end): mixed {
    $bs = def('evm_fonte', 'blockscout') === 'blockscout';
    $chave = def('evm_chave');
    if ($chave === '') throw new RuntimeException('Falta a chave da API EVM. O administrador preenche-a em Definições.');
    if ($bs && in_array($rede, SEM_BLOCKSCOUT, true)) throw new RuntimeException(REDES[$rede][0].' não existe na Blockscout. Requer uma chave paga da Etherscan.');
    $base = def('evm_url') ?: ($bs ? 'https://api.blockscout.com/v2/api' : 'https://api.etherscan.io/v2/api');
    $j = obter_json($base.'?'.http_build_query([$bs ? 'chain_id' : 'chainid' => $rede] + $par + ['apikey' => $chave]), $end);
    $r = $j['result'] ?? null; $msg = (string)($j['message'] ?? '');
    if (is_array($r)) return $r;
    if (stripos($msg, 'no ') === 0 && stripos($msg, 'found') !== false) return [];
    if (($j['status'] ?? '') === '1' && is_string($r)) return $r;
    $txt = trim($msg.' '.(is_string($r) ? $r : ''));
    if (preg_match('/rate limit|limit reached|timeout|busy|try again/i', $txt)) throw new Temporario("Fonte EVM: $txt", 30);
    throw new RuntimeException('Fonte EVM: '.($txt !== '' ? $txt : 'resposta inesperada'));
}

function passo_evm(array $a, array $p): array {
    $rede = (int)$a['rede']; $conta = ['module' => 'account', 'address' => $a['addr']];
    $ordem = ['txlist' => 'txlistinternal', 'txlistinternal' => 'tokentx', 'tokentx' => 'tokens'];
    if ($p['fase'] === 'resumo') {
        $s = pedir_evm($rede, ['action' => 'balance', 'tag' => 'latest'] + $conta, (int)$a['id']);
        q('UPDATE enderecos SET saldo=? WHERE id=?', [is_string($s) ? de_unidades($s, 18) : null, $a['id']]);
        return ['fase' => 'txlist', 'pag' => 1, 'completo' => 1] + $p;
    }
    if (isset($ordem[$p['fase']])) {
        $tam = min(1000, (int)$a['limite']);
        $l = pedir_evm($rede, ['action' => $p['fase'], 'startblock' => 0, 'endblock' => $p['ate'] ?? 2000000000, 'page' => $p['pag'], 'offset' => $tam, 'sort' => 'desc'] + $conta, (int)$a['id']);
        // fixa o bloco mais recente, para as páginas não deslizarem se entrarem transações a meio
        if ($l) $p['ate'] ??= (int)$l[0]['blockNumber'];
        $ord = $p['ord'] ?? [];
        $novos = gravar_movimentos((int)$a['id'], ler_evm($l, $a, $p['fase'], $ord));
        $p['ord'] = array_slice($ord, -40, null, true);
        $cheia = count($l) >= $tam;
        $curta = !empty($p['curta']) && !$novos;
        if ($cheia && !$curta && $p['pag'] * $tam < $a['limite']) { $p['pag']++; return $p; }
        if ($cheia) $p['completo'] = $curta && $p['completo'] ? ($p['era_completo'] ?? 0) : 0;
        $p['fase'] = $ordem[$p['fase']]; $p['pag'] = 1; unset($p['ord'], $p['ate']);
        return $p;
    }
    if ($p['fase'] === 'tokens') {
        if (def('evm_fonte', 'blockscout') === 'blockscout') {
            $l = pedir_evm($rede, ['action' => 'tokenlist'] + $conta, (int)$a['id']);
            transacao(function () use ($l, $a) {
                q('DELETE FROM tokens WHERE end_id=?', [$a['id']]);
                foreach (array_slice($l, 0, 2000) as $t) {
                    if (($t['type'] ?? '') !== 'ERC-20') continue;
                    $n = de_unidades((string)($t['balance'] ?? ''), (int)($t['decimals'] ?? 0));
                    if ($n === null || !trim($n, '0.')) continue;
                    q('REPLACE INTO tokens VALUES (?,?,?,?,?)', [$a['id'], strtolower($t['contractAddress']), mb_substr($t['symbol'] ?? '?', 0, 40), mb_substr($t['name'] ?? '', 0, 120), $n]);
                }
            });
        }
        $p['fase'] = $p['completo'] ? 'precos' : 'primeira';
        return $p;
    }
    if ($p['fase'] === 'primeira') {
        $l = pedir_evm($rede, ['action' => 'txlist', 'startblock' => 0, 'endblock' => 2000000000, 'page' => 1, 'offset' => 1, 'sort' => 'asc'] + $conta, (int)$a['id']);
        if ($l) $p['primeira'] = gmdate('Y-m-d H:i:s', (int)$l[0]['timeStamp']);
        $p['fase'] = 'precos';
        return $p;
    }
    return passo_precos($a, $p);
}

function ler_evm(array $l, array $a, string $acao, array &$ord): array {
    $rede = (int)$a['rede']; $eu = $a['addr']; $m = [];
    foreach ($l as $t) {
        $tx = $t['hash'] ?? $t['transactionHash'] ?? '';
        $de = strtolower($t['from'] ?? ''); $para = strtolower($t['to'] ?? '') ?: strtolower($t['contractAddress'] ?? '');
        if ($tx === '' || ($de !== $eu && $para !== $eu)) continue;
        $contrato = ''; $ativo = REDES[$rede][1]; $pid = REDES[$rede][2]; $casas = 18; $tipo = $acao === 'txlist' ? 'nativo' : 'interno';
        if ($acao === 'tokentx') {
            if (isset($t['tokenID']) && $t['tokenID'] !== '') continue;
            $contrato = strtolower($t['contractAddress'] ?? ''); $c = TOKENS[$rede][$contrato] ?? null;
            $ativo = $c[0] ?? mb_substr(trim(preg_replace('/\s+/u', ' ', $t['tokenSymbol'] ?? '')) ?: '?', 0, 40);
            $pid = $c[1] ?? null; $casas = (int)($t['tokenDecimal'] ?? 0); $tipo = 'token';
        }
        $n = de_unidades((string)($t['value'] ?? '0'), $casas);
        if ($n === null) continue;
        $k = "$acao|$tx|";
        $i = $t['logIndex'] ?? $t['traceId'] ?? ($acao === 'txlistinternal' ? ($t['index'] ?? '') : '');
        if ($acao !== 'txlist') {
            $k .= $i !== '' ? "i$i" : "$contrato|$de|$para|{$t['value']}";
            if ($i === '') { $h = substr(sha1($k), 0, 12); $ord[$h] = ($ord[$h] ?? 0) + 1; $k .= '|'.$ord[$h]; }
        }
        $dir = $de === $para ? 'self' : ($de === $eu ? 'out' : 'in');
        $m[] = ['uid' => sha1($k), 'txid' => $tx, 'bloco' => (int)$t['blockNumber'], 'quando' => gmdate('Y-m-d H:i:s', (int)$t['timeStamp']), 'dir' => $dir,
            'outro' => $dir === 'out' ? $para : $de, 'tipo' => $tipo, 'ativo' => $ativo, 'contrato' => $contrato, 'qtd' => $n, 'preco_id' => $pid,
            'falhou' => (int)((string)($t['isError'] ?? '0') === '1')];
    }
    return $m;
}

/* ---------- Preços diários em USD (DefiLlama) ---------- */

function passo_precos(array $a, array $p): array {
    try {
        foreach (linhas('SELECT preco_id, DATE(MIN(quando)) a, DATE(MAX(quando)) b FROM movimentos WHERE end_id=? AND preco_id IS NOT NULL AND usd IS NULL AND pos=1 GROUP BY preco_id', [$a['id']]) as $r) {
            $ini = max(strtotime($r['a']), strtotime('2010-07-18')); $fim = strtotime($r['b']);
            for ($t = $ini; $t <= $fim; $t += 365 * 86400) {
                $ate = min($fim, $t + 364 * 86400); $dias = intdiv($ate - $t, 86400) + 1; $k = $r['preco_id'].gmdate('Ymd', $t);
                if (in_array($k, $p['px'] ?? [], true)) continue;
                $ha = (int)valor('SELECT COUNT(*) FROM precos WHERE preco_id=? AND dia BETWEEN ? AND ?', [$r['preco_id'], gmdate('Y-m-d', $t), gmdate('Y-m-d', $ate)]);
                if ($ha >= $dias) continue;
                $id = 'coingecko:'.$r['preco_id'];
                $j = obter_json(rtrim(def('precos_url', 'https://coins.llama.fi'), '/').'/chart/'.$id.'?'.http_build_query(['start' => $t, 'span' => $dias, 'period' => '1d', 'searchWidth' => 43200]));
                // o histórico antigo só existe à meia-noite; o dia vem da posição, porque a hora exata pode cair ligeiramente antes
                transacao(function () use ($j, $id, $r, $t) {
                    foreach ($j['coins'][$id]['prices'] ?? [] as $x) q('REPLACE INTO precos VALUES (?,?,?)', [$r['preco_id'], gmdate('Y-m-d', $t + 86400 * (int)round(($x['timestamp'] - $t) / 86400)), (float)$x['price']]);
                });
                if ($r['preco_id'] === 'bitcoin' && count($j['coins'][$id]['prices'] ?? []) < $dias && !in_array('btc_antigo', $p['px'] ?? [], true)) { precos_btc_antigos(); $p['px'][] = 'btc_antigo'; }
                $p['px'][] = $k;
                return $p;
            }
        }
        $moeda = REDES[(int)$a['rede']][2]; $id = "coingecko:$moeda";
        if (!valor('SELECT 1 FROM precos WHERE preco_id=? AND dia=?', [$moeda, gmdate('Y-m-d')])) {
            $x = obter_json(rtrim(def('precos_url', 'https://coins.llama.fi'), '/')."/prices/current/$id")['coins'][$id]['price'] ?? null;
            if ($x) q('REPLACE INTO precos VALUES (?,?,?)', [$moeda, gmdate('Y-m-d'), $x]);
        }
    } catch (RuntimeException $x) {
        if ($x instanceof PDOException) throw $x;
        $p['aviso'] = 'Faltam valores em USD: '.mb_substr($x->getMessage(), 0, 200);
    }
    q('UPDATE movimentos SET usd=(SELECT ROUND(CAST(movimentos.qtd AS REAL)*x.usd,2) FROM precos x WHERE x.preco_id=movimentos.preco_id AND x.dia BETWEEN DATE(movimentos.quando,\'-3 days\') AND DATE(movimentos.quando) ORDER BY x.dia DESC LIMIT 1) WHERE end_id=? AND usd IS NULL AND preco_id IS NOT NULL', [$a['id']]);
    if (!isset($p['aviso']) && ($n = sem_preco((int)$a['id']))) $p['aviso'] = 'Falta o preço de '.n_int($n).' movimento(s): os totais em USD estão incompletos.';
    $p['fase'] = 'fim';
    return $p;
}
function sem_preco(int $end): int { return (int)valor('SELECT COUNT(*) FROM movimentos WHERE end_id=? AND preco_id IS NOT NULL AND usd IS NULL AND pos=1 AND falhou=0', [$end]); }
/** Segunda fonte para a Bitcoin: preço médio diário desde 2010. Só preenche dias em falta. */
function precos_btc_antigos(): void {
    $j = obter_json('https://api.blockchain.info/charts/market-price?timespan=all&sampled=false&format=json');
    transacao(function () use ($j) { foreach ($j['values'] ?? [] as $x) if ($x['y'] > 0) q('INSERT OR IGNORE INTO precos VALUES (?,?,?)', ['bitcoin', gmdate('Y-m-d', (int)$x['x']), (float)$x['y']]); });
}

/* ---------- Dados de referência: etiquetas públicas e lista OFAC ---------- */

function passo_dados(float $fim): bool {
    if (def('etiquetas_pos') !== 'fim') { importar_publicas(min($fim, microtime(true) + 6)); return true; }
    if ((int)def('versao_tentar', '0') < time()) { // uma vez por dia; só instala sozinho se isso estiver ligado
        def_gravar('versao_tentar', (string)(time() + 86400));
        try { procurar_versao(); if (PHP_SAPI === 'cli' && def('versao_auto') === '1' && versao_nova()) { instalar_versao('automática'); exit; } } catch (Throwable $x) { def_gravar('versao_erro', mb_substr($x->getMessage(), 0, 300)); }
        return true;
    }
    if (def('ameacas_data') !== AMEACAS_DATA) { importar_ameacas(); return true; }
    if ((int)def('ransom_tentar', '0') < time()) {
        def_gravar('ransom_tentar', (string)(time() + 30 * 86400));
        try { atualizar_ransomware(); } catch (Throwable $x) { error_log('nao crypto: '.$x->getMessage()); }
        return true;
    }
    if ((int)def('ofac_tentar', '0') < time()) {
        def_gravar('ofac_tentar', (string)(time() + 6 * 3600));
        try { atualizar_ofac(); } catch (Throwable $x) { def_gravar('ofac_erro', mb_substr($x->getMessage(), 0, 300)); }
        return true;
    }
    return false;
}
function importar_publicas(float $fim): void {
    $f = gzopen(__DIR__.'/../data/etiquetas.tsv.gz', 'rb');
    if (!$f) { def_gravar('etiquetas_pos', 'fim'); return; }
    gzseek($f, (int)def('etiquetas_pos', '0'));
    do {
        $v = []; $n = 0; $hoje = agora();
        while ($n < 1000 && ($l = gzgets($f)) !== false) {
            $c = explode("\t", rtrim($l, "\n"));
            if (count($c) !== 6) continue;
            array_push($v, $c[0], $c[1], $c[2], $c[3], mb_substr($c[4], 0, 250), $c[5], $hoje); $n++;
        }
        if ($n) q('INSERT OR IGNORE INTO etiquetas (fam,addr,propria,nome,cat,fonte,confianca,criado) VALUES '.implode(',', array_fill(0, $n, '(?,?,0,?,?,?,?,?)')), $v);
        def_gravar('etiquetas_pos', $n < 1000 ? 'fim' : (string)gztell($f));
    } while ($n === 1000 && microtime(true) < $fim);
    gzclose($f);
}
function normal(string $a): string { return preg_match('/^(0x|bc1)/i', $a) ? strtolower($a) : $a; }

/** $l: endereço => [ativos, nome do sancionado] */
function gravar_ofac(array $l, string $data): void {
    transacao(function () use ($l) {
        q('DELETE FROM sancoes');
        foreach ($l as $a => [$s, $n]) q('INSERT INTO sancoes (addr,ativos,nome) VALUES (?,?,?)', [$a, mb_substr($s, 0, 100), mb_substr($n, 0, 200)]);
    });
    def_gravar('ofac_data', $data);
}
function ofac_inicial(): void {
    if (def('ofac_data') > '2026-12-23' && valor("SELECT 1 FROM sancoes WHERE nome<>'' LIMIT 1")) return;
    $l = [];
    foreach (file(__DIR__.'/../data/ofac.tsv', FILE_IGNORE_NEW_LINES) as $x) { $c = explode("\t", $x); $l[$c[0]] = [$c[1], $c[2] ?? '']; }
    gravar_ofac($l, '2026-12-23');
}
/** Direto da OFAC. As observações compridas continuam num segundo ficheiro, por vezes a meio de um endereço. */
function atualizar_ofac(): void {
    $ler = function (string $u): Generator {
        $f = fopen('php://temp', 'w+'); fwrite($f, obter($u, 40_000_000, 120)); rewind($f);
        while (($r = fgetcsv($f, null, ',', '"', '')) !== false) yield $r;
    };
    $com = []; foreach ($ler('https://www.treasury.gov/ofac/downloads/sdn_comments.csv') as $r) if (isset($r[1])) $com[$r[0]] = ($com[$r[0]] ?? '').$r[1];
    $l = [];
    foreach ($ler('https://www.treasury.gov/ofac/downloads/sdn.csv') as $r) {
        if (!isset($r[11]) || !preg_match_all('/Digital Currency Address - ([A-Z0-9]+) ([A-Za-z0-9:]+)/', $r[11].($com[$r[0]] ?? ''), $m, PREG_SET_ORDER)) continue;
        foreach ($m as $x) { $a = normal($x[2]); $l[$a] = [implode(',', array_unique([...array_filter(explode(',', $l[$a][0] ?? '')), $x[1]])), mb_convert_encoding($r[1], 'UTF-8', 'ISO-8859-1')]; }
    }
    // uma lista subitamente curta é sinal de falha na origem: mantém-se a que existe
    if (count($l) < 0.7 * (int)valor('SELECT COUNT(*) FROM sancoes')) throw new RuntimeException('Lista recebida incompleta; mantida a anterior.');
    gravar_ofac($l, gmdate('Y-m-d'));
    def_gravar('ofac_erro', ''); def_gravar('ofac_tentar', (string)(time() + 86400));
}

/* ---------- ameaças: grupos de hackers, ransomware, roubos, mixers ---------- */

const AMEACAS_DATA = '2026-12-23';
function gravar_ameaca(array $c): void { // [fam, addr, nome, grupo, cat, fonte, data]
    q("INSERT INTO etiquetas (fam,addr,propria,nome,grupo,cat,fonte,data,criado) VALUES (?,?,0,?,?,?,?,?,?) ON CONFLICT(addr,fam,propria) DO UPDATE SET nome=excluded.nome,grupo=excluded.grupo,cat=excluded.cat,fonte=excluded.fonte,data=excluded.data
        WHERE etiquetas.cat<>'hackers' OR excluded.cat='hackers'", [$c[0], $c[1], mb_substr($c[2], 0, 120), mb_substr($c[3], 0, 120), $c[4], mb_substr($c[5], 0, 250), $c[6] ?: null, agora()]);
}
function importar_ameacas(): void {
    transacao(function () {
        foreach (gzfile(__DIR__.'/../data/ameacas.tsv.gz') as $l) { $c = explode("\t", rtrim($l, "\n")); if (count($c) === 7) gravar_ameaca($c); }
        q("UPDATE etiquetas SET grupo=nome WHERE grupo IS NULL AND cat IN ('".implode("','", ameacas_cat())."')");
    });
    def_gravar('ameacas_data', AMEACAS_DATA);
}
/** Categorias que contam como ameaça. */
function ameacas_cat(): array { return array_keys(array_filter(CATEGORIAS, fn($c, $k) => $c[1] === 2 || $k === 'mixer' || $k === 'bloqueado', ARRAY_FILTER_USE_BOTH)); }
/** Ransomwhere, uma vez por mês. Lê por partes, para não carregar o JSON inteiro em memória. */
function atualizar_ransomware(): void {
    $j = obter('https://api.ransomwhe.re/export', 60_000_000, 120); $p = 0; $l = []; $nomes = [];
    foreach (gzfile(__DIR__.'/../data/ameacas.tsv.gz') as $x) { $c = explode("\t", $x); if ($c[4] === 'ransomware') $nomes[$c[1]] = [$c[2], $c[3]]; }
    while (preg_match('/"address":"([^"]+)","balance":\d+,"blockchain":"bitcoin","createdAt":"(\d{4}-\d\d-\d\d)[^"]*","transactions":\[[^\]]*\],"updatedAt":"[^"]*","family":"([^"]*)"/', $j, $m, PREG_OFFSET_CAPTURE, $p)) {
        $p = $m[0][1] + strlen($m[0][0]); $a = normal($m[1][0]); $f = json_decode('"'.$m[3][0].'"') ?: 'Ransomware não identificado';
        if (!isset($nomes[$a]) && (bech32_valido($a) || (!str_starts_with($a, 'bc1') && base58_valido($a)))) $l[] = ['btc', $a, $f, $f, 'ransomware', 'https://ransomwhe.re', $m[2][0]];
    }
    if ($p === 0) throw new RuntimeException('Ransomwhere: formato inesperado.');
    transacao(function () use ($l) { foreach ($l as $c) gravar_ameaca($c); });
    def_gravar('ransom_data', gmdate('Y-m-d'));
}
