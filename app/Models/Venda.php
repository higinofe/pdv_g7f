<?php
namespace App\Models;

use App\Helpers\Database;

/**
 * Venda — cabeçalho e itens armazenados no SQLite.
 * Status:
 *   - pendente          → ainda não enviada ao ERP (offline)
 *   - finalizada        → enviada e confirmada pelo ERP
 *   - cupom_transmitido → cupom fiscal já transmitido
 *   - cancelada         → venda cancelada
 */
class Venda
{
    /** Teto de tentativas para erros TEMPORÁRIOS (rede, 5xx) antes de desistir. */
    public const MAX_TENTATIVAS = 20;

    /**
     * UUID v4 aleatório, usado como chave de idempotência no ERP.
     *
     * Aleatório e não derivado de propósito. A versão anterior derivava de
     * (pdv_id + id local), o que trazia dois problemas: o id muda quando a
     * venda é replicada pro banco central (gerando uuids diferentes para a
     * mesma venda, justamente no caso em que o ERP precisava deduplicar), e a
     * unicidade passava a depender de o PDV_ID estar configurado corretamente
     * em cada máquina — sendo que o default de fábrica é '001' para todas.
     *
     * Como agora o uuid é PERSISTIDO na criação, o determinismo não serve mais
     * para nada: ninguém precisa recalculá-lo.
     */
    public static function gerarUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); // versão 4
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); // variante
        return self::formatarUuid(bin2hex($bytes));
    }

    /**
     * Fórmula ANTIGA (determinística por pdv+id). Mantida só para o backfill
     * das vendas que já existiam: o uuid gerado aqui é o mesmo que já foi
     * enviado ao ERP dentro de `observacoes`, o que preserva a rastreabilidade
     * e permite ao ERP casar a limpeza retroativa de duplicatas.
     *
     * NÃO usar para vendas novas — ver gerarUuid().
     */
    public static function uuidLegado(string $pdv, int $vendaId): string
    {
        $bytes = hash('sha256', "pdv-{$pdv}-venda-{$vendaId}", true);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return self::formatarUuid(bin2hex(substr($bytes, 0, 16)));
    }

    private static function formatarUuid(string $hex): string
    {
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    /**
     * Cria a venda + itens + pagamentos em uma única transação.
     * Retorna o ID local da venda.
     *
     * O cabeçalho aceita:
     *  - 'pagamentos' => [['forma'=>x,'valor'=>y], ...]  (formato novo, pagamento misto)
     *  - 'forma_pagamento' => x (fallback p/ pagamento único, gera 1 linha em venda_pagamentos)
     *
     * `vendas.forma_pagamento` vira "misto" quando há mais de uma forma — quem
     * precisa do detalhe lê `venda_pagamentos`.
     */
    public static function criar(array $cabecalho, array $itens): int
    {
        $pagamentos = self::normalizarPagamentos($cabecalho);

        $somaPagamentos = 0.0;
        foreach ($pagamentos as $p) $somaPagamentos += (float)$p['valor'];

        $valorTotal = (float)($cabecalho['valor_total'] ?? 0);
        $formaConsolidada = count($pagamentos) > 1
            ? 'misto'
            : (string)($pagamentos[0]['forma'] ?? 'outros');

        // valor_recebido = soma dos pagamentos; valor_troco = excesso sobre o
        // total (só faz sentido quando há dinheiro no mix, mas guardamos do
        // mesmo jeito — quem consome decide se exibe).
        $valorRecebido = isset($cabecalho['valor_recebido'])
            ? (float)$cabecalho['valor_recebido']
            : $somaPagamentos;
        $valorTroco = isset($cabecalho['valor_troco'])
            ? (float)$cabecalho['valor_troco']
            : max(0.0, $somaPagamentos - $valorTotal);

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            // enviado_central=0 SÓ quando a venda está sendo gravada no SQLite
            // local por causa de uma queda do central — é o único caso em que
            // existe uma cópia a replicar depois. Nos outros modos a linha já
            // nasce onde deve ficar (standalone: o local É o oficial;
            // servidor/cliente_online: escrevemos direto no central).
            $precisaDrenar = Database::modo() === Database::MODO_CLIENTE_OFFLINE ? 0 : 1;

            $stmt = $pdo->prepare(
                'INSERT INTO vendas
                    (operador_id, pdv_id, pdv_nome, sessao_id, forma_pagamento, valor_total,
                     valor_desconto, valor_recebido, valor_troco, status,
                     enviado_erp, enviado_central, uuid)
                 VALUES
                    (:operador_id, :pdv_id, :pdv_nome, :sessao_id, :forma, :total,
                     :desc, :recebido, :troco, :status,
                     0, :enviado_central, :uuid)'
            );
            $stmt->execute([
                ':operador_id' => $cabecalho['operador_id'] ?? null,
                ':pdv_id'      => $cabecalho['pdv_id'] ?? null,
                ':pdv_nome'    => $cabecalho['pdv_nome'] ?? null,
                ':sessao_id'   => $cabecalho['sessao_id'] ?? null,
                ':forma'       => $formaConsolidada,
                ':total'       => $valorTotal,
                ':desc'        => (float)($cabecalho['valor_desconto'] ?? 0),
                ':recebido'    => $valorRecebido,
                ':troco'       => $valorTroco,
                ':status'      => $cabecalho['status'] ?? 'pendente',
                ':enviado_central' => $precisaDrenar,
                // Gerado AQUI, uma única vez. Daqui pra frente acompanha a
                // venda imutável, inclusive na replicação pro banco central.
                ':uuid'        => self::gerarUuid(),
            ]);
            $vendaId = (int) $pdo->lastInsertId();

            $stmtPag = $pdo->prepare(
                'INSERT INTO venda_pagamentos (venda_id, forma, valor, ordem)
                 VALUES (?, ?, ?, ?)'
            );
            foreach ($pagamentos as $i => $p) {
                $stmtPag->execute([$vendaId, $p['forma'], (float)$p['valor'], $i]);
            }

            $stmtItem = $pdo->prepare(
                'INSERT INTO venda_itens
                    (venda_id, produto_erp_id, produto_codigo, descricao, quantidade,
                     preco_unitario, desconto, subtotal)
                 VALUES
                    (:venda_id, :erp_id, :codigo, :descricao, :qtd, :preco, :desc, :sub)'
            );

            foreach ($itens as $item) {
                $qtd      = (float)($item['quantidade'] ?? 1);
                $preco    = (float)($item['preco_unitario'] ?? 0);
                $desconto = (float)($item['desconto'] ?? 0);
                $subtotal = isset($item['subtotal'])
                    ? (float)$item['subtotal']
                    : ($qtd * $preco) - $desconto;

                $stmtItem->execute([
                    ':venda_id'  => $vendaId,
                    ':erp_id'    => isset($item['produto_erp_id']) ? (int)$item['produto_erp_id'] : null,
                    ':codigo'    => (string)($item['produto_codigo'] ?? ''),
                    ':descricao' => (string)($item['descricao'] ?? ''),
                    ':qtd'       => $qtd,
                    ':preco'     => $preco,
                    ':desc'      => $desconto,
                    ':sub'       => $subtotal,
                ]);
            }

            $pdo->commit();
            return $vendaId;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Padroniza a lista de pagamentos a partir do cabeçalho recebido:
     *  - Se vier `pagamentos[]`: usa, filtrando formas inválidas e valores não-positivos.
     *  - Senão, se vier `forma_pagamento`: monta lista de 1 pagamento com valor_total.
     */
    public static function normalizarPagamentos(array $cabecalho): array
    {
        $formasOk = ['dinheiro', 'debito', 'credito', 'pix', 'outros'];
        $lista = [];

        if (!empty($cabecalho['pagamentos']) && is_array($cabecalho['pagamentos'])) {
            foreach ($cabecalho['pagamentos'] as $p) {
                if (!is_array($p)) continue;
                $forma = (string)($p['forma'] ?? '');
                $valor = (float)($p['valor'] ?? 0);
                if (!in_array($forma, $formasOk, true) || $valor <= 0) continue;
                $lista[] = ['forma' => $forma, 'valor' => $valor];
            }
        }

        if (empty($lista)) {
            $forma = (string)($cabecalho['forma_pagamento'] ?? 'outros');
            if (!in_array($forma, $formasOk, true)) $forma = 'outros';
            $valor = isset($cabecalho['valor_recebido']) && (float)$cabecalho['valor_recebido'] > 0
                ? (float)$cabecalho['valor_recebido']
                : (float)($cabecalho['valor_total'] ?? 0);
            $lista[] = ['forma' => $forma, 'valor' => $valor];
        }

        return $lista;
    }

    /** Lista os pagamentos de uma venda. */
    public static function pagamentos(int $vendaId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT forma, valor, ordem FROM venda_pagamentos WHERE venda_id = ? ORDER BY ordem, id'
        );
        $stmt->execute([$vendaId]);
        return $stmt->fetchAll();
    }

    public static function porId(int $id): ?array
    {
        $pdo  = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM vendas WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $venda = $stmt->fetch();
        if (!$venda) return null;

        $stmt = $pdo->prepare('SELECT * FROM venda_itens WHERE venda_id = ? ORDER BY id');
        $stmt->execute([$id]);
        $venda['itens'] = $stmt->fetchAll();
        return $venda;
    }

    public static function atualizarStatus(int $id, string $status, ?string $numeroPedidoErp = null): void
    {
        // 'finalizada'/'cupom_transmitido' só são atingidos depois que a API
        // confirmou, então marcam enviado_erp — que é o que impede o reenvio.
        // Mantemos `status` atualizado porque a UI e os relatórios leem dele.
        $confirmaErp = in_array($status, ['finalizada', 'cupom_transmitido'], true);

        // A flag só é LIGADA, nunca desligada — daí montar o SET condicionalmente
        // em vez de usar CASE. E não tente `CASE WHEN :param = 1`: execute()
        // liga todo parâmetro como TEXT, e no SQLite '1' = 1 é FALSO (classes de
        // armazenamento diferentes), então a condição nunca dispararia.
        $sql = 'UPDATE vendas
                   SET status = :status,
                       numero_pedido_erp = COALESCE(:num, numero_pedido_erp),
                       atualizado_em = :now';
        if ($confirmaErp) {
            $sql .= ', enviado_erp = 1';
        }
        $sql .= ' WHERE id = :id';

        Database::pdo()->prepare($sql)->execute([
            ':status' => $status,
            ':num'    => $numeroPedidoErp,
            ':now'    => Database::now(),
            ':id'     => $id,
        ]);
    }

    /**
     * Registra uma falha TEMPORÁRIA (rede, 5xx): incrementa o contador e guarda
     * o erro, mas mantém a venda na fila. Ao passar de MAX_TENTATIVAS a venda é
     * rejeitada, para não ficar tentando para sempre — era o comportamento
     * antigo, e a própria equipe do ERP apontou que martelava a API deles.
     */
    public static function registrarFalhaEnvio(int $id, string $erro): void
    {
        $pdo = Database::pdo();
        $pdo->prepare(
            'UPDATE vendas
                SET tentativas_envio = COALESCE(tentativas_envio, 0) + 1,
                    ultimo_erro      = :erro,
                    atualizado_em    = :now
              WHERE id = :id'
        )->execute([':erro' => mb_substr($erro, 0, 500), ':now' => Database::now(), ':id' => $id]);

        $stmt = $pdo->prepare('SELECT tentativas_envio FROM vendas WHERE id = ?');
        $stmt->execute([$id]);
        if ((int) $stmt->fetchColumn() >= self::MAX_TENTATIVAS) {
            self::rejeitar($id, sprintf(
                'Desistindo após %d tentativas. Último erro: %s',
                self::MAX_TENTATIVAS,
                $erro
            ));
        }
    }

    /**
     * Marca a venda como REJEITADA: o ERP recusou o conteúdo (400/422) e
     * reenviar igual não vai ajudar. Sai da fila automática, mas continua
     * recuperável por ação explícita do operador (ver reenfileirar()) — pode
     * haver correção no cadastro do ERP que torne a venda válida depois.
     */
    public static function rejeitar(int $id, string $erro): void
    {
        Database::pdo()->prepare(
            "UPDATE vendas
                SET status        = 'rejeitada',
                    ultimo_erro   = :erro,
                    atualizado_em = :now
              WHERE id = :id"
        )->execute([':erro' => mb_substr($erro, 0, 500), ':now' => Database::now(), ':id' => $id]);
    }

    /**
     * Devolve uma venda rejeitada para a fila de envio, zerando o contador.
     * É o caminho de recuperação depois de o operador corrigir a causa.
     */
    public static function reenfileirar(int $id): void
    {
        Database::pdo()->prepare(
            "UPDATE vendas
                SET status           = 'pendente',
                    tentativas_envio = 0,
                    ultimo_erro      = NULL,
                    atualizado_em    = :now
              WHERE id = :id AND enviado_erp = 0"
        )->execute([':now' => Database::now(), ':id' => $id]);
    }

    /** Vendas rejeitadas — para a UI listar e o operador reenviar. */
    public static function rejeitadas(): array
    {
        return Database::pdo()->query(
            "SELECT id, pdv_id, valor_total, tentativas_envio, ultimo_erro, criado_em
               FROM vendas
              WHERE status = 'rejeitada' AND enviado_erp = 0
              ORDER BY id DESC"
        )->fetchAll();
    }

    /**
     * Vendas que ainda precisam ir para a API do ERP.
     *
     * Filtra por `enviado_erp = 0` e não por `status='pendente'`: os dois
     * destinos (API e banco central) são independentes, e uma venda drenada de
     * um terminal pode chegar ao central já com enviado_erp=1 — foi enviada
     * pelo próprio terminal durante a queda. Só o flag sabe disso; o status,
     * não.
     *
     * No PDV central este SELECT varre também as vendas dos terminais, porque
     * lê da conexão primária (o banco compartilhado) — é o que faz a regra
     * "só o central fala com a API" funcionar sem código de relay.
     */
    public static function pendentes(): array
    {
        // 'rejeitada' fica fora: o ERP recusou o conteúdo e reenviar igual só
        // repetiria o erro. Volta à fila por ação do operador (reenfileirar).
        $stmt = Database::pdo()->query(
            "SELECT * FROM vendas
              WHERE enviado_erp = 0
                AND status NOT IN ('cancelada', 'rejeitada')
              ORDER BY id"
        );
        return $stmt->fetchAll();
    }
}
