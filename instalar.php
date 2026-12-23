<?php
const IDDCHAIN = 1;
if (is_file(__DIR__.'/config.php')) { header('Location: index.php'); exit; }
require __DIR__.'/inc/boot.php';
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'");
$erros = [];
if (PHP_VERSION_ID < 80100) $erros[] = 'É necessário PHP 8.1 ou superior (tem '.PHP_VERSION.').';
foreach (['pdo_sqlite', 'curl', 'mbstring', 'zlib'] as $x) if (!extension_loaded($x)) $erros[] = "Falta a extensão PHP $x.";
if (!$erros && version_compare($v = (new PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn(), '3.32.0', '<')) $erros[] = "É necessário SQLite 3.32 ou superior (tem $v).";
if (!is_writable(__DIR__)) $erros[] = 'O PHP não consegue escrever nesta pasta (é preciso para criar o config.php).';
$d = array_map(fn($v) => trim((string)$v), $_POST) + ['pasta' => __DIR__.'/dados', 'nome' => '', 'chave' => ''];
if ($_POST && !$erros) {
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
        q('INSERT INTO utilizadores (nome,hash,criado) VALUES (?,?,?)', [$d['nome'], password_hash($_POST['senha'], PASSWORD_DEFAULT), agora()]);
        if ($d['chave'] !== '') def_gravar('evm_chave', $d['chave']);
        ofac_inicial();
        if (!file_put_contents(__DIR__.'/config.php', "<?php\ndefined('IDDCHAIN') or exit;\nconst BASE_DADOS = ".var_export(BASE_DADOS, true).";\n", LOCK_EX)) throw new RuntimeException('Não foi possível gravar o config.php.');
        header('Location: index.php'); exit;
    } catch (RuntimeException $x) { $erros[] = $x->getMessage(); }
}
$campo = fn($n, $t, $tipo = 'text', $r = 'required') => "<label>$t<input type=\"$tipo\" name=\"$n\" value=\"".($tipo === 'password' ? '' : e($d[$n] ?? ''))."\" $r></label>";
?><!doctype html><html lang="pt"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Instalar NAO Crypto Análises</title><link rel="icon" href="assets/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="assets/app.css">
<main class="entrada larga"><h1>Instalar NAO Crypto Análises</h1>
<?php foreach ($erros as $x) echo '<p class="aviso erro">'.e($x).'</p>'; ?>
<form method="post" class="form grelha"><fieldset><legend>Administrador</legend><?= $campo('nome', 'Utilizador').$campo('senha', 'Palavra-passe (mín. 10 caracteres)', 'password') ?></fieldset>
<fieldset><legend>Dados</legend><?= $campo('pasta', 'Pasta da base de dados (de preferência fora do site)').$campo('chave', 'Chave da API Blockscout (opcional, só para redes EVM)', 'text', '') ?></fieldset>
<button>Instalar</button></form></main></html>
