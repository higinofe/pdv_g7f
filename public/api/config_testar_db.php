<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Auth;
use App\Helpers\Env;
use App\Helpers\Response;

Auth::exigirAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::erro('Método não permitido', 405);
}

// Aceita valores não salvos via body — assim o admin testa antes de gravar.
$dados = json_decode(file_get_contents('php://input'), true) ?? [];

$host    = trim((string) ($dados['PDV_SERVIDOR_HOST']    ?? Env::get('PDV_SERVIDOR_HOST',    '127.0.0.1')));
$porta   = (int)         ($dados['PDV_SERVIDOR_PORTA']   ?? Env::get('PDV_SERVIDOR_PORTA',   3306));
$banco   = trim((string) ($dados['PDV_SERVIDOR_BANCO']   ?? Env::get('PDV_SERVIDOR_BANCO',   'pdv')));
$usuario = trim((string) ($dados['PDV_SERVIDOR_USUARIO'] ?? Env::get('PDV_SERVIDOR_USUARIO', 'pdv')));
$timeout = (int)         ($dados['PDV_SERVIDOR_TIMEOUT'] ?? Env::get('PDV_SERVIDOR_TIMEOUT', 5));

// Senha: se veio no body, usa o que veio. Se veio vazia ou mascarada, usa a
// gravada — assim o admin pode testar sem ter que reentrar a senha.
$senhaBody = $dados['PDV_SERVIDOR_SENHA'] ?? null;
if ($senhaBody === null || $senhaBody === '' || preg_match('/^[•\*]+/', (string) $senhaBody)) {
    $senha = (string) Env::get('PDV_SERVIDOR_SENHA', '');
} else {
    $senha = (string) $senhaBody;
}

if ($host === '' || $banco === '' || $usuario === '') {
    Response::erro('Preencha host, banco e usuário antes de testar', 400);
}
if ($porta <= 0)  $porta   = 3306;
if ($timeout <= 0) $timeout = 5;

$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $porta, $banco);

$inicio = microtime(true);
try {
    $pdo = new PDO($dsn, $usuario, $senha, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => $timeout,
    ]);
    $versao = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    $totalComandas = null;
    try {
        $totalComandas = (int) $pdo->query("SELECT COUNT(*) FROM comandas WHERE status='aberta'")->fetchColumn();
    } catch (\Throwable $e) {
        // Tabela ainda não existe (banco recém-criado). Não é erro fatal.
    }
    $ms = (int) round((microtime(true) - $inicio) * 1000);

    Response::ok([
        'ok'             => true,
        'host'           => $host,
        'porta'          => $porta,
        'banco'          => $banco,
        'usuario'        => $usuario,
        'versao'         => $versao,
        'latencia_ms'    => $ms,
        'comandas_abertas' => $totalComandas,
        'mensagem'       => sprintf(
            'Conexão OK com %s:%d/%s (%s, %d ms)',
            $host, $porta, $banco, $versao, $ms
        ),
    ]);
} catch (\PDOException $e) {
    // Classifica o erro pra dar uma mensagem útil ao admin.
    $msg     = $e->getMessage();
    $codigo  = (string) $e->getCode();
    $detalhe = $msg;
    $dica    = '';

    if (str_contains($msg, 'Connection refused') || str_contains($msg, 'Connection timed out') || str_contains($msg, 'getaddrinfo')) {
        $dica = sprintf(
            "Não foi possível alcançar %s:%d. Verifique se o PDV servidor está ligado, na mesma rede e com o serviço MariaDB rodando (no servidor: 'sudo systemctl status mariadb').",
            $host, $porta
        );
    } elseif (str_contains($msg, 'Access denied')) {
        $dica = sprintf(
            "Usuário '%s' não tem permissão no banco '%s' em %s. Confirme usuário/senha e se o usuário tem GRANT a partir do IP deste PDV.",
            $usuario, $banco, $host
        );
    } elseif (str_contains($msg, 'Unknown database')) {
        $dica = sprintf(
            "O banco '%s' não existe em %s. No PDV servidor, rode: sudo mysql -e \"CREATE DATABASE %s CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\"",
            $banco, $host, $banco
        );
    } elseif (str_contains($msg, 'could not find driver')) {
        $dica = "Driver pdo_mysql do PHP não está instalado neste PDV. Rode: sudo apt install php8.1-mysql && sudo systemctl restart php8.1-fpm";
    }

    Response::erro(
        ($dica ?: $detalhe) . ' [' . $codigo . ']',
        502
    );
}
