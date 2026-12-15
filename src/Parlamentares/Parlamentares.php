<?php

declare(strict_types=1);

namespace BoxCidadania\Parlamentares;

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
     * Últimas votações nominais com o registro do parlamentar (voto ou ausência), das mais recentes para as mais antigas.
     * @return list<array<string, mixed>>
     */
    public function ultimosVotos(string $casa, int $id, int $limite = 10): array
    {
        $stmt = $this->pdo->prepare('SELECT v.data, v.descricao, v.resultado, vp.voto, pr.id, pr.casa, pr.tipo, pr.numero, pr.ano, pr.ementa
            FROM votos_parlamentares vp
            JOIN votacoes_oficiais v ON v.id = vp.votacao_id
            JOIN proposicoes pr ON pr.id = v.proposicao_id
            WHERE vp.casa = ? AND vp.parlamentar_id = ?
            ORDER BY v.data DESC, v.id DESC LIMIT ?');
        $stmt->execute([$casa, $id, $limite]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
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
