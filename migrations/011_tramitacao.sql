-- Tramitação, emendas, sanção e veto das proposições acompanhadas (tarefa 'tramitacao' da coleta).

-- Dados da tramitação na Casa de cada proposição (proposicoes.casa).
ALTER TABLE proposicoes ADD COLUMN data_apresentacao DATE;           -- apresentação na Casa (no Senado, a chegada se veio da Câmara)
ALTER TABLE proposicoes ADD COLUMN ultima_movimentacao_em TIMESTAMPTZ; -- último andamento registrado pela Casa
ALTER TABLE proposicoes ADD COLUMN situacao_tramitacao TEXT;          -- texto da Casa, ex.: "Aguardando Parecer"
ALTER TABLE proposicoes ADD COLUMN em_tramitacao BOOLEAN;             -- NULL = ainda não consultado
ALTER TABLE proposicoes ADD COLUMN fora_da_casa BOOLEAN NOT NULL DEFAULT FALSE; -- seguiu para a outra Casa ou para o Congresso
ALTER TABLE proposicoes ADD COLUMN desfecho TEXT;                     -- ver BoxCidadania\Tramitacao\Desfecho
ALTER TABLE proposicoes ADD COLUMN norma_gerada TEXT;                 -- ex.: "Lei nº 14.810 de 12/01/2024"
ALTER TABLE proposicoes ADD COLUMN qtd_emendas INTEGER;
ALTER TABLE proposicoes ADD COLUMN aprovacao_plenario_em DATE;      -- aprovação no plenário da Casa, quando a fonte informa (Senado)
ALTER TABLE proposicoes ADD COLUMN tramitacao_atualizada_em TIMESTAMPTZ;
CREATE INDEX proposicoes_tramitacao_fila_idx ON proposicoes (tramitacao_atualizada_em NULLS FIRST);

-- Vetos do Presidente da República analisados pelo Congresso Nacional (sessão conjunta).
-- Fonte: Senado, /dadosabertos/processo?sigla=VET&ano=AAAA.
CREATE TABLE vetos (
    id                 BIGINT PRIMARY KEY,          -- id do processo no Senado
    identificacao      TEXT NOT NULL,               -- "VET 2/2024"
    total              BOOLEAN NOT NULL,            -- veto total (true) ou parcial
    ementa             TEXT NOT NULL,
    data_apresentacao  DATE,
    data_deliberacao   DATE,
    deliberacao        TEXT,                        -- mantido, derrubado, derrubado_parcial, prejudicado ou NULL (pendente)
    alvo_tipo          TEXT,                        -- projeto vetado, lido da ementa
    alvo_numero        INTEGER,
    alvo_ano           SMALLINT,
    proposicao_id      BIGINT REFERENCES proposicoes(id) ON DELETE SET NULL,
    norma_gerada       TEXT,
    atualizado_em      TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX vetos_proposicao_idx ON vetos (proposicao_id);
CREATE INDEX vetos_alvo_idx ON vetos (alvo_tipo, alvo_numero, alvo_ano);

-- Uma linha por proposição principal, para os rankings de tramitação da página de estatísticas.
CREATE TABLE estat_proposicoes (
    proposicao_id          BIGINT PRIMARY KEY REFERENCES proposicoes(id) ON DELETE CASCADE,
    casa                   TEXT NOT NULL,
    tipo                   TEXT NOT NULL,
    numero                 INTEGER,
    ano                    SMALLINT,
    ementa                 TEXT NOT NULL,
    data_apresentacao      DATE,
    ultima_movimentacao_em TIMESTAMPTZ,
    dias_parada            INTEGER,     -- só em tramitação na própria Casa
    situacao_tramitacao    TEXT,
    em_tramitacao          BOOLEAN,
    primeira_aprovacao     DATE,        -- primeira votação aprovada no plenário da Casa
    dias_ate_aprovacao     INTEGER,     -- da apresentação até essa votação
    qtd_emendas            INTEGER,
    desfecho               TEXT,
    norma_gerada           TEXT,
    veto_total             BOOLEAN,     -- NULL = sem veto
    veto_deliberacao       TEXT,
    veto_data              DATE
);
CREATE INDEX estat_proposicoes_parada_idx ON estat_proposicoes (dias_parada DESC) WHERE dias_parada IS NOT NULL;
CREATE INDEX estat_proposicoes_rapida_idx ON estat_proposicoes (dias_ate_aprovacao) WHERE dias_ate_aprovacao IS NOT NULL;
