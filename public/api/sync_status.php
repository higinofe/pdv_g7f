<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Auth;
use App\Helpers\Database;
use App\Helpers\PausaEnvio;
use App\Helpers\Response;
use App\Services\ErpClient;

Auth::exigirLogin();

$pdo = Database::pdo();

// Mesmo filtro de Venda::pendentes() — o badge da topbar tem que contar
// exatamente o que a fila vai tentar enviar. `status = 'pendente'` era o filtro
// pré-schema-8 e não enxerga que os dois destinos (API e banco central) são
// independentes: quem manda no envio ao ERP é a flag `enviado_erp`.
$pendentesVendas = (int) $pdo->query(
    "SELECT COUNT(*) FROM vendas
      WHERE enviado_erp = 0
        AND status NOT IN ('cancelada', 'rejeitada')"
)->fetchColumn();

// Rejeitadas ficam FORA do badge de pendentes de propósito: elas não estão na
// fila (o cron não as tenta) e só saem de lá por ação do operador. Mas precisam
// aparecer na UI, senão viram venda perdida em silêncio.
$rejeitadas = (int) $pdo->query(
    "SELECT COUNT(*) FROM vendas WHERE status = 'rejeitada' AND enviado_erp = 0"
)->fetchColumn();

// Fechamentos com snapshot mas ainda não confirmados pelo ERP — também contam
// como "pendentes" no badge da topbar, pra avisar que falta sync.
$pendentesFechamentos = (int) $pdo->query(
    "SELECT COUNT(*) FROM sessoes_caixa
      WHERE status = 'fechada'
        AND dados_fechamento IS NOT NULL
        AND enviado_erp_em IS NULL"
)->fetchColumn();

$pendentesCount = $pendentesVendas + $pendentesFechamentos;

$ultimaSync = $pdo->query(
    "SELECT atualizado_em FROM vendas
     WHERE status = 'finalizada' AND atualizado_em IS NOT NULL
     ORDER BY atualizado_em DESC LIMIT 1"
)->fetchColumn();

// Fila pausada por erro de ambiente (token, URL, PDV_NOME fora do cadastro do
// ERP). A UI precisa saber porque, nesse estado, "pendentes: 12" sem explicação
// parece uma fila que anda devagar — quando na verdade ela está parada e
// nenhuma tentativa vai acontecer até a configuração ser corrigida.
$pausaMotivo = PausaEnvio::motivoVigente();

// Ping rápido ao ERP — timeout curto pra não travar o polling da UI.
// O ping continua rodando com a fila pausada, e não é desperdício: erro de
// ambiente (401/403/404) vem de uma API que RESPONDEU, então `online: false`
// aqui seria mentira. Quem explica a fila parada é `pausa`, não `online`.
$online = false;
try {
    $online = (new ErpClient())->pingRapido(3);
} catch (\Throwable $e) {
    $online = false;
}

Response::ok([
    'online'                => $online,
    'pendentes'             => $pendentesCount,
    'pendentes_vendas'      => $pendentesVendas,
    'pendentes_fechamentos' => $pendentesFechamentos,
    'rejeitadas'            => $rejeitadas,
    'ultima_sync'           => $ultimaSync ?: null,
    'pausa'                 => $pausaMotivo === null ? null : [
        'motivo'             => $pausaMotivo,
        'codigo'             => PausaEnvio::codigoVigente(),
        'segundos_restantes' => PausaEnvio::segundosRestantes(),
    ],
]);
