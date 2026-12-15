<?php

declare(strict_types=1);

namespace BoxCidadania\Coleta;

use BoxCidadania\Support\Clock;
use BoxCidadania\Support\Log;
use BoxCidadania\Support\Transacao;
use BoxCidadania\Votacao\Materias;
use PDO;

/**
 * Carga histórica das votações do plenário da Câmara e do Senado (padrão: desde dez/2021).
 *
 * A hospedagem compartilhada só aguenta chamadas curtas, então cada chamada processa dias inteiros,
 * do mais antigo para o mais novo, até gastar o tempo pedido, e guarda em carga_historica o próximo dia.
 * Cada dia é gravado numa transação junto com o avanço do cursor: se a chamada cair no meio,
 * o dia é refeito na próxima (a gravação é idempotente).
 *
 * Só entram votações ligadas a PL, PEC, PLP, MPV, PDL ou PLV (Materias::TIPOS). A proposição entra
 * encerrada (sem pauta futura) e, se a fonte não trouxe a ementa (Senado), os detalhes são buscados depois.
 * A gravação da votação, dos votos e das orientações é a mesma da coleta de hora em hora (ColetorResultados).
 */
final class CargaHistorica
{
    public const INICIO_PADRAO = '2021-12-01';
    public const SEM_EMENTA = '(ementa não informada)';
    /** Um dia que a API recusa (4xx) esse número de vezes seguidas é pulado e anotado em totais.dias_pulados. */
    public const TENTATIVAS_POR_DIA = 3;

    /** @param array<string, FonteHistorica> $fontes casa => fonte */
    public function __construct(
        private PDO $pdo,
        private array $fontes,
        private Clock $relogio = new Clock(),
        private ?string $arquivoTrava = null,
    ) {
    }

    /**
     * @return array{ocupado: bool, concluida: bool, casas: array<string, array<string, mixed>>}
     */
    public function rodar(float $segundos, ?string $soCasa = null, ?string $inicio = null, bool $reiniciar = false): array
    {
        $trava = null;
        if ($this->arquivoTrava !== null) {
            $trava = fopen($this->arquivoTrava, 'c');
            if ($trava === false || !flock($trava, LOCK_EX | LOCK_NB)) {
                return ['ocupado' => true, 'concluida' => false, 'casas' => []];
            }
        }
        try {
            $limite = microtime(true) + $segundos;
            $casas = [];
            foreach ($this->fontes as $casa => $fonte) {
                if ($soCasa !== null && $soCasa !== $casa) {
                    continue;
                }
                $casas[$casa] = $this->rodarCasa($casa, $fonte, $limite, $inicio, $reiniciar);
            }
            $concluida = $casas !== [] && !in_array(false, array_column($casas, 'concluida'), true);
            return ['ocupado' => false, 'concluida' => $concluida, 'casas' => $casas];
        } finally {
            if ($trava !== null) {
                flock($trava, LOCK_UN);
                fclose($trava);
            }
        }
    }

    /** @return array<string, mixed> */
    private function rodarCasa(string $casa, FonteHistorica $fonte, float $limite, ?string $inicio, bool $reiniciar): array
    {
        $estado = $this->estado($casa, $inicio, $reiniciar);
        $dia = new \DateTimeImmutable($estado['proximo_dia']);
        $fim = new \DateTimeImmutable($estado['fim']);
        $totais = (json_decode((string) $estado['totais'], true) ?: [])
            + ['dias' => 0, 'votacoes' => 0, 'nominais' => 0, 'votos' => 0, 'proposicoes_novas' => 0];
        $nestaChamada = ['dias' => 0, 'votacoes' => 0, 'nominais' => 0, 'votos' => 0, 'proposicoes_novas' => 0, 'detalhes' => 0];
        $erro = null;

        try {
            while ($dia <= $fim && microtime(true) < $limite) {
                $resumo = $this->processarDia($casa, $fonte, $dia, $totais);
                foreach ($resumo as $k => $n) {
                    $nestaChamada[$k] = ($nestaChamada[$k] ?? 0) + $n;
                }
                $dia = $dia->modify('+1 day');
                $nestaChamada['dias']++;
                $nestaChamada['detalhes'] += $this->completarDetalhes($casa, $fonte, $limite, $totais);
            }
            if ($nestaChamada['dias'] === 0) {
                $nestaChamada['detalhes'] += $this->completarDetalhes($casa, $fonte, $limite, $totais);
            }
        } catch (\Throwable $e) {
            // O dia que falhou fica para a próxima chamada. Se a API recusar o mesmo dia (4xx) várias vezes
            // seguidas, ele é pulado para não travar a carga; falhas de rede e 5xx nunca pulam.
            $codigo = Log::erro("carga histórica {$casa} {$dia->format('Y-m-d')}", $e);
            $erro = "{$dia->format('Y-m-d')}: " . mb_substr($e->getMessage(), 0, 500) . " ({$codigo})";
            $recusado = $e instanceof ErroApi && preg_match('/^HTTP 4\d\d /', $e->getMessage());
            $tentativas = ($totais['falhas_no_dia']['dia'] ?? null) === $dia->format('Y-m-d') ? ($totais['falhas_no_dia']['n'] ?? 0) + 1 : 1;
            $totais['falhas_no_dia'] = ['dia' => $dia->format('Y-m-d'), 'n' => $tentativas];
            if ($recusado && $tentativas >= self::TENTATIVAS_POR_DIA) {
                $totais['dias_pulados'][] = $dia->format('Y-m-d');
                unset($totais['falhas_no_dia']);
                $dia = $dia->modify('+1 day');
                $erro .= ' (dia pulado)';
            }
            $this->pdo->prepare('UPDATE carga_historica SET proximo_dia = ?, totais = ?, ultimo_erro = ?, atualizada_em = now() WHERE casa = ?')
                ->execute([$dia->format('Y-m-d'), json_encode($totais), $erro, $casa]);
        }

        $concluida = $dia > $fim && $this->semDetalhesPendentes($casa);
        if ($concluida && $estado['concluida_em'] === null) {
            $this->pdo->prepare('UPDATE carga_historica SET concluida_em = now(), atualizada_em = now() WHERE casa = ?')->execute([$casa]);
            Presenca::recalcular($this->pdo, $casa); // a presença passa a contar as votações antigas
        }
        return [
            'inicio' => $estado['inicio'],
            'fim' => $estado['fim'],
            'proximo_dia' => $dia->format('Y-m-d'),
            'concluida' => $concluida,
            'nesta_chamada' => $nestaChamada,
            'totais' => $totais,
            'erro' => $erro,
        ];
    }

    /** @return array<string, mixed> linha de carga_historica, criada se preciso */
    private function estado(string $casa, ?string $inicio, bool $reiniciar): array
    {
        $stmt = $this->pdo->prepare('SELECT inicio::text, fim::text, proximo_dia::text, totais, concluida_em FROM carga_historica WHERE casa = ?');
        $stmt->execute([$casa]);
        $estado = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($estado && !$reiniciar) {
            return $estado;
        }
        $inicio = (new \DateTimeImmutable($inicio ?? self::INICIO_PADRAO))->format('Y-m-d');
        $hoje = $this->relogio->agora()->format('Y-m-d');
        $this->pdo->prepare("INSERT INTO carga_historica (casa, inicio, fim, proximo_dia) VALUES (?, ?, ?, ?)
            ON CONFLICT (casa) DO UPDATE SET inicio = EXCLUDED.inicio, fim = EXCLUDED.fim, proximo_dia = EXCLUDED.proximo_dia,
                iniciada_em = now(), atualizada_em = now(), concluida_em = NULL, totais = '{}', ultimo_erro = NULL")
            ->execute([$casa, $inicio, $hoje, $inicio]);
        $stmt->execute([$casa]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, int> $totais acumulado da carga, atualizado aqui
     * @return array<string, int>
     */
    private function processarDia(string $casa, FonteHistorica $fonte, \DateTimeImmutable $dia, array &$totais): array
    {
        $principais = static fn (array $materias): array => array_values(array_filter(
            $materias,
            static fn (array $m): bool => Materias::principal((string) $m['tipo']),
        ));
        // As chamadas à API acontecem antes da transação; a gravação do dia é toda de uma vez.
        $votacoes = $fonte->votacoesDoDia($dia, static fn (array $materias): bool => $principais($materias) !== []);
        $agora = $this->relogio->agora();

        return Transacao::executar($this->pdo, function () use ($casa, $dia, $votacoes, $principais, $agora, &$totais): array {
            $resumo = ['votacoes' => 0, 'nominais' => 0, 'votos' => 0, 'itens_votados' => 0, 'proposicoes_novas' => 0];
            foreach ($votacoes as $v) {
                $materia = $principais($v['materias'] ?? [])[0] ?? null;
                if ($materia === null) {
                    continue;
                }
                $proposicaoId = $this->garantirProposicao($casa, $materia, $resumo);
                ColetorResultados::gravarVotacao($this->pdo, $casa, $v['evento_id'] ?? null, $v, $proposicaoId, $agora, $resumo, true);
            }
            unset($resumo['itens_votados'], $totais['falhas_no_dia']);
            $totais['dias'] = ($totais['dias'] ?? 0) + 1;
            foreach ($resumo as $k => $n) {
                $totais[$k] = ($totais[$k] ?? 0) + $n;
            }
            $this->pdo->prepare('UPDATE carga_historica SET proximo_dia = ?::date + 1, totais = ?, ultimo_erro = NULL, atualizada_em = now()
                WHERE casa = ?')->execute([$dia->format('Y-m-d'), json_encode($totais), $casa]);
            return $resumo;
        });
    }

    /** @param array<string, mixed> $m matéria @param array<string, int> $resumo */
    private function garantirProposicao(string $casa, array $m, array &$resumo): int
    {
        $link = $casa === 'camara'
            ? 'https://www.camara.leg.br/proposicoesWeb/fichadetramitacao?idProposicao=' . $m['id_externo']
            : 'https://www25.senado.leg.br/web/atividade/materias/-/materia/' . $m['id_externo'];
        $stmt = $this->pdo->prepare('INSERT INTO proposicoes (casa, id_externo, tipo, numero, ano, ementa, link, votacao_aberta)
            VALUES (?, ?, ?, ?, ?, ?, ?, FALSE) ON CONFLICT (casa, id_externo) DO NOTHING RETURNING id');
        $stmt->execute([$casa, $m['id_externo'], strtoupper((string) $m['tipo']), $m['numero'], $m['ano'],
            ($m['ementa'] ?? '') !== '' ? $m['ementa'] : self::SEM_EMENTA, $link]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            $resumo['proposicoes_novas']++;
            return (int) $id;
        }
        $stmt = $this->pdo->prepare('SELECT id FROM proposicoes WHERE casa = ? AND id_externo = ?');
        $stmt->execute([$casa, $m['id_externo']]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Busca os detalhes (ementa, autor, tema, situação) das proposições que entraram sem ementa, enquanto houver tempo.
     * Se a fonte falhar para uma delas, ela fica com o link para a ficha e não é tentada de novo.
     * @param array<string, int> $totais
     */
    private function completarDetalhes(string $casa, Fonte $fonte, float $limite, array &$totais): int
    {
        $stmt = $this->pdo->prepare('SELECT id, id_externo FROM proposicoes
            WHERE casa = ? AND ementa = ? AND detalhes_atualizados_em IS NULL ORDER BY id LIMIT 50');
        $stmt->execute([$casa, self::SEM_EMENTA]);
        $feitos = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if (microtime(true) >= $limite) {
                break;
            }
            try {
                $d = $fonte->detalhes((int) $p['id_externo']) ?? [];
            } catch (ErroApi) {
                $d = [];
                $totais['falhas_detalhes'] = ($totais['falhas_detalhes'] ?? 0) + 1;
            }
            $this->pdo->prepare('UPDATE proposicoes SET
                    ementa = COALESCE(?, ementa), autor = COALESCE(?, autor), tema = COALESCE(?, tema),
                    situacao = COALESCE(?, situacao), link = COALESCE(?, link), link_inteiro_teor = COALESCE(?, link_inteiro_teor),
                    detalhes_atualizados_em = now(), atualizado_em = now()
                WHERE id = ?')
                ->execute([$d['ementa'] ?? null, $d['autor'] ?? null, $d['tema'] ?? null, $d['situacao'] ?? null,
                    $d['link'] ?? null, $d['link_inteiro_teor'] ?? null, $p['id']]);
            $feitos++;
        }
        if ($feitos > 0) {
            $this->pdo->prepare('UPDATE carga_historica SET totais = ? WHERE casa = ?')->execute([json_encode($totais), $casa]);
        }
        return $feitos;
    }

    private function semDetalhesPendentes(string $casa): bool
    {
        $stmt = $this->pdo->prepare('SELECT NOT EXISTS (SELECT 1 FROM proposicoes WHERE casa = ? AND ementa = ? AND detalhes_atualizados_em IS NULL)');
        $stmt->execute([$casa, self::SEM_EMENTA]);
        return (bool) $stmt->fetchColumn();
    }
}
