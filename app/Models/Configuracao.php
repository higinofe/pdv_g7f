<?php
namespace App\Models;

use App\Helpers\Database;

/**
 * Acesso chave/valor à tabela `configuracoes`.
 *
 * IMPORTANTE: configs aqui são SEMPRE LOCAIS DO PDV (não compartilhadas no
 * MariaDB do servidor). PDV_ID, PDV_NOME, IP do servidor, token do ERP,
 * hash da senha admin etc. precisam ser específicos do equipamento — por
 * isso usamos `pdoLocal()` em vez de `pdo()`. No modo standalone os dois
 * são o mesmo SQLite; no servidor/cliente, pdoLocal é o SQLite local.
 */
class Configuracao
{
    public static function get(string $chave): ?string
    {
        $stmt = Database::pdoLocal()->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
        $stmt->execute([$chave]);
        $valor = $stmt->fetchColumn();
        return $valor === false ? null : (string) $valor;
    }

    public static function set(string $chave, string $valor): void
    {
        // REPLACE INTO funciona idêntico em SQLite e MySQL — mantém a função
        // single-statement sem precisar de upsert por driver.
        $stmt = Database::pdoLocal()->prepare(
            'REPLACE INTO configuracoes (chave, valor, atualizado_em) VALUES (?, ?, ?)'
        );
        $stmt->execute([$chave, $valor, Database::now()]);
    }
}
