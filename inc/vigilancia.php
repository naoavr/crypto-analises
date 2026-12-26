<?php
defined('IDDCHAIN') or exit;

/* Vigilância de carteiras: verifica periodicamente, regista cada movimento novo e avisa por email e Telegram. */

const INTERVALOS = [1 => '1 minuto', 5 => '5 minutos', 15 => '15 minutos', 60 => '1 hora', 360 => '6 horas'];

function vigiar(int $end, string $nome, string $sentido, float $min, int $intervalo): bool {
    $e = linha('SELECT * FROM enderecos WHERE id=?', [$end]);
    if (!isset(INTERVALOS[$intervalo])) $intervalo = $e['fam'] === 'evm' ? 15 : 5;
    return q('INSERT INTO vigias (user_id,end_id,nome,sentido,min_usd,intervalo,desde,proxima,quem) VALUES (?,?,?,?,?,?,?,?,?) ON CONFLICT(user_id,end_id) DO UPDATE SET nome=excluded.nome,sentido=excluded.sentido,min_usd=excluded.min_usd,intervalo=excluded.intervalo,ativa=1,proxima=excluded.proxima',
        [dono(), $end, mb_substr(trim($nome), 0, 80), in_array($sentido, ['in', 'out'], true) ? $sentido : 'ambos', max(0, $min), $intervalo, agora(), agora(), $_SESSION['nome'] ?? ''])->rowCount() > 0;
}

/** Verifica a vigia mais atrasada. Devolve false se nenhuma estiver na hora. */
function passo_vigia(): bool {
    $v = linha('SELECT v.*, e.addr, e.rede, e.fam FROM vigias v JOIN enderecos e ON e.id=v.end_id JOIN utilizadores u ON u.id=v.user_id AND u.ativo=1 WHERE v.ativa=1 AND v.proxima<=?'.(redes_off() ? ' AND e.rede NOT IN ('.implode(',', redes_off()).')' : '').' ORDER BY v.proxima LIMIT 1', [agora()]);
    if (!$v) return false;
    $GLOBALS['dono'] = (int)$v['user_id']; // as etiquetas próprias que contam são as de quem vigia
    try {
        q('UPDATE vigias SET aviso=NULL WHERE id=?', [$v['id']]);
        $novos = match ($v['fam']) { 'btc' => ver_btc($v), 'tron' => ver_tron($v), default => ver_evm($v) };
        q('UPDATE vigias SET ultima=?, proxima=?, falhas=0 WHERE id=?', [agora(), agora($v['intervalo'] * 60), $v['id']]);
        if ($novos) pedir_recolha((int)$v['end_id']); // atualiza a ficha, o grafo e as provas
    } catch (Throwable $x) {
        if ($x instanceof PDOException || $x instanceof Error) error_log('nao crypto, vigilancia: '.$x->getMessage());
        $f = $v['falhas'] + 1;
        q('UPDATE vigias SET falhas=?, aviso=?, proxima=? WHERE id=?', [$f, mb_substr($x->getMessage(), 0, 300), agora(min(3600, 60 * 2 ** min($f, 6))), $v['id']]);
    } finally { unset($GLOBALS['dono']); }
    return true;
}

/** Mais movimento entre verificações do que se consegue ler: é dito, para ninguém contar com alertas que faltam. */
function intenso(array $v): void { q('UPDATE vigias SET aviso=? WHERE id=?', ['Movimento muito intenso: podem faltar alertas. Reduza o intervalo de verificação.', $v['id']]); }

function ver_btc(array $v): int {
    $fontes = preg_split('/[\s,]+/', trim(def('esplora', 'https://blockstream.info/api, https://mempool.space/api')));
    $base = rtrim($fontes[$v['falhas'] % count($fontes)], '/').'/address/'.$v['addr'];
    $s = obter_json($base); $c = $s['chain_stats'] ?? throw new Temporario('Resposta inesperada da fonte Bitcoin'); $m = $s['mempool_stats'] ?? ['tx_count' => 0];
    $marca = $c['tx_count'].'|'.$m['tx_count'].'|'.($m['funded_txo_sum'] ?? 0).'|'.($m['spent_txo_sum'] ?? 0);
    q('UPDATE enderecos SET saldo=?, tx_total=? WHERE id=?', [sat($c['funded_txo_sum'] - $c['spent_txo_sum']), $c['tx_count'], $v['end_id']]);
    if ($marca === $v['marca']) return 0; // nada mudou: poupa o segundo pedido
    $novos = 0; $vistas = []; $cur = null; $antiga = null;
    for ($p = 0; $p < 8; $p++) { // com muito movimento entre verificações, recua até à última
        $txs = obter_json($base.($cur ? "/txs/chain/$cur" : '/txs'), (int)$v['end_id']);
        $conf = 0;
        foreach ($txs as $t) {
            $ok = !empty($t['status']['confirmed']); $vistas[$t['txid']] = true;
            if ($ok) { $conf++; $cur = $t['txid']; $antiga = $t['status']['block_time']; if ($antiga < strtotime($v['desde'])) continue; }
            [$movs] = ler_tx_btc($t, $v['addr']); $novos += alertar($v, $movs, $ok);
        }
        if ($conf < 25 || $antiga < strtotime($v['ultima'] ?? $v['desde']) - 7200) break;
    }
    if ($p === 8) intenso($v);
    // por confirmar que desapareceram: substituídas (RBF) ou abandonadas pela rede
    foreach (linhas("SELECT id,txid FROM alertas WHERE vigia_id=? AND estado='por_confirmar' AND criado<?", [$v['id'], agora(-600)]) as $a)
        if (!isset($vistas[$a['txid']]) && $p < 8) q("UPDATE alertas SET estado='desaparecida' WHERE id=?", [$a['id']]);
    q('UPDATE vigias SET marca=? WHERE id=?', [$marca, $v['id']]);
    return $novos;
}

function ver_evm(array $v): int {
    $a = ['id' => $v['end_id'], 'addr' => $v['addr'], 'rede' => $v['rede']]; $novos = 0; $bloco = (int)$v['marca']; $por = $bloco ? 1000 : 100;
    foreach (['txlist', 'txlistinternal', 'tokentx'] as $acao) {
        $l = pedir_evm((int)$v['rede'], ['action' => $acao, 'startblock' => max(0, (int)$v['marca'] - 20), 'endblock' => 2000000000, 'page' => 1, 'offset' => $por, 'sort' => 'desc', 'module' => 'account', 'address' => $v['addr']], 0);
        if ($bloco && count($l) >= $por) intenso($v);
        $ord = []; $tx = [];
        foreach (ler_evm($l, $a, $acao, $ord) as $m) {
            $bloco = max($bloco, (int)$m['bloco']);
            // tokens não verificados e valores a zero são quase sempre publicidade ou envenenamento de endereços
            if ($m['quando'] < $v['desde'] || !trim($m['qtd'], '0.') || !empty($m['falhou']) || !$m['preco_id']) continue;
            $tx[$m['txid'].$m['dir'].$m['contrato']][] = $m;
        }
        foreach ($tx as $movs) $novos += alertar($v, $movs, true, $acao);
    }
    q('UPDATE vigias SET marca=? WHERE id=?', [(string)$bloco, $v['id']]);
    return $novos;
}

/** Junta os movimentos de uma transação num só alerta. Devolve 1 se houver novidade. */
function alertar(array $v, array $movs, bool $confirmada, string $origem = ''): int {
    $m = $movs[0] ?? null;
    if (!$m || $m['dir'] === 'self' || ($v['sentido'] !== 'ambos' && $v['sentido'] !== $m['dir'])) return 0;
    $uid = $m['txid'].'|'.$m['dir'].'|'.($m['contrato'] ?? '').'|'.$origem;
    $ja = linha('SELECT id,estado FROM alertas WHERE vigia_id=? AND uid=?', [$v['id'], $uid]);
    if ($ja) { // ao confirmar não há aviso novo, mas a ficha tem de ser atualizada
        if (!$confirmada || $ja['estado'] === 'confirmada') return 0;
        q("UPDATE alertas SET estado='confirmada', quando=? WHERE id=?", [$m['quando'], $ja['id']]); return 1;
    }
    $s = null; $n = 0; foreach ($movs as $x) $s = somadec_passo($s, $n++, $x['qtd']); $q = somadec_fim($s, $n) ?? '0';
    $px = preco_atual($m['preco_id']); $usd = $px === null ? null : round((float)$q * $px, 2);
    if ($usd !== null && $usd < $v['min_usd']) return 0;
    $outros = array_values(array_unique(array_filter(array_column($movs, 'outro'), fn($o) => !in_array($o, ESPECIAIS, true))));
    $id = identificar($v['fam'], $outros); $nomes = []; $grave = 0;
    foreach ($id as $i) {
        $c = categoria($i); if (!$c) continue;
        $nomes[] = ($c === 'sancao' ? 'sancionado: '.$i['sancao_nome'] : mb_strtolower(CATEGORIAS[$c][0]).': '.($i['etq'][0]['grupo'] ?? $i['etq'][0]['nome']));
        $grave = max($grave, $c === 'sancao' ? 2 : CATEGORIAS[$c][1]);
    }
    q('INSERT INTO alertas (vigia_id,uid,txid,quando,dir,ativo,qtd,usd,outros,ident,grave,estado,criado) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', [$v['id'], $uid, $m['txid'], $m['quando'], $m['dir'], $m['ativo'], $q, $usd,
        implode(' ', array_slice($outros, 0, 5)), implode('; ', array_slice($nomes, 0, 4)), $grave, $confirmada ? 'confirmada' : 'por_confirmar', agora()]);
    return 1;
}

function preco_atual(?string $id): ?float {
    static $c = [];
    if (!$id) return null;
    if (isset($c[$id]) && $c[$id][0] > time() - 600) return $c[$id][1];
    try { $p = obter_json(rtrim(def('precos_url', 'https://coins.llama.fi'), '/')."/prices/current/coingecko:$id")['coins']["coingecko:$id"]['price'] ?? null; } catch (RuntimeException) { $p = null; }
    $p ??= valor('SELECT usd FROM precos WHERE preco_id=? ORDER BY dia DESC LIMIT 1', [$id]);
    $c[$id] = [time(), $p === null ? null : (float)$p];
    return $c[$id][1];
}

/* ---------- envio ---------- */

function email_pronto(array $u): bool { return $u['email'] !== '' && def('av_smtp') !== ''; }
function telegram_pronto(array $u): bool { return $u['tg_chat'] !== '' && def('av_tg_token') !== ''; }

/** Envia os alertas por enviar, agrupados. Cada canal tem o seu estado: uma falha num não repete o outro. */
function passo_avisos(): bool {
    $u = linha('SELECT u.* FROM utilizadores u WHERE u.ativo=1 AND u.tentar<=? AND EXISTS (SELECT 1 FROM alertas a JOIN vigias v ON v.id=a.vigia_id WHERE v.user_id=u.id AND (a.email=0 OR a.tg=0)) LIMIT 1', [time()]);
    if (!$u) return false;
    $falhou = false;
    foreach (['email' => email_pronto($u), 'tg' => telegram_pronto($u)] as $canal => $pronto) {
        $l = linhas("SELECT a.*, v.nome, e.addr, e.rede FROM alertas a JOIN vigias v ON v.id=a.vigia_id JOIN enderecos e ON e.id=v.end_id WHERE a.$canal=0 AND v.user_id=? ORDER BY a.id LIMIT 200", [$u['id']]);
        if (!$l) continue;
        $ids = implode(',', array_map('intval', array_column($l, 'id')));
        if (!$pronto) { q("UPDATE alertas SET $canal=2 WHERE id IN ($ids)"); continue; } // canal desligado: não acumula para o dia em que for ligado
        try {
            [$t, $c] = texto_avisos($l, (bool)$u['discreto']);
            $canal === 'email' ? enviar_email($u['email'], $t, $c) : enviar_telegram($u['tg_chat'], "$t\n\n$c");
            q("UPDATE alertas SET $canal=1 WHERE id IN ($ids)"); q("UPDATE utilizadores SET erro_$canal='' WHERE id=?", [$u['id']]);
        } catch (Throwable $x) { q("UPDATE utilizadores SET erro_$canal=? WHERE id=?", [gmdate('Y-m-d H:i').' UTC: '.mb_substr($x->getMessage(), 0, 250), $u['id']]); $falhou = true; }
    }
    if ($falhou) q('UPDATE utilizadores SET tentar=? WHERE id=?', [time() + 300, $u['id']]);
    return true;
}
function texto_avisos(array $l, bool $discreto): array {
    $n = count($l); $g = count(array_filter($l, fn($a) => $a['grave'] == 2)); $url = def('url_site') !== '' ? def('url_site').'/index.php?p=vigilancia' : '';
    $t = $n === 1 ? 'Movimento na carteira '.($l[0]['nome'] ?: curto($l[0]['addr'])) : "$n movimentos em carteiras vigiadas";
    if ($discreto) return [nome_plataforma().': '.($n === 1 ? 'há um alerta novo' : "há $n alertas novos"), 'Entre na plataforma para ver o detalhe.'.($url ? "\n$url" : '')];
    $c = '';
    foreach (array_slice($l, 0, 10) as $a) {
        $c .= ($a['nome'] !== '' ? $a['nome']."\n" : '').REDES[$a['rede']][0].' '.$a['addr']."\n".($a['dir'] === 'out' ? 'ENVIOU ' : 'RECEBEU ').n_qtd($a['qtd']).' '.$a['ativo'].($a['usd'] !== null ? ' (cerca de '.n_usd($a['usd']).')' : '')."\n"
            .($a['outros'] !== '' ? ($a['dir'] === 'out' ? 'Para: ' : 'De: ').str_replace(' ', ', ', $a['outros'])."\n" : '').($a['ident'] !== '' ? 'ATENÇÃO, '.$a['ident']."\n" : '')
            .data($a['quando']).' UTC, '.($a['estado'] === 'confirmada' ? 'confirmada' : 'ainda por confirmar')."\n".link_tx((int)$a['rede'], $a['txid'])."\n\n";
    }
    if ($n > 10) $c .= 'E mais '.($n - 10)." movimentos.\n\n";
    return [($g ? 'ALERTA GRAVE: ' : '').$t, $c.($url ? "Ver na plataforma: $url" : '')];
}
function enviar_telegram(string $chat, string $t): void {
    $c = curl_init(rtrim(def('av_tg_api', 'https://api.telegram.org'), '/').'/bot'.def('av_tg_token').'/sendMessage');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POSTFIELDS => http_build_query(['chat_id' => $chat, 'text' => mb_substr($t, 0, 4000), 'disable_web_page_preview' => 'true'])]);
    $r = curl_exec($c); $j = json_decode((string)$r, true);
    if (empty($j['ok'])) throw new RuntimeException('Telegram: '.($j['description'] ?? (curl_error($c) ?: 'sem resposta')));
}
/** Cliente SMTP mínimo: TLS direto (465) ou STARTTLS, com autenticação. */
function enviar_email(string $destino, string $assunto, string $corpo): void {
    $para = array_values(array_filter(preg_split('/[\s,;]+/', $destino), fn($x) => filter_var($x, FILTER_VALIDATE_EMAIL)));
    if (!$para) throw new RuntimeException('Endereço de email de destino inválido.');
    $h = def('av_smtp'); $p = (int)def('av_porta', '587'); $seg = def('av_seg', 'starttls'); $u = def('av_user'); $de = def('av_de') ?: (filter_var($u, FILTER_VALIDATE_EMAIL) ? $u : $para[0]);
    $f = @stream_socket_client(($seg === 'tls' ? 'tls://' : 'tcp://')."$h:$p", $en, $es, 15, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['peer_name' => $h, 'SNI_enabled' => true]]));
    if (!$f) throw new RuntimeException("Email: não foi possível ligar a $h:$p. $es");
    stream_set_timeout($f, 20);
    $ler = function (array $ok, string $passo) use ($f): string {
        $r = ''; do { $l = fgets($f, 2048); if ($l === false) throw new RuntimeException("Email: o servidor não respondeu ($passo)."); $r .= $l; } while (isset($l[3]) && $l[3] === '-');
        if (!in_array((int)$r, $ok, true)) throw new RuntimeException("Email, $passo: ".trim(mb_substr(mb_convert_encoding($r, 'UTF-8', 'UTF-8'), 0, 160)));
        return $r;
    };
    $dizer = function (string $c, array $ok, string $passo) use ($f, $ler): string { fwrite($f, "$c\r\n"); return $ler($ok, $passo); };
    try {
        $eu = preg_replace('/[^A-Za-z0-9.-]/', '', gethostname() ?: 'localhost') ?: 'localhost';
        $ler([220], 'ligação'); $dizer("EHLO $eu", [250], 'apresentação');
        if ($seg === 'starttls') { $dizer('STARTTLS', [220], 'TLS'); if (!@stream_socket_enable_crypto($f, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('Email: falhou a ligação segura (certificado inválido?).'); $dizer("EHLO $eu", [250], 'apresentação'); }
        if ($u !== '') { $dizer('AUTH LOGIN', [334], 'autenticação'); $dizer(base64_encode($u), [334], 'autenticação'); $dizer(base64_encode(def('av_pass')), [235], 'autenticação'); }
        $dizer("MAIL FROM:<$de>", [250], 'remetente'); foreach ($para as $x) $dizer("RCPT TO:<$x>", [250, 251], 'destinatário'); $dizer('DATA', [354], 'mensagem');
        fwrite($f, "From: =?UTF-8?B?".base64_encode(nome_plataforma())."?= <$de>\r\nTo: ".implode(', ', $para)."\r\nSubject: ".mb_encode_mimeheader(str_replace(["\r", "\n"], ' ', $assunto), 'UTF-8', 'B')."\r\nDate: ".date('r')."\r\nMessage-ID: <".bin2hex(random_bytes(12))."@$eu>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($corpo))."\r\n.\r\n");
        $ler([250], 'envio'); fwrite($f, "QUIT\r\n");
    } finally { fclose($f); }
}
/** Alertas por ler da pessoa com sessão aberta. */
function por_ler(): int { return (int)valor('SELECT COUNT(*) FROM alertas a JOIN vigias v ON v.id=a.vigia_id WHERE a.lido=0 AND v.user_id=?', [dono()]); }
/** O cron correu nos últimos minutos? Sem ele não há vigilância com a plataforma fechada. */
function cron_ativo(): bool { return (int)def('cron_visto', '0') > time() - 300; }
