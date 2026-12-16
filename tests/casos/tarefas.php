<?php

declare(strict_types=1);

use BoxCidadania\App;
use BoxCidadania\Coleta\Senado\SenadoFonte;
use BoxCidadania\Http\Request;
use BoxCidadania\Http\Sessao;
use BoxCidadania\Mail\LogMailer;
use BoxCidadania\Support\Env;

const CHAVE_TESTE = 'chave-do-agendador-de-teste-0123456789';

function appTarefas(PDO $pdo, ?string $chave): App
{
    Env::definir('CRON_CHAVE', $chave ?? '');
    $fontes = fn () => ['senado' => new SenadoFonte(new ClienteFixture(['senado'], ['#/plenario/agenda/dia/\d{8}\.json$#' => ['AgendaPlenario' => ['Metadados' => []]]]))];
    try {
        return new App($pdo, new Sessao(false), new LogMailer(), relogioEm('2026-11-24 15:30'), $fontes);
    } finally {
        Env::definir('CRON_CHAVE', '');
    }
}

Testes::add('tarefas: sem chave no .env os endereços não existem; chave errada é recusada', function (PDO $pdo) {
    igual(404, appTarefas($pdo, null)->atender(new Request('POST', '/tarefas/coletar'))->status);
    igual(404, appTarefas($pdo, 'curta')->atender(new Request('GET', '/tarefas/status', ['chave' => 'curta']))->status, 'chave com menos de 32');
    $app = appTarefas($pdo, CHAVE_TESTE);
    igual(403, $app->atender(new Request('POST', '/tarefas/coletar'))->status, 'sem chave');
    igual(403, $app->atender(new Request('POST', '/tarefas/coletar', [], [], '1.1.1.1', ['x-cron-chave' => CHAVE_TESTE . 'x']))->status);
    igual(422, $app->atender(new Request('POST', '/tarefas/coletar', ['casa' => 'stf'], [], '1.1.1.1', ['x-cron-chave' => CHAVE_TESTE]))->status);
    igual(0, (int) $pdo->query('SELECT count(*) FROM coleta_execucoes')->fetchColumn(), 'nada rodou');
});

Testes::add('tarefas: coletar pelo endereço grava a execução e o status mostra as contagens', function (PDO $pdo) {
    $app = appTarefas($pdo, CHAVE_TESTE);
    $cab = ['x-cron-chave' => CHAVE_TESTE];

    // 15h30 de terça sem sessão marcada: só os parlamentares (tabela vazia) rodam, e com eles a presença.
    // O Senado manda o cadastro completo na lista, então não sobra cadastro individual a buscar.
    $r = $app->atender(new Request('POST', '/tarefas/coletar', [], [], '1.1.1.1', $cab));
    igual(200, $r->status, $r->corpo);
    afirmar(str_contains($r->corpo, 'senado parlamentares:'), $r->corpo);
    afirmar(str_contains($r->corpo, 'senado presenca:'), $r->corpo);
    afirmar(!str_contains($r->corpo, 'senado cadastro'), $r->corpo);
    afirmar(!str_contains($r->corpo, 'senado pauta'), 'pauta fora do horário');

    $r = $app->atender(new Request('POST', '/tarefas/coletar', ['forcar' => '1', 'so' => 'pauta', 'chave' => CHAVE_TESTE]));
    igual(200, $r->status, $r->corpo);
    afirmar(str_contains($r->corpo, 'senado pauta:'), $r->corpo);
    afirmar(str_contains($r->corpo, 'estatisticas: {'), 'estatísticas recalculadas no fim da coleta: ' . $r->corpo);
    afirmar((bool) $pdo->query('SELECT 1 FROM estat_atualizacao')->fetchColumn());

    $status = $app->atender(new Request('GET', '/tarefas/status', [], [], '1.1.1.1', $cab));
    igual(200, $status->status);
    $dados = json_decode($status->corpo, true);
    afirmar(($dados['contagens']['parlamentares']['senado'] ?? 0) > 0, $status->corpo);
    // A tramitação roda na primeira chamada porque os vetos do Senado ainda não foram lidos (fixture vazia).
    igual(['pauta', 'tramitacao', 'presenca', 'parlamentares'], array_column($dados['execucoes'], 'tipo'));
    igual(true, $dados['execucoes'][0]['sucesso']);
    afirmar(is_array($dados['execucoes'][0]['resumo']));
});

Testes::add('tarefas: limpeza pelo endereço', function (PDO $pdo) {
    $r = appTarefas($pdo, CHAVE_TESTE)->atender(new Request('POST', '/tarefas/limpeza', [], [], '1.1.1.1', ['x-cron-chave' => CHAVE_TESTE]));
    igual(200, $r->status, $r->corpo);
    afirmar(str_contains($r->corpo, 'limpeza:'), $r->corpo);
});

Testes::add('tarefas: diagnóstico do SMTP e busca de erro pelo código, com e-mails mascarados', function (PDO $pdo) {
    $app = appTarefas($pdo, CHAVE_TESTE);
    $cab = ['x-cron-chave' => CHAVE_TESTE];
    igual(403, $app->atender(new Request('GET', '/tarefas/smtp'))->status);
    $r = $app->atender(new Request('GET', '/tarefas/smtp', [], [], '1.1.1.1', $cab));
    igual(200, $r->status);
    afirmar(str_contains($r->corpo, 'MAIL_DRIVER=log'), $r->corpo);

    $codigo = \BoxCidadania\Support\Log::erro('teste de busca', new RuntimeException('RCPT recusado para maria.silva@exemplo.com'));
    $r = $app->atender(new Request('GET', '/tarefas/erro', ['codigo' => $codigo], [], '1.1.1.1', $cab));
    afirmar(str_contains($r->corpo, "erro {$codigo}: teste de busca"), $r->corpo);
    afirmar(str_contains($r->corpo, 'm***@exemplo.com') && !str_contains($r->corpo, 'maria.silva'), $r->corpo);
    afirmar(str_contains($app->atender(new Request('GET', '/tarefas/erro', ['codigo' => '../etc'], [], '1.1.1.1', $cab))->corpo, 'não encontrado'));
});

Testes::add('smtp: a porta decide entre SSL direto e STARTTLS', function () {
    igual('tls', \BoxCidadania\Mail\SmtpMailer::criptografiaDaPorta(587, 'ssl'), '587 com ssl no .env');
    igual('ssl', \BoxCidadania\Mail\SmtpMailer::criptografiaDaPorta(465, 'tls'));
    igual('tls', \BoxCidadania\Mail\SmtpMailer::criptografiaDaPorta(2525, 'tls'));
});
