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
 *                           (vendas continuam, produtos ficam limitados
 *                           ao cache local).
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
     * Versão do schema. **INCREMENTE** ao mudar `database/schema*.sql`,
     * `aplicarMigracoes()`, `aplicarSeeds()` ou `aplicarBackfills()`.
     *
     * Cada banco (o SQLite local e o MariaDB central) grava a versão que já
     * aplicou em `configuracoes.schema_versao`. Enquanto a gravada for igual a
     * esta, o boot pula schema/migrações/seeds inteiros — antes disso o PDV
     * reexecutava tudo em CADA request (~215 ms, dos quais ~166 ms eram dois
     * bcrypt de seed que o INSERT IGNORE descartava).
     *
     * Esquecer de incrementar faz a mudança de schema não chegar aos bancos já
     * instalados. É o único ponto de manutenção manual desse mecanismo.
     *
     * Público porque é o número que o suporte precisa ler numa máquina em campo
     * (via `Versao` e `/api/db_estado.php`): é ele — não o release do app — que
     * decide se um terminal consegue operar contra o banco do central.
     */
    public const SCHEMA_VERSAO = '11';
    private const CHAVE_SCHEMA_VERSAO = 'schema_versao';

    /**
     * Por quantos segundos, após uma falha, o PDV cliente para de tentar
     * conectar no central e vai direto para contingência.
     *
     * Existe porque um central DESLIGADO dropa os pacotes: o connect só falha
     * no timeout, e sem esta marca cada request do caixa esperava esse tempo
     * inteiro (medido: 5.006 ms por request). O contrário de uma contingência
     * transparente.
     */
    private const TTL_CENTRAL_OFFLINE   = 30;
    private const CHAVE_CENTRAL_OFFLINE = 'runtime.central_offline';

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

        // role = cliente.
        // Se o central falhou há pouco, NÃO tenta de novo: quando a máquina
        // está desligada os pacotes são dropados e o connect só falha no
        // timeout, travando CADA request por segundos. A marca no SQLite local
        // sobrevive entre requests e é o que mantém o caixa usável na queda.
        if (($suprimido = self::marcaOfflineVigente(self::alvo($cfg['mysql']))) !== null) {
            self::$erroConexao = $suprimido;
            self::$primaria    = self::$local;
            self::$modo        = self::MODO_CLIENTE_OFFLINE;
            return self::$primaria;
        }

        $pdo = self::abrirMysql($cfg['mysql']);
        if ($pdo !== null) {
            // Cliente NÃO aplica schema no central — DDL no banco compartilhado
            // é responsabilidade de quem roda como servidor. Mas isso cria um
            // risco de ordem de deploy: terminal atualizado + central antigo =
            // "Unknown column" no meio da venda. Em vez de estourar no caixa,
            // trata central desatualizado como indisponível: a venda continua
            // sendo gravada localmente e drena quando o central for atualizado.
            $incompat = self::centralIncompativel($pdo, $cfg['mysql']);
            if ($incompat !== null) {
                Logger::erro('PDV central com schema desatualizado', ['detalhe' => $incompat]);
                self::marcarOffline(self::alvo($cfg['mysql']), $incompat);
                self::$erroConexao = $incompat;
                self::$primaria    = self::$local;
                self::$modo        = self::MODO_CLIENTE_OFFLINE;
                return self::$primaria;
            }

            self::limparMarcaOffline();
            self::$primaria = $pdo;
            self::$modo     = self::MODO_CLIENTE_ONLINE;
            return self::$primaria;
        }

        // Cliente sem conexão: cai pra SQLite local em modo offline.
        // Vendas conseguem continuar (status='pendente' → drenado quando
        // reconectar); produtos ficam limitados ao cache local.
        self::marcarOffline(self::alvo($cfg['mysql']), self::$erroConexao);
        Logger::alerta('PDV cliente em modo OFFLINE (MariaDB indisponível)', [
            'host'  => $cfg['mysql']['host'],
            'porta' => $cfg['mysql']['porta'],
            'erro'  => self::$erroConexao,
        ]);
        self::$primaria = self::$local;
        self::$modo     = self::MODO_CLIENTE_OFFLINE;
        return self::$primaria;
    }

    // -----------------------------------------------------------------
    // Marca de "central offline" — persistida no SQLite local
    // -----------------------------------------------------------------

    /**
     * O banco do central é velho demais para este build?
     * Devolve a mensagem pronta pro operador, ou null quando está tudo bem.
     *
     * Central MAIS NOVO é aceito: colunas extras não atrapalham as queries
     * deste build. Só o central ATRASADO é problema, porque falta coluna que
     * este código escreve.
     */
    private static function centralIncompativel(PDO $central, array $mysqlCfg): ?string
    {
        $versao = self::lerVersaoSchema($central);
        if ($versao !== null && (int) $versao >= (int) self::SCHEMA_VERSAO) {
            return null;
        }

        return sprintf(
            'O PDV central (%s:%d) está com o banco na versão %s, e este PDV precisa da %s. '
            . 'Atualize primeiro o PDV central — enquanto isso este caixa opera em contingência '
            . 'local e as vendas são enviadas ao central assim que ele for atualizado.',
            $mysqlCfg['host'],
            $mysqlCfg['porta'],
            $versao ?? 'anterior à v7',
            self::SCHEMA_VERSAO
        );
    }

    /** Identifica o central visado — a marca de offline vale só para ele. */
    private static function alvo(array $mysqlCfg): string
    {
        return sprintf('%s:%d/%s', $mysqlCfg['host'], (int) $mysqlCfg['porta'], $mysqlCfg['banco']);
    }

    /**
     * Mensagem a usar quando a tentativa de conectar deve ser SUPRIMIDA por
     * causa de uma falha recente; null quando é hora de tentar de novo.
     *
     * O ciclo: a primeira falha paga o timeout e grava a marca; pelos próximos
     * TTL_CENTRAL_OFFLINE segundos todo request entra em contingência
     * instantaneamente; passado o TTL, um request volta a sondar. Com timeout
     * de 2 s e TTL de 30 s, o custo de um central desligado cai de "alguns
     * segundos em cada clique" para "uma sondagem de 2 s a cada 30 s".
     *
     * A marca é vinculada ao ALVO (host:porta/banco): se o operador corrigir o
     * IP do central em Configurações, a marca antiga não se aplica e o PDV
     * sonda na hora. Sem isso ele responderia "ainda offline" por até 30 s
     * depois da correção, fazendo o operador achar que não funcionou.
     */
    private static function marcaOfflineVigente(string $alvo): ?string
    {
        $bruto = self::lerMarcaOffline();
        if ($bruto === null) return null;
        if ($bruto['alvo'] !== $alvo) return null;

        $restante = $bruto['ate'] - time();
        if ($restante <= 0) return null;

        return sprintf(
            '%s [nova tentativa suprimida para não travar o caixa; o PDV volta a sondar em %ds]',
            $bruto['erro'] !== '' ? $bruto['erro'] : 'PDV servidor não respondeu na última tentativa.',
            $restante
        );
    }

    /** @return array{ate:int,erro:string,alvo:string}|null */
    private static function lerMarcaOffline(): ?array
    {
        try {
            $stmt = self::pdoLocal()->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
            $stmt->execute([self::CHAVE_CENTRAL_OFFLINE]);
            $valor = $stmt->fetchColumn();
            if ($valor === false) return null;

            $dados = json_decode((string) $valor, true);
            if (!is_array($dados) || !isset($dados['ate'])) return null;

            return [
                'ate'  => (int) $dados['ate'],
                'erro' => (string) ($dados['erro'] ?? ''),
                'alvo' => (string) ($dados['alvo'] ?? ''),
            ];
        } catch (\Throwable $e) {
            // Sem a marca o comportamento é o antigo (tenta e espera o
            // timeout) — degrada, não quebra.
            return null;
        }
    }

    private static function marcarOffline(string $alvo, ?string $erro): void
    {
        try {
            self::pdoLocal()
                ->prepare('REPLACE INTO configuracoes (chave, valor, atualizado_em) VALUES (?, ?, ?)')
                ->execute([
                    self::CHAVE_CENTRAL_OFFLINE,
                    json_encode([
                        'ate'  => time() + self::TTL_CENTRAL_OFFLINE,
                        'erro' => (string) $erro,
                        'alvo' => $alvo,
                    ], JSON_UNESCAPED_UNICODE),
                    self::now(),
                ]);
        } catch (\Throwable $e) {
            // Idem: não conseguir gravar a marca só devolve o comportamento antigo.
        }
    }

    /** Remove a marca — chamado ao conectar com sucesso e no reconnect manual. */
    private static function limparMarcaOffline(): void
    {
        try {
            self::pdoLocal()
                ->prepare('DELETE FROM configuracoes WHERE chave = ?')
                ->execute([self::CHAVE_CENTRAL_OFFLINE]);
        } catch (\Throwable $e) {
            // silencioso de propósito
        }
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

        // Reconexão é sempre pedido EXPLÍCITO (botão da UI, drenagem do
        // outbox), então ignora a marca de offline: responder "ainda offline"
        // a partir do cache faria o botão mentir para o operador.
        self::limparMarcaOffline();

        $pdo = self::abrirMysql($cfg['mysql']);
        if ($pdo === null) {
            self::marcarOffline(self::alvo($cfg['mysql']), self::$erroConexao);
            return false;
        }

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

    /**
     * O banco já está na versão de schema desta build?
     *
     * Custa duas queries baratas — é o que substitui a reexecução completa de
     * schema+migrações+seeds a cada request. Qualquer falha aqui responde
     * "não", então o pior caso é reaplicar (tudo é idempotente), nunca deixar
     * de aplicar.
     */
    private static function schemaAtualizado(PDO $pdo): bool
    {
        return self::lerVersaoSchema($pdo) === self::SCHEMA_VERSAO;
    }

    /** Versão de schema gravada num banco, ou null se não houver (banco pré-v7). */
    private static function lerVersaoSchema(PDO $pdo): ?string
    {
        if (!self::tabelaExiste($pdo, 'configuracoes')) {
            return null;
        }
        try {
            $stmt = $pdo->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
            $stmt->execute([self::CHAVE_SCHEMA_VERSAO]);
            $valor = $stmt->fetchColumn();
            return $valor === false ? null : (string) $valor;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Grava no próprio banco a versão de schema aplicada. */
    private static function marcarSchemaAtualizado(PDO $pdo): void
    {
        // REPLACE INTO funciona igual nos dois dialetos (mesmo idioma de Configuracao::set).
        $pdo->prepare('REPLACE INTO configuracoes (chave, valor, atualizado_em) VALUES (?, ?, ?)')
            ->execute([self::CHAVE_SCHEMA_VERSAO, self::SCHEMA_VERSAO, self::now()]);
    }

    private static function inicializarSqlite(PDO $pdo): void
    {
        if (self::schemaAtualizado($pdo)) {
            return;
        }
        // ORDEM IMPORTA: migrações ANTES do schema.
        //
        // O schema.sql traz `CREATE INDEX IF NOT EXISTS` sobre colunas novas.
        // Num banco que já existe, o `CREATE TABLE IF NOT EXISTS` não adiciona
        // coluna nenhuma — então o índice tentaria referenciar uma coluna
        // inexistente e o boot morreria com "no such column". Quem adiciona a
        // coluna é aplicarMigracoes(), que por isso vem primeiro.
        //
        // Em banco novo a ordem é inofensiva: as migrações não acham tabela
        // alguma e o schema cria tudo já completo.
        self::aplicarMigracoes($pdo);

        $sql = file_get_contents(__DIR__ . '/../../database/schema.sql');
        $pdo->exec($sql);

        self::aplicarSeeds($pdo);
        self::aplicarBackfills($pdo);
        self::marcarSchemaAtualizado($pdo);
    }

    private static function inicializarMysql(PDO $pdo): void
    {
        if (self::schemaAtualizado($pdo)) {
            return;
        }
        // CREATE TABLE IF NOT EXISTS não altera tabela que já existe, então um
        // MariaDB instalado por versão anterior nunca receberia coluna nova.
        // As migrações são o que fecha esse buraco — e vêm ANTES do schema
        // pelo mesmo motivo do SQLite (ver inicializarSqlite).
        self::aplicarMigracoes($pdo);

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
        self::aplicarBackfills($pdo);
        self::marcarSchemaAtualizado($pdo);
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
     * atual espera. Idempotente — só preenche o que falta.
     *
     * Roda nos DOIS dialetos: um MariaDB central instalado pela v6 já tem
     * vendas gravadas, então precisa dos mesmos backfills que o SQLite.
     */
    private static function aplicarBackfills(PDO $pdo): void
    {
        // v7 Fase 4: deriva enviado_erp do status para as vendas que já
        // existiam. 'finalizada'/'cupom_transmitido' só são atingidos depois
        // que o ERP confirmou, então equivalem a enviado_erp=1. Sem isso, toda
        // venda antiga seria reenviada ao ERP no primeiro cron pós-deploy.
        if (self::colunaExiste($pdo, 'vendas', 'enviado_erp')) {
            $pdo->exec(
                "UPDATE vendas
                    SET enviado_erp = 1
                  WHERE enviado_erp = 0
                    AND status IN ('finalizada', 'cupom_transmitido')"
            );
        }

        // v7 rodada 3: preenche o uuid das vendas que já existiam.
        //
        // Usa a fórmula ANTIGA (determinística por pdv+id) de propósito: é o
        // mesmo valor que já foi enviado ao ERP dentro de `observacoes`, então
        // a venda continua rastreável e o ERP consegue casar a limpeza
        // retroativa de duplicatas. Vendas NOVAS usam uuid aleatório.
        //
        // Não há risco de colidir com o índice único: a fórmula depende do id,
        // que é chave primária, logo os valores gerados são distintos.
        if (self::colunaExiste($pdo, 'vendas', 'uuid')) {
            $pendentes = $pdo->query('SELECT id, pdv_id FROM vendas WHERE uuid IS NULL')->fetchAll();
            if ($pendentes) {
                $pdvPadrao = (string) Env::get('PDV_ID', '000');
                $stmt = $pdo->prepare('UPDATE vendas SET uuid = ? WHERE id = ? AND uuid IS NULL');
                foreach ($pendentes as $v) {
                    $pdvVenda = (string) ($v['pdv_id'] ?? '');
                    if ($pdvVenda === '') $pdvVenda = $pdvPadrao;
                    $stmt->execute([
                        \App\Models\Venda::uuidLegado($pdvVenda, (int) $v['id']),
                        (int) $v['id'],
                    ]);
                }
            }
        }

        // v7 Fase 8: preenche o uuid das sessões que já existiam, com a fórmula
        // ANTIGA (determinística por pdv + id da sessão) — é exatamente o valor
        // que o ERP já recebeu nos fechamentos transmitidos, então nada que já
        // foi enviado muda de chave. Sessões NOVAS usam uuid aleatório.
        //
        // O id é chave primária, então os valores gerados são distintos dentro
        // deste banco e não brigam com o índice único. A colisão que motivou a
        // fase é ENTRE bancos, e o backfill não a reintroduz: o que ele preenche
        // é passado, e o passado não é mais replicado (sessão replicada tem
        // sessao_central_id preenchido).
        if (self::colunaExiste($pdo, 'sessoes_caixa', 'uuid')) {
            $sessoes = $pdo->query('SELECT id, pdv_id FROM sessoes_caixa WHERE uuid IS NULL')->fetchAll();
            if ($sessoes) {
                $pdvPadrao = (string) Env::get('PDV_ID', '000');
                $stmt = $pdo->prepare('UPDATE sessoes_caixa SET uuid = ? WHERE id = ? AND uuid IS NULL');
                foreach ($sessoes as $s) {
                    $pdvSessao = (string) ($s['pdv_id'] ?? '');
                    if ($pdvSessao === '') $pdvSessao = $pdvPadrao;
                    $stmt->execute([
                        \App\Models\Caixa::uuidPorSessao((int) $s['id'], $pdvSessao),
                        (int) $s['id'],
                    ]);
                }
            }
        }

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

    /**
     * Migrações de coluna — rodam nos DOIS dialetos.
     *
     * Só adiciona o que falta (guardado por colunaExiste), então é idempotente
     * e serve tanto pro SQLite local quanto pro MariaDB central. Os tipos saem
     * de tipoSql() justamente pra que uma coluna migrada fique idêntica à que o
     * `schema.mysql.sql` criaria num banco novo — banco migrado e banco novo
     * não podem divergir.
     */
    private static function aplicarMigracoes(PDO $pdo): void
    {
        if (self::garantirColuna($pdo, 'operadores', 'perfil', 'varchar:20', "NOT NULL DEFAULT 'operador'")) {
            $pdo->exec("UPDATE operadores SET perfil = 'admin' WHERE usuario = 'admin'");
        }
        if (self::garantirColuna($pdo, 'operadores', 'email', 'varchar:180')) {
            self::garantirIndice($pdo, 'operadores', 'idx_operadores_email', 'email');
        }
        if (self::garantirColuna($pdo, 'operadores', 'erp_id', 'inteiro')) {
            self::garantirIndice($pdo, 'operadores', 'idx_operadores_erp_id', 'erp_id');
        }
        if (self::garantirColuna($pdo, 'produtos', 'erp_id', 'inteiro')) {
            self::garantirIndice($pdo, 'produtos', 'idx_produtos_erp_id', 'erp_id');
        }

        self::garantirColuna($pdo, 'vendas',      'sessao_id',      'inteiro');
        self::garantirColuna($pdo, 'venda_itens', 'produto_erp_id', 'inteiro');

        // v7 Fase 4 — destinos independentes (ERP e banco central) e nome ERP
        // da origem. Os índices acompanham porque pendentes()/drenagem filtram
        // por essas flags.
        if (self::garantirColuna($pdo, 'vendas', 'enviado_erp', 'bool', 'NOT NULL DEFAULT 0')) {
            self::garantirIndice($pdo, 'vendas', 'idx_vendas_env_erp', 'enviado_erp');
        }
        if (self::garantirColuna($pdo, 'vendas', 'enviado_central', 'bool', 'NOT NULL DEFAULT 1')) {
            self::garantirIndice($pdo, 'vendas', 'idx_vendas_env_central', 'enviado_central');
        }
        self::garantirColuna($pdo, 'vendas',        'pdv_nome', 'varchar:120');
        self::garantirColuna($pdo, 'sessoes_caixa', 'pdv_nome', 'varchar:120');

        // v7 rodada 3 — uuid persistido (idempotência no ERP) e diagnóstico de envio.
        if (self::garantirColuna($pdo, 'vendas', 'uuid', 'varchar:36')) {
            // Único, senão o ERP deduplicaria vendas legítimas. Parcial no
            // SQLite porque linhas antigas ficam NULL até o backfill.
            self::garantirIndice($pdo, 'vendas', 'uniq_vendas_uuid', 'uuid', true, 'uuid IS NOT NULL');
        }
        self::garantirColuna($pdo, 'vendas', 'tentativas_envio', 'inteiro', 'NOT NULL DEFAULT 0');
        self::garantirColuna($pdo, 'vendas', 'ultimo_erro',      'texto');

        // v7 Fase 6 — espelho da sessão de caixa na contingência.
        if (self::garantirColuna($pdo, 'sessoes_caixa', 'sessao_central_id', 'inteiro')) {
            self::garantirIndice($pdo, 'sessoes_caixa', 'idx_sessoes_central', 'sessao_central_id');
        }

        // v7 Fase 8 — uuid do FECHAMENTO persistido, pelo mesmo motivo que o das
        // vendas: derivado do id da sessão, ele mudava na replicação (duplicata
        // no ERP) e colidia entre faixas de id dos dois bancos (fechamento novo
        // engolido como duplicata). Ver comentário em schema.sql.
        if (self::garantirColuna($pdo, 'sessoes_caixa', 'uuid', 'varchar:36')) {
            self::garantirIndice($pdo, 'sessoes_caixa', 'uniq_sessoes_uuid', 'uuid', true, 'uuid IS NOT NULL');
        }

        self::garantirColuna($pdo, 'sessoes_caixa', 'operador_fechamento_id', 'inteiro');
        self::garantirColuna($pdo, 'sessoes_caixa', 'dados_fechamento',       'json');
        self::garantirColuna($pdo, 'sessoes_caixa', 'enviado_erp_em',         'datahora');
        self::garantirColuna($pdo, 'sessoes_caixa', 'numero_fechamento_erp',  'varchar:60');
        self::garantirColuna($pdo, 'sessoes_caixa', 'tentativas_envio',       'inteiro', 'NOT NULL DEFAULT 0');
        self::garantirColuna($pdo, 'sessoes_caixa', 'ultimo_erro_envio',      'texto');
    }

    /**
     * Traduz um tipo lógico para o SQL do dialeto atual.
     * Os alvos MySQL espelham exatamente `database/schema.mysql.sql`.
     */
    private static function tipoSql(PDO $pdo, string $tipoLogico): string
    {
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';

        if (str_starts_with($tipoLogico, 'varchar:')) {
            $n = (int) substr($tipoLogico, strlen('varchar:'));
            return $mysql ? "VARCHAR({$n})" : 'TEXT';
        }

        return match ($tipoLogico) {
            'texto'    => 'TEXT',
            'json'     => $mysql ? 'LONGTEXT'   : 'TEXT',
            'inteiro'  => $mysql ? 'INT'        : 'INTEGER',
            'datahora' => $mysql ? 'DATETIME'   : 'TEXT',
            // Flag 0/1. TINYINT(1) e não INT, para casar com schema.mysql.sql.
            'bool'     => $mysql ? 'TINYINT(1)' : 'INTEGER',
            default    => throw new \InvalidArgumentException("Tipo lógico desconhecido: {$tipoLogico}"),
        };
    }

    /**
     * Adiciona a coluna se a tabela existir e a coluna não.
     * Devolve true só quando REALMENTE criou — o caller usa isso pra decidir se
     * precisa de backfill/índice associado.
     */
    private static function garantirColuna(
        PDO $pdo,
        string $tabela,
        string $coluna,
        string $tipoLogico,
        string $extra = ''
    ): bool {
        if (!self::tabelaExiste($pdo, $tabela))          return false;
        if (self::colunaExiste($pdo, $tabela, $coluna))  return false;

        $sql = trim(sprintf(
            'ALTER TABLE %s ADD COLUMN %s %s %s',
            $tabela, $coluna, self::tipoSql($pdo, $tipoLogico), $extra
        ));

        try {
            $pdo->exec($sql);
            return true;
        } catch (PDOException $e) {
            // Corrida entre workers do PHP-FPM no primeiro request após um
            // deploy: outro processo pode ter criado a coluna entre o
            // colunaExiste() e este ALTER. Se ela está lá, o objetivo foi
            // atingido — só não fomos nós.
            if (self::colunaExiste($pdo, $tabela, $coluna)) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Cria índice se não existir (MySQL não tem CREATE INDEX IF NOT EXISTS).
     *
     * $where só se aplica ao SQLite (índice parcial). No MySQL ele é ignorado
     * de propósito: como o MySQL permite múltiplos NULL num UNIQUE, um
     * "UNIQUE (col)" já tem o mesmo efeito de "UNIQUE (col) WHERE col IS NOT
     * NULL" — que é o único uso de $where aqui.
     */
    private static function garantirIndice(
        PDO $pdo,
        string $tabela,
        string $indice,
        string $colunas,
        bool $unico = false,
        string $where = ''
    ): void {
        if (!self::tabelaExiste($pdo, $tabela)) return;

        $tipo = $unico ? 'UNIQUE INDEX' : 'INDEX';

        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            $filtro = $where !== '' ? " WHERE {$where}" : '';
            $pdo->exec("CREATE {$tipo} IF NOT EXISTS {$indice} ON {$tabela} ({$colunas}){$filtro}");
            return;
        }

        $stmt = $pdo->prepare(
            'SELECT 1 FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1'
        );
        $stmt->execute([$tabela, $indice]);
        if ($stmt->fetchColumn()) return;

        try {
            $pdo->exec("CREATE {$tipo} {$indice} ON {$tabela} ({$colunas})");
        } catch (PDOException $e) {
            // Mesma corrida do garantirColuna().
            $stmt->execute([$tabela, $indice]);
            if (!$stmt->fetchColumn()) throw $e;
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
        // Confere ANTES de hashear: password_hash com BCRYPT custa ~80 ms cada,
        // e o INSERT IGNORE jogaria o resultado fora quando o operador já
        // existe. Era metade do custo de boot do PDV.
        $existe = $pdo->prepare('SELECT 1 FROM operadores WHERE usuario = ? LIMIT 1');
        $inserir = $pdo->prepare(
            self::insertIgnoreFor($pdo) . ' INTO operadores (usuario, senha_hash, nome, perfil, ativo)
             VALUES (?, ?, ?, ?, 1)'
        );
        $padrao = [
            ['admin',  '4578', 'Administrador',    'admin'],
            ['caixa1', '1234', 'Operador Caixa 1', 'operador'],
        ];
        foreach ($padrao as [$usuario, $senha, $nome, $perfil]) {
            $existe->execute([$usuario]);
            if ($existe->fetchColumn()) continue;
            $inserir->execute([$usuario, password_hash($senha, PASSWORD_BCRYPT), $nome, $perfil]);
        }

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
