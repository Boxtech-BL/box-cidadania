<?php

declare(strict_types=1);

namespace BoxCidadania\Estatisticas;

use BoxCidadania\Support\Transacao;
use BoxCidadania\Votacao\Materias;
use PDO;

/**
 * Recalcula as tabelas estat_* a partir de votacoes_oficiais e votos_parlamentares.
 * Roda no fim de cada coleta (ExecucaoColeta) e leva poucos segundos mesmo com 5 anos de votações,
 * porque são só alguns INSERT ... SELECT. A página de estatísticas só lê dessas tabelas.
 */
final class Recalculo
{
    /**
     * A votação é do texto da proposição (projeto, PEC, substitutivo, redação final, MP), e não de requerimento,
     * destaque ou emenda: a descrição começa com "Aprovado o Projeto...", "Rejeitada a Proposta de Emenda...",
     * "Votação nominal do Projeto..." etc. Expressão sobre a coluna descricao.
     */
    public const TEXTO_PRINCIPAL_SQL = "COALESCE(descricao, '') ~* '^\\s*(aprovad[oa]s?|rejeitad[oa]s?|mantid[oa]s?|vota..o nominal(?: d[oa]s?)?),?\\s+(em (primeiro|segundo|1.|2.) turno,?\\s+)?((o|a|os|as|do|da|dos|das)\\s+)?(projeto|proposta de emenda|substitutivo|medida provis|reda..o final|texto|subemenda substitutiva global|emenda aglutinativa substitutiva global|(pec|pl|plp|pdl|mpv|plv)\\s)'";

    /** Grafias de "sem partido" nas fontes. */
    private const SEM_PARTIDO = ['S.PART.', 'S/PARTIDO', 'SEM REGISTRO', 'SEM PARTIDO', 'S/ PARTIDO', 'S. PART.'];

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{votacoes: int, partidos: int, proposicoes: int, duracao_ms: int} */
    public function recalcular(): array
    {
        $inicio = hrtime(true);
        // Partido da época do voto, quando a coleta já o guarda; senão o partido atual do parlamentar.
        $partido = $this->temColuna('votos_parlamentares', 'partido')
            ? "COALESCE(NULLIF(vp.partido, ''), pa.partido, 'SEM PARTIDO')"
            : "COALESCE(pa.partido, 'SEM PARTIDO')";
        $tipos = Materias::sql('p.tipo');

        $contagem = ['votacoes' => 0, 'partidos' => 0, 'proposicoes' => 0];
        Transacao::executar($this->pdo, function () use ($partido, $tipos, &$contagem) {
            // Uma coleta por vez já é garantida pela trava; o DELETE + INSERT fica numa transação
            // para a página nunca ver as tabelas vazias.
            $this->pdo->exec('DELETE FROM estat_proposicoes');
            $this->pdo->exec('DELETE FROM estat_partido_votacao');
            $this->pdo->exec('DELETE FROM estat_votacoes');

            $contagem['votacoes'] = (int) $this->pdo->exec("INSERT INTO estat_votacoes
                    (votacao_id, casa, data, dia, proposicao_id, tipo, numero, ano, ementa, descricao, resultado, nominal, secreta,
                     sim, nao, abstencao, outros, total_votos, margem, margem_pct, texto_principal)
                SELECT v.id, v.casa, v.data, (v.data AT TIME ZONE 'America/Sao_Paulo')::date, p.id, upper(p.tipo), p.numero, p.ano,
                       p.ementa, v.descricao, v.resultado, v.nominal, v.secreta,
                       c.sim, c.nao, c.abstencao, c.outros,
                       c.sim + c.nao + COALESCE(c.abstencao, 0) + COALESCE(c.outros, 0),
                       abs(c.sim - c.nao),
                       CASE WHEN c.sim + c.nao > 0 THEN round(100.0 * abs(c.sim - c.nao) / (c.sim + c.nao), 2) END,
                       " . str_replace('descricao', 'v.descricao', self::TEXTO_PRINCIPAL_SQL) . "
                FROM votacoes_oficiais v
                JOIN proposicoes p ON p.id = v.proposicao_id
                LEFT JOIN LATERAL (
                    SELECT count(*) FILTER (WHERE voto = 'sim') AS sim,
                           count(*) FILTER (WHERE voto = 'nao') AS nao,
                           count(*) FILTER (WHERE voto = 'abstencao') AS abstencao,
                           count(*) FILTER (WHERE voto NOT IN ('sim', 'nao', 'abstencao')) AS outros,
                           count(*) AS total
                    FROM votos_parlamentares x WHERE x.votacao_id = v.id
                ) vp ON v.nominal
                CROSS JOIN LATERAL (
                    -- Votação nominal: conta os votos individuais. Secreta ou sem votos gravados: usa o placar da fonte.
                    SELECT CASE WHEN vp.total > 0 THEN vp.sim::int ELSE v.votos_sim END AS sim,
                           CASE WHEN vp.total > 0 THEN vp.nao::int ELSE v.votos_nao END AS nao,
                           CASE WHEN vp.total > 0 THEN vp.abstencao::int ELSE v.abstencoes END AS abstencao,
                           CASE WHEN vp.total > 0 THEN vp.outros::int END AS outros
                ) c
                WHERE {$tipos}");

            $contagem['partidos'] = (int) $this->pdo->exec("INSERT INTO estat_partido_votacao
                    (votacao_id, partido, sim, nao, abstencao, outros, maioria)
                SELECT t.votacao_id, t.partido, t.sim, t.nao, t.abstencao, t.outros,
                       CASE
                         WHEN t.sim > greatest(t.nao, t.abstencao, t.outros) THEN 'sim'
                         WHEN t.nao > greatest(t.sim, t.abstencao, t.outros) THEN 'nao'
                         WHEN t.abstencao > greatest(t.sim, t.nao, t.outros) THEN 'abstencao'
                         WHEN t.outros > greatest(t.sim, t.nao, t.abstencao) THEN 'outros'
                       END
                FROM (
                    SELECT vp.votacao_id, CASE WHEN upper({$partido}) IN ('" . implode("', '", self::SEM_PARTIDO) . "') THEN 'SEM PARTIDO'
                           ELSE upper({$partido}) END AS partido,
                           count(*) FILTER (WHERE vp.voto = 'sim')::int AS sim,
                           count(*) FILTER (WHERE vp.voto = 'nao')::int AS nao,
                           count(*) FILTER (WHERE vp.voto = 'abstencao')::int AS abstencao,
                           count(*) FILTER (WHERE vp.voto NOT IN ('sim', 'nao', 'abstencao'))::int AS outros
                    FROM votos_parlamentares vp
                    JOIN estat_votacoes ev ON ev.votacao_id = vp.votacao_id
                    LEFT JOIN parlamentares pa ON pa.casa = vp.casa AND pa.id = vp.parlamentar_id
                    GROUP BY 1, 2
                ) t");

            $contagem['proposicoes'] = $this->proposicoes();
        });

        $duracao = (int) ((hrtime(true) - $inicio) / 1_000_000);
        $this->pdo->prepare('INSERT INTO estat_atualizacao (id, atualizado_em, duracao_ms, votacoes) VALUES (1, now(), ?, ?)
            ON CONFLICT (id) DO UPDATE SET atualizado_em = EXCLUDED.atualizado_em, duracao_ms = EXCLUDED.duracao_ms,
                votacoes = EXCLUDED.votacoes')->execute([$duracao, $contagem['votacoes']]);
        return $contagem + ['duracao_ms' => $duracao];
    }

    private function temColuna(string $tabela, string $coluna): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?');
        $stmt->execute([$tabela, $coluna]);
        return (bool) $stmt->fetchColumn();
    }

    /** Só a tabela estat_proposicoes, depois de uma rodada de tramitação. */
    public function recalcularProposicoes(): int
    {
        return Transacao::executar($this->pdo, function (): int {
            $this->pdo->exec('DELETE FROM estat_proposicoes');
            return $this->proposicoes();
        });
    }

    /**
     * Uma linha por proposição principal com os números de tramitação. A data de aprovação no plenário vem da fonte
     * quando ela informa (Senado); senão, da primeira votação aprovada do texto (projeto, substitutivo, PEC, redação
     * final...), deixando de fora requerimentos, destaques e urgências, que também aparecem como "aprovada".
     */
    private function proposicoes(): int
    {
        $tipos = Materias::sql('upper(p.tipo)');
        return (int) $this->pdo->exec("INSERT INTO estat_proposicoes
                (proposicao_id, casa, tipo, numero, ano, ementa, data_apresentacao, ultima_movimentacao_em, dias_parada,
                 situacao_tramitacao, em_tramitacao, primeira_aprovacao, dias_ate_aprovacao, qtd_emendas, desfecho, norma_gerada,
                 veto_total, veto_deliberacao, veto_data)
            SELECT p.id, p.casa, upper(p.tipo), p.numero, p.ano, p.ementa, ori.data, p.ultima_movimentacao_em,
                   -- Apensada (Tramitando em Conjunto) segue a principal: não conta como parada.
                   CASE WHEN p.em_tramitacao AND NOT p.fora_da_casa AND p.ultima_movimentacao_em IS NOT NULL
                        AND COALESCE(p.situacao_tramitacao, '') !~* '(tramitando em conjunto|apensad)'
                        THEN greatest(0, current_date - (p.ultima_movimentacao_em AT TIME ZONE 'America/Sao_Paulo')::date) END,
                   p.situacao_tramitacao, p.em_tramitacao,
                   ap.dia,
                   CASE WHEN ap.dia >= ori.data THEN ap.dia - ori.data END,
                   p.qtd_emendas,
                   COALESCE(p.desfecho, CASE WHEN ve.total THEN 'vetada_total' WHEN ve.id IS NOT NULL THEN 'sancionada_veto_parcial' END),
                   p.norma_gerada, ve.total, ve.deliberacao, COALESCE(ve.data_deliberacao, ve.data_apresentacao)
            FROM proposicoes p
            CROSS JOIN LATERAL (
                SELECT COALESCE(p.aprovacao_plenario_em, (
                    SELECT min(ev.dia) FROM estat_votacoes ev
                    WHERE ev.proposicao_id = p.id AND ev.resultado = 'aprovada' AND ev.texto_principal
                )) AS dia
            ) ap
            -- Apresentação na Casa de origem: o mesmo projeto (tipo, número e ano) pode estar nas duas Casas, e no
            -- Senado a data de um projeto vindo da Câmara é a da chegada.
            CROSS JOIN LATERAL (
                SELECT COALESCE(min(o.data_apresentacao), p.data_apresentacao) AS data FROM proposicoes o
                WHERE upper(o.tipo) = upper(p.tipo) AND o.numero = p.numero AND o.ano = p.ano
            ) ori
            LEFT JOIN LATERAL (
                SELECT v.* FROM vetos v WHERE v.alvo_tipo = upper(p.tipo) AND v.alvo_numero = p.numero AND v.alvo_ano = p.ano
                ORDER BY v.data_apresentacao DESC NULLS LAST LIMIT 1
            ) ve ON true
            WHERE {$tipos}");
    }
}
