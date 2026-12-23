<?php
const IDDCHAIN = 1;
if (!is_file(__DIR__.'/config.php')) { header('Location: instalar.php'); exit; }
require __DIR__.'/config.php';
require __DIR__.'/inc/boot.php';
atualizar_esquema();
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: no-referrer'); header('Cache-Control: no-store');
$https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('naocrypto');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
session_start();
$p = (string)($_GET['p'] ?? 'casos');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';

if (empty($_SESSION['uid'])) {
    $erro = '';
    if ($post) {
        verificar_csrf();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if (valor('SELECT COUNT(*) FROM entradas_falhadas WHERE ip=? AND quando>?', [$ip, agora(-900)]) >= 8) $erro = 'Demasiadas tentativas. Aguarde 15 minutos.';
        else {
            $u = linha('SELECT * FROM utilizadores WHERE nome=?', [(string)($_POST['nome'] ?? '')]);
            if ($u && password_verify((string)($_POST['senha'] ?? ''), $u['hash'])) { session_regenerate_id(true); $_SESSION['uid'] = $u['id']; $_SESSION['nome'] = $u['nome']; registar('Entrada'); ir('index.php'); }
            q('INSERT INTO entradas_falhadas VALUES (?,?)', [$ip, agora()]); q('DELETE FROM entradas_falhadas WHERE quando<?', [agora(-86400)]);
            $erro = 'Utilizador ou palavra-passe incorretos.';
        }
    }
    if ($p === 'tick') { http_response_code(401); exit; }
    require __DIR__.'/inc/v_entrar.php'; exit;
}
if ($post) verificar_csrf();
$caso = null;
if ($cid = (int)($_POST['caso'] ?? $_GET['caso'] ?? 0)) {
    $caso = linha('SELECT * FROM casos WHERE id=?', [$cid]);
    if (!$caso) { aviso('Esse caso já não existe.', 'erro'); ir('index.php'); }
    $GLOBALS['caso_ctx'] = $cid;
}
$de_volta = $caso ? url('caso', ['caso' => $cid]) : url('enderecos');

switch ($p) {
case 'tick': // chamado pela página enquanto há recolhas: avança a fila mesmo sem cron
    if (!$post) { http_response_code(405); exit; }
    session_write_close(); set_time_limit(90); trabalhar(5);
    $id = (int)($_POST['id'] ?? 0);
    $r = $caso ? linha("SELECT COUNT(*) total, COALESCE(SUM(e.estado IN ('pendente','a_recolher')),0) faltam, COALESCE(SUM(e.tx_lidas),0) lidas,
        (SELECT COUNT(*) FROM rastreios WHERE caso_id=c.caso_id AND estado='ativo') rastreios FROM caso_enderecos c JOIN enderecos e ON e.id=c.end_id WHERE c.caso_id=?", [$cid]) : ($id ? linha('SELECT estado,tx_lidas,tx_total,aviso FROM enderecos WHERE id=?', [$id]) : ['estado' => valor("SELECT COUNT(*) FROM enderecos WHERE estado IN ('pendente','a_recolher')") ? 'a_recolher' : 'pronto']);
    header('Content-Type: application/json'); echo json_encode($r); exit;

case 'analisar':
    if (!$post) ir($de_volta);
    try {
        [$fam, $addr] = ler_endereco((string)($_POST['endereco'] ?? ''));
        $redes = $fam === 'btc' ? [0] : array_values(array_filter(array_map('intval', (array)($_POST['redes'] ?? [])), fn($r) => $r && isset(REDES[$r])));
        if (!$redes) throw new InvalidArgumentException('Escolha pelo menos uma rede EVM.');
        if ($fam === 'evm' && def('evm_chave') === '') throw new InvalidArgumentException('Para redes EVM é preciso uma chave de API. Preencha-a em Definições.');
        $ids = [];
        foreach ($redes as $r) {
            $ids[] = $id = criar_endereco($fam, $r, $addr);
            if ($caso && juntar_ao_caso($cid, $id, (string)($_POST['papel'] ?? ''))) registar('Endereço junto ao caso', REDES[$r][0].' '.$addr, $cid);
            elseif (!$caso) registar('Endereço analisado', REDES[$r][0].' '.$addr);
        }
        ir($caso && !empty($_POST['ficar']) ? url('caso', ['caso' => $cid]) : url('ver', ['id' => $ids[0]]));
    } catch (InvalidArgumentException $x) { aviso($x->getMessage(), 'erro'); ir($de_volta); }

case 'casos':
    if ($post && isset($_POST['demo'])) { // caso real e público, para conhecer a ferramenta
        q('INSERT INTO casos (ref,titulo,descricao,quem,criado) VALUES (?,?,?,?,?)', ['DEMO', 'WannaCry, 2017 (demonstração)', 'Endereços públicos usados para receber os resgates do ransomware WannaCry, em maio de 2017. Dados reais da blockchain.', $_SESSION['nome'], agora()]);
        $n = (int)bd()->lastInsertId(); $prim = null;
        foreach (['13AM4VW2dhxYgXeQepoHkHSQuy6NgaEb94', '12t9YDPgwueZ9NyMgw519p7AA8isjr6SMw', '115p7UMMngoj1pMvkpHijcRdfJNXj6LrLn'] as $x) { $i = criar_endereco('btc', 0, $x); juntar_ao_caso($n, $i, 'suspeito'); $prim ??= $i; }
        criar_rastreio($n, linha('SELECT * FROM enderecos WHERE id=?', [$prim]), 'out', 2, 3, 500);
        registar('Caso de demonstração criado', '', $n); ir(url('caso', ['caso' => $n]));
    }
    if ($post) {
        $t = trim((string)($_POST['titulo'] ?? ''));
        if ($t === '') { aviso('Indique o título do caso.', 'erro'); ir('index.php'); }
        q('INSERT INTO casos (ref,titulo,descricao,quem,criado) VALUES (?,?,?,?,?)', [mb_substr(trim((string)$_POST['ref']), 0, 60), mb_substr($t, 0, 200), mb_substr(trim((string)$_POST['descricao']), 0, 10000), $_SESSION['nome'], agora()]);
        $n = (int)bd()->lastInsertId();
        if (trim((string)$_POST['ref']) === '') q('UPDATE casos SET ref=? WHERE id=?', [gmdate('Y').'/'.sprintf('%03d', $n), $n]);
        registar('Caso criado', $t, $n); ir(url('caso', ['caso' => $n]));
    }
    $vista = 'casos'; break;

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
    if (!$d) { aviso(str_starts_with($tx, '0x') ? 'Essa transação não está nas análises. Nas redes 0x, analise primeiro um dos endereços envolvidos.' : 'Essa transação não foi encontrada na rede Bitcoin, ou não tem endereços identificáveis.', 'erro'); ir($volta); }
    if (($_POST['para_caso'] ?? '') === 'novo') {
        $t = mb_substr(trim((string)($_POST['titulo'] ?? '')), 0, 200); $ref = mb_substr(trim((string)($_POST['ref'] ?? '')), 0, 60);
        if ($t === '') { aviso('Indique o título do caso novo.', 'erro'); ir($volta); }
        q('INSERT INTO casos (ref,titulo,quem,criado) VALUES (?,?,?,?)', [$ref, $t, $_SESSION['nome'], agora()]); $n = (int)bd()->lastInsertId();
        if ($ref === '') q('UPDATE casos SET ref=? WHERE id=?', [gmdate('Y').'/'.sprintf('%03d', $n), $n]);
        registar('Caso criado', $t, $n);
    } else $n = (int)($_POST['para_caso'] ?? 0);
    $c = linha('SELECT * FROM casos WHERE id=?', [$n]);
    if (!$c || $c['estado'] !== 'aberto') { aviso($c ? 'Esse caso está fechado.' : 'Esse caso já não existe.', 'erro'); ir($volta); }
    $nova = assinalar($n, $tx, $d, (string)($_POST['motivo'] ?? ''), (string)($_POST['nota'] ?? ''));
    registar($nova ? 'Transação assinalada' : 'Transação assinalada alterada', $tx.': '.(MOTIVOS_TX[$_POST['motivo'] ?? ''] ?? MOTIVOS_TX['relevante']).(trim((string)($_POST['nota'] ?? '')) !== '' ? '. '.mb_substr(trim((string)$_POST['nota']), 0, 500) : ''), $n);
    if (!empty($_POST['juntar'])) { $ei = $d['end_id'] ?: criar_endereco($d['rede'] ? 'evm' : 'btc', (int)$d['rede'], $d['addr']); if (juntar_ao_caso($n, (int)$ei)) registar('Endereço junto ao caso', REDES[$d['rede']][0].' '.$d['addr'], $n); }
    aviso(($nova ? 'Transação assinalada no caso ' : 'Alteração guardada no caso ').$c['ref'].'.'); ir($volta);
case 'caso_acao':
    if (!$post || !$caso) ir($de_volta);
    $e = linha('SELECT e.*, c.papel FROM enderecos e JOIN caso_enderecos c ON c.end_id=e.id AND c.caso_id=? WHERE e.id=?', [$cid, (int)($_POST['id'] ?? 0)]);
    $voltar = $de_volta;
    switch ($_POST['acao'] ?? '') {
        case 'papel':
            if (!$e || !isset(PAPEIS[$_POST['papel'] ?? ''])) break;
            q('UPDATE caso_enderecos SET papel=?,nota=? WHERE caso_id=? AND end_id=?', [$_POST['papel'], mb_substr(trim((string)$_POST['nota']), 0, 2000), $cid, $e['id']]);
            registar('Papel alterado', $e['addr'].': '.PAPEIS[$_POST['papel']], $cid); break;
        case 'retirar':
            if (!$e) break;
            if (valor("SELECT 1 FROM rastreio_nos n JOIN rastreios r ON r.id=n.rastreio_id WHERE r.caso_id=? AND r.estado='ativo' AND n.end_id=?", [$cid, $e['id']])) { aviso('Esse endereço está num rastreio em curso.', 'erro'); break; }
            q('DELETE FROM caso_enderecos WHERE caso_id=? AND end_id=?', [$cid, $e['id']]); registar('Endereço retirado do caso', $e['addr'], $cid); aviso('Endereço retirado do caso. A análise mantém-se em Endereços.'); break;
        case 'rastrear':
            if (!$e) break;
            $s = $_POST['sentido'] === 'in' ? 'in' : 'out'; $sa = max(1, min(6, (int)$_POST['saltos'])); $ra = max(1, min(5, (int)$_POST['ramos'])); $mi = max(1, (float)$_POST['min']);
            criar_rastreio($cid, $e, $s, $sa, $ra, $mi);
            registar('Rastreio iniciado', $e['addr'].($s === 'out' ? ' para a frente' : ' para trás').", $sa salto(s), $ra ramo(s), mínimo $mi USD", $cid); break;
        case 'parar': q("UPDATE rastreios SET estado='parado' WHERE id=? AND caso_id=? AND estado='ativo'", [(int)$_POST['rastreio'], $cid]); registar('Rastreio parado', 'n.º '.(int)$_POST['rastreio'], $cid); $voltar = url('caso', ['caso' => $cid, 'aba' => 'rastreios']); break;
        case 'esconder': if (chave_valida((string)$_POST['chave'])) q('INSERT INTO grafo_nos (caso_id,chave,oculto) VALUES (?,?,1) ON CONFLICT(caso_id,chave) DO UPDATE SET oculto=1', [$cid, $_POST['chave']]); break;
        case 'mostrar': q('UPDATE grafo_nos SET oculto=0 WHERE caso_id=?', [$cid]); break;
        case 'dados':
            q('UPDATE casos SET ref=?,titulo=?,descricao=?,estado=? WHERE id=?', [mb_substr(trim((string)$_POST['ref']), 0, 60), mb_substr(trim((string)$_POST['titulo']) ?: $caso['titulo'], 0, 200), mb_substr(trim((string)$_POST['descricao']), 0, 10000), $_POST['estado'] === 'fechado' ? 'fechado' : 'aberto', $cid]);
            registar('Dados do caso alterados', '', $cid); aviso('Dados do caso guardados.'); $voltar = url('caso', ['caso' => $cid, 'aba' => 'dados']); break;
        case 'desassinalar':
            $voltar = url('caso', ['caso' => $cid, 'aba' => 'transacoes']); $t = linha('SELECT * FROM caso_tx WHERE id=? AND caso_id=?', [(int)($_POST['tx'] ?? 0), $cid]);
            if ($t) { q('DELETE FROM caso_tx WHERE id=?', [$t['id']]); registar('Transação retirada do caso', $t['txid'], $cid); aviso('Transação retirada do caso.'); }
            break;
        case 'conclusoes':
            q('UPDATE casos SET conclusoes=? WHERE id=?', [mb_substr((string)$_POST['conclusoes'], 0, 50000), $cid]); registar('Conclusões alteradas', '', $cid); aviso('Conclusões guardadas.'); $voltar = url('caso', ['caso' => $cid, 'aba' => 'relatorio']); break;
        case 'provas':
            if (!class_exists('ZipArchive')) { aviso('Falta a extensão PHP zip neste servidor.', 'erro'); $voltar = url('caso', ['caso' => $cid, 'aba' => 'provas']); break; }
            set_time_limit(600);
            try { [$f, $h] = pacote_prova($caso); } catch (RuntimeException $x) { registar('Falha na exportação de provas', $x->getMessage(), $cid); aviso($x->getMessage(), 'erro'); $voltar = url('caso', ['caso' => $cid, 'aba' => 'provas']); break; }
            registar('Provas exportadas', "SHA-256 do manifesto: $h", $cid); session_write_close();
            header('Content-Type: application/zip'); header('Content-Length: '.filesize($f)); header('Content-Disposition: attachment; filename="provas_caso_'.$cid.'_'.gmdate('Ymd_Hi').'.zip"');
            readfile($f); unlink($f); exit;
        case 'apagar': q('DELETE FROM casos WHERE id=?', [$cid]); registar('Caso apagado', $caso['ref'].' '.$caso['titulo'], $cid); aviso('Caso apagado. As análises mantêm-se em Endereços.'); ir('index.php');
    }
    ir($voltar);

case 'ver': case 'csv': case 'acao':
    $a = linha('SELECT * FROM enderecos WHERE id=?', [(int)($_GET['id'] ?? 0)]);
    if (!$a) { aviso('Esse endereço já não existe na plataforma.', 'erro'); ir($de_volta); }
    if ($p === 'acao') {
        if (!$post) ir(url('ver', ['id' => $a['id']]));
        switch ($_POST['acao'] ?? '') {
            case 'atualizar': pedir_recolha((int)$a['id']); break;
            case 'mais': pedir_recolha((int)$a['id'], 2000); break;
            case 'refazer': // recolha completa, para guardar os originais
                if (in_array($a['estado'], ['pronto', 'erro'], true)) { q("UPDATE enderecos SET estado='pendente',passo=NULL,aviso=NULL,tentar_em=? WHERE id=?", [agora(), $a['id']]); registar('Recolha completa pedida', $a['addr'], $caso ? $cid : null); }
                break;
            case 'nota': q('UPDATE enderecos SET nota=? WHERE id=?', [mb_substr((string)$_POST['nota'], 0, 10000), $a['id']]); aviso('Nota guardada.'); break;
            case 'juntar':
                $j = (int)($_POST['novo_caso'] ?? 0);
                if (valor('SELECT 1 FROM casos WHERE id=?', [$j])) { if (juntar_ao_caso($j, (int)$a['id'])) registar('Endereço junto ao caso', $a['addr'], $j); ir(url('caso', ['caso' => $j])); }
                break;
            case 'apagar':
                if ($c = valor('SELECT GROUP_CONCAT(c.ref,\', \') FROM caso_enderecos k JOIN casos c ON c.id=k.caso_id WHERE k.end_id=?', [$a['id']])) { aviso("Não é possível apagar: o endereço faz parte de: $c. Retire-o primeiro do caso.", 'erro'); break; }
                q('DELETE FROM enderecos WHERE id=?', [$a['id']]); registar('Análise apagada', $a['addr']); aviso('Análise apagada.'); ir(url('enderecos'));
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
                q('INSERT INTO etiquetas (fam,addr,propria,nome,cat,grupo,fonte,nota,criado) VALUES (?,?,1,?,?,?,?,?,?) ON CONFLICT(addr,fam,propria) DO UPDATE SET nome=excluded.nome,cat=excluded.cat,grupo=excluded.grupo,nota=excluded.nota',
                    [$f, $e, mb_substr($nome, 0, 120), $cat, in_array($cat, ameacas_cat(), true) ? mb_substr($nome, 0, 120) : null, $_SESSION['nome'], $nota, agora()]);
                return "$e: $nome";
            };
            if (isset($_POST['apagar'])) { q('DELETE FROM etiquetas WHERE id=? AND propria=1', [(int)$_POST['apagar']]); registar('Etiqueta apagada', 'n.º '.(int)$_POST['apagar']); aviso('Etiqueta apagada.'); }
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
    if (!$post) ir(url('definicoes'));
    set_time_limit(900); ignore_user_abort(true);
    try {
        switch ($_POST['acao'] ?? '') {
            case 'procurar': procurar_versao(); aviso(versao_nova() ? 'Há uma versão nova: '.def('versao_num').'.' : 'Já tem a versão mais recente.'); break;
            case 'auto': def_gravar('versao_auto', empty($_POST['auto']) ? '0' : '1'); registar('Atualização automática '.(empty($_POST['auto']) ? 'desligada' : 'ligada')); aviso('Preferência guardada.'); break;
            case 'instalar': $n = instalar_versao($_SESSION['nome']); aviso("Atualizado para a versão $n."); break;
        }
    } catch (Throwable $x) { registar('Falha na atualização', mb_substr($x->getMessage(), 0, 300)); aviso('A atualização não foi feita. '.$x->getMessage(), 'erro'); }
    ir(url('definicoes'));

case 'definicoes':
    if ($post) {
        if (isset($_POST['nova'])) {
            $u = linha('SELECT * FROM utilizadores WHERE id=?', [$_SESSION['uid']]);
            if (!password_verify((string)$_POST['atual'], $u['hash'])) aviso('A palavra-passe atual não está correta.', 'erro');
            elseif (strlen((string)$_POST['nova']) < 10) aviso('A nova palavra-passe deve ter pelo menos 10 caracteres.', 'erro');
            else { q('UPDATE utilizadores SET hash=? WHERE id=?', [password_hash($_POST['nova'], PASSWORD_DEFAULT), $u['id']]); registar('Palavra-passe alterada'); aviso('Palavra-passe alterada.'); }
        } else {
            $urls = preg_split('/[\s,]+/', trim((string)$_POST['esplora']), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($urls as $x) if (!preg_match('~^https?://[^\s]+$~', $x)) { aviso("Endereço de API inválido: $x", 'erro'); ir(url('definicoes')); }
            if ($urls) def_gravar('esplora', implode(', ', $urls));
            def_gravar('evm_fonte', $_POST['evm_fonte'] === 'etherscan' ? 'etherscan' : 'blockscout');
            if (trim((string)$_POST['evm_chave']) !== '') def_gravar('evm_chave', trim($_POST['evm_chave']));
            def_gravar('limite', (string)max(100, min(20000, (int)$_POST['limite'])));
            registar('Definições alteradas'); aviso('Definições guardadas.');
        }
        ir(url('definicoes'));
    }
    $vista = 'definicoes'; break;

case 'sair': if ($post) { $_SESSION = []; session_destroy(); } ir('index.php');
case 'novos': // contador de alertas por ler, para o menu
    session_write_close(); header('Content-Type: application/json'); echo json_encode(['n' => (int)valor('SELECT COUNT(*) FROM alertas WHERE lido=0')]); exit;
case 'vigilancia': $vista = 'vigilancia'; break;
case 'vigiar':
    if (!$post) ir(url('vigilancia'));
    $v = linha('SELECT v.*, e.addr FROM vigias v JOIN enderecos e ON e.id=v.end_id WHERE v.id=?', [(int)($_POST['vigia'] ?? 0)]);
    switch ($_POST['acao'] ?? '') {
        case 'nova':
            try {
                [$fam, $addr] = ler_endereco((string)($_POST['endereco'] ?? '')); $r = $fam === 'btc' ? 0 : (int)($_POST['rede'] ?? 1);
                if (!isset(REDES[$r]) || ($fam === 'evm' && !$r)) throw new InvalidArgumentException('Escolha a rede.');
                if ($fam === 'evm' && def('evm_chave') === '') throw new InvalidArgumentException('Para vigiar redes 0x é preciso a chave de API. Preencha-a em Definições.');
                vigiar(criar_endereco($fam, $r, $addr), (string)($_POST['nome'] ?? ''), (string)($_POST['sentido'] ?? ''), (float)($_POST['min'] ?? 0), (int)($_POST['intervalo'] ?? 5));
                registar('Vigilância iniciada', REDES[$r][0].' '.$addr); aviso('Carteira em observação. Será avisado de qualquer movimento a partir de agora.');
            } catch (InvalidArgumentException $x) { aviso($x->getMessage(), 'erro'); }
            break;
        case 'pausar': if ($v) { q('UPDATE vigias SET ativa=0 WHERE id=?', [$v['id']]); registar('Vigilância em pausa', $v['addr']); } break;
        case 'retomar': if ($v) { q('UPDATE vigias SET ativa=1,proxima=?,falhas=0 WHERE id=?', [agora(), $v['id']]); registar('Vigilância retomada', $v['addr']); } break;
        case 'retirar': if ($v) { q('DELETE FROM vigias WHERE id=?', [$v['id']]); registar('Vigilância terminada', $v['addr']); aviso('Carteira retirada da vigilância. A análise mantém-se em Endereços.'); } break;
        case 'lidos': q('UPDATE alertas SET lido=1 WHERE lido=0'); break;
        case 'avisos':
            $limpo = fn($k, $n = 200) => mb_substr(trim(str_replace(["\r", "\n"], ' ', (string)($_POST[$k] ?? ''))), 0, $n);
            foreach (['email', 'smtp', 'porta', 'user', 'de', 'tg_chat'] as $k) def_gravar("av_$k", $limpo($k));
            def_gravar('av_seg', in_array($_POST['seg'] ?? '', ['starttls', 'tls', 'nenhuma'], true) ? $_POST['seg'] : 'starttls'); def_gravar('av_discreto', empty($_POST['discreto']) ? '0' : '1');
            foreach (['pass', 'tg_token'] as $k) if ($limpo($k) !== '') def_gravar("av_$k", $limpo($k));
            def_gravar('av_url', ($https ? 'https' : 'http').'://'.preg_replace('/[^A-Za-z0-9.:-]/', '', $_SERVER['HTTP_HOST'] ?? '').strtok($_SERVER['REQUEST_URI'], '?').'?p=vigilancia');
            foreach (['email', 'tg'] as $k) def_gravar("av_erro_$k", ''); def_gravar('av_tentar', '0'); registar('Avisos alterados');
            if (empty($_POST['testar'])) { aviso('Avisos guardados.'); ir(url('definicoes').'#avisos'); }
            if (!email_pronto() && !telegram_pronto()) aviso('Preencha o email (destino e servidor) ou o Telegram (token e chat).', 'erro');
            foreach (['email' => email_pronto(), 'Telegram' => telegram_pronto()] as $k => $ok) if ($ok) try {
                $k === 'email' ? enviar_email('Teste da vigilância', 'Os avisos por email estão a funcionar.') : enviar_telegram('nao crypto análises: os avisos por Telegram estão a funcionar.'); aviso("Teste enviado por $k.");
            } catch (Throwable $x) { aviso($x->getMessage(), 'erro'); }
            ir(url('definicoes').'#avisos');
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
$avisos = $_SESSION['avisos'] ?? []; unset($_SESSION['avisos']);
$token = csrf(); session_write_close();
ob_start(); require __DIR__."/inc/v_$vista.php"; $corpo = ob_get_clean();
require __DIR__.'/inc/v_base.php';
