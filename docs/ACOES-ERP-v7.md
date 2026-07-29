# Ações necessárias do lado do ERP — v7

**Para:** equipe do ERP (G7F / B7F)
**De:** equipe do PDV
**Contrato:** `INTEGRACAO-ERP.md` (v7) · **Schema do PDV:** 11

Este documento é só o que **depende de vocês**. O contrato completo está no outro arquivo; aqui
ficam as ações, cada uma com o motivo e o critério de pronto.

---

## Resumo — 5 ações

| # | Ação | Prioridade | Precisa de código no ERP? |
|---|---|---|---|
| **A1** | Nos mandar os **dois pendentes** que ficaram de fora do relatório | 🔴 bloqueante | desconhecido — é o que queremos saber |
| **A2** | Procurar fechamento **engolido** (perdido, não duplicado) | 🔴 alta | não, é investigação de dados |
| **A3** | Confirmar que a dedup de `/fechamentos` é **só por `uuid`**, sem derivar nem validar formato | 🟡 média | talvez |
| **A4** | Nunca casar fechamento ou venda por `id_local` | 🟡 média | talvez |
| **A5** | Aceitar **dois fechamentos do mesmo PDV no mesmo dia** | 🟡 média | talvez |

---

## A1 — Os dois pendentes do relatório 🔴

O relatório de conferência que vocês mandaram diz, no fecho da introdução:

> "…e **dois pendentes reais que ainda não têm código**."

O texto que chegou até nós termina na seção 📝 (a do `?pdv=` no `/carga`) e **nunca lista os
dois**. Sem eles não conseguimos dizer se a v7 está fechada, nem se sobra trabalho do lado do
PDV.

**Critério de pronto:** para cada um dos dois, queremos: o que é, se o defeito é de contrato ou
de implementação, e se o PDV precisa mudar algo. Se um deles já não fizer mais sentido, diga
isso — também serve.

---

## A2 — Procurar fechamento **engolido** 🔴

**A limpeza que vocês rodaram cobriu duplicatas. Este caso é o inverso: fechamento que
desapareceu.** Por isso ele não sai na mesma varredura.

### O que causava

Até a semana passada o PDV derivava o `uuid` do fechamento de `sha256(pdv_id + id da sessão)`, e
o id vinha do banco que estivesse primário no momento do envio. Como os ids das sessões
**colidem entre o banco do terminal e o do central** (os dois começam em 1), dois fechamentos
diferentes podiam nascer com a mesma chave:

```
sessão LOCAL   id=5, pdv_01  ->  uuid ebbbc390-179c-444c-9099-0a1f296675f2   (já enviada a vocês)
sessão CENTRAL id=5, pdv_01  ->  uuid ebbbc390-179c-444c-9099-0a1f296675f2   (fechamento NOVO)
```

O ERP fez o certo: viu uuid conhecido e respondeu `200` com o fechamento original. O PDV também
fez o certo: `200` é sucesso, marcou como enviado e parou de tentar. **O fechamento novo nunca
existiu, e ninguém viu erro nenhum** — nem log, nem fila retida, nem alerta.

### Como encontrar

O sintoma não está no fechamento que existe, está no que **falta**. A invariante é:

> Todo pedido aceito pelo ERP deve estar referenciado em `vendas[]` de **algum** fechamento
> daquele PDV.

Então a varredura é: **pedido de PDV que nenhum fechamento cobre.** Cada fechamento traz a lista
completa das vendas da sessão em `vendas[]`, com `numero_pedido_erp` — é por aí que dá para
cruzar. Um bloco de pedidos órfãos, do mesmo PDV, contíguos no tempo, é exatamente a marca de um
fechamento engolido.

Se vocês guardam log das requisições, há um segundo caminho, mais direto: requisições a
`/fechamentos` que responderam duplicata **cujo corpo divergia** do fechamento armazenado
(`totais`, `sessao.aberto_em` ou a lista de vendas diferentes). Divergência aí não é reenvio, é
fechamento distinto sendo descartado.

**Critério de pronto:** saber se existe caso em produção e quantos. Se existir, o PDV ajuda a
reconstruir — temos o snapshot completo de cada sessão em `sessoes_caixa.dados_fechamento`,
inclusive das antigas, e conseguimos reenviar sob demanda.

**Do nosso lado já está corrigido:** o `uuid` do fechamento agora nasce com a sessão, aleatório,
e não muda mais (nem quando a sessão é replicada para o central com id novo). Detalhe em
`INTEGRACAO-ERP.md` §7.

---

## A3 — Dedup de `/fechamentos` só por `uuid` 🟡

O `uuid` do fechamento **deixou de ser determinístico**. Consequências práticas:

| ✅ Faça | 🚫 Não faça |
|---|---|
| Deduplicar por `uuid` do corpo, exatamente como hoje | Recalcular o `uuid` a partir de `pdv_id` + id da sessão para comparar |
| Tratar o `uuid` como opaco: 36 chars, UUID v4 | Validar formato/prefixo esperando o padrão antigo |
| Aceitar que sessões antigas e novas tenham "cara" diferente | Assumir que dois fechamentos do mesmo PDV têm uuid relacionado |

As sessões **anteriores** à correção mantiveram o uuid legado de propósito — é o valor que vocês
já receberam, então nada que já foi transmitido trocou de chave. Na base que usamos para validar
são 12 sessões com uuid legado, 10 delas já transmitidas a vocês. Só sessões abertas a partir de
agora usam uuid aleatório. **As duas formas convivem, e é isso que torna qualquer tentativa de
recalcular a chave uma armadilha.**

**Critério de pronto:** confirmar que nada no `Api\PdvFechamentoController` (ou em job/relatório
posterior) deriva ou valida a forma do uuid.

---

## A4 — Nunca casar por `id_local` 🟡

`sessao.id_local` e `vendas[].id_local` são **id do banco de origem** e servem só para auditoria
e suporte. Eles **mudam** quando um terminal replica para o central: a mesma sessão que era `15`
no terminal vira `18` no central.

Se algum ponto do ERP usa `id_local` como chave de casamento, ele quebra exatamente no cenário de
contingência — o cenário em que a idempotência mais importa.

**As chaves estáveis são:** `uuid` para o fechamento, `uuid` para a venda, e
`vendas[].numero_pedido_erp` para amarrar a venda ao pedido que vocês emitiram.

**Critério de pronto:** confirmar que `id_local` não é usado em nenhuma dedup, join ou
reconciliação.

---

## A5 — Dois fechamentos do mesmo PDV no mesmo dia são legítimos 🟡

Não é anomalia, é resultado esperado de uma decisão de desenho.

Quando o central cai **antes** de o caixa abrir, o terminal abre uma sessão própria e opera nela.
Na volta, essa sessão é replicada para o central. Se o central já tiver caixa aberto para aquele
PDV, a regra "uma sessão aberta por PDV" (garantida em banco, nos dois dialetos) rejeita — e a
sessão de contingência entra como **fechada**, gerando um segundo fechamento no dia daquele PDV.

Contabilmente está certo: cada sessão é uma unidade com sua abertura e seu fechamento, e o
dinheiro fecha em cada uma. Mas **se o ERP tiver regra de unicidade por (PDV, data), o segundo
fechamento é recusado** — e aí o dinheiro daquele turno fica sem cobertura, que é o problema que
essa decisão existia para evitar.

**Critério de pronto:** confirmar que `/fechamentos` aceita mais de um fechamento por PDV por
dia. Se hoje recusa, precisamos saber antes de a próxima queda acontecer em loja.

---

## Guardrails — o que não pode regredir

Vocês confirmaram esses 13 itens contra o código. Estão aqui só como lista de regressão, porque
cada um deles, se voltar atrás, causa perda silenciosa no PDV:

| 🚫 Se mudar isso | O PDV faz | Referência |
|---|---|---|
| Responder 4xx em duplicata | Para de reenviar sem gravar o número; registro fica órfão de referência | §4, §5 |
| Mover erro de ambiente (`token_*`, `pdv_*`) para 400/422 | Passa a **rejeitar vendas legítimas** em massa | §5 |
| Amarrar `?pdv=` ao token | Quebra o multi-terminal: o central não transmite mais pelos terminais | §2 |
| Zero-padear `numero` | O PDV converte para int no fechamento; o casamento falha | §4 |
| Ignorar `codigo` quando `product_id` é null | Vaza estoque de forma permanente | §6 |
| Ativar `/cupom-fiscal` sem contrato acordado | Rota inexistente hoje; ligar sem contrato mexe na classificação de falhas | §3 |

Detalhe de cada um em `INTEGRACAO-ERP.md`.

---

## O que mudou no PDV desde o relatório de vocês

Contexto, não pedido — nada aqui exige ação além do que está acima.

| | |
|---|---|
| **Fase 7** | A fila do ERP deixou de falhar em silêncio: banner na tela do caixa e tela de vendas recusadas, com reenvio pelo operador. Erro de ambiente (config errada) continua **pausando** a fila em vez de rejeitar venda |
| **Fase 8** | `uuid` do fechamento persistido e imutável (§7). É a correção da causa do A2 |
| **§3 do contrato** | Corrigido: a validação de `?pdv=` no `/carga` deixou de constar como pedido em aberto, com o crédito da verificação que vocês fizeram |

---

## Como responder

Basta responder item por item — A1 a A5. Para o A2, o que mais ajuda é o **número de casos** (e
zero é uma resposta ótima). Se algum item exigir mudança no PDV, diga: a maioria das nossas
correções desta rodada saiu de coisa que vocês apontaram.
