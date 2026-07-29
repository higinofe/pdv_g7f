<?php
namespace App\Services;

use App\Helpers\Env;
use App\Helpers\Logger;
use App\Models\Venda;

/**
 * Transmissão de cupom fiscal.
 * STUB: estrutura pronta para futura integração com SEFAZ.
 *
 * ⚠️ O endpoint `/cupom-fiscal` NÃO EXISTE na API do ERP (confirmado pela
 * equipe deles: as rotas são /carga, /comandas, /venda, /fechamentos,
 * /operadores, /operadores/login, /master/login). Se este serviço for ativado
 * sem antes acordar o contrato, a chamada volta 404.
 *
 * Por isso este serviço NÃO passa pelo ErpClient::classificarFalha() nem toca
 * PausaEnvio: 404 é classificado como erro de AMBIENTE e pausaria a fila de
 * VENDAS inteira — um endpoint fiscal não contratado derrubaria o faturamento.
 * A falha aqui fica contida na própria transmissão de cupom.
 *
 * NÃO ligue este serviço no classificador de falhas sem antes separar a pausa
 * por fila (vendas / fechamentos / cupom).
 */
class CupomService
{
    public static function transmitir(int $vendaId): array
    {
        $venda = Venda::porId($vendaId);
        if (!$venda) {
            return ['sucesso' => false, 'mensagem' => 'Venda não encontrada'];
        }

        if ($venda['status'] === 'pendente') {
            return [
                'sucesso'  => false,
                'mensagem' => 'Finalize o pedido antes de transmitir o cupom',
            ];
        }

        if ($venda['status'] === 'cupom_transmitido') {
            return [
                'sucesso'  => true,
                'mensagem' => 'Cupom já transmitido anteriormente',
            ];
        }

        $endpoint = (string) Env::get('ENDPOINT_CUPOM', '/cupom-fiscal');
        $erp = new ErpClient();
        $resp = $erp->post($endpoint, [
            'venda_id'       => $vendaId,
            'numero_pedido'  => $venda['numero_pedido_erp'],
            'pdv_id'         => $venda['pdv_id'],
            'valor_total'    => (float) $venda['valor_total'],
            'itens'          => $venda['itens'],
        ]);

        if ($resp['erro']) {
            Logger::erro('Falha ao transmitir cupom', [
                'venda_id' => $vendaId,
                'status'   => $resp['status'] ?? null,
                'erro'     => $resp['erro'],
            ]);

            // 404 aqui significa endpoint não contratado, não falha de operação.
            // Mensagem específica para o operador não ficar tentando de novo.
            if ((int) ($resp['status'] ?? 0) === 404) {
                return [
                    'sucesso'  => false,
                    'mensagem' => 'Transmissão de cupom não está disponível: o endpoint '
                        . 'não existe na API do ERP. A venda foi registrada normalmente.',
                ];
            }

            return ['sucesso' => false, 'mensagem' => 'Falha na transmissão: ' . $resp['erro']];
        }

        Venda::atualizarStatus($vendaId, 'cupom_transmitido');
        Logger::info('Cupom transmitido', ['venda_id' => $vendaId]);

        return [
            'sucesso'  => true,
            'mensagem' => 'Cupom transmitido com sucesso',
            'retorno' => $resp['body'],
        ];
    }
}
