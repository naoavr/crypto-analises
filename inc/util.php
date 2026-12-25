<?php
defined('IDDCHAIN') or exit;

/* Redes suportadas. 'pago' = na Etherscan só com plano pago; na Blockscout todas funcionam com a chave gratuita, exceto a BNB. */
const TRON = 195; // número da moeda no registo SLIP-44; não colide com nenhuma das redes EVM usadas
const REDES = [
    0     => ['Bitcoin', 'BTC', 'bitcoin', 'https://mempool.space'],
    TRON  => ['Tron', 'TRX', 'tron', 'https://tronscan.org'],
    1     => ['Ethereum', 'ETH', 'ethereum', 'https://etherscan.io'],
    137   => ['Polygon', 'POL', 'polygon-ecosystem-token', 'https://polygonscan.com'],
    42161 => ['Arbitrum One', 'ETH', 'ethereum', 'https://arbiscan.io'],
    10    => ['Optimism', 'ETH', 'ethereum', 'https://optimistic.etherscan.io'],
    8453  => ['Base', 'ETH', 'ethereum', 'https://basescan.org'],
    100   => ['Gnosis', 'xDAI', 'xdai', 'https://gnosisscan.io'],
    56    => ['BNB Smart Chain', 'BNB', 'binancecoin', 'https://bscscan.com'],
];
const PAGO_ETHERSCAN = [10, 8453, 100, 56];
const SEM_BLOCKSCOUT = [56];

/* Contratos conhecidos: só estes contam como verdadeiros (há milhares de tokens falsos com o nome "USDT"). */
const TOKENS = [
    TRON => ['TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t' => ['USDT', 'tether'], 'TEkxiTehnzSmSe2XqrBj4w32RUN966rdz8' => ['USDC', 'usd-coin'], 'TPYmHEhy5n8TCEfYGqW2rPxsghSfzghPDn' => ['USDDOLD', 'usdd'],
             'TUpMhErZL2fhh4sVNULAbNKLokS4GjC1F4' => ['TUSD', 'true-usd'], 'TNUC9Qb1rRpS5CbWLmNMxXBjyFoydXjWFR' => ['WTRX', 'tron']],
    1 => ['0xdac17f958d2ee523a2206206994597c13d831ec7' => ['USDT', 'tether'], '0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48' => ['USDC', 'usd-coin'],
          '0x6b175474e89094c44da98b954eedeac495271d0f' => ['DAI', 'dai'], '0xc02aaa39b223fe8d0a0e5c4f27ead9083c756cc2' => ['WETH', 'ethereum'],
          '0x2260fac5e5542a773aa44fbcfedf7c193bc2c599' => ['WBTC', 'wrapped-bitcoin']],
    137 => ['0xc2132d05d31c914a87c6611c10748aeb04b58e8f' => ['USDT', 'tether'], '0x3c499c542cef5e3811e1192ce70d8cc03d5c3359' => ['USDC', 'usd-coin'],
            '0x2791bca1f2de4661ed88a30c99a7a9449aa84174' => ['USDC.e', 'usd-coin']],
    42161 => ['0xfd086bc7cd5c481dcc9c85ebe478a1c0b69fcbb9' => ['USDT', 'tether'], '0xaf88d065e77c8cc2239327c5edb3a432268e5831' => ['USDC', 'usd-coin']],
    10 => ['0x94b008aa00579c1307b0ef2c499ad98a8ce58e58' => ['USDT', 'tether'], '0x0b2c639c533813f4aa9d7837caf62653d097ff85' => ['USDC', 'usd-coin']],
    8453 => ['0x833589fcd6edb6e08f4c7c32d4f71b54bda02913' => ['USDC', 'usd-coin']],
    56 => ['0x55d398326f99059ff775485246999027b3197955' => ['USDT', 'tether']],
];

/* chave => [nome, gravidade]: 2 = grave, 1 = atenção, 0 = informativo */
const CATEGORIAS = [
    'hackers' => ['Grupo de hackers', 2],
    'terrorismo' => ['Financiamento de terrorismo', 2], 'ransomware' => ['Ransomware', 2], 'roubo' => ['Roubo / hack', 2],
    'burla' => ['Burla', 2], 'extorsao' => ['Extorsão', 2], 'mixer' => ['Mixer / CoinJoin', 1], 'bloqueado' => ['Bloqueado pelo emissor', 1],
    'sancao_hist' => ['Já constou como sancionado', 1], 'suspeito' => ['Suspeito', 1], 'exchange' => ['Exchange', 0], 'servico' => ['Serviço', 0],
    'mercado' => ['Mercado', 0], 'jogo' => ['Jogo', 0], 'defi' => ['DeFi', 0], 'mineracao' => ['Mineração', 0], 'pessoa' => ['Pessoa / entidade', 0], 'outro' => ['Outro', 0],
];

function e(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function agora(int $mais = 0): string { return gmdate('Y-m-d H:i:s', time() + $mais); }
function url(string $p, array $a = []): string {
    if (!empty($GLOBALS['caso_ctx']) && in_array($p, ['ver', 'csv', 'acao'], true)) $a += ['caso' => $GLOBALS['caso_ctx']]; // mantém o processo ao navegar
    return 'index.php?'.http_build_query(['p' => $p] + $a);
}
function ir(string $u): never { header("Location: $u"); exit; }
function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(20)); }
function campo_csrf(): string { return '<input type="hidden" name="csrf" value="'.csrf().'">'; }
function verificar_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '-', (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Sessão expirada. Volte atrás e atualize a página.'); }
}
function aviso(string $t, string $tipo = 'ok'): void { $_SESSION['avisos'][] = [$tipo, $t]; }

/** Unidades inteiras (string) para decimal com 18 casas, sem perda por vírgula flutuante. Null se não couber na base de dados. */
function de_unidades(string $v, int $casas): ?string {
    if (!preg_match('/^\d+$/', $v) || $casas < 0 || $casas > 255) return null;
    $v = str_pad(ltrim($v, '0'), $casas + 1, '0', STR_PAD_LEFT);
    $int = $casas ? substr($v, 0, -$casas) : $v;
    $dec = $casas ? substr($v, -$casas) : '';
    if (strlen($int) > 46) return null;
    return $int.'.'.str_pad(substr($dec, 0, 18), 18, '0');
}
function n_int(mixed $n): string { return $n === null ? '–' : number_format((float)$n, 0, ',', ' '); }
function n_qtd(?string $v): string {
    if ($v === null) return '–';
    $neg = str_starts_with($v, '-'); $v = ltrim($v, '-');
    [$i, $d] = array_pad(explode('.', $v), 2, '');
    $d = rtrim(substr($d, 0, 8), '0');
    if ($d === '' && ltrim($i, '0') === '' && trim($v, '0.') !== '') return '< 0,00000001';
    return ($neg ? '-' : '').preg_replace('/\B(?=(\d{3})+$)/', ' ', $i).($d !== '' ? ','.$d : '');
}
function n_usd(mixed $v): string { return $v === null ? '–' : number_format((float)$v, 2, ',', ' ').' $'; }
function data(?string $d, bool $hora = true): string { return $d ? substr($d, 0, $hora ? 16 : 10) : '–'; }
function curto(string $a): string { return strlen($a) > 24 ? substr($a, 0, 10).'…'.substr($a, -8) : $a; }
function link_tx(int $rede, string $tx): string { return REDES[$rede][3].($rede === TRON ? '/#/transaction/' : '/tx/').$tx; }
function link_end(int $rede, string $a): string { return REDES[$rede][3].($rede === TRON ? '/#/address/' : '/address/').$a; }
/** Família do endereço: define a fonte dos dados e as etiquetas que se lhe aplicam. */
function fam_de(int|string $rede): string { return match ((int)$rede) { 0 => 'btc', TRON => 'tron', default => 'evm' }; }
/** Redes a usar para um endereço. Só nos 0x há escolha: o mesmo endereço existe em várias redes. */
function redes_de(string $fam, array $escolhidas): array {
    return match ($fam) { 'btc' => [0], 'tron' => [TRON], default => array_values(array_filter(array_map('intval', $escolhidas), fn($r) => isset(REDES[$r]) && fam_de($r) === 'evm')) };
}
/** Saldo para tabelas. Na Tron o que interessa é quase sempre o USDT, por isso vem primeiro. */
function saldo(array $x): string {
    $m = n_qtd($x['saldo']).' '.e(REDES[$x['rede']][1]);
    return (int)$x['rede'] === TRON && ($x['usdt'] ?? null) !== null ? n_qtd($x['usdt']).' USDT<small>'.$m.'</small>' : $m;
}

/* ---------- pequenos blocos de HTML ---------- */
function marcas(array $i): string {
    $h = isset($i['sancao']) ? '<span class="marca-e g2" title="Lista OFAC · '.e($i['sancao_nome']).'">Sancionado'.($i['sancao_nome'] !== '' ? ': '.e(mb_strimwidth($i['sancao_nome'], 0, 34, '…')) : '').'</span> ' : '';
    foreach ($i['etq'] ?? [] as $x) {
        $c = CATEGORIAS[$x['cat']] ?? [$x['cat'], 0];
        $h .= '<span class="marca-e g'.$c[1].'" title="'.e($c[0].($x['propria'] ? ' · própria' : ' · pública').($x['fonte'] ? ' · '.$x['fonte'] : '')).'">'.e(mb_strimwidth($x['nome'], 0, 34, '…')).'</span> ';
    }
    return $h;
}
const SIGLAS = [0 => 'BTC', TRON => 'TRX', 1 => 'ETH', 137 => 'POL', 42161 => 'ARB', 10 => 'OP', 8453 => 'BASE', 100 => 'GNO', 56 => 'BNB'];
/** Seletor de várias redes 0x. O app.js mostra no botão a rede reconhecida pelo endereço; sem JavaScript, abre e escolhe-se à mão. $livre: há vários endereços, a escolha está sempre disponível. */
function seletor_redes(string $nome, string $classe = '', ?array $on = null, bool $livre = false): string {
    $rs = redes_evm(); $es = def('evm_fonte', 'blockscout') === 'etherscan'; $pago = $es ? PAGO_ETHERSCAN : SEM_BLOCKSCOUT; $on ??= [array_key_first($rs) ?? 0]; $l = '';
    foreach ($rs as $k => $r) { $p = in_array($k, $pago, true); $fora = $p && !$es; // na Blockscout não há como a consultar
        $l .= '<label class="redes-l"><input type="checkbox" name="'.$nome.'" value="'.$k.'"'.(in_array($k, $on, true) && !$fora ? ' checked' : '').($fora ? ' disabled' : '').'><span class="rb rb-'.$k.'" aria-hidden="true">'.SIGLAS[$k].'</span><span>'.e($r[0]).'</span>'.($p ? '<small>'.($es ? 'Plano pago' : 'Chave paga').'</small>' : '').'</label>'; }
    if (!$rs && $livre) return '';
    return '<details class="redes-s '.$classe.'" data-redes'.($livre ? ' data-livre' : '').(rede_ativa(0) ? '' : ' data-sem-btc').(rede_ativa(TRON) ? '' : ' data-sem-tron').'><summary><span class="rb-g" data-marcas></span><span class="redes-t"><small>'.($livre ? 'Redes dos endereços 0x' : 'Rede').'</small><b data-resumo>'.($livre ? 'Escolher' : 'Automática').'</b></span><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg></summary>'
        .'<div class="redes-p"><div class="redes-c"><b>Redes a analisar</b><button type="button" data-todas>Escolher todas</button></div>'.($l ?: '<p class="dica">As redes 0x estão desativadas.</p>')
        .($rs && def('evm_chave') === '' ? '<p class="dica">Falta a chave de API para as redes 0x. '.(e_admin() ? '<a href="'.url('definicoes', ['sec' => 'ligacoes']).'">Configurar chave gratuita</a>' : 'Peça ao administrador.').'</p>' : '').'</div></details>';
}
/** Lista de redes; o app.js acerta-a pelo endereço escrito. O servidor confirma sempre pelo formato. */
function escolher_rede(string $nome): string {
    $h = '<select name="'.$nome.'" aria-label="Rede">'; foreach (REDES as $k => $r) if (rede_ativa($k)) $h .= '<option value="'.$k.'">'.e($r[0]).'</option>'; return $h.'</select>';
}
function estado(array $x): string {
    return match ($x['estado']) { 'pronto' => $x['completo'] ? 'Completa' : 'Parcial', 'erro' => '<span class="t2">Erro</span>', 'pendente' => 'Em fila', default => 'A recolher' };
}
function paginas(int $total, int $por, int $pag, array $arg): string {
    $u = max(1, (int)ceil($total / $por)); if ($u === 1) return '';
    return '<nav class="pag">'.($pag > 1 ? '<a href="'.e(url('ver', ['pag' => $pag - 1] + $arg)).'">Anterior</a>' : '<span></span>')."<span>Página $pag de $u</span>"
        .($pag < $u ? '<a href="'.e(url('ver', ['pag' => $pag + 1] + $arg)).'">Seguinte</a>' : '<span></span>').'</nav>';
}
function celula_outro(array $a, string $o, array $ident): string {
    if (in_array($o, ['coinbase', 'desconhecido', 'outros', ''], true)) return '<td>'.['coinbase' => 'Recompensa de mineração', 'desconhecido' => 'Script sem endereço', 'outros' => 'Restantes participantes', '' => '–'][$o].'<td><td>';
    return '<td><span class="mono" title="'.e($o).'">'.e(curto($o)).'</span><td>'.(marcas($ident[$o] ?? []) ?: '')
        .'<td class="acoes"><button class="leve" data-copiar="'.e($o).'">Copiar</button><form method="post" action="'.url('analisar').'">'.campo_csrf()
        .'<input type="hidden" name="endereco" value="'.e($o).'">'.($a['rede'] ? '<input type="hidden" name="redes[]" value="'.$a['rede'].'">' : '').(!empty($GLOBALS['caso_ctx']) ? '<input type="hidden" name="caso" value="'.$GLOBALS['caso_ctx'].'">' : '').'<button class="leve">Analisar</button></form>';
}
function ativo(array $x, mixed $conhecido): string {
    return '<span title="'.e($x['contrato']).'">'.e($x['ativo']).'</span>'.($x['contrato'] !== '' && !$conhecido ? ' <span class="marca-e g1" title="Contrato '.e($x['contrato']).'">não verificado</span>' : '');
}
function par(?string $q, mixed $u): string { return !trim((string)$q, '0.') ? '–' : n_qtd($q).($u !== null && (float)$u ? '<small>'.n_usd($u).'</small>' : ''); }
