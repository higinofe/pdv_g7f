<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Response;
use App\Services\ComandaSync;

// Importa do ERP o cadastro de comandas (o PDV não opera comandas — só
// espelha a lista). Disparado pela tela de configurações da integração,
// que também roda na splash (sem sessão de operador) — por isso sem auth.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::erro('Método não permitido', 405);
}

$r = ComandaSync::executar();
if (!$r['sucesso']) {
    Response::erro($r['mensagem'] ?? 'Falha ao sincronizar comandas', 502);
}
Response::ok($r);
