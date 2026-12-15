<?php

declare(strict_types=1);

namespace BoxCidadania\Parlamentares;

use BoxCidadania\Coleta\Presenca;
use BoxCidadania\Support\Clock;
use PDO;

/**
 * Para a página inicial: em cada casa, o último dia com votações nominais antes de hoje (até 7 dias atrás),
 * com as votações, quem faltou e os partidos com maior presença e maior ausência naquele dia.
 *
 * Usa a mesma regra de Presenca: quem estava em exercício no dia e não registrou presença em nenhuma
 * votação nominal do dia faltou; a ausência é justificada se o Senado publicou licença, missão ou AP.
 * O partido é o da data do voto (votos_parlamentares.partido, gravado pela coleta) ou, sem ele, o atual.
 */
final class VotacoesDoDia
{
    public const DIAS_ATRAS = 7;
    /** Partidos com menos parlamentares que isso no dia ficam fora do ranking (1 deputado = 0% ou 100%). */
    public const MINIMO_PARTIDO = 3;
    public const TOP_PARTIDOS = 3;

    public function __construct(private PDO $pdo, private Clock $relogio = new Clock())
    {
    }

    /** @return list<array<string, mixed>> uma entrada por casa que votou no período, Câmara primeiro */
    public function resumo(): array
    {
        $hoje = $this->relogio->agora()->setTimezone(new \DateTimeZone('America/Sao_Paulo'))->format('Y-m-d');
        $limite = (new \DateTimeImmutable($hoje))->modify('-' . self::DIAS_ATRAS . ' days')->format('Y-m-d');
        $stmt = $this->pdo->prepare("SELECT casa, max((data AT TIME ZONE 'America/Sao_Paulo')::date) AS dia FROM votacoes_oficiais
            WHERE nominal AND (data AT TIME ZONE 'America/Sao_Paulo')::date < ?::date
                AND (data AT TIME ZONE 'America/Sao_Paulo')::date >= ?::date
            GROUP BY casa ORDER BY casa");
        $stmt->execute([$hoje, $limite]);
        $resumo = [];
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $casa => $dia) {
            $resumo[] = $this->doDia((string) $casa, (string) $dia);
        }
        return $resumo;
    }

    /** @return array<string, mixed> */
    public function doDia(string $casa, string $dia): array
    {
        $stmt = $this->pdo->prepare("SELECT v.id AS votacao_id, v.descricao, v.resultado, v.votos_sim, v.votos_nao, v.abstencoes,
                p.id, p.casa, p.tipo, p.numero, p.ano, p.ementa
            FROM votacoes_oficiais v JOIN proposicoes p ON p.id = v.proposicao_id
            WHERE v.casa = ? AND v.nominal AND (v.data AT TIME ZONE 'America/Sao_Paulo')::date = ?::date
            ORDER BY v.data, v.id");
        $stmt->execute([$casa, $dia]);
        $votacoes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Quem estava em exercício no dia: pelo período registrado; sem período (cadastro ainda não consultado),
        // quem está em exercício hoje; e, em qualquer caso, quem tem registro numa votação do dia.
        $stmt = $this->pdo->prepare("WITH vot AS (
                SELECT id FROM votacoes_oficiais WHERE casa = ? AND nominal AND (data AT TIME ZONE 'America/Sao_Paulo')::date = ?::date
            ), par AS (
                SELECT p.id, p.nome, p.partido, p.uf FROM parlamentares p
                WHERE p.casa = ? AND (
                    EXISTS (SELECT 1 FROM parlamentares_exercicios e WHERE e.casa = p.casa AND e.parlamentar_id = p.id
                        AND e.inicio <= ?::date AND (e.fim IS NULL OR e.fim >= ?::date))
                    OR (p.em_exercicio AND NOT EXISTS (SELECT 1 FROM parlamentares_exercicios e WHERE e.casa = p.casa AND e.parlamentar_id = p.id))
                    OR EXISTS (SELECT 1 FROM votos_parlamentares vp JOIN vot ON vot.id = vp.votacao_id WHERE vp.casa = p.casa AND vp.parlamentar_id = p.id))
            )
            SELECT par.id, par.nome, par.uf, COALESCE(vp.partido, par.partido) AS partido, vp.voto
            FROM par CROSS JOIN vot
            LEFT JOIN votos_parlamentares vp ON vp.votacao_id = vot.id AND vp.casa = ? AND vp.parlamentar_id = par.id");
        $stmt->execute([$casa, $dia, $casa, $dia, $dia, $casa]);

        $pessoas = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $id = (int) $l['id'];
            $pessoas[$id] ??= ['id' => $id, 'nome' => $l['nome'], 'uf' => $l['uf'], 'partido' => null, 'registros' => 0, 'presente' => 0, 'justificada' => 0];
            $p = &$pessoas[$id];
            if ($l['voto'] !== null && $l['partido'] !== null) {
                $p['partido'] = $l['partido']; // o partido do registro do dia vence o atual
            }
            $p['partido'] ??= $l['partido'];
            $p['registros']++;
            $classe = Presenca::classificar($l['voto']);
            $p['presente'] += $classe === 'presente' ? 1 : 0;
            $p['justificada'] += $classe === 'justificada' ? 1 : 0;
            unset($p);
        }

        $faltaram = [];
        $partidos = [];
        foreach ($pessoas as $p) {
            if ($p['presente'] === 0) {
                $faltaram[] = ['id' => $p['id'], 'nome' => $p['nome'], 'uf' => $p['uf'], 'partido' => $p['partido'], 'justificada' => $p['justificada'] > 0];
            }
            $sigla = $p['partido'] ?? 'Sem partido';
            $partidos[$sigla] ??= ['partido' => $sigla, 'parlamentares' => 0, 'registros' => 0, 'presente' => 0];
            $partidos[$sigla]['parlamentares']++;
            $partidos[$sigla]['registros'] += $p['registros'];
            $partidos[$sigla]['presente'] += $p['presente'];
        }
        usort($faltaram, static fn ($a, $b) => strcmp(\BoxCidadania\Votacao\VotacaoService::chaveOrdem($a['nome']), \BoxCidadania\Votacao\VotacaoService::chaveOrdem($b['nome'])));

        $ranking = array_values(array_filter($partidos, static fn ($x) => $x['parlamentares'] >= self::MINIMO_PARTIDO));
        foreach ($ranking as &$x) {
            $x['presenca'] = $x['registros'] > 0 ? (float) ($x['presente'] / $x['registros']) : 0.0;
        }
        unset($x);
        // Empate: o partido maior primeiro, depois a sigla, para a ordem não depender do banco.
        usort($ranking, static fn ($a, $b) => [$b['presenca'], $b['parlamentares'], $a['partido']] <=> [$a['presenca'], $a['parlamentares'], $b['partido']]);
        // Com poucos partidos, metade de cada lado, para um partido não aparecer nas duas listas.
        $maiorPresenca = array_slice($ranking, 0, min(self::TOP_PARTIDOS, (int) ceil(count($ranking) / 2)));
        $restantes = array_slice($ranking, count($maiorPresenca));
        $maiorAusencia = array_slice(array_reverse($restantes), 0, self::TOP_PARTIDOS);

        return [
            'casa' => $casa,
            'dia' => new \DateTimeImmutable($dia),
            'votacoes' => $votacoes,
            'esperados' => count($pessoas),
            'presentes' => count($pessoas) - count($faltaram),
            'faltaram' => $faltaram,
            'maior_presenca' => $maiorPresenca,
            'maior_ausencia' => $maiorAusencia,
        ];
    }
}
