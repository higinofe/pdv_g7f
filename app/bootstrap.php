<?php
/**
 * Bootstrap: autoloader simples (PSR-4 manual), .env, banco e sessão.
 * Incluído por public/index.php e por cada endpoint em public/api.
 */

declare(strict_types=1);

// Autoload PSR-4 manual para o namespace "App\"
spl_autoload_register(function (string $classe): void {
    if (!str_starts_with($classe, 'App\\')) return;
    $relativo = str_replace('\\', '/', substr($classe, 4));
    $arquivo  = __DIR__ . '/' . $relativo . '.php';
    if (is_file($arquivo)) {
        require_once $arquivo;
    }
});

use App\Helpers\Env;
use App\Helpers\Database;
use App\Helpers\Auth;

// Ordem CRÍTICA (v6 cliente-servidor):
//   1. Lê .env do disco (valores default).
//   2. Abre SQLite LOCAL — não precisa do role ainda; só serve de fonte
//      para os overrides de configuração gravados pela UI (Ctrl+,).
//   3. Aplica overrides — agora PDV_ROLE/PDV_SERVIDOR_* refletem o que o
//      admin configurou pela UI, e não mais o .env puro.
//   4. Abre a conexão PRIMÁRIA do banco com o role correto (SQLite em
//      standalone; MariaDB em servidor/cliente; fallback offline em cliente
//      sem conexão).
// Trocar essa ordem fazia o PDV ignorar a config gravada (bug do "PDV
// servidor offline" quando o próprio PDV era o servidor).
Env::load();
Database::pdoLocal();
Env::aplicarOverrides();
Database::pdo();
Auth::iniciar();

// Configurações de timezone e charset
date_default_timezone_set('America/Sao_Paulo');
mb_internal_encoding('UTF-8');
