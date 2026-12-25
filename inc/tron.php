<?php
defined('IDDCHAIN') or exit;

/* Rede Tron, pela API TronGrid. Funciona sem chave, com menos pedidos por segundo; a chave gratuita é opcional. */

const USDT_TRON = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';

/** Endereço em hexadecimal (41… ou 0x… de 20 bytes) para o formato habitual, T…. */
function tron_b58(string $h): string {
    static $c = [];
    $h = strtolower($h); if (str_starts_with($h, '0x')) $h = substr($h, 2); if (strlen($h) === 40) $h = '41'.$h;
    if (!preg_match('/^41[0-9a-f]{40}$/', $h)) return '';
    if (isset($c[$h])) return $c[$h];
    $b = hex2bin($h); $b .= substr(hash('sha256', hash('sha256', $b, true), true), 0, 4);
    $d = array_values(unpack('C*', $b)); $r = '';
    while ($d) { // divisões sucessivas por 58
        $resto = 0; $q = [];
        foreach ($d as $x) { $resto = $resto * 256 + $x; $v = intdiv($resto, 58); $resto %= 58; if ($q || $v) $q[] = $v; }
        $r = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz'[$resto].$r; $d = $q;
    }
    return $c[$h] = $r;
}
/** O contrário: 20 bytes em hexadecimal, para chamar contratos. O endereço já vem validado. */
function tron_hex(string $a): string { return substr(bin2hex(pack('C*', ...base58_bytes($a))), 2, 40); }

function pedir_tron(string $caminho, int $end = 0, ?array $corpo = null): array {
    static $antes = 0.0;
    $chave = def('tron_chave');
    for ($t = 0; ; $t++) { // sem chave o limite é apertado e irregular: espaça os pedidos e insiste antes de desistir
        usleep(max(0, (int)(1e6 * ($antes + ($chave === '' ? 0.4 : 0.1) - microtime(true))))); $antes = microtime(true);
        try { $j = obter_json(rtrim(def('tron_url', 'https://api.trongrid.io'), '/').$caminho, $end ?: null, $corpo, $chave !== '' ? ["TRON-PRO-API-KEY: $chave"] : []); break; } catch (RuntimeException $x) {
            $m = $x->getMessage();
            if (str_contains($m, 'erro 401')) throw new RuntimeException('A TronGrid recusou a chave da API. Confirme-a em Definições, Ligações.');
            if (!str_contains($m, 'limite de pedidos') && !str_contains($m, 'erro 403')) throw $x;
            if ($t >= 3) throw new Temporario('TronGrid: limite de pedidos atingido'.($chave === '' ? '. Uma chave gratuita, em Definições, Ligações, aumenta-o' : ''), 20);
            usleep(1_200_000 * ($t + 1));
        }
    }
    if (isset($j['Error']) || (isset($j['success']) && !$j['success'])) { $m = (string)($j['Error'] ?? $j['error'] ?? 'resposta inesperada'); if (preg_match('/limit|frequen|exceed|suspend|timeout|busy/i', $m)) throw new Temporario('TronGrid: '.mb_substr($m, 0, 200), 60); throw new RuntimeException('TronGrid: '.mb_substr($m, 0, 200)); }
    return $j;
}
/** Consulta o contrato do USDT. Devolve o número em hexadecimal, sem 0x. */
function usdt_tron(string $funcao, string $addr, int $end): string {
    $j = pedir_tron('/wallet/triggerconstantcontract', $end, ['owner_address' => 'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb', 'contract_address' => USDT_TRON, 'function_selector' => $funcao.'(address)', 'parameter' => str_pad(tron_hex($addr), 64, '0', STR_PAD_LEFT), 'visible' => true]);
    $r = $j['constant_result'][0] ?? '';
    if (!preg_match('/^[0-9a-f]{64}$/', $r)) throw new Temporario('TronGrid: o contrato do USDT não respondeu', 60);
    return $r;
}
/** Hexadecimal para decimal, sem perda. */
function hex_dec(string $h): string {
    $d = [0]; foreach (str_split(ltrim($h, '0') ?: '0') as $c) { $v = hexdec($c); foreach ($d as &$x) { $x = $x * 16 + $v; $v = intdiv($x, 1_000_000_000); $x %= 1_000_000_000; } unset($x); if ($v) $d[] = $v; }
    $s = (string)array_pop($d); while ($d) $s .= str_pad((string)array_pop($d), 9, '0', STR_PAD_LEFT); return $s;
}

function passo_tron(array $a, array $p): array {
    $id = (int)$a['id']; $base = '/v1/accounts/'.$a['addr']; $tam = 200;
    if ($p['fase'] === 'resumo') {
        $c = pedir_tron($base, $id)['data'][0] ?? []; // sem dados: endereço nunca ativado, mas pode ter USDT
        q('UPDATE enderecos SET saldo=? WHERE id=?', [de_unidades((string)($c['balance'] ?? 0), 6), $id]);
        $sal = []; foreach ($c['trc20'] ?? [] as $t) foreach ($t as $k => $v) if (count($sal) < 300) $sal[$k] = (string)$v;
        return ['fase' => 'usdt', 'completo' => 1, 'sal' => $sal, 'ativada' => isset($c['create_time']) ? gmdate('Y-m-d H:i:s', intdiv((int)$c['create_time'], 1000)) : null] + $p;
    }
    if ($p['fase'] === 'usdt') { // saldo em USDT e lista negra da Tether, diretamente do contrato
        $s = de_unidades(hex_dec(usdt_tron('balanceOf', $a['addr'], $id)), 6); $c = (int)(trim(usdt_tron('isBlackListed', $a['addr'], $id), '0') !== '');
        q('UPDATE enderecos SET usdt=?, congelado=? WHERE id=?', [$s, $c, $id]);
        $p['fase'] = 'trc20'; $p['n'] = 0; return $p;
    }
    if ($p['fase'] === 'trc20' || $p['fase'] === 'trx') {
        $tk = $p['fase'] === 'trc20';
        $j = pedir_tron($base.'/transactions'.($tk ? '/trc20' : '').'?'.http_build_query(['limit' => $tam, 'only_confirmed' => 'true', 'order_by' => 'block_timestamp,desc'] + (isset($p['cursor']) ? ['fingerprint' => $p['cursor']] : [])), $id);
        if (!is_array($j['data'] ?? null)) throw new Temporario('TronGrid: resposta inesperada', 60);
        $l = $j['data']; $ord = $p['ord'] ?? [];
        if ($tk) foreach ($l as $t) if (isset($t['token_info']['address'], $p['sal'][$t['token_info']['address']])) $p['tk'][$t['token_info']['address']] = [mb_substr((string)($t['token_info']['symbol'] ?? '?'), 0, 40), mb_substr((string)($t['token_info']['name'] ?? ''), 0, 120), (int)($t['token_info']['decimals'] ?? 0)];
        $m = $tk ? ler_trc20($l, $a, $ord) : ler_trx($l, $a, $ord);
        $novos = gravar_movimentos($id, $m);
        $p['ord'] = array_slice($ord, -40, null, true); $p['n'] += count($l);
        $mais = $j['meta']['fingerprint'] ?? null; if (count($l) < $tam) $mais = null;
        $curta = !empty($p['curta']) && $m && !$novos; // já se chegou ao que era conhecido
        if ($mais && !$curta && $p['n'] < $a['limite']) { $p['cursor'] = $mais; return $p; }
        if ($mais) $p['completo'] = $curta && $p['completo'] ? ($p['era_completo'] ?? 0) : 0;
        unset($p['cursor'], $p['ord']); $p['n'] = 0; $p['fase'] = $tk ? 'trx' : 'precos';
        if (!$tk) {
            if (!$p['completo'] && !empty($p['ativada'])) $p['primeira'] = $p['ativada'];
            $us = valor('SELECT usdt FROM enderecos WHERE id=?', [$id]);
            transacao(function () use ($p, $id, $us) {
                q('DELETE FROM tokens WHERE end_id=?', [$id]);
                foreach ($p['tk'] ?? [] as $k => [$s, $n, $d]) if ($k !== USDT_TRON && ($v = de_unidades($p['sal'][$k] ?? '', $d)) !== null && trim($v, '0.')) q('REPLACE INTO tokens VALUES (?,?,?,?,?)', [$id, $k, $s, $n, $v]);
                if ($us !== null && trim($us, '0.')) q('REPLACE INTO tokens VALUES (?,?,?,?,?)', [$id, USDT_TRON, 'USDT', 'Tether USD', $us]);
            });
            unset($p['tk'], $p['sal']);
        }
        return $p;
    }
    return passo_precos($a, $p);
}

/** Transferências de tokens TRC-20. As aprovações vêm na mesma lista e não são movimentos. */
function ler_trc20(array $l, array $a, array &$ord): array {
    $eu = $a['addr']; $m = [];
    foreach ($l as $t) {
        $tx = $t['transaction_id'] ?? ''; $de = $t['from'] ?? ''; $para = $t['to'] ?? '';
        if (($t['type'] ?? '') !== 'Transfer' || $tx === '' || ($de !== $eu && $para !== $eu)) continue;
        $c = (string)($t['token_info']['address'] ?? ''); $conh = TOKENS[TRON][$c] ?? null;
        $n = de_unidades((string)($t['value'] ?? '0'), (int)($t['token_info']['decimals'] ?? 0)); if ($n === null) continue;
        $k = "trc20|$tx|$c|$de|$para|{$t['value']}"; $h = substr(sha1($k), 0, 12); $ord[$h] = ($ord[$h] ?? 0) + 1;
        $dir = $de === $para ? 'self' : ($de === $eu ? 'out' : 'in');
        $m[] = ['uid' => sha1($k.'|'.$ord[$h]), 'txid' => $tx, 'bloco' => null, 'quando' => gmdate('Y-m-d H:i:s', intdiv((int)$t['block_timestamp'], 1000)), 'dir' => $dir, 'outro' => $dir === 'out' ? $para : $de, 'tipo' => 'token',
            'ativo' => $conh[0] ?? mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($t['token_info']['symbol'] ?? ''))) ?: '?', 0, 40), 'contrato' => $c, 'qtd' => $n, 'preco_id' => $conh[1] ?? null, 'ts' => (int)$t['block_timestamp']];
    }
    return $m;
}
/** Movimentos de TRX: transferências, TRX enviado a contratos e transferências internas. O resto (energia, votos, TRC-10) não move TRX entre carteiras. */
function ler_trx(array $l, array $a, array &$ord): array {
    $eu = $a['addr']; $m = [];
    $junta = function (string $tx, string $de, string $para, int|string $sun, string $tipo, int $ts, ?int $bloco, bool $falhou, string $k) use (&$m, $eu) {
        if ($tx === '' || $de === '' || $para === '' || ($de !== $eu && $para !== $eu) || (string)$sun === '0') return;
        $n = de_unidades((string)$sun, 6); if ($n === null) return;
        $dir = $de === $para ? 'self' : ($de === $eu ? 'out' : 'in');
        $m[] = ['uid' => sha1($k), 'txid' => $tx, 'bloco' => $bloco, 'quando' => gmdate('Y-m-d H:i:s', intdiv($ts, 1000)), 'dir' => $dir, 'outro' => $dir === 'out' ? $para : $de, 'tipo' => $tipo, 'ativo' => 'TRX', 'qtd' => $n, 'preco_id' => 'tron', 'falhou' => (int)$falhou, 'ts' => $ts];
    };
    foreach ($l as $t) {
        $ts = (int)($t['block_timestamp'] ?? 0);
        if (isset($t['internal_tx_id'])) {
            $junta((string)($t['tx_id'] ?? ''), tron_b58((string)($t['from_address'] ?? '')), tron_b58((string)($t['to_address'] ?? '')), $t['data']['call_value']['_'] ?? 0, 'interno', $ts, null, !empty($t['data']['rejected']), 'int|'.$t['internal_tx_id']); continue;
        }
        $c = $t['raw_data']['contract'][0] ?? []; $v = $c['parameter']['value'] ?? []; $tx = (string)($t['txID'] ?? '');
        $x = match ($c['type'] ?? '') { 'TransferContract' => [$v['to_address'] ?? '', $v['amount'] ?? 0], 'TriggerSmartContract' => [$v['contract_address'] ?? '', $v['call_value'] ?? 0], default => null };
        if ($x) $junta($tx, tron_b58((string)($v['owner_address'] ?? '')), tron_b58((string)$x[0]), $x[1], 'nativo', $ts, isset($t['blockNumber']) ? (int)$t['blockNumber'] : null, ($t['ret'][0]['contractRet'] ?? 'SUCCESS') !== 'SUCCESS', "trx|$tx");
    }
    return $m;
}

/** Vigilância: lê o que é posterior à última verificação. */
function ver_tron(array $v): int {
    $a = ['id' => $v['end_id'], 'addr' => $v['addr'], 'rede' => TRON]; $novos = 0; $marca = (int)$v['marca']; $desde = strtotime($v['desde'].' UTC') * 1000;
    $ini = max($desde, $marca - 60_000);
    foreach (['/trc20', ''] as $fim) {
        $ord = $tx = []; $cur = null;
        for ($p = 0; $p < 5; $p++) {
            $j = pedir_tron('/v1/accounts/'.$v['addr'].'/transactions'.$fim.'?'.http_build_query(['limit' => 200, 'only_confirmed' => 'true', 'order_by' => 'block_timestamp,desc', 'min_timestamp' => $ini] + ($cur ? ['fingerprint' => $cur] : [])));
            $l = $j['data'] ?? throw new Temporario('TronGrid: resposta inesperada', 60);
            foreach ($fim ? ler_trc20($l, $a, $ord) : ler_trx($l, $a, $ord) as $m) {
                $marca = max($marca, $m['ts']);
                // tokens não verificados e entradas ínfimas são quase sempre publicidade ou envenenamento de endereços
                if ($m['ts'] < $desde || !trim($m['qtd'], '0.') || !empty($m['falhou']) || !$m['preco_id'] || ($m['dir'] === 'in' && (float)$m['qtd'] < 0.01)) continue;
                $tx[$m['txid'].$m['dir'].($m['contrato'] ?? '')][] = $m;
            }
            $cur = $j['meta']['fingerprint'] ?? null; if (count($l) < 200 || !$cur) break;
        }
        if ($p === 5) intenso($v);
        foreach ($tx as $movs) $novos += alertar($v, $movs, true, $fim ? 'trc20' : 'trx');
    }
    q('UPDATE vigias SET marca=? WHERE id=?', [(string)$marca, $v['id']]);
    return $novos;
}

/** Transação procurada só pela hash. Usa os tokens conhecidos e o TRX. */
function tx_tron(string $txid): ?array {
    try { $i = pedir_tron('/wallet/gettransactioninfobyid', 0, ['value' => $txid]); if (!isset($i['blockTimeStamp'])) return null; $t = pedir_tron('/wallet/gettransactionbyid', 0, ['value' => $txid]); } catch (RuntimeException) { return null; }
    if (($t['ret'][0]['contractRet'] ?? 'SUCCESS') !== 'SUCCESS') return null;
    $l = []; $casas = ['USDT' => 6, 'USDC' => 6, 'USDDOLD' => 18, 'TUSD' => 18, 'WTRX' => 6];
    foreach ($i['log'] ?? [] as $g) {
        if (($g['topics'][0] ?? '') !== 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef' || !isset($g['topics'][2])) continue;
        $c = tron_b58((string)$g['address']); if (!$k = TOKENS[TRON][$c] ?? null) continue;
        $n = de_unidades(hex_dec((string)$g['data']), $casas[$k[0]]); if ($n !== null) $l[] = [tron_b58(substr($g['topics'][1], -40)), tron_b58(substr($g['topics'][2], -40)), $k[0], $k[1], $n];
    }
    $c = $t['raw_data']['contract'][0] ?? []; $v = $c['parameter']['value'] ?? [];
    if (($c['type'] ?? '') === 'TransferContract') $l[] = [tron_b58((string)$v['owner_address']), tron_b58((string)$v['to_address']), 'TRX', 'tron', de_unidades((string)$v['amount'], 6) ?? '0'];
    if (!$l) return null;
    $quando = gmdate('Y-m-d H:i:s', intdiv((int)$i['blockTimeStamp'], 1000)); $dia = substr($quando, 0, 10);
    foreach ($l as &$x) { $px = $dia < gmdate('Y-m-d') ? valor('SELECT usd FROM precos WHERE preco_id=? AND dia=?', [$x[3], $dia]) : preco_atual($x[3]); $x[5] = $px === null ? null : round((float)$x[4] * (float)$px, 2); } unset($x);
    usort($l, fn($a, $b) => [$b[5] ?? 0, (float)$b[4]] <=> [$a[5] ?? 0, (float)$a[4]]); [$de, $para, $at, , $q, $u] = $l[0];
    return ['rede' => TRON, 'addr' => $de, 'end_id' => 0, 'dir' => 'out', 'ativo' => $at, 'qtd' => $q, 'usd' => $u, 'quando' => $quando, 'outro' => $para, 'n' => 1, 'conf' => 1];
}

/** Etiquetas de exchanges na Tron, publicadas pelas próprias. */
function importar_tron(): void {
    foreach (file(__DIR__.'/../data/tron.tsv', FILE_IGNORE_NEW_LINES) ?: [] as $x) { $c = explode("\t", $x); if (count($c) === 6) q('INSERT OR IGNORE INTO etiquetas (fam,addr,propria,nome,cat,fonte,confianca,criado) VALUES (?,?,0,?,?,?,?,?)', [...$c, agora()]); }
}
