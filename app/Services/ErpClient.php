<?php
namespace App\Services;

use App\Helpers\Env;
use App\Helpers\Logger;

/**
 * Cliente HTTP para a API do ERP (cURL).
 * Encapsula autenticação por Bearer token e o query param `?pdv=<nome>` exigidos
 * por todas as rotas /api/pdv/* do ERP B7F.
 *
 * Para fluxos de "testar conexão" / "salvar configuração", aceita overrides
 * de baseUrl, token e nome do PDV via construtor.
 */
class ErpClient
{
    private string $baseUrl;
    private string $token;
    private string $pdvNome;
    private int    $timeout;

    public function __construct(?string $tokenOverride = null, ?string $pdvOverride = null, ?string $baseUrlOverride = null)
    {
        $this->baseUrl = rtrim((string) ($baseUrlOverride ?? Env::get('API_URL', '')), '/');
        $this->token   = (string) ($tokenOverride ?? Env::get('API_TOKEN', ''));
        $this->pdvNome = (string) ($pdvOverride   ?? Env::get('PDV_NOME', ''));
        $this->timeout = (int) Env::get('HTTP_TIMEOUT', 30);
    }

    public function get(string $endpoint, array $query = []): array
    {
        return $this->executar('GET', $this->montarUrl($endpoint, $query));
    }

    /**
     * $query permite forçar params na URL — em especial `pdv`, usado quando o
     * PDV central reenvia ao ERP uma venda originada em outro PDV (regra: só o
     * central fala com a API). Sem isso a venda seria atribuída ao central.
     */
    public function post(string $endpoint, array $body = [], array $query = []): array
    {
        return $this->executar('POST', $this->montarUrl($endpoint, $query), $body);
    }

    /**
     * Monta o `$query` do POST quando o dado enviado se originou em OUTRO PDV.
     *
     * Regra v7: só o PDV central fala com a API, logo ele reenvia vendas e
     * fechamentos de terminais. O ERP identifica a origem pelo `?pdv=`, que por
     * padrão é o PDV_NOME local — o que atribuiria o dado do terminal ao
     * central. Quando a origem é outro PDV, forçamos o `pdv` dela.
     *
     * Origem local (ou desconhecida): devolve [] e segue valendo o PDV_NOME,
     * ou seja, nenhuma mudança de comportamento em standalone.
     */
    public static function queryOrigem(?string $pdvNome, ?string $pdvId = null): array
    {
        // Caminho normal: a linha tem o nome ERP de quem originou.
        $nome = trim((string) ($pdvNome ?? ''));
        if ($nome !== '') {
            return $nome === (string) Env::get('PDV_NOME', '') ? [] : ['pdv' => $nome];
        }

        // Linha gravada antes de `pdv_nome` existir: cai no pdv_id, que era o
        // melhor disponível. Preserva a correção de atribuição para o legado —
        // errar o nome é melhor que atribuir a venda ao PDV errado.
        $id = trim((string) ($pdvId ?? ''));
        if ($id === '' || $id === (string) Env::get('PDV_ID', '')) {
            return [];
        }
        return ['pdv' => $id];
    }

    /**
     * Anexa o ?pdv=<nome> exigido pela API B7F e quaisquer outros params.
     * Se já existir `pdv` no $query, respeita o que veio (caller pode forçar outro).
     */
    private function montarUrl(string $endpoint, array $query = []): string
    {
        $url = $this->baseUrl . $endpoint;

        if ($this->pdvNome !== '' && !array_key_exists('pdv', $query)) {
            $query = ['pdv' => $this->pdvNome] + $query;
        }
        if ($query) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        return $url;
    }

    /** Faz a chamada e devolve ['status' => int, 'body' => array|null, 'erro' => ?string]. */
    private function executar(string $metodo, string $url, ?array $body = null): array
    {
        if ($this->baseUrl === '') {
            return ['status' => 0, 'body' => null, 'erro' => 'API_URL não configurada'];
        }

        $ch = curl_init();
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json; charset=utf-8',
        ];
        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $metodo,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }

        $resposta = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $erroCurl = curl_error($ch);
        curl_close($ch);

        if ($resposta === false) {
            Logger::erro('Falha cURL no ERP', ['url' => $url, 'erro' => $erroCurl]);
            return [
                'status'      => 0,
                'body'        => null,
                'erro'        => $erroCurl ?: 'Sem conexão com o ERP',
                'codigo_erro' => null,
            ];
        }

        $json = json_decode($resposta, true);

        if ($status >= 400) {
            // O ERP manda o código técnico em `code` (token_ausente,
            // token_invalido, pdv_ausente, pdv_nao_cadastrado, payload_invalido)
            // e a mensagem humana em `message`. Versões anteriores da API usavam
            // só `error`, então aceitamos os dois formatos.
            $codigoErp = null;
            $msgErp    = null;
            if (is_array($json)) {
                if (!empty($json['code']))     $codigoErp = (string) $json['code'];
                elseif (!empty($json['error'])) $codigoErp = (string) $json['error'];

                if (!empty($json['message']))   $msgErp = (string) $json['message'];
                elseif (!empty($json['error'])) $msgErp = (string) $json['error'];
            }

            Logger::erro('Erro HTTP do ERP', [
                'url'    => $url,
                'status' => $status,
                'code'   => $codigoErp,
                'body'   => $resposta,
            ]);

            return [
                'status' => $status,
                'body'   => $json,
                'erro'   => $msgErp ?: ($codigoErp ?: 'ERP retornou HTTP ' . $status),
                // É o que permite distinguir erro de CONFIGURAÇÃO de erro de
                // PAYLOAD — ver ErpClient::classificarFalha().
                'codigo_erro' => $codigoErp,
            ];
        }

        return ['status' => $status, 'body' => $json, 'erro' => null, 'codigo_erro' => null];
    }

    // Classes de falha de envio. O que decide o tratamento não é o código HTTP
    // em si, é DE QUEM É O DEFEITO.
    public const FALHA_TEMPORARIA = 'temporaria'; // rede, 5xx, 408/429 — tenta de novo
    public const FALHA_AMBIENTE   = 'ambiente';   // config errada — pausa e alerta
    public const FALHA_PAYLOAD    = 'payload';    // venda inválida — rejeita
    public const FALHA_DUPLICATA  = 'duplicata';  // já existe no ERP — trata como sucesso

    /**
     * Classifica uma resposta de erro do ERP.
     *
     * O tratamento anterior — "todo status >= 400 é falha reenviável" — fazia o
     * cron martelar a API de 2 em 2 minutos, para sempre, em erros que nunca
     * melhoram (payload inválido, token errado). A própria equipe do ERP
     * apontou isso, com razão.
     *
     * A distinção que importa:
     *   AMBIENTE  → a venda está correta, a CONFIGURAÇÃO está errada. Rejeitar
     *               seria péssimo: um PDV_NOME digitado errado transformaria
     *               centenas de vendas boas em rejeitadas definitivas. Pausa.
     *   PAYLOAD   → a venda em si é inválida. Rejeita (recuperável por
     *               reenfileiramento, caso a causa seja corrigida no ERP).
     */
    public static function classificarFalha(array $resp): string
    {
        $status = (int) ($resp['status'] ?? 0);
        $codigo = (string) ($resp['codigo_erro'] ?? '');

        // Sem resposta HTTP = falha de rede/cURL.
        if ($status === 0) return self::FALHA_TEMPORARIA;

        if ($status === 409) return self::FALHA_DUPLICATA;

        // Sobrecarga e timeout do lado do servidor melhoram sozinhos.
        if (in_array($status, [408, 425, 429], true)) return self::FALHA_TEMPORARIA;
        if ($status >= 500) return self::FALHA_TEMPORARIA;

        // Códigos que o ERP devolve em `code`. Classificar por eles primeiro é
        // mais confiável que pelo status, e protege contra mudança de status no
        // futuro. Confirmados com a equipe do ERP:
        //   401 token_ausente | token_invalido
        //   403 pdv_ausente   | pdv_nao_cadastrado
        //   422 payload_invalido
        $codigo = strtolower($codigo);
        if ($codigo !== '') {
            $ambiente = ['token_ausente', 'token_invalido', 'pdv_ausente', 'pdv_nao_cadastrado'];
            foreach ($ambiente as $c) {
                if (str_contains($codigo, $c)) return self::FALHA_AMBIENTE;
            }
            if (str_contains($codigo, 'payload_invalido')) return self::FALHA_PAYLOAD;
        }

        // Erro de configuração/ambiente: autenticação, autorização ou rota
        // inexistente. Nada disso é culpa da venda.
        //
        // O 404 entra aqui de propósito: endpoint errado é configuração. Vale
        // lembrar que `/cupom-fiscal` NÃO existe na API — se algum dia o
        // CupomService for ativado sem contrato acordado, o 404 dele NÃO deve
        // passar por aqui (ver comentário no CupomService).
        if (in_array($status, [401, 403, 404], true)) return self::FALHA_AMBIENTE;

        // Sobra o 4xx de conteúdo (400, 422, ...).
        if ($status >= 400) return self::FALHA_PAYLOAD;

        return self::FALHA_TEMPORARIA;
    }

    /**
     * Doc B7F manda usar /carga p/ teste de conexão. Filtramos com data futura
     * pra resposta voltar enxuta (o ERP devolve só metadados se não há nada novo).
     */
    public function testarConexao(): array
    {
        return $this->get('/carga', ['atualizado_apos' => '2099-01-01T00:00:00Z']);
    }

    /**
     * Ping curto usado pelo polling de status (online/offline).
     * Não loga falha — é chamado a cada poucos segundos.
     */
    public function pingRapido(int $timeoutSegundos = 3): bool
    {
        if ($this->baseUrl === '') return false;

        $ch = curl_init();
        $headers = ['Accept: application/json'];
        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        curl_setopt_array($ch, [
            CURLOPT_URL            => $this->montarUrl('/operadores'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY         => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => $timeoutSegundos,
            CURLOPT_TIMEOUT        => $timeoutSegundos,
        ]);

        $resposta = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        // 200 = ok ; 401/403 = problema de auth (mas servidor respondeu) — ainda online
        return $resposta !== false && $status > 0 && $status < 500;
    }

    /**
     * POST multipart/form-data — usado quando precisar enviar XML da NF-e/NFC-e.
     * `$campos` aceita strings e arrays do tipo ['file' => '/caminho.xml'].
     */
    public function postMultipart(string $endpoint, array $campos): array
    {
        if ($this->baseUrl === '') {
            return ['status' => 0, 'body' => null, 'erro' => 'API_URL não configurada'];
        }
        $url = $this->montarUrl($endpoint);

        $postFields = [];
        foreach ($campos as $k => $v) {
            if (is_array($v) && isset($v['file']) && is_file($v['file'])) {
                $postFields[$k] = new \CURLFile($v['file'], $v['mime'] ?? 'application/xml', basename($v['file']));
            } else {
                $postFields[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v;
            }
        }

        $ch = curl_init();
        $headers = ['Accept: application/json'];
        if ($this->token !== '') $headers[] = 'Authorization: Bearer ' . $this->token;

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postFields,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $this->timeout,
        ]);

        $resposta = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $erroCurl = curl_error($ch);
        curl_close($ch);

        if ($resposta === false) {
            Logger::erro('Falha cURL multipart no ERP', ['url' => $url, 'erro' => $erroCurl]);
            return ['status' => 0, 'body' => null, 'erro' => $erroCurl ?: 'Sem conexão com o ERP'];
        }
        $json = json_decode($resposta, true);
        if ($status >= 400) {
            $msgErp = is_array($json) && !empty($json['error']) ? (string) $json['error'] : null;
            Logger::erro('Erro HTTP do ERP (multipart)', ['url' => $url, 'status' => $status, 'body' => $resposta]);
            return [
                'status' => $status,
                'body'   => $json,
                'erro'   => $msgErp ?: 'ERP retornou HTTP ' . $status,
            ];
        }
        return ['status' => $status, 'body' => $json, 'erro' => null];
    }
}
