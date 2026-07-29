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
 * REGRA IMPORTANTE (v7): a drenagem acontece SEMPRE, independente de a venda
 * já ter sido enviada à API do ERP durante a queda. É tentador pular ("a API já
 * tem o dado"), mas o banco central não é espelho do ERP: é a base do
 * fechamento de caixa (Caixa::snapshotFechamento lê vendas/venda_pagamentos
 * dele) e da auditoria. Uma venda que só foi pra API não entraria no
 * fechamento, o caixa acusaria diferença falsa, e o fechamento enviado ao ERP
 * contradiria as vendas que o próprio ERP já aceitou.
 *
 * O que evita a duplicata no ERP é a flag `enviado_erp`, copiada junto com a
 * linha: o central recebe a venda já marcada e o cron dele não reenvia.
 *
 * Limitações conhecidas da versão minimal:
 *   - Sessão de caixa do outage NÃO é replicada (sessao_id vai NULL no servidor).
 *     O fechamento de caixa local continua sendo enviado ao ERP normalmente.
 *   - IDs locais NÃO são preservados; o MariaDB gera novos. Outras tabelas
 *     que referenciem venda_id local precisarão de reconciliação manual.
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
        self::garantirTabelaControle($local);
        return (int) $local->query(self::SQL_PENDENTES_COUNT)->fetchColumn();
    }

    /**
     * Critério de "falta drenar": a flag na própria linha, com a tabela de
     * controle como rede de segurança para a janela em que o INSERT no central
     * já commitou mas a marcação local ainda não.
     */
    private const SQL_PENDENTES = "SELECT v.* FROM vendas v
              LEFT JOIN vendas_drenadas d ON d.venda_local_id = v.id
              WHERE v.enviado_central = 0
                AND d.venda_local_id IS NULL
              ORDER BY v.id";

    private const SQL_PENDENTES_COUNT = "SELECT COUNT(*) FROM vendas v
              LEFT JOIN vendas_drenadas d ON d.venda_local_id = v.id
              WHERE v.enviado_central = 0
                AND d.venda_local_id IS NULL";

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

        $vendasLocais = $local->query(self::SQL_PENDENTES)->fetchAll();

        if (empty($vendasLocais)) {
            return ['ok' => true, 'drenadas' => 0, 'falhas' => 0, 'mensagem' => 'Nenhuma venda pendente.'];
        }

        $stmtItens     = $local->prepare('SELECT * FROM venda_itens WHERE venda_id = ? ORDER BY id');
        $stmtPag       = $local->prepare('SELECT * FROM venda_pagamentos WHERE venda_id = ? ORDER BY ordem, id');
        $stmtMarcar    = $local->prepare('INSERT INTO vendas_drenadas (venda_local_id, venda_servidor_id, drenado_em) VALUES (?, ?, ?)');
        $stmtFlag      = $local->prepare('UPDATE vendas SET enviado_central = 1 WHERE id = ?');

        $drenadas = 0;
        $falhas   = 0;
        $erros    = [];

        foreach ($vendasLocais as $vl) {
            try {
                $stmtItens->execute([$vl['id']]);
                $itens = $stmtItens->fetchAll();
                $stmtPag->execute([$vl['id']]);
                $pagamentos = $stmtPag->fetchAll();

                // Resolve a sessão ANTES de abrir a transação da venda: a criação
                // da sessão no central é uma operação própria e não deve ser
                // desfeita se a venda falhar (as próximas vendas da mesma sessão
                // vão reaproveitá-la).
                $sessaoCentralId = self::resolverSessaoNoCentral(
                    $local,
                    $servidor,
                    isset($vl['sessao_id']) ? (int) $vl['sessao_id'] : null
                );

                $servidor->beginTransaction();
                try {
                    // sessao_id agora é RESOLVIDO em vez de ir NULL: sem isso a
                    // venda da contingência não entrava em nenhum fechamento — o
                    // dinheiro ficava na gaveta e o caixa acusava sobra.
                    // enviado_erp É COPIADO: se o terminal já mandou essa venda
                    // pra API durante a queda, a linha chega ao central já
                    // marcada e o cron dele NÃO reenvia. É assim que se evita
                    // duplicata no ERP sem deixar de gravar no central.
                    // enviado_central=1 porque, aqui, a linha passa a existir nele.
                    // O `uuid` VIAJA COM A LINHA — é a razão de ele ser gerado na
                    // criação e não no envio. Sem isso o central geraria uma
                    // chave de idempotência diferente (o id local não sobrevive
                    // à replicação) e o ERP não conseguiria deduplicar a venda
                    // que o terminal já tinha enviado durante a queda.
                    //
                    // O UNIQUE em vendas.uuid no central também funciona como
                    // rede de segurança: uma drenagem repetida colide em vez de
                    // criar linha duplicada.
                    $ins = $servidor->prepare(
                        'INSERT INTO vendas
                            (operador_id, pdv_id, pdv_nome, sessao_id, numero_pedido_erp,
                             forma_pagamento, valor_total, valor_desconto,
                             valor_recebido, valor_troco, status,
                             enviado_erp, enviado_central, uuid,
                             tentativas_envio, ultimo_erro, criado_em, atualizado_em)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)'
                    );
                    $ins->execute([
                        $vl['operador_id'], $vl['pdv_id'], $vl['pdv_nome'] ?? null,
                        $sessaoCentralId,
                        $vl['numero_pedido_erp'],
                        $vl['forma_pagamento'], $vl['valor_total'], $vl['valor_desconto'],
                        $vl['valor_recebido'], $vl['valor_troco'], $vl['status'],
                        (int) ($vl['enviado_erp'] ?? 0),
                        $vl['uuid'] ?? null,
                        (int) ($vl['tentativas_envio'] ?? 0),
                        $vl['ultimo_erro'] ?? null,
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

                // Marcação local atômica: mapa de auditoria + flag na linha.
                // Se só um dos dois entrasse, a próxima execução reavaliaria a
                // venda — o LEFT JOIN da seleção é o que segura esse caso.
                $local->beginTransaction();
                try {
                    $stmtMarcar->execute([(int) $vl['id'], $vendaServidorId, Database::now()]);
                    $stmtFlag->execute([(int) $vl['id']]);
                    $local->commit();
                } catch (\Throwable $e) {
                    $local->rollBack();
                    throw $e;
                }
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

    /**
     * Descobre (ou cria) no central a sessão correspondente à sessão LOCAL da
     * venda. Devolve o id no central, ou null quando a venda não tem sessão.
     *
     * É aqui que as duas metades da solução de contingência se encontram:
     *
     *   ESPELHO — a sessão nasceu no central e foi espelhada no local enquanto
     *   havia conexão. `sessao_central_id` já está preenchido: só devolve. As
     *   vendas da queda entram na MESMA sessão de antes dela, o fechamento é
     *   único e o dinheiro bate sem remapeamento.
     *
     *   SESSÃO LOCAL — o central caiu antes de o caixa abrir, então não havia o
     *   que espelhar e o operador abriu caixa localmente. A sessão é replicada
     *   no central agora, PRESERVANDO O STATUS: se ainda está aberta, vai como
     *   aberta e passa a ser a sessão corrente do PDV — o operador segue no
     *   mesmo caixa. O `sessao_central_id` gravado converte a linha local em
     *   espelho, e daí pra frente o fluxo é idêntico ao primeiro caso.
     *
     * Idempotente: o `sessao_central_id` gravado faz as vendas seguintes da
     * mesma sessão reaproveitarem o id em vez de criar sessão duplicada.
     */
    private static function resolverSessaoNoCentral(PDO $local, PDO $servidor, ?int $sessaoLocalId): ?int
    {
        if ($sessaoLocalId === null || $sessaoLocalId <= 0) {
            return null;
        }

        $stmt = $local->prepare('SELECT * FROM sessoes_caixa WHERE id = ? LIMIT 1');
        $stmt->execute([$sessaoLocalId]);
        $s = $stmt->fetch();
        if (!$s) {
            return null;
        }
        if (!empty($s['sessao_central_id'])) {
            return (int) $s['sessao_central_id'];
        }

        // Drenagem interrompida no meio: se uma tentativa anterior já inseriu a
        // sessão no central mas morreu antes de gravar `sessao_central_id` aqui,
        // o uuid a reencontra e a linha é adotada em vez de duplicada.
        //
        // Vale mais do que parece: com o índice único em `uuid`, sem esta busca a
        // retentativa passaria a bater na constraint e a drenagem daquele terminal
        // ficaria travada para sempre. Antes da Fase 8 ela criava uma sessão
        // duplicada em silêncio — errado dos dois jeitos, agora é auto-curável.
        if (!empty($s['uuid'])) {
            $st = $servidor->prepare('SELECT id FROM sessoes_caixa WHERE uuid = ? LIMIT 1');
            $st->execute([$s['uuid']]);
            $existente = (int) ($st->fetchColumn() ?: 0);
            if ($existente > 0) {
                $local->prepare('UPDATE sessoes_caixa SET sessao_central_id = ? WHERE id = ?')
                      ->execute([$existente, $sessaoLocalId]);
                Logger::alerta('Sessão já existia no central — adotada pelo uuid', [
                    'sessao_local_id'   => $sessaoLocalId,
                    'sessao_central_id' => $existente,
                    'motivo'            => 'drenagem anterior inseriu a sessão e não gravou o vínculo',
                ]);
                return $existente;
            }
        }

        // Replica a sessão. Copia também o estado de envio do fechamento ao ERP:
        // se o terminal já fechou e transmitiu durante a queda (ele pode ter
        // internet mesmo sem o central), o central precisa saber para não
        // reenviar o mesmo fechamento.
        // `uuid` viaja junto com a linha — é o que mantém a chave de idempotência
        // do fechamento estável apesar do id novo aqui no central. Sem isso, o
        // central recalcularia o uuid pelo id dele e o ERP receberia o mesmo
        // fechamento como se fosse outro.
        //
        // ⚠️ Ao mexer nesta lista, confira os índices posicionais usados no catch
        // abaixo ($valores[10] = fechado_em, [11] = status). Colunas novas vão no
        // FIM justamente para não deslocá-los.
        $colunas = 'pdv_id, pdv_nome, operador_id, operador_fechamento_id, valor_abertura,
                    valor_fechamento, valor_informado, diferenca, observacao,
                    aberto_em, fechado_em, status, dados_fechamento,
                    enviado_erp_em, numero_fechamento_erp, uuid';
        $valores = [
            $s['pdv_id'], $s['pdv_nome'] ?? null, $s['operador_id'],
            $s['operador_fechamento_id'] ?? null, $s['valor_abertura'],
            $s['valor_fechamento'] ?? null, $s['valor_informado'] ?? null,
            $s['diferenca'] ?? null, $s['observacao'] ?? null,
            $s['aberto_em'], $s['fechado_em'] ?? null, $s['status'],
            $s['dados_fechamento'] ?? null,
            $s['enviado_erp_em'] ?? null, $s['numero_fechamento_erp'] ?? null,
            $s['uuid'] ?? null,
        ];
        $sql = "INSERT INTO sessoes_caixa ({$colunas})
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        try {
            $servidor->prepare($sql)->execute($valores);
            $novoId = (int) $servidor->lastInsertId();
        } catch (\PDOException $e) {
            // Só um motivo esperado: o central já tem sessão ABERTA para este PDV
            // e o índice único rejeitou (alguém abriu caixa lá durante a queda).
            // Replicar como fechada preserva as vendas e o dinheiro; o supervisor
            // fica com duas sessões no dia e um alerta explicando por quê.
            if (!self::violouSessaoAberta($e)) {
                throw $e;
            }
            $valores[11] = 'fechada'; // status
            if (empty($valores[10])) {
                $valores[10] = Database::now(); // fechado_em
            }
            $servidor->prepare($sql)->execute($valores);
            $novoId = (int) $servidor->lastInsertId();

            Logger::alerta('Sessão de contingência replicada como FECHADA', [
                'sessao_local_id'   => $sessaoLocalId,
                'sessao_central_id' => $novoId,
                'motivo'            => 'o central já tinha caixa aberto para este PDV',
                'acao'              => 'confira os dois fechamentos do dia neste PDV',
            ]);
        }

        $local->prepare('UPDATE sessoes_caixa SET sessao_central_id = ? WHERE id = ?')
              ->execute([$novoId, $sessaoLocalId]);

        return $novoId;
    }

    /** A exceção é violação do "uma sessão aberta por PDV"? */
    private static function violouSessaoAberta(\PDOException $e): bool
    {
        $msg = strtolower($e->getMessage());
        return str_contains($msg, 'uniq_sessao_aberta_por_pdv')
            || (str_contains($msg, 'sessoes_caixa') && str_contains($msg, 'unique'))
            || str_contains($msg, 'duplicate entry');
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
