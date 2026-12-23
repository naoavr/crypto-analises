<?php
defined('IDDCHAIN') or exit;

/* Atualizações a partir das releases do GitHub: descarrega, confirma o SHA-256, valida, faz cópias de segurança e só depois substitui. */

function pasta_site(): string { return dirname(__DIR__); }
function versao_nova(): bool { return version_compare(def('versao_num', '0'), VERSAO, '>'); }

function procurar_versao(): void {
    $j = obter_json(rtrim(def('github_api', 'https://api.github.com'), '/').'/repos/'.REPOSITORIO.'/releases/latest');
    $v = ltrim((string)($j['tag_name'] ?? ''), 'v');
    if (!preg_match('/^\d+\.\d+\.\d+$/', $v)) throw new RuntimeException('A release mais recente não tem um número de versão válido.');
    foreach ($j['assets'] ?? [] as $a) if ($a['name'] === "nao-crypto-analises-$v.zip") {
        if (!preg_match('/^sha256:([0-9a-f]{64})$/', (string)($a['digest'] ?? ''), $m)) throw new RuntimeException('O GitHub não indicou o SHA-256 da release.');
        foreach (['num' => $v, 'url' => $a['browser_download_url'], 'sha256' => $m[1], 'notas' => mb_substr((string)($j['body'] ?? ''), 0, 4000), 'vista' => agora(), 'erro' => ''] as $k => $x) def_gravar("versao_$k", (string)$x);
        return;
    }
    throw new RuntimeException("A release $v não tem o pacote de instalação.");
}
/** Razão pela qual não é possível atualizar, ou null. */
function impedimento_atualizar(): ?string {
    if (!class_exists('ZipArchive')) return 'Para atualizar a partir daqui falta a extensão PHP zip.';
    foreach (['', '/inc', '/assets', '/data'] as $d) if (!is_writable(pasta_site().$d)) return 'O PHP não consegue escrever na pasta do site'.($d ? " ($d)" : '').'. Acerte o dono dos ficheiros para o utilizador do site.';
    return null;
}
/** Só ficheiros da aplicação; nunca o config.php nem caminhos fora do site. */
function caminho_aceite(string $n): bool {
    return (bool)preg_match('~^(?:(?:index|instalar|cron)\.php|README\.md|LICENSE|ficheiros\.txt|inc/[a-z0-9_]+\.php|assets/[a-z0-9_-]+\.(?:css|js|svg|png)|data/[A-Za-z0-9_.-]+)$~', $n) && !str_contains($n, '..');
}

function instalar_versao(string $quem): string {
    if ($m = impedimento_atualizar()) throw new RuntimeException($m);
    if (!versao_nova()) throw new RuntimeException('Não há versão nova.');
    $tr = fopen(BASE_DADOS.'.atualizar', 'c');
    if (!flock($tr, LOCK_EX | LOCK_NB)) throw new RuntimeException('Já há uma atualização em curso.');
    $v = def('versao_num'); $site = pasta_site(); $copias = dirname(BASE_DADOS).'/copias'; $tmp = tempnam(dirname(BASE_DADOS), 'nova_');
    try {
        $corpo = obter(def('versao_url'), 100_000_000, 300);
        if (!hash_equals(def('versao_sha256'), hash('sha256', $corpo))) throw new RuntimeException('O ficheiro recebido não corresponde ao SHA-256 publicado. Nada foi alterado.');
        file_put_contents($tmp, $corpo); unset($corpo);
        $z = new ZipArchive();
        if ($z->open($tmp) !== true) throw new RuntimeException('O pacote recebido está danificado.');
        $nov = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = $z->getNameIndex($i);
            if (str_ends_with($n, '/')) continue;
            if (!caminho_aceite($n)) throw new RuntimeException("O pacote contém um ficheiro inesperado: $n. Nada foi alterado.");
            $nov[$n] = $i;
        }
        if (!isset($nov['index.php'], $nov['inc/boot.php'], $nov['ficheiros.txt']) || !str_contains($z->getFromName('inc/boot.php'), "const VERSAO = '$v';")) throw new RuntimeException('O pacote não corresponde à versão anunciada. Nada foi alterado.');

        // cópias de segurança
        if (!is_dir($copias) && !mkdir($copias, 0700)) throw new RuntimeException('Não foi possível criar a pasta de cópias.');
        $marca = gmdate('Ymd_His').'_'.VERSAO; $atuais = [];
        foreach (['*.php', 'README.md', 'LEIA-ME.md', 'LICENSE', 'ficheiros.txt', 'inc/*.php', 'assets/*', 'data/*'] as $g) foreach (glob("$site/$g") as $f) $atuais[] = substr($f, strlen($site) + 1);
        $b = new ZipArchive();
        if ($b->open("$copias/$marca.zip", ZipArchive::CREATE) !== true) throw new RuntimeException('Não foi possível criar a cópia dos ficheiros.');
        foreach ($atuais as $n) $b->addFile("$site/$n", $n);
        if (!$b->close()) throw new RuntimeException('Não foi possível gravar a cópia dos ficheiros.');
        chmod("$copias/$marca.zip", 0600);
        $um = umask(0077); q('VACUUM INTO ?', ["$copias/$marca.sqlite"]); umask($um);

        // primeiro escreve tudo ao lado, e só com tudo escrito troca os nomes
        $prontos = []; $trocados = [];
        try {
            foreach ($nov as $n => $i) {
                $c = $z->getFromIndex($i); $d = "$site/$n.novo";
                if (is_file("$site/$n") && hash_file('sha256', "$site/$n") === hash('sha256', $c)) continue;
                if (file_put_contents($d, $c) !== strlen($c)) { @unlink($d); throw new RuntimeException("Não foi possível escrever $n (disco cheio?)."); }
                chmod($d, is_file("$site/$n") ? fileperms("$site/$n") & 0777 : 0644); $prontos[] = $n;
            }
            foreach ($prontos as $n) { if (!rename("$site/$n.novo", "$site/$n")) throw new RuntimeException("Não foi possível substituir $n."); $trocados[] = $n; }
        } catch (Throwable $x) {
            foreach ($prontos as $n) @unlink("$site/$n.novo");
            $o = new ZipArchive(); $o->open("$copias/$marca.zip");
            foreach ($trocados as $n) ($c = $o->getFromName($n)) === false ? @unlink("$site/$n") : file_put_contents("$site/$n", $c);
            throw new RuntimeException($x->getMessage().' Foi reposta a versão anterior.');
        }
        // ficheiros da versão anterior que deixaram de existir
        foreach (is_file("$site/ficheiros.txt") ? array_diff($atuais, array_keys($nov)) : [] as $n) if (caminho_aceite($n)) @unlink("$site/$n");
        if (function_exists('opcache_reset')) @opcache_reset();
        registar('Plataforma atualizada', VERSAO.' para '.$v.', SHA-256 '.def('versao_sha256'), null, $quem);
        foreach (['zip', 'sqlite'] as $e) { $l = glob("$copias/*.$e"); sort($l); foreach (array_slice($l, 0, -3) as $f) unlink($f); }
        return $v;
    } finally { @unlink($tmp); fclose($tr); }
}
