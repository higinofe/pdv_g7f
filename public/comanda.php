<?php
require __DIR__ . '/../app/bootstrap.php';

use App\Helpers\Env;
use App\Models\Caixa;

$pdvNome = Env::get('PDV_NOME', 'PDV');
$pdvId   = Env::get('PDV_ID',   '001');

// Regra do briefing: o terminal de comanda só existe com o caixa fechado.
// Se alguém abrir a URL com caixa aberto, devolve pro index (que mostra
// a frente de caixa).
if (Caixa::sessaoAberta((string) $pdvId)) {
    header('Location: /', true, 302);
    exit;
}

$cssVer = @filemtime(__DIR__ . '/assets/css/app.css') ?: time();
$jsVer  = max(
    @filemtime(__DIR__ . '/assets/js/comanda.js') ?: 0,
    @filemtime(__DIR__ . '/assets/js/ui.js')      ?: 0,
    @filemtime(__DIR__ . '/assets/js/sistema.js') ?: 0,
) ?: time();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=no">
    <title>Terminal de Comanda — <?= htmlspecialchars($pdvNome) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= $cssVer ?>">
</head>
<body class="comanda-screen"
      data-pdv-id="<?= htmlspecialchars($pdvId) ?>"
      data-pdv-nome="<?= htmlspecialchars($pdvNome) ?>">

    <header class="comanda-topbar">
        <div class="comanda-titulo">
            <strong>Terminal de Comanda</strong>
            <span class="comanda-pdv">Caixa <?= htmlspecialchars($pdvId) ?> · <?= htmlspecialchars($pdvNome) ?></span>
        </div>
        <div class="comanda-info">
            <span class="comanda-relogio" id="relogio">--:--:--</span>
            <button type="button" class="btn-sair" id="btn-sync" title="Atualizar lista de comandas (F5)">⟳ Sincronizar ERP <span class="kbd-inline">F5</span></button>
            <button type="button" class="btn-sair" id="btn-sistema" title="Reiniciar / Desligar (Ctrl+Shift+P)">⏻ Sistema</button>
            <button type="button" class="btn-sair" id="btn-voltar" title="Voltar à tela inicial (Esc)">⎋ Sair</button>
        </div>
    </header>

    <main class="comanda-main">
        <!-- Tela única: comanda input sempre no topo, badge inline ao lado
             quando há comanda biped, demais linhas (produto/grid/rodapé)
             aparecem só com comanda ativa. Mantém tudo "subido" para o
             topo — sem grandes espaços em branco entre seções. -->
        <section class="comanda-tela" id="tela-bip">
            <!-- Linha 1: comanda input + badge + trocar -->
            <div class="comanda-topo">
                <label for="bip-comanda" class="comanda-bip-label">Bipa comanda</label>
                <input type="text" id="bip-comanda" class="bip-input bip-input-compacto"
                       placeholder="Código da comanda" autocomplete="off"
                       autofocus inputmode="numeric">
                <span class="comanda-badge" id="comanda-badge" hidden>
                    <span class="comanda-label">Comanda biped</span>
                    <strong class="comanda-codigo" id="comanda-codigo">—</strong>
                    <span class="comanda-descricao" id="comanda-descricao"></span>
                </span>
                <button type="button" class="btn-secundario btn-trocar" id="btn-trocar"
                        title="Trocar para outra comanda" hidden>Trocar</button>
            </div>

            <p class="hint comanda-hint" id="bip-hint">Aponte o leitor ou digite o código e pressione <kbd>Enter</kbd>.</p>
            <p class="msg-erro" id="bip-erro"></p>

            <!-- Linha 2: produto input + qtde (só com comanda ativa) -->
            <div class="comanda-linha-produto" id="tela-itens" hidden>
                <label for="bip-produto">Bipe o produto</label>
                <input type="text" id="bip-produto" class="bip-input bip-input-produto"
                       placeholder="Código ou código de barras" autocomplete="off"
                       inputmode="numeric">
                <div class="comanda-qtd">
                    <label for="bip-qtd">Qtde</label>
                    <input type="number" id="bip-qtd" value="1" min="0.001" step="0.001">
                </div>
            </div>

            <!-- Linha 3: grid de itens (só com comanda ativa) -->
            <div class="comanda-grid-wrap" id="grid-wrap" hidden>
                <table class="comanda-grid">
                    <thead>
                        <tr>
                            <th class="col-seq">SEQ</th>
                            <th>Descrição</th>
                            <th class="col-num">Qtde</th>
                            <th class="col-num">Preço</th>
                            <th class="col-num">Subtotal</th>
                            <th class="col-acao"></th>
                        </tr>
                    </thead>
                    <tbody id="comanda-grid-body">
                        <tr class="vazio"><td colspan="6">Nenhum item lançado — bipe um produto</td></tr>
                    </tbody>
                </table>
            </div>

            <!-- Linha 4: rodapé (só com comanda ativa) -->
            <footer class="comanda-rodape" id="rodape" hidden>
                <div class="comanda-total">
                    <span>Total parcial</span>
                    <strong id="comanda-total">R$ 0,00</strong>
                </div>
                <button type="button" class="btn-primario grande" id="btn-finalizar">
                    Finalizar (cliente paga no caixa) — <kbd>F9</kbd>
                </button>
            </footer>
        </section>
    </main>

    <div class="toast-wrap" id="toasts"></div>
    <div class="loading" id="loading" hidden><div class="spinner"></div><p id="loading-msg">Processando…</p></div>

    <!-- Modal compartilhado: Reiniciar / Desligar — comanda.js também aciona via Ctrl+Shift+P / botão. -->
    <div class="modal" id="modal-sistema" hidden>
        <div class="modal-card glass sistema">
            <header><h2>Sistema</h2><button class="btn-fechar" data-fechar>×</button></header>
            <div class="modal-body">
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

    <!-- Modal genérico de confirmação (substitui o confirm() nativo). -->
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
        "/assets/js/ui.js":      "/assets/js/ui.js?v=<?= $jsVer ?>",
        "/assets/js/sistema.js": "/assets/js/sistema.js?v=<?= $jsVer ?>"
      }
    }
    </script>
    <script src="/assets/js/comanda.js?v=<?= $jsVer ?>" type="module"></script>
</body>
</html>
