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
    CREATE TABLE IF NOT EXISTS utilizadores (id INTEGER PRIMARY KEY, nome TEXT NOT NULL UNIQUE COLLATE NOCASE, hash TEXT NOT NULL, criado TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS entradas_falhadas (ip TEXT NOT NULL, quando TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS i_falhas ON entradas_falhadas(ip,quando);
    CREATE TABLE IF NOT EXISTS definicoes (k TEXT PRIMARY KEY, v TEXT NOT NULL) WITHOUT ROWID;
    CREATE TABLE IF NOT EXISTS enderecos (id INTEGER PRIMARY KEY AUTOINCREMENT, fam TEXT NOT NULL CHECK(fam IN ('btc','evm')), rede INTEGER NOT NULL, addr TEXT NOT NULL,
        nota TEXT, estado TEXT NOT NULL DEFAULT 'pendente' CHECK(estado IN ('pendente','a_recolher','pronto','erro')), aviso TEXT,
        tentar_em TEXT NOT NULL, passo TEXT, limite INTEGER NOT NULL, saldo TEXT, tx_total INTEGER, tx_lidas INTEGER NOT NULL DEFAULT 0,
        primeira TEXT, ultima TEXT, completo INTEGER NOT NULL DEFAULT 0, atualizado TEXT, criado TEXT NOT NULL, UNIQUE(rede,addr));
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
    CREATE INDEX IF NOT EXISTS i_etq_proprias ON etiquetas(id) WHERE propria=1;
    CREATE TABLE IF NOT EXISTS sancoes (addr TEXT PRIMARY KEY, ativos TEXT NOT NULL) WITHOUT ROWID;
    CREATE TABLE IF NOT EXISTS precos (preco_id TEXT NOT NULL, dia TEXT NOT NULL, usd REAL NOT NULL, PRIMARY KEY(preco_id,dia)) WITHOUT ROWID;

    CREATE TABLE IF NOT EXISTS casos (id INTEGER PRIMARY KEY AUTOINCREMENT, ref TEXT NOT NULL, titulo TEXT NOT NULL, descricao TEXT NOT NULL DEFAULT '',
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

    CREATE TABLE IF NOT EXISTS vigias (id INTEGER PRIMARY KEY AUTOINCREMENT, end_id INTEGER NOT NULL UNIQUE REFERENCES enderecos(id) ON DELETE CASCADE, nome TEXT NOT NULL DEFAULT '', ativa INTEGER NOT NULL DEFAULT 1,
        sentido TEXT NOT NULL DEFAULT 'ambos', min_usd REAL NOT NULL DEFAULT 0, intervalo INTEGER NOT NULL, marca TEXT NOT NULL DEFAULT '', desde TEXT NOT NULL, ultima TEXT, proxima TEXT NOT NULL,
        falhas INTEGER NOT NULL DEFAULT 0, aviso TEXT, quem TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS alertas (id INTEGER PRIMARY KEY AUTOINCREMENT, vigia_id INTEGER NOT NULL REFERENCES vigias(id) ON DELETE CASCADE, uid TEXT NOT NULL, txid TEXT NOT NULL, quando TEXT NOT NULL, dir TEXT NOT NULL,
        ativo TEXT NOT NULL, qtd TEXT NOT NULL, usd REAL, outros TEXT NOT NULL DEFAULT '', ident TEXT NOT NULL DEFAULT '', grave INTEGER NOT NULL DEFAULT 0, estado TEXT NOT NULL, lido INTEGER NOT NULL DEFAULT 0,
        email INTEGER NOT NULL DEFAULT 0, tg INTEGER NOT NULL DEFAULT 0, criado TEXT NOT NULL, UNIQUE(vigia_id,uid));
    CREATE TABLE IF NOT EXISTS caso_tx (id INTEGER PRIMARY KEY AUTOINCREMENT, caso_id INTEGER NOT NULL REFERENCES casos(id) ON DELETE CASCADE, rede INTEGER NOT NULL, txid TEXT NOT NULL, quando TEXT NOT NULL, dir TEXT NOT NULL,
        addr TEXT NOT NULL, outro TEXT NOT NULL, n INTEGER NOT NULL, ativo TEXT NOT NULL, qtd TEXT NOT NULL, usd REAL, conf INTEGER NOT NULL DEFAULT 1, motivo TEXT NOT NULL, nota TEXT NOT NULL DEFAULT '', quem TEXT NOT NULL, criado TEXT NOT NULL, UNIQUE(caso_id,rede,txid));
    CREATE INDEX IF NOT EXISTS i_caso_tx ON caso_tx(txid);
    CREATE INDEX IF NOT EXISTS i_alertas_lido ON alertas(lido,id);
    ");
}
/** Depois de copiar uma versão nova por cima, cria o que faltar sem tocar nos dados. */
function atualizar_esquema(): void {
    if (def('esquema') === '6') return;
    esquema(bd());
    foreach (['etiquetas' => ['grupo TEXT', 'data TEXT'], 'sancoes' => ["nome TEXT NOT NULL DEFAULT ''"]] as $t => $cs) {
        $ha = array_column(linhas("PRAGMA table_info($t)"), 'name');
        foreach ($cs as $c) if (!in_array(strtok($c, ' '), $ha, true)) bd()->exec("ALTER TABLE $t ADD COLUMN $c");
    }
    bd()->exec('CREATE INDEX IF NOT EXISTS i_etq_grupo ON etiquetas(cat,grupo) WHERE grupo IS NOT NULL');
    ofac_inicial();
    // até à 0.3.1 faltavam preços antigos: volta a calcular os valores em USD das análises afetadas
    q("UPDATE enderecos SET estado='pendente', passo='{\"fase\":\"precos\",\"completo\":'||completo||'}', tentar_em=? WHERE estado='pronto' AND EXISTS (SELECT 1 FROM movimentos m WHERE m.end_id=enderecos.id AND m.usd IS NULL AND m.preco_id IS NOT NULL AND m.pos=1)", [agora()]);
    def_gravar('esquema', '6');
}
