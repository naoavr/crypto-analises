# Alterações

## 0.10.1
- Rastreio: em endereços Bitcoin com até 2000 transações, lê agora todas antes de concluir. Podia indicar que os fundos continuavam numa carteira de onde já tinham saído. Quando a leitura é parcial, o resultado diz "Não conclusivo". Repita os rastreios feitos antes desta versão.
- Exportação de provas: deixa de falhar por falta de memória em processos grandes e não deixa ficheiros temporários no servidor.
- Transferir a área de trabalho: quando ambos têm nota ou etiqueta no mesmo endereço, são juntas em vez de se perder uma.
- Um processo fechado fica só para consulta, até ser reaberto. Continua a poder exportar as provas, imprimir o relatório ou apagar o processo.
- Registo de ações: passa a dizer o que mudou, inclui as entradas falhadas e deteta linhas apagadas no fim. As versões anteriores das conclusões e da descrição ficam guardadas no processo.
- Entrada: o tempo de resposta já não revela que utilizadores existem e o limite de tentativas vale para pedidos em simultâneo.
- Contas desativadas deixam de receber os alertas que estavam por enviar.
- Um remetente de email inválido já não fica gravado.

## 0.10.0
- Tron: análise de carteiras com USDT e TRX, rastreio, grafo, vigilância, recorrências, transações assinaladas e provas. Não precisa de chave.
- Mostra o saldo em USDT e avisa quando a Tether congelou a carteira, com a informação lida diretamente do contrato.
- As sanções da OFAC sobre endereços Tron passam a ser detetadas nas análises. Foram acrescentadas 27 carteiras de exchanges na Tron.
- As carteiras Tron já guardadas em intervenientes podem agora ser analisadas.

## 0.9.7
- Os botões de guardar e de eliminar ficam no canto superior direito: da página, da secção quando há várias na mesma página, ou da janela. Nas definições e na ficha do interveniente mantêm-se visíveis ao deslizar.

## 0.9.6
- Página dos processos: barra de pesquisa por título, número, descrição, interveniente, NIF ou endereço. A lista acompanha o que se escreve.
- Cada processo ocupa uma só linha, a toda a largura. Saem a atividade recente e os dados de referência, que continuam em "As minhas ações" e em Definições.

## 0.9.5
- Processo novo em quatro passos: processo, intervenientes, carteiras e revisão final.
- As carteiras são reconhecidas ao serem coladas: rede, listas de ameaças e outros processos seus onde já aparecem.
- Pode juntar carteiras cujo titular ainda não se conhece.

## 0.9.4
- Nova escolha de redes: uma só barra, com a rede reconhecida pelo endereço e, nos endereços 0x, uma lista para escolher uma, várias ou todas. O mesmo seletor é usado na pesquisa do topo, nos processos e nos intervenientes.

## 0.9.3
- Correção: ao criar um interveniente, o registo de ações dizia "alterado" em vez de "acrescentado".

## 0.9.2
- "Caso" passa a "processo" em toda a plataforma, no relatório e no pacote de provas.

## 0.9.1
- A página de entrada e o instalador passam a usar as cores da plataforma: azul-marinho e azul sobre fundo claro.

## 0.9.0
- Intervenientes: ao criar o caso, ou depois, identifique as pessoas e empresas do processo e as carteiras que se lhes conhecem.
- As carteiras entram logo em análise e o nome do titular aparece no grafo, na cronologia e no relatório.
- Endereços de redes ainda sem análise, como a Tron, também ficam guardados.
- O relatório pode ser impresso sem os dados pessoais.

## 0.8.0
- Vários utilizadores, cada um com a sua área de trabalho: processos, endereços, notas, etiquetas, vigilância, alertas e avisos próprios.
- Administração à parte: utilizadores, definições e auditoria. O administrador não vê os processos dos outros.
- Definições completas: plataforma, redes a usar, ligações e teste das APIs, servidor SMTP, SEO e atualizações.
- A lateral fica fixa e só desliza o conteúdo da direita.
- A rede é escolhida automaticamente pelo endereço, com a Bitcoin visível na lista.
- "Apagar" passou para junto dos outros botões da ficha.
- A sessão termina após inatividade, ou de imediato quando o acesso é retirado.

## 0.7.0
- Vigilância de carteiras: aviso de cada entrada ou saída, com valor mínimo, sentido e intervalo à escolha.
- Na Bitcoin, o aviso sai ainda antes da confirmação.
- Transações assinaladas: associe qualquer transação a um caso, com motivo e nota. Aparecem no grafo, no relatório e no pacote de provas.
- Movimentos recorrentes: ritmo (diário, semanal, mensal…), valor habitual, próxima data prevista e linha do tempo, por endereço, por caso e no relatório.
- Avisos por email (SMTP) e Telegram, com opção discreta, e contador de alertas no menu.
- O CSV volta a indicar o nome do sancionado.

## 0.6.0
- Página Ameaças: grupos de hackers, ransomware, roubos, mixers e sancionados, pesquisáveis por nome ou endereço, com fonte e data.
- Dados novos: listas do FBI sobre o grupo Lazarus (Bybit, Stake.com, Alphapo, CoinsPaid e Atomic Wallet) e Ransomwhere atual.
- Sanções diretamente da OFAC, com o nome do sancionado.
- Grafo com cor e ícone por tipo de entidade.
- Tema claro por omissão, com botão para o tema escuro.
- Nome em minúsculas: nao crypto análises.

## 0.5.0
- Novo tema "sala de operações": fundo noturno, com o rasto do dinheiro em ciano. O relatório mantém-se em papel branco.

## 0.4.0
- Novo aspeto: barra lateral grafite, área de trabalho clara, tipo de letra próprio e cores reservadas a estados e alertas.
- Página de casos com indicadores, contactos graves e atividade recente.
- Pesquisa de endereços no topo de todas as páginas.
- Caso de demonstração com dados reais do WannaCry.

## 0.3.2
- Instalador refeito: verificação do servidor e das ligações, pasta da base de dados fora do site por omissão.
- Corrigido: faltavam preços anteriores a 2018, o que deixava totais em USD errados e parava rastreios. As análises afetadas são recalculadas sozinhas.
- Aviso quando falta o preço de algum movimento.
- Grafo legível com muitos endereços no mesmo nível.
- O estilo e o logótipo renovam-se no browser a cada versão.

## 0.3.1
- Página de entrada em tons claros, com brancos, cinzas e pretos, e rede animada em profundidade.
- Logótipo NAO.

## 0.3.0
- Novo nome e logótipo: nao crypto análises.
- Casos, com o papel de cada endereço.
- Grafo de fluxos interativo.
- Rastreio automático por saltos, para a frente e para trás.
- Ligações comuns, cronologia, volume e padrão horário.
- Provas: respostas originais com SHA-256 e exportação em ZIP com manifesto.
- Registo de ações encadeado.
- Nova página de entrada.
- Relatório para imprimir ou guardar em PDF.
- Atualizações a partir do GitHub, com cópia de segurança.

## 0.2.1
- Aspeto sempre em modo claro.

## 0.2.0
- Base de dados SQLite 3 em vez de MariaDB.

## 0.1.0
- Primeira versão.
