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

    /** @param array<string, Fonte> $fontes casa => fonte */
    public function __construct(
        private PDO $pdo,
        private array $fontes,
        private Clock $relogio = new Clock(),
        private ?string $arquivoTrava = null,
    ) {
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

        try {
            $temSessaoHoje = (bool) $this->pdo->query("SELECT 1 FROM sessoes_plenario WHERE NOT cancelada
                AND data_sessao >= date_trunc('day', now()) AND data_sessao < date_trunc('day', now()) + interval '1 day' LIMIT 1")->fetchColumn();
            $plano = AgendaColeta::oQueRodar($this->relogio->agora(), $temSessaoHoje);

            $registro = new RegistroColeta($this->pdo);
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
                    'presenca' => [fn () => $mudou || $this->presencaPendente($casa), fn () => Presenca::recalcular($this->pdo, $casa, $this->relogio->agora())],
                    // Tramitação, emendas, sanção e veto: em lotes com tempo limitado, enquanto houver proposição vencida.
                    'tramitacao' => [
                        fn () => $fonte instanceof FonteTramitacao && ColetorTramitacao::temPendentes($this->pdo, $casa),
                        fn () => $fonte instanceof FonteTramitacao
                            ? (new ColetorTramitacao($this->pdo, Env::int('TRAMITACAO_SEGUNDOS', ColetorTramitacao::SEGUNDOS)))->coletar($fonte)
                            : ['ignorada' => 1],
                    ],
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
            if ($rodadas === 0) {
                $saida(date('c') . ' coleta: nada agendado para esta hora');
            } else {
                // Estatísticas recalculadas a cada coleta (tabelas estat_*). Uma falha aqui não desfaz a coleta.
                try {
                    $r = (new Recalculo($this->pdo))->recalcular();
                    $saida(date('c') . ' estatisticas: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
                } catch (\Throwable $e) {
                    $falhou = true;
                    $codigo = Log::erro('estatisticas', $e);
                    $saida(date('c') . " estatisticas: FALHA ({$codigo}) " . $e->getMessage());
                }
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
        $stmt = $this->pdo->prepare('SELECT EXISTS (SELECT 1 FROM parlamentares WHERE casa = ? AND em_exercicio AND presenca_calculada_em IS NULL)');
        $stmt->execute([$casa]);
        return (bool) $stmt->fetchColumn();
    }
}
