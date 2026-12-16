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
            // Rankings só com a votação do texto, salvo se pedir todas (requerimentos, destaques, emendas).
            'todas' => $texto('todas') === '1' ? '1' : '',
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

    private static function soTexto(array $f): string
    {
        return ($f['todas'] ?? '') === '1' ? '' : ' AND ev.texto_principal';
    }

    /** Votações com a menor diferença entre Sim e Não, em proporção dos votos Sim + Não. */
    public function maisDisputadas(array $f, int $limite = 10): array
    {
        [$w, $p] = $this->onde($f);
        return $this->todos("SELECT ev.* FROM estat_votacoes ev
            WHERE {$w}" . self::soTexto($f) . " AND ev.margem_pct IS NOT NULL AND ev.sim + ev.nao >= " . self::MINIMO_DISPUTA . "
            ORDER BY ev.margem_pct, ev.total_votos DESC, ev.data DESC LIMIT " . max(1, $limite), $p);
    }

    /** Votações com mais votos registrados, por casa (a Câmara tem 513 cadeiras e o Senado 81). */
    public function maiorParticipacao(array $f, string $casa, int $limite = 10): array
    {
        [$w, $p] = $this->onde(['casa' => $casa] + $f);
        return $this->todos("SELECT ev.* FROM estat_votacoes ev
            WHERE {$w}" . self::soTexto($f) . " AND ev.total_votos IS NOT NULL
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

    /**
     * WHERE sobre estat_proposicoes ep: casa e tipo. Partido, parlamentar e voto não se aplicam a proposições.
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function ondeProposicao(array $f): array
    {
        $w = ['TRUE'];
        $p = [];
        foreach (['casa', 'tipo'] as $k) {
            if ($f[$k] !== '') {
                $w[] = "ep.{$k} = :{$k}";
                $p[$k] = $f[$k];
            }
        }
        return [implode(' AND ', $w), $p];
    }

    /** Proposições em tramitação na própria Casa há mais tempo sem andamento. */
    public function maisParadas(array $f, int $limite = 10): array
    {
        [$w, $p] = $this->ondeProposicao($f);
        return $this->todos("SELECT ep.* FROM estat_proposicoes ep WHERE {$w} AND ep.dias_parada IS NOT NULL
            ORDER BY ep.dias_parada DESC, ep.data_apresentacao LIMIT " . max(1, $limite), $p);
    }

    /** Aprovadas no plenário mais rápido depois da apresentação. O período vale para a data da aprovação. */
    public function maisRapidas(array $f, int $limite = 10): array
    {
        [$w, $p] = $this->ondeProposicao($f);
        foreach (['de' => '>=', 'ate' => '<='] as $k => $op) {
            if ($f[$k] !== '') {
                $w .= " AND ep.primeira_aprovacao {$op} :{$k}";
                $p[$k] = $f[$k];
            }
        }
        // O mesmo projeto nas duas Casas aparece uma vez, pela primeira aprovação.
        return $this->todos("SELECT * FROM (
                SELECT DISTINCT ON (ep.tipo, ep.numero, ep.ano) ep.* FROM estat_proposicoes ep
                WHERE {$w} AND ep.dias_ate_aprovacao IS NOT NULL
                ORDER BY ep.tipo, ep.numero, ep.ano, ep.dias_ate_aprovacao
            ) r ORDER BY r.dias_ate_aprovacao, r.primeira_aprovacao DESC LIMIT " . max(1, $limite), $p);
    }

    /** Proposições com mais emendas apresentadas na Casa, e o total. */
    public function emendas(array $f, int $limite = 10): array
    {
        [$w, $p] = $this->ondeProposicao($f);
        $total = $this->todos("SELECT count(*) AS proposicoes, COALESCE(sum(ep.qtd_emendas), 0) AS emendas,
                count(*) FILTER (WHERE ep.qtd_emendas > 0) AS com_emendas
            FROM estat_proposicoes ep WHERE {$w} AND ep.qtd_emendas IS NOT NULL", $p)[0];
        $lista = $this->todos("SELECT ep.* FROM estat_proposicoes ep WHERE {$w} AND ep.qtd_emendas > 0
            ORDER BY ep.qtd_emendas DESC, ep.data_apresentacao DESC LIMIT " . max(1, $limite), $p);
        return ['total' => array_map('intval', $total), 'lista' => $lista];
    }

    /**
     * Destino das proposições acompanhadas (sancionada, vetada, arquivada...). Um projeto que passou pelas duas Casas
     * conta uma vez só (tipo, número e ano).
     */
    public function desfechos(array $f): array
    {
        $w = 'ep.desfecho IS NOT NULL';
        $p = [];
        if ($f['tipo'] !== '') {
            $w .= ' AND ep.tipo = :tipo';
            $p['tipo'] = $f['tipo'];
        }
        $linhas = $this->todos("SELECT desfecho, count(*) AS n FROM (
                SELECT DISTINCT ON (ep.tipo, ep.numero, ep.ano) ep.desfecho FROM estat_proposicoes ep WHERE {$w}
                ORDER BY ep.tipo, ep.numero, ep.ano, (ep.desfecho IN ('" . implode("', '", \BoxCidadania\Tramitacao\Desfecho::FINAIS) . "')) DESC
            ) d GROUP BY desfecho ORDER BY count(*) DESC", $p);
        return array_column($linhas, 'n', 'desfecho');
    }

    /**
     * Vetos analisados pelo Congresso (todos, não só os de proposições acompanhadas). O período vale para a data do veto.
     * @return array{contagem: array<string, int>, total: int, parciais: int, derrubados: list<array<string, mixed>>}
     */
    public function vetos(array $f, int $limite = 10): array
    {
        $w = ['TRUE'];
        $p = [];
        foreach (['de' => '>=', 'ate' => '<='] as $k => $op) {
            if ($f[$k] !== '') {
                $w[] = "v.data_apresentacao {$op} :{$k}";
                $p[$k] = $f[$k];
            }
        }
        if ($f['tipo'] !== '') {
            $w[] = 'v.alvo_tipo = :tipo';
            $p['tipo'] = $f['tipo'];
        }
        $w = implode(' AND ', $w);
        $contagem = $this->todos("SELECT COALESCE(v.deliberacao, 'pendente') AS d, count(*) AS n FROM vetos v WHERE {$w} GROUP BY 1", $p);
        $tot = $this->todos("SELECT count(*) AS total, count(*) FILTER (WHERE NOT v.total) AS parciais FROM vetos v WHERE {$w}", $p)[0];
        $derrubados = $this->todos("SELECT v.*, pr.id AS ficha_id FROM vetos v LEFT JOIN proposicoes pr ON pr.id = v.proposicao_id
            WHERE {$w} AND v.deliberacao IN ('derrubado', 'derrubado_parcial')
            ORDER BY v.data_deliberacao DESC NULLS LAST, v.id DESC LIMIT " . max(1, $limite), $p);
        return [
            'contagem' => array_map('intval', array_column($contagem, 'n', 'd')),
            'total' => (int) $tot['total'],
            'parciais' => (int) $tot['parciais'],
            'derrubados' => $derrubados,
        ];
    }

    /** Quantas proposições acompanhadas já tiveram a tramitação consultada (a primeira leva leva alguns dias). */
    public function coberturaTramitacao(): array
    {
        $l = $this->pdo->query("SELECT count(*) AS total, count(*) FILTER (WHERE p.tramitacao_atualizada_em IS NOT NULL) AS consultadas
            FROM proposicoes p WHERE " . Materias::sql('upper(p.tipo)'))->fetch(PDO::FETCH_ASSOC);
        return ['total' => (int) $l['total'], 'consultadas' => (int) $l['consultadas']];
    }
}
