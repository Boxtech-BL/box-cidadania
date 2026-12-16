<?php

declare(strict_types=1);

namespace BoxCidadania\Acompanhamento;

use BoxCidadania\Coleta\Presenca;
use BoxCidadania\Parlamentares\Parlamentares;
use BoxCidadania\Pauta\PautaSemana;
use BoxCidadania\Votacao\VotacaoService;
use PDO;

/**
 * Atuação de um parlamentar num período, a partir das votações nominais do plenário gravadas no app:
 * o registro dele em cada votação (voto, ausência justificada ou ausência), a presença pela mesma regra
 * de src/Coleta/Presenca.php, as proposições votadas e se ele votou como a maioria do próprio partido.
 */
final class Relatorio
{
    /** Votações listadas por parlamentar no e-mail; o resto fica no link da página dele. */
    public const MAX_VOTACOES = 40;

    public function __construct(private PDO $pdo, private string $urlBase)
    {
    }

    /**
     * @param array<string, mixed> $p linha de parlamentares (com presenca_*)
     * @return array<string, mixed>
     */
    public function doParlamentar(array $p, Periodo $periodo): array
    {
        [$de, $ate] = $periodo->limites();
        $casa = (string) $p['casa'];
        $id = (int) $p['id'];
        // Votações esperadas: as dos dias em exercício (ou todas, se os períodos ainda não foram consultados
        // e ele está em exercício), mais qualquer uma em que ele tenha registro.
        $sql = "WITH vot AS (
                SELECT v.id, v.data, v.descricao, v.resultado, v.proposicao_id,
                    (v.data AT TIME ZONE 'America/Sao_Paulo')::date AS dia
                FROM votacoes_oficiais v WHERE v.casa = :casa AND v.nominal AND v.data >= :de AND v.data < :ate
            ), tem_periodo AS (
                SELECT EXISTS (SELECT 1 FROM parlamentares_exercicios WHERE casa = :casa AND parlamentar_id = :id) AS sim
            ), esperadas AS (
                SELECT vot.id FROM vot, tem_periodo t
                WHERE (t.sim AND EXISTS (SELECT 1 FROM parlamentares_exercicios e WHERE e.casa = :casa AND e.parlamentar_id = :id
                        AND vot.dia >= e.inicio AND (e.fim IS NULL OR vot.dia <= e.fim)))
                   OR (NOT t.sim AND :em_exercicio)
                UNION
                SELECT vp.votacao_id FROM votos_parlamentares vp JOIN vot ON vot.id = vp.votacao_id
                WHERE vp.casa = :casa AND vp.parlamentar_id = :id
            )
            SELECT vot.id AS votacao_id, vot.data, vot.descricao, vot.resultado, vp.voto,
                COALESCE(vp.partido, :partido) AS partido_na_data,
                pr.id, pr.casa, pr.tipo, pr.numero, pr.ano, pr.ementa,
                b.sim AS bancada_sim, b.nao AS bancada_nao
            FROM esperadas x
            JOIN vot ON vot.id = x.id
            JOIN proposicoes pr ON pr.id = vot.proposicao_id
            LEFT JOIN votos_parlamentares vp ON vp.votacao_id = vot.id AND vp.casa = :casa AND vp.parlamentar_id = :id
            LEFT JOIN LATERAL (
                SELECT count(*) FILTER (WHERE o.voto = 'sim') AS sim, count(*) FILTER (WHERE o.voto = 'nao') AS nao
                FROM votos_parlamentares o
                LEFT JOIN parlamentares op ON op.casa = o.casa AND op.id = o.parlamentar_id
                WHERE o.votacao_id = vot.id AND o.parlamentar_id <> :id
                  AND COALESCE(o.partido, op.partido) = COALESCE(vp.partido, :partido)
            ) b ON true
            ORDER BY vot.data, vot.id";
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue('casa', $casa);
        $stmt->bindValue('id', $id, PDO::PARAM_INT);
        $stmt->bindValue('de', $de);
        $stmt->bindValue('ate', $ate);
        $stmt->bindValue('em_exercicio', (bool) $p['em_exercicio'], PDO::PARAM_BOOL);
        $stmt->bindValue('partido', $p['partido']);
        $stmt->execute();

        $votacoes = [];
        $cont = ['presente' => 0, 'justificada' => 0, 'ausente' => 0];
        $comPartido = 0;
        $contraPartido = 0;
        $proposicoes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $v['registro'] = Presenca::classificar($v['voto']);
            $cont[$v['registro']]++;
            // Maioria dos outros do mesmo partido entre Sim e Não (só com 2 ou mais deles votando).
            $sim = (int) $v['bancada_sim'];
            $nao = (int) $v['bancada_nao'];
            $v['maioria_partido'] = ($sim + $nao >= 2 && $sim !== $nao) ? ($sim > $nao ? 'sim' : 'nao') : null;
            $v['com_partido'] = null;
            if ($v['maioria_partido'] !== null && in_array($v['voto'], ['sim', 'nao'], true)) {
                $v['com_partido'] = $v['voto'] === $v['maioria_partido'];
                $v['com_partido'] ? $comPartido++ : $contraPartido++;
            }
            $proposicoes[(int) $v['id']] = true;
            $votacoes[] = $v;
        }
        return [
            'parlamentar' => $p,
            'votacoes' => $votacoes,
            'total' => count($votacoes),
            'presentes' => $cont['presente'],
            'justificadas' => $cont['justificada'],
            'ausencias' => $cont['justificada'] + $cont['ausente'],
            'com_partido' => $comPartido,
            'contra_partido' => $contraPartido,
            'proposicoes' => count($proposicoes),
        ];
    }

    /**
     * @param list<array<string, mixed>> $parlamentares
     * @return list<array<string, mixed>>
     */
    public function montar(array $parlamentares, Periodo $periodo): array
    {
        return array_map(fn (array $p) => $this->doParlamentar($p, $periodo), $parlamentares);
    }

    /** @param list<array<string, mixed>> $itens */
    public static function temAtividade(array $itens): bool
    {
        foreach ($itens as $item) {
            if ($item['total'] > 0) {
                return true;
            }
        }
        return false;
    }

    public static function assunto(Periodo $periodo, bool $parlamentares = true, bool $proposicoes = false): string
    {
        $quem = match (true) {
            $parlamentares && $proposicoes => 'Seus parlamentares e proposições',
            $proposicoes => 'Proposições que você acompanha',
            default => 'Seus parlamentares',
        };
        return $quem . ': relatório ' . Periodo::FREQUENCIAS[$periodo->frequencia] . ' (' . $periodo->descricao() . ')';
    }

    /**
     * Texto do e-mail (texto puro, que todo programa de e-mail mostra bem).
     * @param list<array<string, mixed>> $itens parlamentares (pode ser vazio quando só há proposições)
     * @param list<string> $blocoProposicoes linhas de RelatorioProposicoes::linhas(), postas depois dos parlamentares
     */
    public function texto(array $itens, Periodo $periodo, string $linkDescadastro, array $blocoProposicoes = []): string
    {
        $data = static fn ($d) => (new \DateTimeImmutable((string) $d))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d/m');
        $linha = str_repeat('=', 60);
        $t = [];
        $t[] = 'Box Cidadania - relatório ' . Periodo::FREQUENCIAS[$periodo->frequencia] . ' - ' . $periodo->descricao();
        if ($itens !== []) {
            $t[] = '';
            $t[] = 'Como votaram os parlamentares que você acompanha, nas votações nominais do plenário'
                . ($periodo->frequencia === 'diaria' ? ' do dia.' : ' do período.');
        }
        if ($blocoProposicoes !== []) {
            $t[] = '';
            $t[] = 'O que aconteceu com as proposições que você acompanha: pauta, votações, tramitação e a consulta do app.';
        }
        foreach ($itens as $item) {
            $p = $item['parlamentar'];
            $cargo = $p['casa'] === 'senado' ? 'Senador(a)' : 'Deputado(a) federal';
            $t[] = '';
            $t[] = $linha;
            $t[] = mb_strtoupper((string) $p['nome']) . ' (' . trim(($p['partido'] ?? '') . '-' . ($p['uf'] ?? ''), '-') . ') - ' . $cargo;
            $t[] = $linha;
            if ($item['total'] === 0) {
                $t[] = 'Nenhuma votação nominal no plenário ' . ($p['casa'] === 'senado' ? 'do Senado' : 'da Câmara') . ' neste período.';
            } else {
                $pres = "Presença: {$item['presentes']} de {$item['total']} votações nominais ("
                    . VotacaoService::percentual($item['presentes'], $item['total']) . ')';
                if ($item['ausencias'] > 0) {
                    $pres .= '; ' . $item['ausencias'] . ($item['ausencias'] === 1 ? ' ausência' : ' ausências')
                        . ($item['justificadas'] > 0 ? " ({$item['justificadas']} justificada" . ($item['justificadas'] === 1 ? ')' : 's)') : '');
                }
                $t[] = $pres . '.';
                $comparadas = $item['com_partido'] + $item['contra_partido'];
                if ($comparadas > 0) {
                    $t[] = "Votou como a maioria do partido em {$item['com_partido']} de {$comparadas} votações"
                        . ($item['contra_partido'] > 0 ? " (diferente em {$item['contra_partido']})." : '.');
                }
                $t[] = 'Proposições votadas: ' . $item['proposicoes'] . '.';
                $t[] = '';
                $ultimaProposicao = null;
                foreach (array_slice($item['votacoes'], 0, self::MAX_VOTACOES) as $v) {
                    if ($v['id'] !== $ultimaProposicao) {
                        if ($ultimaProposicao !== null) {
                            $t[] = '';
                        }
                        $t[] = PautaSemana::identificacao($v) . ' - ' . self::resumir((string) $v['ementa'], 180);
                        $t[] = '  ' . $this->urlBase . '/proposicao?id=' . (int) $v['id'];
                        $ultimaProposicao = $v['id'];
                    }
                    $registro = $v['voto'] === null ? 'Ausente' : (VotacaoService::VOTOS_PARLAMENTAR[$v['voto']] ?? ucfirst((string) $v['voto']));
                    $detalhe = '  ' . $data($v['data']) . ' - ' . ($v['descricao'] ? self::resumir((string) $v['descricao'], 90) . ': ' : '') . $registro;
                    if (in_array($v['resultado'], ['aprovada', 'rejeitada'], true)) {
                        $detalhe .= ' (votação ' . $v['resultado'] . ')';
                    }
                    if ($v['com_partido'] === false) {
                        $detalhe .= ' [maioria do ' . $v['partido_na_data'] . ': ' . VotacaoService::VOTOS_PARLAMENTAR[$v['maioria_partido']] . ']';
                    }
                    $t[] = $detalhe;
                }
                if ($item['total'] > self::MAX_VOTACOES) {
                    $t[] = '';
                    $t[] = '... e mais ' . ($item['total'] - self::MAX_VOTACOES) . ' votações na página do parlamentar.';
                }
            }
            $presencaGeral = Parlamentares::presenca($p);
            if ($presencaGeral['percentual'] !== null) {
                $t[] = '';
                $t[] = 'Na legislatura: ' . $presencaGeral['percentual'] . ' de presença (' . $presencaGeral['texto'] . ').';
            }
            $t[] = 'Página do parlamentar: ' . $this->urlBase . '/parlamentar?casa=' . $p['casa'] . '&id=' . (int) $p['id'];
        }
        foreach ($blocoProposicoes as $l) {
            $t[] = $l;
        }
        $t[] = '';
        $t[] = $linha;
        if ($itens !== []) {
            $t[] = 'Fonte: dados abertos da Câmara dos Deputados e do Senado Federal. Contam só as votações nominais do'
                . ' plenário sobre PL, PEC, PLP, MPV, PDL e PLV; votações simbólicas e secretas não têm registro individual.'
                . ' "Ausente" é quem estava em exercício e não tem registro na votação.';
        } else {
            $t[] = 'Fonte: dados abertos da Câmara dos Deputados e do Senado Federal. A consulta do app é informal, sem valor oficial.';
        }
        $t[] = '';
        $t[] = 'Você recebe este e-mail porque escolheu acompanhar '
            . ($itens !== [] && $blocoProposicoes !== [] ? 'estes parlamentares e proposições' : ($itens !== [] ? 'estes parlamentares' : 'estas proposições'))
            . ' no Box Cidadania.';
        $t[] = 'Mudar a frequência, os parlamentares ou as proposições: ' . $this->urlBase . '/acompanhar';
        $t[] = 'Pausar ou descadastrar: ' . $linkDescadastro;
        return implode("\n", $t) . "\n";
    }

    private static function resumir(string $texto, int $max): string
    {
        $texto = trim((string) preg_replace('/\s+/', ' ', $texto));
        return mb_strlen($texto) > $max ? rtrim(mb_substr($texto, 0, $max - 1)) . '…' : $texto;
    }
}
