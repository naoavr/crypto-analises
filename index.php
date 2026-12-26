<?php
const IDDCHAIN = 1;
if (!is_file(__DIR__.'/config.php')) { header('Location: instalar.php'); exit; }
require __DIR__.'/config.php';
require __DIR__.'/inc/boot.php';
atualizar_esquema();
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: no-referrer'); header('Cache-Control: no-store');
if (!empty($_COOKIE['naocrypto']) || def('seo_indexar') !== '1' || !in_array($_GET['p'] ?? '', ['', 'casos'], true)) header('X-Robots-Tag: noindex, nofollow');
$https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('naocrypto');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
session_start();
$p = (string)($_GET['p'] ?? 'casos');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';

$aqui = ($https ? 'https' : 'http').'://'.preg_replace('/[^A-Za-z0-9.:-]/', '', $_SERVER['HTTP_HOST'] ?? '').rtrim(dirname(strtok($_SERVER['REQUEST_URI'] ?? '/', '?').'x'), '/');
$erro = '';
if (!empty($_SESSION['uid'])) { // confirmado a cada pedido: retirar o acesso ou repor a palavra-passe tem efeito imediato
    $u = conta(); $passou = time() - (int)($_SESSION['visto'] ?? time());
    if (!$u || !$u['ativo'] || (int)$u['sessao'] !== (int)($_SESSION['sv'] ?? 0) || $passou > 60 * (int)def('sessao_min', '480')) {
        $erro = $u && $u['ativo'] && $passou > 60 ? 'A sessão terminou por inatividade.' : 'A sessão terminou. Entre de novo.'; $_SESSION = []; session_regenerate_id(true);
        if ($post) { $post = false; http_response_code(401); }
    } elseif (!in_array($p, ['tick', 'novos'], true) || !isset($_SESSION['visto'])) $_SESSION['visto'] = time(); // o que a página pede sozinha não conta como atividade
}
if (empty($_SESSION['uid'])) {
    if ($post) {
        verificar_csrf();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        // a tentativa é contada antes de se verificar a palavra-passe: pedidos em simultâneo não passam o limite
        $vez = transacao(function () use ($ip) {
            q('DELETE FROM entradas_falhadas WHERE quando<?', [agora(-86400)]);
            if (valor('SELECT COUNT(*) FROM entradas_falhadas WHERE ip=? AND quando>?', [$ip, agora(-900)]) >= 8) return 0;
            q('INSERT INTO entradas_falhadas VALUES (?,?)', [$ip, agora()]); return (int)bd()->lastInsertId();
        });
        if (!$vez) $erro = 'Demasiadas tentativas. Aguarde 15 minutos.';
        else {
            $u = linha('SELECT * FROM utilizadores WHERE nome=? AND ativo=1', [(string)($_POST['nome'] ?? '')]);
            // sem utilizador, verifica-se na mesma contra outro hash: o tempo de resposta não revela que contas existem
            $certa = password_verify((string)($_POST['senha'] ?? ''), $u['hash'] ?? (string)valor('SELECT hash FROM utilizadores ORDER BY id LIMIT 1'));
            if ($u && $certa) { q('DELETE FROM entradas_falhadas WHERE rowid=?', [$vez]); session_regenerate_id(true); $_SESSION['uid'] = $u['id']; $_SESSION['nome'] = $u['nome']; $_SESSION['sv'] = (int)$u['sessao']; $_SESSION['visto'] = time();
                q('UPDATE utilizadores SET ultima=? WHERE id=?', [agora(), $u['id']]); if ($u['papel'] === 'admin' && def('url_site') === '') def_gravar('url_site', $aqui); registar('Entrada'); ir('index.php'); }
            // o nome escrito não vai para o registo quando não existe: por engano, pode ser uma palavra-passe
            registar('Entrada falhada', $u ? '' : 'Utilizador inexistente ou sem acesso', null, $u['nome'] ?? 'desconhecido');
            if (valor('SELECT COUNT(*) FROM entradas_falhadas WHERE ip=? AND quando>?', [$ip, agora(-900)]) == 8) registar('Entradas bloqueadas', '8 tentativas falhadas: 15 minutos sem poder entrar a partir deste IP', null, 'sistema');
            $erro = 'Utilizador ou palavra-passe incorretos.';
        }
    }
    if (in_array($p, ['tick', 'novos', 'grafo', 'no', 'ligacao', 'grafo_pos'], true)) { http_response_code(401); exit; }
    require __DIR__.'/inc/v_entrar.php'; exit;
}
if ($post) verificar_csrf();
if (conta()['trocar'] && !in_array($p, ['conta', 'sair', 'tema'], true)) ir(url('conta'));
if (in_array($p, ['utilizadores', 'definicoes', 'atualizar'], true) && !e_admin()) { registar('Acesso recusado', $p); aviso('Essa área é só para administradores.', 'erro'); ir('index.php'); }
$caso = null;
if ($cid = (int)($_POST['caso'] ?? $_GET['caso'] ?? 0)) {
    $caso = meu_caso($cid);
    if (!$caso) { aviso('Esse processo não existe na sua área de trabalho.', 'erro'); ir('index.php'); }
    $GLOBALS['caso_ctx'] = $cid;
}
$fechado = $caso && $caso['estado'] === 'fechado';
const AVISO_FECHADO = 'Este processo está fechado: só pode ser consultado. Para o alterar, reabra-o em Dados do processo.';
if ($fechado && ($p === 'interveniente' || ($post && ($p === 'analisar' || ($p === 'caso_acao' && !in_array($_POST['acao'] ?? '', ['provas', 'apagar'], true) && !(($_POST['acao'] ?? '') === 'dados' && ($_POST['estado'] ?? '') === 'aberto')))))) { aviso(AVISO_FECHADO, 'erro'); ir(url('caso', ['caso' => $cid, 'aba' => 'dados'])); }
$de_volta = $caso ? url('caso', ['caso' => $cid]) : url('enderecos');

switch ($p) {
case 'tick': // chamado pela página enquanto há recolhas: avança a fila mesmo sem cron
    if (!$post) { http_response_code(405); exit; }
    session_write_close(); set_time_limit(90); trabalhar(5);
    $id = (int)($_POST['id'] ?? 0);
    $r = $caso ? linha("SELECT COUNT(*) total, COALESCE(SUM(e.estado IN ('pendente','a_recolher')),0) faltam, COALESCE(SUM(e.tx_lidas),0) lidas,
        (SELECT COUNT(*) FROM rastreios WHERE caso_id=c.caso_id AND estado='ativo') rastreios FROM caso_enderecos c JOIN enderecos e ON e.id=c.end_id WHERE c.caso_id=?", [$cid]) : ($id ? (meu_end($id) ? linha('SELECT estado,tx_lidas,tx_total,aviso FROM enderecos WHERE id=?', [$id]) : ['estado' => 'erro']) : ['estado' => valor("SELECT COUNT(*) FROM enderecos WHERE estado IN ('pendente','a_recolher') AND id IN ".meus_ends()) ? 'a_recolher' : 'pronto']);
    header('Content-Type: application/json'); echo json_encode($r); exit;

case 'analisar':
    if (!$post) ir($de_volta);
    try {
        [$fam, $addr] = ler_endereco((string)($_POST['endereco'] ?? ''));
        $redes = redes_de($fam, (array)($_POST['redes'] ?? []));
        if (!$redes) throw new InvalidArgumentException('Escolha pelo menos uma rede para o endereço 0x.');
        foreach ($redes as $r) exigir_rede($r);
        $ids = [];
        foreach ($redes as $r) {
            $ids[] = $id = criar_endereco($fam, $r, $addr);
            if ($caso) refrescar_antigo($id); else guardar_end($id);
            if ($caso && juntar_ao_caso($cid, $id, (string)($_POST['papel'] ?? ''))) registar('Endereço junto ao processo', REDES[$r][0].' '.$addr, $cid);
            elseif (!$caso) registar('Endereço analisado', REDES[$r][0].' '.$addr);
        }
        ir($caso && !empty($_POST['ficar']) ? url('caso', ['caso' => $cid]) : url('ver', ['id' => $ids[0]]));
    } catch (InvalidArgumentException $x) { aviso($x->getMessage(), 'erro'); ir($de_volta); }

case 'casos':
    if ($post && isset($_POST['demo'])) { // processo real e público, para conhecer a ferramenta
        if (!rede_ativa(0)) { aviso('A demonstração usa a rede Bitcoin, que está desativada.', 'erro'); ir('index.php'); } $n = criar_caso('DEMO', 'WannaCry, 2017 (demonstração)', 'Endereços públicos usados para receber os resgates do ransomware WannaCry, em maio de 2017. Dados reais da blockchain.'); $prim = null;
        foreach (['13AM4VW2dhxYgXeQepoHkHSQuy6NgaEb94', '12t9YDPgwueZ9NyMgw519p7AA8isjr6SMw', '115p7UMMngoj1pMvkpHijcRdfJNXj6LrLn'] as $x) { $i = criar_endereco('btc', 0, $x); juntar_ao_caso($n, $i, 'suspeito'); $prim ??= $i; }
        criar_rastreio($n, linha('SELECT * FROM enderecos WHERE id=?', [$prim]), 'out', 2, 3, 500);
        registar('Processo de demonstração criado', '', $n); ir(url('caso', ['caso' => $n]));
    }
    $pesq = $post ? mb_substr(trim((string)($_POST['pesquisa'] ?? '')), 0, 200) : ''; // por POST: nomes e NIF não ficam no endereço nem nos registos do servidor
    if ($post && !isset($_POST['pesquisa'])) {
        $t = trim((string)($_POST['titulo'] ?? ''));
        if ($t === '') { aviso('Indique o título do processo.', 'erro'); ir('index.php'); }
        $n = criar_caso((string)($_POST['ref'] ?? ''), $t, (string)($_POST['descricao'] ?? ''));
        registar('Processo criado', $t, $n); ir(url('caso', ['caso' => $n]));
    }
    $vista = 'casos'; break;

case 'reconhecer': // o assistente pergunta que carteiras são estas; nada fica guardado
    if (!$post) { http_response_code(405); exit; }
    session_write_close(); header('Content-Type: application/json'); echo json_encode(reconhecer((array)($_POST['a'] ?? [])), JSON_INVALID_UTF8_SUBSTITUTE); exit;
case 'novo_caso':
    $form = []; $erro_form = ''; $passo = 1;
    if ($post) {
        $form = $_POST; $passo = 2; $form['i'] = array_filter((array)($_POST['i'] ?? []), fn($x) => is_array($x) && array_filter(array_diff_key($x, array_flip(['qualidade', 'tipo', 'redes', 'doc_tipo'])), fn($y) => is_string($y) && trim($y) !== '')); // blocos deixados em branco não contam
        try {
            if (trim((string)($_POST['titulo'] ?? '')) === '') { $passo = 1; throw new InvalidArgumentException('Indique o título do processo.'); }
            if (count($form['i']) > 50) throw new InvalidArgumentException('São aceites até 50 intervenientes de cada vez.');
            // carteiras de titular desconhecido: passam pela mesma validação
            [, $soltas] = ler_interveniente(['nome' => 'Sem titular', 'carteiras' => $_POST['soltas'] ?? '', 'redes' => $_POST['soltas_redes'] ?? []]);
            foreach ($soltas as [$sa, $sr]) if ($sr === null) throw new InvalidArgumentException('Carteira '.mb_strimwidth($sa, 0, 20, '…').': esta rede ainda não tem análise. Para a guardar, associe-a a um interveniente.');
            $l = array_map('ler_interveniente', $form['i']); // primeiro valida-se tudo: ou fica completo, ou nada é criado
            $n = criar_caso((string)($_POST['ref'] ?? ''), (string)$_POST['titulo'], (string)($_POST['descricao'] ?? '')); registar('Processo criado', trim((string)$_POST['titulo']), $n);
            foreach ($l as [$d, $c, $av]) { gravar_interveniente($n, 0, $d, $c); foreach ($av as $x) aviso($x, 'erro'); }
            $falta = 0; foreach ($soltas as [$sa, $sr]) { try { exigir_rede($sr); } catch (InvalidArgumentException $x) { $falta++; aviso("$sa não foi junta ao processo. ".$x->getMessage(), 'erro'); continue; } $ei = criar_endereco(fam_de($sr), $sr, $sa); refrescar_antigo($ei); if (juntar_ao_caso($n, $ei)) registar('Endereço junto ao processo', REDES[$sr][0].' '.$sa, $n); }
            ir(url('caso', ['caso' => $n] + ($l ? ['aba' => 'intervenientes'] : [])));
        } catch (InvalidArgumentException $x) { $erro_form = $x->getMessage(); if ($passo > 1 && preg_match('/carteira|chave privada|redes? para/i', $erro_form)) $passo = 3; }
    }
    $vista = 'novo_caso'; break;
case 'interveniente':
    if (!$caso) ir('index.php');
    $inter = ($iid = (int)($_GET['id'] ?? 0)) ? linha('SELECT * FROM intervenientes WHERE id=? AND caso_id=?', [$iid, $cid]) : null; $erro_form = ''; $form = $inter ?? [];
    if ($iid && !$inter) { aviso('Esse interveniente já não existe.', 'erro'); ir(url('caso', ['caso' => $cid, 'aba' => 'intervenientes'])); }
    if ($post) {
        $form = (array)($_POST['i'][0] ?? []) + ['id' => $iid ?: null];
        try { [$d, $c, $av] = ler_interveniente($form); gravar_interveniente($cid, $iid, $d, $c); aviso('Interveniente guardado.'); foreach ($av as $x) aviso($x, 'erro'); ir(url('caso', ['caso' => $cid, 'aba' => 'intervenientes'])); } catch (InvalidArgumentException $x) { $erro_form = $x->getMessage(); }
    }
    $vista = 'interveniente'; break;

case 'caso':
    if (!$caso) ir('index.php');
    $vista = 'caso'; break;

case 'grafo': case 'no': case 'ligacao':
    if (!$caso) { http_response_code(404); exit; }
    session_write_close();
    if ($p === 'grafo') {
        $d = fn($k) => preg_match('/^\d{4}-\d\d-\d\d$/', (string)($_GET[$k] ?? '')) ? $_GET[$k] : '';
        header('Content-Type: application/json'); echo json_encode(grafo($cid, max(0, (float)($_GET['min'] ?? 0)), max(0, min(25, (int)($_GET['top'] ?? 5))), $d('de'), $d('ate')), JSON_INVALID_UTF8_SUBSTITUTE); exit;
    }
    require __DIR__."/inc/v_$p.php"; exit;

case 'grafo_pos': // posições arrastadas no grafo
    if (!$post || !$caso) { http_response_code(405); exit; }
    $j = json_decode((string)($_POST['pos'] ?? ''), true);
    if ($j === []) q('UPDATE grafo_nos SET x=NULL,y=NULL WHERE caso_id=?', [$cid]);
    elseif (is_array($j)) transacao(function () use ($j, $cid) {
        foreach (array_slice($j, 0, 400, true) as $k => $v) if (chave_valida((string)$k) && is_numeric($v[0] ?? null) && is_numeric($v[1] ?? null))
            q('INSERT INTO grafo_nos (caso_id,chave,x,y) VALUES (?,?,?,?) ON CONFLICT(caso_id,chave) DO UPDATE SET x=excluded.x,y=excluded.y', [$cid, $k, $v[0], $v[1]]);
    });
    http_response_code(204); exit;

case 'assinalar':
    if (!$post) ir('index.php');
    parse_str((string)($_POST['volta'] ?? ''), $vq); $volta = in_array($vq['p'] ?? '', ['ver', 'caso', 'vigilancia'], true) ? 'index.php?'.http_build_query($vq) : 'index.php';
    $tx = strtolower(trim((string)($_POST['txid'] ?? ''))); $r = ($_POST['rede'] ?? '') === '' ? null : (int)$_POST['rede'];
    if (!preg_match('/^(0x)?[0-9a-f]{64}$/', $tx)) { aviso('A hash de uma transação tem 64 caracteres (ou 0x e 64).', 'erro'); ir($volta); }
    $d = dados_tx($tx, $r, (int)($_POST['end'] ?? 0));
    if (!$d) { aviso(str_starts_with($tx, '0x') ? 'Essa transação não está nas análises. Nas redes 0x, analise primeiro um dos endereços envolvidos.' : 'Essa transação não foi encontrada na Bitcoin nem na Tron, ou não tem endereços identificáveis.', 'erro'); ir($volta); }
    if (($_POST['para_caso'] ?? '') === 'novo') {
        $t = mb_substr(trim((string)($_POST['titulo'] ?? '')), 0, 200); $ref = mb_substr(trim((string)($_POST['ref'] ?? '')), 0, 60);
        if ($t === '') { aviso('Indique o título do processo novo.', 'erro'); ir($volta); }
        $n = criar_caso($ref, $t);
        registar('Processo criado', $t, $n);
    } else $n = (int)($_POST['para_caso'] ?? 0);
    $c = meu_caso($n);
    if (!$c || $c['estado'] !== 'aberto') { aviso($c ? 'Esse processo está fechado.' : 'Esse processo já não existe.', 'erro'); ir($volta); }
    $nova = assinalar($n, $tx, $d, (string)($_POST['motivo'] ?? ''), (string)($_POST['nota'] ?? ''));
    registar($nova ? 'Transação assinalada' : 'Transação assinalada alterada', $tx.': '.(MOTIVOS_TX[$_POST['motivo'] ?? ''] ?? MOTIVOS_TX['relevante']).(trim((string)($_POST['nota'] ?? '')) !== '' ? '. '.mb_substr(trim((string)$_POST['nota']), 0, 500) : ''), $n);
    if (!empty($_POST['juntar'])) { $ei = $d['end_id'] ?: criar_endereco(fam_de($d['rede']), (int)$d['rede'], $d['addr']); refrescar_antigo((int)$ei); if (juntar_ao_caso($n, (int)$ei)) registar('Endereço junto ao processo', REDES[$d['rede']][0].' '.$d['addr'], $n); }
    aviso(($nova ? 'Transação assinalada no processo ' : 'Alteração guardada no processo ').$c['ref'].'.'); ir($volta);
case 'caso_acao':
    if (!$post || !$caso) ir($de_volta);
    $e = linha('SELECT e.*, c.papel, c.nota nota_caso FROM enderecos e JOIN caso_enderecos c ON c.end_id=e.id AND c.caso_id=? WHERE e.id=?', [$cid, (int)($_POST['id'] ?? 0)]);
    $voltar = $de_volta;
    switch ($_POST['acao'] ?? '') {
        case 'papel':
            if (!$e || !isset(PAPEIS[$_POST['papel'] ?? ''])) break;
            q('UPDATE caso_enderecos SET papel=?,nota=? WHERE caso_id=? AND end_id=?', [$_POST['papel'], mb_substr(trim((string)$_POST['nota']), 0, 2000), $cid, $e['id']]);
            registar('Papel alterado', $e['addr'].': '.($e['papel'] !== $_POST['papel'] ? PAPEIS[$e['papel']].' para ' : '').PAPEIS[$_POST['papel']].(trim((string)$_POST['nota']) !== trim((string)$e['nota_caso']) ? ', nota alterada' : ''), $cid); break;
        case 'retirar':
            if (!$e) break;
            if (valor("SELECT 1 FROM rastreio_nos n JOIN rastreios r ON r.id=n.rastreio_id WHERE r.caso_id=? AND r.estado='ativo' AND n.end_id=?", [$cid, $e['id']])) { aviso('Esse endereço está num rastreio em curso.', 'erro'); break; }
            guardar_end((int)$e['id']); q('DELETE FROM caso_enderecos WHERE caso_id=? AND end_id=?', [$cid, $e['id']]); registar('Endereço retirado do processo', $e['addr'], $cid); aviso('Endereço retirado do processo. A análise mantém-se em Endereços.'); break;
        case 'rastrear':
            if (!$e) break;
            $s = $_POST['sentido'] === 'in' ? 'in' : 'out'; $sa = max(1, min(6, (int)$_POST['saltos'])); $ra = max(1, min(5, (int)$_POST['ramos'])); $mi = max(1, (float)$_POST['min']);
            criar_rastreio($cid, $e, $s, $sa, $ra, $mi);
            registar('Rastreio iniciado', $e['addr'].($s === 'out' ? ' para a frente' : ' para trás').", $sa salto(s), $ra ramo(s), mínimo $mi USD", $cid); break;
        case 'parar': q("UPDATE rastreios SET estado='parado' WHERE id=? AND caso_id=? AND estado='ativo'", [(int)$_POST['rastreio'], $cid]); registar('Rastreio parado', 'n.º '.(int)$_POST['rastreio'], $cid); $voltar = url('caso', ['caso' => $cid, 'aba' => 'rastreios']); break;
        case 'esconder': if (chave_valida((string)$_POST['chave'])) q('INSERT INTO grafo_nos (caso_id,chave,oculto) VALUES (?,?,1) ON CONFLICT(caso_id,chave) DO UPDATE SET oculto=1', [$cid, $_POST['chave']]); break;
        case 'mostrar': q('UPDATE grafo_nos SET oculto=0 WHERE caso_id=?', [$cid]); break;
        case 'dados':
            $nv = ['ref' => mb_substr(trim((string)($_POST['ref'] ?? '')), 0, 60) ?: $caso['ref'], 'titulo' => mb_substr(trim((string)($_POST['titulo'] ?? '')), 0, 200) ?: $caso['titulo'], 'descricao' => mb_substr(trim((string)($_POST['descricao'] ?? '')), 0, 10000), 'estado' => ($_POST['estado'] ?? '') === 'fechado' ? 'fechado' : 'aberto'];
            q('UPDATE casos SET ref=?,titulo=?,descricao=?,estado=? WHERE id=?', [...array_values($nv), $cid]); $mud = [];
            foreach (['ref' => 'referência', 'titulo' => 'título'] as $k => $t) if ($nv[$k] !== $caso[$k]) $mud[] = "$t: \"{$caso[$k]}\" para \"{$nv[$k]}\"";
            if ($nv['descricao'] !== $caso['descricao']) $mud[] = 'descrição: '.guardar_versao($cid, 'descricao', (string)$caso['descricao'], $nv['descricao']);
            if ($mud) registar('Dados do processo alterados', implode('; ', $mud), $cid);
            if ($nv['estado'] !== $caso['estado']) {
                registar($nv['estado'] === 'fechado' ? 'Processo fechado' : 'Processo reaberto', '', $cid);
                if ($nv['estado'] === 'fechado' && q("UPDATE rastreios SET estado='parado' WHERE caso_id=? AND estado='ativo'", [$cid])->rowCount()) aviso('Os rastreios em curso foram parados.');
            }
            aviso($nv['estado'] !== $caso['estado'] ? ($nv['estado'] === 'fechado' ? 'Processo fechado. Fica só para consulta.' : 'Processo reaberto.') : 'Dados do processo guardados.'); $voltar = url('caso', ['caso' => $cid, 'aba' => 'dados']); break;
        case 'inter_apagar': case 'cart_apagar': case 'cart_analisar':
            $voltar = url('caso', ['caso' => $cid, 'aba' => 'intervenientes']);
            if ($_POST['acao'] === 'inter_apagar') { if (q('DELETE FROM intervenientes WHERE id=? AND caso_id=?', [(int)($_POST['inter'] ?? 0), $cid])->rowCount()) { registar('Interveniente apagado', 'n.º '.(int)$_POST['inter'], $cid); aviso('Interveniente apagado. Os endereços continuam no processo.'); } break; }
            $k = linha('SELECT c.* FROM inter_carteiras c JOIN intervenientes i ON i.id=c.inter_id WHERE c.id=? AND i.caso_id=?', [(int)($_POST['cart'] ?? 0), $cid]); if (!$k) break;
            if ($_POST['acao'] === 'cart_apagar') { q('DELETE FROM inter_carteiras WHERE id=?', [$k['id']]); registar('Carteira desligada de interveniente', "n.º {$k['inter_id']}: {$k['addr']}", $cid); aviso('Carteira desligada do interveniente.'); }
            else { try { exigir_rede((int)$k['rede']); analisar_carteira($cid, (int)$k['id']); } catch (InvalidArgumentException $x) { aviso($x->getMessage(), 'erro'); } }
            break;
        case 'desassinalar':
            $voltar = url('caso', ['caso' => $cid, 'aba' => 'transacoes']); $t = linha('SELECT * FROM caso_tx WHERE id=? AND caso_id=?', [(int)($_POST['tx'] ?? 0), $cid]);
            if ($t) { q('DELETE FROM caso_tx WHERE id=?', [$t['id']]); registar('Transação retirada do processo', $t['txid'], $cid); aviso('Transação retirada do processo.'); }
            break;
        case 'conclusoes':
            $nv = mb_substr((string)($_POST['conclusoes'] ?? ''), 0, 50000); if ($nv !== (string)$caso['conclusoes']) { q('UPDATE casos SET conclusoes=? WHERE id=?', [$nv, $cid]); registar('Conclusões alteradas', guardar_versao($cid, 'conclusoes', (string)$caso['conclusoes'], $nv), $cid); } aviso('Conclusões guardadas.'); $voltar = url('caso', ['caso' => $cid, 'aba' => 'relatorio']); break;
        case 'provas':
            set_time_limit(600);
            try { [$f, $h] = pacote_prova($caso); } catch (RuntimeException $x) { registar('Falha na exportação de provas', $x->getMessage(), $cid); aviso($x->getMessage(), 'erro'); $voltar = url('caso', ['caso' => $cid, 'aba' => 'provas']); break; }
            registar('Provas exportadas', "SHA-256 do manifesto: $h", $cid); session_write_close();
            header('Content-Type: application/zip'); header('Content-Length: '.filesize($f)); header('Content-Disposition: attachment; filename="provas_processo_'.$cid.'_'.gmdate('Ymd_Hi').'.zip"');
            readfile($f); unlink($f); exit;
        case 'apagar': q('INSERT OR IGNORE INTO meus_enderecos (user_id,end_id,criado) SELECT ?,end_id,? FROM caso_enderecos WHERE caso_id=?', [dono(), agora(), $cid]); q('DELETE FROM casos WHERE id=?', [$cid]); registar('Processo apagado', $caso['ref'].' '.$caso['titulo'], $cid); aviso('Processo apagado. As análises mantêm-se em Endereços.'); ir('index.php');
    }
    ir($voltar);

case 'ver': case 'csv': case 'acao':
    $a = linha('SELECT * FROM enderecos WHERE id=?', [(int)($_GET['id'] ?? 0)]);
    if (!$a || !meu_end((int)$a['id'])) { aviso('Esse endereço não está na sua área de trabalho.', 'erro'); ir($de_volta); }
    if ($p === 'acao') {
        if (!$post) ir(url('ver', ['id' => $a['id']]));
        if (in_array($_POST['acao'] ?? '', ['atualizar', 'mais', 'refazer'], true) && !rede_ativa((int)$a['rede'])) { aviso('A rede '.REDES[$a['rede']][0].' está desativada. Só pode consultar o que já foi recolhido.', 'erro'); ir(url('ver', ['id' => $a['id']])); }
        switch ($_POST['acao'] ?? '') {
            case 'atualizar': pedir_recolha((int)$a['id']); break;
            case 'mais': pedir_recolha((int)$a['id'], 2000); break;
            case 'refazer': // recolha completa, para guardar os originais
                if (in_array($a['estado'], ['pronto', 'erro'], true)) { q("UPDATE enderecos SET estado='pendente',passo=NULL,aviso=NULL,tentar_em=? WHERE id=?", [agora(), $a['id']]); registar('Recolha completa pedida', $a['addr'], $caso ? $cid : null); }
                break;
            case 'nota': if ((string)valor('SELECT nota FROM meus_enderecos WHERE user_id=? AND end_id=?', [dono(), $a['id']]) !== mb_substr((string)$_POST['nota'], 0, 10000)) registar('Nota alterada', $a['addr']); q('INSERT INTO meus_enderecos (user_id,end_id,nota,criado) VALUES (?,?,?,?) ON CONFLICT(user_id,end_id) DO UPDATE SET nota=excluded.nota', [dono(), $a['id'], mb_substr((string)$_POST['nota'], 0, 10000), agora()]); aviso('Nota guardada.'); break;
            case 'juntar':
                $j = (int)($_POST['novo_caso'] ?? 0);
                if ((meu_caso($j)['estado'] ?? '') === 'fechado') { aviso('Esse processo está fechado. Reabra-o primeiro, em Dados do processo.', 'erro'); break; }
                if (meu_caso($j)) { if (juntar_ao_caso($j, (int)$a['id'])) registar('Endereço junto ao processo', $a['addr'], $j); ir(url('caso', ['caso' => $j])); }
                break;
            case 'apagar':
                if ($c = valor('SELECT GROUP_CONCAT(c.ref,\', \') FROM caso_enderecos k JOIN casos c ON c.id=k.caso_id WHERE k.end_id=? AND c.user_id=?', [$a['id'], dono()])) { aviso("Não é possível apagar: o endereço faz parte de: $c. Retire-o primeiro do processo.", 'erro'); break; }
                foreach (['meus_enderecos', 'vigias'] as $tb) q("DELETE FROM $tb WHERE end_id=? AND user_id=?", [$a['id'], dono()]); limpar_ends([$a['id']]); registar('Análise apagada', $a['addr']); aviso('Análise apagada.'); ir(url('enderecos'));
        }
        ir(url('ver', ['id' => $a['id']]));
    }
    if ($p === 'csv') { registar('CSV exportado', $a['addr'], $caso ? $cid : null); require __DIR__.'/inc/v_csv.php'; exit; }
    $vista = 'ver'; break;

case 'etiquetas':
    if ($post) {
        try {
            $gravar = function (string $end, string $nome, string $cat, string $nota) {
                [$f, $e] = ler_endereco($end); $nome = trim($nome);
                if ($nome === '') throw new InvalidArgumentException('Falta o nome da etiqueta.');
                if (!isset(CATEGORIAS[$cat])) throw new InvalidArgumentException("Categoria desconhecida: $cat.");
                q('INSERT INTO etiquetas (fam,addr,propria,nome,cat,grupo,fonte,nota,criado) VALUES (?,?,?,?,?,?,?,?,?) ON CONFLICT(addr,fam,propria) DO UPDATE SET nome=excluded.nome,cat=excluded.cat,grupo=excluded.grupo,nota=excluded.nota',
                    [$f, $e, dono(), mb_substr($nome, 0, 120), $cat, in_array($cat, ameacas_cat(), true) ? mb_substr($nome, 0, 120) : null, $_SESSION['nome'], $nota, agora()]);
                return "$e: $nome";
            };
            if (isset($_POST['apagar'])) { if ($et = linha('SELECT * FROM etiquetas WHERE id=? AND propria=?', [(int)$_POST['apagar'], dono()])) { q('DELETE FROM etiquetas WHERE id=?', [$et['id']]); registar('Etiqueta apagada', $et['addr'].': '.$et['nome']); aviso('Etiqueta apagada.'); } }
            elseif (is_uploaded_file($_FILES['csv']['tmp_name'] ?? '')) {
                $n = 0; $maus = [];
                transacao(function () use ($gravar, &$n, &$maus) { foreach (file($_FILES['csv']['tmp_name'], FILE_IGNORE_NEW_LINES) as $i => $l) {
                    $l = preg_replace('/^\xEF\xBB\xBF/', '', $l); if (trim($l) === '') continue;
                    if (!mb_check_encoding($l, 'UTF-8')) $l = mb_convert_encoding($l, 'UTF-8', 'Windows-1252');
                    $c = array_map('trim', str_getcsv($l, substr_count($l, ';') ? ';' : ',', '"', ''));
                    if (!$i && stripos($c[0], 'endere') === 0) continue;
                    try { $gravar($c[0], $c[1] ?? '', ($c[2] ?? '') ?: 'outro', $c[3] ?? ''); $n++; } catch (InvalidArgumentException) { $maus[] = $i + 1; }
                } });
                registar('Etiquetas importadas', "$n");
                aviso("$n etiqueta(s) importada(s).".($maus ? ' Linhas ignoradas: '.implode(', ', array_slice($maus, 0, 20)).(count($maus) > 20 ? '…' : '').'.' : ''), $maus ? 'erro' : 'ok');
            } else { registar('Etiqueta guardada', $gravar((string)($_POST['endereco'] ?? ''), (string)($_POST['nome'] ?? ''), (string)($_POST['cat'] ?? ''), trim((string)($_POST['nota'] ?? '')))); aviso('Etiqueta guardada.'); }
        } catch (InvalidArgumentException $x) { aviso($x->getMessage(), 'erro'); }
        $v = (int)($_POST['voltar'] ?? 0); ir($v ? url('ver', ['id' => $v]) : ($caso ? $de_volta : url('etiquetas')));
    }
    $vista = 'etiquetas'; break;

case 'atualizar':
    if (!$post) ir(url('definicoes', ['sec' => 'atualizacoes']));
    set_time_limit(900); ignore_user_abort(true);
    try {
        switch ($_POST['acao'] ?? '') {
            case 'procurar': procurar_versao(); aviso(versao_nova() ? 'Há uma versão nova: '.def('versao_num').'.' : 'Já tem a versão mais recente.'); break;
            case 'auto': def_gravar('versao_auto', empty($_POST['auto']) ? '0' : '1'); registar('Atualização automática '.(empty($_POST['auto']) ? 'desligada' : 'ligada')); aviso('Preferência guardada.'); break;
            case 'instalar': $n = instalar_versao($_SESSION['nome']); aviso("Atualizado para a versão $n."); break;
        }
    } catch (Throwable $x) { registar('Falha na atualização', mb_substr($x->getMessage(), 0, 300)); aviso('A atualização não foi feita. '.$x->getMessage(), 'erro'); }
    ir(url('definicoes', ['sec' => 'atualizacoes']));

case 'definicoes':
    if ($post) {
        $sec = (string)($_GET['sec'] ?? ''); $volta = url('definicoes', ['sec' => $sec]);
        try {
            if ($sec === 'ligacoes' && isset($_POST['testar'])) { set_time_limit(180); $_SESSION['testes'] = testar_ligacoes(); ir($volta); }
            gravar_definicoes($sec, $_POST, $aqui);
            if ($sec === 'email' && isset($_POST['testar'])) try {
                if (def('av_smtp') === '' || !filter_var($_POST['teste_para'] ?? '', FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Para testar, indique o servidor e o email que recebe o teste.');
                enviar_email($_POST['teste_para'], 'Teste de email', 'O envio de email da plataforma está a funcionar.'); aviso('Teste enviado para '.$_POST['teste_para'].'.');
            } catch (Throwable $x) { aviso($x->getMessage(), 'erro'); }
        } catch (InvalidArgumentException $x) { aviso($x->getMessage(), 'erro'); }
        ir($volta);
    }
    $vista = 'definicoes'; break;
case 'utilizadores':
    if ($post) { try { gerir_utilizadores($_POST); } catch (InvalidArgumentException $x) { aviso($x->getMessage(), 'erro'); } ir(url('utilizadores')); }
    $vista = 'utilizadores'; break;
case 'conta':
    if ($post) { try { gerir_conta($_POST); } catch (InvalidArgumentException $x) { aviso($x->getMessage(), 'erro'); } ir(url('conta')); }
    $vista = 'conta'; break;

case 'sair': if ($post) { $_SESSION = []; session_destroy(); } ir('index.php');
case 'novos': // contador de alertas por ler, para o menu
    session_write_close(); header('Content-Type: application/json'); echo json_encode(['n' => por_ler()]); exit;
case 'vigilancia': $vista = 'vigilancia'; break;
case 'vigiar':
    if (!$post) ir(url('vigilancia'));
    $v = linha('SELECT v.*, e.addr FROM vigias v JOIN enderecos e ON e.id=v.end_id WHERE v.id=? AND v.user_id=?', [(int)($_POST['vigia'] ?? 0), dono()]);
    switch ($_POST['acao'] ?? '') {
        case 'nova':
            try {
                [$fam, $addr] = ler_endereco((string)($_POST['endereco'] ?? '')); $r = redes_de($fam, [(int)($_POST['rede'] ?? 1)])[0] ?? null;
                if ($r === null) throw new InvalidArgumentException('Escolha a rede do endereço 0x.');
                exigir_rede($r); $ei = criar_endereco($fam, $r, $addr); guardar_end($ei);
                vigiar($ei, (string)($_POST['nome'] ?? ''), (string)($_POST['sentido'] ?? ''), (float)($_POST['min'] ?? 0), (int)($_POST['intervalo'] ?? 5));
                registar('Vigilância iniciada', REDES[$r][0].' '.$addr); aviso('Carteira em observação. Será avisado de qualquer movimento a partir de agora.');
            } catch (InvalidArgumentException $x) { aviso($x->getMessage(), 'erro'); }
            break;
        case 'pausar': if ($v) { q('UPDATE vigias SET ativa=0 WHERE id=?', [$v['id']]); registar('Vigilância em pausa', $v['addr']); } break;
        case 'retomar': if ($v) { q('UPDATE vigias SET ativa=1,proxima=?,falhas=0 WHERE id=?', [agora(), $v['id']]); registar('Vigilância retomada', $v['addr']); } break;
        case 'retirar': if ($v) { q('DELETE FROM vigias WHERE id=?', [$v['id']]); registar('Vigilância terminada', $v['addr']); aviso('Carteira retirada da vigilância. A análise mantém-se em Endereços.'); } break;
        case 'lidos': q('UPDATE alertas SET lido=1 WHERE lido=0 AND vigia_id IN (SELECT id FROM vigias WHERE user_id=?)', [dono()]); break;
    }
    ir(preg_match('/^\d+$/', (string)($_POST['ficha'] ?? '')) ? url('ver', ['id' => $_POST['ficha']]) : url('vigilancia'));
case 'ameacas': $vista = 'ameacas'; break;
case 'tema':
    if ($post) setcookie('tema', ($_COOKIE['tema'] ?? '') === 'escuro' ? 'claro' : 'escuro', ['expires' => time() + 31536000, 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    ir('index.php'.(preg_match('/^[\w=&%.|-]{1,300}$/', (string)($_POST['volta'] ?? '')) ? '?'.$_POST['volta'] : ''));
case 'registo': $vista = 'registo'; break;
case 'enderecos': $vista = 'inicio'; break;
default: $vista = 'casos';
}
$avisos = $_SESSION['avisos'] ?? []; $provisoria = $_SESSION['provisoria'] ?? null; $testes = $_SESSION['testes'] ?? null; unset($_SESSION['avisos'], $_SESSION['provisoria'], $_SESSION['testes']);
$token = csrf(); session_write_close();
ob_start(); require __DIR__."/inc/v_$vista.php"; $corpo = ob_get_clean();
require __DIR__.'/inc/v_base.php';
