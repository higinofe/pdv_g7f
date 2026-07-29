# Decisão — sessão de caixa na contingência

> **✅ RESOLVIDO — opção C implementada.** Ver `ARQUITETURA-PDV.md` §6b para como ficou.
> Este documento é mantido como registro do raciocínio e das alternativas descartadas.
>
> **Premissas assumidas** na ausência de decisão de negócio (fáceis de trocar):
>
> - **D1** — sessão fechada no central durante a queda: a sessão de contingência é replicada
>   como `fechada` (nenhum fechamento já enviado é alterado) e um **alerta** registra o motivo
>   e a ação. Não adotei o bloqueio preventivo porque o central não tem como saber quais
>   terminais têm venda pendente enquanto estão offline.
> - **D2** — `valor_abertura` da sessão de contingência é **mantido como informado**. Cada
>   sessão é uma unidade contábil própria, com sua abertura e seu fechamento; zerar
>   distorceria o fechamento dela. Somar aberturas de sessões distintas é questão de
>   relatório, não de dado.

**Status:** implementado
**Impacto:** fechamento de caixa (dinheiro)
**Contexto:** `ARQUITETURA-PDV.md` §5 e §7

---

## 1. O cenário, passo a passo

Todos os fatos abaixo foram verificados no código e nos dois bancos.

| T | O que acontece | Onde |
|---|---|---|
| T0 | Terminal online, caixa aberto. Sessão `#100` existe **no central**; vendas gravam `sessao_id=100` | central |
| T1 | Central cai. Terminal entra em `cliente_offline` → `Database::pdo()` passa a devolver o SQLite local | terminal |
| T2 | Operador tenta vender. `venda_finalizar.php` chama `Caixa::sessaoAberta($pdvId)`, que agora lê o **SQLite local** — onde não há sessão aberta → **HTTP 409 "Não há caixa aberto"** | terminal |
| T3 | Para continuar vendendo, o operador **abre um caixa local**. Essa sessão recebe um id do autoincremento **local** | terminal |
| T4 | Central volta. `OutboxSync` replica as vendas com **`sessao_id = NULL`** | ambos |
| T5 | A UI volta a ler o central e mostra a sessão `#100`, ainda aberta. A sessão local fica invisível | terminal |
| T6 | Operador fecha `#100`. `Caixa::totais()` filtra por `sessao_id`, então **as vendas da queda não entram** | central |

## 2. A consequência em dinheiro

O dinheiro das vendas da contingência **está na gaveta**, mas não está em nenhuma sessão:

- `valor_informado` (contado pelo operador) fica **maior** que `valor_calculado`
- o fechamento acusa **sobra** exatamente do valor vendido na queda
- o fechamento enviado ao ERP **subnotifica**, enquanto as vendas em si **foram** ao ERP (`enviado_erp=1`)

Ou seja: o ERP recebe vendas que nenhum fechamento cobre — a mesma inconsistência que a Fase 4
corrigiu no caminho da venda, ainda presente no caminho da **sessão**.

## 3. Por que não é trivial — três restrições reais

**R1. Só pode existir uma sessão aberta por PDV.** Garantido em banco, nos dois dialetos:

```
SQLite : UNIQUE INDEX uniq_sessao_aberta_por_pdv ON sessoes_caixa (pdv_id) WHERE status='aberta'
MySQL  : coluna gerada pdv_id_aberta + UNIQUE KEY  → ERROR 1062 Duplicate entry
```

Verificado: a segunda sessão aberta para o mesmo `pdv_id` é rejeitada em **ambos**. E a regra
está certa — um PDV não tem duas gavetas abertas. Inserir a sessão de contingência como
`aberta` no central **viola** isso quando a sessão pré-queda ainda está aberta.

**R2. `vendas.sessao_id` tem FK para `sessoes_caixa(id)`.** Não dá para replicar a venda
apontando para um id que não existe no central.

**R3. Os ids de sessão colidem entre bancos.** Medido nesta instalação:

```
sessoes_caixa local  : id 1..13
sessoes_caixa central: id 1..1
```

Então replicar a venda com o `sessao_id` local é **pior que perdê-lo**: o id 5 local pode
existir no central pertencendo a **outro PDV**, e a venda entraria no fechamento **do PDV
errado**. É por isso que o código atual manda `NULL` — escolha consciente: perde o vínculo,
mas não corrompe o de terceiros.

## 4. Opções

### A — Replicar a sessão como FECHADA, com id novo e vínculo remapeado

Na drenagem, cria a sessão de contingência no central como linha nova (id novo,
`status='fechada'`) e **remapeia** o `sessao_id` das vendas para esse id. Guarda
`origem_local_id` para auditoria.

| | |
|---|---|
| ✅ | Contorna R1 (sessão `fechada` não entra no índice), respeita R2 e R3 |
| ✅ | Vendas passam a ter fechamento próprio; dinheiro bate |
| ⚠️ | Só funciona com a sessão **já fechada** — se o central volta enquanto o operador ainda vende, o vínculo continua pendente até o fechamento |
| ⚠️ | A loja passa a ter **duas sessões** no dia daquele PDV: a pré-queda e a da contingência. Correto contabilmente, mas muda relatório |
| Esforço | ~1 dia |

### B — Mirror da sessão aberta para o SQLite local ⭐

Enquanto `cliente_online`, espelha a sessão aberta no SQLite local **preservando o id do
central**. Em contingência, `sessaoAberta()` encontra o espelho, e as vendas gravam o
`sessao_id` **do central**.

| | |
|---|---|
| ✅ | Não cria sessão nova: **o operador nem percebe a queda** — não precisa abrir caixa |
| ✅ | Na drenagem o `sessao_id` já é válido no central → R2 satisfeito, R1 não é tocado |
| ✅ | Fechamento único, dinheiro bate naturalmente, relatório inalterado |
| ✅ | Resolve também o T2, que hoje **bloqueia a venda** com 409 |
| ⚠️ | Não cobre "central caiu **antes** de abrir o caixa" — aí não há o que espelhar |
| ⚠️ | Se alguém fechar a sessão no central durante a queda, as vendas chegam para uma sessão fechada |
| Esforço | ~1 dia |

### C — B com A como fallback ⭐⭐

Espelha quando há sessão (caso comum); quando não há nada para espelhar, cai no mecanismo de
A (sessão local drenada como sessão fechada separada).

| | |
|---|---|
| ✅ | Cobre os dois cenários, incluindo o caixa que nem abriu |
| ⚠️ | Dois mecanismos para manter |
| Esforço | ~2 dias |

### D — Espaço de ids disjunto por PDV

`auto_increment_offset` por PDV, ou id de sessão em UUID. Elimina R3 na raiz e permite
replicar a sessão com o id original.

| | |
|---|---|
| ✅ | Correção estrutural; simplifica qualquer replicação futura |
| ❌ | Invasivo: muda alocação de id em base existente, exige migração de dados |
| ❌ | Não resolve R1 sozinho — ainda precisa decidir o status da sessão replicada |
| Esforço | ~3 dias |

### E — Manter a perda, mas visível e conciliável

Mantém `sessao_id = NULL` e adiciona relatório de vendas órfãs + ação para o operador
atribuí-las a uma sessão.

| | |
|---|---|
| ✅ | Barato; nenhum risco de atribuição automática errada |
| ❌ | Trabalho manual em **toda** queda, no fim do turno, com o operador com pressa |
| ❌ | Não resolve o 409 do T2 |
| Esforço | ~4 h |

## 5. Recomendação

**Opção C** (B com A como fallback), implementada em duas etapas:

1. **Primeiro só o B.** É o que resolve o caso comum — queda com caixa já aberto — e tem um
   ganho que as outras não têm: **elimina o 409 do T2**, que hoje impede o operador de vender
   durante a queda até abrir um caixa local. Sozinho, já entrega a maior parte do valor.
2. **Depois o A**, para o caso do caixa que ainda não foi aberto.

Duas decisões que preciso de você antes de codar:

**D1. Sessão fechada no central durante a queda.** Se o supervisor fechar a sessão pelo central
enquanto o terminal está offline, as vendas da queda chegam apontando para sessão já fechada e
já enviada ao ERP. O que fazer?

- **(a)** Reabrir a sessão no central e refazer o fechamento *(mais correto contabilmente,
  mais complexo, e o ERP já recebeu o fechamento anterior)*
- **(b)** Criar uma sessão de ajuste `fechada` só com essas vendas *(rastreável, gera segunda
  sessão no dia)*
- **(c)** Bloquear o fechamento de uma sessão enquanto houver terminal com vendas não drenadas
  *(previne em vez de remediar; exige o central saber quem está pendente)*

**D2. Divergência de valor de abertura.** No fallback A, a sessão de contingência tem seu
próprio `valor_abertura` informado pelo operador. Isso soma ao total do dia junto com a sessão
pré-queda. Confirma que é o comportamento desejado, ou o `valor_abertura` da sessão de
contingência deve ser tratado como zero para não duplicar o fundo de caixa?

## 6. O que NÃO muda em nenhuma opção

- A regra "uma sessão aberta por PDV" continua garantida em banco. Nenhuma opção a enfraquece.
- Vendas continuam sendo drenadas **sempre** para o central (Fase 4). O que está em discussão é
  só o **vínculo com a sessão**.
- O `uuid` da venda continua imutável, então nada aqui reabre risco de duplicata no ERP.
