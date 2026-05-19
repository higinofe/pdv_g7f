<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Auth;
use App\Helpers\Database;
use App\Helpers\Env;
use App\Helpers\Response;

$modo = Database::modo();
$info = Database::infoServidor();

Response::ok([
    'logado'   => Auth::logado(),
    'operador' => Auth::operador(),
    // Estado do banco compartilhado — UI usa pra mostrar banner persistente
    // de OFFLINE quando o cliente perdeu o PDV servidor.
    'db' => [
        'modo'    => $modo,
        'role'    => $info['role'],
        'host'    => $info['host'],
        'porta'   => $info['porta'],
        'offline' => $modo === Database::MODO_CLIENTE_OFFLINE,
        'erro'    => Database::ultimoErroConexao(),
    ],
]);
