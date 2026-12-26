<?php
defined('IDDCHAIN') or exit;

/* Utilizadores e áreas de trabalho. Os dados da blockchain são comuns (são públicos e evita-se recolhê-los duas vezes);
   processos, lista de endereços, notas, etiquetas próprias, vigilância e alertas são de cada pessoa. */

const PAPEIS_CONTA = ['analista' => 'Analista', 'admin' => 'Administrador'];
const REGISTO_CONTAS = ['Entrada', 'Entrada falhada', 'Entradas bloqueadas', 'Palavra-passe alterada', 'Conta alterada', 'Utilizador criado', 'Utilizador alterado', 'Palavra-passe reposta', 'Utilizador eliminado', 'Área de trabalho transferida', 'Definições alteradas', 'Plataforma atualizada', 'Falha na atualização'];

/** De quem é o trabalho em curso: a pessoa com sessão aberta ou, no trabalho de fundo, o dono do processo ou da vigia. */
function dono(): int { return (int)($GLOBALS['dono'] ?? $_SESSION['uid'] ?? 0); }
function conta(): ?array { static $c = []; $u = (int)($_SESSION['uid'] ?? 0); return $c[$u] ??= linha('SELECT * FROM utilizadores WHERE id=?', [$u]); }
function e_admin(): bool { return (conta()['papel'] ?? '') === 'admin'; }

/** Subconsulta com os endereços a que a pessoa tem acesso: os que analisou e os dos seus processos. */
function meus_ends(): string {
    $u = dono();
    return "(SELECT end_id FROM meus_enderecos WHERE user_id=$u UNION SELECT k.end_id FROM caso_enderecos k JOIN casos c ON c.id=k.caso_id WHERE c.user_id=$u)";
}
function meu_end(int $id): bool { return (bool)valor("SELECT 1 WHERE ? IN ".meus_ends(), [$id]); }
/** Junta à lista da pessoa. Se outra já o tinha analisado há mais de uma hora, pede dados frescos. */
function guardar_end(int $id): void {
    if (q('INSERT OR IGNORE INTO meus_enderecos (user_id,end_id,criado) VALUES (?,?,?)', [dono(), $id, agora()])->rowCount()) refrescar_antigo($id);
}
function refrescar_antigo(int $id): void { if (valor("SELECT 1 FROM enderecos WHERE id=? AND estado='pronto' AND atualizado<?", [$id, agora(-3600)])) pedir_recolha($id); }
/** Apaga os dados comuns de endereços que já não interessam a ninguém. */
function limpar_ends(array $ids): void {
    foreach ($ids as $i) q('DELETE FROM enderecos WHERE id=? AND NOT EXISTS (SELECT 1 FROM meus_enderecos WHERE end_id=enderecos.id) AND NOT EXISTS (SELECT 1 FROM caso_enderecos WHERE end_id=enderecos.id) AND NOT EXISTS (SELECT 1 FROM vigias WHERE end_id=enderecos.id)', [$i]);
}
function meu_caso(int $id): ?array { return linha('SELECT * FROM casos WHERE id=? AND user_id=?', [$id, dono()]); }
function criar_caso(string $ref, string $titulo, string $descricao = ''): int {
    $ref = mb_substr(trim($ref), 0, 60);
    q('INSERT INTO casos (user_id,ref,titulo,descricao,quem,criado) VALUES (?,?,?,?,?,?)', [dono(), $ref, mb_substr(trim($titulo), 0, 200), mb_substr(trim($descricao), 0, 10000), $_SESSION['nome'] ?? '', agora()]);
    $n = (int)bd()->lastInsertId();
    if ($ref === '') q('UPDATE casos SET ref=? WHERE id=?', [gmdate('Y').'/'.sprintf('%03d', $n), $n]);
    return $n;
}

function senha_provisoria(): string { $a = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789'; $s = ''; for ($i = 0; $i < 14; $i++) $s .= $a[random_int(0, strlen($a) - 1)]; return $s; }

/** Trata os pedidos da página Utilizadores. Só chega aqui um administrador. */
function gerir_utilizadores(array $p): void {
    $u = linha('SELECT * FROM utilizadores WHERE id=?', [(int)($p['id'] ?? 0)]); $eu = (int)$_SESSION['uid'];
    $papel = isset(PAPEIS_CONTA[$p['papel'] ?? '']) ? $p['papel'] : 'analista'; $email = trim((string)($p['email'] ?? ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('O email não é válido.');
    switch ($p['acao'] ?? '') {
        case 'criar':
            $n = trim((string)($p['nome'] ?? ''));
            if (!preg_match('/^[\p{L}\p{N}._@-][\p{L}\p{N} ._@-]{1,59}$/u', $n)) throw new InvalidArgumentException('O nome de utilizador deve ter entre 2 e 60 caracteres: letras, números, espaços, ponto, hífen, @ e _.');
            // o registo de ações identifica as pessoas pelo nome: um nome já usado não pode passar para outra pessoa
            if (in_array(mb_strtolower($n), ['sistema', 'automática', 'desconhecido'], true) || valor('SELECT 1 FROM utilizadores WHERE nome=?', [$n]) || valor('SELECT 1 FROM registo WHERE quem=? COLLATE NOCASE LIMIT 1', [$n])) throw new InvalidArgumentException('Esse nome de utilizador já existe ou já foi usado.');
            $s = senha_provisoria();
            q('INSERT INTO utilizadores (nome,hash,papel,email,trocar,criado) VALUES (?,?,?,?,1,?)', [$n, password_hash($s, PASSWORD_DEFAULT), $papel, $email, agora()]);
            registar('Utilizador criado', $n.', '.PAPEIS_CONTA[$papel]); $_SESSION['provisoria'] = [$n, $s]; return;
        case 'guardar':
            if (!$u) break;
            $ativo = empty($p['ativo']) ? 0 : 1;
            if ((int)$u['id'] === $eu && (!$ativo || $papel !== 'admin')) throw new InvalidArgumentException('Não pode retirar a si próprio o acesso de administrador. Peça a outro administrador.');
            q('UPDATE utilizadores SET papel=?,email=?,ativo=? WHERE id=?', [$papel, $email, $ativo, $u['id']]);
            if (!$ativo) q('UPDATE alertas SET email=IIF(email=0,2,email), tg=IIF(tg=0,2,tg) WHERE vigia_id IN (SELECT id FROM vigias WHERE user_id=?)', [$u['id']]); // o que estava por enviar já não sai
            registar('Utilizador alterado', $u['nome'].', '.PAPEIS_CONTA[$papel].($ativo ? '' : ', sem acesso')); aviso('Utilizador guardado.'); return;
        case 'repor':
            if (!$u || (int)$u['id'] === $eu) throw new InvalidArgumentException('Para mudar a sua palavra-passe use "A minha conta".');
            $s = senha_provisoria(); q('UPDATE utilizadores SET hash=?,trocar=1,sessao=sessao+1 WHERE id=?', [password_hash($s, PASSWORD_DEFAULT), $u['id']]);
            registar('Palavra-passe reposta', $u['nome']); $_SESSION['provisoria'] = [$u['nome'], $s]; return;
        case 'transferir':
            $d = linha('SELECT * FROM utilizadores WHERE id=? AND ativo=1', [(int)($p['para'] ?? 0)]);
            if (!$u || !$d || $u['id'] === $d['id']) throw new InvalidArgumentException('Escolha para quem passam os processos.');
            $n = (int)valor('SELECT COUNT(*) FROM casos WHERE user_id=?', [$u['id']]);
            $juntos = 0; transacao(function () use ($u, $d, &$juntos) {
                q('UPDATE casos SET user_id=? WHERE user_id=?', [$d['id'], $u['id']]);
                // o que ambos têm não se perde: as notas juntam-se, a etiqueta de quem sai passa para a nota da outra e os alertas mudam de vigia
                $junta = fn(string $a, string $b) => trim($a) === '' ? $b : rtrim($a)."\n\n".$b; $de = "De {$u['nome']}: ";
                foreach (linhas("SELECT a.end_id, a.nota, b.nota minha FROM meus_enderecos a JOIN meus_enderecos b ON b.end_id=a.end_id AND b.user_id=? WHERE a.user_id=? AND COALESCE(a.nota,'')<>'' AND COALESCE(a.nota,'')<>COALESCE(b.nota,'')", [$d['id'], $u['id']]) as $x)
                    { q('UPDATE meus_enderecos SET nota=? WHERE user_id=? AND end_id=?', [$junta((string)$x['minha'], $de.$x['nota']), $d['id'], $x['end_id']]); $juntos++; }
                foreach (linhas("SELECT b.id, b.nota minha, a.nome, a.cat, a.nota FROM etiquetas a JOIN etiquetas b ON b.fam=a.fam AND b.addr=a.addr AND b.propria=? WHERE a.propria=? AND (a.nome<>b.nome OR a.cat<>b.cat OR COALESCE(a.nota,'')<>COALESCE(b.nota,''))", [$d['id'], $u['id']]) as $x)
                    { q('UPDATE etiquetas SET nota=? WHERE id=?', [$junta((string)$x['minha'], $de.$x['nome'].' ('.(CATEGORIAS[$x['cat']][0] ?? $x['cat']).')'.(trim((string)$x['nota']) !== '' ? '. '.$x['nota'] : '')), $x['id']]); $juntos++; }
                foreach (linhas('SELECT a.id, b.id para FROM vigias a JOIN vigias b ON b.end_id=a.end_id AND b.user_id=? WHERE a.user_id=?', [$d['id'], $u['id']]) as $x) q('UPDATE OR IGNORE alertas SET vigia_id=? WHERE vigia_id=?', [$x['para'], $x['id']]);
                foreach (['meus_enderecos' => 'user_id', 'vigias' => 'user_id', 'etiquetas' => 'propria'] as $t => $c) q("UPDATE OR IGNORE $t SET $c=? WHERE $c=?", [$d['id'], $u['id']]);
                q('DELETE FROM meus_enderecos WHERE user_id=?', [$u['id']]); q('DELETE FROM vigias WHERE user_id=?', [$u['id']]); q('DELETE FROM etiquetas WHERE propria=?', [$u['id']]);
            });
            registar('Área de trabalho transferida', $u['nome'].' para '.$d['nome'].", $n processo(s)".($juntos ? ", $juntos nota(s) ou etiqueta(s) juntas" : '')); aviso("$n processo(s) de {$u['nome']} passaram para {$d['nome']}, com os endereços, etiquetas e vigilância.".($juntos ? " Em $juntos caso(s) ambos tinham nota ou etiqueta no mesmo endereço: foram juntas na nota." : '')); return;
        case 'eliminar':
            if (!$u || (int)$u['id'] === $eu) throw new InvalidArgumentException('Não pode eliminar a sua própria conta.');
            if ($n = (int)valor('SELECT COUNT(*) FROM casos WHERE user_id=?', [$u['id']])) throw new InvalidArgumentException("{$u['nome']} tem $n processo(s). Transfira-os primeiro, ou retire apenas o acesso.");
            $ids = q('SELECT end_id FROM meus_enderecos WHERE user_id=? UNION SELECT end_id FROM vigias WHERE user_id=?', [$u['id'], $u['id']])->fetchAll(PDO::FETCH_COLUMN);
            transacao(function () use ($u, $ids) { foreach (['meus_enderecos' => 'user_id', 'vigias' => 'user_id', 'etiquetas' => 'propria', 'utilizadores' => 'id'] as $t => $c) q("DELETE FROM $t WHERE $c=?", [$u['id']]); limpar_ends($ids); });
            registar('Utilizador eliminado', $u['nome']); aviso('Utilizador eliminado.'); return;
    }
}

/** Trata os pedidos da página "A minha conta". */
function gerir_conta(array $p): void {
    $u = conta();
    if (isset($p['nova'])) {
        if (!password_verify((string)($p['atual'] ?? ''), $u['hash'])) throw new InvalidArgumentException('A palavra-passe atual não está correta.');
        if (strlen((string)$p['nova']) < 10) throw new InvalidArgumentException('A nova palavra-passe deve ter pelo menos 10 caracteres.');
        if ($p['nova'] === $p['atual']) throw new InvalidArgumentException('A nova palavra-passe tem de ser diferente da atual.');
        q('UPDATE utilizadores SET hash=?,trocar=0,sessao=sessao+1 WHERE id=?', [password_hash($p['nova'], PASSWORD_DEFAULT), $u['id']]);
        $_SESSION['sv'] = $u['sessao'] + 1; registar('Palavra-passe alterada'); aviso('Palavra-passe alterada. As sessões noutros dispositivos foram terminadas.'); return;
    }
    $email = trim((string)($p['email'] ?? '')); $chat = mb_substr(trim((string)($p['tg_chat'] ?? '')), 0, 60);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('O email não é válido.');
    q("UPDATE utilizadores SET email=?,tg_chat=?,discreto=?,erro_email='',erro_tg='',tentar=0 WHERE id=?", [$email, $chat, empty($p['discreto']) ? 0 : 1, $u['id']]); registar('Conta alterada');
    if (empty($p['testar'])) { aviso('Conta guardada.'); return; }
    $u = linha('SELECT * FROM utilizadores WHERE id=?', [$u['id']]); $fez = false;
    foreach (['email', 'Telegram'] as $k) if ($k === 'email' ? email_pronto($u) : telegram_pronto($u)) try {
        $fez = true; $k === 'email' ? enviar_email($u['email'], 'Teste da vigilância', 'Os avisos por email estão a funcionar.') : enviar_telegram($u['tg_chat'], nome_plataforma().': os avisos por Telegram estão a funcionar.'); aviso("Teste enviado por $k.");
    } catch (Throwable $x) { aviso($x->getMessage(), 'erro'); }
    if (!$fez) aviso('Nada para testar: falta o seu email ou o ID do chat, ou o administrador ainda não configurou o envio.', 'erro');
}

/* ---------- definições gerais ---------- */

function nome_plataforma(): string { return def('nome') ?: 'nao crypto análises'; }
function redes_off(): array { return array_map('intval', array_filter(explode(',', def('redes_off')), 'strlen')); }
function rede_ativa(int $r): bool { return isset(REDES[$r]) && !in_array($r, redes_off(), true); }
/** Redes 0x em uso, na ordem de sempre. */
function redes_evm(): array { return array_filter(REDES, fn($k) => fam_de($k) === 'evm' && rede_ativa($k), ARRAY_FILTER_USE_KEY); }
function exigir_rede(int $r): void {
    if (!rede_ativa($r)) throw new InvalidArgumentException('A rede '.(REDES[$r][0] ?? '').' está desativada nesta plataforma.');
    if (fam_de($r) === 'evm' && def('evm_chave') === '') throw new InvalidArgumentException('Para redes 0x falta a chave da API. '.(e_admin() ? 'Preencha-a em Definições, Ligações.' : 'Peça ao administrador que a configure.'));
}

/** Guarda uma secção das definições. Só chega aqui um administrador. */
function gravar_definicoes(string $sec, array $p, string $aqui): void {
    $t = fn(string $k, int $n = 200) => mb_substr(trim(str_replace(["\r", "\n"], ' ', (string)($p[$k] ?? ''))), 0, $n);
    $url = function (string $v, string $que) { if ($v !== '' && !preg_match('~^https?://[^\s"<>]+$~', $v)) throw new InvalidArgumentException("$que: tem de começar por http:// ou https://."); return rtrim($v, '/'); };
    switch ($sec) {
        case 'plataforma':
            $u = $url($t('url_site'), 'Endereço público');
            foreach (['nome' => 80, 'entidade' => 160, 'suporte' => 160, 'entrada_titulo' => 60, 'entrada_sub' => 60] as $k => $n) def_gravar($k, $t($k, $n));
            def_gravar('url_site', $u ?: $aqui); def_gravar('limite', (string)max(100, min(20000, (int)$t('limite')))); def_gravar('sessao_min', (string)max(5, min(10080, (int)$t('sessao_min')))); break;
        case 'redes':
            $on = array_map('intval', (array)($p['redes'] ?? [])); $off = array_values(array_diff(array_keys(REDES), $on));
            if (count($off) === count(REDES)) throw new InvalidArgumentException('Tem de ficar pelo menos uma rede ativa.');
            def_gravar('redes_off', implode(',', $off));
            if ($off) q("UPDATE enderecos SET estado='erro', aviso='Rede desativada pelo administrador.' WHERE estado IN ('pendente','a_recolher') AND rede IN (".implode(',', $off).')'); break;
        case 'ligacoes':
            $us = preg_split('/[\s,]+/', $t('esplora', 600), -1, PREG_SPLIT_NO_EMPTY); foreach ($us as $x) $url($x, 'API Bitcoin'); $px = $url($t('precos_url'), 'API de preços');
            def_gravar('esplora', implode(', ', $us) ?: 'https://blockstream.info/api, https://mempool.space/api'); def_gravar('precos_url', $px ?: 'https://coins.llama.fi');
            def_gravar('evm_fonte', $t('evm_fonte') === 'etherscan' ? 'etherscan' : 'blockscout');
            foreach (['evm_chave', 'tron_chave', 'av_tg_token'] as $k) if (!empty($p[$k.'_apagar'])) def_gravar($k, ''); elseif ($t($k) !== '') def_gravar($k, $t($k)); break;
        case 'email':
            if ($t('de') !== '' && !filter_var($t('de'), FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('O remetente não é um email válido. Nada foi guardado.');
            foreach (['smtp', 'user', 'de'] as $k) def_gravar("av_$k", $t($k));
            def_gravar('av_porta', (string)max(1, min(65535, (int)$t('porta')))); def_gravar('av_seg', in_array($t('seg'), ['starttls', 'tls', 'nenhuma'], true) ? $t('seg') : 'starttls');
            if (!empty($p['pass_apagar'])) def_gravar('av_pass', ''); elseif ((string)($p['pass'] ?? '') !== '') def_gravar('av_pass', mb_substr(str_replace(["\r", "\n"], '', $p['pass']), 0, 200)); break;
        case 'seo':
            $im = $url($t('seo_imagem', 300), 'Imagem de partilha'); foreach (['seo_titulo' => 70, 'seo_descricao' => 200, 'seo_google' => 100] as $k => $n) def_gravar($k, $t($k, $n));
            def_gravar('seo_imagem', $im); def_gravar('seo_indexar', empty($p['seo_indexar']) ? '0' : '1'); break;
        default: return;
    }
    registar('Definições alteradas', ['plataforma' => 'Plataforma', 'redes' => 'Redes', 'ligacoes' => 'Ligações', 'email' => 'Email', 'seo' => 'SEO'][$sec].($sec === 'redes' ? ': '.implode(', ', array_map(fn($r) => REDES[$r][0], array_values(array_diff(array_keys(REDES), redes_off())))) : ''));
    aviso('Definições guardadas.');
}
/** Experimenta cada fonte: [nome, correu bem?, resposta]. */
function testar_ligacoes(): array {
    $r = []; $t = function (string $n, callable $f) use (&$r) { $i = microtime(true); try { $x = $f(); $r[] = [$n, true, $x.' em '.n_int(1000 * (microtime(true) - $i)).' ms']; } catch (Throwable $e) { $r[] = [$n, false, mb_substr($e->getMessage(), 0, 200)]; } };
    if (rede_ativa(0)) foreach (preg_split('/[\s,]+/', trim(def('esplora', 'https://blockstream.info/api, https://mempool.space/api'))) as $u) $t('Bitcoin · '.parse_url($u, PHP_URL_HOST), fn() => 'Bloco '.n_int((int)obter(rtrim($u, '/').'/blocks/tip/height', 100, 12)));
    if (rede_ativa(TRON)) $t('Tron · TronGrid', fn() => 'Bloco '.n_int(pedir_tron('/wallet/getnowblock', 0, [])['block_header']['raw_data']['number'] ?? throw new RuntimeException('Resposta sem bloco')));
    foreach (redes_evm() as $k => $x) $t($x[0], function () use ($k) { pedir_evm($k, ['module' => 'account', 'action' => 'balance', 'tag' => 'latest', 'address' => '0x000000000000000000000000000000000000dead'], 0); return 'Respondeu'; });
    $t('Preços', fn() => 'Bitcoin a '.n_usd(obter_json(rtrim(def('precos_url', 'https://coins.llama.fi'), '/').'/prices/current/coingecko:bitcoin')['coins']['coingecko:bitcoin']['price'] ?? throw new RuntimeException('Resposta sem preço')));
    if (def('av_tg_token') !== '') $t('Telegram', function () { try { return 'Bot @'.(obter_json(rtrim(def('av_tg_api', 'https://api.telegram.org'), '/').'/bot'.def('av_tg_token').'/getMe')['result']['username'] ?? '?'); } catch (RuntimeException $x) { throw new RuntimeException(str_contains($x->getMessage(), '401') || str_contains($x->getMessage(), '404') ? 'O token não é válido.' : str_replace(def('av_tg_token'), '…', $x->getMessage())); } });
    return $r;
}
