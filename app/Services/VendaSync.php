<?php
namespace App\Services;

use App\Helpers\Database;
use App\Helpers\Env;
use App\Helpers\Logger;
use App\Helpers\PausaEnvio;
use App\Models\Venda;

/**
 * Reenvia ao ERP todas as vendas marcadas como "pendente".
 * Usado tanto pelo cron (sync/sync.php) quanto pelo endpoint HTTP
 * de disparo manual.
 */
class VendaSync
{
    /**
     * Processa todas as pendentes.
     *
     * @return array{
     *   total: int,
     *   ok: int,
     *   falhas: int,
     *   ultimo_erro: ?string,
     *   detalhes: array<int, array{venda_id:int, sucesso:bool, erro?:string, numero_pedido?:string}>
     * }
     */
    public static function executar(): array
    {
        // Envio pausado por erro de ambiente (config errada): não faz sentido
        // tentar — todas as vendas falhariam pelo mesmo motivo.
        $pausa = PausaEnvio::motivoVigente();
        if ($pausa !== null) {
            return [
                'total'       => 0,
                'ok'          => 0,
                'falhas'      => 0,
                'ultimo_erro' => $pausa,
                'pausado'     => true,
                'detalhes'    => [],
            ];
        }

        $pendentes = Venda::pendentes();
        $total = count($pendentes);

        if ($total === 0) {
            return [
                'total'       => 0,
                'ok'          => 0,
                'falhas'      => 0,
                'ultimo_erro' => null,
                'detalhes'    => [],
            ];
        }

        $endpoint = (string) Env::get('ENDPOINT_VENDAS', '/venda');
        $erp = new ErpClient();

        $ok = 0;
        $falhas = 0;
        $ultimoErro = null;
        $detalhes = [];

        foreach ($pendentes as $venda) {
            $vendaId = (int) $venda['id'];
            $detalhe = Venda::porId($vendaId);
            if (!$detalhe) continue;

            $payload = self::montarPayload($detalhe, $vendaId);
            $resp = $erp->post($endpoint, $payload, ErpClient::queryOrigem($detalhe['pdv_nome'] ?? null, $detalhe['pdv_id'] ?? null));

            if ($resp['erro']) {
                $classe = self::tratarFalha($vendaId, $resp);

                // Duplicata: o ERP já tem essa venda. Para de reenviar. (Com o
                // B1 acordado o ERP devolve 200 + pedido original, e cai no
                // ramo de sucesso abaixo; este é o caminho defensivo.)
                if ($classe === ErpClient::FALHA_DUPLICATA) {
                    Venda::atualizarStatus($vendaId, 'finalizada');
                    $ok++;
                    $detalhes[] = ['venda_id' => $vendaId, 'sucesso' => true, 'duplicada' => true];
                    continue;
                }

                $falhas++;
                $ultimoErro = $resp['erro'];
                $detalhes[] = [
                    'venda_id' => $vendaId,
                    'sucesso'  => false,
                    'erro'     => $resp['erro'],
                    'classe'   => $classe,
                ];

                // Erro de ambiente atinge TODAS as vendas do mesmo jeito —
                // insistir nas seguintes só produziria N erros idênticos contra
                // a API. Interrompe o lote; a pausa já foi registrada.
                if ($classe === ErpClient::FALHA_AMBIENTE) {
                    $ultimoErro = PausaEnvio::motivoVigente() ?? $ultimoErro;
                    break;
                }
                continue;
            }

            $body = $resp['body'] ?? [];
            // ERP B7F devolve { success, message, data:{ order_id, numero, total, nfe_id } }
            $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
            $numeroPedido = $data['numero'] ?? $data['order_id'] ?? $body['numero_pedido'] ?? null;
            Venda::atualizarStatus(
                $vendaId,
                'finalizada',
                $numeroPedido !== null ? (string) $numeroPedido : null
            );

            $ok++;
            $detalhes[] = [
                'venda_id'      => $vendaId,
                'sucesso'       => true,
                'numero_pedido' => $numeroPedido !== null ? (string) $numeroPedido : null,
            ];
            Logger::info('Sync: venda enviada ao ERP', [
                'venda_id'      => $vendaId,
                'numero_pedido' => $numeroPedido,
            ]);
        }

        return [
            'total'       => $total,
            'ok'          => $ok,
            'falhas'      => $falhas,
            'ultimo_erro' => $ultimoErro,
            'detalhes'    => $detalhes,
        ];
    }

    /**
     * Tenta enviar uma única venda (a recém-criada) ao ERP.
     * Retorna ['sucesso' => bool, 'numero_pedido' => ?string, 'erro' => ?string].
     */
    public static function executarUma(int $vendaId): array
    {
        $detalhe = Venda::porId($vendaId);
        if (!$detalhe) {
            return ['sucesso' => false, 'erro' => 'Venda não encontrada'];
        }

        // Fila pausada: a venda já está gravada e o cron a envia quando o
        // problema de configuração for resolvido. Não trava o caixa esperando
        // uma chamada que vai falhar.
        $pausa = PausaEnvio::motivoVigente();
        if ($pausa !== null) {
            return ['sucesso' => false, 'erro' => $pausa, 'pausado' => true];
        }

        $endpoint = (string) Env::get('ENDPOINT_VENDAS', '/venda');
        $erp = new ErpClient();
        $resp = $erp->post(
            $endpoint,
            self::montarPayload($detalhe, $vendaId),
            ErpClient::queryOrigem($detalhe['pdv_nome'] ?? null, $detalhe['pdv_id'] ?? null)
        );

        if ($resp['erro']) {
            $classe = self::tratarFalha($vendaId, $resp);

            if ($classe === ErpClient::FALHA_DUPLICATA) {
                Venda::atualizarStatus($vendaId, 'finalizada');
                return ['sucesso' => true, 'duplicada' => true];
            }

            return ['sucesso' => false, 'erro' => $resp['erro'], 'classe' => $classe];
        }

        $body = $resp['body'] ?? [];
        $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
        $numeroPedido = $data['numero'] ?? $data['order_id'] ?? $body['numero_pedido'] ?? null;

        Venda::atualizarStatus(
            $vendaId,
            'finalizada',
            $numeroPedido !== null ? (string) $numeroPedido : null
        );

        return [
            'sucesso'       => true,
            'numero_pedido' => $numeroPedido !== null ? (string) $numeroPedido : null,
        ];
    }

    /**
     * Monta o payload conforme contrato da API B7F:
     *   { tipo, forma_pagamento, person_id, observacoes, desconto, acrescimo,
     *     valor_pago, items:[{ product_id, descricao, quantidade, preco_unitario, desconto }] }
     */
    private static function montarPayload(array $detalhe, int $vendaId): array
    {
        // `codigo` vai SEMPRE (é NOT NULL em venda_itens) e `codigo_barras`
        // quando conhecido, para o ERP conseguir resolver o produto por conta
        // própria quando `product_id` vier null.
        //
        // Isso corrige um vazamento de estoque que a equipe do ERP identificou:
        // com product_id null o ERP não dá baixa naquele item, e como as
        // duplicatas passaram a ser ignoradas, a baixa nunca acontecia. Antes,
        // um reenvio às vezes consertava por acidente (se uma carga de produtos
        // tivesse resolvido o erp_id no intervalo).
        $stmtProduto = Database::pdo()->prepare(
            'SELECT erp_id, codigo_barras FROM produtos WHERE codigo = ? OR codigo_barras = ? LIMIT 1'
        );

        $items = [];
        foreach ($detalhe['itens'] as $item) {
            $codigo = (string) ($item['produto_codigo'] ?? '');
            $erpId  = $item['produto_erp_id'] ?? null;
            $ean    = null;

            if ($codigo !== '') {
                $stmtProduto->execute([$codigo, $codigo]);
                $produto = $stmtProduto->fetch();
                if ($produto) {
                    $ean = ($produto['codigo_barras'] ?? '') !== '' ? (string) $produto['codigo_barras'] : null;
                    // Venda gerada antes de o erp_id existir no cache local:
                    // tenta resolver agora.
                    if (!$erpId) {
                        $erpId = $produto['erp_id'] ?: null;
                    }
                }
            }

            $items[] = [
                'product_id'      => $erpId !== null ? (int) $erpId : null,
                'codigo'          => $codigo,
                'codigo_barras'   => $ean,
                'descricao'       => (string) ($item['descricao'] ?? ''),
                'quantidade'      => (float)  ($item['quantidade'] ?? 0),
                'preco_unitario'  => (float)  ($item['preco_unitario'] ?? 0),
                'desconto'        => (float)  ($item['desconto'] ?? 0),
            ];
        }

        // Pagamento misto: o contrato B7F atual só aceita uma `forma_pagamento`
        // por pedido. Estratégia:
        //   - 1 pagamento: envia normalmente
        //   - >1 pagamento: envia a forma com MAIOR valor como "forma_pagamento"
        //     e detalha o split em `observacoes` (auditoria humana).
        $pagamentos = Venda::pagamentos($vendaId);
        $formaErp   = (string) ($detalhe['forma_pagamento'] ?? 'dinheiro');
        $detalhePag = '';
        if (count($pagamentos) > 1) {
            // Acha a forma dominante.
            usort($pagamentos, fn($a, $b) => $b['valor'] <=> $a['valor']);
            $formaErp = (string) $pagamentos[0]['forma'];
            $partes = [];
            foreach ($pagamentos as $p) {
                $partes[] = sprintf('%s=%.2f', $p['forma'], (float)$p['valor']);
            }
            $detalhePag = ' [pagamentos: ' . implode(', ', $partes) . ']';
        }

        // O uuid vem da COLUNA, gravada na criação da venda. Antes era derivado
        // do id na hora do envio, o que produzia uuids diferentes para a mesma
        // venda depois da replicação pro banco central (o central atribui id
        // novo) — justamente no caso em que o ERP precisava deduplicar.
        //
        // Fallback: vendas anteriores ao backfill recompõem pela fórmula antiga,
        // que é a mesma que já foi enviada dentro de `observacoes`.
        $uuid = (string) ($detalhe['uuid'] ?? '');
        if ($uuid === '') {
            $pdvVenda = (string) ($detalhe['pdv_id'] ?? '');
            if ($pdvVenda === '') $pdvVenda = (string) Env::get('PDV_ID', '000');
            $uuid = Venda::uuidLegado($pdvVenda, $vendaId);
        }

        // `observacoes` deixou de carregar o uuid: é campo de texto livre que
        // aparece no pedido para o usuário final. Sobra só o detalhe de
        // pagamento misto, que existe porque o contrato aceita uma única
        // forma_pagamento por pedido.
        $obs = ltrim($detalhePag);

        return [
            'uuid'            => $uuid,
            'tipo'            => 'balcao',
            'forma_pagamento' => $formaErp,
            'person_id'       => null,
            'observacoes'     => $obs,
            'desconto'        => (float) ($detalhe['valor_desconto'] ?? 0),
            'acrescimo'       => 0,
            'valor_pago'      => $detalhe['valor_recebido'] !== null ? (float) $detalhe['valor_recebido'] : (float) ($detalhe['valor_total'] ?? 0),
            'items'           => $items,
        ];
    }

    /**
     * Trata uma resposta de erro do ERP conforme a classe da falha.
     * Devolve a classe aplicada, para o caller montar o relatório.
     */
    private static function tratarFalha(int $vendaId, array $resp): string
    {
        $classe = ErpClient::classificarFalha($resp);
        $erro   = (string) ($resp['erro'] ?? 'erro desconhecido');
        $status = (int) ($resp['status'] ?? 0);

        switch ($classe) {
            case ErpClient::FALHA_AMBIENTE:
                // Não marca a venda: o problema é a configuração, e a venda
                // está íntegra. Pausa a fila inteira e alerta — ao corrigir a
                // config, tudo retoma sozinho.
                $motivo = sprintf(
                    'Envio ao ERP pausado: %s (HTTP %d). A venda NÃO foi rejeitada — '
                    . 'corrija a configuração (PDV_NOME cadastrado no ERP, token, URL) '
                    . 'e o envio retoma automaticamente.',
                    $erro,
                    $status
                );
                PausaEnvio::pausar($resp['codigo_erro'] ?? ('http_' . $status), $motivo);
                Logger::erro('Envio ao ERP pausado por erro de ambiente', [
                    'venda_id' => $vendaId,
                    'status'   => $status,
                    'erro'     => $erro,
                ]);
                break;

            case ErpClient::FALHA_PAYLOAD:
                Venda::rejeitar($vendaId, sprintf('HTTP %d: %s', $status, $erro));
                Logger::erro('Venda rejeitada pelo ERP', [
                    'venda_id' => $vendaId,
                    'status'   => $status,
                    'erro'     => $erro,
                ]);
                break;

            default: // FALHA_TEMPORARIA
                Venda::registrarFalhaEnvio($vendaId, sprintf('HTTP %d: %s', $status, $erro));
                Logger::alerta('Sync: falha temporária ao enviar venda', [
                    'venda_id' => $vendaId,
                    'status'   => $status,
                    'erro'     => $erro,
                ]);
                break;
        }

        return $classe;
    }
}
