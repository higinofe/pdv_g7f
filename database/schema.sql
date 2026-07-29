-- Schema do banco SQLite local do PDV
-- Executado pelo bootstrap quando o banco ainda não existe

PRAGMA foreign_keys = ON;
PRAGMA journal_mode = WAL;

-- Operadores que podem fazer login no PDV
CREATE TABLE IF NOT EXISTS operadores (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario      TEXT NOT NULL UNIQUE,
    senha_hash   TEXT NOT NULL,
    nome         TEXT NOT NULL,
    perfil       TEXT NOT NULL DEFAULT 'operador',  -- admin | operador
    ativo        INTEGER NOT NULL DEFAULT 1,
    criado_em    TEXT NOT NULL DEFAULT (datetime('now','localtime'))
);

-- Cache local do catálogo de produtos (recarregado pela "Carga de Produtos")
CREATE TABLE IF NOT EXISTS produtos (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo          TEXT NOT NULL,
    codigo_barras   TEXT,
    descricao       TEXT NOT NULL,
    preco           REAL NOT NULL DEFAULT 0,
    unidade         TEXT DEFAULT 'UN',
    estoque         REAL DEFAULT 0,
    ncm             TEXT,
    categoria       TEXT,
    atualizado_em   TEXT NOT NULL DEFAULT (datetime('now','localtime'))
);

CREATE INDEX IF NOT EXISTS idx_produtos_codigo        ON produtos (codigo);
CREATE INDEX IF NOT EXISTS idx_produtos_codigo_barras ON produtos (codigo_barras);
CREATE INDEX IF NOT EXISTS idx_produtos_descricao    ON produtos (descricao);

-- Sessões de caixa: cada abertura gera uma linha; só pode haver uma "aberta" por PDV
CREATE TABLE IF NOT EXISTS sessoes_caixa (
    id                    INTEGER PRIMARY KEY AUTOINCREMENT,
    pdv_id                TEXT NOT NULL,
    -- Nome ERP do PDV da sessão (ver vendas.pdv_nome). Sem isso o snapshot de
    -- fechamento repassado pelo central levava o nome do CENTRAL, não o do
    -- terminal que operou o caixa.
    pdv_nome              TEXT,
    -- Id desta MESMA sessão no banco central. Preenchido só no SQLite local,
    -- em duas situações:
    --
    --   ESPELHO: enquanto o terminal está online, a sessão aberta no central é
    --   espelhada aqui. Se o central cair, sessaoAberta() encontra o espelho e o
    --   operador continua vendendo na MESMA sessão, sem precisar abrir caixa —
    --   antes disso ele tomava 409 "Não há caixa aberto" durante a queda.
    --
    --   PÓS-DRENAGEM: sessão criada em contingência (sem nada para espelhar)
    --   recebe aqui o id que ganhou no central quando foi replicada.
    --
    -- Existe porque os ids autoincrementais dos dois bancos COLIDEM: espelhar
    -- com o mesmo id sobrescreveria sessões locais legítimas de um PDV que já
    -- operou em standalone. A drenagem traduz sessao_id -> sessao_central_id.
    sessao_central_id     INTEGER,
    operador_id           INTEGER NOT NULL,                   -- quem abriu
    operador_fechamento_id INTEGER,                            -- quem fechou (pode ser outro)
    valor_abertura        REAL NOT NULL DEFAULT 0,
    valor_fechamento      REAL,
    valor_informado       REAL,
    diferenca             REAL,
    observacao            TEXT,
    aberto_em             TEXT NOT NULL DEFAULT (datetime('now','localtime')),
    fechado_em            TEXT,
    status                TEXT NOT NULL DEFAULT 'aberta',     -- aberta | fechada
    -- Chave de idempotência do FECHAMENTO no ERP. Gerada na ABERTURA da sessão,
    -- aleatória, e imutável dali em diante — inclusive quando a sessão é
    -- replicada pro central, que lhe atribui um id novo.
    --
    -- Antes era derivada de (pdv_id + id da sessão) na hora do envio, e o id vem
    -- do banco que estiver primário. Isso dava dois defeitos opostos: o MESMO
    -- fechamento saía com uuid diferente depois da replicação (duplicata no
    -- ERP), e fechamentos DIFERENTES colidiam quando um id local coincidia com
    -- um id central do mesmo PDV — aí o ERP tratava o novo como duplicata e o
    -- engolia. É o mesmo furo que `vendas.uuid` fechou na rodada 3.
    uuid                  TEXT,
    -- Histórico completo do fechamento (JSON) gerado por Caixa::snapshotFechamento.
    -- Inclui vendas, itens, pagamentos, movimentos, operadores e totais. Mantido
    -- aqui (e não computado on-the-fly no envio) para garantir auditoria pontual.
    dados_fechamento      TEXT,
    -- Envio do fechamento ao ERP
    enviado_erp_em        TEXT,
    numero_fechamento_erp TEXT,
    tentativas_envio      INTEGER NOT NULL DEFAULT 0,
    ultimo_erro_envio     TEXT,
    FOREIGN KEY (operador_id)            REFERENCES operadores(id),
    FOREIGN KEY (operador_fechamento_id) REFERENCES operadores(id)
);

CREATE INDEX IF NOT EXISTS idx_sessoes_status ON sessoes_caixa (pdv_id, status);
CREATE INDEX IF NOT EXISTS idx_sessoes_central ON sessoes_caixa (sessao_central_id);
-- Único, senão dois fechamentos poderiam compartilhar chave e o ERP deduplicaria
-- caixa legítimo. Parcial porque sessões anteriores à migração ficam NULL até o
-- backfill (mesmo desenho de uniq_vendas_uuid).
CREATE UNIQUE INDEX IF NOT EXISTS uniq_sessoes_uuid ON sessoes_caixa (uuid) WHERE uuid IS NOT NULL;

-- Configurações persistentes do PDV (chave/valor). Usada hoje só para o hash
-- da senha de admin (autorização de ações sensíveis). Mantida genérica
-- para outras configs futuras sem precisar de nova migração.
CREATE TABLE IF NOT EXISTS configuracoes (
    chave         TEXT PRIMARY KEY,
    valor         TEXT NOT NULL,
    atualizado_em TEXT NOT NULL DEFAULT (datetime('now','localtime'))
);

-- Garantia em nível de banco: só pode existir UMA sessão com status='aberta'
-- por PDV. Qualquer tentativa de criar uma segunda sessão "aberta" enquanto
-- a anterior não foi fechada (via caixa_fechar.php) viola o índice e falha.
-- Funciona em conjunto com Caixa::abrir(), que já checa antes do INSERT.
CREATE UNIQUE INDEX IF NOT EXISTS uniq_sessao_aberta_por_pdv
    ON sessoes_caixa (pdv_id) WHERE status = 'aberta';

-- Movimentos manuais (sangria / reforço) dentro da sessão
CREATE TABLE IF NOT EXISTS movimentos_caixa (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    sessao_id    INTEGER NOT NULL,
    operador_id  INTEGER NOT NULL,
    tipo         TEXT NOT NULL,          -- sangria | reforco
    valor        REAL NOT NULL,
    motivo       TEXT,
    criado_em    TEXT NOT NULL DEFAULT (datetime('now','localtime')),
    FOREIGN KEY (sessao_id) REFERENCES sessoes_caixa(id) ON DELETE CASCADE,
    FOREIGN KEY (operador_id) REFERENCES operadores(id)
);

CREATE INDEX IF NOT EXISTS idx_mov_sessao ON movimentos_caixa (sessao_id);

-- Vendas finalizadas (cabeçalho)
CREATE TABLE IF NOT EXISTS vendas (
    id                 INTEGER PRIMARY KEY AUTOINCREMENT,
    operador_id        INTEGER,
    pdv_id             TEXT,
    sessao_id          INTEGER,
    numero_pedido_erp  TEXT,                 -- preenchido após resposta do ERP
    forma_pagamento    TEXT,                 -- dinheiro, debito, credito, pix, outros
    valor_total        REAL NOT NULL DEFAULT 0,
    valor_desconto     REAL NOT NULL DEFAULT 0,
    valor_recebido     REAL,
    valor_troco        REAL,
    -- Status: pendente (offline), finalizada (enviada ao ERP), cupom_transmitido
    status             TEXT NOT NULL DEFAULT 'pendente',
    -- Nome ERP do PDV que VENDEU (o ?pdv= da API). Diferente de pdv_id, que é
    -- a identidade interna: as duas chaves são configuráveis separadamente.
    -- Preenchido na criação para o central poder repassar a venda ao ERP
    -- atribuindo-a ao terminal de origem, e não a ele mesmo.
    pdv_nome           TEXT,
    -- Os dois destinos de uma venda são INDEPENDENTES e cada um tem sua flag.
    -- Não se pode deduzir um do outro: uma venda feita em contingência pode ter
    -- ido pra API (o terminal tinha internet) e ainda não pro banco central.
    --   enviado_erp     : a API do ERP já confirmou o recebimento.
    --   enviado_central : a linha já existe no banco central, OU não precisa ir
    --                     (foi criada direto nele, ou o PDV é standalone).
    -- Só o que tem enviado_central=0 é drenado pelo OutboxSync — e é drenado
    -- SEMPRE, independente de enviado_erp: o banco central é a base do
    -- fechamento de caixa e da auditoria, não um espelho do ERP. Pular a
    -- drenagem porque "a API já tem" faria o fechamento subnotificar.
    enviado_erp        INTEGER NOT NULL DEFAULT 0,
    enviado_central    INTEGER NOT NULL DEFAULT 1,
    -- Chave de idempotência enviada ao ERP. Gerada UMA VEZ na criação e
    -- persistida, justamente para não mudar em retransmissão nem quando a
    -- venda é replicada pro banco central (a replicação atribui um id novo, e
    -- derivar o uuid do id na hora do envio produzia uuids diferentes para a
    -- mesma venda — o ERP não conseguia deduplicar).
    uuid               TEXT,
    -- Diagnóstico de envio ao ERP. tentativas_envio serve de teto para erros
    -- temporários; ultimo_erro é o que a UI mostra numa venda rejeitada.
    tentativas_envio   INTEGER NOT NULL DEFAULT 0,
    ultimo_erro        TEXT,
    criado_em          TEXT NOT NULL DEFAULT (datetime('now','localtime')),
    atualizado_em      TEXT,
    FOREIGN KEY (operador_id) REFERENCES operadores(id),
    FOREIGN KEY (sessao_id)   REFERENCES sessoes_caixa(id)
);

CREATE INDEX IF NOT EXISTS idx_vendas_status    ON vendas (status);
CREATE INDEX IF NOT EXISTS idx_vendas_criado_em ON vendas (criado_em);
CREATE INDEX IF NOT EXISTS idx_vendas_sessao    ON vendas (sessao_id);
CREATE INDEX IF NOT EXISTS idx_vendas_env_erp     ON vendas (enviado_erp);
CREATE INDEX IF NOT EXISTS idx_vendas_env_central ON vendas (enviado_central);
-- Único: duas vendas nunca podem compartilhar uuid, senão o ERP dedupli‐
-- caria vendas legítimas. Parcial porque linhas antigas têm uuid NULL.
CREATE UNIQUE INDEX IF NOT EXISTS uniq_vendas_uuid ON vendas (uuid) WHERE uuid IS NOT NULL;

-- Itens de cada venda
CREATE TABLE IF NOT EXISTS venda_itens (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    venda_id        INTEGER NOT NULL,
    produto_codigo  TEXT NOT NULL,
    descricao       TEXT NOT NULL,
    quantidade      REAL NOT NULL DEFAULT 1,
    preco_unitario  REAL NOT NULL DEFAULT 0,
    desconto        REAL NOT NULL DEFAULT 0,
    subtotal        REAL NOT NULL DEFAULT 0,
    FOREIGN KEY (venda_id) REFERENCES vendas(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_venda_itens_venda ON venda_itens (venda_id);

-- Pagamentos de cada venda (pagamento misto). 1 venda → N formas.
-- vendas.forma_pagamento continua existindo: "misto" quando a venda usa mais
-- de uma forma, ou a única forma quando é só uma. Quem precisa de detalhe
-- (fechamento de caixa) lê daqui.
CREATE TABLE IF NOT EXISTS venda_pagamentos (
    id        INTEGER PRIMARY KEY AUTOINCREMENT,
    venda_id  INTEGER NOT NULL,
    forma     TEXT NOT NULL,                 -- dinheiro | debito | credito | pix | outros
    valor     REAL NOT NULL,
    ordem     INTEGER NOT NULL DEFAULT 0,
    FOREIGN KEY (venda_id) REFERENCES vendas(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_venda_pagamentos_venda ON venda_pagamentos (venda_id);
CREATE INDEX IF NOT EXISTS idx_venda_pagamentos_forma ON venda_pagamentos (forma);

-- Comandas: espelho local do cadastro de comandas do ERP, importado via
-- /api/pdv/comandas?pdv= . O PDV NÃO opera comandas (não lança itens nem
-- baixa comanda no caixa) — a tabela existe só para consulta/conferência.
CREATE TABLE IF NOT EXISTS comandas (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo          TEXT NOT NULL UNIQUE,    -- código da comanda no ERP (ex.: C001, número da mesa)
    erp_id          INTEGER,                 -- id remoto, se vier do ERP
    descricao       TEXT,                    -- ex.: "Mesa 01", "Cliente João"
    status          TEXT NOT NULL DEFAULT 'aberta',
    sincronizado_em TEXT,                    -- última sync com ERP
    criado_em       TEXT NOT NULL DEFAULT (datetime('now','localtime')),
    atualizado_em   TEXT
);

CREATE INDEX IF NOT EXISTS idx_comandas_status ON comandas (status);
CREATE INDEX IF NOT EXISTS idx_comandas_codigo ON comandas (codigo);

-- Log simples de eventos (carga, sync, erros)
CREATE TABLE IF NOT EXISTS logs (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    nivel      TEXT NOT NULL,
    mensagem   TEXT NOT NULL,
    contexto   TEXT,
    criado_em  TEXT NOT NULL DEFAULT (datetime('now','localtime'))
);
