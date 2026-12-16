<?php

declare(strict_types=1);

namespace BoxCidadania\Coleta;

use BoxCidadania\Support\Log;
use PDO;

/**
 * Completa o cadastro dos parlamentares em exercício que a lista da casa não traz inteiro
 * (na Câmara: nome civil, gabinete, telefone, situação e períodos em exercício, uma consulta por deputado).
 * Cada rodada pega no máximo LOTE parlamentares (e para em SEGUNDOS), começando pelos que nunca foram consultados e depois
 * pelos mais antigos, para caber no tempo da chamada de hora em hora. Cada cadastro vale VALIDADE_DIAS dias.
 */
final class ColetorCadastro
{
    public const LOTE = 150;
    /** Tempo máximo por rodada: a chamada inteira da coleta é cortada pelo servidor em cerca de 3 minutos. */
    public const SEGUNDOS = 60;
    public const VALIDADE_DIAS = 7;

    public function __construct(private PDO $pdo, private int $lote = self::LOTE, private int $segundos = self::SEGUNDOS)
    {
    }

    /** Há parlamentares em exercício desta casa com cadastro vencido ou nunca consultado? */
    public static function temPendentes(PDO $pdo, string $casa): bool
    {
        $stmt = $pdo->prepare('SELECT EXISTS (SELECT 1 FROM parlamentares WHERE casa = ? AND em_exercicio
            AND (cadastro_atualizado_em IS NULL OR cadastro_atualizado_em < now() - make_interval(days => ?)))');
        $stmt->execute([$casa, self::VALIDADE_DIAS]);
        return (bool) $stmt->fetchColumn();
    }

    /** @return array<string, int> */
    public function coletar(Fonte $fonte): array
    {
        $casa = $fonte->casa();
        $stmt = $this->pdo->prepare('SELECT id FROM parlamentares WHERE casa = ? AND em_exercicio
            AND (cadastro_atualizado_em IS NULL OR cadastro_atualizado_em < now() - make_interval(days => ?))
            ORDER BY cadastro_atualizado_em NULLS FIRST, id LIMIT ?');
        $stmt->execute([$casa, self::VALIDADE_DIAS, $this->lote]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        $resumo = ['atualizados' => 0, 'falhas' => 0, 'restantes' => 0];
        $inicio = microtime(true);
        foreach ($ids as $id) {
            if (microtime(true) - $inicio > $this->segundos) {
                break; // o resto fica para a próxima rodada
            }
            try {
                $cadastro = $fonte->cadastro($id);
            } catch (ErroApi $e) {
                $resumo['falhas']++;
                Log::erro("cadastro {$casa} {$id}", $e);
                continue;
            }
            if ($cadastro === null) {
                break; // a lista desta casa já traz o cadastro completo
            }
            ColetorParlamentares::gravarCadastro($this->pdo, $casa, $id, ['completo' => true] + $cadastro);
            $resumo['atualizados']++;
        }
        // Falha geral (API fora do ar): marca a tarefa como falha. Um ou dois cadastros com erro só ficam no resumo
        // e são tentados de novo na próxima rodada.
        if ($resumo['atualizados'] === 0 && $resumo['falhas'] >= 3) {
            throw new ErroApi("Nenhum cadastro da {$casa} pôde ser lido ({$resumo['falhas']} falhas).");
        }
        $restantes = $this->pdo->prepare('SELECT count(*) FROM parlamentares WHERE casa = ? AND em_exercicio
            AND (cadastro_atualizado_em IS NULL OR cadastro_atualizado_em < now() - make_interval(days => ?))');
        $restantes->execute([$casa, self::VALIDADE_DIAS]);
        $resumo['restantes'] = (int) $restantes->fetchColumn();
        return $resumo;
    }
}
