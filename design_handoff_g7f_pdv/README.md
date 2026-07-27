# Handoff: G7F PDV — Novo layout de frente de caixa (Opção "Split moderno")

## Overview
Redesign da tela principal do PDV (frente de caixa) do sistema **G7F PDV**, inspirado no fluxo do PDV Arius. O layout escolhido é o **"Split moderno"**: área de lançamento de itens à esquerda e cupom corrente (lista de itens + total + pagamento) à direita. Inclui um menu overlay com 18 funções e o conjunto completo de modais do fluxo de PDV.

## About the Design Files
Os arquivos deste pacote são **referências de design criadas em HTML** — um protótipo funcional que demonstra aparência e comportamento pretendidos, **não código de produção para copiar diretamente**. A tarefa é **recriar este design no ambiente do codebase de destino** (React, Vue, Delphi/VCL, WPF, Electron, etc.) usando os padrões e bibliotecas já estabelecidos do projeto — ou, se ainda não existir ambiente, escolher o framework mais apropriado e implementar lá.

O arquivo `G7F PDV.dc.html` contém DUAS variações lado a lado. **Implementar somente a Opção 1b ("Split moderno")** — a que tem `id="1b"` e `data-screen-label="PDV Opção B"`. A Opção 1a serve apenas como referência histórica e deve ser ignorada. Os overlays (menu, modais, toast) são compartilhados e fazem parte do escopo.

## Fidelity
**High-fidelity (hifi)**: cores, tipografia, espaçamentos e interações são finais. Recriar a UI com fidelidade de pixel usando os componentes do codebase.

## Screens / Views

### Tela principal — PDV (1366×768, desktop full-screen)
Estrutura vertical: barra superior (56px) + corpo em grid de 2 colunas (`1fr 440px`).

#### Barra superior (56px, fundo `#0E2C57`)
- Logo: quadrado 32×32, fundo `#F6B93B`, radius 8px, texto "G7" `#0E2C57` bold 13px.
- Nome: "G7F PDV" 16px/700 branco, com "PDV" em `#F6B93B`.
- Divisor vertical 1×24px `rgba(255,255,255,.15)`.
- Info: "PDV 001 · Operador **Caixa 01**" 13px `#9FB6D6` (bold em branco).
- Status do caixa (direita): bolinha 8px + texto 13px/600 — aberto: verde `#4ADE80`/texto `#7DDBA9`; fechado: vermelho `#F87171`/texto `#F5A9A0`.
- Botão **Menu**: "☰ Menu F2", fundo `rgba(255,255,255,.1)`, borda `1px rgba(255,255,255,.2)`, radius 8px, padding 9×14, 13px/600 branco; hover fundo `rgba(255,255,255,.2)`. Badge "F2" em mono 11px sobre `rgba(255,255,255,.15)`.

#### Coluna esquerda — lançamento (padding 22×24, gap 16)
1. **Campo código do produto** (foco inicial da tela): label uppercase 12px/600 `#5B6B7E` letter-spacing .6px; input 64px de altura, fundo branco, **borda 2px `#16407C`**, radius 12px, fonte mono 22px `#0E2C57`. Placeholder: "Digite o código e pressione Enter (ex.: 1001 · 3*1002)".
2. **Card do último item lançado**: fundo branco, borda `1px #D6DEE8`, radius 12px, padding 20×22.
   - Label "DESCRIÇÃO" + nome do produto 32px/700 `#0E2C57` (mín. 42px de altura; "—" quando vazio).
   - Grid 3 colunas (gap 14) de mini-cards radius 10, padding 12×16:
     - "Quantidade / Kg" — fundo `#F4F6F9`, valor mono 26px/600 `#33445A`
     - "Preço Unit. / Kg" — fundo `#F4F6F9`, idem
     - "Valor / R$" — fundo `#EAF1FA`, valor mono 26px/**700** `#16407C` (destaque)
3. **Atalhos rápidos**: grid 4 colunas (gap 12) de botões brancos, borda `1px #D6DEE8`, radius 10, padding 14×10, label 13px/600 `#33445A` + tecla mono 11px `#9AA8BA` embaixo. Hover: borda e texto `#16407C` (Cancelar item: `#C0392B`). Botões: Consulta preço (F3), Cancelar item (F9), CPF cliente (F11), Calculadora (F12).
4. Rodapé da coluna: "ECF: **001** · STATUS: **LIVRE — CAIXA ABERTO / CAIXA FECHADO**" 12px `#7A8AA0`/`#33445A`.

#### Coluna direita — cupom (440px, fundo branco, borda esquerda `1px #D6DEE8`)
- Header (padding 16×20, borda inferior `#EEF2F7`): "Cupom atual" 14px/700 `#0E2C57`; à direita "{N itens} · {CPF ou "Não informado"}" 12px `#7A8AA0`.
- Lista rolável de itens; cada linha (padding 10×20, borda inferior `#F4F6F9`, animação fadeUp .2s):
  - Seq mono 12px `#9AA8BA` (formato 001, largura 26px)
  - Nome 14px/600 `#33445A` + subtítulo "qtd × preço" mono 12px `#7A8AA0`
  - Subtotal mono 15px/600 `#0E2C57`
- Vazio: "Cupom vazio" centrado 14px `#9AA8BA`.
- Rodapé (fundo `#F9FAFC`, borda superior `#D6DEE8`, padding 16×20):
  - "TOTAL R$" 13px/600 uppercase `#5B6B7E` × valor mono 38px/700 `#0E2C57`
  - Botão **"Pagamento · F4"**: fundo `#1F8A5B`, hover `#166B46`, branco 17px/700, radius 10, padding 16.

### Menu overlay (F2)
- Backdrop `rgba(10,24,44,.55)`, fadeIn .15s; clique fora fecha.
- Painel 880px, branco, radius 16, padding 26×28, sombra `0 30px 80px rgba(0,0,0,.35)`, fadeUp .18s.
- Título "Menu de funções" 20px/700 + botão ✕ (34px, fundo `#F4F6F9`, hover `#E2E8F0`).
- Grid 3 colunas (gap 10) de botões: fundo `#F9FAFC`, borda `#E2E8F0`, radius 10, padding 14×16, label 14px/600 `#33445A` à esquerda + badge da tecla (mono 11px `#9AA8BA`, fundo branco, borda `#E2E8F0`) à direita. Hover: borda `#16407C`, fundo `#EAF1FA`, texto `#16407C`.
- 18 itens: Abrir caixa (F5), Fechar caixa (F6), Pagamento (F4), Consulta de preço (F3), Consultar produto, Cancelar item (F9), Cancelar cupom (F10), Sangria (F7), Suprimento (F8), Identificar cliente (F11), Último cupom, Reimprimir cupom, Calculadora (F12), Desconto, Troca / Devolução, Relatório de vendas, Abrir gaveta, Atalhos de teclado (F1).

### Modais (padrão compartilhado)
Backdrop igual ao menu (z acima). Painel 520px (max 92vw, max-height 86vh com scroll), branco, radius 16, mesma sombra/animação. Header: título 18px/700 `#0E2C57` + ✕, borda inferior `#EEF2F7`, padding 20×24. Corpo: padding 22×24, coluna com gap 16.

1. **Pagamento (F4)** — bloqueado se cupom vazio (toast).
   - Faixa total: fundo `#0E2C57`, radius 10; "Total a pagar" 13px `#9FB6D6` + valor mono 30px/700 branco.
   - Seletor de método: 3 botões (Dinheiro / Cartão / PIX), radius 10, 14px/700. Selecionado: borda 2px `#16407C`, fundo `#EAF1FA`, texto `#16407C`; inativo: borda `#E2E8F0`, branco, texto `#5B6B7E`.
   - Dinheiro: input "Valor recebido R$" (52px, mono 22px, alinhado à direita) + linha Troco (verde `#1F8A5B` se ≥ 0, vermelho `#C0392B` se insuficiente).
   - PIX: placeholder de QR Code + "Aguardando confirmação do cliente…".
   - Cartão: "Insira ou aproxime o cartão na maquininha. Aguardando autorização…".
   - Botão "Finalizar venda" verde `#1F8A5B`/hover `#166B46`. Valida recebido ≥ total no dinheiro.
2. **Abrir caixa (F5)** — input de fundo de troco + botão "Abrir caixa" azul `#16407C`/hover `#0E2C57`. Zera contadores da sessão.
3. **Fechar caixa (F6)** — tabela-resumo (Fundo de troco, Vendas da sessão em verde, Suprimentos, Sangrias em vermelho com "−", Saldo em gaveta em bold sobre `#F9FAFC`) + botão "Confirmar fechamento" vermelho `#C0392B`/hover `#96281C`. Limpa cupom e fecha caixa.
4. **Sangria (F7) / Suprimento (F8)** — input valor (mono, à direita) + input motivo + "Confirmar" azul. Valida valor > 0.
5. **Cancelar item (F9)** — lista dos itens do cupom como botões (seq + nome + subtotal + ✕ vermelho); hover borda `#C0392B` fundo `#FDEEEC`; clique remove o item e mostra toast.
6. **Cancelar cupom (F10)** — confirmação com contagem de itens e total; botões "Voltar" (cinza) e "Cancelar cupom" (vermelho).
7. **Consulta de preço / produto (F3)** — input de busca (código ou nome, filtro em tempo real) + lista de resultados (código mono + nome + preço mono 15px/700 `#16407C`). Sem busca, mostra os 6 primeiros do catálogo.
8. **Identificar cliente / CPF (F11)** — input centralizado mono 22px placeholder "000.000.000-00"; botões "Sem CPF" (cinza) e "Confirmar" (azul). CPF aparece no header do cupom.
9. **Atalhos de teclado (F1)** — lista de 14 linhas (label + badge da tecla mono 12px/700 `#16407C` sobre `#EAF1FA`): F1–F12, ESC (fechar janela), ENTER (lançar item).
10. **Calculadora (F12)** — display escuro `#0E2C57` mono 30px alinhado à direita + teclado grid 4 colunas (teclas 56px, radius 10): dígitos brancos, operadores `#F4F6F9`, C vermelho sobre `#FDEEEC`, "=" azul `#16407C` texto branco. Suporta vírgula decimal.
11. **Último cupom / Reimprimir** — lista dos itens da última venda (estilo recibo, mono, borda tracejada), linha TOTAL bold, botão "Reimprimir cupom" azul. Vazio: "Nenhuma venda finalizada nesta sessão."
12. **Info genérico** — texto centrado + botão "OK" azul (usado por Desconto, Troca/Devolução, Relatório de vendas — fluxos demonstrativos).

### Toast
Fixo no rodapé central: fundo `#0E2C57`, branco 14px/600, radius 10, padding 13×22, sombra `0 10px 30px rgba(0,0,0,.3)`, fadeUp .2s, auto-dismiss em 2,6s. Usado para: caixa aberto/fechado, item cancelado, venda finalizada, produto não encontrado, validações, gaveta aberta, reimpressão.

## Interactions & Behavior
- **Lançar item**: digitar código + Enter no campo principal. Formatos: `1001` (qtd 1) ou `3*1001` / `2,5*1008` (qtd*código; aceita `x` ou `*`). Também aceita busca por nome. Produto não encontrado → toast. Caixa fechado → toast "Abra o caixa antes de lançar itens (F5)".
- **Teclado global**: F1 atalhos · F2 alterna menu · F3 consulta · F4 pagamento · F5 abrir caixa · F6 fechar caixa · F7 sangria · F8 suprimento · F9 cancelar item · F10 cancelar cupom · F11 CPF · F12 calculadora · ESC fecha qualquer overlay. (`preventDefault` nas F-keys.)
- Abrir um modal fecha o menu; apenas um overlay por vez.
- Clique no backdrop fecha; clique no painel não propaga.
- Finalizar venda: guarda a venda como "último cupom", soma ao total vendido da sessão, limpa cupom/CPF, toast de confirmação.
- Animações: overlays fadeIn .15s + painel fadeUp .18s (translateY 10px→0); linhas de item fadeUp .2s.
- Estados hover documentados por componente acima; foco de inputs: outline `2px #16407C`.

## State Management
- `caixaAberto: boolean` — bloqueia lançamento quando fechado; muda status na barra e no rodapé.
- `items: {seq, codigo, nome, qtd, preco, sub}[]` + `seq` incremental (exibido como 001, 002…).
- `input` (campo de código), `modal: string|null`, `menu: boolean`.
- Pagamento: `metodo: 'dinheiro'|'cartao'|'pix'`, `recebido` (troco = recebido − total).
- Sessão de caixa: `fundo`, `vendido`, `sangrias`, `suprimentos` (saldo em gaveta = fundo + vendido + suprimentos − sangrias).
- `cpf: string|null`, `ultimaVenda: {items, total}|null`, `toast: string|null` (timeout 2,6s).
- Dados: catálogo de produtos mockado no protótipo — em produção, buscar do backend/ERP; formato monetário pt-BR (vírgula decimal).

## Design Tokens
Cores:
- Azul-marinho (primário escuro): `#0E2C57` — barras, totais, display
- Azul (primário): `#16407C` — ações, seleção, foco; hover `#0E2C57`
- Azul claro (fundo de destaque): `#EAF1FA`; borda `#B9CCE4`
- Âmbar (acento da marca): `#F6B93B`; texto sobre âmbar `#4A3403`
- Verde (confirmar/pagamento): `#1F8A5B`, hover `#166B46`; status claro `#4ADE80`/`#7DDBA9`
- Vermelho (destrutivo): `#C0392B`, hover `#96281C`; fundo `#FDEEEC`; borda `#E7C4C0`; status claro `#F87171`/`#F5A9A0`
- Fundo da página: `#F4F6F9`; superfície: `#FFFFFF`; superfície alternativa: `#F9FAFC`
- Bordas: `#D6DEE8` (forte), `#E2E8F0` (média), `#EEF2F7` (sutil)
- Texto: `#0E2C57` (título), `#33445A` (corpo), `#5B6B7E` (label), `#7A8AA0`/`#9AA8BA` (muted), `#9FB6D6` (sobre escuro)

Tipografia:
- UI: **IBM Plex Sans** (400/500/600/700)
- Numérico/código: **IBM Plex Mono** (500/600/700) — todos os valores monetários, códigos, teclas
- Escala: 11–13px labels/badges · 14–15px corpo · 16–22px inputs · 26–32px valores do item · 38px total do cupom
- Labels uppercase: 12px/600, letter-spacing .5–.6px

Espaçamento: gaps 8/10/12/14/16; paddings de painel 16–28px.
Radius: 8 (botões pequenos) · 10 (botões/cards) · 12 (inputs/cards grandes) · 16 (modais).
Sombras: modal `0 30px 80px rgba(0,0,0,.35)` · toast `0 10px 30px rgba(0,0,0,.3)`.
Backdrop: `rgba(10,24,44,.55)`.

## Assets
- Fontes: Google Fonts — IBM Plex Sans + IBM Plex Mono.
- Logo "G7" é placeholder (quadrado âmbar com texto) — substituir pelo logo real do G7F.
- QR Code do PIX é placeholder CSS — em produção, gerar QR real do PSP.
- Nenhuma imagem externa.

## Files
- `G7F PDV.dc.html` — protótipo HTML funcional com as duas variações. **Implementar a Opção 1b** (`data-screen-label="PDV Opção B"`) + menu overlay, modais e toast (compartilhados). A lógica de estado está na classe `Component` no final do arquivo e serve de referência de comportamento.
