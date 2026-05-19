<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Auth;
use App\Helpers\Env;
use App\Helpers\Database;
use App\Helpers\Response;

Auth::exigirAdmin();

// Chaves expostas na tela "Configurações da Integração".
// Listadas explicitamente para não vazar sem querer alguma var nova.
$campos = [
    // ERP
    'API_URL', 'API_TOKEN', 'PDV_ID', 'PDV_NOME', 'HTTP_TIMEOUT', 'SLIDES_INTERVALO_MS',
    'ENDPOINT_PRODUTOS', 'ENDPOINT_OPERADORES', 'ENDPOINT_OPERADOR_LOGIN',
    'ENDPOINT_VENDAS', 'ENDPOINT_CUPOM', 'ENDPOINT_COMANDAS', 'ENDPOINT_FECHAMENTOS',
    // v6 — banco compartilhado entre PDVs
    'PDV_ROLE', 'PDV_SERVIDOR_HOST', 'PDV_SERVIDOR_PORTA', 'PDV_SERVIDOR_BANCO',
    'PDV_SERVIDOR_USUARIO', 'PDV_SERVIDOR_SENHA', 'PDV_SERVIDOR_TIMEOUT',
];

$valores = [];
foreach ($campos as $c) {
    $valores[$c] = (string) Env::get($c, '');
}

// Tokens/senhas mascarados: o segredo real não trafega pra UI — só os últimos
// 4 caracteres, para o admin confirmar que o valor salvo bate com o que ele
// tem. Para regravar, basta digitar o novo no campo.
foreach (['API_TOKEN', 'PDV_SERVIDOR_SENHA'] as $sensivel) {
    $v = (string) Env::get($sensivel, '');
    $valores[$sensivel] = $v === '' ? '' : str_repeat('•', max(0, strlen($v) - 4)) . substr($v, -4);
}

// Estado atual do banco — pra UI mostrar pontinho verde/vermelho ao lado do
// modo escolhido sem o admin precisar clicar em "testar conexão".
$valores['__db_modo']         = Database::modo();
$valores['__db_driver']       = Database::driver();
$valores['__db_erro_conexao'] = Database::ultimoErroConexao();

Response::ok(['config' => $valores]);
