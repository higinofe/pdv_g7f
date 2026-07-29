<?php
require __DIR__ . '/../app/bootstrap.php';

use App\Helpers\Auth;
use App\Helpers\Env;
use App\Models\Caixa;

$logado   = Auth::logado();
$operador = Auth::operador();
$pdvNome  = Env::get('PDV_NOME', 'PDV');
$pdvId    = Env::get('PDV_ID', '001');
$ehAdmin  = $logado && (($operador['perfil'] ?? '') === 'admin');

// Estado do caixa SEMPRE consultado no BD, independente da sessão do operador.
// Quem fecha o caixa é só caixa_fechar.php — qualquer outra situação (sessão
// PHP expirada, hard reload, troca de operador via Ctrl+R) NÃO pode fazer um
// caixa que continua "aberta" no banco parecer fechado pra quem está olhando.
$sessaoCaixa = Caixa::sessaoAberta((string) $pdvId);
$caixaAberto = $sessaoCaixa !== null;

// Estado do app:
//  - splash: ninguém logado OU caixa fechado → slideshow com login do operador
//  - venda : logado e caixa aberto → frente de caixa
$emSplash = !$logado || !$caixaAberto;
$bodyClass = $emSplash ? 'splash-screen' : 'app';

// Cache-busting: usa o maior mtime entre os JS (muda ao redeploy ou quando
// qualquer módulo é editado — evita servir api.js/ui.js/carrinho.js antigos
// do cache enquanto app.js já foi rebuscado).
$cssVer = @filemtime(__DIR__ . '/assets/css/app.css') ?: time();
// Logo da topbar: versão própria, para trocar a arte não depender de mexer no
// CSS só para furar o cache do kiosk.
$logoVer = @filemtime(__DIR__ . '/assets/img/g7f_round_icon.png') ?: $cssVer;
$jsVer  = max(
    @filemtime(__DIR__ . '/assets/js/app.js')      ?: 0,
    @filemtime(__DIR__ . '/assets/js/api.js')      ?: 0,
    @filemtime(__DIR__ . '/assets/js/ui.js')       ?: 0,
    @filemtime(__DIR__ . '/assets/js/carrinho.js') ?: 0,
    @filemtime(__DIR__ . '/assets/js/sistema.js')  ?: 0,
) ?: time();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=no">
    <title>PDV — <?= htmlspecialchars($pdvNome) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&family=IBM+Plex+Mono:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= $cssVer ?>">
</head>
<body class="<?= $bodyClass ?>"
      data-pdv-id="<?= htmlspecialchars($pdvId) ?>"
      data-pdv-nome="<?= htmlspecialchars($pdvNome) ?>"
      data-logado="<?= $logado ? '1' : '0' ?>"
      data-caixa-aberto="<?= $caixaAberto ? '1' : '0' ?>"
      data-eh-admin="<?= $ehAdmin ? '1' : '0' ?>"
      data-em-splash="<?= $emSplash ? '1' : '0' ?>"
      data-operador='<?= $operador ? json_encode($operador, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS) : "null" ?>'>

    <?php if ($emSplash): ?>
        <!-- ============== SPLASH / SLIDESHOW (caixa fechado ou sem operador) ============== -->
        <main class="splash" id="splash">
            <div class="splash-stage">
                <div class="splash-slides" id="splash-slides">
                    <!-- slides serão injetados pelo JS -->
                </div>
                <div class="splash-progress" id="splash-progress">
                    <!-- barras de progresso (uma por slide) -->
                </div>
                <div class="splash-fallback" id="splash-fallback" hidden>
                    <h1><?= htmlspecialchars($pdvNome) ?></h1>
                    <p>Caixa <?= htmlspecialchars($pdvId) ?></p>
                </div>
            </div>

            <div class="splash-cta">
                <span class="splash-relogio" id="relogio">--:--:--</span>
                <span class="splash-msg">
                    <?= $caixaAberto
                        ? 'Caixa aberto — pressione qualquer tecla para identificar o operador'
                        : 'Pressione qualquer tecla ou toque na tela' ?>
                </span>
                <span class="splash-pdv">
                    <span class="splash-pdv-rotulo">Caixa <?= htmlspecialchars($pdvId) ?> · <?= htmlspecialchars($pdvNome) ?></span>
                    <span class="splash-estado-caixa <?= $caixaAberto ? 'aberto' : 'fechado' ?>"
                          title="<?= $caixaAberto
                              ? 'Caixa aberto em ' . htmlspecialchars($sessaoCaixa['aberto_em'] ?? '') . ' por ' . htmlspecialchars($sessaoCaixa['operador_nome'] ?? '')
                              : 'Caixa fechado — abertura requer identificação do operador' ?>">
                        <span class="splash-estado-bolinha"></span>
                        Caixa <?= $caixaAberto ? 'ABERTO' : 'FECHADO' ?>
                    </span>
                    <button type="button" class="splash-help" id="btn-ajuda" title="Ajuda (Ctrl+H)">Ajuda <span class="kbd-inline">Ctrl+H</span></button>
                    <button type="button" class="splash-sistema" id="btn-sistema" title="Reiniciar / Desligar (Ctrl+Shift+P)">⏻ Sistema <span class="kbd-inline">Ctrl+Shift+P</span></button>
                </span>
                <!-- Assinatura em LINHA PRÓPRIA da faixa (flex-basis: 100% no
                     CSS). Na primeira linha ela não caberia: em 1366px a faixa
                     já fecha em ~1360px, e entrar ali empurrava a mensagem
                     principal para duas linhas. Aqui, e não sobre a arte, porque
                     a faixa é a única região com contraste garantido em todos os
                     slides — os de caixa fechado e os institucionais. -->
                <?php include __DIR__ . '/_partials/powered_by.php'; ?>
            </div>
        </main>

        <!-- Modal: identificação do operador -->
        <div class="modal" id="modal-operador-login" hidden>
            <div class="modal-card glass">
                <header><h2>Identificação do Operador</h2><button class="btn-fechar" data-fechar>×</button></header>
                <div class="modal-body">
                    <form id="form-operador-login" autocomplete="off">
                        <label>Usuário
                            <input type="text" id="op-login-email" autocomplete="off"
                                   autocapitalize="off" spellcheck="false"
                                   data-lpignore="true" data-form-type="other" required>
                        </label>
                        <label>PIN (4 dígitos)
                            <input type="password" id="op-login-senha" inputmode="numeric" pattern="[0-9]*" maxlength="4"
                                   autocomplete="off" data-lpignore="true" data-form-type="other" required>
                        </label>
                        <button type="submit" class="btn-primario grande">Entrar</button>
                        <p class="msg-erro" id="op-login-erro"></p>
                    </form>
                </div>
            </div>
        </div>

        <!-- Modal: abrir caixa (após login com sucesso) -->
        <div class="modal" id="modal-abrir-caixa" hidden>
            <div class="modal-card glass">
                <header><h2>Abertura de Caixa</h2><button class="btn-fechar" data-fechar>×</button></header>
                <div class="modal-body">
                    <p class="hint">Olá, <strong id="ac-nome-operador">operador</strong>. Informe o valor inicial em dinheiro (fundo de troco).</p>
                    <label>Valor de abertura (R$)
                        <input type="number" id="ac-valor" step="0.01" min="0" value="0" autocomplete="off">
                    </label>
                    <label>Observação (opcional)
                        <input type="text" id="ac-obs" placeholder="Ex.: troco inicial" autocomplete="off">
                    </label>
                    <button class="btn-primario grande" id="ac-confirmar">Confirmar Abertura</button>
                </div>
            </div>
        </div>

        <?php include __DIR__ . '/_partials/modal_ajuda.php'; ?>

        <div class="toast-wrap" id="toasts"></div>
        <div class="loading" id="loading" hidden><div class="spinner"></div><p id="loading-msg">Processando…</p></div>

    <?php else: ?>
        <!-- ============== TOPBAR ============== -->
        <header class="topbar">
            <div class="tb-brand">
                <img class="tb-logo" src="/assets/img/g7f_round_icon.png?v=<?= $logoVer ?>"
                     alt="G7F" width="34" height="34" decoding="async">
                <span class="tb-nome">G7F <span class="tb-nome-ac">PDV</span></span>
            </div>
            <span class="tb-divisor"></span>
            <span class="tb-info">PDV <?= htmlspecialchars($pdvId) ?> · Operador <strong><?= htmlspecialchars($operador['nome'] ?? '') ?></strong></span>
            <span class="tb-spacer"></span>

            <!-- v6 — banner persistente quando o PDV cliente perdeu a conexão
                 com o PDV servidor. Atualizado por atualizarEstadoBanco(). -->
            <button type="button" class="db-banner" id="db-banner" hidden
                    title="Clique para abrir configurações do banco compartilhado">
                <span class="db-banner-icone">⚠</span>
                <span class="db-banner-texto">PDV servidor offline</span>
            </button>
            <!-- v7 — fila de envio ao ERP parada por erro de ambiente (token,
                 URL, PDV_NOME fora do cadastro) ou vendas recusadas pelo ERP.
                 Sem este banner, a fila para em silêncio: o operador vê só o
                 contador de pendentes subindo. Pintado por pintarErp(). -->
            <button type="button" class="db-banner" id="erp-banner" hidden
                    title="Clique para ver o motivo e as vendas afetadas">
                <span class="db-banner-icone">⚠</span>
                <span class="db-banner-texto">Envio ao ERP pausado</span>
            </button>
            <button class="sync-status" id="sync-status" type="button"
                    title="Status da conexão com o ERP — clique para reenviar pendentes">
                <span class="sync-dot"></span>
                <span class="sync-label" id="sync-label">Verificando…</span>
                <span class="sync-pendentes" id="sync-pendentes" hidden>0</span>
            </button>
            <span class="tb-status-caixa" title="Aberto em <?= htmlspecialchars($sessaoCaixa['aberto_em']) ?>">
                <span class="tb-status-bolinha"></span>Caixa aberto
            </span>
            <span class="relogio" id="relogio">--:--:--</span>
            <button type="button" class="tb-menu" id="btn-menu" title="Menu de funções (F2)">
                ☰ Menu <span class="kbd-mono">F2</span>
            </button>
        </header>

        <!-- ============== TELA DE FRENTE DE CAIXA (Split moderno) ============== -->
        <main class="pdv">
            <!-- Coluna esquerda: lançamento -->
            <section class="pdv-entrada">
                <div class="entrada-campo">
                    <label for="busca-produto">Código do produto</label>
                    <input type="text" id="busca-produto" class="entrada-input"
                           placeholder="Bipe o produto ou digite o código + ENTER · para multiplicar: digite *2 e bipe o produto" autofocus
                           autocomplete="off" inputmode="numeric">
                    <!-- Quantidade continua num campo (oculto): o lançamento
                         aceita "3*1001" no input acima; F3/consulta usa este valor. -->
                    <input type="hidden" id="qtd" value="1">
                </div>

                <!-- Card do último item lançado -->
                <div class="ultimo-card">
                    <span class="card-label">Descrição</span>
                    <div class="card-nome" id="last-nome">—</div>
                    <div class="card-mini">
                        <div class="mini">
                            <span class="mini-label">Quantidade / Kg</span>
                            <span class="mini-valor" id="last-qtd">0,00</span>
                        </div>
                        <div class="mini">
                            <span class="mini-label">Preço Unit. / Kg</span>
                            <span class="mini-valor" id="last-preco">0,00</span>
                        </div>
                        <div class="mini destaque">
                            <span class="mini-label">Valor / R$</span>
                            <span class="mini-valor" id="last-valor">0,00</span>
                        </div>
                    </div>
                </div>

                <!-- Atalhos rápidos -->
                <div class="atalhos-rapidos">
                    <button type="button" class="atalho-btn" data-menu="consulta">Consulta preço<span class="kbd-mono">F3</span></button>
                    <button type="button" class="atalho-btn danger" data-menu="cancelar-item">Cancelar item<span class="kbd-mono">F9</span></button>
                    <button type="button" class="atalho-btn" data-menu="desconto">Desconto<span class="kbd-mono">Ctrl+D</span></button>
                    <button type="button" class="atalho-btn" data-menu="atualizar-precos">Atualizar preços<span class="kbd-mono">Ctrl+U</span></button>
                    <button type="button" class="atalho-btn" data-menu="calculadora">Calculadora<span class="kbd-mono">F12</span></button>
                </div>

                <!-- O vazio entre os atalhos e o rodapé é grande em 1366×768 e
                     era só espaço morto. A assinatura mora nele, apagada, sem
                     concorrer com nada da operação. -->
                <div class="pdv-entrada-spacer">
                    <?php include __DIR__ . '/_partials/powered_by.php'; ?>
                </div>
                <div class="pdv-entrada-rodape">
                    ECF: <strong>001</strong> · STATUS: <strong>LIVRE — CAIXA ABERTO</strong>
                </div>
            </section>

            <!-- Coluna direita: cupom -->
            <aside class="pdv-cupom">
                <div class="cupom-head">
                    <span class="cupom-titulo">Cupom atual</span>
                    <span class="cupom-meta"><span id="cupom-count">0 itens</span> · <span id="cupom-cpf">Não informado</span></span>
                </div>
                <div class="cupom-lista" id="carrinho-body">
                    <div class="cupom-vazio">Cupom vazio</div>
                </div>
                <div class="cupom-rodape">
                    <div class="cupom-total-linha">
                        <span class="cupom-total-label">Total R$</span>
                        <output id="total-valor" class="cupom-total-valor">0,00</output>
                    </div>
                    <button type="button" class="btn-pagamento" data-menu="pagamento">Pagamento · F4</button>
                </div>
                <span id="total-itens" hidden>0</span>
                <span id="total-desconto" hidden>R$ 0,00</span>
                <span id="ultimo-item-desc" hidden>—</span>
            </aside>
        </main>

        <!-- ============== MODAIS ============== -->
        <div class="modal" id="modal-fechar-caixa" hidden>
            <div class="modal-card glass fechar-caixa">
                <header><h2>Fechamento de Caixa</h2><button class="btn-fechar" data-fechar>×</button></header>
                <div class="modal-body">
                    <div class="resumo-caixa" id="fc-resumo">
                        <div class="linha"><span>Abertura</span><strong id="fc-abertura">R$ 0,00</strong></div>
                        <div class="linha"><span>Vendas em dinheiro</span><strong id="fc-vd-dinheiro">R$ 0,00</strong></div>
                        <div class="linha"><span>Reforços (+)</span><strong id="fc-reforco">R$ 0,00</strong></div>
                        <div class="linha"><span>Sangrias (−)</span><strong id="fc-sangria">R$ 0,00</strong></div>
                        <div class="linha destaque"><span>Esperado em dinheiro</span><strong id="fc-esperado">R$ 0,00</strong></div>
                        <hr>
                        <div class="linha"><span>Vendas débito</span><strong id="fc-debito">R$ 0,00</strong></div>
                        <div class="linha"><span>Vendas crédito</span><strong id="fc-credito">R$ 0,00</strong></div>
                        <div class="linha"><span>Vendas PIX</span><strong id="fc-pix">R$ 0,00</strong></div>
                        <div class="linha"><span>Outras formas</span><strong id="fc-outros">R$ 0,00</strong></div>
                        <div class="linha total-fc"><span>Total faturado</span><strong id="fc-total">R$ 0,00</strong></div>
                    </div>
                    <label>Valor contado em dinheiro (R$)
                        <input type="number" id="fc-informado" step="0.01" min="0">
                    </label>
                    <div class="diferenca" id="fc-diferenca-wrap" hidden>
                        Diferença: <strong id="fc-diferenca">R$ 0,00</strong>
                    </div>
                    <label>Observação (opcional)
                        <input type="text" id="fc-obs" placeholder="Ex.: pequena diferença">
                    </label>
                    <button class="btn-primario grande" id="fc-confirmar">Confirmar Fechamento</button>
                </div>
            </div>
        </div>

        <div class="modal" id="modal-movimento" hidden>
            <div class="modal-card glass">
                <header><h2 id="mov-titulo">Sangria</h2><button class="btn-fechar" data-fechar>×</button></header>
                <div class="modal-body">
                    <p class="hint" id="mov-hint"></p>
                    <label>Valor (R$)<input type="number" id="mov-valor" step="0.01" min="0.01" autocomplete="off"></label>
                    <label>Motivo<input type="text" id="mov-motivo" placeholder="Ex.: retirada do malote" autocomplete="off"></label>
                    <button class="btn-primario grande" id="mov-confirmar">Confirmar</button>
                </div>
            </div>
        </div>

        <div class="modal" id="modal-operadores" hidden>
            <div class="modal-card glass operadores">
                <header><h2>Cadastro de Operadores</h2><button class="btn-fechar" data-fechar>×</button></header>
                <div class="modal-body">
                    <div class="operadores-layout">
                        <div class="op-lista">
                            <div class="op-toolbar">
                                <button class="btn-secundario" id="op-novo">+ Novo Operador</button>
                                <button class="btn-secundario" id="op-sync" title="Buscar operadores no ERP">⟳ Sincronizar com ERP</button>
                            </div>
                            <div class="op-tabela-wrap">
                                <table class="op-tabela">
                                    <thead><tr><th>Usuário</th><th>Nome</th><th>Perfil</th><th>Status</th><th></th></tr></thead>
                                    <tbody id="op-tabela-body"></tbody>
                                </table>
                            </div>
                        </div>
                        <form class="op-form" id="op-form" hidden>
                            <h3 id="op-form-titulo">Novo operador</h3>
                            <input type="hidden" id="op-id">
                            <label>Usuário<input type="text" id="op-usuario" required></label>
                            <label>Nome<input type="text" id="op-nome" required></label>
                            <label>Perfil
                                <select id="op-perfil">
                                    <option value="operador">Operador</option>
                                    <option value="admin">Administrador</option>
                                </select>
                            </label>
                            <label>Senha <small id="op-senha-hint">(mínimo 4 caracteres)</small>
                                <input type="password" id="op-senha" autocomplete="new-password">
                            </label>
                            <label class="check"><input type="checkbox" id="op-ativo" checked> Ativo</label>
                            <div class="row">
                                <button type="button" class="btn-secundario" id="op-cancelar">Cancelar</button>
                                <button type="submit" class="btn-primario">Salvar</button>
                            </div>
                            <p class="msg" id="op-msg"></p>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal" id="modal-consulta" hidden>
            <div class="modal-card glass">
                <header><h2>Consulta de Produto</h2><button class="btn-fechar" data-fechar>×</button></header>
                <div class="modal-body">
                    <input type="text" id="consulta-termo" placeholder="Buscar por código, EAN ou descrição..." autocomplete="off">
                    <div class="resultados" id="consulta-resultados"></div>
                </div>
            </div>
        </div>

        <div class="modal" id="modal-calc" hidden>
            <div class="modal-card glass calc">
                <header><h2>Calculadora</h2><button class="btn-fechar" data-fechar>×</button></header>
                <div class="modal-body">
                    <div class="calc-display" id="calc-display">0</div>
                    <div class="calc-keys">
                        <button data-k="C" class="op">C</button>
                        <button data-k="±" class="op">±</button>
                        <button data-k="%" class="op">%</button>
                        <button data-k="/" class="op">÷</button>
                        <button data-k="7">7</button><button data-k="8">8</button><button data-k="9">9</button>
                        <button data-k="*" class="op">×</button>
                        <button data-k="4">4</button><button data-k="5">5</button><button data-k="6">6</button>
                        <button data-k="-" class="op">−</button>
                        <button data-k="1">1</button><button data-k="2">2</button><button data-k="3">3</button>
                        <button data-k="+" class="op">+</button>
                        <button data-k="0" class="zero">0</button><button data-k=",">,</button>
                        <button data-k="=" class="igual">=</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal" id="modal-desconto" hidden>
            <div class="modal-card glass">
                <header><h2>Aplicar Desconto</h2><button class="btn-fechar" data-fechar>×</button></header>
                <div class="modal-body">
                    <label>Desconto
                        <small>Digite <strong>%</strong> para percentual (ex.: <code>10%</code>) ou o valor em reais (ex.: <code>$5</code> ou <code>5</code>).</small>
                        <input type="text" id="desc-valor" inputmode="decimal" placeholder="0"
                               autocomplete="off" data-lpignore="true">
                    </label>
                    <button class="btn-primario" id="desc-aplicar">Aplicar</button>
                </div>
            </div>
        </div>

        <div class="modal" id="modal-pagamento" hidden>
            <div class="modal-card glass pagamento">
                <header><h2>Finalizar Venda</h2><button class="btn-fechar" data-fechar>×</button></header>
                <div class="modal-body">
                    <div class="pag-resumo">
                        <div class="pag-resumo-linha">
                            <span>Subtotal</span>
                            <strong id="pag-subtotal">R$ 0,00</strong>
                        </div>
                        <div class="pag-resumo-linha pag-desc-linha">
                            <span>Desconto <small>(% ou $)</small></span>
                            <span class="pag-desc-controle">
                                <input type="text" id="pag-desconto" value="0" inputmode="decimal"
                                       autocomplete="off" data-lpignore="true" aria-label="Desconto">
                                <strong id="pag-desconto-val">− R$ 0,00</strong>
                            </span>
                        </div>
                        <div class="pag-resumo-linha pag-total-linha">
                            <span>Total a pagar</span>
                            <strong id="pag-total">R$ 0,00</strong>
                        </div>
                        <div class="pag-resumo-linha">
                            <span>Recebido</span>
                            <strong id="pag-recebido-total">R$ 0,00</strong>
                        </div>
                        <div class="pag-resumo-linha falta" id="pag-falta-wrap">
                            <span>Falta</span>
                            <strong id="pag-falta">R$ 0,00</strong>
                        </div>
                        <div class="pag-resumo-linha troco" id="pag-troco-wrap" hidden>
                            <span>Troco</span>
                            <strong id="pag-troco">R$ 0,00</strong>
                        </div>
                    </div>

                    <p class="hint">Para pagamento misto, adicione uma forma por vez. <kbd>Ctrl</kbd>+<kbd>D/B/C/P/O</kbd> seleciona rapidamente.</p>

                    <div class="formas">
                        <button class="forma" data-forma="dinheiro">💵 Dinheiro <span class="kbd-inline">Ctrl+D</span></button>
                        <button class="forma" data-forma="debito">💳 Débito <span class="kbd-inline">Ctrl+B</span></button>
                        <button class="forma" data-forma="credito">💳 Crédito <span class="kbd-inline">Ctrl+C</span></button>
                        <button class="forma" data-forma="pix">📱 PIX <span class="kbd-inline">Ctrl+P</span></button>
                        <button class="forma" data-forma="outros">⋯ Outros <span class="kbd-inline">Ctrl+O</span></button>
                    </div>

                    <div class="pag-entrada" id="pag-entrada" hidden>
                        <label id="pag-entrada-label">Valor (R$)</label>
                        <input type="number" id="pag-valor" step="0.01" min="0.01" value="0" autocomplete="off">
                        <button type="button" class="btn-secundario" id="pag-adicionar">Adicionar</button>
                        <button type="button" class="btn-secundario" id="pag-cancelar">Cancelar</button>
                    </div>

                    <ul class="pag-lista" id="pag-lista" hidden></ul>

                    <button class="btn-primario grande" id="btn-finalizar-pedido" disabled>FINALIZAR PEDIDO</button>
                </div>
            </div>
        </div>

        <!-- ============== MENU DE FUNÇÕES (F2) ============== -->
        <div class="modal modal-menu" id="modal-menu" hidden>
            <div class="menu-painel">
                <div class="menu-head">
                    <h2>Menu de funções</h2>
                    <button class="btn-fechar" data-fechar aria-label="Fechar">✕</button>
                </div>
                <div class="menu-grid">
                    <button type="button" data-menu="abrir-caixa">Abrir caixa<span>F5</span></button>
                    <button type="button" data-menu="fechar-caixa">Fechar caixa<span>F6</span></button>
                    <button type="button" data-menu="pagamento">Pagamento<span>F4</span></button>
                    <button type="button" data-menu="consulta">Consulta de preço<span>F3</span></button>
                    <button type="button" data-menu="consultar-produto">Consultar produto<span>—</span></button>
                    <button type="button" data-menu="atualizar-precos">Atualizar preços<span>Ctrl+U</span></button>
                    <button type="button" data-menu="cancelar-item">Cancelar item<span>F9</span></button>
                    <button type="button" data-menu="cancelar-cupom">Cancelar cupom<span>F10</span></button>
                    <button type="button" data-menu="sangria">Sangria<span>F7</span></button>
                    <button type="button" data-menu="suprimento">Suprimento<span>F8</span></button>
                    <button type="button" data-menu="reimprimir">Reimprimir cupom<span>—</span></button>
                    <button type="button" data-menu="calculadora">Calculadora<span>F12</span></button>
                    <button type="button" data-menu="desconto">Desconto<span>Ctrl+D</span></button>
                    <button type="button" data-menu="troca">Troca / Devolução<span>—</span></button>
                    <button type="button" data-menu="relatorio">Relatório de vendas<span>—</span></button>
                    <button type="button" data-menu="gaveta">Abrir gaveta<span>—</span></button>
                    <button type="button" data-menu="atalhos">Atalhos de teclado<span>F1</span></button>
                </div>
                <div class="menu-grid menu-extra">
                    <button type="button" data-menu="vendas-rejeitadas">Vendas rejeitadas<span>Ctrl+J</span></button>
                    <button type="button" data-menu="config">Configurações<span>Ctrl+,</span></button>
                    <button type="button" data-menu="reiniciar-caixa">Reiniciar caixa<span>Ctrl+R</span></button>
                    <button type="button" data-menu="sistema">Sistema (desligar)<span>Ctrl+⇧P</span></button>
                </div>
            </div>
        </div>

        <!-- Identificar cliente (CPF) — armazenado no cupom (client-side) -->
        <div class="modal" id="modal-cpf" hidden>
            <div class="modal-card cpf">
                <header><h2>Identificar cliente (CPF)</h2><button class="btn-fechar" data-fechar aria-label="Fechar">✕</button></header>
                <div class="modal-body">
                    <input type="text" id="cpf-input" class="cpf-campo" placeholder="000.000.000-00"
                           inputmode="numeric" autocomplete="off" maxlength="18">
                    <div class="row cpf-acoes">
                        <button type="button" class="btn-secundario grande" id="cpf-sem">Sem CPF</button>
                        <button type="button" class="btn-primario grande" id="cpf-confirmar">Confirmar</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Último cupom / Reimprimir -->
        <div class="modal" id="modal-ultimo" hidden>
            <div class="modal-card ultimo">
                <header><h2>Último cupom</h2><button class="btn-fechar" data-fechar aria-label="Fechar">✕</button></header>
                <div class="modal-body">
                    <div id="ultimo-conteudo" class="ultimo-conteudo">
                        <p class="ultimo-vazio">Nenhuma venda finalizada nesta sessão.</p>
                    </div>
                </div>
            </div>
        </div>

        <?php include __DIR__ . '/_partials/modal_ajuda.php'; ?>

        <div class="toast-wrap" id="toasts"></div>
        <div class="loading" id="loading" hidden><div class="spinner"></div><p id="loading-msg">Processando…</p></div>
    <?php endif; ?>

    <!-- ============== MODAIS GLOBAIS (splash + venda) ============== -->
    <!-- Elevação de admin sob demanda: qualquer ação que exija perfil admin
         passa por aqui quando o operador logado não é admin. A senha é uma
         única (gerenciada por App\Services\AdminSenha) — não há campo de
         usuário, qualquer pessoa com a senha admin pode autorizar. -->
    <div class="modal" id="modal-admin-auth" hidden>
        <div class="modal-card glass">
            <header><h2 id="adm-titulo">Autorização do Administrador</h2><button class="btn-fechar" data-fechar>×</button></header>
            <div class="modal-body">
                <p class="hint" id="adm-mensagem">Esta ação exige autorização de um administrador.</p>
                <form id="form-admin-auth" autocomplete="off">
                    <label>Senha do administrador
                        <input type="password" id="adm-senha" autocomplete="off"
                               data-lpignore="true" data-form-type="other" required autofocus>
                    </label>
                    <button type="submit" class="btn-primario grande">Autorizar</button>
                    <p class="msg-erro" id="adm-erro"></p>
                </form>
                <p class="hint adm-rodape">
                    <button type="button" class="link-acao" id="adm-trocar-senha">Alterar senha do administrador…</button>
                </p>
            </div>
        </div>
    </div>

    <!-- Trocar a senha de admin. Exige a senha atual + nova senha +
         confirmação. Não passa pela elevação (a senha atual já basta). -->
    <div class="modal" id="modal-admin-trocar-senha" hidden>
        <div class="modal-card glass">
            <header><h2>Alterar senha do administrador</h2><button class="btn-fechar" data-fechar>×</button></header>
            <div class="modal-body">
                <p class="hint">Informe a senha atual e a nova senha (mínimo 4 caracteres). Após a troca, qualquer elevação ativa é encerrada.</p>
                <form id="form-admin-trocar-senha" autocomplete="off">
                    <label>Senha atual
                        <input type="password" id="adm-ts-atual" autocomplete="off"
                               data-lpignore="true" data-form-type="other" required>
                    </label>
                    <label>Nova senha
                        <input type="password" id="adm-ts-nova" autocomplete="off"
                               data-lpignore="true" data-form-type="other" required minlength="4">
                    </label>
                    <label>Confirmar nova senha
                        <input type="password" id="adm-ts-conf" autocomplete="off"
                               data-lpignore="true" data-form-type="other" required minlength="4">
                    </label>
                    <button type="submit" class="btn-primario grande">Salvar nova senha</button>
                    <p class="msg-erro" id="adm-ts-erro"></p>
                </form>
            </div>
        </div>
    </div>

    <!-- Configurações da integração (Ctrl+,). Edita API_URL/TOKEN, dados do
         PDV e endpoints. Persistência vai pra tabela `configuracoes` com
         prefixo `env.` — overrides vencem o .env em runtime. -->
    <div class="modal" id="modal-config-integracao" hidden>
        <div class="modal-card glass operadores">
            <header><h2>Configurações da Integração</h2><button class="btn-fechar" data-fechar>×</button></header>
            <div class="modal-body">
                <p class="hint">Alterações sobrescrevem o <code>.env</code> em runtime e ficam salvas no banco do PDV.</p>
                <form id="form-config-integracao" autocomplete="off" class="op-form">
                    <h3>ERP</h3>
                    <label>API_URL <small>(base da API do ERP)</small>
                        <input type="url" id="cfg-API_URL" autocomplete="off" data-lpignore="true">
                    </label>
                    <label>API_TOKEN <small>(em branco mantém o atual)</small>
                        <input type="text" id="cfg-API_TOKEN" autocomplete="off" data-lpignore="true" placeholder="cole o novo token aqui se quiser regravar">
                    </label>
                    <h3>PDV</h3>
                    <label>PDV_ID
                        <input type="text" id="cfg-PDV_ID" autocomplete="off" data-lpignore="true">
                    </label>
                    <label>PDV_NOME <small>(usado como ?pdv= nos endpoints)</small>
                        <input type="text" id="cfg-PDV_NOME" autocomplete="off" data-lpignore="true">
                    </label>

                    <h3>Banco compartilhado (v6)
                        <small id="cfg-db-estado" class="db-estado"></small>
                    </h3>
                    <p class="hint">
                        Define se este PDV usa banco local (modo isolado), <strong>serve</strong>
                        o banco para outros PDVs na rede ou <strong>consome</strong> o banco de outro
                        PDV (servidor). Quando vários PDVs precisam enxergar os mesmos dados
                        (produtos, operadores, vendas), escolha um como servidor e os demais como cliente.
                    </p>
                    <label>Papel deste PDV
                        <select id="cfg-PDV_ROLE" autocomplete="off">
                            <option value="standalone">Banco local (isolado, padrão)</option>
                            <option value="servidor">Servidor — serve banco para outros PDVs</option>
                            <option value="cliente">Cliente — usa banco de outro PDV (servidor)</option>
                        </select>
                    </label>
                    <div id="cfg-servidor-bloco" hidden>
                        <label>IP/host do PDV servidor <small>(ex.: 192.168.0.50)</small>
                            <input type="text" id="cfg-PDV_SERVIDOR_HOST" autocomplete="off" data-lpignore="true" placeholder="192.168.0.50">
                        </label>
                        <div class="row" style="gap:10px;">
                            <label style="flex:1">Porta
                                <input type="number" id="cfg-PDV_SERVIDOR_PORTA" min="1" step="1" placeholder="3306" autocomplete="off">
                            </label>
                            <label style="flex:1">Timeout (s)
                                <input type="number" id="cfg-PDV_SERVIDOR_TIMEOUT" min="1" step="1" placeholder="5" autocomplete="off">
                            </label>
                        </div>
                        <label>Nome do banco <small>(default: pdv)</small>
                            <input type="text" id="cfg-PDV_SERVIDOR_BANCO" autocomplete="off" data-lpignore="true" placeholder="pdv">
                        </label>
                        <label>Usuário
                            <input type="text" id="cfg-PDV_SERVIDOR_USUARIO" autocomplete="off" data-lpignore="true" placeholder="pdv">
                        </label>
                        <label>Senha <small>(em branco mantém a atual)</small>
                            <input type="text" id="cfg-PDV_SERVIDOR_SENHA" autocomplete="off" data-lpignore="true" placeholder="cole a senha nova se quiser trocar">
                        </label>
                        <div class="row" style="margin-top:6px; gap:10px;">
                            <button type="button" class="btn-secundario" id="cfg-testar-db">Testar banco</button>
                            <span id="cfg-db-msg" class="db-mensagem"></span>
                        </div>
                    </div>
                    <h3>Tempos</h3>
                    <label>HTTP_TIMEOUT <small>(segundos)</small>
                        <input type="number" id="cfg-HTTP_TIMEOUT" min="1" step="1" autocomplete="off">
                    </label>
                    <label>SLIDES_INTERVALO_MS <small>(slideshow do splash)</small>
                        <input type="number" id="cfg-SLIDES_INTERVALO_MS" min="1000" step="500" autocomplete="off">
                    </label>
                    <h3>Endpoints</h3>
                    <label>ENDPOINT_PRODUTOS<input type="text" id="cfg-ENDPOINT_PRODUTOS" autocomplete="off"></label>
                    <label>ENDPOINT_OPERADORES<input type="text" id="cfg-ENDPOINT_OPERADORES" autocomplete="off"></label>
                    <label>ENDPOINT_OPERADOR_LOGIN<input type="text" id="cfg-ENDPOINT_OPERADOR_LOGIN" autocomplete="off"></label>
                    <label>ENDPOINT_VENDAS<input type="text" id="cfg-ENDPOINT_VENDAS" autocomplete="off"></label>
                    <label>ENDPOINT_CUPOM<input type="text" id="cfg-ENDPOINT_CUPOM" autocomplete="off"></label>
                    <label>ENDPOINT_COMANDAS<input type="text" id="cfg-ENDPOINT_COMANDAS" autocomplete="off"></label>
                    <label>ENDPOINT_FECHAMENTOS<input type="text" id="cfg-ENDPOINT_FECHAMENTOS" autocomplete="off"></label>

                    <div class="row" style="margin-top:14px; gap:10px;">
                        <button type="button" class="btn-secundario" id="cfg-testar">Testar conexão</button>
                        <span class="flex-spacer" style="flex:1"></span>
                        <button type="submit" class="btn-primario">Salvar configurações</button>
                    </div>
                    <p class="msg" id="cfg-msg"></p>
                </form>

                <!-- Sincronização sequencial: usada principalmente na primeira
                     configuração do PDV. Cada botão chama um endpoint e só
                     libera o próximo após sucesso. -->
                <h3 style="margin-top:18px">Sincronizar agora</h3>
                <p class="hint">Após salvar e testar a conexão, sincronize na ordem: operadores → produtos → comandas.</p>
                <div class="sync-passos">
                    <div class="sync-passo">
                        <button type="button" class="btn-secundario" id="sync-operadores">1. Sincronizar operadores</button>
                        <span class="sync-status" id="sync-operadores-status"></span>
                    </div>
                    <div class="sync-passo">
                        <button type="button" class="btn-secundario" id="sync-produtos" disabled>2. Sincronizar produtos</button>
                        <span class="sync-status" id="sync-produtos-status"></span>
                    </div>
                    <div class="sync-passo">
                        <button type="button" class="btn-secundario" id="sync-comandas" disabled>3. Sincronizar comandas</button>
                        <span class="sync-status" id="sync-comandas-status"></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal" id="modal-sistema" hidden>
        <div class="modal-card glass sistema">
            <header><h2>Sistema</h2><button class="btn-fechar" data-fechar>×</button></header>
            <div class="modal-body">
                <p class="hint" id="sistema-aviso-caixa" hidden>
                    <strong>Atenção:</strong> o caixa está aberto. Feche o caixa antes de reiniciar ou desligar — caso contrário a venda em andamento será perdida.
                </p>
                <div class="sistema-acoes">
                    <button type="button" class="btn-secundario grande" id="btn-sistema-reiniciar">
                        <span class="sistema-icone">⟳</span>
                        <span>Reiniciar</span>
                        <small>desliga e religa o computador</small>
                    </button>
                    <button type="button" class="btn-secundario grande" id="btn-sistema-desligar">
                        <span class="sistema-icone">⏻</span>
                        <span>Desligar</span>
                        <small>desliga o computador</small>
                    </button>
                </div>
                <p class="hint">Atalho: <kbd>Ctrl</kbd>+<kbd>Shift</kbd>+<kbd>P</kbd></p>
            </div>
        </div>
    </div>

    <!-- v7 — vendas que o ERP recusou por conteúdo (422) e estado da fila.
         Consome GET /api/vendas_rejeitadas.php. Rejeição é o único desfecho
         terminal de envio; sem esta tela a venda ficaria presa sem ninguém
         saber. Reenviar exige senha de administrador (o backend revalida). -->
    <div class="modal" id="modal-rejeitadas" hidden>
        <div class="modal-card glass rejeitadas">
            <header>
                <h2>Vendas não aceitas pelo ERP</h2>
                <button class="btn-fechar" data-fechar aria-label="Fechar">×</button>
            </header>
            <div class="modal-body">
                <!-- Aviso de fila pausada: erro de AMBIENTE não rejeita venda
                     nenhuma, então a lista abaixo pode estar vazia e ainda
                     assim nada estar sendo enviado. -->
                <div class="rj-pausa" id="rj-pausa" hidden>
                    <strong>Fila de envio pausada.</strong>
                    <span id="rj-pausa-motivo"></span>
                    <span class="rj-pausa-dica">Nenhuma venda foi rejeitada por isso. Corrija a
                    configuração (<kbd>Ctrl</kbd>+<kbd>,</kbd>) e o envio retoma sozinho.</span>
                </div>

                <p class="rj-resumo" id="rj-resumo">Carregando…</p>

                <div class="rj-tabela-wrap">
                    <table class="rj-tabela">
                        <thead>
                            <tr>
                                <th>Venda</th><th>PDV</th><th>Data</th>
                                <th class="num">Valor</th><th class="num">Tent.</th>
                                <th>Motivo da recusa</th><th></th>
                            </tr>
                        </thead>
                        <tbody id="rj-lista"></tbody>
                    </table>
                </div>

                <div class="rj-acoes">
                    <button type="button" class="btn-secundario" id="rj-atualizar">Atualizar lista</button>
                    <button type="button" class="btn-primario" id="rj-todas" disabled>Reenviar todas</button>
                </div>
                <p class="hint">Reenviar só resolve se a causa foi corrigida no ERP (cadastro do
                produto, por exemplo). O valor e os itens da venda são preservados em qualquer caso.</p>
            </div>
        </div>
    </div>

    <!-- Bloqueio de venda com item sem preço de venda. Aberto ao tentar
         finalizar (F9 / FINALIZAR PEDIDO) quando algum item está com preço
         unitário zerado. -->
    <div class="modal" id="modal-sem-preco" hidden>
        <div class="modal-card glass sem-preco">
            <header><h2>Produto sem preço de venda</h2><button class="btn-fechar" data-fechar>×</button></header>
            <div class="modal-body">
                <p class="sp-mensagem" id="sp-mensagem"></p>
                <ul class="sp-lista" id="sp-lista"></ul>
                <p class="hint">Cancele o item no cupom (<kbd>F9</kbd>) ou corrija o preço de venda no cadastro do produto e atualize os preços (<kbd>Ctrl</kbd>+<kbd>U</kbd>).</p>
                <div class="sp-acoes">
                    <button type="button" class="btn-primario grande" id="sp-ok">Entendi</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal genérico de confirmação. Substitui o confirm() nativo do
         navegador. Populado dinamicamente pelo helper ui.confirmar(). -->
    <div class="modal" id="modal-confirmar" hidden>
        <div class="modal-card glass confirmar">
            <header><h2 id="cf-titulo">Confirmar</h2><button class="btn-fechar" data-fechar>×</button></header>
            <div class="modal-body">
                <p class="cf-mensagem" id="cf-mensagem"></p>
                <div class="cf-acoes">
                    <button type="button" class="btn-secundario grande" id="cf-cancelar">Cancelar</button>
                    <button type="button" class="btn-primario grande" id="cf-confirmar">Confirmar</button>
                </div>
            </div>
        </div>
    </div>

    <script type="importmap">
    {
      "imports": {
        "/assets/js/api.js":      "/assets/js/api.js?v=<?= $jsVer ?>",
        "/assets/js/ui.js":       "/assets/js/ui.js?v=<?= $jsVer ?>",
        "/assets/js/carrinho.js": "/assets/js/carrinho.js?v=<?= $jsVer ?>",
        "/assets/js/sistema.js":  "/assets/js/sistema.js?v=<?= $jsVer ?>"
      }
    }
    </script>
    <script src="/assets/js/app.js?v=<?= $jsVer ?>" type="module"></script>
</body>
</html>
