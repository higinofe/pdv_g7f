<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Auth;
use App\Helpers\Database;
use App\Helpers\Response;
use App\Services\OutboxSync;

Auth::exigirLogin();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // GET = status (quantas pendentes)
    Response::ok([
        'modo'      => Database::modo(),
        'pendentes' => OutboxSync::contarPendentes(),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::erro('Método não permitido', 405);
}

$resultado = OutboxSync::drenar();
if (!$resultado['ok'] && $resultado['drenadas'] === 0 && $resultado['falhas'] === 0) {
    // Caso "servidor offline" — devolve 503 pra UI tratar visualmente.
    Response::erro($resultado['mensagem'], 503);
}

Response::ok($resultado);
