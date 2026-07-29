<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Auth;
use App\Helpers\Database;
use App\Helpers\Env;
use App\Helpers\Logger;
use App\Helpers\Response;
use App\Models\Caixa;
use App\Services\FechamentoSync;

Auth::exigirLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::erro('Método não permitido', 405);
}

$pdvId  = (string) Env::get('PDV_ID', '001');
$sessao = Caixa::sessaoAberta($pdvId);
if (!$sessao) Response::erro('Não há caixa aberto para fechar');

// Sessão ESPELHADA (nasceu no central) sendo fechada com o central fora do ar:
// os totais sairiam errados. As vendas de antes da queda estão no central e as
// da queda estão no SQLite local, e Caixa::totais() só vê um dos dois lados —
// o fechamento acusaria diferença falsa e o ERP receberia valor subnotificado.
//
// Vender continua liberado (é o ponto do espelho); só FECHAR espera. Sessão
// criada inteiramente em contingência (sem sessao_central_id) não tem esse
// problema: todos os dados dela são locais, e pode fechar normalmente.
if (Database::modo() === Database::MODO_CLIENTE_OFFLINE
    && !empty($sessao['sessao_central_id'])) {
    Response::erro(
        'Este caixa foi aberto no PDV central, que está fora do ar agora. '
        . 'Fechá-lo neste momento calcularia os totais só com as vendas feitas '
        . 'durante a queda, acusando diferença que não existe. '
        . 'Continue vendendo normalmente e feche o caixa quando o central voltar.',
        409,
        ['aguardando_central' => true]
    );
}

$dados      = json_decode(file_get_contents('php://input'), true) ?? [];
$informado  = isset($dados['valor_informado']) ? (float) $dados['valor_informado'] : null;
$observacao = trim((string) ($dados['observacao'] ?? '')) ?: null;
$op         = Auth::operador();
$operadorId = isset($op['id']) ? (int) $op['id'] : null;

try {
    // 1. Fecha localmente — gera snapshot completo (vendas+itens+pagamentos+
    //    movimentos+totais+operadores) e grava em sessoes_caixa.dados_fechamento.
    $resumo = Caixa::fechar((int) $sessao['id'], $informado, $observacao, $operadorId);
    Logger::info('Caixa fechado', [
        'sessao_id'  => $sessao['id'],
        'diferenca'  => $resumo['diferenca'],
        'operador'   => $op['usuario'] ?? null,
    ]);

    // 2. Tenta enviar ao ERP imediatamente. Se falhar (offline), fica pendente
    //    e será reenviado pelo /api/sync_fechamentos.php (manual) ou pelo cron.
    $envio = FechamentoSync::executarUma((int) $sessao['id']);

    Response::ok([
        'resumo'    => $resumo,
        'envio_erp' => $envio,
    ]);
} catch (\Throwable $e) {
    Response::erro($e->getMessage());
}
