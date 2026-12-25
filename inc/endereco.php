<?php
defined('IDDCHAIN') or exit;

/** Devolve [familia, endereço normalizado] ou lança InvalidArgumentException com a explicação. */
function ler_endereco(string $t): array {
    $t = trim($t);
    if (preg_match('/^(?:bitcoin|ethereum|tron):([^?@]+)/i', $t, $m)) $t = $m[1];
    if (count(preg_split('/\s+/', $t)) >= 11 || preg_match('/^[5KL][1-9A-HJ-NP-Za-km-z]{50,51}$/', $t) || preg_match('/^[xyz]prv/', $t))
        throw new InvalidArgumentException('Isto parece uma chave privada ou frase de recuperação. Não foi guardado nem enviado para lado nenhum. A plataforma só usa endereços públicos.');
    if (preg_match('/^(0x)?[0-9a-f]{64}$/i', $t)) throw new InvalidArgumentException('Isto não é um endereço: tem o formato de um identificador de transação (ou de uma chave privada). Introduza o endereço da carteira.');
    if (preg_match('/^[xyz]pub/', $t)) throw new InvalidArgumentException('As chaves xpub/ypub/zpub ainda não são suportadas. Introduza um endereço de cada vez.');
    if (preg_match('/^0x[0-9a-f]{40}$/i', $t)) return ['evm', strtolower($t)];
    if (preg_match('/^bc1/i', $t)) {
        if ($t !== strtolower($t) && $t !== strtoupper($t)) throw new InvalidArgumentException('Endereço Bitcoin inválido: mistura maiúsculas e minúsculas.');
        $t = strtolower($t);
        if (bech32_valido($t)) return ['btc', $t];
        throw new InvalidArgumentException('Endereço Bitcoin inválido: o código de verificação não bate certo. Confirme se não falta ou não está trocado algum carácter.');
    }
    if (preg_match('/^[13][1-9A-HJ-NP-Za-km-z]{24,34}$/', $t)) {
        if (base58_valido($t)) return ['btc', $t];
        throw new InvalidArgumentException('Endereço Bitcoin inválido: o código de verificação não bate certo. Confirme se não falta ou não está trocado algum carácter.');
    }
    if (preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $t)) {
        if (base58_valido($t, [0x41])) return ['tron', $t];
        throw new InvalidArgumentException('Endereço Tron inválido: o código de verificação não bate certo. Confirme se não falta ou não está trocado algum carácter.');
    }
    throw new InvalidArgumentException('Endereço não reconhecido. São aceites endereços Bitcoin (1…, 3…, bc1…), Tron (T…) e de redes EVM (0x…).');
}

/** Os 25 bytes de um endereço base58, ou null se não for possível lê-los. */
function base58_bytes(string $a): ?array {
    $alf = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    $b = array_fill(0, 25, 0);
    foreach (str_split($a) as $c) {
        $r = strpos($alf, $c);
        if ($r === false) return null;
        for ($i = 24; $i >= 0; $i--) { $r += 58 * $b[$i]; $b[$i] = $r & 255; $r >>= 8; }
        if ($r) return null;
    }
    return $b;
}
function base58_valido(string $a, array $versoes = [0, 5]): bool {
    if (!$b = base58_bytes($a)) return false;
    $bin = pack('C*', ...$b);
    return in_array($b[0], $versoes, true) && substr(hash('sha256', hash('sha256', substr($bin, 0, 21), true), true), 0, 4) === substr($bin, 21);
}

function bech32_valido(string $a): bool {
    $alf = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
    if (strlen($a) < 14 || strlen($a) > 90) return false;
    $d = [];
    foreach (str_split(substr($a, 3)) as $c) { $p = strpos($alf, $c); if ($p === false) return false; $d[] = $p; }
    $chk = 1;
    foreach (array_merge([3, 3, 0, 2, 3], $d) as $v) {
        $t = $chk >> 25; $chk = (($chk & 0x1ffffff) << 5) ^ $v;
        foreach ([0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3] as $i => $g) if (($t >> $i) & 1) $chk ^= $g;
    }
    return $chk === ($d[0] === 0 ? 1 : 0x2bc830a3);
}
