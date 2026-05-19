<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Auth;
use App\Helpers\Env;
use App\Helpers\Logger;
use App\Helpers\Response;

Auth::exigirAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::erro('Método não permitido', 405);
}

$dados = json_decode(file_get_contents('php://input'), true) ?? [];

// Whitelist de chaves editáveis — qualquer outra chave no body é ignorada.
$permitidas = [
    // ERP
    'API_URL', 'API_TOKEN', 'PDV_ID', 'PDV_NOME', 'HTTP_TIMEOUT', 'SLIDES_INTERVALO_MS',
    'ENDPOINT_PRODUTOS', 'ENDPOINT_OPERADORES', 'ENDPOINT_OPERADOR_LOGIN',
    'ENDPOINT_VENDAS', 'ENDPOINT_CUPOM', 'ENDPOINT_COMANDAS', 'ENDPOINT_FECHAMENTOS',
    // v6 — banco compartilhado entre PDVs
    'PDV_ROLE', 'PDV_SERVIDOR_HOST', 'PDV_SERVIDOR_PORTA', 'PDV_SERVIDOR_BANCO',
    'PDV_SERVIDOR_USUARIO', 'PDV_SERVIDOR_SENHA', 'PDV_SERVIDOR_TIMEOUT',
];

// Chaves consideradas "segredo" — string vazia ou só com bullets significa
// "manter o atual" (a UI exibe mascarado, não tem o valor real pra reenviar).
$sensiveis = ['API_TOKEN', 'PDV_SERVIDOR_SENHA'];

$alteradas = [];
foreach ($permitidas as $chave) {
    if (!array_key_exists($chave, $dados)) continue;
    $valor = trim((string) $dados[$chave]);

    if (in_array($chave, $sensiveis, true)) {
        if ($valor === '' || preg_match('/^[•\*]+/', $valor)) continue;
    }

    // Validação leve por tipo — evita gravar lixo óbvio.
    if (in_array($chave, ['HTTP_TIMEOUT', 'SLIDES_INTERVALO_MS', 'PDV_SERVIDOR_PORTA', 'PDV_SERVIDOR_TIMEOUT'], true)) {
        if (!ctype_digit($valor) || (int) $valor <= 0) {
            Response::erro($chave . ' deve ser um número inteiro positivo');
        }
    }
    if ($chave === 'API_URL' && $valor !== '' && !filter_var($valor, FILTER_VALIDATE_URL)) {
        Response::erro('API_URL inválida');
    }
    if ($chave === 'PDV_ROLE' && !in_array(strtolower($valor), ['standalone', 'servidor', 'cliente'], true)) {
        Response::erro('PDV_ROLE deve ser standalone, servidor ou cliente');
    }
    if ($chave === 'PDV_SERVIDOR_HOST' && $valor !== '') {
        // Aceita IP, hostname ou DNS. Validação básica — só rejeita caracteres
        // claramente inválidos (espaço, aspas) pra evitar erro de DSN depois.
        if (preg_match('/[\s"\'\\\]/', $valor)) {
            Response::erro('PDV_SERVIDOR_HOST inválido');
        }
    }

    if ($chave === 'PDV_ROLE') {
        $valor = strtolower($valor);
    }

    Env::setOverride($chave, $valor);
    $alteradas[] = $chave;
}

// Em modo servidor, host SEMPRE é localhost — espelha a proteção do JS
// para o caso de alguém POSTar direto na API com role=servidor + IP externo
// (cenário que disparava RuntimeException no bootstrap por tentar usar
// MariaDB de outra máquina como local).
$roleAtual = strtolower((string) Env::get('PDV_ROLE', 'standalone'));
if ($roleAtual === 'servidor') {
    $hostAtual = (string) Env::get('PDV_SERVIDOR_HOST', '');
    if ($hostAtual !== '127.0.0.1' && $hostAtual !== 'localhost') {
        Env::setOverride('PDV_SERVIDOR_HOST', '127.0.0.1');
        if (!in_array('PDV_SERVIDOR_HOST', $alteradas, true)) {
            $alteradas[] = 'PDV_SERVIDOR_HOST';
        }
    }
}

$logado = Auth::operador();
Logger::info('Configurações da integração atualizadas', [
    'operador'  => $logado['usuario'] ?? null,
    'alteradas' => $alteradas,
]);

Response::ok(['alteradas' => $alteradas]);
