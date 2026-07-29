# Contrato PDV ↔ ERP — alterações necessárias (v7)

**Data:** 2026-07-29
**De:** equipe do PDV
**Para:** equipe do ERP (G7F / B7F)
**Assunto:** idempotência de vendas e fechamentos, e escopo do token para operação multi-PDV

---

## 1. Contexto

O PDV está passando a operar em modo **multi-terminal com banco compartilhado**:

- Um PDV é eleito **central** e hospeda o banco (MariaDB) na rede local da loja.
- Os demais PDVs (**terminais**) gravam nesse banco central.
- Se o central cair, cada terminal opera em **contingência** com banco local e replica
  quando o central volta.
- **Só o PDV central conversa com a API do ERP.** Os terminais não chamam a API na
  operação normal — o central envia as vendas de todos, identificando a origem pelo
  `?pdv=`.

Essa mudança e a correção de duplicatas que estamos fazendo exigem quatro alterações no
lado do ERP. Duas delas são bloqueantes: sem elas o PDV entra em loop de reenvio ou a
operação multi-terminal não funciona.

Todas as afirmações sobre comportamento do PDV abaixo foram verificadas no código; as
referências de arquivo estão citadas para que possam ser conferidas.

---

## 2. 🔴 Alterações BLOQUEANTES

### B1. Reenvio deve responder **HTTP 200 com o pedido original** — nunca 4xx

**O problema:** o cliente HTTP do PDV trata **qualquer status ≥ 400 como falha**
(`app/Services/ErpClient.php`, tratamento de `$status >= 400`). Quando o envio falha, a
venda permanece marcada como não-enviada e o cron a reprocessa **a cada 2 minutos, sem
limite de tentativas** (confirmado: o campo `tentativas_envio` é apenas um contador,
não existe teto).

**Consequência de responder 409 (ou qualquer 4xx) numa duplicata:** aquele registro entra
em **retry infinito**, indefinidamente, consumindo requisição a cada 2 minutos.

**Vale para os dois endpoints:** `POST /api/pdv/venda` e `POST /api/pdv/fechamentos`.

**Resposta esperada** quando chegar um `uuid` já conhecido — mesmo formato do sucesso:

```json
{
  "success": true,
  "data": {
    "order_id": 12345,
    "numero": "000123",
    "total": 10.00,
    "nfe_id": null
  },
  "duplicado": true
}
```

O PDV lê `data.numero` (ou `data.order_id`) e grava localmente em `numero_pedido_erp`.
Dessa forma o reenvio **corrige** o estado local em vez de repetir para sempre.

O campo `duplicado` é opcional: o PDV registra em log, mas não trata como erro.

---

### B2. O token precisa valer para a **empresa**, não para um PDV específico

Com a regra "só o central fala com a API", o PDV central passa a enviar dados de outros
PDVs. Na prática as requisições ficam assim:

```
POST /api/pdv/venda?pdv=terminal_02
Authorization: Bearer <token do PDV CENTRAL>
```

Ou seja: o `?pdv=` identifica **quem vendeu**, enquanto o token é **de quem transmitiu**.

**Se hoje existir validação de que o `?pdv=` corresponde ao PDV do token, isso quebra.**

Precisamos da confirmação de que:

- o token é válido no escopo da **empresa**, e
- o `?pdv=` é usado apenas como atribuição/rótulo da origem.

Se houver amarração token↔PDV, ela precisa ser relaxada para token↔empresa. A alternativa
(distribuir um token por terminal) é pior, porque espalha o segredo por todas as máquinas
da loja em vez de concentrá-lo no central.

---

### B3. Aceitar o campo `uuid` no corpo de `POST /api/pdv/venda`

| | |
|---|---|
| Campo | `uuid` |
| Tipo | string, UUID v4 (36 caracteres, com hífens) |
| Obrigatório | não (ver R1) |
| Requisito | precisa ser **persistido e indexado** |

**Unicidade:** escopo **empresa**. O UUID já embute o PDV de origem, então não é preciso
compor a chave com o `?pdv=`. Sugestão: índice único em `(empresa_id, uuid)`.

**Como o PDV gera:** determinístico a partir do PDV de origem e do identificador local da
venda, formatado como UUID v4. A partir desta versão o UUID é gerado **na criação da
venda** e persistido, de modo que **não muda** em nenhuma retransmissão ou replicação.

**Sobre o endpoint de fechamento:** `POST /api/pdv/fechamentos` **já recebe `uuid`** hoje,
no corpo. A alteração necessária ali é apenas passar a **deduplicar** por esse campo, com
o comportamento descrito em B1.

---

### B4. Payload repetido com o mesmo `uuid`: **ignorar, não atualizar**

Do lado do PDV os valores de uma venda são **imutáveis**: cabeçalho, itens e pagamentos são
gravados numa única transação e não existe caminho de edição posterior. Quantidade, preço
unitário, desconto e total nunca mudam depois da criação.

Há **uma única variação possível** entre tentativas: o `product_id` de um item pode ir de
`null` para preenchido, caso o produto não estivesse no cache local no primeiro envio e uma
carga de produtos tenha ocorrido no intervalo.

Nossa recomendação: **ignorar o segundo envio e devolver o pedido original**. O ganho de
atualizar seria apenas capturar esse `product_id`, o que não compensa o risco de
sobrescrever um pedido já processado.

---

## 3. 🟡 Alterações RECOMENDADAS

### R1. Continuar aceitando venda **sem** o campo `uuid`

Durante a transição haverá PDVs em campo com a versão anterior, que enviam o UUID dentro do
campo `observacoes`. O `uuid` deve permanecer **opcional** até a frota estar atualizada.

### R2. Limpeza retroativa das duplicatas já existentes

O reenvio já acontece hoje: sempre que o ERP gravou uma venda mas a resposta se perdeu
(timeout de rede), o PDV considerou a venda não-enviada e retransmitiu.

**A boa notícia:** toda venda já enviada pelo PDV carrega o UUID dentro de `observacoes`,
neste formato:

```
[uuid:8f14e45f-ceea-467a-9c9e-1a2b3c4d5e6f]
[uuid:8f14e45f-ceea-467a-9c9e-1a2b3c4d5e6f] [pagamentos: dinheiro=10.00, pix=5.00]
```

Portanto a detecção de duplicatas pode ser feita **sem heurística**: extrair o trecho entre
`[uuid:` e `]` e agrupar. Mais de um pedido com o mesmo UUID é duplicata certa.

Isso é bem mais confiável do que agrupar por PDV + valor + horário, que produz falso
positivo em loja movimentada — duas vendas de R$ 10,00 no mesmo minuto é rotina.

**Cobertura:** essa varredura pega todos os reenvios existentes. Há um caso residual em que
o UUID mudava entre tentativas, mas ele **só ocorre em instalação multi-PDV, que ainda não
está em produção** — hoje todos os PDVs operam isolados. Esse caso, além disso, está
corrigido nesta versão (o UUID passou a ser gerado na criação e persistido).

### R3. Aceitar lista de pagamentos no corpo (sem urgência)

Depois de B3, o PDV para de escrever o UUID em `observacoes`. Vai continuar escrevendo ali
apenas o detalhamento de **pagamento misto**, por exemplo:

```
[pagamentos: dinheiro=10.00, pix=5.00]
```

Isso existe porque o contrato atual aceita **uma única** `forma_pagamento` por pedido —
quando a venda tem mais de uma forma, o PDV envia a de maior valor e detalha o restante em
texto, para não perder a informação.

Se em algum momento o contrato passar a aceitar uma lista de pagamentos, esse texto também
sai e o campo `observacoes` fica integralmente do usuário final. **Não é urgente** — só
registramos que a origem é limitação de contrato, não escolha de implementação.

---

## 4. Contrato completo que o PDV passará a enviar

```http
POST /api/pdv/venda?pdv=<PDV_NOME de quem VENDEU>
Authorization: Bearer <token da empresa>
Content-Type: application/json
```

```json
{
  "uuid": "8f14e45f-ceea-467a-9c9e-1a2b3c4d5e6f",
  "tipo": "balcao",
  "forma_pagamento": "dinheiro",
  "person_id": null,
  "observacoes": "",
  "desconto": 0.00,
  "acrescimo": 0,
  "valor_pago": 10.00,
  "items": [
    {
      "product_id": 13,
      "descricao": "PAO ITALIANO",
      "quantidade": 1,
      "preco_unitario": 10.00,
      "desconto": 0
    }
  ]
}
```

Diferenças em relação ao que é enviado hoje:

| Campo | Antes | Depois |
|---|---|---|
| `uuid` | não existia | **novo**, no corpo |
| `observacoes` | continha `[uuid:...]` | deixa de conter o UUID |

Nenhum outro campo muda. A resposta continua sendo lida em `data.numero` /
`data.order_id` / `numero_pedido_erp`.

---

## 5. Resumo — o que precisamos de resposta

| # | Pergunta | Criticidade |
|---|---|---|
| 1 | Confirmam **HTTP 200 + pedido original** na duplicata (nunca 4xx), em `/venda` e `/fechamentos`? | 🔴 bloqueante — sem isso o PDV entra em retry infinito |
| 2 | O token é válido no escopo da **empresa**, sendo o `?pdv=` apenas rótulo de origem? | 🔴 bloqueante — sem isso a operação multi-terminal não funciona |
| 3 | Campo `uuid` no corpo está adequado, ou preferem um header `Idempotency-Key`? | 🟢 ajuste rápido dos dois lados, só precisa ser decidido |
| 4 | Vão executar a limpeza retroativa por UUID (R2)? Precisam de ajuda na extração? | 🟡 não bloqueia o desenvolvimento |

Sobre a pergunta 3: nossa preferência é **campo `uuid` no corpo**, por três motivos —
o endpoint de fechamento **já usa esse formato** (fica simétrico), o valor aparece em log e
inspeção de payload sem depender de captura de header, e reduz acoplamento ao encanamento
HTTP. Mas para o PDV a diferença é de poucos minutos de implementação: se preferirem header,
é só avisar.

Vamos implementar o lado do PDV assumindo `uuid` no corpo. Se a decisão for diferente,
trocar o nome do campo ou movê-lo para header é ajuste trivial.
