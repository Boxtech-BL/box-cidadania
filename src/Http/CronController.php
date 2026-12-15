<?php

declare(strict_types=1);

namespace BoxCidadania\Http;

use BoxCidadania\Coleta\ExecucaoColeta;
use BoxCidadania\Coleta\Fonte;
use BoxCidadania\Support\Clock;
use BoxCidadania\Support\LimpezaDiaria;
use PDO;

/**
 * Tarefas agendadas chamadas por endereço, porque o cron da Locaweb compartilhada só roda das 2h às 3h.
 * Quem chama é o workflow .github/workflows/coleta-agendada.yml, com a chave CRON_CHAVE do .env
 * no cabeçalho X-Cron-Chave (ou em ?chave=, para agendadores que só aceitam um endereço).
 *
 *   /tarefas/coletar              o que estiver agendado para esta hora; ?forcar=1 roda tudo; &casa=camara|senado; &so=parlamentares|cadastro|pauta|resultados|presenca
 *   /tarefas/limpeza              limpeza diária
 *   /tarefas/status               últimas execuções da coleta e contagens (JSON, sem dados pessoais)
 *
 * Sem CRON_CHAVE (ou com menos de 32 caracteres) no .env, os endereços respondem 404.
 */
final class CronController
{
    /** @param \Closure(): array<string, Fonte> $fontes */
    public function __construct(
        private PDO $pdo,
        private \Closure $fontes,
        private ?string $chave,
        private Clock $relogio = new Clock(),
    ) {
    }

    public function registrar(Router $r): void
    {
        foreach (['get', 'post'] as $metodo) {
            $r->{$metodo}('/tarefas/coletar', fn (Request $q) => $this->comChave($q, fn () => $this->coletar($q)));
            $r->{$metodo}('/tarefas/limpeza', fn (Request $q) => $this->comChave($q, fn () => $this->limpeza()));
        }
        $r->get('/tarefas/status', fn (Request $q) => $this->comChave($q, fn () => $this->status()));
    }

    /** @param callable(): Response $acao */
    private function comChave(Request $q, callable $acao): Response
    {
        if ($this->chave === null || strlen($this->chave) < 32) {
            return new Response('', 404);
        }
        $enviada = $q->cabecalho('X-Cron-Chave') ?? $q->input('chave');
        if ($enviada === '' || !hash_equals($this->chave, $enviada)) {
            return self::texto("chave inválida\n", 403);
        }
        return $acao();
    }

    private function coletar(Request $q): Response
    {
        $casa = $q->input('casa') ?: null;
        $so = $q->input('so') ?: null;
        if (($casa !== null && !in_array($casa, ExecucaoColeta::CASAS, true))
            || ($so !== null && !in_array($so, ExecucaoColeta::TAREFAS, true))) {
            return self::texto("casa ou so inválido\n", 422);
        }
        // A coleta pode passar de um minuto: continua mesmo se quem chamou desistir de esperar.
        ignore_user_abort(true);
        @set_time_limit(900);

        $linhas = [];
        $execucao = new ExecucaoColeta($this->pdo, ($this->fontes)(), $this->relogio, RAIZ . '/storage/cache/coletar.lock');
        $resultado = $execucao->rodar(
            in_array($q->input('forcar'), ['1', 'true', 'sim'], true),
            $casa,
            $so,
            static function (string $linha) use (&$linhas): void {
                $linhas[] = $linha;
            },
        );
        return self::texto(implode("\n", $linhas) . "\n", $resultado['falhou'] ? 500 : 200);
    }

    private function limpeza(): Response
    {
        return self::texto((new LimpezaDiaria($this->pdo, RAIZ . '/storage/cache/api', $this->relogio))->rodar() . "\n");
    }

    private function status(): Response
    {
        $execucoes = $this->pdo->query("SELECT casa, tipo, iniciada_em, terminada_em, sucesso, resumo, erro
            FROM coleta_execucoes ORDER BY iniciada_em DESC, id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($execucoes as &$e) {
            $e['resumo'] = $e['resumo'] === null ? null : json_decode((string) $e['resumo'], true);
            $e['sucesso'] = $e['sucesso'] === null ? null : (bool) $e['sucesso'];
        }
        unset($e);
        $contagens = [];
        foreach (['parlamentares', 'proposicoes', 'sessoes_plenario', 'pauta_itens', 'votacoes_oficiais', 'votos_parlamentares'] as $tabela) {
            $contagens[$tabela] = $this->pdo->query("SELECT casa, count(*) FROM {$tabela} GROUP BY casa ORDER BY casa")->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        $contagens['pauta_historico'] = $this->pdo->query('SELECT i.casa, count(*) FROM pauta_historico h
            JOIN pauta_itens i ON i.id = h.pauta_item_id GROUP BY i.casa ORDER BY i.casa')->fetchAll(PDO::FETCH_KEY_PAIR);
        return Response::json([
            'agora' => $this->relogio->agora()->format('c'),
            'contagens' => $contagens,
            'execucoes' => $execucoes,
        ]);
    }

    private static function texto(string $corpo, int $status = 200): Response
    {
        return new Response($corpo, $status, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
