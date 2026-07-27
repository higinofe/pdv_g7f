<?php
namespace App\Models;

use App\Helpers\Database;

/**
 * Comanda — espelho local do cadastro de comandas do ERP.
 *
 * O PDV NÃO opera comandas: não lança itens, não baixa comanda no caixa.
 * A única coisa que sobrou é a importação (ComandaSync → /api/pdv/comandas?pdv=),
 * que popula a tabela `comandas` para consulta/conferência.
 */
class Comanda
{
    public static function porCodigo(string $codigo): ?array
    {
        $codigo = trim($codigo);
        if ($codigo === '') return null;

        $stmt = Database::pdo()->prepare(
            'SELECT * FROM comandas WHERE codigo = ? LIMIT 1'
        );
        $stmt->execute([$codigo]);
        return $stmt->fetch() ?: null;
    }

    /** Lista de comandas importadas do ERP (conferência / debug). */
    public static function listarAbertas(): array
    {
        $stmt = Database::pdo()->query(
            "SELECT id, codigo, descricao, criado_em
               FROM comandas
              WHERE status = 'aberta'
              ORDER BY codigo ASC"
        );
        return $stmt->fetchAll();
    }

    /**
     * Cria (ou atualiza) uma comanda vinda do ERP. Usa o `codigo` como chave —
     * permite o ERP "ressincronizar" sem duplicar.
     */
    public static function upsertDoErp(array $dadosErp): int
    {
        $codigo    = (string)($dadosErp['codigo'] ?? $dadosErp['numero'] ?? '');
        $erpId     = isset($dadosErp['id']) ? (int) $dadosErp['id'] : null;
        // ERP B7F devolve `titulo`; outros sistemas usam descricao/nome/mesa.
        $descricao = (string)($dadosErp['titulo'] ?? $dadosErp['descricao'] ?? $dadosErp['nome'] ?? $dadosErp['mesa'] ?? '');
        $status    = (string)($dadosErp['status'] ?? 'aberta');

        if ($codigo === '') {
            throw new \InvalidArgumentException('Comanda do ERP sem código');
        }

        $pdo = Database::pdo();
        $existente = self::porCodigo($codigo);

        if ($existente) {
            $now = Database::now();
            $stmt = $pdo->prepare(
                'UPDATE comandas
                    SET erp_id          = COALESCE(?, erp_id),
                        descricao       = ?,
                        sincronizado_em = ?,
                        atualizado_em   = ?
                  WHERE id = ?'
            );
            $stmt->execute([$erpId, $descricao, $now, $now, (int)$existente['id']]);
            return (int) $existente['id'];
        }

        $stmt = $pdo->prepare(
            'INSERT INTO comandas (codigo, erp_id, descricao, status, sincronizado_em)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$codigo, $erpId, $descricao, $status, Database::now()]);
        return (int) $pdo->lastInsertId();
    }
}
