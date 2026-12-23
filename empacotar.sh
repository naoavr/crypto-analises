#!/bin/sh
# Cria o pacote de instalação e atualização: dist/nao-crypto-analises-X.Y.Z.zip
set -e
cd "$(dirname "$0")"
v=$(sed -n "s/^const VERSAO = '\([0-9.]*\)';/\1/p" inc/boot.php)
[ -n "$v" ]
f=$(ls index.php instalar.php cron.php README.md inc/*.php assets/* data/*)
printf '%s\nficheiros.txt\n' "$f" > ficheiros.txt
mkdir -p dist; rm -f "dist/nao-crypto-analises-$v.zip"
printf '%s\nficheiros.txt\n' "$f" | zip -q -X "dist/nao-crypto-analises-$v.zip" -@
echo "$v"
