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
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{votacoes: int, partidos: int, proposicoes: int, duracao_ms: int} */
    public function recalcular(): array
    {
        $inicio = hrtime(true);
        // Partido da época do voto, quando a coleta já o guarda; senão o partido atual do parlamentar.
        $partido = $this->temColuna('votos_parlamentares', 'partido')
            ? "COALESCE(NULLIF(vp.partido, ''), pa.partido, 'Sem partido')"
            : "COALESCE(pa.partido, 'Sem partido')";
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
                     sim, nao, abstencao, outros, total_votos, margem, margem_pct)
                SELECT v.id, v.casa, v.data, (v.data AT TIME ZONE 'America/Sao_Paulo')::date, p.id, upper(p.tipo), p.numero, p.ano,
                       p.ementa, v.descricao, v.resultado, v.nominal, v.secreta,
                       c.sim, c.nao, c.abstencao, c.outros,
                       c.sim + c.nao + COALESCE(c.abstencao, 0) + COALESCE(c.outros, 0),
                       abs(c.sim - c.nao),
                       CASE WHEN c.sim + c.nao > 0 THEN round(100.0 * abs(c.sim - c.nao) / (c.sim + c.nao), 2) END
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
                    SELECT vp.votacao_id, upper({$partido}) AS partido,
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
            SELECT p.id, p.casa, upper(p.tipo), p.numero, p.ano, p.ementa, p.data_apresentacao, p.ultima_movimentacao_em,
                   CASE WHEN p.em_tramitacao AND NOT p.fora_da_casa AND p.ultima_movimentacao_em IS NOT NULL
                        THEN greatest(0, current_date - (p.ultima_movimentacao_em AT TIME ZONE 'America/Sao_Paulo')::date) END,
                   p.situacao_tramitacao, p.em_tramitacao,
                   ap.dia,
                   CASE WHEN ap.dia >= p.data_apresentacao THEN ap.dia - p.data_apresentacao END,
                   p.qtd_emendas,
                   COALESCE(p.desfecho, CASE WHEN ve.total THEN 'vetada_total' WHEN ve.id IS NOT NULL THEN 'sancionada_veto_parcial' END),
                   p.norma_gerada, ve.total, ve.deliberacao, COALESCE(ve.data_deliberacao, ve.data_apresentacao)
            FROM proposicoes p
            CROSS JOIN LATERAL (
                SELECT COALESCE(p.aprovacao_plenario_em, (
                    SELECT min(ev.dia) FROM estat_votacoes ev
                    WHERE ev.proposicao_id = p.id AND ev.resultado = 'aprovada'
                      AND ev.descricao ~* '(projeto|proposta|substitutivo|medida provis|reda..o final|parecer|emenda aglutinativa|texto)'
                      AND ev.descricao !~* '(requerimento|destaque|urg.ncia|adiamento|retirada|encerramento|prefer.ncia)'
                )) AS dia
            ) ap
            LEFT JOIN LATERAL (
                SELECT v.* FROM vetos v WHERE v.alvo_tipo = upper(p.tipo) AND v.alvo_numero = p.numero AND v.alvo_ano = p.ano
                ORDER BY v.data_apresentacao DESC NULLS LAST LIMIT 1
            ) ve ON true
            WHERE {$tipos}");
    }
}
