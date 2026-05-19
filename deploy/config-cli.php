#!/usr/bin/env php
<?php
/**
 * pdv-config — ferramenta de configuração do PDV via terminal.
 *
 * Resolve o caso de "preciso configurar o ERP mas o navegador kiosk não
 * me deixa abrir Ctrl+,". Roda via SSH:
 *
 *   ssh manutencao@<ip-do-pdv>
 *   sudo pdv-config
 *
 * Prompts: senha admin → menu de ações.
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Helpers\Env;
use App\Helpers\Database;
use App\Services\AdminSenha;
use App\Services\ErpClient;

function lerLinha(string $prompt, bool $oculto = false): string {
    fwrite(STDERR, $prompt);
    if ($oculto && function_exists('shell_exec')) {
        // -s = silent (não ecoa); funciona em terminais POSIX
        shell_exec('stty -echo');
    }
    $linha = rtrim(fgets(STDIN), "\n");
    if ($oculto && function_exists('shell_exec')) {
        shell_exec('stty echo');
        fwrite(STDERR, "\n");
    }
    return $linha;
}

function mascarar(string $v, int $manter = 4): string {
    if ($v === '') return '(vazio)';
    if (strlen($v) <= $manter) return str_repeat('*', strlen($v));
    return str_repeat('*', strlen($v) - $manter) . substr($v, -$manter);
}

// ----- 1. Autenticação -------------------------------------------------------
fwrite(STDERR, "=== Configuração do PDV ===\n\n");
$senha = lerLinha('Senha de admin: ', true);
if (!AdminSenha::validar($senha)) {
    fwrite(STDERR, "Senha incorreta.\n");
    exit(1);
}
fwrite(STDERR, "Autenticado.\n\n");

// ----- 2. Menu ---------------------------------------------------------------
$CAMPOS = [
    'API_URL'                 => 'URL base do ERP',
    'API_TOKEN'               => 'Token Bearer do ERP',
    'PDV_ID'                  => 'Identificador deste PDV',
    'PDV_NOME'                => 'Nome do PDV (query ?pdv=)',
    'HTTP_TIMEOUT'            => 'Timeout HTTP em segundos',
    'ENDPOINT_PRODUTOS'       => 'Endpoint /carga',
    'ENDPOINT_OPERADORES'     => 'Endpoint /operadores',
    'ENDPOINT_OPERADOR_LOGIN' => 'Endpoint /operadores/login',
    'ENDPOINT_VENDAS'         => 'Endpoint /venda',
    'ENDPOINT_CUPOM'          => 'Endpoint /cupom-fiscal',
    'ENDPOINT_COMANDAS'       => 'Endpoint /comandas',
    'ENDPOINT_FECHAMENTOS'    => 'Endpoint /fechamentos',
];

while (true) {
    fwrite(STDERR, "\n--- Configurações da Integração ---\n");
    foreach ($CAMPOS as $chave => $desc) {
        $valor = (string) Env::get($chave, '');
        $mostrar = $chave === 'API_TOKEN' ? mascarar($valor) : ($valor !== '' ? $valor : '(vazio)');
        fwrite(STDERR, sprintf("  %-26s = %s\n", $chave, $mostrar));
    }
    fwrite(STDERR, "\nAções:\n");
    fwrite(STDERR, "  1) Editar uma configuração\n");
    fwrite(STDERR, "  2) Editar TODAS em sequência\n");
    fwrite(STDERR, "  3) Testar conexão com o ERP\n");
    fwrite(STDERR, "  4) Alterar senha do admin\n");
    fwrite(STDERR, "  5) Resetar overrides (volta ao .env)\n");
    fwrite(STDERR, "  9) Sair\n");
    $op = lerLinha('Escolha: ');
    fwrite(STDERR, "\n");

    if ($op === '9' || $op === '') break;

    if ($op === '1') {
        $idx = 1; $mapa = [];
        foreach ($CAMPOS as $k => $d) { fwrite(STDERR, "  $idx) $k — $d\n"); $mapa[$idx] = $k; $idx++; }
        $n = (int) lerLinha('Qual? ');
        if (!isset($mapa[$n])) { fwrite(STDERR, "Inválido.\n"); continue; }
        $chave = $mapa[$n];
        $atual = (string) Env::get($chave, '');
        $mostrar = $chave === 'API_TOKEN' ? mascarar($atual) : $atual;
        fwrite(STDERR, "Atual: $mostrar\n");
        $novo = lerLinha("Novo valor (vazio = manter): ");
        if ($novo !== '') {
            Env::setOverride($chave, $novo);
            fwrite(STDERR, "✓ Salvo.\n");
        } else {
            fwrite(STDERR, "(mantido)\n");
        }
        continue;
    }

    if ($op === '2') {
        foreach ($CAMPOS as $chave => $desc) {
            $atual = (string) Env::get($chave, '');
            $mostrar = $chave === 'API_TOKEN' ? mascarar($atual) : $atual;
            fwrite(STDERR, "\n$chave ($desc)\n  Atual: $mostrar\n");
            $novo = lerLinha("  Novo (Enter = manter): ");
            if ($novo !== '') {
                Env::setOverride($chave, $novo);
                fwrite(STDERR, "  ✓ salvo\n");
            }
        }
        continue;
    }

    if ($op === '3') {
        fwrite(STDERR, "Testando " . Env::get('API_URL') . " com PDV=" . Env::get('PDV_NOME') . " ...\n");
        $erp = new ErpClient();
        $r = $erp->testarConexao();
        if ($r['erro']) fwrite(STDERR, "❌ Falha: {$r['erro']}\n");
        else            fwrite(STDERR, "✅ Conectou (HTTP {$r['status']})\n");
        continue;
    }

    if ($op === '4') {
        $atual = lerLinha('Senha admin atual: ', true);
        if (!AdminSenha::validar($atual)) { fwrite(STDERR, "Atual incorreta.\n"); continue; }
        $nova = lerLinha('Nova senha (>= 4 chars): ', true);
        $conf = lerLinha('Confirme: ', true);
        if ($nova !== $conf) { fwrite(STDERR, "Confirmação não bate.\n"); continue; }
        if (AdminSenha::trocar($atual, $nova)) fwrite(STDERR, "✓ Senha alterada.\n");
        else                                    fwrite(STDERR, "❌ Falhou (nova senha curta?).\n");
        continue;
    }

    if ($op === '5') {
        fwrite(STDERR, "Isso APAGA todos os overrides do banco (volta ao .env). Confirme [s/N]: ");
        $c = strtolower(trim(fgets(STDIN)));
        if ($c === 's' || $c === 'sim') {
            $pdo = Database::pdo();
            $n = $pdo->exec("DELETE FROM configuracoes WHERE chave LIKE 'env.%'");
            fwrite(STDERR, "✓ Removidos $n overrides.\n");
        }
        continue;
    }

    fwrite(STDERR, "Opção inválida.\n");
}
fwrite(STDERR, "Tchau.\n");
