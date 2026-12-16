-- Rankings de votações só com a votação do texto (projeto, PEC, substitutivo, redação final, MP),
-- sem requerimentos, destaques e emendas, que também ficam ligados à proposição.
ALTER TABLE estat_votacoes ADD COLUMN texto_principal BOOLEAN NOT NULL DEFAULT FALSE;
CREATE INDEX estat_votacoes_texto_idx ON estat_votacoes (texto_principal, margem_pct) WHERE texto_principal;
