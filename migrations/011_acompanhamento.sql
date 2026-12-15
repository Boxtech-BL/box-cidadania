-- "Acompanhar meu Deputado ou Senador": o usuário escolhe parlamentares e recebe por e-mail um relatório
-- diário, semanal ou mensal (votos nas votações nominais, presença e proposições votadas).
-- Tudo é apagado junto com a conta (ON DELETE CASCADE). Ver src/Acompanhamento/.

CREATE TABLE acompanhamento_assinaturas (
    usuario_id          BIGINT PRIMARY KEY REFERENCES usuarios(id) ON DELETE CASCADE,
    frequencia          TEXT NOT NULL DEFAULT 'semanal' CHECK (frequencia IN ('diaria', 'semanal', 'mensal')),
    pausado_em          TIMESTAMPTZ,                -- nulo = ativo
    ultimo_periodo_fim  DATE,                       -- último dia do último período já tratado (enviado ou sem atividade)
    falhas_seguidas     SMALLINT NOT NULL DEFAULT 0,
    criado_em           TIMESTAMPTZ NOT NULL DEFAULT now(),
    atualizado_em       TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE acompanhamentos (
    usuario_id      BIGINT NOT NULL REFERENCES acompanhamento_assinaturas(usuario_id) ON DELETE CASCADE,
    casa            TEXT NOT NULL,
    parlamentar_id  BIGINT NOT NULL,
    criado_em       TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (usuario_id, casa, parlamentar_id),
    FOREIGN KEY (casa, parlamentar_id) REFERENCES parlamentares(casa, id) ON DELETE CASCADE
);

-- Registro de cada relatório (para o limite por hora do SMTP e para o acompanhamento). Limpo após 180 dias.
CREATE TABLE acompanhamento_envios (
    id              BIGSERIAL PRIMARY KEY,
    usuario_id      BIGINT NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    frequencia      TEXT NOT NULL,
    periodo_inicio  DATE NOT NULL,
    periodo_fim     DATE NOT NULL,
    situacao        TEXT NOT NULL CHECK (situacao IN ('enviado', 'sem_atividade', 'falha', 'teste')),
    erro            TEXT,
    criado_em       TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX acompanhamento_envios_criado_idx ON acompanhamento_envios (criado_em);
CREATE INDEX acompanhamento_envios_usuario_idx ON acompanhamento_envios (usuario_id);
