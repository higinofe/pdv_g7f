# Respostas do PDV às perguntas do ERP (v7)

**Data:** 2026-07-29
**De:** equipe do PDV
**Para:** equipe do ERP (G7F / B7F)
**Referência:** `docs/CONTRATO-ERP-v7.md`

---

## Resumo executivo

Concordamos com a crítica do item 2: **o retry infinito é bug nosso, não de vocês**, e vamos
implementar caminho de falha terminal. Também aceitamos a proposta do item 4 (enviar o
código do item) — é a correção da causa, e temos cobertura de 100% para isso.

Duas coisas mudam em relação ao documento anterior:

1. **B4 (ignorar reenvio) passou a ter pré-requisito.** Do jeito que está hoje, o reenvio
   às vezes *conserta* acidentalmente a baixa de estoque que o primeiro pedido não fez. Se
   B4 entrar antes da resolução por código, ele **transforma um problema de duplicidade em
   vazamento de estoque**. Ver item 4 abaixo — isso muda a ordem de implantação.
2. **Padronizar `numero` como zero-padded quebraria o fechamento.** Encontramos uma
   conversão para inteiro no nosso lado que destrói o zero-padding no caminho de volta. Ver
   item 6.

---

## 1. Terminais precisam estar cadastrados? E `pdvs.nome` varchar(30)

**Nossa preferência: cadastro explícito obrigatório, com a falha acontecendo no momento da
CONFIGURAÇÃO e não no momento da venda.**

Avaliação das três opções que vocês propuseram:

| Opção | Nossa avaliação |
|---|---|
| 400 na venda | Ruim, mas **deixa de ser fatal** depois do item 2 (vira falha terminal, não retry infinito) |
| Criar o PDV automaticamente | **Não recomendamos.** O `PDV_NOME` é editável na tela de configuração do PDV; um erro de digitação criaria PDVs-fantasma no cadastro de vocês, silenciosamente |
| Aceitar e atribuir ao PDV do token | **Não recomendamos.** Atribui a venda ao PDV errado de forma silenciosa; corrompe relatório por terminal, que é justamente o motivo de existir o `?pdv=` |

**O caminho que resolve de verdade:** validar o `?pdv=` também no `GET /carga`.

O PDV já usa `/carga` como teste de conexão (`ErpClient::testarConexao`, com
`atualizado_apos=2099-01-01` para a resposta voltar enxuta). Se um `?pdv=` desconhecido
retornar erro identificável **nesse** endpoint, o operador descobre na hora em que salva a
configuração — antes de vender qualquer coisa. É de longe o melhor lugar para essa falha
aparecer.

Pedido concreto: erro com **código identificável** (não só texto), algo como
`{"error": "pdv_nao_cadastrado", "message": "..."}`, para podermos mostrar mensagem
específica na tela de configuração em vez de um genérico "erro na API".

**Sobre varchar(30):** cabe. Nossos nomes hoje seguem o padrão `pdv_01` (6 caracteres). Mas
**não havia validação de tamanho** no PDV — vamos adicionar limite de 30 na tela de
configuração para ninguém salvar um nome que vocês truncariam. Obrigado por avisar.

---

## 2. Falha permanente vs. temporária — vocês estão certos

Aceitamos integralmente. O retry a cada 2 minutos sem teto é problema nosso: vocês não têm
como *não* retornar 422 em payload inválido, e nunca deveríamos ter tratado todo `>= 400`
como falha reenviável.

**Faixa que vamos tratar como DEFINITIVA (não reenvia):**

```
400, 401, 403, 404, 409, 422  →  e qualquer outro 4xx
```

**Faixa que continua reenviável:**

```
0 (falha de rede/cURL), 408, 425, 429, e toda a faixa 5xx
```

Ou seja: **4xx é terminal, exceto 408/425/429; 5xx e falha de rede são temporários.**

Observação sobre o 409: mesmo tratando-o como terminal, **mantemos o pedido de B1** (200 com
o pedido original na duplicata). Motivo: com 409 nós paramos de reenviar, mas ficamos sem o
`numero_pedido_erp` da venda — o registro local fica órfão de referência. Com 200 + pedido
original, o reenvio *conserta* o estado local. B1 continua sendo a melhor resposta; o
tratamento de 409 é só a nossa rede de segurança.

**O que implementamos do nosso lado:**

- status `rejeitada` na venda, com o erro e o código HTTP gravados
- alerta visível para o operador/gerente (venda que nunca chegou ao ERP não pode ficar
  silenciosa)
- teto de tentativas também para os erros temporários, como backstop

---

## 3. Token na tabela `pdvs` vs. token de empresa

**Preferimos um token de empresa de verdade, desacoplado do terminal.** Não é bloqueante,
mas o risco que vocês mesmos apontaram é real e vale resolver na origem:

- desativar o registro do PDV central **para a loja inteira**
- troca de hardware do central (defeito, upgrade) exige reemitir token
- conceitualmente o token passa a autenticar o *subsistema PDV da loja*, não uma máquina

Se preferirem manter em `pdvs` por ora, aceitamos — desde que fique documentado no lado de
vocês que **o registro do PDV central não pode ser desativado**, e de preferência com alguma
proteção contra isso na interface. A gente registra a mesma advertência no nosso manual de
instalação.

---

## 4. `product_id` null → vazamento de estoque. Excelente achado.

**Aceitamos a proposta: vamos enviar o código do item.** É a correção da causa, e a cobertura
é total.

**Medição no banco de uma instalação real (hoje):**

| Métrica | Valor |
|---|---|
| Itens de venda no total | 24 |
| Itens com `product_id` null | **0 (0,0%)** |
| Produtos no catálogo sem `erp_id` | **0 de 19** |
| Itens com `produto_codigo` preenchido | **100%** |

Ou seja: **hoje, nesta instalação, não acontece.** Não conseguimos dar uma frequência
confiável porque depende de um cenário específico, e não de uma taxa constante.

**Quando acontece:** o PDV resolve `product_id` a partir do cache local de produtos. O valor
vem null quando o item foi vendido **antes da primeira carga que trouxe aquele produto** —
produto recém-cadastrado no ERP e vendido antes do PDV sincronizar. Depois de qualquer carga
bem-sucedida, o campo se resolve. Logo: raro, mas concentrado justamente nos produtos novos,
que costumam ser os de maior interesse comercial.

**O que vamos passar a enviar em cada item:**

```json
{
  "product_id": null,
  "codigo": "115420",
  "codigo_barras": "7898909755380",
  "descricao": "PAO ITALIANO",
  "quantidade": 1,
  "preco_unitario": 10.00,
  "desconto": 0
}
```

`produto_codigo` é **NOT NULL** na nossa tabela de itens, então `codigo` vem sempre — em
100% dos itens, inclusive nos históricos. `codigo_barras` é opcional (pode vir null para
item sem EAN cadastrado).

### ⚠️ Isso muda a ordem de implantação de B4

Situação atual, sem querer, é auto-corretiva: quando o primeiro pedido tem `product_id` null
e não dá baixa, o **reenvio** às vezes cria um segundo pedido já com `product_id` resolvido
(porque houve carga no intervalo) — e esse segundo dá a baixa. É duplicidade de pedido, mas o
estoque acaba certo.

**Se B4 (ignorar o reenvio) entrar antes da resolução por código, esse conserto acidental
deixa de existir e a baixa nunca acontece.** O problema deixa de ser duplicidade e passa a
ser vazamento permanente de estoque — exatamente o que vocês descreveram.

**Pedido:** implantem a resolução por `codigo`/EAN **antes ou junto** de B4, nunca depois.
Nós enviaremos `codigo` na mesma leva de B3, então dá para casar.

---

## 5. Limpeza retroativa — qual pedido manter

**(a) Manter o ÚLTIMO de cada UUID.** Não é preferência estética; é o que casa com o dado
local:

O PDV só grava `numero_pedido_erp` quando **recebe** uma resposta de sucesso. No cenário que
gerou a duplicata, a resposta da primeira tentativa **se perdeu** — foi por isso que ele
reenviou. Portanto:

```
tentativa 1 → ERP cria #100, resposta perdida → PDV não gravou nada
tentativa 2 → ERP cria #101, resposta recebida → PDV gravou numero_pedido_erp = 101
```

O PDV referencia localmente o **último** pedido criado. Se vocês mantiverem o primeiro
(#100) e cancelarem o #101, toda referência local fica apontando para pedido cancelado.

Há um segundo argumento na mesma direção: o último pedido tende a ser o **mais completo**,
porque é o que tem mais chance de ter `product_id` resolvido (item 4) e, portanto, a baixa
de estoque correta.

**(b) Relatório: não precisamos, se vocês mantiverem o último.** A referência local
permanece válida e não há nada para corrigir do nosso lado.

**Se optarem por manter o primeiro** (por alguma razão contábil que a gente não enxerga daqui,
tipo numeração fiscal já escriturada), então **sim, precisamos** de um relatório no formato:

```
uuid, numero_mantido, numeros_cancelados[]
```

Com isso corrigimos `numero_pedido_erp` em massa no banco de cada PDV. Nesse caso avisem, que
a gente prepara o script de correção.

Sobre o estorno em si (estoque e financeiro): concordamos que não é DELETE e que remover sem
estornar corromperia estoque e caixa. Isso é inteiramente do lado de vocês — só sinalizamos
que **o PDV não tem nenhuma informação de estoque ou financeiro** que possa ajudar na
reconciliação. Nosso dado é a venda e o UUID.

---

## 6. Formato do `numero` — cuidado, aqui tem uma armadilha nossa

**Resposta curta: aceitamos qualquer string, e recomendamos NÃO zero-padear.**

**O motivo é um problema no nosso código que vocês não tinham como ver.** Ao montar o
payload de fechamento, o PDV converte `numero_pedido_erp` para **inteiro quando o valor é
todo dígito** (`app/Models/Caixa.php`, linha 185):

```php
if ($numeroPedido !== null && ctype_digit((string) $numeroPedido)) {
    $numeroPedido = (int) $numeroPedido;
}
```

O comentário no código diz que isso existe porque *"o ERP costuma esperar tipo inteiro nessa
coluna"*. Consequência prática:

```
ERP devolve "000123"  →  PDV grava "000123"  →  no fechamento envia 123 (inteiro)
```

**O zero-padding é destruído no caminho de volta.** Se vocês padronizarem em zero-padded e o
`/fechamentos` casar `vendas[].numero_pedido_erp` por string, o casamento falha em todo
pedido.

Só existem duas saídas coerentes — precisamos escolher **uma**:

| Opção | O que muda |
|---|---|
| **A (recomendada)** — `numero` como string numérica simples (`"123"`) | Nada. Nosso código atual funciona, e padding é aplicado só na impressão do cupom, que é onde ele importa |
| **B** — zero-padded de 6 dígitos (`"000123"`) | Nós removemos a conversão para int, e vocês passam a aceitar `vendas[].numero_pedido_erp` como **string** no `/fechamentos` |

Preferimos **A**: zero-padding é preocupação de apresentação, e resolvemos isso na renderização
do cupom sem envolver o contrato. Também evita a ambiguidade de `"000123"` e `"123"` serem o
mesmo pedido.

**Pedido adicional, independente da escolha:** **não reformatem números já emitidos.** O PDV
guardou o valor como string e usa para referência; mudar o formato retroativamente quebraria
o vínculo dos pedidos existentes.

---

## 7. Resposta duplicada do `/fechamentos`

**Serve como está.** O PDV já lê nessa ordem:

```
data.numero_fechamento  →  data.numero  →  data.id
```

Então o shape atual (`{numero_fechamento, id, uuid}`) funciona sem alteração nenhuma.

`duplicado: true` é **bem-vindo mas opcional** — usamos só para log. Uniformizar o shape entre
`/venda` e `/fechamentos` seria bom de manutenção, mas não é requisito nosso e não vale
prioridade.

---

## 8. Sobre a proposta de sequenciamento

Concordamos: implantar **B1 / B3 / B4 no `/venda`** e o ajuste de numeração enquanto as
respostas de 1–3 não chegam, deixando **B2 para depois do middleware**, faz sentido. Com uma
emenda e uma observação:

**Emenda — B4 tem pré-requisito.** Como detalhado no item 4, B4 sozinho converte duplicidade
em vazamento de estoque. A resolução por `codigo`/EAN precisa entrar **antes ou junto**. Nós
enviaremos `codigo` junto com B3, então a janela é sincronizável.

**Observação — B2 não bloqueia vocês, mas bloqueia a arquitetura.** Enquanto o token estiver
amarrado ao PDV, a regra "só o central fala com a API" não funciona, e os terminais precisam
continuar falando com a API cada um por si. Isso não impede nada do que está listado acima;
só mantém a arquitetura antiga em produção. Sem pressa no middleware, mas é o item que
destrava o resto.

---

## 9. Resumo do que o PDV vai implementar

| # | Mudança | Motivo |
|---|---|---|
| 1 | Caminho de **falha terminal** (4xx exceto 408/425/429), com status `rejeitada`, erro gravado e alerta | item 2 — bug nosso |
| 2 | Teto de tentativas também para erros temporários | item 2 — backstop |
| 3 | Enviar `codigo` e `codigo_barras` em cada item | item 4 — resolve a causa do vazamento |
| 4 | `uuid` gerado na criação da venda, persistido, enviado em campo dedicado | B3 |
| 5 | Parar de escrever UUID em `observacoes` | B3 |
| 6 | Validar `PDV_NOME` com limite de 30 caracteres | item 1 |
| 7 | Avisar quando `PDV_ID` estiver no default (`001`), que ameaça a unicidade do UUID | prevenção |
| 8 | Remover a conversão para int de `numero_pedido_erp` — **somente se** a escolha do item 6 for a opção B | item 6 |

## 10. O que ainda precisamos de vocês

| # | Pendência | Criticidade |
|---|---|---|
| 1 | Confirmar **200 + pedido original** na duplicata (B1) | 🔴 |
| 2 | Decidir item 6: **opção A** (string simples, recomendada) ou **B** (zero-padded) | 🔴 antes de mexerem na numeração |
| 3 | Garantir que a resolução por `codigo`/EAN entre **antes ou junto** de B4 | 🔴 senão vaza estoque |
| 4 | Validar `?pdv=` também no `GET /carga`, com código de erro identificável | 🟡 melhora muito o diagnóstico |
| 5 | Decidir item 5(a): manter o **último** (recomendado) ou o primeiro de cada UUID | 🟡 define se precisamos de relatório |
| 6 | Token de empresa desacoplado de `pdvs` | 🟡 destrava a arquitetura multi-terminal |
