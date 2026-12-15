-- Carga histórica das votações do plenário (5 anos), feita dia a dia em várias chamadas curtas.
-- Uma linha por casa guarda até onde a carga chegou, para retomar de onde parou.
CREATE TABLE carga_historica (
    casa          TEXT PRIMARY KEY CHECK (casa IN ('camara', 'senado')),
    inicio        DATE NOT NULL,
    fim           DATE NOT NULL,
    proximo_dia   DATE NOT NULL,
    iniciada_em   TIMESTAMPTZ NOT NULL DEFAULT now(),
    atualizada_em TIMESTAMPTZ NOT NULL DEFAULT now(),
    concluida_em  TIMESTAMPTZ,
    totais        JSONB NOT NULL DEFAULT '{}',
    ultimo_erro   TEXT
);

-- A lista de proposições ordena as encerradas pela data da última votação.
CREATE INDEX proposicoes_data_votacao_idx ON proposicoes (data_votacao DESC NULLS LAST);

-- Partido do parlamentar na data do voto (parlamentares.partido guarda só o atual; em 5 anos há muita troca).
ALTER TABLE votos_parlamentares ADD COLUMN IF NOT EXISTS partido TEXT;
