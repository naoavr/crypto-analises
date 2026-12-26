<?php
defined('IDDCHAIN') or exit;

const PAPEIS = ['por_classificar' => 'Por classificar', 'vitima' => 'Vítima', 'suspeito' => 'Suspeito', 'intermediario' => 'Intermediário', 'destino' => 'Destino', 'servico' => 'Serviço', 'outro' => 'Outro'];
/** Categorias onde o rasto deixa de poder ser seguido na blockchain: os fundos misturam-se com os de outros clientes. */
const PARAGENS = ['exchange', 'mixer', 'jogo', 'mercado', 'servico', 'mineracao', 'defi'];
const ESPECIAIS = ['coinbase', 'desconhecido', 'outros', ''];

/* ---------- registo de ações, em cadeia: cada linha inclui o hash da anterior ---------- */

function hash_registo(string $ant, array $r): string {
    return hash('sha256', implode("\x1f", [$ant, $r['quando'], $r['quem'], $r['ip'], $r['caso_id'] ?? '', $r['acao'], $r['detalhe']]));
}
function registar(string $acao, string $detalhe = '', ?int $caso = null, ?string $quem = null): void {
    $r = ['quando' => agora(), 'quem' => $quem ?? $_SESSION['nome'] ?? 'sistema', 'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'caso_id' => $caso, 'acao' => $acao, 'detalhe' => $detalhe];
    transacao(function () use ($r) {
        $ant = (string)valor('SELECT hash FROM registo ORDER BY id DESC LIMIT 1');
        q('INSERT INTO registo (quando,quem,ip,caso_id,acao,detalhe,hash) VALUES (?,?,?,?,?,?,?)', [...array_values($r), hash_registo($ant, $r)]);
    });
}
/** Devolve o id da primeira linha adulterada, ou null se a cadeia estiver íntegra. */
function verificar_registo(): ?int {
    $ant = ''; $esperado = 1; $seq = (int)valor("SELECT seq FROM sqlite_sequence WHERE name='registo'"); // lido antes: entretanto podem entrar linhas novas
    foreach (q('SELECT * FROM registo ORDER BY id') as $r) {
        if ((int)$r['id'] !== $esperado++ || $r['hash'] !== hash_registo($ant, $r)) return (int)$r['id'];
        $ant = $r['hash'];
    }
    return $esperado <= $seq ? $esperado : null; // faltam linhas no fim
}

/** Guarda o texto anterior de um campo do processo. Fica fora do registo, que não pode ser apagado, porque pode ter dados pessoais; no registo fica o SHA-256 do texto novo. */
function guardar_versao(int $caso, string $campo, string $antes, string $depois): string {
    if ($antes !== '') q('INSERT INTO versoes (caso_id,campo,texto,quem,ate) VALUES (?,?,?,?,?)', [$caso, $campo, $antes, $_SESSION['nome'] ?? '', agora()]);
    return n_int(mb_strlen($depois)).' caracteres, SHA-256 '.hash('sha256', $depois);
}
function versoes(int $caso, string $campo): string {
    $l = linhas('SELECT * FROM versoes WHERE caso_id=? AND campo=? ORDER BY id DESC', [$caso, $campo]); if (!$l) return '';
    $h = '<details class="versoes"><summary>Versões anteriores ('.count($l).')</summary>';
    foreach ($l as $x) $h .= '<section><h3>Até '.data($x['ate']).' UTC, substituída por '.e($x['quem']).'</h3><p class="texto">'.nl2br(e($x['texto'])).'</p><small class="mono">SHA-256 '.hash('sha256', $x['texto']).'</small></section>';
    return $h.'</details>';
}

/* ---------- endereços e processos ---------- */

function criar_endereco(string $fam, int $rede, string $addr, ?int $limite = null): int {
    $id = valor('SELECT id FROM enderecos WHERE rede=? AND addr=?', [$rede, $addr]);
    if ($id) return (int)$id;
    q('INSERT INTO enderecos (fam,rede,addr,tentar_em,limite,criado) VALUES (?,?,?,?,?,?)', [$fam, $rede, $addr, agora(), $limite ?? max(100, (int)def('limite', '1000')), agora()]);
    return (int)bd()->lastInsertId();
}
function juntar_ao_caso(int $caso, int $end, string $papel = 'por_classificar', string $origem = 'manual'): bool {
    q('DELETE FROM grafo_nos WHERE caso_id=? AND oculto=1 AND chave=(SELECT rede||\'|\'||addr FROM enderecos WHERE id=?)', [$caso, $end]);
    return q('INSERT OR IGNORE INTO caso_enderecos (caso_id,end_id,papel,origem,criado) VALUES (?,?,?,?,?)', [$caso, $end, isset(PAPEIS[$papel]) ? $papel : 'por_classificar', $origem, agora()])->rowCount() > 0;
}
function enderecos_do_caso(int $caso): array {
    return linhas('SELECT e.*, c.papel, c.nota nota_caso, c.origem FROM caso_enderecos c JOIN enderecos e ON e.id=c.end_id WHERE c.caso_id=? ORDER BY c.criado,e.id', [$caso]);
}
/** Categoria a mostrar para um endereço identificado: sanção, depois etiqueta própria, depois pública. */
function categoria(array $i): ?string { return isset($i['sancao']) ? 'sancao' : ($i['etq'][0]['cat'] ?? null); }

/* ---------- rastreio automático por saltos ---------- */

function criar_rastreio(int $caso, array $e, string $sentido, int $saltos, int $ramos, float $min): int {
    q('INSERT INTO rastreios (caso_id,end_id,sentido,saltos,ramos,min_usd,quem,criado) VALUES (?,?,?,?,?,?,?,?)', [$caso, $e['id'], $sentido, $saltos, $ramos, $min, $_SESSION['nome'] ?? '', agora()]);
    $id = (int)bd()->lastInsertId();
    q('INSERT INTO rastreio_nos (rastreio_id,addr,end_id,salto) VALUES (?,?,?,0)', [$id, $e['addr'], $e['id']]);
    return $id;
}

/** Trata um nó cuja recolha já terminou. Devolve false quando não há nada a fazer. */
function passo_rastreio(): bool { try { return seguir_no(); } finally { unset($GLOBALS['dono']); } }
function seguir_no(): bool {
    $n = linha("SELECT n.*, r.caso_id, k.user_id, r.sentido, r.saltos, r.ramos, r.min_usd, e.rede, e.fam, e.estado est, e.aviso, e.completo, e.tx_total, e.tx_lidas, e.limite
        FROM rastreio_nos n JOIN rastreios r ON r.id=n.rastreio_id JOIN enderecos e ON e.id=n.end_id JOIN casos k ON k.id=r.caso_id
        WHERE n.motivo='' AND r.estado='ativo' AND e.estado IN ('pronto','erro') ORDER BY n.salto,r.id LIMIT 1");
    if (!$n) {
        q("UPDATE rastreios SET estado='fim' WHERE estado='ativo' AND NOT EXISTS (SELECT 1 FROM rastreio_nos n WHERE n.rastreio_id=rastreios.id AND n.motivo='')");
        return false;
    }
    $GLOBALS['dono'] = (int)$n['user_id'];
    $fim = fn(string $m, string $d = '') => q('UPDATE rastreio_nos SET motivo=?, detalhe=? WHERE rastreio_id=? AND addr=?', [$m, $d, $n['rastreio_id'], $n['addr']])->rowCount() >= 0;
    if ($n['est'] === 'erro') return $fim('erro', (string)$n['aviso']);
    if ($n['salto'] >= $n['saltos']) return $fim('limite');
    if ($n['salto'] > 0 && !$n['completo'] && ($n['fam'] !== 'btc' || $n['tx_total'] > 2000)) return $fim('movimentado', n_int($n['tx_total'] ?? $n['tx_lidas']).($n['tx_total'] === null ? '+' : '').' transações');

    // Bitcoin até 2000 transações: lê-se o que falta antes de concluir. Sem isso, saídas antigas passavam por inexistentes
    if (!$n['completo'] && $n['fam'] === 'btc' && $n['tx_total'] !== null && $n['tx_total'] <= 2000 && $n['limite'] < $n['tx_total']) { pedir_recolha((int)$n['end_id'], $n['tx_total'] - $n['limite'] + 25); return true; }
    $parte = $n['completo'] ? '' : n_int($n['tx_lidas']).($n['tx_total'] !== null ? ' de '.n_int($n['tx_total']) : '').' transações lidas';

    // só conta o que saiu depois de os fundos entrarem (ou, para trás, o que entrou antes de saírem)
    $tempo = $n['desde'] ? ($n['sentido'] === 'out' ? ' AND quando>=?' : ' AND quando<=?') : '';
    $val = array_merge([$n['end_id'], $n['sentido']], $n['desde'] ? [$n['desde']] : []);
    $l = linhas("SELECT outro, SUM(usd) u, MIN(quando) a, MAX(quando) b, MIN(coinjoin) cj FROM movimentos WHERE end_id=? AND dir=? AND pos=1 AND falhou=0 AND usd IS NOT NULL$tempo GROUP BY outro ORDER BY u DESC, outro", $val);
    $total = array_sum(array_column($l, 'u'));
    $cj = array_filter($l, fn($x) => $x['cj']);
    $l = array_values(array_filter($l, fn($x) => !$x['cj'] && $x['u'] >= $n['min_usd'] && !in_array($x['outro'], ESPECIAIS, true)));
    if (!$l) return $fim($cj ? 'coinjoin' : (sem_preco((int)$n['end_id']) ? 'sem_preco' : ($parte ? 'parcial' : 'sem_saidas')), $parte);
    $seg = array_slice($l, 0, (int)$n['ramos']); $ident = identificar($n['fam'], array_column($seg, 'outro'));
    $ja = (int)valor('SELECT COUNT(*) FROM rastreio_nos WHERE rastreio_id=?', [$n['rastreio_id']]);
    transacao(function () use ($seg, $ident, $n, $ja, $fim, $l, $total, $parte) {
        foreach ($seg as $x) {
            if ($ja++ >= 60) { $fim('teto'); return; }
            $c = categoria($ident[$x['outro']] ?? []); $id = null; $motivo = '';
            if ($c === 'sancao' || in_array($c, PARAGENS, true)) $motivo = 'servico';
            elseif (!valor('SELECT 1 FROM rastreio_nos WHERE rastreio_id=? AND addr=?', [$n['rastreio_id'], $x['outro']])) {
                $id = criar_endereco($n['fam'], (int)$n['rede'], $x['outro'], min(500, max(100, (int)def('limite', '1000'))));
                juntar_ao_caso((int)$n['caso_id'], $id, 'por_classificar', 'rastreio');
            }
            q('INSERT OR IGNORE INTO rastreio_nos (rastreio_id,addr,end_id,salto,pai,desde,usd,motivo) VALUES (?,?,?,?,?,?,?,?)',
                [$n['rastreio_id'], $x['outro'], $id, $n['salto'] + 1, $n['addr'], $n['sentido'] === 'out' ? $x['a'] : $x['b'], $x['u'], $motivo]);
        }
        $soma = array_sum(array_column($seg, 'u'));
        $fim('seguido', count($seg).' de '.count($l).' contraparte(s), '.($total > 0 ? round(100 * $soma / $total) : 0).'% do valor'.($parte ? '. Análise parcial: '.$parte.', pode haver mais' : ''));
    });
    return true;
}
function motivo(array $n, array $ident): string {
    return match ($n['motivo']) {
        '' => 'A recolher', 'seguido' => 'Seguido: '.$n['detalhe'], 'limite' => 'Limite de saltos atingido', 'sem_saidas' => $n['sentido'] === 'out' ? 'Sem saídas acima do mínimo: os fundos podem continuar aqui' : 'Sem entradas acima do mínimo',
        'parcial' => 'Não conclusivo, análise parcial'.($n['detalhe'] !== '' ? ' ('.$n['detalhe'].')' : '').': pode haver movimentos mais antigos. Use "Ler mais" no endereço e repita o rastreio',
        'sem_preco' => 'Parou: faltam preços para avaliar os movimentos. Atualize o endereço e repita', 'coinjoin' => 'CoinJoin: rasto interrompido', 'movimentado' => 'Muito movimento, provável serviço ('.$n['detalhe'].')', 'teto' => 'Parou: limite de 60 endereços por rastreio',
        'erro' => 'Falha na recolha: '.$n['detalhe'], 'servico' => ($c = categoria($ident)) === 'sancao' ? 'Endereço sancionado' : 'Entrou em: '.(CATEGORIAS[$c][0] ?? 'serviço'), default => $n['motivo'],
    };
}

/* ---------- grafo ---------- */

/** Família visual do nó: a cor e o ícone dizem o que a entidade é. */
function tipo_no(?string $c, ?array $e): string {
    if ($c === 'sancao') return 'sancao';
    if ($c && CATEGORIAS[$c][1] === 2) return 'ameaca';
    if ($c === 'mixer') return 'mixer';
    if ($c === 'exchange') return 'exchange';
    if ($c && CATEGORIAS[$c][1] === 1) return 'atencao';
    if ($e && in_array($e['papel'], ['suspeito', 'vitima'], true)) return $e['papel'];
    if ($c && $c !== 'pessoa' && $c !== 'outro') return 'servico';
    return $e ? 'carteira' : 'novo';
}

function chave_valida(string $k): bool { return (bool)preg_match('/^\d{1,6}\|[A-Za-z0-9]{4,100}$/', $k); }

function grafo(int $caso, float $min = 0, int $top = 5, string $de = '', string $ate = ''): array {
    $ends = enderecos_do_caso($caso); $no = []; $lig = []; $pares = [];
    foreach ($ends as $e) $no[$e['rede'].'|'.$e['addr']] = $e;
    $f = ''; $fv = [];
    if ($de !== '') { $f .= ' AND quando>=?'; $fv[] = $de; }
    if ($ate !== '') { $f .= ' AND quando<?'; $fv[] = gmdate('Y-m-d', strtotime($ate.' UTC') + 86400); }
    $terminais = array_flip(q('SELECT DISTINCT e.rede||\'|\'||n.addr FROM rastreio_nos n JOIN rastreios r ON r.id=n.rastreio_id JOIN enderecos e ON e.id=r.end_id WHERE r.caso_id=?', [$caso])->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ends as $e) {
        $eu = $e['rede'].'|'.$e['addr'];
        foreach (linhas("SELECT outro,dir,ativo,contrato,somadec(qtd) q,SUM(usd) u,COUNT(DISTINCT txid) n,MIN(quando) a,MAX(quando) b,MIN(troco) t FROM movimentos
            WHERE end_id=? AND pos=1 AND falhou=0 AND dir<>'self' AND preco_id IS NOT NULL AND outro NOT IN ('desconhecido','outros','')$f GROUP BY outro,dir,ativo,contrato", [$e['id'], ...$fv]) as $m) {
            $ele = $e['rede'].'|'.$m['outro']; $k = $m['dir'] === 'out' ? "$eu>$ele" : "$ele>$eu"; $at = $m['ativo'].$m['contrato'];
            // com os dois lados analisados, a mesma ligação aparece duas vezes: fica a vista mais completa
            if (!isset($lig[$k][$at]) || $m['u'] > $lig[$k][$at]['u']) $lig[$k][$at] = $m;
            if (!isset($no[$ele])) $pares[$ele][$eu] = ($pares[$ele][$eu] ?? 0) + (float)$m['u'];
        }
    }
    $ident = identificar_linhas(array_map(fn($k) => array_combine(['rede', 'addr'], explode('|', $k, 2)), array_merge(array_keys($pares), array_keys($no))), 'addr');
    $id_de = function (string $k) use ($ident) { [$r, $a] = explode('|', $k, 2); return $ident[fam_de($r)][$a] ?? []; };
    $maiores = [];
    foreach ($pares as $ele => $por) foreach ($por as $eu => $u) $maiores[$eu][$ele] = $u;
    $entra = [];
    foreach ($maiores as $l) { arsort($l); foreach (array_slice($l, 0, $top, true) as $k => $u) if ($u >= $min) $entra[$k] = $u; }
    foreach ($pares as $ele => $por) {
        $u = array_sum($por); $c = categoria($id_de($ele));
        if (isset($terminais[$ele]) || ($u >= max($min, 1) && (count($por) > 1 || $c === 'sancao' || ($c && CATEGORIAS[$c][1] === 2)))) $entra[$ele] = $u;
    }
    arsort($entra); $entra = array_slice($entra, 0, 200, true);
    $sin = []; // ligações com transações assinaladas neste processo
    foreach (linhas("SELECT e.rede, e.addr, m.outro, m.dir, COUNT(DISTINCT m.txid) n FROM caso_tx t JOIN enderecos e ON e.rede=t.rede JOIN caso_enderecos k ON k.end_id=e.id AND k.caso_id=t.caso_id JOIN movimentos m ON m.end_id=e.id AND m.txid=t.txid WHERE t.caso_id=? AND t.motivo<>'afastada' AND m.dir<>'self' GROUP BY 1,2,3,4", [$caso]) as $s) {
        $eu = $s['rede'].'|'.$s['addr']; $ele = $s['rede'].'|'.$s['outro']; $k = $s['dir'] === 'out' ? "$eu>$ele" : "$ele>$eu"; $sin[$k] = max($sin[$k] ?? 0, (int)$s['n']);
        if (isset($pares[$ele])) $entra[$ele] ??= array_sum($pares[$ele]); // as assinaladas aparecem sempre, com qualquer filtro
    }
    $pos = []; foreach (linhas('SELECT * FROM grafo_nos WHERE caso_id=?', [$caso]) as $x) $pos[$x['chave']] = $x;
    $tit = titulares($caso); $nos = []; $ocultos = 0;
    foreach (array_merge(array_keys($no), array_keys($entra)) as $k) {
        if (!empty($pos[$k]['oculto'])) { $ocultos++; continue; }
        [$r, $a] = explode('|', $k, 2); $e = $no[$k] ?? null; $i = $id_de($k); $c = categoria($i);
        $nos[$k] = ['k' => $k, 'addr' => $a, 'rede' => REDES[(int)$r][0], 'nome' => $a === 'coinbase' ? 'Recompensa de mineração' : (isset($tit[$k]) ? $tit[$k] : (isset($i['sancao']) ? ($i['sancao_nome'] ?: 'Sancionado') : ($i['etq'][0]['grupo'] ?? $i['etq'][0]['nome'] ?? ''))),
            'cat' => $c === 'sancao' ? 'Sancionado' : ($c ? CATEGORIAS[$c][0] : ''), 'g' => $c === 'sancao' ? 2 : ($c ? CATEGORIAS[$c][1] : -1), 'tipo' => tipo_no($c, $e), 'caso' => (bool)$e, 'papel' => $e && $e['papel'] !== 'por_classificar' ? PAPEIS[$e['papel']] : '',
            'raiz' => $e && $e['origem'] === 'manual', 'estado' => $e['estado'] ?? '', 'parcial' => $e && $e['estado'] === 'pronto' && !$e['completo'], 'x' => $pos[$k]['x'] ?? null, 'y' => $pos[$k]['y'] ?? null];
    }
    $lin = [];
    foreach ($lig as $k => $ats) {
        [$x, $y] = explode('>', $k, 2);
        if (!isset($nos[$x], $nos[$y])) continue;
        $u = array_sum(array_column($ats, 'u')); uasort($ats, fn($p, $q) => $q['u'] <=> $p['u']); $p = reset($ats);
        $lin[] = ['de' => $x, 'para' => $y, 'usd' => round($u, 2), 'txt' => n_qtd(arredondar($p['q'])).' '.$p['ativo'].(count($ats) > 1 ? ' +'.(count($ats) - 1) : ''),
            'n' => array_sum(array_column($ats, 'n')), 'a' => substr(min(array_column($ats, 'a')), 0, 10), 'b' => substr(max(array_column($ats, 'b')), 0, 10), 'troco' => (bool)$p['t'], 'sin' => $sin[$k] ?? 0];
    }
    $conj = [];
    foreach (linhas("SELECT '0|'||e.addr x, '0|'||c.addr y, COUNT(*) n FROM cogastos c JOIN caso_enderecos k ON k.end_id=c.end_id AND k.caso_id=? JOIN enderecos e ON e.id=c.end_id GROUP BY 1,2", [$caso]) as $c)
        if (isset($nos[$c['x']], $nos[$c['y']]) && !isset($conj[$c['y'].$c['x']])) $conj[$c['x'].$c['y']] = $c;
    return ['nos' => array_values($nos), 'lig' => $lin, 'conj' => array_values($conj), 'ocultos' => $ocultos, 'fora' => count($pares) - count(array_intersect_key($entra, $pares))];
}
/** Valor curto para o grafo: 4 casas chegam, exceto em quantias muito pequenas. */
function arredondar(string $v): string { [$i, $d] = explode('.', $v); return ltrim(substr($d, 0, 4), '0') === '' ? $v : $i.'.'.substr($d, 0, 4); }

/** Contrapartes partilhadas por dois ou mais endereços do processo. */
function ligacoes_comuns(int $caso, int $max = 200): array {
    return linhas("SELECT e.rede, e.fam, m.outro, (SELECT k.papel FROM enderecos x JOIN caso_enderecos k ON k.end_id=x.id WHERE k.caso_id=c.caso_id AND x.rede=e.rede AND x.addr=m.outro) papel, COUNT(DISTINCT m.end_id) n, COUNT(DISTINCT m.txid) t, SUM(CASE WHEN m.dir='out' THEN m.usd END) v, SUM(CASE WHEN m.dir='in' THEN m.usd END) r, GROUP_CONCAT(DISTINCT m.end_id) quais
        FROM movimentos m JOIN caso_enderecos c ON c.end_id=m.end_id AND c.caso_id=? JOIN enderecos e ON e.id=m.end_id
        WHERE m.pos=1 AND m.falhou=0 AND m.dir<>'self' AND m.preco_id IS NOT NULL AND m.outro NOT IN ('coinbase','desconhecido','outros','')
        GROUP BY e.rede, m.outro HAVING n>1 ORDER BY n DESC, SUM(m.usd) DESC LIMIT $max", [$caso]);
}
/** Movimentos entre dois endereços, vistos de quem envia ou, se não estiver analisado, de quem recebe. */
function movimentos_entre(int $caso, int $rede, string $de, string $para): array {
    $s = fn($eu, $dir, $o) => linhas("SELECT m.* FROM movimentos m JOIN enderecos e ON e.id=m.end_id JOIN caso_enderecos k ON k.end_id=e.id AND k.caso_id=? WHERE e.rede=? AND e.addr=? AND m.dir=? AND m.outro=? AND m.pos=1 AND m.falhou=0 AND m.preco_id IS NOT NULL ORDER BY m.quando DESC LIMIT 300", [$caso, $rede, $eu, $dir, $o]);
    $a = $s($de, 'out', $para); $b = $s($para, 'in', $de);
    return count($a) >= count($b) ? $a : $b;
}

/* ---------- exportação de prova ---------- */

function csv_movimentos($f, array $a): void {
    fwrite($f, "\xEF\xBB\xBF");
    // símbolos de tokens e etiquetas vêm de terceiros: impede que o Excel os execute como fórmulas
    $l = fn(array $x) => linha_csv($f, $x);
    $l(['Data UTC', 'Rede', 'Endereço analisado', 'Sentido', 'Contraparte', 'Identificação', 'Sancionado', 'Ativo', 'Contrato', 'Contrato verificado', 'Quantidade', 'USD à data', 'Tipo', 'Falhou', 'CoinJoin', 'Possível troco', 'Bloco', 'Transação']);
    $ult = null;
    do {
        $r = linhas('SELECT * FROM movimentos WHERE end_id=?'.($ult ? ' AND (quando,id)<(?,?)' : '').' ORDER BY quando DESC,id DESC LIMIT 2000', $ult ? [$a['id'], ...$ult] : [$a['id']]);
        $i = identificar($a['fam'], array_column($r, 'outro'));
        foreach ($r as $m) {
            $d = $i[$m['outro']] ?? [];
            $l([$m['quando'], REDES[$a['rede']][0], $a['addr'], ['in' => 'recebido', 'out' => 'enviado', 'self' => 'próprio'][$m['dir']], $m['outro'], implode(' | ', array_filter([$d['sancao_nome'] ?? '', ...array_column($d['etq'] ?? [], 'nome')])), isset($d['sancao']) ? 'sim' : '',
                $m['ativo'], $m['contrato'], $m['contrato'] ? ($m['preco_id'] ? 'sim' : 'não') : '', str_replace('.', ',', rtrim(rtrim($m['qtd'], '0'), '.')), $m['usd'] === null ? '' : number_format($m['usd'], 2, ',', ''), $m['tipo'], $m['falhou'] ? 'sim' : '', $m['coinjoin'] ? 'sim' : '', $m['troco'] ? 'sim' : '', $m['bloco'], $m['txid']]);
        }
        if ($r) $ult = [end($r)['quando'], (int)end($r)['id']];
    } while (count($r) === 2000);
}
function linha_csv($f, array $x): void { fputcsv($f, array_map(fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'".$v : $v, $x), ';', '"', ''); }

/** ZIP com as respostas originais, os movimentos em CSV e um manifesto de SHA-256. Devolve [ficheiro temporário, SHA-256 do manifesto]. Escreve à medida que lê: a memória não cresce com o processo. */
function pacote_prova(array $c): array {
    foreach (glob(sys_get_temp_dir().'/idc??????') ?: [] as $v) if (@filemtime($v) < time() - 7200) @unlink($v); // restos de exportações interrompidas
    $tmp = tempnam(sys_get_temp_dir(), 'idc'); register_shutdown_function(fn() => @unlink($tmp)); // corre mesmo que o pedido seja cortado a meio
    $z = new Zip($tmp); $man = fopen('php://temp', 'w+'); linha_csv($man, ['ficheiro', 'sha256', 'bytes', 'recolhido em (UTC)', 'origem']);
    $csv = function (string $n, callable $f) use ($z, $man) { $t = fopen('php://temp', 'w+'); $f($t); rewind($t); $x = stream_get_contents($t); fclose($t); $z->texto($n, $x); linha_csv($man, [$n, hash('sha256', $x), strlen($x), agora(), 'gerado por nao crypto análises '.VERSAO]); };
    foreach (enderecos_do_caso((int)$c['id']) as $e) {
        $dir = $e['rede'].'_'.$e['addr'];
        foreach (q('SELECT id,quando,url,bytes,sha256,corpo FROM provas WHERE end_id=? ORDER BY id', [$e['id']]) as $p) {
            $gz = is_resource($p['corpo']) ? stream_get_contents($p['corpo']) : $p['corpo']; $corpo = gzdecode($gz);
            if ($corpo === false || hash('sha256', $corpo) !== $p['sha256']) throw new RuntimeException("A resposta original n.º {$p['id']} não corresponde ao SHA-256 registado.");
            $n = "$dir/original_".sprintf('%06d', $p['id']).'.json'; $z->comprimido($n, $gz, strlen($corpo));
            linha_csv($man, [$n, $p['sha256'], $p['bytes'], $p['quando'], $p['url']]);
        }
        $csv("$dir/movimentos.csv", fn($f) => csv_movimentos($f, $e));
    }
    $csv('intervenientes.csv', fn($f) => csv_intervenientes($f, (int)$c['id'])); $csv('transacoes_assinaladas.csv', fn($f) => csv_assinaladas($f, (int)$c['id']));
    rewind($man); $m = stream_get_contents($man); $h = hash('sha256', $m);
    $z->texto('manifesto.csv', $m); $z->texto('manifesto.sha256', "$h  manifesto.csv\n"); $z->fechar();
    return [$tmp, $h];
}

/** Minúsculas e sem acentos, para a pesquisa aceitar "joao" por "João". */
function simples(string $t): string {
    return strtr(mb_strtolower($t), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n']);
}

/** Processos do utilizador onde aparecem todas as palavras: id => onde foi encontrado, quando não se vê no título nem no número. */
function pesquisar_casos(string $b): array {
    $pal = array_slice(preg_split('/\s+/u', simples($b), -1, PREG_SPLIT_NO_EMPTY), 0, 8); $r = []; $u = dono(); if (!$pal) return $r;
    $tem = fn(string $t, string $p) => str_contains($t, $p) || (strlen($p) > 5 && ctype_digit($p) && str_contains(str_replace([' ', '.', '-'], '', $t), $p));
    $pes = $ends = [];
    foreach (linhas('SELECT i.* FROM intervenientes i JOIN casos c ON c.id=i.caso_id WHERE c.user_id=? ORDER BY i.id', [$u]) as $i) $pes[$i['caso_id']][] = [($i['nome'] ?: $i['alcunha']).' ('.mb_strtolower(QUALIDADES[$i['qualidade']] ?? '').')', simples(implode("\n", [$i['nome'], $i['alcunha'], $i['nif'], $i['doc_num'], $i['telefone'], $i['email']]))];
    if (array_filter($pal, fn($p) => strlen($p) > 5)) foreach (linhas('SELECT k.caso_id, e.addr FROM caso_enderecos k JOIN enderecos e ON e.id=k.end_id JOIN casos c ON c.id=k.caso_id WHERE c.user_id=? UNION SELECT i.caso_id, w.addr FROM inter_carteiras w JOIN intervenientes i ON i.id=w.inter_id JOIN casos c ON c.id=i.caso_id WHERE c.user_id=?', [$u, $u]) as $e) $ends[$e['caso_id']][] = $e['addr'];
    foreach (linhas('SELECT id,ref,titulo,descricao FROM casos WHERE user_id=?', [$u]) as $c) {
        $vis = simples($c['titulo']."\n".$c['ref']); $desc = simples($c['descricao']); $onde = [];
        foreach ($pal as $p) {
            if ($tem($vis, $p)) continue;
            foreach ($pes[$c['id']] ?? [] as [$n, $t]) if ($tem($t, $p)) { $onde[$n] = 1; continue 2; }
            if (strlen($p) > 5) foreach ($ends[$c['id']] ?? [] as $a) if (str_contains(strtolower($a), $p)) { $onde[curto($a)] = 1; continue 2; }
            if ($tem($desc, $p)) { $onde['na descrição'] = 1; continue; }
            continue 2;
        }
        $r[(int)$c['id']] = implode(', ', array_keys($onde));
    }
    return $r;
}
