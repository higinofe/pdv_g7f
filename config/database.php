<?php
/**
 * Configuração de banco do PDV (v6+: cliente-servidor).
 *
 * Lê as variáveis de papel/conexão a partir do Env (vem do .env + overrides
 * gravados em `configuracoes`). Sempre devolve as DUAS configs (sqlite local
 * e mysql servidor) — quem decide qual usar é o `App\Helpers\Database`, com
 * base em PDV_ROLE.
 *
 * PDV_ROLE:
 *   - standalone (default): banco SQLite local, sem compartilhamento
 *   - servidor             : MariaDB local serve esse PDV + outros clientes
 *   - cliente              : conecta no MariaDB de outro PDV (servidor) via TCP;
 *                            se cair, opera com SQLite local em modo offline
 */
use App\Helpers\Env;

$role = strtolower((string) Env::get('PDV_ROLE', 'standalone'));
if (!in_array($role, ['standalone', 'servidor', 'cliente'], true)) {
    $role = 'standalone';
}

return [
    'role'    => $role,

    // SQLite local: sempre existe (mesmo quando servidor/cliente usam MySQL,
    // o SQLite serve como buffer offline + log local + bootstrap de configs).
    'sqlite'  => [
        'database' => __DIR__ . '/../database/pdv.db',
        'options'  => [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ],
    ],

    // MariaDB (servidor ou cliente). Quando role=servidor, host é 127.0.0.1
    // por convenção (o MariaDB roda no próprio PDV). Quando role=cliente,
    // o host é o IP do PDV servidor na rede local.
    'mysql'   => [
        'host'     => (string) Env::get('PDV_SERVIDOR_HOST',    '127.0.0.1'),
        'porta'    => (int)    Env::get('PDV_SERVIDOR_PORTA',   3306),
        'banco'    => (string) Env::get('PDV_SERVIDOR_BANCO',   'pdv'),
        'usuario'  => (string) Env::get('PDV_SERVIDOR_USUARIO', 'pdv'),
        'senha'    => (string) Env::get('PDV_SERVIDOR_SENHA',   ''),
        // Connect timeout: cliente espera no máximo isso pra falhar e cair em
        // offline. Curto de propósito — numa LAN saudável o connect leva ~2 ms,
        // então qualquer coisa acima de 1-2 s só serve pra travar o caixa
        // quando o central está desligado. Quem absorve a espera repetida é a
        // marca de offline no Database (TTL_CENTRAL_OFFLINE), não este valor.
        'timeout'  => (int)    Env::get('PDV_SERVIDOR_TIMEOUT', 2),
        // pdo_mysql pode não estar instalado (PDV em modo standalone ou ambiente
        // dev) — só incluímos a opção MYSQL_ATTR_INIT_COMMAND quando o driver está
        // disponível, caso contrário a constante nem existe e o require quebra.
        'options'  => (function () {
            $opts = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];
            if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
                $opts[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES utf8mb4, time_zone='-03:00'";
            }
            return $opts;
        })(),
    ],
];
