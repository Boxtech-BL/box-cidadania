<?php

declare(strict_types=1);

namespace BoxCidadania\Coleta;

use BoxCidadania\Estatisticas\Recalculo;
use BoxCidadania\Support\Clock;
use BoxCidadania\Support\Env;
use BoxCidadania\Tramitacao\ColetorTramitacao;
use BoxCidadania\Support\Log;
use PDO;

/**
 * Uma rodada da coleta (o que o cron de hora em hora faz), usada pela linha de comando
 * (cron/coletar.php) e pelo endereço protegido por chave (/tarefas/coletar).
 * O próprio AgendaColeta decide o que rodar em cada hora, a menos que $forcar seja true.
 */
final class ExecucaoColeta
{
    public const CASAS = ['camara', 'senado'];
    public const TAREFAS = ['parlamentares', 'cadastro', 'pauta', 'resultados', 'presenca', 'tramitacao'];

    /** Tempo total de uma chamada. O proxy da Locaweb devolve 504 em cerca de 180 s e o PHP é encerrado. */
    public const LIMITE_SEGUNDOS = 140;
    /** Tempo guardado para o recálculo final e a resposta. */
    public const RESERVA_SEGUNDOS = 15;
    public const MINIMO_TRAMITACAO_SEGUNDOS = 10;

    private int $limiteSegundos;
    private int $segundosTramitacao;

    /** @param array<string, Fonte> $fontes casa => fonte */
    public function __construct(
        private PDO $pdo,
        private array $fontes,
        private Clock $relogio = new Clock(),
        private ?string $arquivoTrava = null,
        ?int $limiteSegundos = null,
        ?int $segundosTramitacao = null,
    ) {
        $this->limiteSegundos = $limiteSegundos ?? Env::int('COLETA_LIMITE_SEGUNDOS', self::LIMITE_SEGUNDOS);
        $this->segundosTramitacao = $segundosTramitacao ?? Env::int('TRAMITACAO_SEGUNDOS', ColetorTramitacao::SEGUNDOS);
    }

    /** Segundos que ainda cabem nesta chamada. */
    private function restante(int $inicio): int
    {
        return $this->limiteSegundos - (int) ((hrtime(true) - $inicio) / 1_000_000_000);
    }

    /** @param callable(string): void $saida */
    private function recalcular(callable $saida, bool $soProposicoes): bool
    {
        try {
            $recalculo = new Recalculo($this->pdo);
            $r = $soProposicoes ? ['proposicoes' => $recalculo->recalcularProposicoes()] : $recalculo->recalcular();
            $saida(date('c') . ' estatisticas: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
            return true;
        } catch (\Throwable $e) {
            $codigo = Log::erro('estatisticas', $e);
            $saida(date('c') . " estatisticas: FALHA ({$codigo}) " . $e->getMessage());
            return false;
        }
    }

    /**
     * @param callable(string): void $saida recebe uma linha por tarefa
     * @return array{ocupado: bool, falhou: bool, rodadas: int}
     */
    public function rodar(bool $forcar = false, ?string $soCasa = null, ?string $soTarefa = null, ?callable $saida = null): array
    {
        $saida ??= static function (string $linha): void {
        };

        // Uma execução por vez: se a anterior ainda estiver rodando, esta sai.
        $trava = null;
        if ($this->arquivoTrava !== null) {
            $trava = fopen($this->arquivoTrava, 'c');
            if ($trava === false || !flock($trava, LOCK_EX | LOCK_NB)) {
                $saida(date('c') . ' coleta: execução anterior ainda em andamento');
                return ['ocupado' => true, 'falhou' => false, 'rodadas' => 0];
            }
        }

        $inicio = hrtime(true);
        try {
            $temSessaoHoje = (bool) $this->pdo->query("SELECT 1 FROM sessoes_plenario WHERE NOT cancelada
                AND data_sessao >= date_trunc('day', now()) AND data_sessao < date_trunc('day', now()) + interval '1 day' LIMIT 1")->fetchColumn();
            $plano = AgendaColeta::oQueRodar($this->relogio->agora(), $temSessaoHoje);

            $registro = new RegistroColeta($this->pdo);
            $registro->fecharAbandonadas();
            $falhou = false;
            $rodadas = 0;
            foreach ($this->fontes as $casa => $fonte) {
                if ($soCasa !== null && $soCasa !== $casa) {
                    continue;
                }
                $vazia = $this->pdo->prepare('SELECT NOT EXISTS (SELECT 1 FROM parlamentares WHERE casa = ?)');
                $vazia->execute([$casa]);
                // Agendamento: parlamentares 1x por semana; cadastro toda hora enquanto houver cadastro vencido
                // (em lotes); presença quando algo que ela usa mudou nesta rodada ou quando ainda não foi calculada.
                $mudou = false;
                $tarefas = [
                    'parlamentares' => [fn () => $plano['parlamentares'] || (bool) $vazia->fetchColumn(), fn () => (new ColetorParlamentares($this->pdo))->coletar($fonte)],
                    'cadastro' => [fn () => ColetorCadastro::temPendentes($this->pdo, $casa), fn () => (new ColetorCadastro($this->pdo))->coletar($fonte)],
                    'pauta' => [fn () => $plano['pauta'], fn () => (new ColetorPauta($this->pdo, $this->relogio))->coletar($fonte)],
                    'resultados' => [fn () => $plano['resultados'], fn () => (new ColetorResultados($this->pdo, $this->relogio))->coletar($fonte)],
                    // Closure com referência: uma arrow function copiaria $mudou (false) na criação, e a presença
                    // nunca seria recalculada depois do cadastro (foi o que deixou deputados sem presença em produção).
                    'presenca' => [function () use (&$mudou, $casa): bool {
                        return $mudou || $this->presencaPendente($casa);
                    }, fn () => Presenca::recalcular($this->pdo, $casa, $this->relogio->agora())],
                ];
                foreach ($tarefas as $tipo => [$agendada, $tarefa]) {
                    if ($soTarefa !== null && $soTarefa !== $tipo) {
                        continue;
                    }
                    if (!$forcar && !$agendada()) {
                        continue;
                    }
                    $rodadas++;
                    try {
                        $resumo = $registro->executar($casa, $tipo, $tarefa);
                        $mudou = $mudou || in_array($tipo, ['parlamentares', 'cadastro', 'resultados'], true);
                        $saida(date('c') . " {$casa} {$tipo}: " . json_encode($resumo, JSON_UNESCAPED_UNICODE));
                    } catch (\Throwable $e) {
                        $falhou = true;
                        $codigo = Log::erro("coleta {$casa} {$tipo}", $e);
                        $saida(date('c') . " {$casa} {$tipo}: FALHA ({$codigo}) " . $e->getMessage());
                    }
                }
            }
            // Estatísticas recalculadas a cada coleta (tabelas estat_*), antes da tramitação, para ficarem prontas
            // mesmo que o servidor corte a chamada depois. Uma falha aqui não desfaz a coleta.
            if ($rodadas > 0) {
                $falhou = !$this->recalcular($saida, false) || $falhou;
            }

            // Tramitação, emendas, sanção e veto: por último, só com o tempo que sobra da chamada (o proxy da Locaweb
            // corta a resposta em cerca de 3 minutos e o PHP morre junto). Cada casa usa no máximo TRAMITACAO_SEGUNDOS.
            $tramitou = false;
            foreach ($this->fontes as $casa => $fonte) {
                if (($soCasa !== null && $soCasa !== $casa) || ($soTarefa !== null && $soTarefa !== 'tramitacao')
                    || !$fonte instanceof FonteTramitacao) {
                    continue;
                }
                if (!$forcar && !ColetorTramitacao::temPendentes($this->pdo, $casa)) {
                    continue;
                }
                $segundos = min($this->segundosTramitacao, $this->restante($inicio) - self::RESERVA_SEGUNDOS);
                if ($segundos < self::MINIMO_TRAMITACAO_SEGUNDOS) {
                    $saida(date('c') . " {$casa} tramitacao: sem tempo nesta chamada, fica para a próxima");
                    continue;
                }
                $rodadas++;
                $tramitou = true;
                try {
                    $resumo = $registro->executar($casa, 'tramitacao', fn () => (new ColetorTramitacao($this->pdo, $segundos))->coletar($fonte));
                    $saida(date('c') . " {$casa} tramitacao: " . json_encode($resumo, JSON_UNESCAPED_UNICODE));
                } catch (\Throwable $e) {
                    $falhou = true;
                    $codigo = Log::erro("coleta {$casa} tramitacao", $e);
                    $saida(date('c') . " {$casa} tramitacao: FALHA ({$codigo}) " . $e->getMessage());
                }
            }
            if ($tramitou) {
                $falhou = !$this->recalcular($saida, true) || $falhou;
            }

            if ($rodadas === 0) {
                $saida(date('c') . ' coleta: nada agendado para esta hora');
            }
            return ['ocupado' => false, 'falhou' => $falhou, 'rodadas' => $rodadas];
        } finally {
            if ($trava !== null) {
                flock($trava, LOCK_UN);
                fclose($trava);
            }
        }
    }

    private function presencaPendente(string $casa): bool
    {
        // Nunca calculada, ou calculada sem os períodos em exercício que o cadastro trouxe depois.
        $stmt = $this->pdo->prepare('SELECT EXISTS (SELECT 1 FROM parlamentares p WHERE p.casa = ? AND p.em_exercicio
            AND (p.presenca_calculada_em IS NULL OR (p.presenca_votacoes IS NULL AND EXISTS (
                SELECT 1 FROM parlamentares_exercicios e WHERE e.casa = p.casa AND e.parlamentar_id = p.id))))');
        $stmt->execute([$casa]);
        return (bool) $stmt->fetchColumn();
    }
}
