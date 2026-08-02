# PDV — arquitetura de dados e integração

**Público:** quem mantém o PDV
**Objetivo:** entender rápido o que existe, por que existe, e onde estão as armadilhas.
Detalhe do contrato com o ERP fica em `INTEGRACAO-ERP.md`.

---

## 1. Três camadas de dados

| Camada | O que é | Papel |
|---|---|---|
| **SQLite** | `database/pdv.db` | Sempre existe. Config do equipamento + buffer de contingência |
| **MariaDB** | banco `pdv` no PDV central | Banco compartilhado da loja |
| **API do ERP** | HTTPS + Bearer | Fonte de verdade de produtos/operadores; destino de vendas/fechamentos |

**Não são 2 bancos e uma API por acidente — cada um resolve um problema diferente.** O
MariaDB é a base do **fechamento de caixa** e da auditoria da loja; o ERP é a base fiscal e
comercial. **Um não é espelho do outro**, e essa é a regra que mais gente erra ao mexer aqui.

## 2. As quatro modos de operação

`PDV_ROLE` define o papel; o modo efetivo é resolvido em runtime.

| `PDV_ROLE` | Modo | `pdo()` devolve | Se o MariaDB cair |
|---|---|---|---|
| `standalone` | `standalone` | SQLite local | n/a |
| `servidor` | `servidor` | MariaDB local | **exceção fatal** — sem fallback, de propósito |
| `cliente` | `cliente_online` | MariaDB remoto | cai para o de baixo |
| `cliente` | `cliente_offline` | SQLite local | opera em contingência e drena depois |

O servidor **não** tem fallback deliberadamente: um caixa não pode voltar a operar como
isolado enquanto outros PDVs já gravaram no banco compartilhado.

## 3. As duas conexões — a regra mais importante do código

```php
Database::pdo()       // primária: MariaDB ou SQLite, conforme o modo
Database::pdoLocal()  // SEMPRE o SQLite local
```

| Dado | Conexão | Por quê |
|---|---|---|
| `configuracoes` | **`pdoLocal()`** | Config é **por equipamento** (`PDV_ID`, IP do central, token, senha admin) |
| vendas, itens, pagamentos, sessões, produtos, operadores, comandas | `pdo()` | Compartilhados na loja |
| `logs` | `pdo()` | ⚠️ Em cliente, os logs de todos os PDVs se juntam no central |
| `vendas_drenadas` | só SQLite | Mapa de auditoria da replicação |

Regra de bolso: **dado de operação → `pdo()`; config do equipamento → `pdoLocal()`.**

## 4. Ordem crítica de boot

`app/bootstrap.php`:

```
1. Env::load()              → .env do disco
2. Database::pdoLocal()     → abre SQLite (não depende do papel)
3. Env::aplicarOverrides()  → configuracoes.env.* VENCE o .env
4. Database::pdo()          → abre a primária, com o papel já resolvido
5. Auth::iniciar()
```

Existe um ovo-galinha: o `PDV_ROLE` pode estar gravado **no banco**. Inverter esses passos
fazia o PDV ignorar a config salva pela UI. **Não reordene.**

## 5. Fluxo de uma venda

```
venda finalizada
   ├─→ grava no banco (central se online; SQLite se em contingência)
   │      uuid gerado aqui, uma vez, imutável
   │      enviado_erp=0   enviado_central=0 só se em contingência
   │
   ├─→ tenta enviar ao ERP na hora
   │      sucesso → enviado_erp=1, status=finalizada, numero_pedido_erp gravado
   │      falha   → classificada (ver §6)
   │
   └─→ cron a cada 2 min reprocessa o que ficou
          no CENTRAL, o cron varre as vendas de TODOS os terminais,
          porque pendentes() lê da conexão primária
```

**Os dois destinos são independentes, com uma flag cada:**

- `enviado_erp` — a API confirmou
- `enviado_central` — já existe no banco central (ou não precisa ir)

**A drenagem para o central acontece SEMPRE**, mesmo que a venda já tenha ido para a API. É
tentador pular ("a API já tem"), mas o central é a base do fechamento de caixa: uma venda que
só foi para a API não entraria no fechamento, o caixa acusaria diferença falsa, e o
fechamento enviado ao ERP contradiria as vendas que o próprio ERP já aceitou.

O que evita duplicata no ERP é o `enviado_erp` **viajar junto com a linha** na replicação: o
central recebe a venda já marcada e não reenvia.

## 6. Classificação de falha de envio

`ErpClient::classificarFalha()`. O que decide não é o código HTTP, é **de quem é o defeito**.

| Classe | Gatilho | Ação |
|---|---|---|
| **ambiente** | 401, 403, 404, `token_*`, `pdv_*` | **Pausa a fila + alerta.** Não marca venda nenhuma |
| **payload** | 400, 422, `payload_invalido` | Marca `rejeitada`, recuperável |
| **duplicata** | 409 | Trata como sucesso |
| **temporária** | rede, 5xx, 408/425/429 | Reenvia; teto de 20 tentativas |

**Por que ambiente pausa em vez de rejeitar:** um `PDV_NOME` digitado errado com 200 vendas na
fila transformaria 200 vendas boas em rejeitadas definitivas. Com a pausa, corrige a config e
as 200 seguem — sem ação por venda. Salvar configuração libera a pausa na hora.

Rejeitadas são recuperáveis por `POST /api/vendas_rejeitadas.php`, e a UI expõe isso em
<kbd>Ctrl</kbd>+<kbd>J</kbd> (menu F2 → *Vendas rejeitadas*). Um banner na topbar aparece
sozinho: **vermelho** com a fila pausada, **âmbar** quando há venda recusada.

Os dois estados precisam de aviso visível porque falham em silêncio — a venda já foi cobrada e
o dinheiro está na gaveta; o que falta é o pedido no ERP. Sem o banner, o único sintoma seria o
contador de pendentes subindo na topbar, que parece fila lenta e não fila parada.

⚠️ O contador de pendentes da topbar usa o **mesmo filtro de `Venda::pendentes()`**
(`enviado_erp = 0 AND status NOT IN ('cancelada','rejeitada')`). Se você mudar um, mude o
outro: um badge que não bate com a fila real é pior que badge nenhum.

## 6b. Sessão de caixa na contingência

Quando o central cai, `sessaoAberta()` passa a ler o SQLite local. Antes isso deixava o
operador **sem caixa aberto** (HTTP 409, não conseguia vender), e as vendas da queda voltavam
com `sessao_id = NULL` — fora de qualquer fechamento, com o dinheiro na gaveta e o caixa
acusando sobra.

**Solução: espelho.** Enquanto online, `sessaoAberta()` copia a sessão do central para o
SQLite local. O espelho tem id local próprio e guarda o id do central em `sessao_central_id`:

```
central:  sessoes_caixa id=5
local:    sessoes_caixa id=15, sessao_central_id=5   ← espelho
venda na queda → sessao_id=15 (local)
drenagem → traduz 15 → 5 → venda entra na MESMA sessão
```

Espelhar com o **mesmo id** não funcionaria: os autoincrementais dos dois bancos colidem
(medido: local 1..13, central 1..1) e sobrescreveria sessão local legítima de um PDV que já
operou em standalone.

**Sessão criada durante a queda** (central caiu antes de abrir o caixa) não tem espelho. Nesse
caso o `OutboxSync` replica a sessão no central **preservando o status**: se ainda está aberta,
vai como aberta e passa a ser a sessão corrente — o operador segue no mesmo caixa. Se o central
já tiver caixa aberto para aquele PDV, o índice único rejeita e a sessão entra como `fechada`,
com alerta em log explicando por quê.

**Fechar o caixa é bloqueado durante a queda** quando a sessão é espelhada, e só nesse caso:
as vendas de antes da queda estão no central e as da queda estão no local, então
`Caixa::totais()` veria só metade e acusaria diferença falsa. Vender continua liberado — só
fechar espera. Sessão inteiramente local pode fechar normalmente, porque todos os dados dela
estão do mesmo lado.

## 6c. O `uuid` do fechamento (Fase 8)

`sessoes_caixa.uuid` é a chave de idempotência do fechamento no ERP. Nasce na **abertura** da
sessão, aleatório, e viaja junto com a linha na replicação — como `vendas.uuid`.

Antes era derivado de `(pdv_id + id da sessão)` na hora do envio, e `FechamentoSync` **regenera
o snapshot a cada tentativa**, então o uuid era recalculado com o id do banco primário do
momento. Dois defeitos opostos ao mesmo tempo:

| | |
|---|---|
| Mesmo fechamento, uuids diferentes | Depois da replicação o central usa o id dele → o ERP recebe duplicata, justo quando a deduplicação era necessária |
| Fechamentos diferentes, uuid igual | Id local e id central colidem (§6b: local 1..13, central 1..1) → o ERP responde 200 com o fechamento antigo e o novo **desaparece sem erro** |

`Caixa::uuidPorSessao()` continua existindo, mas **só** para o backfill e o fallback de sessões
antigas: o valor dela é o que o ERP já recebeu naqueles fechamentos, então nada transmitido
troca de chave.

Efeito colateral do índice único: uma drenagem que insere a sessão no central e morre antes de
gravar `sessao_central_id` bateria na constraint para sempre. Por isso `resolverSessaoNoCentral`
procura pelo uuid antes de inserir e **adota** a linha existente. Antes da Fase 8 esse mesmo
cenário criava sessão duplicada em silêncio.

## 7. Contingência

Quando o central não responde, o PDV grava uma **marca de offline** no SQLite local (TTL 30 s,
vinculada ao alvo `host:porta/banco`).

Sem ela, cada request pagava o timeout de conexão inteiro — medido em **5.006 ms por clique**,
porque uma máquina desligada dropa os pacotes e a falha só vem no timeout. Com a marca:
**3 ms**. O custo de um central fora do ar deixou de ser "alguns segundos em cada clique" e
passou a ser "uma sondagem de 2 s a cada 30 s".

A marca é vinculada ao **alvo** de propósito: se o operador corrigir o IP do central, a marca
antiga não se aplica e o PDV sonda na hora — senão ele responderia "offline" por até 30 s
depois da correção e o operador acharia que não funcionou.

`tentarReconectar()` **ignora** a marca: é pedido explícito do operador, e responder pelo
cache faria o botão mentir.

## 8. Schema versionado

`Database::SCHEMA_VERSAO`. Cada banco grava em `configuracoes.schema_versao` a versão que
aplicou; enquanto for igual, o boot **pula** schema, migrações e seeds.

Antes disso o PDV reexecutava tudo em **cada request** dos 31 endpoints: **~214 ms**, dos
quais ~166 ms eram dois `password_hash` BCRYPT de seed que o `INSERT IGNORE` descartava.
Depois: **~2,9 ms**.

⚠️ **Único ponto de manutenção manual:** ao mudar `schema*.sql`, `aplicarMigracoes()`,
`aplicarSeeds()` ou `aplicarBackfills()`, **incremente `SCHEMA_VERSAO`**. Esquecer faz a
mudança não chegar aos bancos já instalados.

As migrações rodam nos **dois dialetos** e `tipoSql()` traduz tipo lógico por dialeto, para
banco migrado e banco novo não divergirem.

## 8b. As três numerações — não confunda

`App\Helpers\Versao` é a fonte única da identidade da build. Existem **três** números
independentes, e tratá-los como um só já custou diagnóstico:

| | Onde | Para quê | Hoje |
|---|---|---|---|
| **Release do app** | `Versao::APP` | Comunicação humana ("estamos na v7") | `v7` |
| **Versão de schema** | `Database::SCHEMA_VERSAO` | **Compatibilidade real** central × terminal | `11` |
| Nome da imagem | argumento do `build-iso.sh` | Rótulo do pendrive | `v7` |

Não se acompanham **de propósito**: um ajuste de layout fecha release sem tocar no banco, e
uma migração incrementa o schema no meio de um release. A ISO apenas *carrega* um release —
`build-iso.sh v8` gera uma imagem v8 sem mudar uma linha do app.

**Ao diagnosticar incompatibilidade entre central e terminal, compare o `schema`.** É ele que
produz *"banco na versão 8, precisa da 9"* e derruba o terminal em contingência; o release do
app não tem efeito nenhum nessa decisão.

Antes disso, `v7` só existia em comentário, documentação e nome de arquivo: **nada no código
em execução declarava a própria versão**, então numa máquina em campo era impossível
perguntar ao PDV qual release ele era. Agora sai em `/api/db_estado.php` (sem auth, para o
suporte alcançar por `curl` na rede da loja) e no `deploy/verificar-instalacao.sh`.

⚠️ Ao fechar uma release, incremente `Versao::APP` **e** crie a tag no repositório
(`git tag -a v8`), senão a versão que a máquina informa e a que existe no histórico deixam de
ser a mesma coisa.

`Versao::commit()` lê os arquivos do `.git` direto, sem invocar o binário `git`: o php-fpm
roda como www-data, `shell_exec` pode estar desabilitado, e um `git` que bloqueie travaria o
request. Cobre ref solta, `packed-refs` (depois de um `git gc`) e HEAD destacado; qualquer
imprevisto responde `null`.

## 9. Armadilhas conhecidas — leia antes de mexer

**1. Migrações rodam ANTES do schema.** O `schema.sql` traz `CREATE INDEX` sobre colunas
novas, e `CREATE TABLE IF NOT EXISTS` não adiciona coluna em tabela existente → o boot morre
com *"no such column"*. A ordem é load-bearing.

**2. `execute([...])` liga todo parâmetro como TEXT.** No SQLite `'1' = 1` é **falso**
(classes de armazenamento diferentes), então `CASE WHEN :flag = 1` nunca dispara. Já custou um
bug silencioso. Monte SQL condicional em PHP.

**3. Cliente não aplica DDL no central.** Correto, mas cria risco de ordem de deploy:
terminal novo + central antigo = "Unknown column" no meio da venda. O PDV detecta a versão do
central e cai em contingência com mensagem explicativa. **Atualize o central primeiro.**

**4. `sqlite3` CLI não habilita `foreign_keys`.** `DELETE FROM vendas` pela linha de comando
**não** dispara o CASCADE e deixa itens órfãos. Use `PRAGMA foreign_keys=ON;`.

**5. Sem conexão persistente, e é de propósito.** `ATTR_PERSISTENT` economizaria ~2 ms, mas
`Venda::criar`, `Produto::substituirCatalogo` e `OutboxSync` usam transação explícita, e
conexão devolvida ao pool com transação aberta vaza estado. Não se troca risco no caminho do
dinheiro por 2 ms.

**6. `/cupom-fiscal` não existe na API.** `CupomService` é stub e está blindado para que um
404 dele não pause a fila de vendas. Não ligue no classificador de falhas sem antes separar a
pausa por fila.

**7. `PDV_ID` no default bloqueia rede.** Impossível salvar papel servidor/cliente com o
default `001` — dois terminais iguais fariam um enxergar o caixa aberto do outro.

## 10. Onde as coisas moram

| | |
|---|---|
| Conexões, schema, migrações | `app/Helpers/Database.php` |
| Versão do app, schema e commit | `app/Helpers/Versao.php` |
| Pausa de envio ao ERP | `app/Helpers/PausaEnvio.php` |
| Cliente HTTP + classificação de falha | `app/Services/ErpClient.php` |
| Envio de vendas | `app/Services/VendaSync.php` |
| Replicação contingência → central | `app/Services/OutboxSync.php` |
| Fechamento de caixa | `app/Models/Caixa.php`, `app/Services/FechamentoSync.php` |
| Cron (2 min) | `sync/sync.php` — sai sem fazer nada em `cliente_online` |
| Tela de rejeitadas + banner | `public/api/vendas_rejeitadas.php`, `sync_status.php`, `app.js` (`abrirRejeitadas`, `pintarErp`) |
| Levantamento de retidas | `sync/levantamento.php` |
| Instalação | `deploy/` e `INSTALACAO-REDE.md` |

## 11. Histórico das decisões grandes

| | |
|---|---|
| **v6** | Banco compartilhado (MariaDB) com 3 papéis e fallback offline |
| **v7 — regra 5** | Só o central fala com a API. Descoberto que já funcionava quase de graça: `pendentes()` lê da primária, então no central o cron já varre todos os terminais |
| **v7 — regra 3 corrigida** | O desenho original pulava a drenagem se a API já tivesse o dado. Isso furava o fechamento de caixa. Trocado por duas flags independentes |
| **v7 — performance** | 214 ms → 2,9 ms de bootstrap; 5.006 ms → 3 ms na contingência |
| **v7 — falhas** | Antes: todo `>= 400` reenviado a cada 2 min, sem teto. Agora: classificado por origem do defeito, com teto |
| **v7 — idempotência** | `uuid` gerado na criação e imutável na replicação; antes derivava do id e mudava justo quando a deduplicação era necessária |
| **v7 — Fase 7** | Fila do ERP deixou de falhar em silêncio: banner na topbar e tela de vendas rejeitadas (<kbd>Ctrl</kbd>+<kbd>J</kbd>) |
| **v7 — Fase 8** | O `uuid` do **fechamento** também parou de derivar do id da sessão — mesma classe de furo das vendas, com um agravante: o id colidia entre os dois bancos e sumia fechamento sem erro (§6c) |
