<?php

declare(strict_types=1);

namespace BoxCidadania\Tramitacao;

use BoxCidadania\Coleta\ErroApi;
use BoxCidadania\Coleta\FonteTramitacao;
use BoxCidadania\Support\Log;
use BoxCidadania\Votacao\Materias;
use PDO;

/**
 * Tarefa 'tramitacao' da coleta: apresentação, último andamento, situação, desfecho (sanção, veto...) e número de
 * emendas das proposições principais, mais os vetos analisados pelo Congresso (só o Senado publica).
 *
 * São milhares de proposições depois da carga histórica e cada uma pede duas ou três consultas, por isso cada rodada
 * trabalha no máximo SEGUNDOS segundos (ou LOTE proposições), começando pelas nunca consultadas. Quem ainda tramita
 * é consultado de novo a cada VALIDADE_ABERTA_DIAS; quem já terminou, a cada VALIDADE_FINAL_DIAS.
 */
final class ColetorTramitacao
{
    public const LOTE = 300;
    public const SEGUNDOS = 120;
    public const VALIDADE_ABERTA_DIAS = 1;
    public const VALIDADE_FINAL_DIAS = 30;
    public const ANOS_DE_VETOS = 6;
    public const VALIDADE_VETOS_HORAS = 20;

    public function __construct(
        private PDO $pdo,
        private int $segundos = self::SEGUNDOS,
        private int $lote = self::LOTE,
    ) {
    }

    private static function pendentesSql(): string
    {
        return "p.casa = :casa AND " . Materias::sql('upper(p.tipo)') . " AND (p.tramitacao_atualizada_em IS NULL
            OR p.tramitacao_atualizada_em < now() - make_interval(days => CASE WHEN p.em_tramitacao IS FALSE
                THEN " . self::VALIDADE_FINAL_DIAS . " ELSE " . self::VALIDADE_ABERTA_DIAS . " END))";
    }

    public static function temPendentes(PDO $pdo, string $casa): bool
    {
        $stmt = $pdo->prepare('SELECT EXISTS (SELECT 1 FROM proposicoes p WHERE ' . self::pendentesSql() . ')');
        $stmt->execute(['casa' => $casa]);
        return (bool) $stmt->fetchColumn() || ($casa === 'senado' && self::vetosVencidos($pdo));
    }

    private static function vetosVencidos(PDO $pdo): bool
    {
        return !(bool) $pdo->query('SELECT EXISTS (SELECT 1 FROM vetos WHERE atualizado_em > now() - interval \''
            . self::VALIDADE_VETOS_HORAS . ' hours\')')->fetchColumn();
    }

    /** @return array<string, int> */
    public function coletar(FonteTramitacao $fonte): array
    {
        $casa = $fonte->casa();
        $resumo = ['vetos' => 0, 'atualizadas' => 0, 'nao_achadas' => 0, 'falhas' => 0, 'restantes' => 0];
        if ($casa === 'senado' && self::vetosVencidos($this->pdo)) {
            $resumo['vetos'] = $this->coletarVetos($fonte);
        }

        $stmt = $this->pdo->prepare('SELECT p.id, p.id_externo, p.tipo, p.numero, p.ano, p.em_tramitacao, p.qtd_emendas
            FROM proposicoes p WHERE ' . self::pendentesSql() . '
            ORDER BY p.tramitacao_atualizada_em NULLS FIRST, p.data_votacao DESC NULLS LAST, p.id LIMIT ' . max(1, $this->lote));
        $stmt->execute(['casa' => $casa]);
        $limite = hrtime(true) + $this->segundos * 1_000_000_000;

        $upd = $this->pdo->prepare('UPDATE proposicoes SET data_apresentacao = ?, ultima_movimentacao_em = ?, situacao_tramitacao = ?,
                em_tramitacao = ?, fora_da_casa = ?, desfecho = ?, norma_gerada = COALESCE(?, norma_gerada),
                qtd_emendas = COALESCE(?, qtd_emendas), aprovacao_plenario_em = ?, tramitacao_atualizada_em = now()
            WHERE id = ?');
        $semDados = $this->pdo->prepare('UPDATE proposicoes SET tramitacao_atualizada_em = now() WHERE id = ?');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if (hrtime(true) > $limite) {
                break;
            }
            // Emendas só mudam enquanto a proposição tramita.
            $comEmendas = $p['qtd_emendas'] === null || $p['em_tramitacao'] !== false;
            try {
                $t = $fonte->tramitacao((int) $p['id_externo'], strtoupper((string) $p['tipo']),
                    $p['numero'] === null ? null : (int) $p['numero'], $p['ano'] === null ? null : (int) $p['ano'], $comEmendas);
            } catch (ErroApi $e) {
                // Marca a tentativa: uma proposição que a API não devolve (404, removida) não pode travar a fila.
                // Ela volta a ser tentada depois de VALIDADE_ABERTA_DIAS.
                $semDados->execute([$p['id']]);
                $resumo['falhas']++;
                Log::erro("tramitacao {$casa} {$p['id_externo']}", $e);
                if ($resumo['atualizadas'] === 0 && $resumo['falhas'] >= 3) {
                    throw new ErroApi("Nenhuma tramitação da {$casa} pôde ser lida ({$resumo['falhas']} falhas).", 0, $e);
                }
                continue;
            }
            if ($t === null) {
                $semDados->execute([$p['id']]);
                $resumo['nao_achadas']++;
                continue;
            }
            $upd->execute([
                $t['data_apresentacao'],
                $t['ultima_movimentacao_em']?->format('Y-m-d H:i:sP'),
                $t['situacao'],
                $t['em_tramitacao'] === null ? null : ($t['em_tramitacao'] ? 'true' : 'false'),
                $t['fora_da_casa'] ? 'true' : 'false',
                $t['desfecho'],
                $t['norma_gerada'],
                $t['emendas'],
                $t['aprovacao_plenario'] ?? null,
                $p['id'],
            ]);
            $resumo['atualizadas']++;
        }
        $restantes = $this->pdo->prepare('SELECT count(*) FROM proposicoes p WHERE ' . self::pendentesSql());
        $restantes->execute(['casa' => $casa]);
        $resumo['restantes'] = (int) $restantes->fetchColumn();
        return $resumo;
    }

    private function coletarVetos(FonteTramitacao $fonte): int
    {
        $ano = (int) date('Y');
        $total = 0;
        $ins = $this->pdo->prepare('INSERT INTO vetos (id, identificacao, total, ementa, data_apresentacao, data_deliberacao, deliberacao,
                alvo_tipo, alvo_numero, alvo_ano, proposicao_id, norma_gerada, atualizado_em)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, now())
            ON CONFLICT (id) DO UPDATE SET identificacao = EXCLUDED.identificacao, total = EXCLUDED.total, ementa = EXCLUDED.ementa,
                data_apresentacao = EXCLUDED.data_apresentacao, data_deliberacao = EXCLUDED.data_deliberacao,
                deliberacao = EXCLUDED.deliberacao, alvo_tipo = EXCLUDED.alvo_tipo, alvo_numero = EXCLUDED.alvo_numero,
                alvo_ano = EXCLUDED.alvo_ano, proposicao_id = EXCLUDED.proposicao_id, norma_gerada = EXCLUDED.norma_gerada,
                atualizado_em = now()');
        // O mesmo projeto costuma existir nas duas Casas; fica ligado à da Câmara, onde a maioria começa.
        $alvo = $this->pdo->prepare("SELECT id FROM proposicoes WHERE upper(tipo) = ? AND numero = ? AND ano = ?
            ORDER BY casa = 'camara' DESC, id LIMIT 1");
        for ($a = $ano - self::ANOS_DE_VETOS + 1; $a <= $ano; $a++) {
            foreach ($fonte->vetos($a) as $v) {
                $proposicaoId = null;
                if ($v['alvo'] !== null) {
                    $alvo->execute([$v['alvo']['tipo'], $v['alvo']['numero'], $v['alvo']['ano']]);
                    $proposicaoId = $alvo->fetchColumn() ?: null;
                }
                $ins->execute([
                    $v['id'], $v['identificacao'], $v['total'] ? 'true' : 'false', $v['ementa'], $v['data_apresentacao'],
                    $v['data_deliberacao'], $v['deliberacao'], $v['alvo']['tipo'] ?? null, $v['alvo']['numero'] ?? null,
                    $v['alvo']['ano'] ?? null, $proposicaoId, $v['norma_gerada'],
                ]);
                $total++;
            }
        }
        return $total;
    }
}
