<?php

declare(strict_types=1);

use BoxCidadania\Acompanhamento\Acompanhamento;
use BoxCidadania\Acompanhamento\EnvioRelatorios;
use BoxCidadania\Acompanhamento\Periodo;
use BoxCidadania\Acompanhamento\Relatorio;
use BoxCidadania\Acompanhamento\RelatorioProposicoes;
use BoxCidadania\App;
use BoxCidadania\Http\Request;
use BoxCidadania\Http\Sessao;
use BoxCidadania\Mail\LogMailer;
use BoxCidadania\Support\Pseudonimo;
use BoxCidadania\Votacao\VotacaoService;

/**
 * Em cima do cenário de tests/casos/acompanhamento.php:
 *   PL 123/2026: votações em 08/12, movimentação em 11/12, veto total enviado em 09/12, fora da pauta (sessão passada)
 *                e 3 votos na consulta antes da sessão (2 a favor, 1 contra);
 *   PEC 9/2025:  votação em 10/12 e incluída em 12/12 na pauta da sessão de 16/12 (consulta aberta).
 * @return array{pl: int, pec: int}
 */
function cenarioProposicoes(PDO $pdo): array
{
    cenarioAcompanhamento($pdo);
    $pl = (int) $pdo->query("SELECT id FROM proposicoes WHERE id_externo = 880001")->fetchColumn();
    $pec = (int) $pdo->query("SELECT id FROM proposicoes WHERE id_externo = 880002")->fetchColumn();
    $pdo->exec("UPDATE votacoes_oficiais SET votos_sim = 300, votos_nao = 120, abstencoes = 3 WHERE id_externo = 'ac-a'");
    $pdo->exec("UPDATE proposicoes SET situacao_tramitacao = 'Aguardando Parecer do Relator', ultima_movimentacao_em = '2026-12-11 14:00-03'
        WHERE id = {$pl}");
    $pdo->exec("INSERT INTO vetos (id, identificacao, total, ementa, data_apresentacao, proposicao_id)
        VALUES (77001, 'VET 40/2026', true, 'Veto total ao PL 123/2026', '2026-12-09', {$pl})");
    $pdo->exec("INSERT INTO pauta_itens (casa, evento_id, data_sessao, proposicao_id, situacao_item, visto_primeiro_em)
        VALUES ('camara', 'ev-16', '2026-12-16 14:00-03', {$pec}, 'novo', '2026-12-12 10:00-03')");
    foreach (['a' => 'a_favor', 'b' => 'a_favor', 'c' => 'contra'] as $quem => $voto) {
        $pdo->prepare("INSERT INTO votos_cidadania (pseudonimo_usuario, proposicao_id, voto, uf, criado_em) VALUES (?, ?, ?, 'PE', '2026-12-05 10:00-03')")
            ->execute([str_pad($quem, 64, $quem), $pl, $voto]);
    }
    return ['pl' => $pl, 'pec' => $pec];
}

/** @return array{0: EnvioRelatorios, 1: Acompanhamento, 2: LogMailer, 3: RelatorioProposicoes, 4: VotacaoService} */
function montarEnvioProposicoes(PDO $pdo, string $agora): array
{
    $relogio = new RelogioFixo(new DateTimeImmutable($agora));
    $pseudo = new Pseudonimo(str_repeat('chave-de-teste-', 4));
    $mailer = new LogMailer();
    $acomp = new Acompanhamento($pdo, $pseudo, $relogio);
    $url = 'https://exemplo.test/cidadania';
    $votacao = new VotacaoService($pdo, $pseudo, $relogio, 2);
    $rp = new RelatorioProposicoes($pdo, $votacao, $url, $relogio);
    return [new EnvioRelatorios($pdo, $mailer, $acomp, new Relatorio($pdo, $url), $url, $relogio, null, $rp), $acomp, $mailer, $rp, $votacao];
}

Testes::add('acompanhar proposição: novidades da semana, situação e consulta depois do voto', function (PDO $pdo) {
    $ids = cenarioProposicoes($pdo);
    [, , , $rp] = montarEnvioProposicoes($pdo, '2026-12-14 09:30');
    $uid = usuarioVerificado($pdo, 'prop@exemplo.com');
    $periodo = Periodo::ultimoConcluido('semanal', new DateTimeImmutable('2026-12-14 09:30'));
    igual(false, $rp->daProposicao(['id' => $uid, 'uf' => 'PE'], $ids['pl'], $periodo)['consulta']['visivel'], 'sessão passada, mas sem voto: sem resultado');
    // Voto depois da sessão (fora do período): entra no total, mas não na comparação com o plenário.
    $pdo->prepare("INSERT INTO votos_cidadania (pseudonimo_usuario, proposicao_id, voto, uf, criado_em, depois_da_sessao) VALUES (?, ?, 'contra', 'PE', '2026-12-14 08:00-03', true)")
        ->execute([(new Pseudonimo(str_repeat('chave-de-teste-', 4)))->usuario($uid), $ids['pl']]);
    $item = $rp->daProposicao(['id' => $uid, 'uf' => 'PE'], $ids['pl'], $periodo);
    igual(4, count($item['novidades']), json_encode($item['novidades']));
    afirmar($item['consulta']['visivel']);

    $texto = implode("\n", $rp->linhas([$item], $periodo));
    afirmar(str_contains($texto, 'PL 123/2026 (Câmara) - Dispõe sobre o acompanhamento de teste'), $texto);
    afirmar(str_contains($texto, 'Situação: Aguardando Parecer do Relator; última movimentação em 11/12/2026.'), $texto);
    afirmar(str_contains($texto, '- 08/12: votação no plenário (Texto-base): aprovada - Sim 300, Não 120, Abstenção 3.'), $texto);
    afirmar(str_contains($texto, '- 09/12: o Presidente da República enviou o veto total (VET 40/2026) ao Congresso.'), $texto);
    afirmar(str_contains($texto, '- 11/12: movimentação na tramitação (situação: Aguardando Parecer do Relator).'), $texto);
    afirmar(strpos($texto, '08/12: votação') < strpos($texto, '09/12: o Presidente') && strpos($texto, '- 09/12') < strpos($texto, '- 11/12'), 'em ordem de data');
    afirmar(str_contains($texto, 'Consulta do app: seu voto foi contra.'), $texto);
    afirmar(str_contains($texto, 'Brasil: 50% a favor, 50% contra, 0% abstenção (4 participantes).'), $texto);
    afirmar(str_contains($texto, 'A maioria do app (votos de antes da sessão) foi a favor e o plenário aprovou: mesmo resultado.'), $texto);
    afirmar(!str_contains($texto, 'votos novos'), 'os votos são de antes do período');

    // Semana seguinte: nada novo.
    $outra = Periodo::ultimoConcluido('semanal', new DateTimeImmutable('2026-12-21 09:30'));
    $item = $rp->daProposicao(['id' => $uid, 'uf' => 'PE'], $ids['pl'], $outra);
    igual([], $item['novidades']);
    afirmar(str_contains(implode("\n", $rp->linhas([$item], $outra)), 'Sem novidades no período.'));
});

Testes::add('acompanhar proposição: consulta aberta só mostra o resultado depois do voto', function (PDO $pdo) {
    $ids = cenarioProposicoes($pdo);
    [, , , $rp] = montarEnvioProposicoes($pdo, '2026-12-14 09:30');
    $uid = usuarioVerificado($pdo, 'prop@exemplo.com');
    $periodo = Periodo::ultimoConcluido('semanal', new DateTimeImmutable('2026-12-14 09:30'));
    $item = $rp->daProposicao(['id' => $uid, 'uf' => 'PE'], $ids['pec'], $periodo);
    igual(false, $item['consulta']['visivel']);
    $texto = implode("\n", $rp->linhas([$item], $periodo));
    afirmar(str_contains($texto, '- 12/12: incluída na pauta do plenário da sessão de 16/12 às 14h00.'), $texto);
    afirmar(str_contains($texto, 'Na pauta do plenário da sessão de 16/12 às 14h00.'), $texto);
    afirmar(str_contains($texto, 'Consulta do app: você ainda não votou.'), $texto);
    afirmar(str_contains($texto, 'Votar: https://exemplo.test/cidadania/proposicao?id=' . $ids['pec'] . '#votar'), $texto);
    afirmar(!str_contains($texto, 'Brasil:'), 'sem resultado antes do voto');

    votar($pdo, new Pseudonimo(str_repeat('chave-de-teste-', 4)), $uid, $ids['pec'], 'contra');
    $texto = implode("\n", $rp->linhas([$rp->daProposicao(['id' => $uid, 'uf' => 'PE'], $ids['pec'], $periodo)], $periodo));
    afirmar(str_contains($texto, 'Consulta do app: seu voto foi contra.'), $texto);
    afirmar(str_contains($texto, 'Brasil: menos de 2 participantes, resultado ainda não divulgado.'), $texto);
});

Testes::add('acompanhar proposição: e-mail só de proposições, diário só com novidade', function (PDO $pdo) {
    $ids = cenarioProposicoes($pdo);
    [$envio, $acomp, $mailer] = montarEnvioProposicoes($pdo, '2026-12-14 09:30');
    $semanal = usuarioVerificado($pdo, 'semanal@exemplo.com');
    $diario = usuarioVerificado($pdo, 'diario@exemplo.com');
    $acomp->adicionarProposicao($semanal, $ids['pl']);
    $acomp->adicionarProposicao($semanal, $ids['pec']);
    $acomp->adicionarProposicao($diario, $ids['pl']);
    $acomp->definirFrequencia($diario, 'diaria');
    $pdo->exec("UPDATE acompanhamento_assinaturas SET criado_em = '2026-12-01 10:00-03'");

    $r = $envio->rodar(30, 100);
    igual([1, 1], [$r['enviados'], $r['sem_atividade']], json_encode($r) . ' (domingo 13/12 sem novidade no PL)');
    $email = $mailer->enviados[0];
    igual('Proposições que você acompanha: relatório semanal (de 07/12 a 13/12/2026)', $email['assunto']);
    afirmar(str_contains($email['texto'], 'PROPOSIÇÕES QUE VOCÊ ACOMPANHA'), $email['texto']);
    afirmar(str_contains($email['texto'], 'PEC 9/2025 (Câmara)') && str_contains($email['texto'], 'PL 123/2026 (Câmara)'));
    afirmar(!str_contains($email['texto'], 'Como votaram os parlamentares'), 'sem a parte dos parlamentares');
    afirmar(str_contains($email['texto'], 'escolheu acompanhar estas proposições'), $email['texto']);
    afirmar(isset($email['cabecalhos']['List-Unsubscribe']));

    // Diário do dia da movimentação (11/12).
    [$envio2, , $mailer2] = montarEnvioProposicoes($pdo, '2026-12-12 09:30');
    $pdo->exec("UPDATE acompanhamento_assinaturas SET ultimo_periodo_fim = NULL WHERE usuario_id = {$diario}");
    igual(1, $envio2->rodar(30, 100)['enviados']);
    igual('Proposições que você acompanha: relatório diário (11/12/2026)', $mailer2->enviados[0]['assunto']);
    afirmar(str_contains($mailer2->enviados[0]['texto'], '11/12: movimentação na tramitação'));

    // Parlamentar e proposição no mesmo e-mail.
    [$envio3, $acomp3, $mailer3] = montarEnvioProposicoes($pdo, '2026-12-14 09:30');
    $ambos = usuarioVerificado($pdo, 'ambos@exemplo.com');
    $acomp3->adicionar($ambos, 'camara', 7001);
    $acomp3->adicionarProposicao($ambos, $ids['pl']);
    $pdo->exec("UPDATE acompanhamento_assinaturas SET criado_em = '2026-12-01 10:00-03' WHERE usuario_id = {$ambos}");
    igual(1, $envio3->rodar(30, 100)['enviados']);
    $texto = $mailer3->enviados[0]['texto'];
    igual('Seus parlamentares e proposições: relatório semanal (de 07/12 a 13/12/2026)', $mailer3->enviados[0]['assunto']);
    afirmar(strpos($texto, 'ANA ACOMPANHADA') < strpos($texto, 'PROPOSIÇÕES QUE VOCÊ ACOMPANHA'), $texto);
});

Testes::add('acompanhar proposição: botão na ficha, página, limite de 20 e descadastro', function (PDO $pdo) {
    $ids = cenarioProposicoes($pdo);
    $app = new App($pdo, new Sessao(false), new LogMailer());
    afirmar(str_contains($app->atender(new Request('GET', '/proposicao', ['id' => (string) $ids['pl']]))->corpo, 'Para acompanhar esta proposição por e-mail, entre'));
    $id = $app->auth->cadastrar(dadosCadastro(), '10.0.0.1');
    $csrf = csrfDe($app->atender(new Request('GET', '/entrar'))->corpo);
    $app->atender(new Request('POST', '/entrar', [], ['email' => 'maria@exemplo.com', 'senha' => 'senha-segura-1', '_csrf' => $csrf]));

    $ficha = $app->atender(new Request('GET', '/proposicao', ['id' => (string) $ids['pl']]));
    afirmar(str_contains($ficha->corpo, 'Acompanhar por e-mail'), 'botão na ficha');
    $csrf = csrfDe($ficha->corpo);
    $r = $app->atender(new Request('POST', '/acompanhar/adicionar-proposicao', [], ['id' => (string) $ids['pl'], 'voltar' => 'proposicao', '_csrf' => $csrf]));
    igual('/cidadania/proposicao?id=' . $ids['pl'], $r->cabecalhos['Location']);
    afirmar(str_contains($app->atender(new Request('GET', '/proposicao', ['id' => (string) $ids['pl']]))->corpo, 'Deixar de acompanhar'));

    $pagina = $app->atender(new Request('GET', '/acompanhar'));
    afirmar(str_contains($pagina->corpo, 'Proposições que você acompanha') && str_contains($pagina->corpo, '(1 de 20)'), 'lista na página');
    afirmar(str_contains($pagina->corpo, 'PL 123/2026') && str_contains($pagina->corpo, 'Aguardando Parecer do Relator'));
    afirmar(str_contains($app->atender(new Request('GET', '/acompanhar/previa'))->corpo, 'PROPOSIÇÕES QUE VOCÊ ACOMPANHA'), 'prévia');

    // Tipo fora da lista de matérias não entra.
    $req = (int) $pdo->query("INSERT INTO proposicoes (casa, id_externo, tipo, numero, ano, ementa) VALUES ('camara', 880099, 'REQ', 1, 2026, 'Requerimento') RETURNING id")->fetchColumn();
    $app->atender(new Request('POST', '/acompanhar/adicionar-proposicao', [], ['id' => (string) $req, '_csrf' => $csrf]));
    igual(1, (int) $pdo->query("SELECT count(*) FROM acompanhamentos_proposicoes WHERE usuario_id = {$id}")->fetchColumn());

    // Máximo de 20.
    $pdo->exec("INSERT INTO proposicoes (casa, id_externo, tipo, numero, ano, ementa) SELECT 'camara', 881000 + g, 'PL', g, 2026, 'Extra' FROM generate_series(1, 20) g");
    foreach ($pdo->query("SELECT id FROM proposicoes WHERE id_externo > 881000")->fetchAll(PDO::FETCH_COLUMN) as $pid) {
        $app->atender(new Request('POST', '/acompanhar/adicionar-proposicao', [], ['id' => (string) $pid, '_csrf' => $csrf]));
    }
    igual(20, (int) $pdo->query("SELECT count(*) FROM acompanhamentos_proposicoes WHERE usuario_id = {$id}")->fetchColumn());

    $app->atender(new Request('POST', '/acompanhar/remover-proposicao', [], ['id' => (string) $ids['pl'], '_csrf' => $csrf]));
    igual(19, (int) $pdo->query("SELECT count(*) FROM acompanhamentos_proposicoes WHERE usuario_id = {$id}")->fetchColumn());

    // Descadastro apaga também as proposições.
    (new Acompanhamento($pdo, new Pseudonimo(str_repeat('chave-de-teste-', 4))))->descadastrar($id);
    igual(0, (int) $pdo->query('SELECT count(*) FROM acompanhamentos_proposicoes')->fetchColumn());
});
