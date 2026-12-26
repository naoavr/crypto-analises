<?php
defined('IDDCHAIN') or exit;

/** Escreve um ZIP diretamente no disco, um ficheiro de cada vez. As provas já estão comprimidas em gzip, que usa o mesmo formato por dentro: passam tal como estão. */
class Zip {
    private $f; private string $indice = ''; private int $n = 0, $pos = 0;
    public function __construct(string $ficheiro) { $this->f = fopen($ficheiro, 'wb') ?: throw new RuntimeException('Não foi possível criar o ZIP.'); }
    private function escrever(string $x): void {
        if (fwrite($this->f, $x) !== strlen($x)) throw new RuntimeException('Não foi possível gravar o ZIP (disco cheio?).');
        $this->pos += strlen($x);
    }
    private function juntar(string $nome, string $dados, int $crc, int $tam): void {
        if ($this->n >= 65000 || $this->pos + strlen($dados) + strlen($this->indice) > 4_000_000_000) throw new RuntimeException('O pacote passa o máximo de 65 000 ficheiros ou 4 GB. Retire endereços do processo e exporte em partes.');
        [$a, $m, $d, $h, $i, $s] = array_map('intval', explode(' ', gmdate('Y n j G i s')));
        $cab = pack('vvvvvVVVvv', 20, 0x800, 8, $h << 11 | $i << 5 | $s >> 1, ($a - 1980) << 9 | $m << 5 | $d, $crc, strlen($dados), $tam, strlen($nome), 0);
        $this->indice .= "PK\x01\x02".pack('v', 20).$cab.pack('vvvVV', 0, 0, 0, 0, $this->pos).$nome; $this->n++;
        $this->escrever("PK\x03\x04".$cab.$nome); $this->escrever($dados);
    }
    public function texto(string $nome, string $x): void { $this->juntar($nome, gzdeflate($x, 6), crc32($x), strlen($x)); }
    /** $gz: saída de gzencode(), com 10 bytes de cabeçalho e, no fim, o CRC e o tamanho. */
    public function comprimido(string $nome, string $gz, int $tam): void {
        if (substr($gz, 0, 4) !== "\x1f\x8b\x08\x00") throw new RuntimeException('Resposta original guardada num formato inesperado.');
        $this->juntar($nome, substr($gz, 10, -8), unpack('V', substr($gz, -8, 4))[1], $tam);
    }
    public function fechar(): void { $ini = $this->pos; $this->escrever($this->indice); $this->escrever("PK\x05\x06".pack('vvvvVVv', 0, 0, $this->n, $this->n, strlen($this->indice), $ini, 0)); if (!fclose($this->f)) throw new RuntimeException('Não foi possível gravar o ZIP.'); }
}
