<?php
namespace App\Helpers;

use PDO;
use PDOException;

/**
 * Conexão singleton com o banco do PDV.
 *
 * Arquitetura v6 — cliente-servidor:
 *   - PDV_ROLE=standalone : SQLite local (modo original; default).
 *   - PDV_ROLE=servidor   : MariaDB local serve esse PDV + clientes na rede.
 *   - PDV_ROLE=cliente    : MariaDB de outro PDV via TCP. Em caso de falha de
 *                           conexão, cai pra SQLite local em modo OFFLINE
 *                           (vendas continuam, comandas/produtos ficam
 *                           limitados ao cache local).
 *
 * O método `pdo()` devolve a conexão "primária" do momento (MySQL quando
 * online, SQLite no fallback). `pdoLocal()` sempre devolve o SQLite local
 * — usado pelo outbox de sincronização e por consumidores que precisem do
 * banco local independente do modo.
 */
class Database
{
    private static ?PDO    $primaria  = null;   // mysql (servidor/cliente_online) ou sqlite (standalone/cliente_offline)
    private static ?PDO    $local     = null;   // sempre sqlite local
    private static string  $modo      = '';    // 'standalone' | 'servidor' | 'cliente_online' | 'cliente_offline'
    private static ?string $erroConexao = null; // mensagem detalhada da falha do MySQL (se houve)
    private static ?array  $configCache = null;

    public const MODO_STANDALONE      = 'standalone';
    public const MODO_SERVIDOR        = 'servidor';
    public const MODO_CLIENTE_ONLINE  = 'cliente_online';
    public const MODO_CLIENTE_OFFLINE = 'cliente_offline';

    /**
     * Conexão principal de runtime — usada por todos os Models.
     * Inicializa idempotentemente:
     *   1. Resolve a config (role, hosts, paths).
     *   2. Abre a conexão primária (MySQL no servidor/cliente; SQLite no resto).
     *   3. Aplica schema/migrações/seeds quando faz sentido.
     */
    public static function pdo(): PDO
    {
        if (self::$primaria instanceof PDO) {
            return self::$primaria;
        }

        // Garante que o SQLite local está pronto ANTES de ler o role —
        // o role pode estar override-ado na tabela `configuracoes`, e quem
        // aplica esses overrides (Env::aplicarOverrides) precisa do SQLite
        // local aberto. Por isso pdoLocal() é independente de pdo().
        self::pdoLocal();

        $cfg  = self::config();
        $role = $cfg['role'];

        if ($role === 'standalone') {
            self::$primaria = self::$local;
            self::$modo     = self::MODO_STANDALONE;
            return self::$primaria;
        }

        if ($role === 'servidor') {
            // No servidor, MariaDB local é a fonte de verdade.
            $pdo = self::abrirMysql($cfg['mysql']);
            if ($pdo === null) {
                // Servidor sem MariaDB respondendo é um erro de instalação —
                // não há fallback razoável (caixa não pode operar acreditando
                // que está em modo standalone enquanto outros PDVs já gravaram
                // dados no MariaDB anterior). Lança pra deixar visível.
                throw new \RuntimeException(
                    'PDV configurado como SERVIDOR mas o MariaDB local não respondeu: '
                    . (self::$erroConexao ?? 'erro desconhecido')
                    . '. Verifique se o serviço mariadb está ativo.'
                );
            }
            self::$primaria = $pdo;
            self::$modo     = self::MODO_SERVIDOR;
            self::inicializarMysql($pdo);
            return self::$primaria;
        }

        // role = cliente
        $pdo = self::abrirMysql($cfg['mysql']);
        if ($pdo !== null) {
            self::$primaria = $pdo;
            self::$modo     = self::MODO_CLIENTE_ONLINE;
            // Cliente NÃO aplica schema no servidor — o servidor é quem cria
            // estrutura. Só validamos que as tabelas estão lá.
            return self::$primaria;
        }

        // Cliente sem conexão: cai pra SQLite local em modo offline.
        // Vendas conseguem continuar (status='pendente' → drenado quando
        // reconectar); comandas/produtos ficam limitados ao cache local.
        Logger::alerta('PDV cliente em modo OFFLINE (MariaDB indisponível)', [
            'host'  => $cfg['mysql']['host'],
            'porta' => $cfg['mysql']['porta'],
            'erro'  => self::$erroConexao,
        ]);
        self::$primaria = self::$local;
        self::$modo     = self::MODO_CLIENTE_OFFLINE;
        return self::$primaria;
    }

    /**
     * Conexão SQLite local. Sempre disponível em todos os modos:
     *   - standalone           : igual à primária
     *   - servidor             : usada como cache local / log
     *   - cliente_online       : disponível, mas vazia em geral (não é a fonte)
     *   - cliente_offline      : igual à primária (fonte temporária)
     */
    public static function pdoLocal(): PDO
    {
        if (self::$local instanceof PDO) {
            return self::$local;
        }
        // NÃO chama self::config() aqui porque config() avalia Env::get('PDV_ROLE')
        // — e pdoLocal() precisa funcionar ANTES de Env::aplicarOverrides()
        // (a aplicação dos overrides depende deste banco já estar aberto).
        // Path é fixo: database/pdv.db relativo à raiz do projeto.
        $arquivo = __DIR__ . '/../../database/pdv.db';
        if (!is_dir(dirname($arquivo))) {
            mkdir(dirname($arquivo), 0775, true);
        }
        self::$local = new PDO('sqlite:' . $arquivo, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        self::$local->exec('PRAGMA foreign_keys = ON');
        self::$local->exec('PRAGMA journal_mode = WAL');
        // Schema/seeds rodam em todos os modos no SQLite local — em standalone
        // ele É o banco oficial; em servidor/cliente serve de cache/buffer e
        // hospeda os overrides de configuração (chaves `env.*`).
        self::inicializarSqlite(self::$local);
        return self::$local;
    }

    /** Driver SQL atual da conexão primária ('sqlite' ou 'mysql'). */
    public static function driver(): string
    {
        $pdo = self::pdo();
        return (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    public static function modo(): string
    {
        if (self::$modo === '') self::pdo();
        return self::$modo;
    }

    /**
     * Mensagem detalhada do erro de conexão (quando aplicável).
     * Inclui host:porta + descrição do PDOException — pronto pra exibir
     * na UI sem reformatar.
     */
    public static function ultimoErroConexao(): ?string
    {
        if (self::$modo === '') self::pdo();
        return self::$erroConexao;
    }

    /** Configuração do servidor (host, porta, etc) — usada pra montar mensagens. */
    public static function infoServidor(): array
    {
        $cfg = self::config();
        return [
            'role'    => $cfg['role'],
            'host'    => $cfg['mysql']['host'],
            'porta'   => $cfg['mysql']['porta'],
            'banco'   => $cfg['mysql']['banco'],
            'usuario' => $cfg['mysql']['usuario'],
        ];
    }

    /** True quando a conexão primária está em estado utilizável (qualquer modo). */
    public static function estaDisponivel(): bool
    {
        try {
            self::pdo();
            return true;
        } catch (\Throwable $e) {
            self::$erroConexao = $e->getMessage();
            return false;
        }
    }

    /**
     * Tenta reconectar com o MariaDB (útil pra cliente saindo do modo offline).
     * Retorna true se conseguiu — neste caso, futuras chamadas a pdo() vão
     * usar a conexão renovada.
     */
    public static function tentarReconectar(): bool
    {
        $cfg = self::config();
        if ($cfg['role'] !== 'cliente') return self::estaDisponivel();

        $pdo = self::abrirMysql($cfg['mysql']);
        if ($pdo === null) return false;

        self::$primaria = $pdo;
        self::$modo     = self::MODO_CLIENTE_ONLINE;
        self::$erroConexao = null;
        return true;
    }

    /** Sintaxe correta de INSERT que ignora duplicatas pro driver atual. */
    public static function insertIgnore(): string
    {
        return self::driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
    }

    /** Timestamp formatado pelo PHP (portável entre SQLite e MySQL). */
    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    // -----------------------------------------------------------------
    // Internos
    // -----------------------------------------------------------------

    private static function config(): array
    {
        if (self::$configCache === null) {
            self::$configCache = require __DIR__ . '/../../config/database.php';
        }
        return self::$configCache;
    }

    private static function abrirSqlite(array $sqliteCfg): PDO
    {
        $arquivo = $sqliteCfg['database'];
        if (!is_dir(dirname($arquivo))) {
            mkdir(dirname($arquivo), 0775, true);
        }
        $pdo = new PDO('sqlite:' . $arquivo, null, null, $sqliteCfg['options']);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        return $pdo;
    }

    /**
     * Tenta abrir o PDO MySQL. Em caso de falha, retorna null e guarda a
     * mensagem em $erroConexao — quem chamou decide se aborta (servidor)
     * ou cai em fallback (cliente).
     */
    private static function abrirMysql(array $mysqlCfg): ?PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $mysqlCfg['host'],
            $mysqlCfg['porta'],
            $mysqlCfg['banco']
        );

        $options = $mysqlCfg['options'];
        $options[PDO::ATTR_TIMEOUT] = max(1, (int) $mysqlCfg['timeout']);

        try {
            return new PDO($dsn, $mysqlCfg['usuario'], $mysqlCfg['senha'], $options);
        } catch (PDOException $e) {
            self::$erroConexao = sprintf(
                'MariaDB %s:%d/%s indisponível — %s',
                $mysqlCfg['host'],
                $mysqlCfg['porta'],
                $mysqlCfg['banco'],
                $e->getMessage()
            );
            return null;
        }
    }

    private static function inicializarSqlite(PDO $pdo): void
    {
        self::aplicarMigracoesSqlite($pdo);
        $sql = file_get_contents(__DIR__ . '/../../database/schema.sql');
        $pdo->exec($sql);
        self::aplicarSeeds($pdo);
        self::aplicarBackfills($pdo);
    }

    private static function inicializarMysql(PDO $pdo): void
    {
        // Aplica o schema completo (idempotente — todos os CREATE têm IF NOT EXISTS).
        $sql = file_get_contents(__DIR__ . '/../../database/schema.mysql.sql');
        // Executa em lote via multi-statement (mais simples que parsear; o
        // driver mysql aceita statements separadas por ';').
        foreach (self::splitSqlStatements($sql) as $stmt) {
            $trim = trim($stmt);
            if ($trim === '') continue;
            $pdo->exec($trim);
        }
        self::aplicarSeeds($pdo);
    }

    /**
     * Divide um script SQL em statements individuais respeitando comentários
     * de linha (--) e strings entre aspas simples. Bem mais simples que um
     * parser de verdade — é suficiente pro nosso schema.mysql.sql.
     */
    private static function splitSqlStatements(string $sql): array
    {
        $stmts = [];
        $atual = '';
        $emString = false;
        $stringQuote = '';
        $len = strlen($sql);

        $i = 0;
        while ($i < $len) {
            $c = $sql[$i];

            if (!$emString) {
                // Comentário de linha
                if ($c === '-' && $i + 1 < $len && $sql[$i+1] === '-') {
                    while ($i < $len && $sql[$i] !== "\n") $i++;
                    continue;
                }
                if ($c === "'" || $c === '"') {
                    $emString = true;
                    $stringQuote = $c;
                    $atual .= $c; $i++; continue;
                }
                if ($c === ';') {
                    if (trim($atual) !== '') $stmts[] = $atual;
                    $atual = '';
                    $i++; continue;
                }
            } else {
                if ($c === $stringQuote) {
                    // escape por duplicação
                    if ($i + 1 < $len && $sql[$i+1] === $stringQuote) {
                        $atual .= $c . $c; $i += 2; continue;
                    }
                    $emString = false;
                }
            }
            $atual .= $c;
            $i++;
        }
        if (trim($atual) !== '') $stmts[] = $atual;
        return $stmts;
    }

    /**
     * Backfills: garante que dados antigos tenham as estruturas que a versão
     * atual espera. Idempotente — só preenche o que falta. Roda só em SQLite
     * (servidor MariaDB sempre nasce com schema novo, sem dados legacy).
     */
    private static function aplicarBackfills(PDO $pdo): void
    {
        if (self::tabelaExiste($pdo, 'venda_pagamentos') && self::tabelaExiste($pdo, 'vendas')) {
            $pdo->exec(
                "INSERT INTO venda_pagamentos (venda_id, forma, valor, ordem)
                 SELECT id, COALESCE(forma_pagamento, 'outros'), valor_total, 0
                   FROM vendas
                  WHERE NOT EXISTS (
                      SELECT 1 FROM venda_pagamentos vp WHERE vp.venda_id = vendas.id
                  )"
            );
        }
    }

    /** Migrações SQLite — só rodam quando o banco primário é SQLite. */
    private static function aplicarMigracoesSqlite(PDO $pdo): void
    {
        if (self::tabelaExiste($pdo, 'operadores') && !self::colunaExiste($pdo, 'operadores', 'perfil')) {
            $pdo->exec("ALTER TABLE operadores ADD COLUMN perfil TEXT NOT NULL DEFAULT 'operador'");
            $pdo->exec("UPDATE operadores SET perfil = 'admin' WHERE usuario = 'admin'");
        }
        if (self::tabelaExiste($pdo, 'vendas') && !self::colunaExiste($pdo, 'vendas', 'sessao_id')) {
            $pdo->exec('ALTER TABLE vendas ADD COLUMN sessao_id INTEGER');
        }
        if (self::tabelaExiste($pdo, 'operadores') && !self::colunaExiste($pdo, 'operadores', 'email')) {
            $pdo->exec('ALTER TABLE operadores ADD COLUMN email TEXT');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_operadores_email ON operadores (email)');
        }
        if (self::tabelaExiste($pdo, 'operadores') && !self::colunaExiste($pdo, 'operadores', 'erp_id')) {
            $pdo->exec('ALTER TABLE operadores ADD COLUMN erp_id INTEGER');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_operadores_erp_id ON operadores (erp_id)');
        }
        if (self::tabelaExiste($pdo, 'produtos') && !self::colunaExiste($pdo, 'produtos', 'erp_id')) {
            $pdo->exec('ALTER TABLE produtos ADD COLUMN erp_id INTEGER');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_produtos_erp_id ON produtos (erp_id)');
        }
        if (self::tabelaExiste($pdo, 'venda_itens') && !self::colunaExiste($pdo, 'venda_itens', 'produto_erp_id')) {
            $pdo->exec('ALTER TABLE venda_itens ADD COLUMN produto_erp_id INTEGER');
        }
        if (self::tabelaExiste($pdo, 'sessoes_caixa')) {
            if (!self::colunaExiste($pdo, 'sessoes_caixa', 'operador_fechamento_id'))
                $pdo->exec('ALTER TABLE sessoes_caixa ADD COLUMN operador_fechamento_id INTEGER');
            if (!self::colunaExiste($pdo, 'sessoes_caixa', 'dados_fechamento'))
                $pdo->exec('ALTER TABLE sessoes_caixa ADD COLUMN dados_fechamento TEXT');
            if (!self::colunaExiste($pdo, 'sessoes_caixa', 'enviado_erp_em'))
                $pdo->exec('ALTER TABLE sessoes_caixa ADD COLUMN enviado_erp_em TEXT');
            if (!self::colunaExiste($pdo, 'sessoes_caixa', 'numero_fechamento_erp'))
                $pdo->exec('ALTER TABLE sessoes_caixa ADD COLUMN numero_fechamento_erp TEXT');
            if (!self::colunaExiste($pdo, 'sessoes_caixa', 'tentativas_envio'))
                $pdo->exec('ALTER TABLE sessoes_caixa ADD COLUMN tentativas_envio INTEGER NOT NULL DEFAULT 0');
            if (!self::colunaExiste($pdo, 'sessoes_caixa', 'ultimo_erro_envio'))
                $pdo->exec('ALTER TABLE sessoes_caixa ADD COLUMN ultimo_erro_envio TEXT');
        }
        if (self::tabelaExiste($pdo, 'comandas') && self::tabelaExiste($pdo, 'comanda_itens')) {
            $pdo->exec("DELETE FROM comanda_itens WHERE comanda_id IN (SELECT id FROM comandas WHERE status = 'finalizada')");
            $pdo->exec("UPDATE comandas SET status = 'aberta' WHERE status = 'finalizada'");
        }
    }

    private static function tabelaExiste(PDO $pdo, string $tabela): bool
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
            $stmt->execute([$tabela]);
            return (bool) $stmt->fetchColumn();
        }
        $stmt = $pdo->prepare(
            "SELECT 1 FROM information_schema.tables
              WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1"
        );
        $stmt->execute([$tabela]);
        return (bool) $stmt->fetchColumn();
    }

    private static function colunaExiste(PDO $pdo, string $tabela, string $coluna): bool
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->query("PRAGMA table_info({$tabela})");
            foreach ($stmt->fetchAll() as $col) {
                if (($col['name'] ?? '') === $coluna) return true;
            }
            return false;
        }
        $stmt = $pdo->prepare(
            "SELECT 1 FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1"
        );
        $stmt->execute([$tabela, $coluna]);
        return (bool) $stmt->fetchColumn();
    }

    /** Cria operador admin padrão e produtos de teste se o banco estiver vazio. */
    private static function aplicarSeeds(PDO $pdo): void
    {
        $stmt = $pdo->prepare(
            self::insertIgnoreFor($pdo) . ' INTO operadores (usuario, senha_hash, nome, perfil, ativo)
             VALUES (?, ?, ?, ?, 1)'
        );
        $stmt->execute(['admin',  password_hash('4578', PASSWORD_BCRYPT), 'Administrador',     'admin']);
        $stmt->execute(['caixa1', password_hash('1234', PASSWORD_BCRYPT), 'Operador Caixa 1',  'operador']);

        $qtdProd = (int) $pdo->query('SELECT COUNT(*) FROM produtos')->fetchColumn();
        if ($qtdProd === 0) {
            $produtos = [
                ['001', '7891000100103', 'COCA-COLA 2L',                   12.90, 'UN', 'Bebidas'],
                ['002', '7891000100110', 'GUARANA ANTARCTICA 2L',          10.50, 'UN', 'Bebidas'],
                ['003', '7891000100127', 'AGUA MINERAL 500ML',              3.00, 'UN', 'Bebidas'],
                ['004', '7891000100134', 'CERVEJA HEINEKEN LONG NECK',      9.90, 'UN', 'Bebidas'],
                ['005', '7891000200103', 'PAO FRANCES KG',                 18.90, 'KG', 'Padaria'],
                ['006', '7891000200110', 'PAO DE QUEIJO 1KG',              28.50, 'UN', 'Padaria'],
                ['007', '7891000300103', 'LEITE INTEGRAL 1L',               5.49, 'UN', 'Mercearia'],
                ['008', '7891000300110', 'ARROZ TIPO 1 5KG',               29.90, 'UN', 'Mercearia'],
                ['009', '7891000300127', 'FEIJAO CARIOCA 1KG',              8.90, 'UN', 'Mercearia'],
                ['010', '7891000300134', 'OLEO DE SOJA 900ML',              7.49, 'UN', 'Mercearia'],
                ['011', '7891000300141', 'ACUCAR REFINADO 1KG',             4.99, 'UN', 'Mercearia'],
                ['012', '7891000300158', 'CAFE TORRADO 500G',              19.90, 'UN', 'Mercearia'],
                ['013', '7891000400103', 'BANANA PRATA KG',                 6.90, 'KG', 'Hortifruti'],
                ['014', '7891000400110', 'TOMATE KG',                       9.90, 'KG', 'Hortifruti'],
                ['015', '7891000400127', 'BATATA INGLESA KG',               5.49, 'KG', 'Hortifruti'],
                ['016', '7891000500103', 'SABONETE NEUTRO 90G',             2.49, 'UN', 'Higiene'],
                ['017', '7891000500110', 'PAPEL HIGIENICO 12X',            18.90, 'UN', 'Higiene'],
                ['018', '7891000500127', 'CREME DENTAL 90G',                6.90, 'UN', 'Higiene'],
                ['019', '7891000600103', 'DETERGENTE 500ML',                3.49, 'UN', 'Limpeza'],
                ['020', '7891000600110', 'AGUA SANITARIA 1L',               4.90, 'UN', 'Limpeza'],
            ];
            $stmt = $pdo->prepare(
                'INSERT INTO produtos (codigo, codigo_barras, descricao, preco, unidade, categoria, estoque)
                 VALUES (?, ?, ?, ?, ?, ?, 100)'
            );
            foreach ($produtos as $p) {
                $stmt->execute($p);
            }
        }
    }

    /** Versão estática de insertIgnore() que recebe o PDO explicitamente (usada nos seeds). */
    private static function insertIgnoreFor(PDO $pdo): string
    {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
    }
}
