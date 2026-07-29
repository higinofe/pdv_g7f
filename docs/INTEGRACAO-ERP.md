# Integração PDV ↔ ERP — referência técnica

**Versão do contrato:** v7 · **Schema do PDV:** 9
**Público:** equipe do ERP (G7F / B7F)
**Objetivo:** documento único e autossuficiente. Se você precisa mexer em qualquer rota
`/api/pdv/*`, o que importa está aqui.

---

## 1. Arquitetura em uma página

Uma loja tem de 1 a 5 PDVs. Um deles é o **central**; os outros são **terminais**.

```
      ┌──────────── loja ────────────┐
      │                              │
      │   terminal_02 ┐              │
      │   terminal_03 ├─→ [ CENTRAL ]│──── HTTPS ───→  API do ERP
      │   terminal_04 ┘   MariaDB    │
      │                              │
      └──────────────────────────────┘
```

Três consequências que afetam o ERP:

1. **Só o central chama a API.** Os terminais gravam no banco compartilhado do central; ele
   transmite as vendas de todos. Por isso o token pertence à **empresa**, e o `?pdv=`
   identifica **quem vendeu**, não quem transmitiu.
2. **Se o central cair, cada terminal opera em contingência** com banco local e, ao voltar,
   replica para o central. Nessa janela um terminal pode falar com a API direto.
3. **Uma venda tem dois destinos independentes:** o banco central (base de fechamento de
   caixa e auditoria) e a API do ERP. Nenhum substitui o outro.

---

## 2. Autenticação e identificação

```http
POST /api/pdv/venda?pdv=terminal_02
Authorization: Bearer <token da empresa>
Content-Type: application/json
Accept: application/json
```

| | |
|---|---|
| Base URL | configurável no PDV; **precisa terminar em `/api/pdv`** |
| Token | Bearer, escopo **empresa**. Aceita `companies.api_token` ou o de qualquer PDV ativo dela |
| `?pdv=` | nome do PDV que **vendeu**, resolvido em `pdvs` por `(company_id, nome)` |
| `pdvs.nome` | `varchar(30)` — o PDV valida esse limite na tela de configuração |
| Timeout | connect 10 s, total 30 s |

⚠️ **Não volte a amarrar o `?pdv=` ao token.** É o que permite o central transmitir em nome
dos terminais. Sem isso a arquitetura multi-terminal deixa de funcionar e o token teria de
ser distribuído a todas as máquinas da loja — espalhando o segredo.

---

## 3. Endpoints consumidos pelo PDV

| Endpoint | Método | Uso |
|---|---|---|
| `/carga` | GET | Catálogo de produtos. Também é o **teste de conexão** (com `atualizado_apos` futuro) |
| `/operadores` | GET | Sincroniza operadores (cron, a cada 2 min) |
| `/operadores/login` | POST | Autenticação de operador contra o ERP |
| `/venda` | POST | Transmissão de venda |
| `/fechamentos` | POST | Fechamento de caixa |
| `/comandas` | GET | Espelho só-leitura de comandas |

**`/cupom-fiscal` não é usado.** Existe um `CupomService` no PDV apontando para lá, mas é
stub e está **desativado por decisão explícita**, porque a rota não existe na API. O código
foi blindado para que um 404 dele **não** pause a fila de vendas. Se algum dia o cupom fiscal
entrar, o contrato precisa ser acordado antes.

### Validar `?pdv=` no `/carga` também — ✅ resolvido

O PDV usa `/carga` como teste de conexão na tela de configuração, e pediu que um `?pdv=`
desconhecido retornasse `403 pdv_nao_cadastrado` **nesse** endpoint — para o operador descobrir
o erro ao salvar a configuração, antes de vender qualquer coisa.

**Já funciona, e nunca precisou de código novo:** `/carga`, `/comandas`, `/operadores` e
`/venda` estão todos no mesmo `Route::middleware('api.token')->prefix('pdv')`, então o mesmo
middleware que valida `?pdv=` em `/venda` já roda em `/carga`. Um `PDV_NOME` errado estoura
`403 pdv_nao_cadastrado` na tela de configuração. Verificado pelo time do ERP em
`AuthenticateApiToken` + `routes/api.php`.

---

## 4. Contrato de `POST /venda`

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
      "codigo": "115420",
      "codigo_barras": "7898909755380",
      "descricao": "PAO ITALIANO",
      "quantidade": 1,
      "preco_unitario": 10.00,
      "desconto": 0
    }
  ]
}
```

| Campo | Observação |
|---|---|
| `uuid` | **Chave de idempotência.** UUID v4, 36 chars. Gerado na criação da venda e **imutável** |
| `codigo` | **Sempre presente** (é `NOT NULL` no PDV). Use-o quando `product_id` vier null |
| `codigo_barras` | Presente quando conhecido; pode ser `null` |
| `product_id` | Pode ser `null` — ver §6 |
| `observacoes` | Texto livre do usuário. **Não** carrega mais o uuid |
| `forma_pagamento` | Uma só forma. Em pagamento misto vem a de maior valor, e o split é detalhado em `observacoes` como `[pagamentos: dinheiro=10.00, pix=5.00]` |

### Resposta esperada

Criação: `201` com `data.numero` / `data.order_id`.

Duplicata (uuid já conhecido): **`200` com o pedido ORIGINAL** e `duplicado: true`.

```json
{ "success": true,
  "data": { "order_id": 12345, "numero": "18", "total": 10.00, "nfe_id": null },
  "duplicado": true }
```

O PDV lê `data.numero` → `data.order_id` → `numero_pedido` e grava localmente. Assim o
reenvio **corrige** o estado do PDV em vez de repetir.

🚫 **Nunca responda 4xx numa duplicata.** Ver §5.

### Formato de `numero` — opção A (decidida)

String numérica simples: `"18"`, sem zero-padding. Motivo: o PDV converte
`numero_pedido_erp` para inteiro quando o valor é todo dígito, ao montar o payload de
fechamento — zero-padding seria destruído no caminho de volta e o casamento por
`vendas[].numero_pedido_erp` falharia.

⚠️ **Não reformate números já emitidos.** O PDV os guardou como string e usa para
referência.

---

## 5. Contrato de erro — a parte mais importante

O PDV classifica a falha por **de quem é o defeito**, não pelo código HTTP em si. A
classificação decide se a venda é reenviada, rejeitada, ou se a fila inteira pausa.

| `code` | HTTP | Classe no PDV | Comportamento do PDV |
|---|---|---|---|
| `token_ausente` | 401 | **ambiente** | Pausa a fila + alerta. **Não marca venda** |
| `token_invalido` | 401 | **ambiente** | idem |
| `pdv_ausente` | 403 | **ambiente** | idem |
| `pdv_nao_cadastrado` | 403 | **ambiente** | idem |
| `payload_invalido` | 422 | **payload** | Marca a venda `rejeitada` (recuperável) |
| — | 409 | duplicata | Trata como sucesso |
| — | 408 / 425 / 429 | temporária | Reenvia depois |
| — | 5xx | temporária | Reenvia depois |
| — | sem resposta | temporária | Reenvia depois |

O PDV lê o código em **`code`** e a mensagem em **`message`** (aceita `error` como
fallback legado). A classificação por `code` tem precedência sobre o status.

### Por que a distinção existe

**Erro de ambiente não pode rejeitar venda.** Um `PDV_NOME` digitado errado com 200 vendas na
fila transformaria 200 vendas boas em rejeitadas definitivas, cada uma precisando ser
resgatada à mão. Em vez disso o PDV pausa a fila, alerta, e **ao corrigir a configuração tudo
retoma sozinho**.

**Consequência prática para o ERP:** se você mudar um erro de ambiente para a faixa 400/422,
o PDV passará a **rejeitar vendas legítimas**. Foi por isso que `?pdv=` faltando mudou de 400
para 403.

### Política de reenvio

| | |
|---|---|
| Intervalo | cron a cada 2 minutos |
| Teto | **20 tentativas** por venda; depois é rejeitada |
| Erros terminais | não são reenviados automaticamente |
| Pausa por ambiente | TTL de 10 min, ou liberação imediata ao salvar configuração |

Antes da v7 o PDV tratava todo `>= 400` como reenviável e **não tinha teto** — martelava a
API indefinidamente. Corrigido.

---

## 6. Idempotência e `product_id` null

### O `uuid` é imutável

Gerado na **criação** da venda e persistido. Em particular, **não muda** quando uma venda
feita em contingência é replicada para o banco central (a replicação atribui um id novo).

Isso corrige um furo da versão anterior: o uuid era derivado do id local, então a mesma venda
podia chegar ao ERP com dois uuids diferentes — exatamente no caso em que a deduplicação era
necessária (resposta perdida durante uma queda).

O uuid também é **único no banco do PDV** (índice único), o que impede duas vendas
compartilharem chave e o ERP deduplicar vendas legítimas.

### `product_id` null

Acontece quando o produto foi vendido **antes da primeira carga que o trouxe** ao PDV. Raro,
mas concentrado em produtos recém-cadastrados.

Por isso o PDV manda `codigo` (sempre) e `codigo_barras` (quando conhecido): **resolva o
produto pelo código quando `product_id` vier null.** Sem isso, o item não recebe baixa de
estoque — e, como as duplicatas passaram a ser ignoradas, essa baixa nunca aconteceria.

---

## 7. `POST /fechamentos`

Enviado ao fechar o caixa. Payload é o snapshot completo da sessão, gerado pelo PDV.

| | |
|---|---|
| Idempotência | campo `uuid` no corpo. **UUID v4 aleatório, gerado na abertura da sessão e imutável** — inclusive quando a sessão é replicada para o central, que lhe dá um id novo |
| `vendas[].id_local` | id da venda no PDV de origem |
| `vendas[].numero_pedido_erp` | inteiro quando o valor é todo dígito (ver §4) |
| Duplicata | `200` com `data: {numero_fechamento, id, uuid}` — shape atual serve |
| Retry | mesmo modelo das vendas, **sem teto** neste caminho (contador `tentativas_envio` é informativo) |

O PDV lê `data.numero_fechamento` → `data.numero` → `data.id`.

### O `uuid` do fechamento deixou de ser derivado do id

Até a Fase 8 o uuid saía de `sha256(pdv_id + id da sessão)`, e o id vem do banco que
estiver primário no momento do envio. Isso produzia **dois defeitos opostos**, ambos do lado
de vocês:

| Sintoma no ERP | Como acontecia |
|---|---|
| **Fechamento duplicado** | Caixa fechado durante uma queda do central e transmitido; a resposta se perdeu. Na volta, a sessão é replicada com id novo, o central recalcula o uuid e reenvia — o mesmo fechamento chega com outra chave, e a deduplicação não tem como casar |
| **Fechamento sumido, sem erro** | Um PDV que já operou isolado tem sessões locais 1..13; o central aloca ids na mesma faixa. Sessão central 5 do mesmo PDV gerava o uuid **idêntico** ao da antiga sessão local 5, já enviada. O ERP respondia 200 com o fechamento original, o PDV marcava como enviado, e o novo nunca existia |

Agora o uuid nasce com a sessão, é aleatório e viaja junto com a linha na replicação. É o
mesmo tratamento que `vendas.uuid` recebeu na rodada 3, pelo mesmo motivo.

⚠️ **Fechamentos já transmitidos não mudam de chave.** O backfill preencheu as sessões
existentes com a fórmula antiga — exatamente o valor que vocês já receberam. Só sessões
abertas a partir da Fase 8 usam uuid aleatório.

---

## 8. Levantamento da frota

Antes de subir mudanças que liberem envios retidos em massa, vale medir o volume. Cada PDV
tem banco próprio, então **rode em cada máquina**:

```bash
php /var/www/pdv/sync/levantamento.php          # legível
php /var/www/pdv/sync/levantamento.php --json   # para agregar
```

Reporta: vendas retidas, valor retido, data da mais antiga, rejeitadas, uuid duplicado
(nunca deveria existir) e se o envio está pausado.

Equivalente em SQL, se preferir consultar direto:

```sql
SELECT COUNT(*) AS retidas, COALESCE(SUM(valor_total),0) AS valor_retido,
       MIN(criado_em) AS mais_antiga, MAX(criado_em) AS mais_recente
  FROM vendas
 WHERE enviado_erp = 0 AND status NOT IN ('cancelada','rejeitada');
-- Em bancos anteriores ao schema 8: WHERE status = 'pendente'
```

---

## 9. Resumo do que não fazer

| 🚫 | Porque |
|---|---|
| Responder 4xx em duplicata | O PDV para de reenviar sem gravar o número; o registro fica órfão de referência |
| Amarrar `?pdv=` ao token | Quebra o multi-terminal |
| Mover erro de ambiente para 400/422 | O PDV passa a rejeitar vendas legítimas |
| Zero-padear `numero` | O PDV converte para int no fechamento; o casamento falha |
| Reformatar números já emitidos | Quebra a referência local |
| Ignorar `codigo` quando `product_id` é null | Vaza estoque de forma permanente |
| Ativar `/cupom-fiscal` sem contrato | 404 em rota de venda pausa fila; no cupom está contido, mas o contrato precisa existir |

---

## 10. Histórico das decisões

| Rodada | Assunto |
|---|---|
| 1 | Contrato inicial: `uuid` em campo dedicado, 200 na duplicata, token de empresa, ignorar payload repetido |
| 2 | ERP levantou: terminais cadastrados, falha permanente vs temporária, token em `pdvs`, `product_id` null, limpeza retroativa, formato de `numero`, shape do fechamento |
| 3 | ERP levantou: XML (não existe no PDV), recuperabilidade de `rejeitada`, unicidade de `PDV_ID` |
| Final | ERP entregou B1, opção A e resolução por código; PDV entregou a classificação de falhas, `uuid` persistido e `codigo`/EAN |
| Conferência | ERP auditou este contrato contra o próprio código (`PdvController`, `AuthenticateApiToken`, `Api\PdvFechamentoController`, `routes/api.php`, migrations) e confirmou os 13 itens implementados. Único ajuste: a validação de `?pdv=` no `/carga` já existia — a seção §3 foi corrigida |
