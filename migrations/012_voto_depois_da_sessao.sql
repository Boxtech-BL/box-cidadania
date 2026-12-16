-- O cidadão pode votar (ou mudar o voto) mesmo depois do início da sessão do plenário.
-- depois_da_sessao marca o voto dado ou mudado quando a votação no plenário já tinha começado
-- (ou a proposição já tinha saído da pauta), para mostrar à parte a opinião dada antes do resultado real.
-- Os votos que já existem foram todos dados antes (até aqui o app fechava a votação no início da sessão).
ALTER TABLE votos_cidadania ADD COLUMN depois_da_sessao BOOLEAN NOT NULL DEFAULT false;
