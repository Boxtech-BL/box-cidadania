<?php

declare(strict_types=1);

namespace BoxCidadania\Votacao;

use BoxCidadania\Auth\AuthService;
use BoxCidadania\Auth\ErroValidacao;
use BoxCidadania\Support\Clock;
use BoxCidadania\Support\Pseudonimo;
use PDO;

/**
 * Voto do cidadão, lista e ficha das proposições, resultado da consulta e comparação com a votação real.
 *
 * "Aberta" quer dizer que a proposição tem item novo ou mantido numa sessão que ainda não começou (horário
 * previsto). O cidadão pode votar a qualquer momento, mas o voto dado ou mudado fora desse período fica
 * marcado como "depois da sessão" e é mostrado à parte no resultado: é a opinião de quem já podia saber
 * o resultado real. Isso é conferido na hora do voto, sem esperar a próxima coleta.
 */
final class VotacaoService
{
    public const VOTOS = ['a_favor' => 'A favor', 'contra' => 'Contra', 'abstencao' => 'Abstenção'];

    public const VOTOS_PARLAMENTAR = [
        'sim' => 'Sim', 'nao' => 'Não', 'abstencao' => 'Abstenção', 'obstrucao' => 'Obstrução', 'art17' => 'Art. 17 (presidente)',
        // Códigos do Senado para quem não votou
        'presidente (art. 51 risf)' => 'Presidente (art. 51)', 'p-nrv' => 'Presente, sem voto',
        'ap' => 'Ausente: atividade parlamentar', 'mis' => 'Ausente: missão oficial', 'ls' => 'Ausente: licença saúde',
        'lp' => 'Ausente: licença particular', 'lg' => 'Ausente: licença gestante', 'ncom' => 'Não compareceu',
    ];

    public const POR_PAGINA = 20;

    public function __construct(
        private PDO $pdo,
        private Pseudonimo $pseudonimo,
        private Clock $relogio,
        private int $minimo = 100,
    ) {
    }

    public function minimo(): int
    {
        return $this->minimo;
    }

    /** Expressão SQL: a proposição p tem item ativo em sessão futura. Usa o parâmetro :agora. */
    private static function abertaSql(): string
    {
        return "EXISTS (SELECT 1 FROM pauta_itens ia WHERE ia.proposicao_id = p.id
            AND ia.situacao_item IN ('novo', 'mantido') AND ia.data_sessao > :agora)";
    }

    private function agora(): string
    {
        return $this->relogio->agora()->format('Y-m-d H:i:sP');
    }

    /**
     * @param array<string, mixed> $usuario
     * @throws ErroValidacao
     */
    public function votar(array $usuario, int $proposicaoId, string $voto): void
    {
        if (!AuthService::podeVotar($usuario)) {
            throw new ErroValidacao(['voto' => 'Para votar, confirme o seu e-mail e dê o consentimento para o tratamento da sua opinião política.']);
        }
        if (!isset(self::VOTOS[$voto])) {
            throw new ErroValidacao(['voto' => 'Escolha a favor, contra ou abstenção.']);
        }
        $ficha = $this->ficha($proposicaoId);
        if ($ficha === null) {
            throw new ErroValidacao(['voto' => 'Proposição não encontrada.']);
        }
        $agora = $this->relogio->agora()->format('Y-m-d H:i:sP');
        // Repetir o mesmo voto depois da sessão não muda a marca; mudar de opinião depois, muda.
        $this->pdo->prepare('INSERT INTO votos_cidadania (pseudonimo_usuario, proposicao_id, voto, uf, municipio, criado_em, alterado_em, depois_da_sessao)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (pseudonimo_usuario, proposicao_id) DO UPDATE SET
                depois_da_sessao = CASE WHEN votos_cidadania.voto = EXCLUDED.voto THEN votos_cidadania.depois_da_sessao
                    ELSE EXCLUDED.depois_da_sessao END,
                voto = EXCLUDED.voto, uf = EXCLUDED.uf, municipio = EXCLUDED.municipio, alterado_em = EXCLUDED.alterado_em')
            ->execute([
                $this->pseudonimo->usuario((int) $usuario['id']), $proposicaoId, $voto,
                $usuario['uf'], $usuario['municipio'] ?: null, $agora, $agora, $ficha['aberta'] ? 'false' : 'true',
            ]);
    }

    public function votoDe(int $usuarioId, int $proposicaoId): ?string
    {
        return $this->meuVoto($usuarioId, $proposicaoId)['voto'] ?? null;
    }

    /** @return array{voto: string, depois_da_sessao: bool}|null */
    public function meuVoto(int $usuarioId, int $proposicaoId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT voto, depois_da_sessao FROM votos_cidadania WHERE pseudonimo_usuario = ? AND proposicao_id = ?');
        $stmt->execute([$this->pseudonimo->usuario($usuarioId), $proposicaoId]);
        $l = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$l) {
            return null;
        }
        return ['voto' => (string) $l['voto'], 'depois_da_sessao' => in_array($l['depois_da_sessao'], [true, 't', 1, '1'], true)];
    }

    /** @return array<int, string> voto do usuário por id da proposição */
    public function votosDoUsuario(int $usuarioId): array
    {
        $stmt = $this->pdo->prepare('SELECT proposicao_id, voto FROM votos_cidadania WHERE pseudonimo_usuario = ?');
        $stmt->execute([$this->pseudonimo->usuario($usuarioId)]);
        $votos = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $votos[(int) $l['proposicao_id']] = (string) $l['voto'];
        }
        return $votos;
    }

    /** @return list<array<string, mixed>> proposições em que o usuário votou, mais recentes primeiro */
    public function historicoDoUsuario(int $usuarioId): array
    {
        $stmt = $this->pdo->prepare('SELECT p.id, p.casa, p.tipo, p.numero, p.ano, p.ementa, p.resumo, p.resumo_revisado_em,
                v.voto, v.alterado_em, ' . self::abertaSql() . ' AS aberta
            FROM votos_cidadania v JOIN proposicoes p ON p.id = v.proposicao_id
            WHERE v.pseudonimo_usuario = :pseudo ORDER BY v.alterado_em DESC, p.id DESC');
        $stmt->execute(['pseudo' => $this->pseudonimo->usuario($usuarioId), 'agora' => $this->agora()]);
        return array_map(self::comAberta(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Lista com filtros: casa (camara|senado), tipo, situacao (abertas|encerradas) e q (texto ou "PL 123/2026").
     * @param array<string, string> $filtros
     * @return array{itens: list<array<string, mixed>>, total: int, pagina: int, paginas: int}
     */
    public function lista(array $filtros, int $pagina = 1): array
    {
        $onde = [Materias::sql('p.tipo')];
        $params = ['agora' => $this->agora()];
        if (in_array($filtros['casa'] ?? '', ['camara', 'senado'], true)) {
            $onde[] = 'p.casa = :casa';
            $params['casa'] = $filtros['casa'];
        }
        $tipo = strtoupper($filtros['tipo'] ?? '');
        if (Materias::principal($tipo)) {
            $onde[] = 'p.tipo = :tipo';
            $params['tipo'] = $tipo;
        }
        if (($filtros['situacao'] ?? '') === 'abertas') {
            $onde[] = self::abertaSql();
        } elseif (($filtros['situacao'] ?? '') === 'encerradas') {
            $onde[] = 'NOT ' . self::abertaSql();
        }
        $q = trim($filtros['q'] ?? '');
        if ($q !== '') {
            if (preg_match('#^([a-z]{2,4})\s*(\d+)(?:\s*/\s*(\d{4}))?$#i', $q, $m)) {
                $onde[] = 'p.tipo = :qtipo AND p.numero = :qnumero';
                $params['qtipo'] = strtoupper($m[1]);
                $params['qnumero'] = (int) $m[2];
                if (!empty($m[3])) {
                    $onde[] = 'p.ano = :qano';
                    $params['qano'] = (int) $m[3];
                }
            } else {
                $onde[] = "(p.ementa ILIKE :q OR p.resumo ILIKE :q OR p.tema ILIKE :q)";
                $params['q'] = '%' . addcslashes($q, '%_\\') . '%';
            }
        }
        $where = implode(' AND ', $onde);

        $stmt = $this->pdo->prepare("SELECT count(*) FROM proposicoes p WHERE {$where}");
        $stmt->execute(self::usados($params, "SELECT {$where}"));
        $total = (int) $stmt->fetchColumn();
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA));
        $pagina = min(max(1, $pagina), $paginas);

        $stmt = $this->pdo->prepare("SELECT p.id, p.casa, p.tipo, p.numero, p.ano, p.ementa, p.resumo, p.resumo_revisado_em, p.tema,
                " . self::abertaSql() . " AS aberta,
                (SELECT max(i.data_sessao) FROM pauta_itens i WHERE i.proposicao_id = p.id) AS ultima_sessao
            FROM proposicoes p WHERE {$where}
            -- Sem pauta (carga histórica), vale a data da última votação.
            ORDER BY aberta DESC, COALESCE((SELECT max(i.data_sessao) FROM pauta_itens i WHERE i.proposicao_id = p.id), p.data_votacao) DESC NULLS LAST, p.id DESC
            LIMIT " . self::POR_PAGINA . ' OFFSET ' . (($pagina - 1) * self::POR_PAGINA));
        $stmt->execute($params);
        return [
            'itens' => array_map(self::comAberta(...), $stmt->fetchAll(PDO::FETCH_ASSOC)),
            'total' => $total,
            'pagina' => $pagina,
            'paginas' => $paginas,
        ];
    }

    /** @return array<string, mixed>|null proposição principal com "aberta" e os itens de pauta */
    public function ficha(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT p.*, ' . self::abertaSql() . ' AS aberta FROM proposicoes p
            WHERE p.id = :id AND ' . Materias::sql('p.tipo'));
        $stmt->execute(['id' => $id, 'agora' => $this->agora()]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$p) {
            return null;
        }
        $p = self::comAberta($p);
        $stmt = $this->pdo->prepare('SELECT i.data_sessao, i.situacao_item, i.regime, i.ordem
            FROM pauta_itens i WHERE i.proposicao_id = ? ORDER BY i.data_sessao DESC');
        $stmt->execute([$id]);
        $p['pauta'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $p;
    }

    /**
     * Resultado da consulta do app em um recorte (país, UF ou município). Abaixo do mínimo de
     * participantes, só informa que ainda não há votos suficientes (sem números).
     * $depoisDaSessao: null = todos os votos; false = só os dados antes da sessão; true = só os de depois.
     * @return array{suficiente: bool, total: int|null, a_favor: int|null, contra: int|null, abstencao: int|null}
     */
    public function resultado(int $proposicaoId, ?string $uf = null, ?int $municipio = null, ?bool $depoisDaSessao = null): array
    {
        $sql = 'SELECT voto, count(*) AS n FROM votos_cidadania WHERE proposicao_id = ?';
        $params = [$proposicaoId];
        if ($uf !== null) {
            $sql .= ' AND uf = ?';
            $params[] = $uf;
        }
        if ($municipio !== null) {
            $sql .= ' AND municipio = ?';
            $params[] = $municipio;
        }
        if ($depoisDaSessao !== null) {
            $sql .= $depoisDaSessao ? ' AND depois_da_sessao' : ' AND NOT depois_da_sessao';
        }
        $stmt = $this->pdo->prepare($sql . ' GROUP BY voto');
        $stmt->execute($params);
        $contagem = ['a_favor' => 0, 'contra' => 0, 'abstencao' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $contagem[$l['voto']] = (int) $l['n'];
        }
        $total = array_sum($contagem);
        if ($total < $this->minimo) {
            return ['suficiente' => false, 'total' => null, 'a_favor' => null, 'contra' => null, 'abstencao' => null];
        }
        return ['suficiente' => true, 'total' => $total] + $contagem;
    }

    /** @return list<array<string, mixed>> votações reais da proposição, mais recentes primeiro */
    public function votacoesOficiais(int $proposicaoId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, casa, data, descricao, resultado, nominal, secreta, votos_sim, votos_nao, abstencoes
            FROM votacoes_oficiais WHERE proposicao_id = ? ORDER BY data DESC, id DESC');
        $stmt->execute([$proposicaoId]);
        return array_map(static function (array $v): array {
            $v['nominal'] = (bool) $v['nominal'];
            $v['secreta'] = (bool) $v['secreta'];
            return $v;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Votação usada na comparação: a nominal mais recente; sem nominal, a mais recente.
     * @param list<array<string, mixed>> $votacoes
     * @return array<string, mixed>|null
     */
    public static function votacaoPrincipal(array $votacoes): ?array
    {
        foreach ($votacoes as $v) {
            if ($v['nominal']) {
                return $v;
            }
        }
        return $votacoes[0] ?? null;
    }

    /**
     * Deputados ou senadores do estado, em ordem alfabética, com o voto na votação (null = não votou).
     * @return list<array{id: int, nome: string, partido: ?string, voto: ?string}>
     */
    public function parlamentaresDoEstado(int $votacaoId, string $casa, string $uf): array
    {
        $stmt = $this->pdo->prepare('SELECT p.id, p.nome, p.partido, vp.voto FROM parlamentares p
            LEFT JOIN votos_parlamentares vp ON vp.votacao_id = ? AND vp.casa = p.casa AND vp.parlamentar_id = p.id
            WHERE p.casa = ? AND p.uf = ? AND (p.em_exercicio OR vp.voto IS NOT NULL)');
        $stmt->execute([$votacaoId, $casa, $uf]);
        $lista = $stmt->fetchAll(PDO::FETCH_ASSOC);
        usort($lista, static fn ($a, $b) => strcmp(self::chaveOrdem($a['nome']), self::chaveOrdem($b['nome'])));
        return $lista;
    }

    /** O voto do cidadão e o do parlamentar coincidem? (a favor = sim, contra = não, abstenção = abstenção) */
    public static function coincide(?string $votoCidadao, ?string $votoParlamentar): ?bool
    {
        if ($votoCidadao === null || $votoParlamentar === null) {
            return null;
        }
        $equivalente = ['a_favor' => 'sim', 'contra' => 'nao', 'abstencao' => 'abstencao'][$votoCidadao] ?? null;
        return $equivalente === $votoParlamentar;
    }

    /**
     * Comparação da maioria do app com o resultado real (aprovada/rejeitada).
     * @param array<string, mixed> $resultado de resultado()
     * @return array{maioria: string, concorda: bool}|null null sem votos suficientes, empate ou resultado desconhecido
     */
    public static function comparar(array $resultado, ?string $resultadoOficial): ?array
    {
        if (!$resultado['suficiente'] || !in_array($resultadoOficial, ['aprovada', 'rejeitada'], true)
            || $resultado['a_favor'] === $resultado['contra']) {
            return null;
        }
        $maioria = $resultado['a_favor'] > $resultado['contra'] ? 'a_favor' : 'contra';
        return ['maioria' => $maioria, 'concorda' => ($maioria === 'a_favor') === ($resultadoOficial === 'aprovada')];
    }

    public static function percentual(?int $parte, ?int $total): string
    {
        if ($parte === null || !$total) {
            return '-';
        }
        return number_format(100 * $parte / $total, 0, ',', '.') . '%';
    }

    /** @param array<string, mixed> $l */
    private static function comAberta(array $l): array
    {
        $l['aberta'] = $l['aberta'] === true || $l['aberta'] === 't' || $l['aberta'] === 1 || $l['aberta'] === '1';
        return $l;
    }

    /** Só os parâmetros nomeados que aparecem no SQL (o PDO recusa parâmetros a mais). */
    private static function usados(array $params, string $sql): array
    {
        return array_filter($params, static fn ($k) => str_contains($sql, ':' . $k), ARRAY_FILTER_USE_KEY);
    }

    public static function chaveOrdem(string $nome): string
    {
        return strtr(mb_strtolower($nome), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'è' => 'e', 'ë' => 'e',
            'í' => 'i', 'î' => 'i', 'ì' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ò' => 'o', 'ö' => 'o',
            'ú' => 'u', 'û' => 'u', 'ù' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
        ]);
    }
}
