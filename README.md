<picture><source media="(prefers-color-scheme: dark)" srcset="assets/logo-horizontal-escuro.svg"><img src="assets/logo-horizontal.svg" alt="nao crypto análises" height="72"></picture>

Análise de endereços Bitcoin, Tron (USDT) e de redes EVM. PHP 8.1+ (pdo_sqlite, curl, mbstring, zlib) com SQLite 3.32 ou superior.

## Instalar
1. Descarregar `nao-crypto-analises-X.Y.Z.zip` da [release mais recente](https://github.com/naoavr/crypto-analises/releases/latest), extrair para a raiz do site e abrir o domínio no browser. Faça-o de seguida: até instalar, qualquer visitante vê o instalador.
2. O instalador verifica o servidor e propõe uma pasta para a base de dados fora do site. Se o alojamento não o permitir, usa `dados/`, com permissões 0700 e nome de ficheiro aleatório.
3. Para redes EVM, criar uma chave gratuita em https://dev.blockscout.com e colá-la em Definições, Ligações. A Tron funciona sem chave; uma chave gratuita da https://www.trongrid.io permite mais pedidos.
4. Opcional, recomendado: cron de minuto a minuto, sempre com o utilizador do site (nunca root, para não ficarem ficheiros da base de dados com o dono errado): `php /caminho/do/site/cron.php`
   Sem cron, a recolha só avança com a página da análise aberta.

O servidor precisa de saída HTTPS para: blockstream.info, mempool.space, api.trongrid.io, api.blockscout.com (ou api.etherscan.io), coins.llama.fi, api.blockchain.info, raw.githubusercontent.com.

## Utilizadores
Em Utilizadores (só administradores), crie uma conta por pessoa. É gerada uma palavra-passe provisória, mostrada uma única vez, que a pessoa tem de mudar ao entrar. Cada pessoa só vê os seus processos, endereços, notas, etiquetas e vigilância. Os dados públicos da blockchain são partilhados internamente, para não serem recolhidos duas vezes.

O administrador gere contas e definições e consulta a auditoria, onde o conteúdo do trabalho dos outros aparece como reservado. Quem tiver acesso ao servidor consegue, ainda assim, ler a base de dados.

## Intervenientes
Ao criar um processo, ou no separador Intervenientes, registe quem participa no processo e as carteiras conhecidas, uma por linha, com descrição opcional. Os dados pessoais ficam só na base de dados deste servidor, sem cifra: proteja o acesso ao servidor e às cópias. Para as fontes externas seguem apenas os endereços.

## Vigiar carteiras
Em Vigilância, indique a carteira e de que quer ser avisado. **Precisa do cron de minuto a minuto**: sem ele, as verificações só acontecem com a plataforma aberta. O servidor de email e o bot do Telegram configuram-se em Definições; cada pessoa indica o seu email e chat em "A minha conta". O email exige saída para o servidor SMTP; o Telegram, para api.telegram.org.

A vigilância depende das fontes públicas: se estiverem em baixo, o aviso atrasa-se. Não a use como único meio num bloqueio urgente de fundos.

## Assinalar transações
Em qualquer lista de movimentos, na cronologia, numa ligação do grafo ou num alerta, use "Assinalar" para associar a transação a um processo, com motivo e nota. Também pode indicar a hash. O resultado fica no separador Assinaladas do processo, no relatório e no pacote de provas.

## Cópias de segurança
Não copie só o ficheiro `.sqlite` com a plataforma a funcionar: podem faltar os dados mais recentes, que estão no `-wal`. Use:
`sqlite3 /caminho/nao_crypto_xxx.sqlite ".backup /caminho/copia.sqlite"` (só lê a base de dados; cria o ficheiro da cópia)

A base de dados tem de estar num disco local, não numa partilha de rede (NFS/SMB).

## Como interpretar
- "Sancionado" vem só da lista OFAC atual. "Já constou como sancionado" é histórico. As listas da UE e da ONU não estão incluídas.
- As etiquetas públicas (GraphSense TagPacks) são de terceiros e podem estar desatualizadas. Confirmar na fonte antes de usar num relatório.
- "Mesma entidade" e "possível troco" são indícios, não prova.
- Só se verificam ligações diretas (um salto). Horas em UTC. Valores em USD ao preço diário.
- Transações Bitcoin por confirmar e NFT não são recolhidos.

## Tron
- São lidas as transferências de TRX e de tokens TRC-20, o saldo de USDT e a lista negra da Tether, estes dois diretamente do contrato. "USDT congelado" refere-se ao momento da última recolha.
- Só USDT, USDC, TUSD, USDDOLD e WTRX têm valor em USD e entram no grafo e no rastreio. Os restantes tokens aparecem como não verificados.
- Os tokens TRC-10 e os empréstimos de energia não são recolhidos.
- As etiquetas de exchanges na Tron são poucas, publicadas pelas próprias em 2022. Um endereço com muito movimento pode ser de uma exchange sem estar identificado.

## Investigar um processo
1. Em Processos, crie o processo e junte os endereços conhecidos, com o papel de cada um.
2. No Grafo, selecione um endereço e use "Seguir o dinheiro": para onde foi ou de onde veio, por saltos. Pára em exchanges, mixers, outros serviços identificados, endereços com muito movimento e ao fim de 60 endereços.
3. Veja Ligações comuns e Cronologia, classifique os endereços e escreva as conclusões em Relatório.
4. Em Provas, exporte o ZIP: respostas originais, CSV e manifesto SHA-256. Guarde o SHA-256 do manifesto fora do servidor.

A exportação de provas não precisa da extensão PHP zip nem de mais memória em processos grandes.

## Atualizar
Em Definições, Atualizações, "Procurar atualizações" e depois "Atualizar". A plataforma descarrega a release mais recente deste repositório, confirma o SHA-256, guarda uma cópia dos ficheiros e da base de dados em `copias/` (na pasta da base de dados) e só depois substitui. Pode também ligar a instalação automática, que corre no cron.

Requer a extensão PHP zip, que os ficheiros pertençam ao utilizador do site e saída HTTPS para api.github.com, github.com e *.githubusercontent.com.

Para repor uma versão: extraia o ZIP de `copias/` para a raiz do site e, se necessário, copie o `.sqlite` correspondente por cima da base de dados, com a plataforma parada.

## Publicar uma versão
1. Altere `VERSAO` em `inc/boot.php` e descreva as alterações em `ALTERACOES.md`.
2. Envie para `main`. O GitHub Actions cria a release e o pacote.

Quem conseguir escrever neste repositório consegue pôr código nos servidores que o seguem. Use autenticação de dois fatores na conta.
