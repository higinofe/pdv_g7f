<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Auth;
use App\Helpers\Logger;
use App\Helpers\Response;
use App\Models\Operador;
use App\Services\AdminSenha;

// NÃO exige login: este endpoint é também a porta de entrada do fluxo
// pré-login na tela splash (Ctrl+, → configurar ERP, sincronizar). Quando
// não há sessão, validamos a senha admin e auto-logamos como o operador
// admin do seed para que os endpoints subsequentes (exigirAdmin)
// funcionem normalmente.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::erro('Método não permitido', 405);
}

$dados = json_decode(file_get_contents('php://input'), true) ?? [];
$senha = (string) ($dados['senha'] ?? $dados['password'] ?? '');

if ($senha === '') {
    Response::erro('Informe a senha de administrador');
}

if (!AdminSenha::validar($senha)) {
    Logger::info('Elevação admin: senha inválida');
    Response::erro('Senha de administrador inválida', 401);
}

// Se ninguém está logado (splash pré-login), faz login automático como o
// operador admin do seed. Isso destrava o fluxo de configuração inicial
// sem expor endpoints sem autenticação.
if (!Auth::logado()) {
    $admin = Operador::porUsuario('admin');
    if (!$admin) {
        Response::erro('Operador admin não existe no banco. Rode o instalador novamente.', 500);
    }
    unset($admin['senha_hash']);
    Auth::logar($admin);
}

Auth::concederAdmin(300);

$logado = Auth::operador();
Logger::info('Elevação admin concedida', [
    'operador' => $logado['usuario'] ?? null,
]);

Response::ok(['expira_em' => 300]);
