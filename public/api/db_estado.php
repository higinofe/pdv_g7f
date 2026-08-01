<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Database;
use App\Helpers\Env;
use App\Helpers\Response;
use App\Helpers\Versao;

// Sem auth — a UI usa esse endpoint pra decidir se mostra banner de offline
// na topbar e pra exibir o motivo na mensagem de erro de operações que
// dependem do banco compartilhado.

$modo  = Database::modo();
$info  = Database::infoServidor();
$erro  = Database::ultimoErroConexao();

// Texto humano de descrição do estado, pronto pra renderizar.
switch ($modo) {
    case Database::MODO_STANDALONE:
        $resumo = 'Banco local (modo isolado).';
        $detalhe = 'Este PDV não está conectado a um servidor.';
        $tipo = 'info';
        break;
    case Database::MODO_SERVIDOR:
        $resumo = 'Servindo o banco para outros PDVs.';
        $detalhe = sprintf('MariaDB local em %s:%d/%s OK.', $info['host'], $info['porta'], $info['banco']);
        $tipo = 'ok';
        break;
    case Database::MODO_CLIENTE_ONLINE:
        $resumo = sprintf('Conectado ao PDV servidor %s.', $info['host']);
        $detalhe = sprintf('MariaDB %s:%d/%s respondendo.', $info['host'], $info['porta'], $info['banco']);
        $tipo = 'ok';
        break;
    case Database::MODO_CLIENTE_OFFLINE:
        $resumo = sprintf('OFFLINE — não foi possível alcançar o PDV servidor %s.', $info['host']);
        $detalhe = $erro ?? sprintf('MariaDB %s:%d/%s não respondeu.', $info['host'], $info['porta'], $info['banco']);
        $tipo = 'erro';
        break;
    default:
        $resumo  = 'Estado do banco desconhecido.';
        $detalhe = $erro ?? '';
        $tipo    = 'info';
}

Response::ok([
    'modo'       => $modo,
    'driver'     => Database::driver(),
    // Identidade da build. Fica aqui, num endpoint SEM auth que a UI já
    // consulta, porque o caso de uso é o suporte perguntar "que versão está
    // nessa máquina?" a partir de um `curl` na rede da loja — exatamente
    // quando ninguém consegue logar para descobrir.
    'versao'     => Versao::resumo(),
    'tipo'       => $tipo,
    'resumo'     => $resumo,
    'detalhe'    => $detalhe,
    'erro'       => $erro,
    'servidor'   => [
        'role'    => $info['role'],
        'host'    => $info['host'],
        'porta'   => $info['porta'],
        'banco'   => $info['banco'],
        'pdv_id'  => (string) Env::get('PDV_ID', ''),
        'pdv_nome'=> (string) Env::get('PDV_NOME', ''),
    ],
]);
