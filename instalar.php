<?php
const IDDCHAIN = 1;
if (is_file(__DIR__.'/config.php')) { header('Location: index.php'); exit; }
require __DIR__.'/inc/boot.php';
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'");
header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');

// ligação às fontes, pedida pela própria página para não atrasar a abertura; só endereços fixos
if (($_GET['p'] ?? '') === 'ligacoes') {
    $m = curl_multi_init(); $h = [];
    foreach (['Bitcoin' => 'https://blockstream.info/api/blocks/tip/height', 'Tron' => 'https://api.trongrid.io/wallet/getnowblock', 'Redes EVM' => 'https://api.blockscout.com/', 'Preços' => 'https://coins.llama.fi/prices/current/coingecko:bitcoin', 'Atualizações' => 'https://api.github.com/'] as $n => $u) {
        $h[$n] = curl_init($u); curl_setopt_array($h[$n], [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 8, CURLOPT_USERAGENT => 'NAO-Crypto-Analises/'.VERSAO]); curl_multi_add_handle($m, $h[$n]);
    }
    do { curl_multi_exec($m, $ativo); if ($ativo) curl_multi_select($m, .5); } while ($ativo);
    $r = []; foreach ($h as $n => $c) $r[$n] = curl_getinfo($c, CURLINFO_RESPONSE_CODE) > 0;
    header('Content-Type: application/json'); echo json_encode($r); exit;
}

$falta = array_values(array_filter(['pdo_sqlite', 'curl', 'mbstring', 'zlib'], fn($x) => !extension_loaded($x)));
$sqlite = in_array('pdo_sqlite', $falta, true) ? '' : (new PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn();
/* [nome, está bem?, o que se encontrou ou como resolver, obrigatório?] */
$verifica = [
    ['PHP', PHP_VERSION_ID >= 80100, PHP_VERSION_ID >= 80100 ? PHP_VERSION : 'Tem '.PHP_VERSION.'. Escolha 8.1 ou superior no painel de alojamento.', true],
    ['Extensões PHP', !$falta, $falta ? 'Ative no painel: '.implode(', ', $falta) : 'Todas ativas', true],
    ['SQLite', $sqlite !== '' && version_compare($sqlite, '3.32.0', '>='), $sqlite === '' ? 'Depende da extensão pdo_sqlite' : (version_compare($sqlite, '3.32.0', '>=') ? $sqlite : "Tem $sqlite. É preciso 3.32 ou superior."), true],
    ['Escrita na pasta do site', is_writable(__DIR__), is_writable(__DIR__) ? 'Permitida' : 'Os ficheiros têm de pertencer ao utilizador do site', true],
    ['Atualizações e provas em ZIP', class_exists('ZipArchive'), class_exists('ZipArchive') ? 'Disponível' : 'Ative a extensão zip. Pode instalar sem ela.', false],
];
$impede = (bool)array_filter($verifica, fn($v) => $v[3] && !$v[1]);
$erros = [];
// fora do site sempre que o alojamento o permita
$fora = dirname(__DIR__).'/nao-crypto-dados'; $pode_fora = @is_writable(dirname(__DIR__));
$d = array_map(fn($v) => is_string($v) ? trim($v) : '', $_POST) + ['pasta' => $pode_fora ? $fora : __DIR__.'/dados', 'nome' => '', 'chave' => ''];
if ($_POST && !$impede) {
    try {
        if ($d['nome'] === '') throw new RuntimeException('Indique o nome de utilizador do administrador.');
        if (strlen($_POST['senha'] ?? '') < 10) throw new RuntimeException('A palavra-passe do administrador deve ter pelo menos 10 caracteres.');
        $pasta = rtrim($d['pasta'], '/');
        if (!str_starts_with($pasta, '/')) throw new RuntimeException('Indique o caminho completo da pasta da base de dados.');
        umask(0077); // base de dados legível só pelo utilizador do site: o nginx não a consegue servir
        if (!is_dir($pasta) && !@mkdir($pasta, 0700)) throw new RuntimeException("Não foi possível criar a pasta $pasta.");
        if (!is_writable($pasta)) throw new RuntimeException("O PHP não consegue escrever na pasta $pasta.");
        if (str_starts_with(realpath($pasta).'/', realpath(__DIR__).'/')) {
            if (realpath($pasta) === realpath(__DIR__)) throw new RuntimeException('A base de dados não pode ficar na raiz do site. Indique uma subpasta ou, melhor, uma pasta fora do site.');
            chmod($pasta, 0700);
            file_put_contents("$pasta/.htaccess", "Require all denied\n");
        }
        define('BASE_DADOS', realpath($pasta).'/nao_crypto_'.bin2hex(random_bytes(16)).'.sqlite');
        esquema(bd());
        q("INSERT INTO utilizadores (nome,hash,papel,criado) VALUES (?,?,'admin',?)", [$d['nome'], password_hash($_POST['senha'], PASSWORD_DEFAULT), agora()]);
        if ($d['chave'] !== '') def_gravar('evm_chave', $d['chave']);
        atualizar_esquema();
        if (!file_put_contents(__DIR__.'/config.php', "<?php\ndefined('IDDCHAIN') or exit;\nconst BASE_DADOS = ".var_export(BASE_DADOS, true).";\n", LOCK_EX)) throw new RuntimeException('Não foi possível gravar o config.php.');
        header('Location: index.php'); exit;
    } catch (RuntimeException $x) { $erros[] = $x->getMessage(); }
}
?><!doctype html><html lang="pt"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#f3f5fa"><meta name="robots" content="noindex"><title>Instalar · nao crypto análises</title>
<link rel="icon" href="assets/favicon.svg?<?= VERSAO ?>" type="image/svg+xml"><link rel="stylesheet" href="assets/app.css?<?= VERSAO ?>"><link rel="stylesheet" href="assets/entrada.css?<?= VERSAO ?>"><script src="assets/entrada.js?<?= VERSAO ?>" defer></script><script src="assets/instalar.js?<?= VERSAO ?>" defer></script></head>
<body class="porta instalador"><canvas aria-hidden="true"></canvas>
<header><img src="assets/logo-horizontal-azul.svg?<?= VERSAO ?>" alt="nao crypto análises" height="76"><span>Versão <?= VERSAO ?></span></header>
<main><section class="estado"><h1><?= $impede ? 'Falta um<br><em>pormenor.</em>' : 'Tudo a postos<br><em>para instalar.</em>' ?></h1>
<ul class="verifica"><?php foreach ($verifica as [$n, $ok, $t, $ob]) echo '<li class="'.($ok ? 'sim' : ($ob ? 'nao' : 'aten')).'"><b>'.e($n).'</b><span>'.e($t).'</span></li>'; ?><li class="espera" data-ligacoes><b>Ligação às fontes</b><span>A verificar…</span></li></ul></section>
<form method="post" class="form" data-instalar><?php foreach ($erros as $x) echo '<p class="aviso erro" role="alert">'.e($x).'</p>'; ?>
<h2>Conta de administrador</h2>
<label>Utilizador<input name="nome" autocomplete="username" value="<?= e($d['nome']) ?>" required autofocus></label>
<label>Palavra-passe<input type="password" name="senha" minlength="10" autocomplete="new-password" aria-describedby="d-senha" required></label><p class="dica" id="d-senha">Pelo menos 10 caracteres.</p>
<label class="ver-senha" hidden><input type="checkbox" data-ver-senha> Mostrar palavra-passe</label>
<h2>Dados</h2>
<label>Pasta da base de dados<input name="pasta" class="mono" value="<?= e($d['pasta']) ?>" spellcheck="false" aria-describedby="d-pasta" required></label><p class="dica" id="d-pasta"><?= str_starts_with($d['pasta'].'/', __DIR__.'/') ? 'Fica dentro do site, porque o alojamento não deixa criar pastas fora dele. É protegida com permissões 0700 e nome aleatório.' : 'Fica fora do site, onde nenhum visitante lhe chega. É criada automaticamente.' ?></p>
<label>Chave da API Blockscout <small>(opcional)</small><input name="chave" class="mono" value="<?= e($d['chave']) ?>" autocomplete="off" spellcheck="false" aria-describedby="d-chave"></label><p class="dica" id="d-chave">Só para Ethereum e outras redes 0x. É <a href="https://dev.blockscout.com" target="_blank" rel="noreferrer noopener">gratuita</a> e pode acrescentá-la depois.</p>
<button<?= $impede ? ' disabled' : '' ?>><?= $impede ? 'Resolva os pontos assinalados' : 'Instalar' ?></button></form></main></body></html>
