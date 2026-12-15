<?php

declare(strict_types=1);

namespace BoxCidadania\Parlamentares;

use BoxCidadania\Coleta\Presenca;
use BoxCidadania\Votacao\Materias;
use PDO;

/**
 * Tudo o que o app tem sobre um parlamentar, para a página dele: períodos em exercício, partidos ao longo
 * do tempo (pelo partido na data de cada voto), presença por ano, resumo dos votos, alinhamento com a
 * maioria do partido e com a orientação do partido e do Governo (Câmara), histórico completo dos votos,
 * proposições de autoria (pelo nome) e, para quem entrou na conta, a concordância com os próprios votos.
 */
final class PerfilParlamentar
{
    public const POR_PAGINA = 30;
    /** Votos que contam como voto dado (para alinhamento com partido e Governo). */
    private const VOTOS_DADOS = "('sim', 'nao', 'abstencao', 'obstrucao')";
    /** Orientação de bancada em forma de voto (Liberado e outras ficam nulas e não entram na conta). */
    private const ORIENTACAO_SQL = "CASE lower(%s) WHEN 'sim' THEN 'sim' WHEN 'não' THEN 'nao' WHEN 'nao' THEN 'nao'
        WHEN 'abstenção' THEN 'abstencao' WHEN 'abstencao' THEN 'abstencao' WHEN 'obstrução' THEN 'obstrucao' WHEN 'obstrucao' THEN 'obstrucao' END";

    public function __construct(private PDO $pdo)
    {
    }

    /** @return list<array{inicio: string, fim: ?string}> */
    public function exercicios(string $casa, int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT inicio::text AS inicio, fim::text AS fim FROM parlamentares_exercicios
            WHERE casa = ? AND parlamentar_id = ? ORDER BY inicio DESC');
        $stmt->execute([$casa, $id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Partidos pelos quais votou, do mais recente para o mais antigo, com o primeiro e o último voto por cada um.
     * @return list<array{partido: string, desde: string, ate: string, votos: int}>
     */
    public function partidos(string $casa, int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT vp.partido, min((v.data AT TIME ZONE 'America/Sao_Paulo')::date)::text AS desde,
                max((v.data AT TIME ZONE 'America/Sao_Paulo')::date)::text AS ate, count(*) AS votos
            FROM votos_parlamentares vp JOIN votacoes_oficiais v ON v.id = vp.votacao_id
            WHERE vp.casa = ? AND vp.parlamentar_id = ? AND vp.partido IS NOT NULL
            GROUP BY vp.partido ORDER BY max(v.data) DESC");
        $stmt->execute([$casa, $id]);
        return array_map(static fn ($l) => ['votos' => (int) $l['votos']] + $l, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Presença por ano pela mesma regra de Presenca, em todos os anos com votações registradas
     * (não só a legislatura atual).
     * @return list<array{ano: int, votacoes: int, presente: int, justificadas: int}>
     */
    public function presencaPorAno(string $casa, int $id): array
    {
        $presentes = implode(',', array_map(fn ($v) => $this->pdo->quote($v), Presenca::PRESENTE));
        $stmt = $this->pdo->prepare("WITH vot AS (
                SELECT id, (data AT TIME ZONE 'America/Sao_Paulo')::date AS dia FROM votacoes_oficiais WHERE casa = ? AND nominal
            ), esperadas AS (
                SELECT v.id AS vid, v.dia FROM parlamentares_exercicios e
                JOIN vot v ON v.dia >= e.inicio AND (e.fim IS NULL OR v.dia <= e.fim)
                WHERE e.casa = ? AND e.parlamentar_id = ?
                UNION
                SELECT v.id, v.dia FROM votos_parlamentares vp JOIN vot v ON v.id = vp.votacao_id
                WHERE vp.casa = ? AND vp.parlamentar_id = ?
            )
            SELECT extract(year FROM x.dia)::int AS ano, count(*) AS votacoes,
                count(*) FILTER (WHERE vp.voto IN ({$presentes}) OR vp.voto LIKE 'presidente%') AS presente,
                count(*) FILTER (WHERE vp.voto ~ ?) AS justificadas
            FROM esperadas x
            LEFT JOIN votos_parlamentares vp ON vp.votacao_id = x.vid AND vp.casa = ? AND vp.parlamentar_id = ?
            GROUP BY 1 ORDER BY 1 DESC");
        $stmt->execute([$casa, $casa, $id, $casa, $id, Presenca::JUSTIFICADA, $casa, $id]);
        return array_map(static fn ($l) => array_map('intval', $l), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Contagem dos registros por tipo de voto e alinhamento com o partido e com o Governo.
     * @return array<string, mixed>
     */
    public function resumoVotos(string $casa, int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT vp.voto, count(*) AS n FROM votos_parlamentares vp
            WHERE vp.casa = ? AND vp.parlamentar_id = ? GROUP BY vp.voto ORDER BY count(*) DESC, vp.voto');
        $stmt->execute([$casa, $id]);
        $porVoto = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));

        // Maioria do próprio partido na votação (estat_partido_votacao, partido da época).
        $stmt = $this->pdo->prepare('SELECT count(*) AS total, count(*) FILTER (WHERE pv.maioria = vp.voto) AS iguais
            FROM votos_parlamentares vp
            JOIN parlamentares p ON p.casa = vp.casa AND p.id = vp.parlamentar_id
            JOIN estat_partido_votacao pv ON pv.votacao_id = vp.votacao_id AND pv.partido = COALESCE(vp.partido, p.partido)
            WHERE vp.casa = ? AND vp.parlamentar_id = ? AND pv.maioria IS NOT NULL AND vp.voto IN ' . self::VOTOS_DADOS);
        $stmt->execute([$casa, $id]);
        $maioria = array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC));

        $orientacao = sprintf(self::ORIENTACAO_SQL, 'ob.orientacao');
        // Orientação do Governo (só a Câmara publica orientações).
        $stmt = $this->pdo->prepare("SELECT count(*) AS total, count(*) FILTER (WHERE {$orientacao} = vp.voto) AS iguais
            FROM votos_parlamentares vp JOIN orientacoes_bancadas ob ON ob.votacao_id = vp.votacao_id AND lower(ob.bancada) LIKE 'gov%'
            WHERE vp.casa = ? AND vp.parlamentar_id = ? AND {$orientacao} IS NOT NULL AND vp.voto IN " . self::VOTOS_DADOS);
        $stmt->execute([$casa, $id]);
        $governo = array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC));

        // Orientação do próprio partido: a bancada com a sigla (sozinha ou dentro de bloco/federação).
        $stmt = $this->pdo->prepare("SELECT count(*) AS total, count(*) FILTER (WHERE o.orientacao = o.voto) AS iguais FROM (
                SELECT DISTINCT ON (vp.votacao_id) vp.voto, {$orientacao} AS orientacao
                FROM votos_parlamentares vp
                JOIN parlamentares p ON p.casa = vp.casa AND p.id = vp.parlamentar_id
                JOIN orientacoes_bancadas ob ON ob.votacao_id = vp.votacao_id
                    AND lower(COALESCE(vp.partido, p.partido)) = ANY (regexp_split_to_array(lower(ob.bancada), '[^[:alnum:]]+'))
                WHERE vp.casa = ? AND vp.parlamentar_id = ? AND vp.voto IN " . self::VOTOS_DADOS . "
                ORDER BY vp.votacao_id, (lower(ob.bancada) = lower(COALESCE(vp.partido, p.partido))) DESC
            ) o WHERE o.orientacao IS NOT NULL");
        $stmt->execute([$casa, $id]);
        $orientacaoPartido = array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC));

        return [
            'por_voto' => $porVoto,
            'total' => array_sum($porVoto),
            'maioria_partido' => $maioria,
            'orientacao_partido' => $orientacaoPartido,
            'orientacao_governo' => $governo,
        ];
    }

    /** @return list<int> anos com registro de voto, do mais recente para o mais antigo */
    public function anos(string $casa, int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT DISTINCT extract(year FROM v.data AT TIME ZONE 'America/Sao_Paulo')::int
            FROM votos_parlamentares vp JOIN votacoes_oficiais v ON v.id = vp.votacao_id
            WHERE vp.casa = ? AND vp.parlamentar_id = ? ORDER BY 1 DESC");
        $stmt->execute([$casa, $id]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Histórico completo dos registros do parlamentar, paginado, com o partido na data, a maioria do partido
     * e a orientação do Governo.
     * @param array{ano?: int, voto?: string} $filtros
     * @return array{itens: list<array<string, mixed>>, total: int, pagina: int, paginas: int}
     */
    public function historico(string $casa, int $id, array $filtros = [], int $pagina = 1): array
    {
        $onde = ['vp.casa = :casa', 'vp.parlamentar_id = :id'];
        $params = ['casa' => $casa, 'id' => $id];
        if (!empty($filtros['ano'])) {
            $onde[] = "extract(year FROM v.data AT TIME ZONE 'America/Sao_Paulo') = :ano";
            $params['ano'] = (int) $filtros['ano'];
        }
        $voto = $filtros['voto'] ?? '';
        if ($voto === 'presente') {
            $onde[] = 'vp.voto IN ' . self::VOTOS_DADOS;
        } elseif ($voto === 'ausente') {
            $onde[] = 'vp.voto NOT IN ' . self::VOTOS_DADOS;
        } elseif ($voto !== '') {
            $onde[] = 'vp.voto = :voto';
            $params['voto'] = $voto;
        }
        $w = implode(' AND ', $onde);
        $base = "FROM votos_parlamentares vp JOIN votacoes_oficiais v ON v.id = vp.votacao_id
            JOIN proposicoes pr ON pr.id = v.proposicao_id JOIN parlamentares p ON p.casa = vp.casa AND p.id = vp.parlamentar_id
            WHERE {$w}";
        $stmt = $this->pdo->prepare("SELECT count(*) {$base}");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA));
        $pagina = min(max(1, $pagina), $paginas);

        $orientacao = sprintf(self::ORIENTACAO_SQL, 'ob.orientacao');
        $stmt = $this->pdo->prepare("SELECT v.id AS votacao_id, v.data, v.descricao, v.resultado, v.votos_sim, v.votos_nao,
                vp.voto, COALESCE(vp.partido, p.partido) AS partido, vp.partido IS NOT NULL AS partido_da_epoca,
                pr.id, pr.casa, pr.tipo, pr.numero, pr.ano, pr.ementa,
                (SELECT pv.maioria FROM estat_partido_votacao pv WHERE pv.votacao_id = v.id AND pv.partido = COALESCE(vp.partido, p.partido)) AS maioria_partido,
                (SELECT {$orientacao} FROM orientacoes_bancadas ob WHERE ob.votacao_id = v.id AND lower(ob.bancada) LIKE 'gov%' LIMIT 1) AS orientacao_governo
            {$base} ORDER BY v.data DESC, v.id DESC LIMIT " . self::POR_PAGINA . ' OFFSET ' . (($pagina - 1) * self::POR_PAGINA));
        $stmt->execute($params);
        $itens = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($itens as &$i) {
            $i['partido_da_epoca'] = $i['partido_da_epoca'] === true || $i['partido_da_epoca'] === 't';
        }
        return ['itens' => $itens, 'total' => $total, 'pagina' => $pagina, 'paginas' => $paginas];
    }

    /**
     * Proposições acompanhadas pelo app cujo primeiro autor tem o nome do parlamentar (a fonte só dá o nome:
     * "Fulano", "Senador Fulano" ou "Fulano e outros"). Pode haver homônimos; a página avisa.
     * @return list<array<string, mixed>>
     */
    public function autoria(string $casa, string $nome, int $limite = 50): array
    {
        $de = 'áàâãäéèêëíìîïóòôõöúùûüçÁÀÂÃÄÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇ';
        $para = 'aaaaaeeeeiiiiooooouuuucAAAAAEEEEIIIIOOOOOUUUUC';
        $autor = "lower(translate(regexp_replace(trim(p.autor), '^(senadora?|deputad[oa]|dep\\.|sen\\.)\\s+', '', 'i'), :de, :para))";
        $stmt = $this->pdo->prepare("SELECT p.id, p.casa, p.tipo, p.numero, p.ano, p.ementa, p.autor, p.situacao, p.data_votacao
            FROM proposicoes p
            WHERE p.casa = :casa AND " . Materias::sql('p.tipo') . "
                AND ({$autor} = lower(translate(:nome, :de, :para)) OR {$autor} = lower(translate(:nome, :de, :para)) || ' e outros')
            ORDER BY p.ano DESC NULLS LAST, p.numero DESC NULLS LAST LIMIT " . max(1, $limite));
        $stmt->execute(['casa' => $casa, 'nome' => $nome, 'de' => $de, 'para' => $para]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Para quem entrou na conta: nas proposições em que o usuário votou, o registro do parlamentar na votação
     * nominal mais recente da proposição (a mesma da ficha) e se os dois coincidem.
     * @return array{itens: list<array<string, mixed>>, comparaveis: int, iguais: int}
     */
    public function comparacaoComUsuario(string $pseudonimo, string $casa, int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT pr.id, pr.casa, pr.tipo, pr.numero, pr.ano, pr.ementa, vc.voto AS meu_voto,
                (SELECT vp.voto FROM votacoes_oficiais v JOIN votos_parlamentares vp ON vp.votacao_id = v.id
                    AND vp.casa = :casa AND vp.parlamentar_id = :id
                 WHERE v.proposicao_id = pr.id AND v.nominal
                    AND v.id = (SELECT v2.id FROM votacoes_oficiais v2 WHERE v2.proposicao_id = pr.id AND v2.nominal ORDER BY v2.data DESC, v2.id DESC LIMIT 1)
                ) AS voto_parlamentar
            FROM votos_cidadania vc JOIN proposicoes pr ON pr.id = vc.proposicao_id
            WHERE vc.pseudonimo_usuario = :pseudo AND pr.casa = :casa
            ORDER BY vc.alterado_em DESC');
        $stmt->execute(['pseudo' => $pseudonimo, 'casa' => $casa, 'id' => $id]);
        $itens = [];
        $comparaveis = 0;
        $iguais = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $l) {
            if ($l['voto_parlamentar'] === null) {
                continue; // ainda não votado no plenário, ou votação simbólica
            }
            $l['igual'] = \BoxCidadania\Votacao\VotacaoService::coincide($l['meu_voto'], $l['voto_parlamentar']);
            if (in_array($l['voto_parlamentar'], ['sim', 'nao', 'abstencao'], true)) {
                $comparaveis++;
                $iguais += $l['igual'] ? 1 : 0;
            }
            $itens[] = $l;
        }
        return ['itens' => $itens, 'comparaveis' => $comparaveis, 'iguais' => $iguais];
    }
}
