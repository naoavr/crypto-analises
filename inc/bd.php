<?php
defined('IDDCHAIN') or exit;

function ligar(string $ficheiro): PDO {
    $o = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 15];
    $novo = class_exists('Pdo\Sqlite'); // PHP 8.4+
    $p = $novo ? new Pdo\Sqlite("sqlite:$ficheiro", null, null, $o) : new PDO("sqlite:$ficheiro", null, null, $o);
    $p->exec('PRAGMA journal_mode=WAL');
    $p->exec('PRAGMA synchronous=NORMAL');
    $p->exec('PRAGMA foreign_keys=ON');
    $novo ? $p->createAggregate('somadec', 'somadec_passo', 'somadec_fim', 1) : $p->sqliteCreateAggregate('somadec', 'somadec_passo', 'somadec_fim', 1);
    return $p;
}
/* O SQLite não tem decimais exatos: as quantidades ficam em texto (18 casas) e somadec() soma-as sem arredondar, em blocos de 12 algarismos. */
function somadec_passo(mixed $c, int $n, mixed $v): array {
    $c ??= [];
    if ($v === null) return $c;
    [$i, $d] = array_pad(explode('.', (string)$v, 2), 2, '');
    $s = $i.str_pad($d, 18, '0');
    for ($k = 0, $f = strlen($s); $f > 0; $k++, $f -= 12) $c[$k] = ($c[$k] ?? 0) + (int)substr($s, max(0, $f - 12), min(12, $f));
    return $c;
}
function somadec_fim(mixed $c, int $n): ?string {
    if (!$c) return null;
    $s = ''; $vai = 0;
    for ($k = 0; $k < count($c) || $vai; $k++) { $t = ($c[$k] ?? 0) + $vai; $s = str_pad((string)($t % 1_000_000_000_000), 12, '0', STR_PAD_LEFT).$s; $vai = intdiv($t, 1_000_000_000_000); }
    $s = str_pad($s, 19, '0', STR_PAD_LEFT);
    return (ltrim(substr($s, 0, -18), '0') ?: '0').'.'.substr($s, -18);
}

function bd(): PDO {
    static $p = null;
    return $p ??= ligar(BASE_DADOS);
}
function q(string $sql, array $a = []): PDOStatement {
    $s = bd()->prepare($sql);
    $s->execute($a);
    return $s;
}
function linhas(string $sql, array $a = []): array { return q($sql, $a)->fetchAll(); }
function linha(string $sql, array $a = []): ?array { $s = q($sql, $a); $r = $s->fetch() ?: null; $s->closeCursor(); return $r; }
function valor(string $sql, array $a = []): mixed { $s = q($sql, $a); $v = $s->fetchColumn(); $s->closeCursor(); return $v === false ? null : $v; }
/** Agrupa escritas numa só transação (muito mais rápido em SQLite). */
function transacao(callable $f): mixed {
    bd()->exec('BEGIN IMMEDIATE');
    try { $r = $f(); bd()->exec('COMMIT'); return $r; } catch (Throwable $x) { bd()->exec('ROLLBACK'); throw $x; }
}

function def(string $k, string $omissao = ''): string {
    static $c = null;
    if ($c === null || $k === '') { $c = q('SELECT k,v FROM definicoes')->fetchAll(PDO::FETCH_KEY_PAIR); }
    return $k === '' ? '' : ($c[$k] ?? $omissao);
}
function def_gravar(string $k, string $v): void {
    q('REPLACE INTO definicoes (k,v) VALUES (?,?)', [$k, $v]);
    def('');
}

function esquema(PDO $p): void {
    $p->exec("
    CREATE TABLE IF NOT EXISTS utilizadores (id INTEGER PRIMARY KEY, nome TEXT NOT NULL UNIQUE COLLATE NOCASE, hash TEXT NOT NULL, criado TEXT NOT NULL,
        papel TEXT NOT NULL DEFAULT 'analista', ativo INTEGER NOT NULL DEFAULT 1, email TEXT NOT NULL DEFAULT '', tg_chat TEXT NOT NULL DEFAULT '', discreto INTEGER NOT NULL DEFAULT 0,
        erro_email TEXT NOT NULL DEFAULT '', erro_tg TEXT NOT NULL DEFAULT '', tentar INTEGER NOT NULL DEFAULT 0, sessao INTEGER NOT NULL DEFAULT 0, trocar INTEGER NOT NULL DEFAULT 0, ultima TEXT);
    CREATE TABLE IF NOT EXISTS entradas_falhadas (ip TEXT NOT NULL, quando TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS i_falhas ON entradas_falhadas(ip,quando);
    CREATE TABLE IF NOT EXISTS definicoes (k TEXT PRIMARY KEY, v TEXT NOT NULL) WITHOUT ROWID;
    CREATE TABLE IF NOT EXISTS enderecos (id INTEGER PRIMARY KEY AUTOINCREMENT, fam TEXT NOT NULL CHECK(fam IN ('btc','evm','tron')), rede INTEGER NOT NULL, addr TEXT NOT NULL,
        nota TEXT, estado TEXT NOT NULL DEFAULT 'pendente' CHECK(estado IN ('pendente','a_recolher','pronto','erro')), aviso TEXT,
        tentar_em TEXT NOT NULL, passo TEXT, limite INTEGER NOT NULL, saldo TEXT, tx_total INTEGER, tx_lidas INTEGER NOT NULL DEFAULT 0,
        primeira TEXT, ultima TEXT, completo INTEGER NOT NULL DEFAULT 0, atualizado TEXT, criado TEXT NOT NULL, usdt TEXT, congelado INTEGER, UNIQUE(rede,addr));
    -- usdt e congelado: só na Tron, lidos do contrato da Tether
    CREATE INDEX IF NOT EXISTS i_fila ON enderecos(estado,tentar_em);
    CREATE TABLE IF NOT EXISTS movimentos (id INTEGER PRIMARY KEY, end_id INTEGER NOT NULL REFERENCES enderecos(id) ON DELETE CASCADE, uid TEXT NOT NULL,
        txid TEXT NOT NULL, bloco INTEGER, quando TEXT NOT NULL, dir TEXT NOT NULL CHECK(dir IN ('in','out','self')), outro TEXT NOT NULL DEFAULT '',
        tipo TEXT NOT NULL CHECK(tipo IN ('utxo','nativo','interno','token')), ativo TEXT NOT NULL, contrato TEXT NOT NULL DEFAULT '',
        qtd TEXT NOT NULL, pos INTEGER NOT NULL, preco_id TEXT, usd REAL, falhou INTEGER NOT NULL DEFAULT 0, coinjoin INTEGER NOT NULL DEFAULT 0,
        troco INTEGER NOT NULL DEFAULT 0, UNIQUE(end_id,uid));
    CREATE INDEX IF NOT EXISTS i_mov_outro ON movimentos(end_id,outro);
    CREATE INDEX IF NOT EXISTS i_mov_quando ON movimentos(end_id,quando);
    CREATE INDEX IF NOT EXISTS i_mov_tx ON movimentos(end_id,txid);
    CREATE TABLE IF NOT EXISTS cogastos (end_id INTEGER NOT NULL REFERENCES enderecos(id) ON DELETE CASCADE, addr TEXT NOT NULL, txid TEXT NOT NULL,
        PRIMARY KEY(end_id,addr,txid)) WITHOUT ROWID;
    CREATE TABLE IF NOT EXISTS tokens (end_id INTEGER NOT NULL REFERENCES enderecos(id) ON DELETE CASCADE, contrato TEXT NOT NULL, simbolo TEXT NOT NULL,
        nome TEXT NOT NULL, qtd TEXT NOT NULL, PRIMARY KEY(end_id,contrato)) WITHOUT ROWID;
    CREATE TABLE IF NOT EXISTS etiquetas (id INTEGER PRIMARY KEY, fam TEXT NOT NULL, addr TEXT NOT NULL, propria INTEGER NOT NULL, nome TEXT NOT NULL,
        cat TEXT NOT NULL, fonte TEXT NOT NULL DEFAULT '', confianca TEXT NOT NULL DEFAULT '', nota TEXT, criado TEXT NOT NULL, UNIQUE(addr,fam,propria));
    -- propria: 0 nas públicas; nas próprias, o id do utilizador a quem pertencem
    CREATE INDEX IF NOT EXISTS i_etq_minhas ON etiquetas(propria,id) WHERE propria>0;
    CREATE TABLE IF NOT EXISTS meus_enderecos (user_id INTEGER NOT NULL, end_id INTEGER NOT NULL REFERENCES enderecos(id) ON DELETE CASCADE, nota TEXT NOT NULL DEFAULT '', criado TEXT NOT NULL, PRIMARY KEY(user_id,end_id)) WITHOUT ROWID;
    CREATE INDEX IF NOT EXISTS i_me_end ON meus_enderecos(end_id);
    CREATE TABLE IF NOT EXISTS sancoes (addr TEXT PRIMARY KEY, ativos TEXT NOT NULL) WITHOUT ROWID;
    CREATE TABLE IF NOT EXISTS precos (preco_id TEXT NOT NULL, dia TEXT NOT NULL, usd REAL NOT NULL, PRIMARY KEY(preco_id,dia)) WITHOUT ROWID;

    CREATE TABLE IF NOT EXISTS versoes (id INTEGER PRIMARY KEY AUTOINCREMENT, caso_id INTEGER NOT NULL REFERENCES casos(id) ON DELETE CASCADE, campo TEXT NOT NULL, texto TEXT NOT NULL, quem TEXT NOT NULL, ate TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS i_versoes ON versoes(caso_id,campo);
    CREATE TABLE IF NOT EXISTS casos (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL DEFAULT 0, ref TEXT NOT NULL, titulo TEXT NOT NULL, descricao TEXT NOT NULL DEFAULT '',
        conclusoes TEXT NOT NULL DEFAULT '', estado TEXT NOT NULL DEFAULT 'aberto' CHECK(estado IN ('aberto','fechado')), quem TEXT NOT NULL, criado TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS caso_enderecos (caso_id INTEGER NOT NULL REFERENCES casos(id) ON DELETE CASCADE, end_id INTEGER NOT NULL REFERENCES enderecos(id),
        papel TEXT NOT NULL DEFAULT 'por_classificar', nota TEXT NOT NULL DEFAULT '', origem TEXT NOT NULL DEFAULT 'manual', criado TEXT NOT NULL, PRIMARY KEY(caso_id,end_id)) WITHOUT ROWID;
    CREATE INDEX IF NOT EXISTS i_ce_end ON caso_enderecos(end_id);
    CREATE TABLE IF NOT EXISTS grafo_nos (caso_id INTEGER NOT NULL REFERENCES casos(id) ON DELETE CASCADE, chave TEXT NOT NULL, x REAL, y REAL,
        oculto INTEGER NOT NULL DEFAULT 0, PRIMARY KEY(caso_id,chave)) WITHOUT ROWID;
    CREATE TABLE IF NOT EXISTS rastreios (id INTEGER PRIMARY KEY AUTOINCREMENT, caso_id INTEGER NOT NULL REFERENCES casos(id) ON DELETE CASCADE, end_id INTEGER NOT NULL,
        sentido TEXT NOT NULL CHECK(sentido IN ('out','in')), saltos INTEGER NOT NULL, ramos INTEGER NOT NULL, min_usd REAL NOT NULL,
        estado TEXT NOT NULL DEFAULT 'ativo', quem TEXT NOT NULL, criado TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS rastreio_nos (rastreio_id INTEGER NOT NULL REFERENCES rastreios(id) ON DELETE CASCADE, addr TEXT NOT NULL, end_id INTEGER, salto INTEGER NOT NULL,
        pai TEXT, desde TEXT, usd REAL, motivo TEXT NOT NULL DEFAULT '', detalhe TEXT NOT NULL DEFAULT '', PRIMARY KEY(rastreio_id,addr)) WITHOUT ROWID;
    CREATE TABLE IF NOT EXISTS provas (id INTEGER PRIMARY KEY AUTOINCREMENT, end_id INTEGER NOT NULL REFERENCES enderecos(id) ON DELETE CASCADE, quando TEXT NOT NULL,
        url TEXT NOT NULL, bytes INTEGER NOT NULL, sha256 TEXT NOT NULL, corpo BLOB NOT NULL);
    CREATE INDEX IF NOT EXISTS i_provas ON provas(end_id,id);
    CREATE TABLE IF NOT EXISTS registo (id INTEGER PRIMARY KEY AUTOINCREMENT, quando TEXT NOT NULL, quem TEXT NOT NULL, ip TEXT NOT NULL, caso_id INTEGER,
        acao TEXT NOT NULL, detalhe TEXT NOT NULL, hash TEXT NOT NULL);

    CREATE TABLE IF NOT EXISTS vigias (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, end_id INTEGER NOT NULL REFERENCES enderecos(id) ON DELETE CASCADE, nome TEXT NOT NULL DEFAULT '', ativa INTEGER NOT NULL DEFAULT 1,
        sentido TEXT NOT NULL DEFAULT 'ambos', min_usd REAL NOT NULL DEFAULT 0, intervalo INTEGER NOT NULL, marca TEXT NOT NULL DEFAULT '', desde TEXT NOT NULL, ultima TEXT, proxima TEXT NOT NULL,
        falhas INTEGER NOT NULL DEFAULT 0, aviso TEXT, quem TEXT NOT NULL, UNIQUE(user_id,end_id));
    CREATE TABLE IF NOT EXISTS alertas (id INTEGER PRIMARY KEY AUTOINCREMENT, vigia_id INTEGER NOT NULL REFERENCES vigias(id) ON DELETE CASCADE, uid TEXT NOT NULL, txid TEXT NOT NULL, quando TEXT NOT NULL, dir TEXT NOT NULL,
        ativo TEXT NOT NULL, qtd TEXT NOT NULL, usd REAL, outros TEXT NOT NULL DEFAULT '', ident TEXT NOT NULL DEFAULT '', grave INTEGER NOT NULL DEFAULT 0, estado TEXT NOT NULL, lido INTEGER NOT NULL DEFAULT 0,
        email INTEGER NOT NULL DEFAULT 0, tg INTEGER NOT NULL DEFAULT 0, criado TEXT NOT NULL, UNIQUE(vigia_id,uid));
    CREATE TABLE IF NOT EXISTS caso_tx (id INTEGER PRIMARY KEY AUTOINCREMENT, caso_id INTEGER NOT NULL REFERENCES casos(id) ON DELETE CASCADE, rede INTEGER NOT NULL, txid TEXT NOT NULL, quando TEXT NOT NULL, dir TEXT NOT NULL,
        addr TEXT NOT NULL, outro TEXT NOT NULL, n INTEGER NOT NULL, ativo TEXT NOT NULL, qtd TEXT NOT NULL, usd REAL, conf INTEGER NOT NULL DEFAULT 1, motivo TEXT NOT NULL, nota TEXT NOT NULL DEFAULT '', quem TEXT NOT NULL, criado TEXT NOT NULL, UNIQUE(caso_id,rede,txid));
    CREATE INDEX IF NOT EXISTS i_caso_tx ON caso_tx(txid);
    CREATE TABLE IF NOT EXISTS intervenientes (id INTEGER PRIMARY KEY AUTOINCREMENT, caso_id INTEGER NOT NULL REFERENCES casos(id) ON DELETE CASCADE, qualidade TEXT NOT NULL, tipo TEXT NOT NULL, nome TEXT NOT NULL, alcunha TEXT NOT NULL DEFAULT '',
        nif TEXT NOT NULL DEFAULT '', doc_tipo TEXT NOT NULL DEFAULT '', doc_num TEXT NOT NULL DEFAULT '', nascimento TEXT NOT NULL DEFAULT '', nacionalidade TEXT NOT NULL DEFAULT '', naturalidade TEXT NOT NULL DEFAULT '', filiacao TEXT NOT NULL DEFAULT '',
        morada TEXT NOT NULL DEFAULT '', telefone TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', nota TEXT NOT NULL DEFAULT '', criado TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS i_inter_caso ON intervenientes(caso_id);
    CREATE TABLE IF NOT EXISTS inter_carteiras (id INTEGER PRIMARY KEY AUTOINCREMENT, inter_id INTEGER NOT NULL REFERENCES intervenientes(id) ON DELETE CASCADE, addr TEXT NOT NULL, rede INTEGER, end_id INTEGER REFERENCES enderecos(id) ON DELETE SET NULL, rotulo TEXT NOT NULL DEFAULT '', criado TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS i_ic_inter ON inter_carteiras(inter_id);
    CREATE INDEX IF NOT EXISTS i_ic_end ON inter_carteiras(end_id);
    CREATE INDEX IF NOT EXISTS i_alertas_lido ON alertas(lido,id);
    ");
}
/** Depois de copiar uma versão nova por cima, cria o que faltar sem tocar nos dados. */
function atualizar_esquema(): void {
    if (def('esquema') === '10') return;
    $tr = fopen(BASE_DADOS.'.esquema', 'c'); flock($tr, LOCK_EX); def(''); // dois pedidos ao mesmo tempo: o segundo espera e já encontra tudo feito
    try { if (def('esquema') !== '10') migrar((int)def('esquema', '0')); } finally { fclose($tr); }
}
function colunas(string $t): array { return array_column(linhas("PRAGMA table_info($t)"), 'name'); }
function migrar(int $de): void {
    if (in_array('id', colunas('vigias'), true) && !in_array('user_id', colunas('vigias'), true)) { // a vigilância passa a ser de cada pessoa
        $eu = (int)valor('SELECT MIN(id) FROM utilizadores');
        bd()->exec('PRAGMA foreign_keys=OFF');
        try { transacao(function () use ($eu) {
            bd()->exec("CREATE TABLE vigias_n (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, end_id INTEGER NOT NULL REFERENCES enderecos(id) ON DELETE CASCADE, nome TEXT NOT NULL DEFAULT '', ativa INTEGER NOT NULL DEFAULT 1,
                sentido TEXT NOT NULL DEFAULT 'ambos', min_usd REAL NOT NULL DEFAULT 0, intervalo INTEGER NOT NULL, marca TEXT NOT NULL DEFAULT '', desde TEXT NOT NULL, ultima TEXT, proxima TEXT NOT NULL,
                falhas INTEGER NOT NULL DEFAULT 0, aviso TEXT, quem TEXT NOT NULL, UNIQUE(user_id,end_id))");
            bd()->exec("INSERT INTO vigias_n SELECT id,$eu,end_id,nome,ativa,sentido,min_usd,intervalo,marca,desde,ultima,proxima,falhas,aviso,quem FROM vigias");
            bd()->exec('DROP TABLE vigias'); bd()->exec('ALTER TABLE vigias_n RENAME TO vigias');
        }); } finally { bd()->exec('PRAGMA foreign_keys=ON'); }
    }
    $sql = (string)valor("SELECT sql FROM sqlite_master WHERE type='table' AND name='enderecos'");
    if ($sql !== '' && !str_contains($sql, "'tron'")) { // a lista de famílias está fixa na tabela: refaz-se com a Tron, mantendo os números
        bd()->exec('PRAGMA foreign_keys=OFF');
        try { transacao(function () {
            $c = 'id,fam,rede,addr,nota,estado,aviso,tentar_em,passo,limite,saldo,tx_total,tx_lidas,primeira,ultima,completo,atualizado,criado'; $seq = (int)valor("SELECT seq FROM sqlite_sequence WHERE name='enderecos'");
            bd()->exec("CREATE TABLE enderecos_n (id INTEGER PRIMARY KEY AUTOINCREMENT, fam TEXT NOT NULL CHECK(fam IN ('btc','evm','tron')), rede INTEGER NOT NULL, addr TEXT NOT NULL,
                nota TEXT, estado TEXT NOT NULL DEFAULT 'pendente' CHECK(estado IN ('pendente','a_recolher','pronto','erro')), aviso TEXT,
                tentar_em TEXT NOT NULL, passo TEXT, limite INTEGER NOT NULL, saldo TEXT, tx_total INTEGER, tx_lidas INTEGER NOT NULL DEFAULT 0,
                primeira TEXT, ultima TEXT, completo INTEGER NOT NULL DEFAULT 0, atualizado TEXT, criado TEXT NOT NULL, usdt TEXT, congelado INTEGER, UNIQUE(rede,addr))");
            bd()->exec("INSERT INTO enderecos_n ($c) SELECT $c FROM enderecos");
            bd()->exec('DROP TABLE enderecos'); bd()->exec('ALTER TABLE enderecos_n RENAME TO enderecos');
            q("UPDATE sqlite_sequence SET seq=MAX(seq,?) WHERE name='enderecos'", [$seq]);
            if (linhas('PRAGMA foreign_key_check')) throw new RuntimeException('A migração deixaria ligações partidas; nada foi alterado.');
        }); } finally { bd()->exec('PRAGMA foreign_keys=ON'); }
    }
    esquema(bd());
    foreach (['etiquetas' => ['grupo TEXT', 'data TEXT'], 'sancoes' => ["nome TEXT NOT NULL DEFAULT ''"], 'casos' => ['user_id INTEGER NOT NULL DEFAULT 0'],
        'utilizadores' => ["papel TEXT NOT NULL DEFAULT 'analista'", 'ativo INTEGER NOT NULL DEFAULT 1', "email TEXT NOT NULL DEFAULT ''", "tg_chat TEXT NOT NULL DEFAULT ''", 'discreto INTEGER NOT NULL DEFAULT 0', "erro_email TEXT NOT NULL DEFAULT ''",
            "erro_tg TEXT NOT NULL DEFAULT ''", 'tentar INTEGER NOT NULL DEFAULT 0', 'sessao INTEGER NOT NULL DEFAULT 0', 'trocar INTEGER NOT NULL DEFAULT 0', 'ultima TEXT']] as $t => $cs) {
        $ha = colunas($t);
        foreach ($cs as $c) if (!in_array(strtok($c, ' '), $ha, true)) bd()->exec("ALTER TABLE $t ADD COLUMN $c");
    }
    bd()->exec('CREATE INDEX IF NOT EXISTS i_etq_grupo ON etiquetas(cat,grupo) WHERE grupo IS NOT NULL');
    bd()->exec('CREATE INDEX IF NOT EXISTS i_casos_user ON casos(user_id)');
    ofac_inicial();
    if ($de < 6) // até à 0.3.1 faltavam preços antigos: volta a calcular os valores em USD das análises afetadas
        q("UPDATE enderecos SET estado='pendente', passo='{\"fase\":\"precos\",\"completo\":'||completo||'}', tentar_em=? WHERE estado='pronto' AND EXISTS (SELECT 1 FROM movimentos m WHERE m.end_id=enderecos.id AND m.usd IS NULL AND m.preco_id IS NOT NULL AND m.pos=1)", [agora()]);
    if ($de < 7) transacao(function () { // até aqui só havia uma conta: tudo o que existe é dela, e fica administradora
        $eu = (int)valor('SELECT MIN(id) FROM utilizadores'); if (!$eu) return;
        q("UPDATE utilizadores SET papel='admin'");
        q('UPDATE casos SET user_id=COALESCE((SELECT u.id FROM utilizadores u WHERE u.nome=casos.quem),?) WHERE user_id=0', [$eu]);
        q("INSERT OR IGNORE INTO meus_enderecos (user_id,end_id,nota,criado) SELECT ?,id,COALESCE(nota,''),criado FROM enderecos", [$eu]);
        bd()->exec('DROP INDEX IF EXISTS i_etq_proprias');
        if ($eu !== 1) q('UPDATE etiquetas SET propria=? WHERE propria=1', [$eu]);
        q("UPDATE utilizadores SET email=?,tg_chat=?,discreto=? WHERE id=?", [trim((string)strtok(def('av_email'), ' ,;')), def('av_tg_chat'), (int)def('av_discreto', '0'), $eu]);
        if (def('av_url') !== '') q('REPLACE INTO definicoes (k,v) VALUES (?,?)', ['url_site', preg_replace('~/(?:index\.php)?(?:\?.*)?$~', '', def('av_url'))]);
        q("DELETE FROM definicoes WHERE k IN ('av_email','av_tg_chat','av_discreto','av_url','av_tentar','av_erro_email','av_erro_tg')");
    });
    importar_tron();
    if ($de < 9) foreach (linhas("SELECT id,addr FROM inter_carteiras WHERE rede IS NULL AND addr GLOB 'T*'") as $x) // guardadas quando a Tron ainda não se analisava
        if (preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $x['addr']) && base58_valido($x['addr'], [0x41])) q('UPDATE inter_carteiras SET rede=? WHERE id=?', [TRON, $x['id']]);
    if ($de < 10) { // rastreios antigos que concluíram com base numa leitura incompleta: deixam de dizer que os fundos podem continuar no endereço
        q("UPDATE rastreio_nos SET motivo='parcial' WHERE motivo='sem_saidas' AND end_id IN (SELECT id FROM enderecos WHERE completo=0)");
        q("UPDATE rastreio_nos SET detalhe=detalhe||'. Análise parcial: pode haver mais' WHERE motivo='seguido' AND end_id IN (SELECT id FROM enderecos WHERE completo=0)");
    }
    def_gravar('esquema', '10');
}
