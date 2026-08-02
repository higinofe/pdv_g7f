-- Schema MariaDB/MySQL do PDV (v6+: arquitetura cliente-servidor).
-- Aplicado no PDV "servidor" (papel PDV_ROLE=servidor) durante a primeira
-- inicialização do banco. PDVs clientes (PDV_ROLE=cliente) NÃO aplicam
-- este schema — eles se conectam ao MariaDB do servidor que já está pronto.
--
-- Mantém compatibilidade conceitual 1:1 com database/schema.sql (SQLite),
-- mas adapta tipos e construções:
--   - REAL              -> DECIMAL(14,4) (preços/valores monetários)
--   - INTEGER PK AUTOINC-> INT AUTO_INCREMENT
--   - TEXT              -> VARCHAR(...) para chaves/strings curtas, TEXT/LONGTEXT para JSON
--   - DEFAULT (datetime('now','localtime')) -> CURRENT_TIMESTAMP
--   - PRAGMA            -> removido (irrelevante no MySQL)
--   - UNIQUE … WHERE    -> coluna gerada `pdv_id_aberta` + UNIQUE simples
--
-- Charset utf8mb4 + InnoDB em todas as tabelas (transações + FK).

SET NAMES utf8mb4;
SET sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

-- Operadores que podem fazer login no PDV
CREATE TABLE IF NOT EXISTS operadores (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    usuario      VARCHAR(120) NOT NULL UNIQUE,
    senha_hash   VARCHAR(255) NOT NULL,
    nome         VARCHAR(180) NOT NULL,
    email        VARCHAR(180) DEFAULT NULL,
    erp_id       INT DEFAULT NULL,
    perfil       VARCHAR(20)  NOT NULL DEFAULT 'operador',
    ativo        TINYINT(1)   NOT NULL DEFAULT 1,
    criado_em    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_operadores_email  (email),
    INDEX idx_operadores_erp_id (erp_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cache do catálogo de produtos (recarregado pela "Carga de Produtos")
CREATE TABLE IF NOT EXISTS produtos (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    codigo          VARCHAR(60)  NOT NULL,
    codigo_barras   VARCHAR(60)  DEFAULT NULL,
    descricao       VARCHAR(255) NOT NULL,
    preco           DECIMAL(14,4) NOT NULL DEFAULT 0,
    unidade         VARCHAR(10)  DEFAULT 'UN',
    estoque         DECIMAL(14,4) DEFAULT 0,
    ncm             VARCHAR(20)  DEFAULT NULL,
    categoria       VARCHAR(80)  DEFAULT NULL,
    erp_id          INT DEFAULT NULL,
    atualizado_em   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_produtos_codigo        (codigo),
    INDEX idx_produtos_codigo_barras (codigo_barras),
    INDEX idx_produtos_descricao     (descricao),
    INDEX idx_produtos_erp_id        (erp_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sessões de caixa: cada abertura gera uma linha; só pode haver UMA "aberta" por PDV
-- (garantido via coluna gerada `pdv_id_aberta` — substitui UNIQUE WHERE do SQLite).
CREATE TABLE IF NOT EXISTS sessoes_caixa (
    id                    INT AUTO_INCREMENT PRIMARY KEY,
    pdv_id                VARCHAR(64) NOT NULL,
    -- Nome ERP do PDV da sessão (ver vendas.pdv_nome).
    pdv_nome              VARCHAR(120) DEFAULT NULL,
    -- Ponteiro para o id desta sessão no central. Só é usado no SQLite local
    -- (espelho da sessão aberta / rastro da sessão replicada) — no central fica
    -- sempre NULL. Coluna existe aqui para os dois schemas não divergirem.
    -- Ver comentário longo em schema.sql.
    sessao_central_id     INT DEFAULT NULL,
    operador_id           INT NOT NULL,
    operador_fechamento_id INT DEFAULT NULL,
    valor_abertura        DECIMAL(14,2) NOT NULL DEFAULT 0,
    valor_fechamento      DECIMAL(14,2) DEFAULT NULL,
    valor_informado       DECIMAL(14,2) DEFAULT NULL,
    diferenca             DECIMAL(14,2) DEFAULT NULL,
    observacao            TEXT DEFAULT NULL,
    aberto_em             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fechado_em            DATETIME DEFAULT NULL,
    status                VARCHAR(20) NOT NULL DEFAULT 'aberta',
    -- Chave de idempotência do fechamento no ERP: gerada na abertura da sessão e
    -- imutável, inclusive na replicação (que atribui id novo). Ver o comentário
    -- longo em schema.sql.
    uuid                  VARCHAR(36) DEFAULT NULL,
    -- Snapshot JSON do fechamento (gerado por Caixa::snapshotFechamento)
    dados_fechamento      LONGTEXT DEFAULT NULL,
    enviado_erp_em        DATETIME DEFAULT NULL,
    numero_fechamento_erp VARCHAR(60) DEFAULT NULL,
    tentativas_envio      INT NOT NULL DEFAULT 0,
    ultimo_erro_envio     TEXT DEFAULT NULL,
    -- Coluna gerada: vale `pdv_id` quando aberta, NULL caso contrário.
    -- O UNIQUE abaixo equivale ao "UNIQUE INDEX … WHERE status='aberta'" do SQLite.
    pdv_id_aberta         VARCHAR(64) GENERATED ALWAYS AS
        (CASE WHEN status = 'aberta' THEN pdv_id ELSE NULL END) VIRTUAL,
    UNIQUE KEY uniq_sessao_aberta_por_pdv (pdv_id_aberta),
    -- No MySQL o UNIQUE já ignora NULLs, então não precisa ser parcial como no
    -- SQLite: sessões pré-migração convivem até o backfill.
    UNIQUE KEY uniq_sessoes_uuid (uuid),
    INDEX idx_sessoes_status (pdv_id, status),
    FOREIGN KEY (operador_id)            REFERENCES operadores(id),
    FOREIGN KEY (operador_fechamento_id) REFERENCES operadores(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Configurações persistentes (chave/valor)
CREATE TABLE IF NOT EXISTS configuracoes (
    chave         VARCHAR(120) PRIMARY KEY,
    valor         LONGTEXT NOT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Movimentos manuais (sangria / reforço)
CREATE TABLE IF NOT EXISTS movimentos_caixa (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    sessao_id    INT NOT NULL,
    operador_id  INT NOT NULL,
    tipo         VARCHAR(20) NOT NULL,
    valor        DECIMAL(14,2) NOT NULL,
    motivo       TEXT DEFAULT NULL,
    criado_em    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_mov_sessao (sessao_id),
    FOREIGN KEY (sessao_id)   REFERENCES sessoes_caixa(id) ON DELETE CASCADE,
    FOREIGN KEY (operador_id) REFERENCES operadores(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Vendas finalizadas (cabeçalho)
CREATE TABLE IF NOT EXISTS vendas (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    operador_id        INT DEFAULT NULL,
    pdv_id             VARCHAR(64) DEFAULT NULL,
    sessao_id          INT DEFAULT NULL,
    numero_pedido_erp  VARCHAR(60) DEFAULT NULL,
    forma_pagamento    VARCHAR(20) DEFAULT NULL,
    valor_total        DECIMAL(14,2) NOT NULL DEFAULT 0,
    valor_desconto     DECIMAL(14,2) NOT NULL DEFAULT 0,
    valor_recebido     DECIMAL(14,2) DEFAULT NULL,
    valor_troco        DECIMAL(14,2) DEFAULT NULL,
    status             VARCHAR(30) NOT NULL DEFAULT 'pendente',
    -- Nome ERP do PDV que VENDEU (o ?pdv= da API). Diferente de pdv_id, que é a
    -- identidade interna: as duas chaves são configuráveis separadamente.
    pdv_nome           VARCHAR(120) DEFAULT NULL,
    -- Destinos INDEPENDENTES, uma flag cada. Ver comentário longo em schema.sql.
    --   enviado_erp     : a API do ERP já confirmou.
    --   enviado_central : já existe no banco central (ou não precisa ir).
    -- O OutboxSync drena tudo com enviado_central=0 SEMPRE, independente de
    -- enviado_erp — o central é base de fechamento e auditoria, não espelho do ERP.
    enviado_erp        TINYINT(1) NOT NULL DEFAULT 0,
    enviado_central    TINYINT(1) NOT NULL DEFAULT 1,
    -- Chave de idempotência do ERP: gerada na criação e imutável (ver schema.sql).
    uuid               VARCHAR(36) DEFAULT NULL,
    -- Diagnóstico de envio: teto de tentativas e último erro.
    tentativas_envio   INT NOT NULL DEFAULT 0,
    ultimo_erro        TEXT DEFAULT NULL,
    criado_em          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em      DATETIME DEFAULT NULL,
    -- MySQL permite múltiplos NULL num UNIQUE, então este índice equivale ao
    -- "UNIQUE ... WHERE uuid IS NOT NULL" do SQLite sem precisar de truque.
    UNIQUE KEY uniq_vendas_uuid  (uuid),
    INDEX idx_vendas_status      (status),
    INDEX idx_vendas_criado_em   (criado_em),
    INDEX idx_vendas_sessao      (sessao_id),
    INDEX idx_vendas_env_erp     (enviado_erp),
    INDEX idx_vendas_env_central (enviado_central),
    FOREIGN KEY (operador_id) REFERENCES operadores(id),
    FOREIGN KEY (sessao_id)   REFERENCES sessoes_caixa(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Itens de cada venda
CREATE TABLE IF NOT EXISTS venda_itens (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    venda_id        INT NOT NULL,
    produto_codigo  VARCHAR(60) NOT NULL,
    produto_erp_id  INT DEFAULT NULL,
    descricao       VARCHAR(255) NOT NULL,
    quantidade      DECIMAL(14,4) NOT NULL DEFAULT 1,
    preco_unitario  DECIMAL(14,4) NOT NULL DEFAULT 0,
    desconto        DECIMAL(14,2) NOT NULL DEFAULT 0,
    subtotal        DECIMAL(14,2) NOT NULL DEFAULT 0,
    INDEX idx_venda_itens_venda (venda_id),
    FOREIGN KEY (venda_id) REFERENCES vendas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pagamentos de cada venda
CREATE TABLE IF NOT EXISTS venda_pagamentos (
    id        INT AUTO_INCREMENT PRIMARY KEY,
    venda_id  INT NOT NULL,
    forma     VARCHAR(20) NOT NULL,
    valor     DECIMAL(14,2) NOT NULL,
    ordem     INT NOT NULL DEFAULT 0,
    INDEX idx_venda_pagamentos_venda (venda_id),
    INDEX idx_venda_pagamentos_forma (forma),
    FOREIGN KEY (venda_id) REFERENCES vendas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Comandas: espelho local do cadastro do ERP (importação apenas).
-- O PDV não lança itens nem baixa comanda no caixa.
CREATE TABLE IF NOT EXISTS comandas (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    codigo          VARCHAR(60) NOT NULL UNIQUE,
    erp_id          INT DEFAULT NULL,
    descricao       VARCHAR(180) DEFAULT NULL,
    status          VARCHAR(20) NOT NULL DEFAULT 'aberta',
    sincronizado_em DATETIME DEFAULT NULL,
    criado_em       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em   DATETIME DEFAULT NULL,
    INDEX idx_comandas_status (status),
    INDEX idx_comandas_codigo (codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Log simples
CREATE TABLE IF NOT EXISTS logs (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    nivel      VARCHAR(20) NOT NULL,
    mensagem   TEXT NOT NULL,
    contexto   LONGTEXT DEFAULT NULL,
    criado_em  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
