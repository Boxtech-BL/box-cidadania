-- Página de estatísticas: tabelas agregadas recalculadas no fim de cada coleta
-- (BoxCidadania\Estatisticas\Recalculo). A página só lê daqui, nunca agrega votos na hora.
-- Só entram votações de proposições principais (PL, PEC, PLP, MPV, PDL e PLV).

-- Uma linha por votação no plenário, já com o placar contado e a margem.
CREATE TABLE estat_votacoes (
    votacao_id     BIGINT PRIMARY KEY REFERENCES votacoes_oficiais(id) ON DELETE CASCADE,
    casa           TEXT NOT NULL,
    data           TIMESTAMPTZ NOT NULL,
    dia            DATE NOT NULL,
    proposicao_id  BIGINT NOT NULL REFERENCES proposicoes(id) ON DELETE CASCADE,
    tipo           TEXT NOT NULL,
    numero         INTEGER,
    ano            SMALLINT,
    ementa         TEXT NOT NULL,
    descricao      TEXT,
    resultado      TEXT,
    nominal        BOOLEAN NOT NULL,
    secreta        BOOLEAN NOT NULL,
    sim            INTEGER,
    nao            INTEGER,
    abstencao      INTEGER,
    outros         INTEGER,          -- obstrução, art. 17 e outros registros
    total_votos    INTEGER,          -- sim + não + abstenção + outros
    margem         INTEGER,          -- |sim - não|
    margem_pct     NUMERIC(6, 2)     -- margem / (sim + não) * 100
);
CREATE INDEX estat_votacoes_dia_idx ON estat_votacoes (dia DESC, casa);
CREATE INDEX estat_votacoes_tipo_idx ON estat_votacoes (tipo, dia DESC);
CREATE INDEX estat_votacoes_disputa_idx ON estat_votacoes (margem_pct, total_votos DESC) WHERE margem_pct IS NOT NULL;

-- Placar de cada partido em cada votação nominal (partido da época do voto quando a coleta o guarda).
CREATE TABLE estat_partido_votacao (
    votacao_id  BIGINT NOT NULL REFERENCES estat_votacoes(votacao_id) ON DELETE CASCADE,
    partido     TEXT NOT NULL,
    sim         INTEGER NOT NULL,
    nao         INTEGER NOT NULL,
    abstencao   INTEGER NOT NULL,
    outros      INTEGER NOT NULL,
    maioria     TEXT,                -- sim, nao, abstencao ou outros (o mais votado no partido); NULL em empate
    PRIMARY KEY (votacao_id, partido)
);
CREATE INDEX estat_partido_votacao_partido_idx ON estat_partido_votacao (partido);

-- Quando o recálculo rodou pela última vez.
CREATE TABLE estat_atualizacao (
    id             SMALLINT PRIMARY KEY CHECK (id = 1),
    atualizado_em  TIMESTAMPTZ NOT NULL,
    duracao_ms     INTEGER NOT NULL,
    votacoes       INTEGER NOT NULL
);
