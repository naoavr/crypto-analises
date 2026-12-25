<?php
defined('IDDCHAIN') or exit;

/** Falha temporária: volta a tentar passados $espera segundos. */
class Temporario extends RuntimeException {
    public function __construct(string $m, public int $espera = 60) { parent::__construct($m); }
}

function obter(string $u, int $max = 40_000_000, int $tempo = 40, ?string $corpo = null, array $cab = []): string {
    static $c = null;
    $c ??= curl_init();
    $buf = '';
    curl_setopt_array($c, [
        CURLOPT_URL => $u, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $tempo,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'NAO-Crypto-Analises/'.VERSAO,
        CURLOPT_WRITEFUNCTION => function ($_, $p) use (&$buf, $max) { $buf .= $p; return strlen($buf) > $max ? 0 : strlen($p); },
    ]);
    if ($corpo === null) curl_setopt_array($c, [CURLOPT_HTTPGET => true, CURLOPT_HTTPHEADER => $cab]); // a ligação é reutilizada: repõe-se sempre
    else curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $corpo, CURLOPT_HTTPHEADER => ['Content-Type: application/json', ...$cab]]);
    $host = parse_url($u, PHP_URL_HOST);
    if (curl_exec($c) === false) throw new Temporario("Sem resposta de $host: ".curl_error($c), 60);
    $h = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if ($h === 429) throw new Temporario("$host: limite de pedidos atingido", 90);
    if ($h >= 500) throw new Temporario("$host respondeu com erro $h", 60);
    if ($h !== 200) throw new RuntimeException("$host respondeu com erro $h: ".mb_substr(trim(strip_tags($buf)), 0, 150));
    return $buf;
}
/** $end: endereço a que a resposta diz respeito; guarda-se o original, tal como recebido, com SHA-256. */
function obter_json(string $u, ?int $end = null, ?array $pedido = null, array $cab = []): array {
    $pedido = $pedido === null ? null : json_encode($pedido, JSON_UNESCAPED_SLASHES); $corpo = obter($u, 40_000_000, 40, $pedido, $cab);
    $j = json_decode($corpo, true, 512, JSON_BIGINT_AS_STRING);
    if (!is_array($j)) throw new Temporario(parse_url($u, PHP_URL_HOST).': resposta inesperada', 60);
    if ($end) {
        $s = bd()->prepare('INSERT INTO provas (end_id,quando,url,bytes,sha256,corpo) VALUES (?,?,?,?,?,?)');
        foreach ([$end, agora(), preg_replace('/([?&]apikey=)[^&]*/', '$1(omitida)', $u).($pedido === null ? '' : ' '.$pedido), strlen($corpo), hash('sha256', $corpo)] as $i => $v) $s->bindValue($i + 1, $v);
        $s->bindValue(6, gzencode($corpo, 6), PDO::PARAM_LOB);
        $s->execute();
    }
    return $j;
}
