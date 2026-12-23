<?php defined('IDDCHAIN') or exit; $titulo = 'Ameaças · nao crypto análises';
$cats = ameacas_cat(); $cat = (string)($_GET['cat'] ?? ''); if ($cat !== 'sancao' && !in_array($cat, $cats, true)) $cat = '';
$b = trim((string)($_GET['q'] ?? '')); $g = (string)($_GET['g'] ?? ''); $pag = max(1, (int)($_GET['pag'] ?? 1)); $por = 50; $ini = ($pag - 1) * $por; $in = "'".implode("','", $cats)."'";
$liga = fn(array $a) => url('ameacas', array_filter($a, fn($x) => $x !== '' && $x !== null));
$pags = fn(int $t, array $a) => str_replace('p=ver&amp;', 'p=ameacas&amp;', paginas($t, $por, $pag, array_filter($a)));
$n = array_column(linhas("SELECT cat, COUNT(*) n FROM etiquetas WHERE grupo IS NOT NULL AND cat IN ($in) GROUP BY cat"), 'n', 'cat'); $n['sancao'] = (int)valor('SELECT COUNT(*) FROM sancoes');
$nome_cat = fn($c) => $c === 'sancao' ? 'Sancionado (OFAC)' : CATEGORIAS[$c][0];
/* endereços já vistos nas análises, como analisados ou como contraparte */
$vistos = 'SELECT outro a FROM movimentos UNION SELECT addr FROM enderecos'; ?>
<div class="cab-pag"><div><h1>Ameaças</h1><p>Entidades conhecidas que fazem disparar alertas nas análises.</p></div></div>
<?php if (def('ameacas_data') === '') echo '<p class="aviso" data-tick="0">A carregar os dados de ameaças. Atualize a página dentro de um minuto.</p>'; ?>
<form class="procura" method="get"><input type="hidden" name="p" value="ameacas"><?php if ($cat) echo '<input type="hidden" name="cat" value="'.e($cat).'">'; ?><input name="q" value="<?= e($b) ?>" placeholder="Nome ou endereço: Lazarus, LockBit, Tornado Cash, bc1…" aria-label="Procurar ameaças" spellcheck="false"><button>Procurar</button></form>
<?php if ($g !== '' && $cat) {
    $s = $cat === 'sancao'; $w = $s ? 'FROM sancoes WHERE nome=?' : 'FROM etiquetas WHERE grupo=? AND cat=? AND grupo IS NOT NULL'; $v = $s ? [$g] : [$g, $cat];
    $tot = (int)valor("SELECT COUNT(*) $w", $v); $l = linhas('SELECT * '.$w.' ORDER BY '.($s ? 'addr' : 'data DESC, addr')." LIMIT $por OFFSET $ini", $v); $vi = [];
    if ($l) { $q = implode(',', array_fill(0, count($l), '?')); $as = array_column($l, 'addr'); $vi = array_flip(q("SELECT DISTINCT outro FROM movimentos WHERE outro IN ($q) UNION SELECT addr FROM enderecos WHERE addr IN ($q)", [...$as, ...$as])->fetchAll(PDO::FETCH_COLUMN)); }
    echo '<p class="sub"><a href="'.e($liga(['cat' => $cat, 'q' => $b])).'">Ameaças</a></p><h2 class="grande">'.e($g).'</h2><p class="dica">'.e($nome_cat($cat)).' · '.n_int($tot).' endereço(s)</p><div class="tab"><table><thead><tr><th>Endereço<th>'.($s ? 'Moedas' : 'Descrição').'<th>Fonte<th>'.($s ? 'Lista de' : 'Registado em').'<th>Nas suas análises<th></thead><tbody>';
    foreach ($l as $x) { $f = $s ? 'https://sanctionssearch.ofac.treas.gov/' : (string)$x['fonte']; $ok = $s ? (preg_match('/^0x[0-9a-f]{40}$|^bc1|^[13]/', $x['addr']) === 1) : true;
        echo '<tr><td class="mono quebra">'.e($x['addr']).'<td class="quebra">'.e($s ? $x['ativos'] : $x['nome']).'<td>'.(preg_match('~^https?://~', $f) ? '<a href="'.e($f).'" target="_blank" rel="noreferrer noopener">'.e(preg_replace('/^www\./', '', (string)parse_url($f, PHP_URL_HOST))).'</a>' : e($f)).'<td>'.e($s ? def('ofac_data') : ($x['data'] ?: 'sem data')).'<td>'.(isset($vi[$x['addr']]) ? '<span class="marca-e g2">Sim</span>' : '–')
            .'<td class="acoes"><button class="leve" data-copiar="'.e($x['addr']).'">Copiar</button>'.($ok ? '<form method="post" action="'.url('analisar').'">'.campo_csrf().'<input type="hidden" name="endereco" value="'.e($x['addr']).'"><input type="hidden" name="redes[]" value="1"><button class="leve">Analisar</button></form>' : '').'</tr>'; }
    echo '</tbody></table></div>'.$pags($tot, ['cat' => $cat, 'g' => $g, 'q' => $b]);
} else {
    echo '<nav class="chips" aria-label="Tipo"><a href="'.e($liga(['q' => $b])).'"'.($cat === '' ? ' aria-current="page"' : '').'>Todas</a>'; foreach (['sancao', ...$cats] as $c) if (!empty($n[$c])) echo '<a href="'.e($liga(['cat' => $c, 'q' => $b])).'"'.($cat === $c ? ' aria-current="page"' : '').'>'.e($nome_cat($c)).' <small>'.n_int($n[$c]).'</small></a>'; echo '</nav>';
    $like = '%'.addcslashes($b, '%_\\').'%'; $ex = preg_match('/^(0x|bc1)/i', $b) ? strtolower($b) : $b; $p1 = $p2 = null; $v = [];
    if ($cat !== 'sancao') { $p1 = "SELECT cat, grupo g, COUNT(*) n, MAX(data) d, fonte f, SUM(addr IN ($vistos)) v FROM etiquetas WHERE grupo IS NOT NULL AND ".($cat ? 'cat=?' : "cat IN ($in)").($b !== '' ? " AND (grupo LIKE ? ESCAPE '\\' OR nome LIKE ? ESCAPE '\\' OR addr=?)" : '').' GROUP BY cat, grupo'; $v = [...($cat ? [$cat] : []), ...($b !== '' ? [$like, $like, $ex] : [])]; }
    if ($cat === '' || $cat === 'sancao') { $p2 = "SELECT 'sancao' cat, nome g, COUNT(*) n, NULL d, 'OFAC' f, SUM(addr IN ($vistos)) v FROM sancoes WHERE 1".($b !== '' ? " AND (nome LIKE ? ESCAPE '\\' OR addr=?)" : '').' GROUP BY nome'; if ($b !== '') array_push($v, $like, $ex); }
    $u = implode(' UNION ALL ', array_filter([$p1, $p2])); $tot = (int)valor("SELECT COUNT(*) FROM ($u)", $v);
    $l = linhas("SELECT * FROM ($u) ORDER BY v>0 DESC, CASE cat WHEN 'hackers' THEN 0 WHEN 'sancao' THEN 1 WHEN 'mixer' THEN 2 WHEN 'ransomware' THEN 3 WHEN 'terrorismo' THEN 4 WHEN 'roubo' THEN 5 ELSE 6 END, n DESC, g LIMIT $por OFFSET $ini", $v);
    if (!$l) echo '<p class="vazio">Nada encontrado para "'.e($b).'". Não significa que seja seguro: só que não consta destas fontes.</p>'; else {
        echo '<div class="tab"><table><thead><tr><th>Entidade<th>Tipo<th class="n">Endereços<th>Mais recente<th>Fonte<th class="n">Nas suas análises</thead><tbody>';
        foreach ($l as $x) echo '<tr><td class="quebra"><a class="tit" href="'.e($liga(['cat' => $x['cat'], 'g' => $x['g'], 'q' => $b])).'">'.e($x['g']).'</a><td><span class="marca-e g'.($x['cat'] === 'sancao' ? 2 : CATEGORIAS[$x['cat']][1]).'">'.e($nome_cat($x['cat'])).'</span><td class="n">'.n_int($x['n']).'<td>'.e($x['cat'] === 'sancao' ? def('ofac_data') : ($x['d'] ?: 'sem data')).'<td>'.e($x['f'] === 'OFAC' ? 'OFAC' : (preg_replace('/^www\./', '', (string)parse_url((string)$x['f'], PHP_URL_HOST)) ?: $x['f'])).'<td class="n">'.($x['v'] ? '<span class="marca-e g2">'.n_int($x['v']).'</span>' : '–').'</tr>';
        echo '</tbody></table></div>'.$pags($tot, ['cat' => $cat, 'q' => $b]);
    } ?><p class="dica">Dados de ameaças de <?= e(def('ameacas_data')) ?>. Lista OFAC de <?= e(def('ofac_data')) ?>. Estes grupos mudam de endereço com frequência: não constar aqui não prova que uma carteira esteja limpa.</p><?php } ?>
