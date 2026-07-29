<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Auth;
use App\Helpers\Env;
use App\Helpers\Logger;
use App\Helpers\PausaEnvio;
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

// ── Bloqueio: operação multi-terminal exige PDV_ID próprio ──────────────────
// O PDV_ID identifica o equipamento e separa as sessões de caixa por PDV. O
// default de fábrica é '001' em TODAS as máquinas, então deixar dois terminais
// com esse valor faria um enxergar o caixa aberto do outro.
//
// É bloqueio e não aviso de propósito: em standalone não há colisão possível
// (um PDV só), mas ninguém pode ENTRAR em servidor/cliente com o default.
// Validado antes de gravar qualquer coisa, para não persistir config inválida.
$rolePretendido = strtolower(trim((string) ($dados['PDV_ROLE'] ?? Env::get('PDV_ROLE', 'standalone'))));
$pdvIdPretendido = trim((string) ($dados['PDV_ID'] ?? Env::get('PDV_ID', '')));
if (in_array($rolePretendido, ['servidor', 'cliente'], true)
    && in_array($pdvIdPretendido, ['', '000', '001'], true)) {
    Response::erro(
        'Defina um PDV_ID exclusivo antes de usar este PDV em rede (ex.: pdv_01, pdv_02). '
        . 'O valor atual é o padrão de fábrica e seria igual em todos os terminais, '
        . 'fazendo um PDV enxergar o caixa aberto do outro.',
        422
    );
}

// ── Bloqueio: não criar um SEGUNDO central por acidente ─────────────────────
// Dois centrais na mesma loja significam dois bancos divergentes, fechamento de
// caixa partido em dois e venda duplicada no ERP — e o estrago só aparece dias
// depois, na conferência.
//
// O sinal mais confiável de que já existe um central é este PDV estar apontando
// para outro host: se ele era CLIENTE de alguém, esse alguém é o central.
//
// Promover um terminal é legítimo quando o central morreu de vez, então existe
// saída — mas exige confirmação explícita, para não acontecer por engano ao
// mexer na tela de configuração.
$roleAnterior = strtolower(trim((string) Env::get('PDV_ROLE', 'standalone')));
$hostAnterior = trim((string) Env::get('PDV_SERVIDOR_HOST', ''));
$apontavaParaOutro = $hostAnterior !== ''
    && $hostAnterior !== '127.0.0.1'
    && strtolower($hostAnterior) !== 'localhost';

if ($rolePretendido === 'servidor'
    && $roleAnterior === 'cliente'
    && $apontavaParaOutro
    && empty($dados['confirmar_troca_central'])) {
    Response::erro(
        sprintf(
            'Este PDV é terminal do central %s. Transformá-lo em servidor cria um SEGUNDO '
            . 'banco na loja: os dois passam a divergir, o fechamento de caixa fica partido '
            . 'e as vendas duplicam no ERP. Se o central %s foi desativado de vez e este PDV '
            . 'deve assumir, reenvie com "confirmar_troca_central": true.',
            $hostAnterior,
            $hostAnterior
        ),
        409,
        ['central_atual' => $hostAnterior, 'requer_confirmacao' => 'confirmar_troca_central']
    );
}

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
    // O ERP resolve o ?pdv= em pdvs.nome, que é varchar(30) — nome maior seria
    // truncado do outro lado e deixaria de casar.
    if ($chave === 'PDV_NOME') {
        if ($valor === '') {
            Response::erro('PDV_NOME é obrigatório: é o nome com que este PDV é identificado no ERP');
        }
        if (mb_strlen($valor) > 30) {
            Response::erro('PDV_NOME deve ter no máximo 30 caracteres (limite do cadastro de PDVs do ERP)');
        }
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

// Salvar configuração é o gesto que corrige justamente as causas de pausa do
// envio (PDV_NOME errado, token inválido, URL trocada). Libera a fila na hora,
// sem esperar o TTL — é o que faz as vendas enfileiradas voltarem a sair
// imediatamente depois da correção, sem ação por venda.
if ($alteradas) {
    PausaEnvio::retomar();
}

$logado = Auth::operador();
Logger::info('Configurações da integração atualizadas', [
    'operador'  => $logado['usuario'] ?? null,
    'alteradas' => $alteradas,
]);

Response::ok(['alteradas' => $alteradas]);
