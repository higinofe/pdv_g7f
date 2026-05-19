<?php
namespace App\Services;

use App\Helpers\Database;
use App\Helpers\Logger;
use PDO;

/**
 * Drena vendas acumuladas no SQLite local durante um outage (modo
 * cliente_offline) para o MariaDB do PDV servidor.
 *
 * Cenário: PDV cliente perde conexão com servidor. Operador continua
 * vendendo — vendas vão pro SQLite local (porque Database::pdo() em
 * modo cliente_offline retorna o SQLite local). Quando o servidor
 * volta, o drain copia essas vendas para o MariaDB.
 *
 * Limitações conhecidas da versão minimal:
 *   - Sessão de caixa do outage NÃO é replicada (sessao_id vai NULL no servidor).
 *     O fechamento de caixa local continua sendo enviado ao ERP normalmente.
 *   - IDs locais NÃO são preservados; o MariaDB gera novos. Outras tabelas
 *     que referenciam venda_id local (ex.: comandas.venda_id, se houve baixa
 *     durante outage) precisarão de reconciliação manual.
 *
 * Idempotência: usa `vendas_drenadas` table no SQLite local pra marcar quais
 * vendas já foram replicadas — assim chamar drenar() duas vezes não duplica.
 */
class OutboxSync
{
    /** Quantas vendas estão no SQLite local aguardando drenagem. */
    public static function contarPendentes(): int
    {
        // Só conta quando estamos em modo cliente — em standalone o SQLite
        // local É o banco oficial; em servidor ele está vazio ou só com
        // configs locais.
        if (!self::modoSuportaDrenagem(/*incluiOffline*/ true)) return 0;

        $local = Database::pdoLocal();
        try {
            $sql = "SELECT COUNT(*) FROM vendas v
                    LEFT JOIN vendas_drenadas d ON d.venda_local_id = v.id
                    WHERE d.venda_local_id IS NULL";
            return (int) $local->query($sql)->fetchColumn();
        } catch (\Throwable $e) {
            // Tabela vendas_drenadas ainda não foi criada (1ª invocação).
            self::garantirTabelaControle($local);
            return (int) $local->query('SELECT COUNT(*) FROM vendas')->fetchColumn();
        }
    }

    /**
     * Drena vendas locais pendentes pro servidor.
     * Requer Database::modo() == cliente_online — ou seja, MariaDB respondendo.
     * Retorna array com 'drenadas', 'falhas' e 'mensagem'.
     */
    public static function drenar(): array
    {
        if (Database::modo() !== Database::MODO_CLIENTE_ONLINE) {
            $info = Database::infoServidor();
            return [
                'ok'        => false,
                'drenadas'  => 0,
                'falhas'    => 0,
                'mensagem'  => sprintf(
                    'Drenagem requer PDV servidor (%s:%d) online. Modo atual: %s.',
                    $info['host'], $info['porta'], Database::modo()
                ),
            ];
        }

        $local    = Database::pdoLocal();
        $servidor = Database::pdo();
        self::garantirTabelaControle($local);

        $vendasLocais = $local->query(
            "SELECT v.* FROM vendas v
              LEFT JOIN vendas_drenadas d ON d.venda_local_id = v.id
              WHERE d.venda_local_id IS NULL
              ORDER BY v.id"
        )->fetchAll();

        if (empty($vendasLocais)) {
            return ['ok' => true, 'drenadas' => 0, 'falhas' => 0, 'mensagem' => 'Nenhuma venda pendente.'];
        }

        $stmtItens     = $local->prepare('SELECT * FROM venda_itens WHERE venda_id = ? ORDER BY id');
        $stmtPag       = $local->prepare('SELECT * FROM venda_pagamentos WHERE venda_id = ? ORDER BY ordem, id');
        $stmtMarcar    = $local->prepare('INSERT INTO vendas_drenadas (venda_local_id, venda_servidor_id, drenado_em) VALUES (?, ?, ?)');

        $drenadas = 0;
        $falhas   = 0;
        $erros    = [];

        foreach ($vendasLocais as $vl) {
            try {
                $stmtItens->execute([$vl['id']]);
                $itens = $stmtItens->fetchAll();
                $stmtPag->execute([$vl['id']]);
                $pagamentos = $stmtPag->fetchAll();

                $servidor->beginTransaction();
                try {
                    // Insere venda no servidor — sem sessao_id (não dá pra
                    // reconciliar a sessão do outage) e sem o id local.
                    $ins = $servidor->prepare(
                        'INSERT INTO vendas
                            (operador_id, pdv_id, sessao_id, numero_pedido_erp,
                             forma_pagamento, valor_total, valor_desconto,
                             valor_recebido, valor_troco, status, criado_em, atualizado_em)
                         VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $ins->execute([
                        $vl['operador_id'], $vl['pdv_id'], $vl['numero_pedido_erp'],
                        $vl['forma_pagamento'], $vl['valor_total'], $vl['valor_desconto'],
                        $vl['valor_recebido'], $vl['valor_troco'], $vl['status'],
                        $vl['criado_em'], $vl['atualizado_em'],
                    ]);
                    $vendaServidorId = (int) $servidor->lastInsertId();

                    $insIt = $servidor->prepare(
                        'INSERT INTO venda_itens
                            (venda_id, produto_codigo, produto_erp_id, descricao,
                             quantidade, preco_unitario, desconto, subtotal)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    foreach ($itens as $it) {
                        $insIt->execute([
                            $vendaServidorId, $it['produto_codigo'], $it['produto_erp_id'],
                            $it['descricao'], $it['quantidade'], $it['preco_unitario'],
                            $it['desconto'], $it['subtotal'],
                        ]);
                    }

                    $insPag = $servidor->prepare(
                        'INSERT INTO venda_pagamentos (venda_id, forma, valor, ordem) VALUES (?, ?, ?, ?)'
                    );
                    foreach ($pagamentos as $p) {
                        $insPag->execute([$vendaServidorId, $p['forma'], $p['valor'], $p['ordem']]);
                    }

                    $servidor->commit();
                } catch (\Throwable $e) {
                    $servidor->rollBack();
                    throw $e;
                }

                $stmtMarcar->execute([(int) $vl['id'], $vendaServidorId, Database::now()]);
                $drenadas++;
            } catch (\Throwable $e) {
                $falhas++;
                $erros[] = sprintf('venda local %d: %s', $vl['id'], $e->getMessage());
                Logger::erro('Falha ao drenar venda local', [
                    'venda_local_id' => $vl['id'],
                    'erro'           => $e->getMessage(),
                ]);
                // Não interrompe — tenta as próximas. Próxima execução tentará
                // de novo só as que falharam.
            }
        }

        $msg = sprintf('%d venda(s) replicada(s) ao servidor.', $drenadas);
        if ($falhas > 0) $msg .= sprintf(' %d falha(s): %s', $falhas, implode('; ', array_slice($erros, 0, 3)));

        return [
            'ok'       => $falhas === 0,
            'drenadas' => $drenadas,
            'falhas'   => $falhas,
            'erros'    => $erros,
            'mensagem' => $msg,
        ];
    }

    /** Modo do banco permite ter pendentes drenáveis? */
    private static function modoSuportaDrenagem(bool $incluiOffline = false): bool
    {
        $modo = Database::modo();
        if ($modo === Database::MODO_CLIENTE_ONLINE)  return true;
        if ($incluiOffline && $modo === Database::MODO_CLIENTE_OFFLINE) return true;
        return false;
    }

    /** Cria a tabela de controle no SQLite local se ainda não existir. */
    private static function garantirTabelaControle(PDO $local): void
    {
        $local->exec(
            'CREATE TABLE IF NOT EXISTS vendas_drenadas (
                venda_local_id    INTEGER PRIMARY KEY,
                venda_servidor_id INTEGER NOT NULL,
                drenado_em        TEXT NOT NULL
            )'
        );
    }
}
