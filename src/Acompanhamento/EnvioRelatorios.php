<?php

declare(strict_types=1);

namespace BoxCidadania\Acompanhamento;

use BoxCidadania\Mail\Mailer;
use BoxCidadania\Support\Clock;
use BoxCidadania\Support\Log;
use BoxCidadania\Telegram\CanalTelegram;
use PDO;

/**
 * Envio dos relatórios em lotes, chamado de hora em hora por /tarefas/relatorios
 * (workflow .github/workflows/relatorios-email.yml), porque a hospedagem limita o tempo de execução
 * e o volume de SMTP.
 *
 * Cada assinatura ativa, de e-mail confirmado e com ao menos um parlamentar ou proposição, recebe o
 * relatório do último período terminado quando ainda não o recebeu. Relatório diário sem novidade no dia
 * (nenhuma votação dos parlamentares e nada nas proposições) não é enviado. Um envio que falha é tentado de novo na hora seguinte; depois de 3 falhas seguidas
 * o período é pulado. Respeita o máximo de e-mails por hora (RELATORIOS_MAX_POR_HORA).
 *
 * Quem cadastrou um bot do Telegram (src/Telegram/) recebe também por lá, ou só por lá. Basta um canal
 * entregar para o relatório contar como enviado; se o Telegram falha e a pessoa só recebe por ele,
 * o relatório vai por e-mail naquele período.
 */
final class EnvioRelatorios
{
    public const MAX_FALHAS = 3;

    public function __construct(
        private PDO $pdo,
        private Mailer $mailer,
        private Acompanhamento $acompanhamento,
        private Relatorio $relatorio,
        private string $urlBase,
        private Clock $relogio = new Clock(),
        private ?string $arquivoTrava = null,
        private ?RelatorioProposicoes $proposicoes = null,
        private ?CanalTelegram $telegram = null,
    ) {
    }

    /** @return array<string, mixed> resumo da rodada */
    public function rodar(int $segundos = 40, int $maxPorHora = 200): array
    {
        $trava = null;
        if ($this->arquivoTrava !== null) {
            $trava = fopen($this->arquivoTrava, 'c');
            if ($trava === false || !flock($trava, LOCK_EX | LOCK_NB)) {
                return ['ocupado' => true];
            }
        }
        try {
            return $this->lote($segundos, $maxPorHora);
        } finally {
            if ($trava) {
                flock($trava, LOCK_UN);
                fclose($trava);
            }
        }
    }

    /** @return array<string, mixed> */
    private function lote(int $segundos, int $maxPorHora): array
    {
        $inicio = microtime(true);
        $resumo = ['enviados' => 0, 'sem_atividade' => 0, 'falhas' => 0, 'pendentes' => 0, 'limite_hora' => false];
        $disponiveis = max(0, $maxPorHora - $this->enviadosUltimaHora());
        $falhasNaRodada = 0;

        foreach ($this->devidas() as $i => [$assinatura, $periodo]) {
            $parouAntes = $disponiveis <= 0 || $falhasNaRodada >= 3 || microtime(true) - $inicio > $segundos;
            if ($parouAntes) {
                $resumo['pendentes']++;
                $resumo['limite_hora'] = $resumo['limite_hora'] || $disponiveis <= 0;
                continue;
            }
            $uid = (int) $assinatura['usuario_id'];
            $conteudo = $this->conteudo($assinatura, $periodo);
            if ($periodo->frequencia === 'diaria' && !$conteudo['novidade']) {
                $this->registrar($uid, $periodo, 'sem_atividade');
                $this->concluir($uid, $periodo);
                $resumo['sem_atividade']++;
                continue;
            }
            try {
                $this->enviar($uid, (string) $assinatura['email'], $conteudo['assunto'], $conteudo['texto']);
                $this->registrar($uid, $periodo, 'enviado');
                $this->concluir($uid, $periodo);
                $resumo['enviados']++;
                $disponiveis--;
                $falhasNaRodada = 0;
            } catch (\Throwable $e) {
                Log::erro('relatório por e-mail', $e);
                $this->registrar($uid, $periodo, 'falha', $e->getMessage());
                $falhas = (int) $assinatura['falhas_seguidas'] + 1;
                if ($falhas >= self::MAX_FALHAS) {
                    $this->concluir($uid, $periodo); // desiste deste período
                } else {
                    $this->pdo->prepare('UPDATE acompanhamento_assinaturas SET falhas_seguidas = ? WHERE usuario_id = ?')
                        ->execute([$falhas, $uid]);
                }
                $resumo['falhas']++;
                $falhasNaRodada++;
            }
        }
        $resumo['segundos'] = round(microtime(true) - $inicio, 1);
        return $resumo;
    }

    /**
     * Relatório do último período terminado para um usuário, sem enviar (página de prévia e envio de teste).
     * @return array{periodo: Periodo, itens: list<array<string, mixed>>, proposicoes: list<array<string, mixed>>,
     *     novidade: bool, assunto: string, texto: string}
     */
    public function previa(int $usuarioId, string $frequencia): array
    {
        $periodo = Periodo::ultimoConcluido($frequencia, $this->relogio->agora());
        $stmt = $this->pdo->prepare('SELECT id AS usuario_id, uf FROM usuarios WHERE id = ?');
        $stmt->execute([$usuarioId]);
        $usuario = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['usuario_id' => $usuarioId, 'uf' => null];
        return ['periodo' => $periodo] + $this->conteudo($usuario, $periodo);
    }

    /** Envia a prévia para o próprio usuário (para conferir como chega), registrada como 'teste'. */
    public function enviarTeste(int $usuarioId, string $email, string $frequencia): void
    {
        $previa = $this->previa($usuarioId, $frequencia);
        $this->mailer->enviar($email, $previa['assunto'], $previa['texto'], $this->cabecalhosDescadastro($usuarioId));
        $this->registrar($usuarioId, $previa['periodo'], 'teste');
    }

    /**
     * Parlamentares e proposições do usuário no período, com o assunto e o texto do e-mail.
     * @param array<string, mixed> $usuario usuario_id e uf
     * @return array{itens: list<array<string, mixed>>, proposicoes: list<array<string, mixed>>, novidade: bool, assunto: string, texto: string}
     */
    private function conteudo(array $usuario, Periodo $periodo): array
    {
        $uid = (int) $usuario['usuario_id'];
        $itens = $this->relatorio->montar($this->parlamentaresDe($uid), $periodo);
        $proposicoes = $this->proposicoes?->montar(['id' => $uid, 'uf' => $usuario['uf'] ?? null], $periodo) ?? [];
        $bloco = $proposicoes !== [] ? $this->proposicoes->linhas($proposicoes, $periodo) : [];
        return [
            'itens' => $itens,
            'proposicoes' => $proposicoes,
            'novidade' => Relatorio::temAtividade($itens) || RelatorioProposicoes::temNovidade($proposicoes),
            'assunto' => Relatorio::assunto($periodo, $itens !== [] || $proposicoes === [], $proposicoes !== []),
            'texto' => $this->relatorio->texto($itens, $periodo, $this->linkDescadastro($uid), $bloco),
        ];
    }

    public function linkDescadastro(int $usuarioId): string
    {
        return $this->urlBase . '/acompanhar/descadastrar?u=' . $usuarioId . '&t=' . $this->acompanhamento->tokenDescadastro($usuarioId);
    }

    /** Entrega por e-mail e/ou Telegram, conforme a escolha do usuário. Lança a falha se nenhum canal entregou. */
    private function enviar(int $uid, string $email, string $assunto, string $texto): void
    {
        $config = $this->telegram?->configuracao($uid);
        $porTelegram = CanalTelegram::ativo($config);
        $porEmail = !$porTelegram || (bool) $config['receber_email'];
        $entregue = false;
        if ($porTelegram) {
            try {
                $this->telegram->enviar($uid, self::textoTelegram($texto));
                $entregue = true;
            } catch (\Throwable $e) {
                Log::erro('relatório pelo Telegram', $e);
                $this->telegram->registrarFalha($uid, $e);
                $porEmail = true; // não deixa a pessoa sem o relatório: vai por e-mail desta vez
            }
        }
        if ($porEmail) {
            try {
                $this->mailer->enviar($email, $assunto, $texto, $this->cabecalhosDescadastro($uid));
            } catch (\Throwable $e) {
                if (!$entregue) {
                    throw $e; // nenhum canal entregou: tenta de novo na hora seguinte
                }
                Log::erro('relatório por e-mail (já entregue pelo Telegram)', $e);
            }
        }
    }

    /** O mesmo texto do e-mail (que já abre com o título do relatório), sem falar em "e-mail". */
    public static function textoTelegram(string $texto, string $prefixo = ''): string
    {
        return ($prefixo !== '' ? $prefixo . "\n\n" : '') . str_replace('Você recebe este e-mail porque', 'Você recebe esta mensagem porque', $texto);
    }

    /** @return array<string, string> descadastro com um clique pelo próprio programa de e-mail (RFC 8058) */
    private function cabecalhosDescadastro(int $uid): array
    {
        $link = $this->linkDescadastro($uid);
        return ['List-Unsubscribe' => '<' . $link . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
    }

    /** @return list<array{0: array<string, mixed>, 1: Periodo}> */
    private function devidas(): array
    {
        $agora = $this->relogio->agora();
        $linhas = $this->pdo->query("SELECT a.usuario_id, a.frequencia, a.ultimo_periodo_fim, a.falhas_seguidas,
                (a.criado_em AT TIME ZONE 'America/Sao_Paulo')::date AS criado_dia, u.email, u.uf
            FROM acompanhamento_assinaturas a JOIN usuarios u ON u.id = a.usuario_id
            WHERE a.pausado_em IS NULL AND u.email_verificado_em IS NOT NULL
              AND (EXISTS (SELECT 1 FROM acompanhamentos x WHERE x.usuario_id = a.usuario_id)
                OR EXISTS (SELECT 1 FROM acompanhamentos_proposicoes y WHERE y.usuario_id = a.usuario_id))
            ORDER BY a.usuario_id")->fetchAll(PDO::FETCH_ASSOC);
        $devidas = [];
        foreach ($linhas as $a) {
            $periodo = Periodo::ultimoConcluido((string) $a['frequencia'], $agora);
            $fim = $periodo->fim->format('Y-m-d');
            // Só períodos que terminaram depois da inscrição: quem se inscreve hoje no diário recebe amanhã.
            if ($fim < $a['criado_dia'] || ($a['ultimo_periodo_fim'] !== null && $a['ultimo_periodo_fim'] >= $fim)) {
                continue;
            }
            $devidas[] = [$a, $periodo];
        }
        return $devidas;
    }

    /** @return list<array<string, mixed>> */
    private function parlamentaresDe(int $uid): array
    {
        $stmt = $this->pdo->prepare('SELECT p.* FROM acompanhamentos a
            JOIN parlamentares p ON p.casa = a.casa AND p.id = a.parlamentar_id
            WHERE a.usuario_id = ? ORDER BY p.casa DESC, p.nome');
        $stmt->execute([$uid]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function enviadosUltimaHora(): int
    {
        $stmt = $this->pdo->prepare("SELECT count(*) FROM acompanhamento_envios
            WHERE situacao IN ('enviado', 'teste') AND criado_em > ?");
        $stmt->execute([$this->relogio->agora()->modify('-1 hour')->format(DATE_ATOM)]);
        return (int) $stmt->fetchColumn();
    }

    private function registrar(int $uid, Periodo $periodo, string $situacao, ?string $erro = null): void
    {
        $this->pdo->prepare('INSERT INTO acompanhamento_envios (usuario_id, frequencia, periodo_inicio, periodo_fim, situacao, erro, criado_em)
            VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$uid, $periodo->frequencia, $periodo->inicio->format('Y-m-d'),
            $periodo->fim->format('Y-m-d'), $situacao, $erro === null ? null : mb_substr($erro, 0, 500), $this->relogio->agora()->format(DATE_ATOM)]);
    }

    private function concluir(int $uid, Periodo $periodo): void
    {
        $this->pdo->prepare('UPDATE acompanhamento_assinaturas SET ultimo_periodo_fim = ?, falhas_seguidas = 0 WHERE usuario_id = ?')
            ->execute([$periodo->fim->format('Y-m-d'), $uid]);
    }
}
