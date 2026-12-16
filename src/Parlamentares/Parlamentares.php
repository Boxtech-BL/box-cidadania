<?php

declare(strict_types=1);

namespace BoxCidadania\Parlamentares;

use BoxCidadania\Coleta\Presenca;
use BoxCidadania\Votacao\VotacaoService;
use PDO;

/** Consulta do cadastro dos parlamentares, da presença e dos votos registrados (dados públicos das casas). */
final class Parlamentares
{
    public const CASAS = ['camara' => 'Câmara dos Deputados', 'senado' => 'Senado Federal'];

    private const CAMPOS = 'p.id, p.casa, p.nome, p.partido, p.uf, p.em_exercicio, p.nome_civil, p.foto_url, p.email, p.telefone,
        p.gabinete, p.situacao, p.condicao, p.pagina_url, p.cadastro_atualizado_em, p.presenca_desde, p.presenca_votacoes,
        p.presenca_presente, p.presenca_justificadas, p.presenca_calculada_em';

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Senadores e deputados em exercício de um estado, em ordem alfabética (sem destaque para ninguém).
     * @return array{senado: list<array<string, mixed>>, camara: list<array<string, mixed>>}
     */
    public function doEstado(string $uf): array
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::CAMPOS . ' FROM parlamentares p WHERE p.uf = ? AND p.em_exercicio');
        $stmt->execute([strtoupper($uf)]);
        $grupos = ['senado' => [], 'camara' => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $grupos[$p['casa']][] = $p;
        }
        foreach ($grupos as &$lista) {
            usort($lista, static fn ($a, $b) => strcmp(VotacaoService::chaveOrdem($a['nome']), VotacaoService::chaveOrdem($b['nome'])));
        }
        return $grupos;
    }

    public const POR_PAGINA = 50;
    /** No ranking só entra quem tem pelo menos isto de votações no período (poucas votações distorcem o percentual). */
    public const MINIMO_RANKING = 10;
    public const ORDENS = ['nome' => 'Ordem alfabética', 'presentes' => 'Mais presentes', 'ausentes' => 'Mais ausentes'];

    /**
     * Filtros da lista, já validados: casa, uf, partido, ordem, ver (parlamentares ou partidos),
     * votacao (id de uma votação nominal; a casa passa a ser a dela) e voto (categoria, só com votação).
     * @param array<string, string> $q
     * @return array{casa: string, uf: string, partido: string, ordem: string, ver: string, votacao: int, voto: string}
     */
    public function filtros(array $q): array
    {
        $uf = strtoupper(trim($q['uf'] ?? ''));
        $partido = trim($q['partido'] ?? '');
        $f = [
            'casa' => isset(self::CASAS[$q['casa'] ?? '']) ? $q['casa'] : '',
            'uf' => preg_match('/^[A-Z]{2}$/', $uf) ? $uf : '',
            'partido' => '',
            'ordem' => isset(self::ORDENS[$q['ordem'] ?? '']) ? $q['ordem'] : 'nome',
            'ver' => ($q['ver'] ?? '') === 'partidos' ? 'partidos' : 'parlamentares',
            'votacao' => 0,
            'voto' => '',
        ];
        $votacao = ctype_digit((string) ($q['votacao'] ?? '')) ? $this->votacao((int) $q['votacao']) : null;
        if ($votacao !== null) {
            $f['votacao'] = (int) $votacao['votacao_id'];
            $f['casa'] = (string) $votacao['casa'];
            $f['voto'] = isset(self::CATEGORIAS[$q['voto'] ?? '']) ? $q['voto'] : '';
        }
        $partidos = $f['votacao'] ? $this->partidosNaVotacao($f['votacao']) : $this->partidosEmExercicio();
        $f['partido'] = in_array($partido, $partidos, true) ? $partido : '';
        return $f;
    }

    /** @return list<string> */
    public function partidosEmExercicio(): array
    {
        return $this->pdo->query('SELECT DISTINCT partido FROM parlamentares WHERE em_exercicio AND partido IS NOT NULL ORDER BY partido')
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Categorias do voto numa votação, na ordem em que aparecem. */
    public const CATEGORIAS = [
        'sim' => 'Sim', 'nao' => 'Não', 'abstencao' => 'Abstenção', 'obstrucao' => 'Obstrução',
        'outros' => 'Presente sem voto', 'justificada' => 'Ausência justificada', 'ausente' => 'Ausente',
    ];

    /** Categoria de um registro de voto (nulo = sem registro na votação = ausente). */
    public static function categoria(?string $voto): string
    {
        if ($voto !== null && in_array($voto, ['sim', 'nao', 'abstencao', 'obstrucao'], true)) {
            return $voto;
        }
        return match (Presenca::classificar($voto)) {
            'presente' => 'outros',
            'justificada' => 'justificada',
            default => 'ausente',
        };
    }

    /**
     * Uma votação nominal com a proposição (para o filtro por votação).
     * @return array<string, mixed>|null
     */
    public function votacao(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT v.id AS votacao_id, v.casa, v.data, v.descricao, v.resultado, v.votos_sim, v.votos_nao, v.abstencoes,
                v.nominal, p.id AS proposicao_id, p.tipo, p.numero, p.ano, p.ementa
            FROM votacoes_oficiais v JOIN proposicoes p ON p.id = v.proposicao_id
            WHERE v.id = ? AND v.nominal AND EXISTS (SELECT 1 FROM votos_parlamentares vp WHERE vp.votacao_id = v.id)');
        $stmt->execute([$id]);
        $v = $stmt->fetch(PDO::FETCH_ASSOC);
        return $v ?: null;
    }

    /**
     * Votações nominais mais recentes com votos individuais, para escolher no filtro (as duas casas ou uma).
     * @return list<array<string, mixed>>
     */
    public function votacoesParaFiltro(string $casa = '', int $limite = 200): array
    {
        $stmt = $this->pdo->prepare('SELECT v.id AS votacao_id, v.casa, v.data, v.descricao, v.resultado, p.tipo, p.numero, p.ano
            FROM votacoes_oficiais v JOIN proposicoes p ON p.id = v.proposicao_id
            WHERE v.nominal AND (? = \'\' OR v.casa = ?) AND EXISTS (SELECT 1 FROM votos_parlamentares vp WHERE vp.votacao_id = v.id)
            ORDER BY v.data DESC, v.id DESC LIMIT ' . max(1, $limite));
        $stmt->execute([$casa, $casa]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<string> partidos (da data do voto) de quem estava na votação */
    public function partidosNaVotacao(int $votacaoId): array
    {
        $partidos = array_unique(array_filter(array_column($this->pessoasNaVotacao($votacaoId), 'partido')));
        sort($partidos);
        return array_values($partidos);
    }

    /**
     * Quem estava em exercício no dia da votação (mesma regra da presença e de VotacoesDoDia) e o registro de cada um.
     * O partido é o da data do voto; sem registro, o atual.
     * @return list<array<string, mixed>>
     */
    private function pessoasNaVotacao(int $votacaoId): array
    {
        $stmt = $this->pdo->prepare("WITH vot AS (
                SELECT id, casa, (data AT TIME ZONE 'America/Sao_Paulo')::date AS dia FROM votacoes_oficiais WHERE id = ?
            )
            SELECT p.id, p.casa, p.nome, p.uf, p.foto_url, COALESCE(vp.partido, p.partido) AS partido, vp.voto
            FROM vot JOIN parlamentares p ON p.casa = vot.casa
            LEFT JOIN votos_parlamentares vp ON vp.votacao_id = vot.id AND vp.casa = p.casa AND vp.parlamentar_id = p.id
            WHERE vp.voto IS NOT NULL
                OR EXISTS (SELECT 1 FROM parlamentares_exercicios e WHERE e.casa = p.casa AND e.parlamentar_id = p.id
                    AND e.inicio <= vot.dia AND (e.fim IS NULL OR e.fim >= vot.dia))
                OR (p.em_exercicio AND NOT EXISTS (SELECT 1 FROM parlamentares_exercicios e WHERE e.casa = p.casa AND e.parlamentar_id = p.id))");
        $stmt->execute([$votacaoId]);
        $linhas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($linhas as &$l) {
            $l['categoria'] = self::categoria($l['voto']);
        }
        return $linhas;
    }

    /**
     * Voto de cada parlamentar numa votação, com os filtros uf, partido e voto.
     * Ordem: alfabética; "mais presentes" põe quem votou primeiro; "mais ausentes", quem faltou primeiro.
     * @return list<array<string, mixed>>
     */
    public function votosNaVotacao(array $f): array
    {
        $linhas = array_values(array_filter($this->pessoasNaVotacao($f['votacao']), static fn ($l) =>
            ($f['uf'] === '' || $l['uf'] === $f['uf'])
            && ($f['partido'] === '' || $l['partido'] === $f['partido'])
            && ($f['voto'] === '' || $l['categoria'] === $f['voto'])));
        $posicao = array_flip(array_keys(self::CATEGORIAS));
        $chave = static function (array $l) use ($f, $posicao): array {
            $grupo = match ($f['ordem']) {
                'presentes' => $posicao[$l['categoria']],
                'ausentes' => in_array($l['categoria'], ['ausente', 'justificada'], true) ? -1 : $posicao[$l['categoria']],
                default => 0,
            };
            return [$grupo, VotacaoService::chaveOrdem((string) $l['nome'])];
        };
        usort($linhas, static fn ($a, $b) => $chave($a) <=> $chave($b));
        return $linhas;
    }

    /**
     * Placar de cada partido numa votação (filtros uf e partido): quantos votaram em cada opção, presença e o voto da maioria.
     * @return list<array<string, mixed>>
     */
    public function partidosNaVotacaoPlacar(array $f): array
    {
        $partidos = [];
        foreach ($this->pessoasNaVotacao($f['votacao']) as $l) {
            if ($f['uf'] !== '' && $l['uf'] !== $f['uf']) {
                continue;
            }
            $sigla = $l['partido'] ?? 'Sem partido';
            $partidos[$sigla] ??= ['partido' => $sigla, 'parlamentares' => 0] + array_fill_keys(array_keys(self::CATEGORIAS), 0);
            $partidos[$sigla]['parlamentares']++;
            $partidos[$sigla][$l['categoria']]++;
        }
        if ($f['partido'] !== '') {
            $partidos = array_intersect_key($partidos, [$f['partido'] => 1]);
        }
        foreach ($partidos as &$x) {
            $x['presentes'] = $x['sim'] + $x['nao'] + $x['abstencao'] + $x['obstrucao'] + $x['outros'];
            $x['presenca'] = $x['parlamentares'] > 0 ? (float) ($x['presentes'] / $x['parlamentares']) : 0.0;
            $votos = ['sim' => $x['sim'], 'nao' => $x['nao'], 'abstencao' => $x['abstencao'], 'obstrucao' => $x['obstrucao']];
            arsort($votos);
            $topo = array_slice($votos, 0, 2, true);
            $valores = array_values($topo);
            $x['maioria'] = $valores[0] > 0 && $valores[0] !== $valores[1] ? array_key_first($topo) : null;
        }
        unset($x);
        $partidos = array_values($partidos);
        usort($partidos, static fn ($a, $b) => match ($f['ordem']) {
            'presentes' => [$b['presenca'], $b['parlamentares'], $a['partido']] <=> [$a['presenca'], $a['parlamentares'], $b['partido']],
            'ausentes' => [$a['presenca'], $b['parlamentares'], $a['partido']] <=> [$b['presenca'], $a['parlamentares'], $b['partido']],
            default => $a['partido'] <=> $b['partido'],
        });
        return $partidos;
    }

    /** @return array{0: string, 1: array<string, mixed>} WHERE e parâmetros dos filtros casa, uf e partido */
    private static function onde(array $f, bool $comPartido = true): array
    {
        $w = ['p.em_exercicio'];
        $params = [];
        foreach (['casa', 'uf'] + ($comPartido ? [2 => 'partido'] : []) as $campo) {
            if ($f[$campo] !== '') {
                $w[] = "p.{$campo} = :{$campo}";
                $params[$campo] = $f[$campo];
            }
        }
        return [implode(' AND ', $w), $params];
    }

    /** Ordenação do ranking: percentual de presença, depois quem tem mais votações, depois o nome. */
    private static function ordem(string $ordem, string $pct, string $base, string $nome): string
    {
        return match ($ordem) {
            'presentes' => "{$pct} DESC NULLS LAST, {$base} DESC, {$nome}",
            'ausentes' => "{$pct} ASC NULLS LAST, {$base} DESC, {$nome}",
            default => $nome,
        };
    }

    /**
     * Parlamentares em exercício com os filtros, paginados. Nos rankings, só quem tem MINIMO_RANKING votações.
     * @return array{itens: list<array<string, mixed>>, total: int, pagina: int, paginas: int, inicio: int}
     */
    public function lista(array $f, int $pagina = 1): array
    {
        [$w, $params] = self::onde($f);
        if ($f['ordem'] !== 'nome') {
            $w .= ' AND p.presenca_votacoes >= ' . self::MINIMO_RANKING;
        }
        $stmt = $this->pdo->prepare("SELECT count(*) FROM parlamentares p WHERE {$w}");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA));
        $pagina = min(max(1, $pagina), $paginas);
        $inicio = ($pagina - 1) * self::POR_PAGINA;
        $nome = "lower(translate(p.nome, 'áàâãäéèêëíìîïóòôõöúùûüçÁÀÂÃÄÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇ', 'aaaaaeeeeiiiiooooouuuucAAAAAEEEEIIIIOOOOOUUUUC')), p.casa, p.id";
        $ordem = self::ordem($f['ordem'], 'p.presenca_presente::numeric / NULLIF(p.presenca_votacoes, 0)', 'p.presenca_votacoes', $nome);
        $stmt = $this->pdo->prepare('SELECT ' . self::CAMPOS . " FROM parlamentares p WHERE {$w}
            ORDER BY {$ordem} LIMIT " . self::POR_PAGINA . " OFFSET {$inicio}");
        $stmt->execute($params);
        return ['itens' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'pagina' => $pagina, 'paginas' => $paginas, 'inicio' => $inicio];
    }

    /**
     * Presença somada por partido (parlamentares em exercício com os filtros casa e uf):
     * presença do partido = registros de presença ÷ votações esperadas de todos os seus parlamentares.
     * @return list<array{partido: string, parlamentares: int, deputados: int, senadores: int, votacoes: int, presente: int, justificadas: int, sem_presenca: int}>
     */
    public function porPartido(array $f): array
    {
        [$w, $params] = self::onde($f, false);
        $ordem = self::ordem($f['ordem'], 'sum(p.presenca_presente)::numeric / NULLIF(sum(p.presenca_votacoes), 0)',
            'sum(p.presenca_votacoes)', "COALESCE(p.partido, 'Sem partido')");
        $stmt = $this->pdo->prepare("SELECT COALESCE(p.partido, 'Sem partido') AS partido, count(*) AS parlamentares,
                count(*) FILTER (WHERE p.casa = 'camara') AS deputados, count(*) FILTER (WHERE p.casa = 'senado') AS senadores,
                COALESCE(sum(p.presenca_votacoes), 0) AS votacoes, COALESCE(sum(p.presenca_presente), 0) AS presente,
                COALESCE(sum(p.presenca_justificadas), 0) AS justificadas, count(*) FILTER (WHERE p.presenca_votacoes IS NULL) AS sem_presenca
            FROM parlamentares p WHERE {$w}
            GROUP BY COALESCE(p.partido, 'Sem partido') ORDER BY {$ordem}");
        $stmt->execute($params);
        $linhas = array_map(static fn ($l) => ['partido' => $l['partido']] + array_map('intval', array_diff_key($l, ['partido' => 1])),
            $stmt->fetchAll(PDO::FETCH_ASSOC));
        if ($f['partido'] !== '') {
            $linhas = array_values(array_filter($linhas, static fn ($l) => $l['partido'] === $f['partido']));
        }
        return $linhas;
    }

    /** @return array<string, mixed>|null */
    public function buscar(string $casa, int $id): ?array
    {
        if (!isset(self::CASAS[$casa])) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT ' . self::CAMPOS . ' FROM parlamentares p WHERE p.casa = ? AND p.id = ?');
        $stmt->execute([$casa, $id]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);
        return $p ?: null;
    }

    /**
     * Texto curto da presença para listas e para a página do parlamentar.
     * @param array<string, mixed> $p
     * @return array{percentual: ?string, texto: string}
     */
    public static function presenca(array $p): array
    {
        if ($p['presenca_votacoes'] === null) {
            return ['percentual' => null, 'texto' => 'ainda não calculada'];
        }
        $total = (int) $p['presenca_votacoes'];
        if ($total === 0) {
            return ['percentual' => null, 'texto' => 'nenhuma votação nominal registrada no período'];
        }
        $presente = (int) $p['presenca_presente'];
        $justificadas = (int) $p['presenca_justificadas'];
        $ausencias = $total - $presente;
        $texto = "presente em {$presente} de {$total} votações nominais";
        if ($ausencias > 0) {
            $texto .= '; ' . $ausencias . ($ausencias === 1 ? ' ausência' : ' ausências')
                . ($justificadas > 0 ? ", {$justificadas} " . ($justificadas === 1 ? 'justificada' : 'justificadas') : '');
        }
        return ['percentual' => VotacaoService::percentual($presente, $total), 'texto' => $texto];
    }
}
