<?php

declare(strict_types=1);

namespace BoxCidadania\Http;

use BoxCidadania\Acompanhamento\EnvioRelatorios;
use BoxCidadania\Coleta\CargaHistorica;
use BoxCidadania\Coleta\ExecucaoColeta;
use BoxCidadania\Coleta\Fonte;
use BoxCidadania\Coleta\FonteHistorica;
use BoxCidadania\Support\Clock;
use BoxCidadania\Support\LimpezaDiaria;
use PDO;

/**
 * Tarefas agendadas chamadas por endereço, porque o cron da Locaweb compartilhada só roda das 2h às 3h.
 * Quem chama é o workflow .github/workflows/coleta-agendada.yml, com a chave CRON_CHAVE do .env
 * no cabeçalho X-Cron-Chave (ou em ?chave=, para agendadores que só aceitam um endereço).
 *
 *   /tarefas/coletar              o que estiver agendado para esta hora; ?forcar=1 roda tudo; &casa=camara|senado; &so=parlamentares|cadastro|pauta|resultados|presenca
 *   /tarefas/historico            um lote da carga histórica das votações (JSON); ?segundos=45 (10 a 240); &casa=camara|senado;
 *                                 &inicio=AAAA-MM-DD só na primeira chamada ou com &reiniciar=1 (padrão 2021-12-01)
 *   /tarefas/limpeza              limpeza diária
 *   /tarefas/relatorios           um lote dos relatórios "Acompanhar meu parlamentar" por e-mail (JSON); ?segundos=40 (10 a 120)
 *   /tarefas/erro?codigo=XXXXXXXX o registro de um erro de storage/logs (e-mails mascarados)
 *   /tarefas/smtp                 diagnóstico do SMTP passo a passo, sem enviar e-mail (senha nunca aparece)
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
        private ?EnvioRelatorios $relatorios = null,
    ) {
    }

    public function registrar(Router $r): void
    {
        foreach (['get', 'post'] as $metodo) {
            $r->{$metodo}('/tarefas/coletar', fn (Request $q) => $this->comChave($q, fn () => $this->coletar($q)));
            $r->{$metodo}('/tarefas/historico', fn (Request $q) => $this->comChave($q, fn () => $this->historico($q)));
            $r->{$metodo}('/tarefas/limpeza', fn (Request $q) => $this->comChave($q, fn () => $this->limpeza()));
            $r->{$metodo}('/tarefas/relatorios', fn (Request $q) => $this->comChave($q, fn () => $this->relatorios($q)));
        }
        $r->get('/tarefas/status', fn (Request $q) => $this->comChave($q, fn () => $this->status()));
        $r->get('/tarefas/erro', fn (Request $q) => $this->comChave($q, fn () => self::texto(
            (\BoxCidadania\Support\Log::buscar(strtolower(trim($q->input('codigo')))) ?? 'código não encontrado') . "\n")));
        $r->get('/tarefas/smtp', fn (Request $q) => $this->comChave($q, fn () => $this->smtp()));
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

    private function historico(Request $q): Response
    {
        $casa = $q->input('casa') ?: null;
        $inicio = $q->input('inicio') ?: null;
        if (($casa !== null && !in_array($casa, ExecucaoColeta::CASAS, true))
            || ($inicio !== null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $inicio) || $inicio < '2000-01-01'))) {
            return self::texto("casa ou inicio inválido\n", 422);
        }
        $segundos = max(10, min(240, (int) ($q->input('segundos') ?: 45)));
        ignore_user_abort(true);
        @set_time_limit($segundos + 300);

        $fontes = array_filter(($this->fontes)(), static fn ($f): bool => $f instanceof FonteHistorica);
        $carga = new CargaHistorica($this->pdo, $fontes, $this->relogio, RAIZ . '/storage/cache/carga-historica.lock');
        $resultado = $carga->rodar($segundos, $casa, $inicio, in_array($q->input('reiniciar'), ['1', 'true', 'sim'], true));
        // Sempre 200: um dia que falhou fica registrado em "erro" e é refeito na próxima chamada.
        return Response::json($resultado);
    }

    private function relatorios(Request $q): Response
    {
        if ($this->relatorios === null) {
            return new Response('', 404);
        }
        $segundos = max(10, min(120, (int) ($q->input('segundos') ?: 40)));
        ignore_user_abort(true);
        @set_time_limit($segundos + 120);
        return Response::json($this->relatorios->rodar($segundos, \BoxCidadania\Support\Env::int('RELATORIOS_MAX_POR_HORA', 200)));
    }

    private function smtp(): Response
    {
        $driver = \BoxCidadania\Support\Env::get('MAIL_DRIVER', 'log');
        $linhas = ['MAIL_DRIVER=' . $driver, 'PHP ' . PHP_VERSION . ', openssl ' . (extension_loaded('openssl') ? OPENSSL_VERSION_TEXT : 'AUSENTE')];
        if ($driver !== 'smtp') {
            $linhas[] = 'MAIL_DRIVER não é smtp: os e-mails vão para storage/mail e ninguém recebe.';
        } else {
            try {
                $linhas = array_merge($linhas, \BoxCidadania\Mail\SmtpMailer::doAmbiente()->diagnosticar());
            } catch (\Throwable $e) {
                $linhas[] = 'configuração incompleta: ' . $e->getMessage();
            }
        }
        $linhas[] = '';
        $linhas[] = 'DNS do remetente (o que Hotmail/Outlook e Gmail conferem):';
        $dominio = substr((string) strrchr((string) \BoxCidadania\Support\Env::get('MAIL_FROM', ''), '@'), 1);
        $linhas = array_merge($linhas, $dominio === '' ? ['  MAIL_FROM sem domínio'] : self::dnsEmail($dominio));
        $linhas[] = '';
        $linhas[] = 'Últimos envios (storage/logs/email-*.log):';
        $envios = \BoxCidadania\Mail\SmtpMailer::ultimosEnvios();
        $linhas = array_merge($linhas, $envios === [] ? ['  nenhum registrado ainda'] : array_map(static fn ($l) => '  ' . $l, $envios));
        return self::texto(\BoxCidadania\Support\Log::mascarar(implode("\n", $linhas)) . "\n");
    }

    /** MX, SPF, DMARC e DKIM (seletores comuns) do domínio do remetente. @return list<string> */
    private static function dnsEmail(string $dominio): array
    {
        $txt = static function (string $nome): array {
            $r = @dns_get_record($nome, DNS_TXT) ?: [];
            return array_map(static fn ($x) => (string) ($x['txt'] ?? implode('', $x['entries'] ?? [])), $r);
        };
        $saida = [];
        $mx = @dns_get_record($dominio, DNS_MX) ?: [];
        $saida[] = '  MX: ' . ($mx ? implode(', ', array_map(static fn ($x) => $x['pri'] . ' ' . $x['target'], $mx)) : 'nenhum');
        $spf = array_values(array_filter($txt($dominio), static fn ($t) => str_starts_with(strtolower($t), 'v=spf1')));
        $saida[] = '  SPF: ' . ($spf ? implode(' | ', $spf) : 'NENHUM');
        $dmarc = array_values(array_filter($txt('_dmarc.' . $dominio), static fn ($t) => str_starts_with(strtolower($t), 'v=dmarc1')));
        $saida[] = '  DMARC: ' . ($dmarc ? implode(' | ', $dmarc) : 'NENHUM');
        $achou = [];
        foreach (['default', 'locaweb', 'lw', 'mail', 'dkim', 'selector1', 'selector2', 'k1', 's1', 'google'] as $sel) {
            $nome = $sel . '._domainkey.' . $dominio;
            $reg = array_merge($txt($nome), array_map(static fn ($x) => 'CNAME ' . $x['target'], @dns_get_record($nome, DNS_CNAME) ?: []));
            if ($reg) {
                $achou[] = $sel . ' = ' . mb_substr(implode(' | ', $reg), 0, 120);
            }
        }
        $saida[] = '  DKIM: ' . ($achou ? implode('; ', $achou) : 'nenhum nos seletores comuns (default, locaweb, mail, dkim, selector1/2, k1, s1)');
        return $saida;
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
        $carga = $this->pdo->query('SELECT casa, inicio, fim, proximo_dia, concluida_em, totais, ultimo_erro
            FROM carga_historica ORDER BY casa')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($carga as &$c) {
            $c['totais'] = json_decode((string) $c['totais'], true);
        }
        unset($c);
        // Espaço ocupado (tabela + índices), para acompanhar a carga histórica na hospedagem.
        $espaco = [];
        foreach (['proposicoes', 'votacoes_oficiais', 'votos_parlamentares', 'orientacoes_bancadas', 'parlamentares'] as $tabela) {
            $stmt = $this->pdo->prepare('SELECT pg_size_pretty(pg_total_relation_size(to_regclass(?)))');
            $stmt->execute([$tabela]);
            $espaco[$tabela] = $stmt->fetchColumn();
        }
        return Response::json([
            'agora' => $this->relogio->agora()->format('c'),
            'contagens' => $contagens,
            'carga_historica' => $carga,
            'espaco' => $espaco,
            'execucoes' => $execucoes,
        ]);
    }

    private static function texto(string $corpo, int $status = 200): Response
    {
        return new Response($corpo, $status, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
