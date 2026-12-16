<?php

declare(strict_types=1);

namespace BoxCidadania\Coleta;

use PDO;

/**
 * Presença dos parlamentares nas votações nominais do plenário. A mesma regra vale para as duas casas:
 *
 *   votações = votações nominais do plenário registradas no app, desde o início da legislatura atual,
 *              em dias em que o parlamentar estava em exercício (ou em que ele tem registro de voto);
 *   presente = registrou voto (sim, não, abstenção, obstrução), presidiu a sessão (art. 17 na Câmara,
 *              art. 51 no Senado) ou estava presente sem votar (P-NRV no Senado);
 *   ausência justificada = licença (LS, LP, LG...), missão (MIS) ou atividade parlamentar (AP).
 *              Só o Senado publica esses códigos; na Câmara toda ausência aparece sem justificativa.
 *   presença = presente / votações.
 *
 * Votações secretas e simbólicas não entram, porque não têm registro individual.
 * Sem os períodos em exercício (cadastro da Câmara ainda não consultado), a presença é estimada do primeiro voto
 * registrado na legislatura até hoje; sem nenhum voto registrado, fica nula. O cadastro corrige depois.
 */
final class Presenca
{
    public const PRESENTE = ['sim', 'nao', 'abstencao', 'obstrucao', 'art17', 'p-nrv'];
    /** Expressão regular (PostgreSQL) dos códigos de ausência justificada do Senado. */
    public const JUSTIFICADA = '^(ap|mis|l[a-z]{1,3})$';

    /** 1º de fevereiro do ano de início da legislatura em curso (2023, 2027, 2031...). */
    public static function inicioLegislatura(\DateTimeImmutable $hoje): string
    {
        $ano = (int) $hoje->format('Y');
        if ((int) $hoje->format('n') === 1) {
            $ano--; // janeiro ainda é da legislatura anterior
        }
        $ano -= (($ano - 2023) % 4 + 4) % 4;
        return sprintf('%04d-02-01', $ano);
    }

    public static function classificar(?string $voto): string
    {
        if ($voto === null) {
            return 'ausente';
        }
        if (in_array($voto, self::PRESENTE, true) || str_starts_with($voto, 'presidente')) {
            return 'presente';
        }
        return preg_match('/' . self::JUSTIFICADA . '/', $voto) ? 'justificada' : 'ausente';
    }

    /** @return array{parlamentares: int, com_presenca: int, desde: string} */
    public static function recalcular(PDO $pdo, string $casa, ?\DateTimeImmutable $hoje = null): array
    {
        $desde = self::inicioLegislatura($hoje ?? new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')));
        $presentes = implode(',', array_map(fn ($v) => $pdo->quote($v), self::PRESENTE));
        $sql = "WITH vot AS (
                SELECT id, (data AT TIME ZONE 'America/Sao_Paulo')::date AS dia FROM votacoes_oficiais
                WHERE casa = ? AND nominal AND (data AT TIME ZONE 'America/Sao_Paulo')::date >= ?::date
            ), par AS (
                SELECT p.id, EXISTS (SELECT 1 FROM parlamentares_exercicios e WHERE e.casa = p.casa AND e.parlamentar_id = p.id) AS tem_periodo
                FROM parlamentares p WHERE p.casa = ? AND p.em_exercicio
            ), primeiro AS (
                SELECT vp.parlamentar_id AS pid, min(v.dia) AS dia FROM votos_parlamentares vp
                JOIN vot v ON v.id = vp.votacao_id WHERE vp.casa = ? GROUP BY vp.parlamentar_id
            ), esperadas AS (
                SELECT e.parlamentar_id AS pid, v.id AS vid
                FROM parlamentares_exercicios e JOIN par ON par.id = e.parlamentar_id
                JOIN vot v ON v.dia >= e.inicio AND (e.fim IS NULL OR v.dia <= e.fim)
                WHERE e.casa = ?
                UNION
                SELECT vp.parlamentar_id, vp.votacao_id FROM votos_parlamentares vp
                JOIN vot v ON v.id = vp.votacao_id JOIN par ON par.id = vp.parlamentar_id
                WHERE vp.casa = ?
                UNION
                -- Sem os períodos em exercício (cadastro da Câmara ainda não consultado): estimativa a partir do
                -- primeiro voto registrado na legislatura até hoje. O cadastro corrige na rodada em que chegar.
                SELECT pv.pid, v.id FROM primeiro pv JOIN par ON par.id = pv.pid AND NOT par.tem_periodo
                JOIN vot v ON v.dia >= pv.dia
            ), cont AS (
                SELECT x.pid, count(*) AS total,
                    count(*) FILTER (WHERE vp.voto IN ({$presentes}) OR vp.voto LIKE 'presidente%') AS presentes,
                    count(*) FILTER (WHERE vp.voto ~ ?) AS justificadas
                FROM esperadas x
                LEFT JOIN votos_parlamentares vp ON vp.votacao_id = x.vid AND vp.casa = ? AND vp.parlamentar_id = x.pid
                GROUP BY x.pid
            )
            UPDATE parlamentares p SET
                presenca_desde = CASE WHEN par.tem_periodo THEN ?::date ELSE pv.dia END,
                presenca_votacoes = CASE WHEN par.tem_periodo OR pv.pid IS NOT NULL THEN COALESCE(c.total, 0) END,
                presenca_presente = CASE WHEN par.tem_periodo OR pv.pid IS NOT NULL THEN COALESCE(c.presentes, 0) END,
                presenca_justificadas = CASE WHEN par.tem_periodo OR pv.pid IS NOT NULL THEN COALESCE(c.justificadas, 0) END,
                presenca_calculada_em = now()
            FROM par LEFT JOIN cont c ON c.pid = par.id LEFT JOIN primeiro pv ON pv.pid = par.id
            WHERE p.casa = ? AND p.id = par.id
            RETURNING par.tem_periodo OR pv.pid IS NOT NULL";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$casa, $desde, $casa, $casa, $casa, $casa, self::JUSTIFICADA, $casa, $desde, $casa]);
        $linhas = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return [
            'parlamentares' => count($linhas),
            'com_presenca' => count(array_filter($linhas)),
            'desde' => $desde,
        ];
    }
}
