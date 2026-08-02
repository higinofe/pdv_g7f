<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Auth;
use App\Helpers\Logger;
use App\Helpers\PausaEnvio;
use App\Helpers\Response;
use App\Models\Venda;
use App\Services\VendaSync;

Auth::exigirLogin();

/**
 * Vendas que o ERP recusou por conteúdo (400/422) e o caminho de recuperação.
 *
 * Rejeição é o único desfecho terminal de envio, e ela precisa ser recuperável:
 * a causa pode estar no cadastro do ERP (produto errado, por exemplo) e ser
 * corrigida depois. Sem esta rota, a venda ficaria presa para sempre.
 *
 * Erros de AMBIENTE (PDV não cadastrado, token inválido) não caem aqui — eles
 * pausam a fila inteira sem marcar venda nenhuma, e retomam quando a
 * configuração é corrigida. Por isso o GET também devolve o estado da pausa.
 *
 *   GET                      → lista rejeitadas + estado da pausa
 *   POST { venda_id: N }     → devolve a venda à fila e tenta enviar na hora
 *   POST { todas: true }     → devolve todas as rejeitadas à fila
 */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $pausa = PausaEnvio::motivoVigente();

    Response::ok([
        'rejeitadas' => Venda::rejeitadas(),
        'pausa'      => $pausa === null ? null : [
            'motivo'            => $pausa,
            'codigo'            => PausaEnvio::codigoVigente(),
            'segundos_restantes' => PausaEnvio::segundosRestantes(),
        ],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::erro('Método não permitido', 405);
}

Auth::exigirAdmin();

$dados = json_decode(file_get_contents('php://input'), true) ?? [];

// Reenfileirar apaga a marca de rejeição — se o operador está pedindo isso, ele
// corrigiu (ou acredita ter corrigido) a causa. Também vale liberar a pausa:
// não faz sentido reenfileirar e a fila seguir parada.
PausaEnvio::retomar();

if (!empty($dados['todas'])) {
    $ids = array_map(fn($v) => (int) $v['id'], Venda::rejeitadas());
    foreach ($ids as $id) {
        Venda::reenfileirar($id);
    }
    Logger::info('Vendas rejeitadas devolvidas à fila', ['quantidade' => count($ids)]);

    $resultado = VendaSync::executar();
    Response::ok([
        'reenfileiradas' => count($ids),
        'enviadas'       => $resultado['ok'] ?? 0,
        'falhas'         => $resultado['falhas'] ?? 0,
        'mensagem'       => sprintf(
            '%d venda(s) devolvida(s) à fila, %d enviada(s).',
            count($ids),
            $resultado['ok'] ?? 0
        ),
    ]);
}

$vendaId = (int) ($dados['venda_id'] ?? 0);
if ($vendaId <= 0) {
    Response::erro('Informe venda_id ou todas=true');
}

Venda::reenfileirar($vendaId);
Logger::info('Venda rejeitada devolvida à fila', ['venda_id' => $vendaId]);

$resultado = VendaSync::executarUma($vendaId);

Response::ok([
    'venda_id'      => $vendaId,
    'enviada'       => (bool) ($resultado['sucesso'] ?? false),
    'numero_pedido' => $resultado['numero_pedido'] ?? null,
    'erro'          => $resultado['erro'] ?? null,
    'mensagem'      => ($resultado['sucesso'] ?? false)
        ? 'Venda enviada ao ERP.'
        : 'Venda devolvida à fila, mas o envio falhou: ' . ($resultado['erro'] ?? 'erro desconhecido'),
]);
