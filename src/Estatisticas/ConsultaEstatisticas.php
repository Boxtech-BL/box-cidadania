<?php

declare(strict_types=1);

namespace BoxCidadania\Estatisticas;

use BoxCidadania\Votacao\Materias;
use PDO;

/**
 * Leituras da página de estatísticas, sempre sobre as tabelas estat_* (ver Recalculo).
 *
 * Filtros (todos opcionais): de, ate (AAAA-MM-DD), casa, tipo, resultado (aprovada/rejeitada),
 * partido, parlamentar ("casa:id") e voto (sim, nao, abstencao, outros). O voto vale para o parlamentar
 * escolhido; sem parlamentar, para a maioria do partido escolhido; sem nenhum dos dois, é ignorado.
 */
final class ConsultaEstatisticas
{
    public const VOTOS = ['sim' => 'Sim', 'nao' => 'Não', 'abstencao' => 'Abstenção', 'outros' => 'Obstrução e outros'];
    public const RESULTADOS = ['aprovada' => 'Aprovada', 'rejeitada' => 'Rejeitada'];
    public const POR_PAGINA = 30;
    /** Votações com menos votos Sim + Não que isso ficam fora do ranking das mais disputadas. */
    public const MINIMO_DISPUTA = 10;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Limpa e valida os filtros vindos da URL.
     * @param array<string, mixed> $q
     * @return array{de: string, ate: string, casa: string, tipo: string, resultado: string, partido: string, parlamentar: string, voto: string, nome: string}
     */
    public static function filtros(array $q): array
    {
        $texto = static fn (string $k): string => is_string($q[$k] ?? null) ? trim($q[$k]) : '';
        $data = static function (string $v): string {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            return $d !== false && $d->format('Y-m-d') === $v ? $v : '';
        };
        $f = [
            'de' => $data($texto('de')),
            'ate' => $data($texto('ate')),
            'casa' => in_array($texto('casa'), ['camara', 'senado'], true) ? $texto('casa') : '',
            'tipo' => Materias::principal($texto('tipo')) ? strtoupper($texto('tipo')) : '',
            'resultado' => isset(self::RESULTADOS[$texto('resultado')]) ? $texto('resultado') : '',
            'partido' => preg_match('/^[\p{L}\p{N} .\-\/]{1,30}$/u', $texto('partido')) ? mb_strtoupper($texto('partido')) : '',
            'parlamentar' => preg_match('/^(camara|senado):\d{1,12}$/', $texto('parlamentar')) ? $texto('parlamentar') : '',
            'voto' => isset(self::VOTOS[$texto('voto')]) ? $texto('voto') : '',
            'nome' => mb_substr($texto('nome'), 0, 60),
        ];
        if ($f['de'] !== '' && $f['ate'] !== '' && $f['de'] > $f['ate']) {
            [$f['de'], $f['ate']] = [$f['ate'], $f['de']];
        }
        return $f;
    }

    /**
     * WHERE sobre estat_votacoes ev, com parâmetros nomeados.
     * @param array<string, string> $f
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function onde(array $f): array
    {
        $w = ['TRUE'];
        $p = [];
        if ($f['de'] !== '') {
            $w[] = 'ev.dia >= :de';
            $p['de'] = $f['de'];
        }
        if ($f['ate'] !== '') {
            $w[] = 'ev.dia <= :ate';
            $p['ate'] = $f['ate'];
        }
        foreach (['casa', 'tipo', 'resultado'] as $k) {
            if ($f[$k] !== '') {
                $w[] = "ev.{$k} = :{$k}";
                $p[$k] = $f[$k];
            }
        }
        $parl = $this->parlamentarDoFiltro($f);
        if ($parl !== null) {
            $votoSql = '';
            if ($f['voto'] === 'outros') {
                $votoSql = " AND vp.voto NOT IN ('sim', 'nao', 'abstencao')";
            } elseif ($f['voto'] !== '') {
                $votoSql = ' AND vp.voto = :voto';
                $p['voto'] = $f['voto'];
            }
            $w[] = "EXISTS (SELECT 1 FROM votos_parlamentares vp WHERE vp.votacao_id = ev.votacao_id
                AND vp.casa = :pcasa AND vp.parlamentar_id = :pid{$votoSql})";
            $p['pcasa'] = $parl['casa'];
            $p['pid'] = $parl['id'];
        }
        if ($f['partido'] !== '') {
            $votoSql = '';
            if ($parl === null && $f['voto'] !== '') {
                $votoSql = ' AND pv.maioria = :pvoto';
                $p['pvoto'] = $f['voto'];
            }
            $w[] = "EXISTS (SELECT 1 FROM estat_partido_votacao pv WHERE pv.votacao_id = ev.votacao_id AND pv.partido = :partido{$votoSql})";
            $p['partido'] = $f['partido'];
        }
        return [implode(' AND ', $w), $p];
    }

    /** @return array{casa: string, id: int}|null */
    private function parlamentarDoFiltro(array $f): ?array
    {
        if ($f['parlamentar'] === '') {
            return null;
        }
        [$casa, $id] = explode(':', $f['parlamentar']);
        return ['casa' => $casa, 'id' => (int) $id];
    }

    /** @return list<array<string, mixed>> */
    private function todos(string $sql, array $params): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Totais gerais e por tipo.
     * @return array{total: int, nominais: int, aprovadas: int, rejeitadas: int, proposicoes: int, por_tipo: list<array<string, mixed>>}
     */
    public function resumo(array $f): array
    {
        [$w, $p] = $this->onde($f);
        $linhas = $this->todos("SELECT ev.tipo, count(*) AS total, count(*) FILTER (WHERE ev.nominal) AS nominais,
                count(*) FILTER (WHERE ev.resultado = 'aprovada') AS aprovadas,
                count(*) FILTER (WHERE ev.resultado = 'rejeitada') AS rejeitadas,
                count(DISTINCT ev.proposicao_id) AS proposicoes
            FROM estat_votacoes ev WHERE {$w} GROUP BY ev.tipo", $p);
        $ordem = array_flip(Materias::TIPOS);
        usort($linhas, static fn ($a, $b) => ($ordem[$a['tipo']] ?? 99) <=> ($ordem[$b['tipo']] ?? 99));
        $soma = static fn (string $k): int => array_sum(array_map(static fn ($l) => (int) $l[$k], $linhas));
        return [
            'total' => $soma('total'),
            'nominais' => $soma('nominais'),
            'aprovadas' => $soma('aprovadas'),
            'rejeitadas' => $soma('rejeitadas'),
            'proposicoes' => $soma('proposicoes'),
            'por_tipo' => $linhas,
        ];
    }

    /** Votações com a menor diferença entre Sim e Não, em proporção dos votos Sim + Não. */
    public function maisDisputadas(array $f, int $limite = 10): array
    {
        [$w, $p] = $this->onde($f);
        return $this->todos("SELECT ev.* FROM estat_votacoes ev
            WHERE {$w} AND ev.margem_pct IS NOT NULL AND ev.sim + ev.nao >= " . self::MINIMO_DISPUTA . "
            ORDER BY ev.margem_pct, ev.total_votos DESC, ev.data DESC LIMIT " . max(1, $limite), $p);
    }

    /** Votações com mais votos registrados, por casa (a Câmara tem 513 cadeiras e o Senado 81). */
    public function maiorParticipacao(array $f, string $casa, int $limite = 10): array
    {
        [$w, $p] = $this->onde(['casa' => $casa] + $f);
        return $this->todos("SELECT ev.* FROM estat_votacoes ev
            WHERE {$w} AND ev.total_votos IS NOT NULL
            ORDER BY ev.total_votos DESC, ev.data DESC LIMIT " . max(1, $limite), $p);
    }

    /** Votos dos partidos nas votações nominais do filtro. */
    public function porPartido(array $f): array
    {
        [$w, $p] = $this->onde($f);
        $partidoSql = '';
        if ($f['partido'] !== '') {
            $partidoSql = ' AND pv.partido = :partido_lista';
            $p['partido_lista'] = $f['partido'];
        }
        return $this->todos("SELECT pv.partido, count(*) AS votacoes, sum(pv.sim) AS sim, sum(pv.nao) AS nao,
                sum(pv.abstencao) AS abstencao, sum(pv.outros) AS outros,
                count(*) FILTER (WHERE pv.maioria = 'sim' AND ev.resultado = 'aprovada'
                    OR pv.maioria = 'nao' AND ev.resultado = 'rejeitada') AS com_resultado,
                count(*) FILTER (WHERE pv.maioria IN ('sim', 'nao') AND ev.resultado IN ('aprovada', 'rejeitada')) AS comparaveis
            FROM estat_partido_votacao pv JOIN estat_votacoes ev ON ev.votacao_id = pv.votacao_id
            WHERE {$w}{$partidoSql}
            GROUP BY pv.partido ORDER BY sum(pv.sim + pv.nao + pv.abstencao + pv.outros) DESC, pv.partido", $p);
    }

    /**
     * O parlamentar escolhido, com a contagem dos seus votos nas votações do filtro.
     * @return array<string, mixed>|null
     */
    public function parlamentar(array $f): ?array
    {
        $parl = $this->parlamentarDoFiltro($f);
        if ($parl === null) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM parlamentares WHERE casa = ? AND id = ?');
        $stmt->execute([$parl['casa'], $parl['id']]);
        $dados = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($dados === false) {
            return null;
        }
        // Contagem sem o filtro de voto, para mostrar a distribuição inteira.
        [$w, $p] = $this->onde(['voto' => ''] + $f);
        $linha = $this->todos("SELECT count(*) FILTER (WHERE vp.voto = 'sim') AS sim, count(*) FILTER (WHERE vp.voto = 'nao') AS nao,
                count(*) FILTER (WHERE vp.voto = 'abstencao') AS abstencao,
                count(*) FILTER (WHERE vp.voto NOT IN ('sim', 'nao', 'abstencao')) AS outros, count(*) AS total
            FROM estat_votacoes ev JOIN votos_parlamentares vp ON vp.votacao_id = ev.votacao_id
                AND vp.casa = :pcasa AND vp.parlamentar_id = :pid
            WHERE {$w}", $p)[0];
        return $dados + ['votos' => array_map('intval', $linha)];
    }

    /** @return array{itens: list<array<string, mixed>>, total: int, pagina: int, paginas: int} */
    public function lista(array $f, int $pagina): array
    {
        [$w, $p] = $this->onde($f);
        $total = (int) $this->todos("SELECT count(*) AS n FROM estat_votacoes ev WHERE {$w}", $p)[0]['n'];
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA));
        $pagina = min(max(1, $pagina), $paginas);

        $extra = '';
        $parl = $this->parlamentarDoFiltro($f);
        if ($parl !== null) {
            $extra = ', (SELECT vp2.voto FROM votos_parlamentares vp2 WHERE vp2.votacao_id = ev.votacao_id
                AND vp2.casa = :pcasa AND vp2.parlamentar_id = :pid) AS voto_parlamentar';
        }
        if ($f['partido'] !== '') {
            $extra .= ', (SELECT row_to_json(pv2) FROM estat_partido_votacao pv2 WHERE pv2.votacao_id = ev.votacao_id
                AND pv2.partido = :partido) AS placar_partido';
        }
        $itens = $this->todos("SELECT ev.*{$extra} FROM estat_votacoes ev WHERE {$w}
            ORDER BY ev.data DESC, ev.votacao_id DESC
            LIMIT " . self::POR_PAGINA . ' OFFSET ' . (($pagina - 1) * self::POR_PAGINA), $p);
        foreach ($itens as &$i) {
            if (isset($i['placar_partido'])) {
                $i['placar_partido'] = json_decode((string) $i['placar_partido'], true);
            }
        }
        return ['itens' => $itens, 'total' => $total, 'pagina' => $pagina, 'paginas' => $paginas];
    }

    /** @return list<string> */
    public function partidos(): array
    {
        return $this->pdo->query('SELECT DISTINCT partido FROM estat_partido_votacao ORDER BY partido')->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Parlamentares com votos registrados cujo nome contém o texto (sem diferenciar acentos e maiúsculas).
     * @return list<array<string, mixed>>
     */
    public function buscarParlamentares(string $nome, int $limite = 20): array
    {
        $nome = trim($nome);
        if (mb_strlen($nome) < 3) {
            return [];
        }
        $de = 'áàâãäéèêëíìîïóòôõöúùûüçÁÀÂÃÄÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇ';
        $para = 'aaaaaeeeeiiiiooooouuuucAAAAAEEEEIIIIOOOOOUUUUC';
        $busca = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $nome) . '%';
        return $this->todos("SELECT p.casa, p.id, p.nome, p.partido, p.uf, p.em_exercicio FROM parlamentares p
            WHERE lower(translate(p.nome, :de, :para)) LIKE lower(translate(:busca, :de, :para))
              AND EXISTS (SELECT 1 FROM votos_parlamentares vp WHERE vp.casa = p.casa AND vp.parlamentar_id = p.id)
            ORDER BY p.em_exercicio DESC, p.nome LIMIT " . max(1, $limite), ['de' => $de, 'para' => $para, 'busca' => $busca]);
    }

    /** @return array{atualizado_em: string, duracao_ms: int, votacoes: int}|null */
    public function atualizacao(): ?array
    {
        $linha = $this->pdo->query('SELECT atualizado_em, duracao_ms, votacoes FROM estat_atualizacao WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        return $linha ?: null;
    }

    /** Primeiro e último dia com votação, para os campos de data. */
    public function periodo(): array
    {
        $linha = $this->pdo->query('SELECT min(dia) AS de, max(dia) AS ate FROM estat_votacoes')->fetch(PDO::FETCH_ASSOC);
        return ['de' => $linha['de'] ?? null, 'ate' => $linha['ate'] ?? null];
    }
}
