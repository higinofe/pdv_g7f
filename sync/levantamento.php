<?php
/**
 * levantamento.php — inventário de vendas retidas neste PDV.
 *
 * Feito a pedido da equipe do ERP antes de subirem o B1 (200 + pedido original
 * na duplicata): no momento em que o B1 entra, tudo o que estiver retido é
 * enviado de uma vez, e eles precisam saber o tamanho da onda antes.
 *
 * Rode em CADA PDV da loja — cada um tem banco próprio, então não existe
 * consulta central que veja a frota inteira.
 *
 * Uso:
 *     php /var/www/pdv/sync/levantamento.php           # legível
 *     php /var/www/pdv/sync/levantamento.php --json    # para agregar
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("levantamento.php só pode ser executado via CLI\n");
}

require __DIR__ . '/../app/bootstrap.php';

use App\Helpers\Database;
use App\Helpers\Env;
use App\Helpers\PausaEnvio;

$json = in_array('--json', $argv, true);
$pdo  = Database::pdo();

// Compatível com bancos anteriores à v8, que não têm a coluna enviado_erp.
$temFlag = (bool) $pdo->query(
    "SELECT COUNT(*) FROM pragma_table_info('vendas') WHERE name = 'enviado_erp'"
)->fetchColumn();

$condicaoRetida = $temFlag
    ? "enviado_erp = 0 AND status NOT IN ('cancelada','rejeitada')"
    : "status = 'pendente'";

$resumo = $pdo->query(
    "SELECT COUNT(*)                       AS retidas,
            COALESCE(SUM(valor_total), 0)  AS valor_retido,
            MIN(criado_em)                 AS mais_antiga,
            MAX(criado_em)                 AS mais_recente
       FROM vendas
      WHERE {$condicaoRetida}"
)->fetch();

$rejeitadas = $temFlag
    ? (int) $pdo->query("SELECT COUNT(*) FROM vendas WHERE status = 'rejeitada'")->fetchColumn()
    : 0;

// Duplicatas históricas: uuid repetido nunca deveria existir. Se aparecer, é
// sinal de que a mesma venda foi para o ERP mais de uma vez.
$uuidDuplicado = $temFlag && (bool) $pdo->query(
    "SELECT COUNT(*) FROM pragma_table_info('vendas') WHERE name = 'uuid'"
)->fetchColumn()
    ? (int) $pdo->query(
        'SELECT COUNT(*) FROM (SELECT uuid FROM vendas WHERE uuid IS NOT NULL
                                GROUP BY uuid HAVING COUNT(*) > 1)'
      )->fetchColumn()
    : 0;

$dados = [
    'pdv_id'          => (string) Env::get('PDV_ID', ''),
    'pdv_nome'        => (string) Env::get('PDV_NOME', ''),
    'modo_banco'      => Database::modo(),
    'schema_com_flag' => $temFlag,
    'retidas'         => (int) $resumo['retidas'],
    'valor_retido'    => round((float) $resumo['valor_retido'], 2),
    'mais_antiga'     => $resumo['mais_antiga'],
    'mais_recente'    => $resumo['mais_recente'],
    'rejeitadas'      => $rejeitadas,
    'uuid_duplicado'  => $uuidDuplicado,
    'envio_pausado'   => PausaEnvio::motivoVigente(),
];

if ($json) {
    echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

printf("PDV %s (%s) — banco em modo %s\n", $dados['pdv_id'], $dados['pdv_nome'], $dados['modo_banco']);
printf("  vendas retidas (não enviadas ao ERP) : %d\n", $dados['retidas']);
printf("  valor retido                         : R$ %s\n", number_format($dados['valor_retido'], 2, ',', '.'));
if ($dados['retidas'] > 0) {
    printf("  mais antiga / mais recente           : %s  ..  %s\n", $dados['mais_antiga'], $dados['mais_recente']);
}
printf("  rejeitadas pelo ERP                  : %d\n", $dados['rejeitadas']);
printf("  uuid duplicado (não deveria existir) : %d\n", $dados['uuid_duplicado']);
printf("  envio pausado                        : %s\n", $dados['envio_pausado'] ?? 'não');
if (!$dados['schema_com_flag']) {
    echo "  AVISO: banco anterior à v8 (sem enviado_erp) — medido por status='pendente'\n";
}
