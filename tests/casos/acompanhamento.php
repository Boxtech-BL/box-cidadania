<?php

declare(strict_types=1);

use BoxCidadania\Acompanhamento\Acompanhamento;
use BoxCidadania\Acompanhamento\EnvioRelatorios;
use BoxCidadania\Acompanhamento\Periodo;
use BoxCidadania\Acompanhamento\Relatorio;
use BoxCidadania\App;
use BoxCidadania\Http\Request;
use BoxCidadania\Http\Sessao;
use BoxCidadania\Mail\LogMailer;
use BoxCidadania\Support\Pseudonimo;

/**
 * Cenário: deputada 7001 (PT-PE) e colegas de partido 7002 e 7003, senador 8001 (PL-PE).
 * Votações nominais da Câmara em 08/12 (2) e 10/12/2026; nenhuma em 14/12.
 * @return array<string, int> ids das votações
 */
function cenarioAcompanhamento(PDO $pdo): array
{
    $pdo->exec("INSERT INTO parlamentares (id, casa, nome, partido, uf, em_exercicio) VALUES
        (7001, 'camara', 'Ana Acompanhada', 'PT', 'PE', true),
        (7002, 'camara', 'Bruno Colega', 'PT', 'PE', true),
        (7003, 'camara', 'Carla Colega', 'PT', 'SP', true),
        (7004, 'camara', 'Davi Outro', 'PL', 'PE', true),
        (8001, 'senado', 'Sérgio Senador', 'PL', 'PE', true)");
    $pdo->exec("INSERT INTO parlamentares_exercicios (casa, parlamentar_id, inicio, fim) VALUES ('camara', 7001, '2023-02-01', NULL)");
    $prop = (int) $pdo->query("INSERT INTO proposicoes (casa, id_externo, tipo, numero, ano, ementa)
        VALUES ('camara', 880001, 'PL', 123, 2026, 'Dispõe sobre o acompanhamento de teste') RETURNING id")->fetchColumn();
    $prop2 = (int) $pdo->query("INSERT INTO proposicoes (casa, id_externo, tipo, numero, ano, ementa)
        VALUES ('camara', 880002, 'PEC', 9, 2025, 'Altera a Constituição') RETURNING id")->fetchColumn();
    $v = [];
    foreach ([['a', $prop, '2026-12-08 15:00-03', 'Texto-base'], ['b', $prop, '2026-12-08 18:00-03', 'Destaque 1'],
              ['c', $prop2, '2026-12-10 20:00-03', 'Primeiro turno']] as [$k, $pid, $data, $desc]) {
        $stmt = $pdo->prepare("INSERT INTO votacoes_oficiais (casa, id_externo, proposicao_id, data, descricao, resultado, nominal)
            VALUES ('camara', ?, ?, ?, ?, 'aprovada', true) RETURNING id");
        $stmt->execute(['ac-' . $k, $pid, $data, $desc]);
        $v[$k] = (int) $stmt->fetchColumn();
    }
    $votos = [
        // a: Ana sim com o partido; b: Ana não, partido sim; c: Ana ausente.
        [$v['a'], 7001, 'sim'], [$v['a'], 7002, 'sim'], [$v['a'], 7003, 'sim'], [$v['a'], 7004, 'nao'],
        [$v['b'], 7001, 'nao'], [$v['b'], 7002, 'sim'], [$v['b'], 7003, 'sim'], [$v['b'], 7004, 'sim'],
        [$v['c'], 7002, 'sim'], [$v['c'], 7003, 'nao'], [$v['c'], 7004, 'sim'],
    ];
    $stmt = $pdo->prepare("INSERT INTO votos_parlamentares (votacao_id, casa, parlamentar_id, voto) VALUES (?, 'camara', ?, ?)");
    foreach ($votos as $linha) {
        $stmt->execute($linha);
    }
    return $v;
}

/** @return array{0: EnvioRelatorios, 1: Acompanhamento, 2: LogMailer, 3: RelogioFixo} */
function montarEnvio(PDO $pdo, string $agora): array
{
    $relogio = new RelogioFixo(new DateTimeImmutable($agora));
    $mailer = new LogMailer();
    $acomp = new Acompanhamento($pdo, new Pseudonimo(str_repeat('chave-de-teste-', 4)), $relogio);
    $url = 'https://exemplo.test/cidadania';
    return [new EnvioRelatorios($pdo, $mailer, $acomp, new Relatorio($pdo, $url), $url, $relogio), $acomp, $mailer, $relogio];
}

function usuarioVerificado(PDO $pdo, string $email, string $criadoEm = '2026-12-01 10:00'): int
{
    $stmt = $pdo->prepare("INSERT INTO usuarios (email, senha_hash, uf, email_verificado_em, termos_versao, termos_aceitos_em, criado_em)
        VALUES (?, 'x', 'PE', ?, 'termos-v1', ?, ?) RETURNING id");
    $stmt->execute([$email, $criadoEm, $criadoEm, $criadoEm]);
    return (int) $stmt->fetchColumn();
}

Testes::add('acompanhamento: períodos diário, semanal e mensal', function () {
    $seg = new DateTimeImmutable('2026-12-14 09:00');
    $p = Periodo::ultimoConcluido('diaria', $seg);
    igual(['2026-12-13', '2026-12-13'], [$p->inicio->format('Y-m-d'), $p->fim->format('Y-m-d')]);
    $p = Periodo::ultimoConcluido('semanal', $seg);
    igual(['2026-12-07', '2026-12-13'], [$p->inicio->format('Y-m-d'), $p->fim->format('Y-m-d')], 'segunda: semana anterior');
    $p = Periodo::ultimoConcluido('semanal', new DateTimeImmutable('2026-12-13 23:00'));
    igual(['2026-11-30', '2026-12-06'], [$p->inicio->format('Y-m-d'), $p->fim->format('Y-m-d')], 'domingo: semana ainda não acabou');
    $p = Periodo::ultimoConcluido('mensal', new DateTimeImmutable('2026-03-31 09:00'));
    igual(['2026-02-01', '2026-02-28'], [$p->inicio->format('Y-m-d'), $p->fim->format('Y-m-d')]);
    igual('fevereiro de 2026', $p->descricao());
    igual('de 07/12 a 13/12/2026', Periodo::ultimoConcluido('semanal', $seg)->descricao());
});

Testes::add('acompanhamento: relatório com votos, ausência, presença e maioria do partido', function (PDO $pdo) {
    $v = cenarioAcompanhamento($pdo);
    $p = $pdo->query("SELECT * FROM parlamentares WHERE casa = 'camara' AND id = 7001")->fetch();
    $periodo = Periodo::ultimoConcluido('semanal', new DateTimeImmutable('2026-12-14 09:00'));
    $r = (new Relatorio($pdo, 'https://exemplo.test/cidadania'))->doParlamentar($p, $periodo);
    igual(3, $r['total']);
    igual(2, $r['presentes']);
    igual(1, $r['ausencias']);
    igual(1, $r['com_partido']);
    igual(1, $r['contra_partido']);
    igual(2, $r['proposicoes']);
    igual([null, 'nao', 'sim'], [$r['votacoes'][2]['voto'], $r['votacoes'][1]['voto'], $r['votacoes'][0]['voto']]);
    igual('ausente', $r['votacoes'][2]['registro']);
    igual(null, $r['votacoes'][2]['com_partido'], 'ausente não conta na comparação com o partido');

    $texto = (new Relatorio($pdo, 'https://exemplo.test/cidadania'))->texto([$r], $periodo, 'https://exemplo.test/sair');
    afirmar(str_contains($texto, 'ANA ACOMPANHADA (PT-PE) - Deputado(a) federal'), $texto);
    afirmar(str_contains($texto, 'Presença: 2 de 3 votações nominais (67%); 1 ausência.'), $texto);
    afirmar(str_contains($texto, 'Votou como a maioria do partido em 1 de 2 votações (diferente em 1).'), $texto);
    afirmar(str_contains($texto, '08/12 - Destaque 1: Não (votação aprovada) [maioria do PT: Sim]'), $texto);
    afirmar(str_contains($texto, '10/12 - Primeiro turno: Ausente'), $texto);
    afirmar(str_contains($texto, 'PEC 9/2025 - Altera a Constituição'), $texto);
    afirmar(str_contains($texto, 'Pausar ou descadastrar: https://exemplo.test/sair'), $texto);

    // Fora de exercício na data: a votação não conta como ausência.
    $pdo->exec("UPDATE parlamentares_exercicios SET fim = '2026-12-09' WHERE parlamentar_id = 7001");
    $r = (new Relatorio($pdo, 'x'))->doParlamentar($p, $periodo);
    igual([2, 0], [$r['total'], $r['ausencias']]);

    // Senador sem votação no período.
    $s = $pdo->query("SELECT * FROM parlamentares WHERE casa = 'senado' AND id = 8001")->fetch();
    igual(0, (new Relatorio($pdo, 'x'))->doParlamentar($s, $periodo)['total']);
});

Testes::add('acompanhamento: envio em lote, sem repetir, diário só com votação, pausa e e-mail não confirmado', function (PDO $pdo) {
    cenarioAcompanhamento($pdo);
    [$envio, $acomp, $mailer] = montarEnvio($pdo, '2026-12-14 09:30');
    $semanal = usuarioVerificado($pdo, 'semanal@exemplo.com');
    $diario = usuarioVerificado($pdo, 'diario@exemplo.com');
    $pausado = usuarioVerificado($pdo, 'pausado@exemplo.com');
    $naoConfirmado = usuarioVerificado($pdo, 'nao@exemplo.com');
    $pdo->exec("UPDATE usuarios SET email_verificado_em = NULL WHERE id = {$naoConfirmado}");
    foreach ([$semanal, $diario, $pausado, $naoConfirmado] as $uid) {
        $acomp->adicionar($uid, 'camara', 7001);
    }
    $acomp->adicionar($semanal, 'senado', 8001);
    $acomp->definirFrequencia($diario, 'diaria');
    $acomp->pausar($pausado);
    // As assinaturas foram criadas "hoje" pelo relógio: recuam para valer a semana anterior.
    $pdo->exec("UPDATE acompanhamento_assinaturas SET criado_em = '2026-12-01 10:00-03'");

    $r = $envio->rodar(30, 100);
    igual(1, $r['enviados'], json_encode($r));
    igual(1, $r['sem_atividade'], 'domingo 13/12 sem votação: diário não sai');
    igual(1, count($mailer->enviados));
    $email = $mailer->enviados[0];
    igual('semanal@exemplo.com', $email['para']);
    igual('Seus parlamentares: relatório semanal (de 07/12 a 13/12/2026)', $email['assunto']);
    afirmar(str_contains($email['texto'], 'SÉRGIO SENADOR (PL-PE) - Senador(a)'));
    afirmar(str_contains($email['texto'], 'Nenhuma votação nominal no plenário do Senado'));
    $link = 'https://exemplo.test/cidadania/acompanhar/descadastrar?u=' . $semanal . '&t=' . $acomp->tokenDescadastro($semanal);
    igual('<' . $link . '>', $email['cabecalhos']['List-Unsubscribe']);
    igual('List-Unsubscribe=One-Click', $email['cabecalhos']['List-Unsubscribe-Post']);

    // Nova rodada na mesma semana: nada a enviar.
    igual(0, $envio->rodar(30, 100)['enviados']);
    igual(1, count($mailer->enviados));

    // Diário no dia seguinte a uma votação.
    [$envio2, , $mailer2] = montarEnvio($pdo, '2026-12-11 09:30');
    $pdo->exec("UPDATE acompanhamento_assinaturas SET ultimo_periodo_fim = NULL WHERE usuario_id = {$diario}");
    $r = $envio2->rodar(30, 100);
    igual(['para' => 'diario@exemplo.com', 'assunto' => 'Seus parlamentares: relatório diário (10/12/2026)'],
        ['para' => $mailer2->enviados[0]['para'], 'assunto' => $mailer2->enviados[0]['assunto']]);
    afirmar(str_contains($mailer2->enviados[0]['texto'], 'Presença: 0 de 1 votações nominais'));

    // Retomar não manda o período que passou durante a pausa.
    $acomp->retomar($pausado);
    igual(0, $envio->rodar(30, 100)['enviados']);
});

Testes::add('acompanhamento: inscrição nova espera o próximo período e o limite por hora segura o resto', function (PDO $pdo) {
    cenarioAcompanhamento($pdo);
    [$envio, $acomp, $mailer] = montarEnvio($pdo, '2026-12-14 09:30');
    $novo = usuarioVerificado($pdo, 'novo@exemplo.com');
    $acomp->adicionar($novo, 'camara', 7001);
    $acomp->definirFrequencia($novo, 'diaria');
    igual(0, $envio->rodar(30, 100)['enviados'] + $envio->rodar(30, 100)['sem_atividade'], 'inscrito hoje: nada de ontem');

    foreach (['a', 'b', 'c'] as $n) {
        $uid = usuarioVerificado($pdo, "lote{$n}@exemplo.com");
        $acomp->adicionar($uid, 'camara', 7001);
    }
    $pdo->exec("UPDATE acompanhamento_assinaturas SET criado_em = '2026-12-01 10:00-03'");
    $pdo->exec("UPDATE acompanhamento_assinaturas SET criado_em = now() WHERE usuario_id = {$novo}");
    $r = $envio->rodar(30, 2);
    igual([2, 1, true], [$r['enviados'], $r['pendentes'], $r['limite_hora']], json_encode($r));
    $r = $envio->rodar(30, 2);
    igual([0, 1, true], [$r['enviados'], $r['pendentes'], $r['limite_hora']], 'mesma hora: limite atingido');
});

Testes::add('acompanhamento: falha do SMTP tenta de novo e desiste do período na terceira', function (PDO $pdo) {
    cenarioAcompanhamento($pdo);
    [$envio, $acomp, $mailer] = montarEnvio($pdo, '2026-12-14 09:30');
    $uid = usuarioVerificado($pdo, 'falha@exemplo.com');
    $acomp->adicionar($uid, 'camara', 7001);
    $pdo->exec("UPDATE acompanhamento_assinaturas SET criado_em = '2026-12-01 10:00-03'");
    $mailer->falhar = new RuntimeException('SMTP fora do ar');
    igual(1, $envio->rodar(30, 100)['falhas']);
    igual(1, $envio->rodar(30, 100)['falhas']);
    igual(null, $acomp->assinatura($uid)['ultimo_periodo_fim'], 'ainda vai tentar');
    igual(1, $envio->rodar(30, 100)['falhas']);
    igual('2026-12-13', $acomp->assinatura($uid)['ultimo_periodo_fim'], 'desistiu do período');
    igual(0, $envio->rodar(30, 100)['falhas']);
    igual(3, (int) $pdo->query("SELECT count(*) FROM acompanhamento_envios WHERE situacao = 'falha'")->fetchColumn());
});

Testes::add('acompanhamento: páginas, limite de 10, descadastro e pausa pelo link do e-mail', function (PDO $pdo) {
    cenarioAcompanhamento($pdo);
    $app = new App($pdo, new Sessao(false), new LogMailer());
    igual('/cidadania/entrar', $app->atender(new Request('GET', '/acompanhar'))->cabecalhos['Location'] ?? null);
    $id = $app->auth->cadastrar(dadosCadastro(), '10.0.0.1');
    $csrf = csrfDe($app->atender(new Request('GET', '/entrar'))->corpo);
    $app->atender(new Request('POST', '/entrar', [], ['email' => 'maria@exemplo.com', 'senha' => 'senha-segura-1', '_csrf' => $csrf]));

    $pagina = $app->atender(new Request('GET', '/acompanhar'));
    igual(200, $pagina->status);
    afirmar(str_contains($pagina->corpo, 'Acompanhar meu Deputado ou Senador'));
    afirmar(str_contains($pagina->corpo, 'Ana Acompanhada') && str_contains($pagina->corpo, 'Sérgio Senador'), 'lista o estado do usuário');
    afirmar(str_contains($pagina->corpo, 'confirmar o seu e-mail'));
    $csrf = csrfDe($pagina->corpo);

    igual(419, $app->atender(new Request('POST', '/acompanhar/adicionar', [], ['casa' => 'camara', 'id' => '7001']))->status);
    $r = $app->atender(new Request('POST', '/acompanhar/adicionar', [], ['casa' => 'camara', 'id' => '7001', 'voltar' => 'parlamentar', '_csrf' => $csrf]));
    igual('/cidadania/parlamentar?casa=camara&id=7001', $r->cabecalhos['Location']);
    $app->atender(new Request('POST', '/acompanhar/frequencia', [], ['frequencia' => 'mensal', '_csrf' => $csrf]));
    $pagina = $app->atender(new Request('GET', '/acompanhar', ['nome' => 'senad']));
    afirmar(str_contains($pagina->corpo, '(1 de 10)'));
    afirmar(str_contains($pagina->corpo, 'value="mensal" checked'));
    afirmar(str_contains($pagina->corpo, 'Sérgio Senador') && !str_contains($pagina->corpo, 'Davi Outro'), 'busca por nome sem acento');

    $previa = $app->atender(new Request('GET', '/acompanhar/previa'));
    afirmar(str_contains($previa->corpo, 'ANA ACOMPANHADA'), 'prévia do relatório');

    // Máximo de 10.
    $pdo->exec("INSERT INTO parlamentares (id, casa, nome, uf) SELECT 9000 + g, 'camara', 'Extra ' || g, 'PE' FROM generate_series(1, 10) g");
    for ($i = 1; $i <= 10; $i++) {
        $app->atender(new Request('POST', '/acompanhar/adicionar', [], ['casa' => 'camara', 'id' => (string) (9000 + $i), '_csrf' => $csrf]));
    }
    igual(10, (int) $pdo->query("SELECT count(*) FROM acompanhamentos WHERE usuario_id = {$id}")->fetchColumn());
    afirmar(str_contains($app->atender(new Request('GET', '/acompanhar'))->corpo, 'o máximo'));

    // Link do e-mail: código errado, página com dois botões, pausa e descadastro (sem login).
    $acomp = new Acompanhamento($pdo, new Pseudonimo(str_repeat('chave-de-teste-', 4)));
    $t = $acomp->tokenDescadastro($id);
    $anonimo = new App($pdo, new Sessao(false), new LogMailer());
    igual(404, $anonimo->atender(new Request('GET', '/acompanhar/descadastrar', ['u' => (string) $id, 't' => str_repeat('0', 64)]))->status);
    $tela = $anonimo->atender(new Request('GET', '/acompanhar/descadastrar', ['u' => (string) $id, 't' => $t]));
    afirmar(str_contains($tela->corpo, 'Descadastrar') && str_contains($tela->corpo, 'Só pausar'));
    igual(10, (int) $pdo->query("SELECT count(*) FROM acompanhamentos WHERE usuario_id = {$id}")->fetchColumn(), 'GET não muda nada');

    $anonimo->atender(new Request('POST', '/acompanhar/descadastrar', [], ['u' => (string) $id, 't' => $t, 'acao' => 'pausar']));
    afirmar($acomp->assinatura($id)['pausado_em'] !== null);
    afirmar(str_contains($app->atender(new Request('GET', '/acompanhar'))->corpo, 'Retomar os relatórios'));

    // Botão do Gmail/Outlook: POST no endereço do List-Unsubscribe.
    $feito = $anonimo->atender(new Request('POST', '/acompanhar/descadastrar', ['u' => (string) $id, 't' => $t], ['List-Unsubscribe' => 'One-Click']));
    igual(200, $feito->status);
    afirmar(str_contains($feito->corpo, 'não vai mais receber'));
    igual(null, $acomp->assinatura($id));
    igual(0, (int) $pdo->query("SELECT count(*) FROM acompanhamentos WHERE usuario_id = {$id}")->fetchColumn());
});

Testes::add('acompanhamento: excluir a conta apaga a lista', function (PDO $pdo) {
    cenarioAcompanhamento($pdo);
    [$auth] = montarAuth($pdo);
    $id = $auth->cadastrar(dadosCadastro(), '10.0.0.9');
    [, $acomp] = montarEnvio($pdo, '2026-12-14 09:30');
    $acomp->adicionar($id, 'camara', 7001);
    $auth->excluirConta($id);
    igual(0, (int) $pdo->query('SELECT count(*) FROM acompanhamento_assinaturas')->fetchColumn());
});

Testes::add('acompanhamento: /tarefas/relatorios exige a chave e devolve o resumo do lote', function (PDO $pdo) {
    $app = appTarefas($pdo, CHAVE_TESTE);
    igual(403, $app->atender(new Request('POST', '/tarefas/relatorios'))->status);
    $r = $app->atender(new Request('POST', '/tarefas/relatorios', ['segundos' => '20'], [], '1.1.1.1', ['x-cron-chave' => CHAVE_TESTE]));
    igual(200, $r->status, $r->corpo);
    $dados = json_decode($r->corpo, true);
    igual([0, 0, 0], [$dados['enviados'], $dados['pendentes'], $dados['falhas']], $r->corpo);
});
