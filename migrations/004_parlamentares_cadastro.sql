-- Cadastro básico dos parlamentares (dados públicos das APIs da Câmara e do Senado) e presença
-- nas votações nominais do plenário. Não guarda CPF, data de nascimento nem outros dados pessoais
-- que as APIs também publicam.

ALTER TABLE parlamentares ADD COLUMN nome_civil TEXT;
ALTER TABLE parlamentares ADD COLUMN foto_url TEXT;
ALTER TABLE parlamentares ADD COLUMN email TEXT;
ALTER TABLE parlamentares ADD COLUMN telefone TEXT;
ALTER TABLE parlamentares ADD COLUMN gabinete TEXT;
ALTER TABLE parlamentares ADD COLUMN situacao TEXT;        -- situação do mandato na fonte (ex.: Exercício)
ALTER TABLE parlamentares ADD COLUMN condicao TEXT;        -- Titular / Suplente
ALTER TABLE parlamentares ADD COLUMN pagina_url TEXT;      -- página oficial
ALTER TABLE parlamentares ADD COLUMN cadastro_atualizado_em TIMESTAMPTZ;

-- Presença calculada (ver src/Coleta/Presenca.php): votações nominais do plenário desde presenca_desde
-- em que o parlamentar estava em exercício, das quais esteve presente / teve ausência justificada.
ALTER TABLE parlamentares ADD COLUMN presenca_desde DATE;
ALTER TABLE parlamentares ADD COLUMN presenca_votacoes INTEGER;
ALTER TABLE parlamentares ADD COLUMN presenca_presente INTEGER;
ALTER TABLE parlamentares ADD COLUMN presenca_justificadas INTEGER;
ALTER TABLE parlamentares ADD COLUMN presenca_calculada_em TIMESTAMPTZ;

-- Períodos em exercício (Câmara: /deputados/{id}/historico; Senado: Mandato.Exercicios). fim nulo = em exercício.
CREATE TABLE parlamentares_exercicios (
    casa           TEXT NOT NULL,
    parlamentar_id BIGINT NOT NULL,
    inicio         DATE NOT NULL,
    fim            DATE,
    PRIMARY KEY (casa, parlamentar_id, inicio),
    FOREIGN KEY (casa, parlamentar_id) REFERENCES parlamentares(casa, id) ON DELETE CASCADE
);

-- Partido do parlamentar na data do voto. A carga histórica (004_carga_historica.sql) cria a mesma coluna;
-- IF NOT EXISTS deixa as duas migrations rodarem em qualquer ordem.
ALTER TABLE votos_parlamentares ADD COLUMN IF NOT EXISTS partido TEXT;

CREATE INDEX IF NOT EXISTS votos_parlamentares_parlamentar_idx ON votos_parlamentares (casa, parlamentar_id);
CREATE INDEX IF NOT EXISTS votacoes_oficiais_casa_data_idx ON votacoes_oficiais (casa, data) WHERE nominal;

-- Tarefas novas da coleta: cadastro individual (Câmara) e cálculo da presença; 'estatisticas' e 'tramitacao'
-- já ficam liberadas para a página de estatísticas (combinado entre os PRs para não recriar o CHECK duas vezes).
ALTER TABLE coleta_execucoes DROP CONSTRAINT IF EXISTS coleta_execucoes_tipo_check;
ALTER TABLE coleta_execucoes ADD CONSTRAINT coleta_execucoes_tipo_check
    CHECK (tipo IN ('pauta', 'resultados', 'parlamentares', 'cadastro', 'presenca', 'estatisticas', 'tramitacao'));
