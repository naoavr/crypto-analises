<?php
defined('IDDCHAIN') or exit;

/* Intervenientes de um processo e as carteiras que se lhes conhecem. Os dados pessoais ficam só nesta base de dados:
   para as fontes externas seguem apenas os endereços. O registo de ações não leva nomes, porque não pode ser corrigido nem apagado. */

const QUALIDADES = ['vitima' => 'Vítima', 'denunciante' => 'Denunciante', 'suspeito' => 'Suspeito', 'arguido' => 'Arguido', 'testemunha' => 'Testemunha', 'intermediario' => 'Intermediário', 'mandatario' => 'Mandatário', 'outro' => 'Outro'];
const QUALIDADE_PAPEL = ['vitima' => 'vitima', 'suspeito' => 'suspeito', 'arguido' => 'suspeito', 'intermediario' => 'intermediario'];
const DOCUMENTOS = ['' => '–', 'cc' => 'Cartão de cidadão', 'passaporte' => 'Passaporte', 'residencia' => 'Título de residência', 'bi' => 'Bilhete de identidade', 'conducao' => 'Carta de condução', 'outro' => 'Outro'];
const CAMPOS_INTER = ['nome' => 200, 'alcunha' => 120, 'nif' => 30, 'doc_num' => 60, 'nacionalidade' => 80, 'naturalidade' => 120, 'filiacao' => 250, 'morada' => 300, 'telefone' => 120, 'email' => 200, 'nota' => 5000];

/** Algarismo de controlo do NIF/NIPC português. Só se aplica a números de nove algarismos. */
function nif_valido(string $n): bool {
    if (!preg_match('/^[1-9]\d{8}$/', $n)) return false;
    $s = 0; for ($i = 0; $i < 8; $i++) $s += (9 - $i) * (int)$n[$i];
    $r = $s % 11; return (int)$n[8] === ($r < 2 ? 0 : 11 - $r);
}
/** Endereço de uma rede que ainda não se analisa? Guarda-se na mesma, exceto se tiver forma de chave secreta. $erro: o que ler_endereco() respondeu. */
function outra_rede(string $a, string $erro): bool {
    return str_contains($erro, 'não reconhecido') && preg_match('/^(?:[A-Za-z0-9:_.-]{25,64}|[48][1-9A-HJ-NP-Za-km-z]{94}|[48][1-9A-HJ-NP-Za-km-z]{105}|addr1[a-z0-9]{50,110})$/', $a) && !preg_match('/^(?:s[1-9A-HJ-NP-Za-km-z]{28}|S[A-Z2-7]{55}|[0-9a-f]{32,64})$/', $a);
}
/** O que é cada endereço, para o assistente do processo novo: rede, etiquetas e outros processos da pessoa onde já aparece. */
function reconhecer(array $l): array {
    $r = [];
    foreach (array_slice(array_values(array_unique(array_filter(array_map(fn($x) => is_string($x) ? trim($x) : '', $l), 'strlen'))), 0, 200) as $t) {
        $x = ['a' => $t, 'ok' => true, 'msg' => '', 'marcas' => '', 'outros' => []];
        try {
            [$f, $a] = ler_endereco($t); $x['k'] = ['btc' => '0', 'tron' => 'T', 'evm' => '0x'][$f]; $x['rede'] = ['btc' => 'Bitcoin', 'tron' => 'Tron', 'evm' => 'Rede 0x'][$f]; $x['marcas'] = marcas(identificar($f, [$a])[$a] ?? []);
            if ($f === 'btc' && !rede_ativa(0)) $x['msg'] = 'A rede Bitcoin está desativada: fica guardada, sem análise.';
            if ($f === 'tron' && !rede_ativa(TRON)) $x['msg'] = 'A rede Tron está desativada: fica guardada, sem análise.';
            if ($f === 'evm' && (def('evm_chave') === '' || !redes_evm())) $x['msg'] = 'Fica guardada. A análise precisa da chave de API das redes 0x.';
            $x['outros'] = array_column(linhas('SELECT DISTINCT c.ref FROM casos c JOIN caso_enderecos k ON k.caso_id=c.id JOIN enderecos e ON e.id=k.end_id WHERE c.user_id=? AND e.fam=? AND e.addr=? LIMIT 5', [dono(), $f, $a]), 'ref');
        } catch (InvalidArgumentException $e) {
            if (outra_rede($t, $e->getMessage())) { $x['k'] = 'x'; $x['rede'] = rede_carteira(['rede' => null, 'addr' => $t]); $x['msg'] = 'Fica guardada. Esta rede ainda não tem análise.'; }
            else { $x['ok'] = false; $x['k'] = 'x'; $x['rede'] = ''; $x['msg'] = $e->getMessage(); }
        }
        $r[] = $x;
    }
    return $r;
}
/** Limpa e valida o formulário. Devolve [dados, carteiras, avisos] ou lança InvalidArgumentException. */
function ler_interveniente(array $p): array {
    foreach (['tipo', 'qualidade', 'doc_tipo', 'nascimento', 'carteiras'] as $k) if (!is_string($p[$k] ?? null)) $p[$k] = '';
    $d = []; foreach (CAMPOS_INTER as $k => $n) $d[$k] = mb_substr(trim(is_string($p[$k] ?? null) ? $p[$k] : ''), 0, $n);
    $d['nif'] = preg_replace('/[\s.]/', '', $d['nif']);
    $d['tipo'] = ($p['tipo'] ?? '') === 'coletiva' ? 'coletiva' : 'singular'; $d['qualidade'] = isset(QUALIDADES[$p['qualidade']]) ? $p['qualidade'] : 'outro';
    $d['doc_tipo'] = isset(DOCUMENTOS[$p['doc_tipo']]) ? $p['doc_tipo'] : ''; $d['nascimento'] = trim((string)($p['nascimento']));
    $q = $d['nome'] ?: $d['alcunha'];
    if ($q === '') throw new InvalidArgumentException('Falta o nome ou a alcunha de um interveniente.');
    if ($d['nascimento'] !== '' && (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $d['nascimento'], $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || $d['nascimento'] > gmdate('Y-m-d') || $m[1] < 1850)) throw new InvalidArgumentException("$q: a data não é válida.");
    if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException("$q: o email não é válido.");
    $av = preg_match('/^\d{9}$/', $d['nif']) && !nif_valido($d['nif']) ? ["$q: o NIF {$d['nif']} não passa na verificação. Foi guardado; confirme-o."] : [];
    $redes = redes_de('evm', (array)($p['redes'] ?? [])); $c = [];
    foreach (preg_split('/\R/', (string)($p['carteiras'] ?? '')) as $l) {
        if (trim($l) === '') continue;
        [$a, $rot] = array_pad(preg_split('/[\s;,]+/', trim($l), 2), 2, '');
        try { ler_endereco(trim($l)); $rot = ''; } catch (InvalidArgumentException $x) { if (str_contains($x->getMessage(), 'chave privada ou frase')) throw new InvalidArgumentException("$q: ".$x->getMessage()); }
        try { [$f, $a] = ler_endereco($a); } catch (InvalidArgumentException $x) {
            // redes que ainda não se analisam: guarda-se o endereço, exceto se tiver forma de chave secreta
            $outra = outra_rede($a, $x->getMessage());
            if (!$outra) throw new InvalidArgumentException("$q, carteira ".mb_strimwidth($a, 0, 20, '…').': '.$x->getMessage());
            $f = '';
        }
        if ($f === 'evm' && !$redes) throw new InvalidArgumentException("$q: escolha pelo menos uma rede para os endereços 0x.");
        foreach ($f === '' ? [null] : redes_de($f, $redes) as $r) $c["$r|$a"] = [$a, $r, mb_substr(trim($rot), 0, 120)];
    }
    if (count($c) > 200) throw new InvalidArgumentException("$q: são aceites até 200 carteiras de cada vez.");
    return [$d, array_values($c), $av];
}
/** Grava um interveniente já validado. Devolve o id. */
function gravar_interveniente(int $caso, int $id, array $d, array $carteiras): int {
    $k = array_keys($d); $novo = !$id; $mud = [];
    if ($id) { // no registo ficam os campos mexidos, não os valores: são dados pessoais e o registo não se apaga
        $nm = ['tipo' => 'tipo', 'qualidade' => 'qualidade', 'nome' => 'nome', 'alcunha' => 'alcunha', 'nif' => 'NIF', 'doc_tipo' => 'tipo de documento', 'doc_num' => 'n.º do documento', 'nascimento' => 'data', 'nacionalidade' => 'nacionalidade', 'naturalidade' => 'naturalidade', 'filiacao' => 'filiação', 'morada' => 'morada', 'telefone' => 'telefone', 'email' => 'email', 'nota' => 'observações'];
        $era = linha('SELECT * FROM intervenientes WHERE id=? AND caso_id=?', [$id, $caso]); foreach ($d as $c => $v) if ((string)($era[$c] ?? '') !== (string)$v) $mud[] = $nm[$c] ?? $c;
    }
    if ($id) q('UPDATE intervenientes SET '.implode('=?,', $k).'=? WHERE id=? AND caso_id=?', [...array_values($d), $id, $caso]);
    else { q('INSERT INTO intervenientes (caso_id,'.implode(',', $k).',criado) VALUES (?'.str_repeat(',?', count($k)).',?)', [$caso, ...array_values($d), agora()]); $id = (int)bd()->lastInsertId(); }
    if ($novo || $mud) registar($novo ? 'Interveniente acrescentado' : 'Interveniente alterado', "n.º $id, ".QUALIDADES[$d['qualidade']].($mud ? '. Mudou: '.implode(', ', $mud) : ''), $caso);
    foreach ($carteiras as [$a, $r, $rot]) {
        if (valor('SELECT 1 FROM inter_carteiras WHERE inter_id=? AND addr=? AND rede IS ?', [$id, $a, $r])) continue;
        q('INSERT INTO inter_carteiras (inter_id,addr,rede,rotulo,criado) VALUES (?,?,?,?,?)', [$id, $a, $r, $rot, agora()]);
        if (!analisar_carteira($caso, (int)bd()->lastInsertId())) registar('Carteira de interveniente guardada', "n.º $id: $a", $caso);
    }
    // a qualidade da pessoa passa para as carteiras dela que ainda estejam por classificar
    if ($p = QUALIDADE_PAPEL[$d['qualidade']] ?? '') q("UPDATE caso_enderecos SET papel=? WHERE caso_id=? AND papel='por_classificar' AND end_id IN (SELECT end_id FROM inter_carteiras WHERE inter_id=?)", [$p, $caso, $id]);
    return $id;
}
/** Põe uma carteira conhecida em análise e junta-a ao processo. Devolve false se a rede não puder ser analisada agora. */
function analisar_carteira(int $caso, int $cart): bool {
    $c = linha('SELECT c.*, i.qualidade FROM inter_carteiras c JOIN intervenientes i ON i.id=c.inter_id WHERE c.id=? AND i.caso_id=?', [$cart, $caso]);
    if (!$c || $c['rede'] === null) return false;
    try { exigir_rede((int)$c['rede']); } catch (InvalidArgumentException) { return false; }
    $e = criar_endereco(fam_de($c['rede']), (int)$c['rede'], $c['addr']); refrescar_antigo($e); q('UPDATE inter_carteiras SET end_id=? WHERE id=?', [$e, $cart]);
    if (juntar_ao_caso($caso, $e, QUALIDADE_PAPEL[$c['qualidade']] ?? 'por_classificar')) registar('Endereço junto ao processo', REDES[$c['rede']][0].' '.$c['addr'], $caso);
    return true;
}
function intervenientes(int $caso): array {
    $l = array_column(linhas('SELECT * FROM intervenientes WHERE caso_id=? ORDER BY id', [$caso]), null, 'id'); foreach ($l as &$i) $i['carteiras'] = []; unset($i);
    foreach (linhas('SELECT c.*, e.fam, e.saldo, e.usdt, e.estado, e.completo, e.aviso, k.papel FROM inter_carteiras c JOIN intervenientes i ON i.id=c.inter_id AND i.caso_id=? LEFT JOIN enderecos e ON e.id=c.end_id LEFT JOIN caso_enderecos k ON k.end_id=c.end_id AND k.caso_id=i.caso_id ORDER BY c.id', [$caso]) as $c) $l[$c['inter_id']]['carteiras'][] = $c;
    return $l;
}
/** Quem se sabe ser titular de cada endereço do processo: ['rede|endereço' => 'Nome, Nome']. */
function titulares(int $caso): array {
    $r = []; foreach (linhas("SELECT c.rede, c.addr, COALESCE(NULLIF(i.nome,''),i.alcunha) n FROM inter_carteiras c JOIN intervenientes i ON i.id=c.inter_id WHERE i.caso_id=? AND c.rede IS NOT NULL ORDER BY i.id", [$caso]) as $x) $r[$x['rede'].'|'.$x['addr']][] = $x['n'];
    return array_map(fn($n) => implode(', ', array_unique($n)), $r);
}
function rede_carteira(array $c): string { return $c['rede'] === null ? 'Outra rede' : REDES[$c['rede']][0]; }
/** Pares [rótulo, valor] da identificação preenchida. */
function identificacao(array $i): array {
    $c = $i['tipo'] === 'coletiva';
    return array_filter([[$c ? 'NIPC' : 'NIF', $i['nif']], [$i['doc_tipo'] ? DOCUMENTOS[$i['doc_tipo']] : 'Documento', $i['doc_num']], [$c ? 'Constituição' : 'Nascimento', $i['nascimento']], ['Nacionalidade', $i['nacionalidade']], ['Naturalidade', $i['naturalidade']], [$c ? 'Representantes' : 'Filiação', $i['filiacao']],
        ['Morada', $i['morada']], ['Telefone', $i['telefone']], ['Email', $i['email']]], fn($x) => $x[1] !== '');
}

/** Bloco de campos de um interveniente. $n é o índice no formulário. */
function campos_interveniente(string $n, array $v, bool $tirar): string {
    $c = fn($k) => e(is_string($v[$k] ?? null) ? $v[$k] : ''); $t = fn($k, $rot, $x = '') => "<label>$rot<input $x name=\"i[$n][$k]\" value=\"".$c($k)."\" maxlength=\"".(CAMPOS_INTER[$k] ?? 20)."\" autocomplete=\"off\"></label>";
    $s = fn($k, $rot, $l, $om = '') => "<label>$rot<select name=\"i[$n][$k]\">".implode('', array_map(fn($a, $b) => '<option value="'.$a.'"'.((string)($v[$k] ?? $om) === (string)$a ? ' selected' : '').">$b</option>", array_keys($l), $l)).'</select></label>';
    $rd = seletor_redes("i[$n][redes][]", 'solto', isset($v['redes']) ? array_map('intval', (array)$v['redes']) : null, true);
    $tem = fn(array $ks) => !$tirar || array_filter($ks, fn($k) => trim((string)(is_string($v[$k] ?? null) ? $v[$k] : '')) !== '');
    $gr = fn(string $n, bool $ab, string $h) => '<details class="grupo"'.($ab ? ' open' : '').'><summary>'.$n.'</summary><div class="grelha4">'.$h.'</div></details>';
    return '<fieldset class="inter-f" data-inter>'.($tirar ? '<div class="inter-h"><span class="avatar" data-avatar aria-hidden="true"></span><span class="inter-n"><b data-nome>Interveniente</b><small data-papel></small></span><button type="button" class="leve" data-editar hidden>Editar</button><button type="button" class="leve t2" data-tirar>Retirar</button></div>' : '')
        .'<div class="inter-c" data-corpo><p class="aviso erro" data-erro role="alert" hidden></p><div class="grelha4">'.$s('qualidade', 'Qualidade', QUALIDADES, 'suspeito').$s('tipo', 'Tipo', ['singular' => 'Pessoa singular', 'coletiva' => 'Pessoa coletiva']).$t('nome', 'Nome ou denominação').$t('alcunha', 'Alcunha').'</div>'
        .$gr('Identificação', (bool)$tem(['nif', 'doc_num', 'nascimento', 'nacionalidade', 'naturalidade', 'filiacao']), $t('nif', 'NIF ou NIPC', 'inputmode="numeric" data-nif').$s('doc_tipo', 'Documento', DOCUMENTOS).$t('doc_num', 'N.º do documento').'<label>Data de nascimento<input type="date" name="i['.$n.'][nascimento]" value="'.$c('nascimento').'"></label>'.$t('nacionalidade', 'Nacionalidade').$t('naturalidade', 'Naturalidade').'<div class="dupla">'.$t('filiacao', 'Filiação ou representantes legais').'</div>')
        .$gr('Contactos e observações', (bool)$tem(['morada', 'telefone', 'email', 'nota']), '<div class="dupla">'.$t('morada', 'Morada').'</div>'.$t('telefone', 'Telefone', 'inputmode="tel"').$t('email', 'Email', 'type="email"').'<div class="tudo"><label>Observações<textarea name="i['.$n.'][nota]" rows="3" maxlength="5000">'.$c('nota').'</textarea></label></div>').'</div>'
        .campos_carteiras("i[$n][carteiras]", empty($v['id']) ? 'Carteiras conhecidas' : 'Acrescentar carteiras', $c('carteiras'), $rd).'</fieldset>';
}
/** Campo de carteiras, uma por linha. O assistente transforma-o em linhas com reconhecimento imediato. */
function campos_carteiras(string $nome, string $rot, string $valor, string $redes): string {
    return '<div class="cart-g" data-cart><label>'.$rot.'<textarea name="'.$nome.'" rows="4" class="mono" spellcheck="false" placeholder="Um endereço por linha. Pode juntar uma descrição a seguir:&#10;bc1q… conta indicada na queixa">'.$valor.'</textarea></label>'.$redes.'</div>';
}
function csv_intervenientes($f, int $caso): void {
    fwrite($f, "\xEF\xBB\xBF"); linha_csv($f, ['Qualidade', 'Tipo', 'Nome', 'Alcunha', 'NIF/NIPC', 'Documento', 'N.º do documento', 'Nascimento/constituição', 'Nacionalidade', 'Naturalidade', 'Filiação/representantes', 'Morada', 'Telefone', 'Email', 'Observações', 'Carteiras']);
    foreach (intervenientes($caso) as $i) linha_csv($f, [QUALIDADES[$i['qualidade']], $i['tipo'] === 'coletiva' ? 'Pessoa coletiva' : 'Pessoa singular', $i['nome'], $i['alcunha'], $i['nif'], $i['doc_tipo'] ? DOCUMENTOS[$i['doc_tipo']] : '', $i['doc_num'], $i['nascimento'], $i['nacionalidade'], $i['naturalidade'], $i['filiacao'], $i['morada'], $i['telefone'], $i['email'], $i['nota'],
        implode(' | ', array_map(fn($c) => rede_carteira($c).' '.$c['addr'].($c['rotulo'] !== '' ? ' ('.$c['rotulo'].')' : ''), $i['carteiras']))]);
}
