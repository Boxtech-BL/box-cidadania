-- Acompanhar uma proposição por e-mail: entra no mesmo relatório (e na mesma frequência) do acompanhamento
-- de parlamentares, com tramitação, pauta, votações no plenário, vetos e o resultado da consulta do app.
-- Apagado com a assinatura (descadastro) ou com a conta. Ver src/Acompanhamento/RelatorioProposicoes.php.

CREATE TABLE acompanhamentos_proposicoes (
    usuario_id     BIGINT NOT NULL REFERENCES acompanhamento_assinaturas(usuario_id) ON DELETE CASCADE,
    proposicao_id  BIGINT NOT NULL REFERENCES proposicoes(id) ON DELETE CASCADE,
    criado_em      TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (usuario_id, proposicao_id)
);
CREATE INDEX acompanhamentos_proposicoes_prop_idx ON acompanhamentos_proposicoes (proposicao_id);
