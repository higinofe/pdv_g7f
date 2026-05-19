<?php
namespace App\Helpers;

/**
 * Helpers de feedback ao usuário sobre o estado do banco compartilhado.
 *
 * Quando o PDV está em modo `cliente_offline` (não conseguiu falar com o
 * MariaDB do servidor), operações que dependem de dados compartilhados
 * (comandas, produtos atualizados, fechamentos sincronizados) precisam
 * responder com uma mensagem que identifique:
 *   - QUE PDV está com problema (host:porta)
 *   - QUAL ERRO o driver reportou (timeout, recusou, auth, etc.)
 *   - O QUE o operador pode fazer (verificar servidor, trocar pra standalone, etc.)
 *
 * Em modo `standalone`/`servidor`/`cliente_online`, esses helpers são no-op.
 */
class DbFeedback
{
    /**
     * Aborta a requisição com Response::erro 503 se o PDV cliente estiver
     * em modo offline. Mensagem inclui contexto da operação ("ao buscar
     * comanda", "ao lançar item") + host:porta do servidor + erro do driver.
     *
     * Para operações que TÊM que funcionar com o servidor (lançar item de
     * comanda, finalizar venda que vai pro caixa de outro PDV).
     */
    public static function exigirServidorOnline(string $operacao): void
    {
        $modo = Database::modo();
        if ($modo !== Database::MODO_CLIENTE_OFFLINE) return;

        $info = Database::infoServidor();
        $erro = Database::ultimoErroConexao() ?? 'sem detalhe';

        $msg = sprintf(
            "Não foi possível %s: o PDV servidor (%s:%d) não está respondendo. " .
            "Detalhe: %s. " .
            "Verifique se o PDV servidor está ligado e na mesma rede, ou troque o papel " .
            "deste PDV para 'standalone' em Configurações (Ctrl+,) para operar isolado.",
            $operacao,
            $info['host'],
            $info['porta'],
            $erro
        );

        Logger::erro('Operação bloqueada por banco offline', [
            'operacao' => $operacao,
            'host'     => $info['host'],
            'erro'     => $erro,
        ]);

        Response::erro($msg, 503);
    }

    /**
     * Variante "soft" — não aborta; só devolve a mensagem pra quem chamou
     * decidir o que fazer. Útil quando o endpoint TEM um fallback (ex.:
     * usar o cache local de produtos).
     *
     * Retorna null quando o servidor está OK.
     */
    public static function avisoSeOffline(string $operacao): ?string
    {
        if (Database::modo() !== Database::MODO_CLIENTE_OFFLINE) return null;
        $info = Database::infoServidor();
        return sprintf(
            'Atenção: usando dados locais (PDV servidor %s:%d offline).',
            $info['host'],
            $info['porta']
        );
    }

    /**
     * Tenta envelopar uma chamada que faz IO contra o banco. Se cair com
     * PDOException relacionado a perda de conexão, marca o cliente como
     * offline (forçando reconnect na próxima request) e devolve uma
     * Response::erro com contexto rico.
     */
    public static function envolver(string $operacao, callable $fn)
    {
        try {
            return $fn();
        } catch (\PDOException $e) {
            // Erros de servidor caído (gone away, refused, lost connection).
            // Distingue de erros lógicos (NOT NULL, FK) — esses propagam.
            $msg = $e->getMessage();
            $perdeuConexao = (
                str_contains($msg, 'MySQL server has gone away') ||
                str_contains($msg, 'Lost connection') ||
                str_contains($msg, 'Connection refused') ||
                str_contains($msg, 'Connection timed out') ||
                str_contains($msg, 'No connection could be made')
            );
            if (!$perdeuConexao) throw $e;

            $info = Database::infoServidor();
            $detalhe = sprintf(
                "Conexão com o PDV servidor (%s:%d) caiu durante a operação '%s'. " .
                "Detalhe técnico: %s. " .
                "A operação NÃO foi concluída — repita após confirmar que o servidor voltou.",
                $info['host'], $info['porta'], $operacao, $msg
            );
            Logger::erro('Conexão com servidor caiu durante operação', [
                'operacao' => $operacao,
                'host'     => $info['host'],
                'erro'     => $msg,
            ]);
            Response::erro($detalhe, 503);
        }
        return null; // unreachable
    }
}
