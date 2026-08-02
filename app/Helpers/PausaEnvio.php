<?php
namespace App\Helpers;

use App\Models\Configuracao;

/**
 * Pausa global do envio ao ERP por erro de AMBIENTE.
 *
 * Existe para separar duas coisas que o código antes confundia:
 *
 *   - erro de PAYLOAD (400/422): a venda em si é inválida. Culpa do dado.
 *     Marca-se a venda como rejeitada e segue com as outras.
 *
 *   - erro de AMBIENTE (pdv_nao_cadastrado, 401, 403, 404): a venda está
 *     correta, quem está errado é a configuração. Rejeitar seria péssimo — um
 *     PDV_NOME digitado errado transformaria centenas de vendas boas em
 *     rejeitadas definitivas, e cada uma precisaria ser resgatada à mão depois
 *     de corrigir o nome.
 *
 * Por isso o erro de ambiente NÃO marca venda nenhuma: grava uma pausa global
 * com o motivo. O cron para de tentar (não martela a API com erro garantido),
 * o operador vê o alerta, e ao corrigir a configuração a fila inteira retoma
 * sozinha.
 *
 * A pausa tem TTL para se auto-curar caso o problema tenha sido resolvido do
 * lado do ERP, sem ninguém mexer na configuração daqui.
 */
class PausaEnvio
{
    private const CHAVE = 'runtime.envio_erp_pausado';
    private const TTL   = 600; // 10 min

    /**
     * Pausa o envio. $codigo é o identificador técnico (ex.: 'pdv_nao_cadastrado',
     * 'http_401') e $motivo é a mensagem pronta para o operador.
     */
    public static function pausar(string $codigo, string $motivo): void
    {
        try {
            Configuracao::set(self::CHAVE, (string) json_encode([
                'ate'    => time() + self::TTL,
                'codigo' => $codigo,
                'motivo' => $motivo,
            ], JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            // Não conseguir gravar a pausa só devolve o comportamento antigo
            // (tenta de novo no próximo cron). Degrada, não quebra.
        }
    }

    /**
     * Motivo da pausa vigente, ou null quando o envio está liberado.
     * Pausa expirada conta como liberada — a próxima tentativa sonda de novo.
     */
    public static function motivoVigente(): ?string
    {
        $dados = self::ler();
        if ($dados === null) return null;
        if ($dados['ate'] - time() <= 0) return null;

        return $dados['motivo'];
    }

    /** Código técnico da pausa vigente (para a UI decidir o que mostrar). */
    public static function codigoVigente(): ?string
    {
        $dados = self::ler();
        if ($dados === null || $dados['ate'] - time() <= 0) return null;
        return $dados['codigo'];
    }

    /** Segundos restantes da pausa (0 quando não há pausa). */
    public static function segundosRestantes(): int
    {
        $dados = self::ler();
        if ($dados === null) return 0;
        return max(0, $dados['ate'] - time());
    }

    /**
     * Libera o envio. Chamado ao salvar configuração — é o que faz a fila
     * retomar imediatamente depois de o operador corrigir o que estava errado,
     * sem esperar o TTL.
     */
    public static function retomar(): void
    {
        try {
            Database::pdoLocal()
                ->prepare('DELETE FROM configuracoes WHERE chave = ?')
                ->execute([self::CHAVE]);
        } catch (\Throwable $e) {
            // silencioso de propósito
        }
    }

    /** @return array{ate:int,codigo:string,motivo:string}|null */
    private static function ler(): ?array
    {
        try {
            $valor = Configuracao::get(self::CHAVE);
            if ($valor === null) return null;

            $dados = json_decode($valor, true);
            if (!is_array($dados) || !isset($dados['ate'])) return null;

            return [
                'ate'    => (int) $dados['ate'],
                'codigo' => (string) ($dados['codigo'] ?? ''),
                'motivo' => (string) ($dados['motivo'] ?? ''),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }
}
