<?php

declare(strict_types=1);

use BoxCidadania\Coleta\Camara\CamaraFonte;
use BoxCidadania\Coleta\CargaHistorica;
use BoxCidadania\Coleta\ColetorParlamentares;
use BoxCidadania\Coleta\Senado\SenadoFonte;
use BoxCidadania\Http\Request;

/** Câmara: só 24/11/2026 tem votações no plenário; os outros dias vêm vazios. */
function clienteHistoricoCamara(): ClienteFixture
{
    $lista = json_decode((string) file_get_contents(RAIZ . '/tests/fixtures/camara/resultados/eventos_70001_votacoes.json'), true);
    $lista['dados'][] = ['id' => '2400002-7', 'data' => '2026-11-24', 'siglaOrgao' => 'PLEN', 'proposicaoObjeto' => 'PEC 2/2026',
        'uriProposicaoObjeto' => 'https://dadosabertos.camara.leg.br/api/v2/proposicoes/2400002', 'aprovacao' => 0];
    // A consulta vai até o dia seguinte: o que é de 25/11 fica para a consulta de 25/11.
    $lista['dados'][] = ['id' => '2400888-1', 'data' => '2026-11-25', 'siglaOrgao' => 'PLEN', 'proposicaoObjeto' => 'PL 888/2026',
        'uriProposicaoObjeto' => 'https://dadosabertos.camara.leg.br/api/v2/proposicoes/2400888', 'aprovacao' => 1];
    $lista['dados'][] = ['id' => '2400777-3', 'data' => '2026-11-24', 'siglaOrgao' => 'PLEN', 'descricao' => 'Detalhe some da API (404).'];
    return new ClienteFixture(['camara/resultados', 'camara/comum', 'camara/historico'], [
        '#/votacoes\?.*dataInicio=2026-11-24#' => $lista,
        '#/votacoes\?#' => ['dados' => [], 'links' => []],
    ]);
}

/** Senado (serviço /votacao): só 24/11/2026 tem votações; os outros dias vêm vazios. */
function clienteHistoricoSenado(): ClienteFixture
{
    $dia = json_decode((string) file_get_contents(RAIZ . '/tests/fixtures/senado-historico/votacao_2026-11-24.json'), true);
    return new ClienteFixture(['senado'], ['#/votacao\?dataInicio=2026-11-24&#' => $dia, '#/votacao\?#' => []]);
}

Testes::add('carga histórica câmara: dia a dia, só PL/PEC/..., proposição encerrada e ex-deputado fora do exercício', function (PDO $pdo) {
    // Um deputado em exercício com partido atual: o voto antigo não pode trocar o partido.
    ColetorParlamentares::gravar($pdo, 'camara', ['id' => 204500, 'nome' => 'Ana Exemplo', 'partido' => 'NOVOPART', 'uf' => 'SP'], true);

    $http = clienteHistoricoCamara();
    $carga = new CargaHistorica($pdo, ['camara' => new CamaraFonte($http)], relogioEm('2026-11-25 10:00'));
    $r = $carga->rodar(60, null, '2026-11-23');
    igual(false, $r['ocupado']);
    igual(true, $r['concluida'], json_encode($r));
    $c = $r['casas']['camara'];
    igual(['2026-11-23', '2026-11-25', '2026-11-26'], [$c['inicio'], $c['fim'], $c['proximo_dia']]);
    igual(3, $c['nesta_chamada']['dias']);
    igual(3, $c['totais']['votacoes'], 'a votação do requerimento e a que dá 404 ficam de fora');
    igual(2, $c['totais']['nominais']);
    igual(8, $c['totais']['votos']);
    igual(3, $c['totais']['proposicoes_novas']);
    igual(null, $c['erro'], 'o 404 no detalhe não trava o dia');
    // Votação sem proposições afetadas: vale o objeto ("PEC 2/2026", sem chamada extra).
    $pec = $pdo->query("SELECT p.tipo, p.numero, p.ano, v.resultado, v.nominal FROM votacoes_oficiais v JOIN proposicoes p ON p.id = v.proposicao_id
        WHERE v.id_externo = '2400002-7'")->fetch();
    igual(['PEC', 2, 2026, 'rejeitada', true], [$pec['tipo'], (int) $pec['numero'], (int) $pec['ano'], $pec['resultado'], $pec['nominal']]);
    afirmar(!in_array('votacoes_9999999-1_votos.json', $http->semArquivo, true), 'não busca votos do requerimento');
    afirmar(!in_array('votacoes_2400888-1.json', $http->semArquivo, true), 'votação do dia seguinte fica de fora');
    afirmar((bool) array_filter($http->chamadas, fn ($u) => str_contains($u, 'dataInicio=2026-11-24&dataFim=2026-11-25')), 'consulta até o dia seguinte');

    $p = $pdo->query("SELECT * FROM proposicoes WHERE casa = 'camara' AND id_externo = 2400001")->fetch();
    igual('PL', $p['tipo']);
    igual('Dispõe sobre a transparência das tarifas de transporte público coletivo.', $p['ementa']);
    igual(false, $p['votacao_aberta']);
    igual('2026-11-24', $p['data_votacao']);
    afirmar(str_contains((string) $p['link'], 'idProposicao=2400001'));

    // PL 333 veio sem ementa: os detalhes são buscados (aqui a API falha e a proposição fica com o link).
    $p333 = $pdo->query("SELECT ementa, detalhes_atualizados_em FROM proposicoes WHERE casa = 'camara' AND id_externo = 2400003")->fetch();
    igual(CargaHistorica::SEM_EMENTA, $p333['ementa']);
    afirmar($p333['detalhes_atualizados_em'] !== null, 'não tenta de novo');

    $v = $pdo->query("SELECT * FROM votacoes_oficiais WHERE casa = 'camara' AND id_externo = '2400001-50'")->fetch();
    igual('70001', $v['evento_id']);
    igual(true, $v['nominal']);
    igual(3, (int) $pdo->query("SELECT count(*) FROM orientacoes_bancadas WHERE votacao_id = {$v['id']}")->fetchColumn());

    igual('PARTA', $pdo->query("SELECT partido FROM votos_parlamentares WHERE votacao_id = {$v['id']} AND parlamentar_id = 204500")->fetchColumn(),
        'o voto guarda o partido da época');
    igual(['NOVOPART', true], array_values($pdo->query("SELECT partido, em_exercicio FROM parlamentares WHERE casa = 'camara' AND id = 204500")->fetch(PDO::FETCH_NUM)));
    igual(['PARTB', false], array_values($pdo->query("SELECT partido, em_exercicio FROM parlamentares WHERE casa = 'camara' AND id = 204510")->fetch(PDO::FETCH_NUM)));

    // Chamar de novo depois de concluída não refaz nada; reiniciar regrava sem duplicar.
    $r = $carga->rodar(60);
    igual(0, $r['casas']['camara']['nesta_chamada']['dias']);
    igual(true, $r['concluida']);
    $r = $carga->rodar(60, null, '2026-11-24', true);
    igual(2, $r['casas']['camara']['nesta_chamada']['dias']);
    igual(3, (int) $pdo->query("SELECT count(*) FROM votacoes_oficiais WHERE casa = 'camara'")->fetchColumn());
    igual(8, (int) $pdo->query('SELECT count(*) FROM votos_parlamentares')->fetchColumn());
});

Testes::add('carga histórica: data de votação não volta e a coleta recente não perde o que já tinha', function (PDO $pdo) {
    $pdo->exec("INSERT INTO proposicoes (casa, id_externo, tipo, numero, ano, ementa, data_votacao)
        VALUES ('camara', 2400001, 'PL', 1001, 2026, 'Ementa já coletada', '2026-12-01')");
    (new CargaHistorica($pdo, ['camara' => new CamaraFonte(clienteHistoricoCamara())], relogioEm('2026-11-25 10:00')))
        ->rodar(60, null, '2026-11-24');
    $p = $pdo->query("SELECT ementa, data_votacao, votacao_aberta FROM proposicoes WHERE id_externo = 2400001")->fetch();
    igual(['Ementa já coletada', '2026-12-01', true], [$p['ementa'], $p['data_votacao'], $p['votacao_aberta']]);
});

Testes::add('carga histórica senado: serviço novo, ementa, totais pelos votos, secreta de autoridade e Congresso fora', function (PDO $pdo) {
    $carga = new CargaHistorica($pdo, ['senado' => new SenadoFonte(clienteHistoricoSenado())], relogioEm('2026-11-25 10:00'));
    $r = $carga->rodar(60, 'senado', '2026-11-24');
    igual(true, $r['concluida'], json_encode($r));
    igual(2, $r['casas']['senado']['totais']['votacoes'], 'PL e PEC; MSF e sessão do Congresso fora');
    igual(0, $r['casas']['senado']['nesta_chamada']['detalhes'], 'a ementa já veio');
    $p = $pdo->query("SELECT * FROM proposicoes WHERE casa = 'senado' AND id_externo = 170001")->fetch();
    igual(['PL', 2100, 2025, 'Institui a política de exemplo para os testes.', false],
        [$p['tipo'], (int) $p['numero'], (int) $p['ano'], $p['ementa'], $p['votacao_aberta']]);
    igual(0, (int) $pdo->query("SELECT count(*) FROM proposicoes WHERE casa = 'senado' AND id_externo IN (170002, 170009)")->fetchColumn());

    $v = $pdo->query("SELECT * FROM votacoes_oficiais WHERE casa = 'senado' AND id_externo = '7000'")->fetch();
    igual(['500100', 'aprovada', true, false], [$v['evento_id'], $v['resultado'], $v['nominal'], $v['secreta']]);
    igual([2, 1, 0], [(int) $v['votos_sim'], (int) $v['votos_nao'], (int) $v['abstencoes']], 'contados pelos votos');
    $votos = $pdo->query("SELECT parlamentar_id, voto FROM votos_parlamentares WHERE votacao_id = {$v['id']} ORDER BY parlamentar_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    igual([6001 => 'sim', 6002 => 'nao', 6004 => 'p-nrv', 6900 => 'sim'], $votos);
    igual(['RS', false], array_values($pdo->query("SELECT uf, em_exercicio FROM parlamentares WHERE casa = 'senado' AND id = 6900")->fetch(PDO::FETCH_NUM)));
    igual('rejeitada', $pdo->query("SELECT resultado FROM votacoes_oficiais WHERE casa = 'senado' AND id_externo = '7003'")->fetchColumn());
});

Testes::add('carga histórica: dia com falha na API fica para a próxima chamada; tempo esgotado retoma de onde parou', function (PDO $pdo) {
    // Sem resposta para 25/11: a carga para nesse dia e registra o erro.
    $http = new ClienteFixture(['senado'], ['#/votacao\?dataInicio=2026-11-2[34]&#' => []]);
    $carga = new CargaHistorica($pdo, ['senado' => new SenadoFonte($http)], relogioEm('2026-11-26 10:00'));
    $r = $carga->rodar(60, null, '2026-11-23');
    igual(false, $r['concluida']);
    igual('2026-11-25', $r['casas']['senado']['proximo_dia'], 'os dias anteriores ficaram gravados');
    afirmar(str_starts_with((string) $r['casas']['senado']['erro'], '2026-11-25'), (string) $r['casas']['senado']['erro']);
    igual('2026-11-25', $pdo->query("SELECT proximo_dia FROM carga_historica WHERE casa = 'senado'")->fetchColumn());

    // Sem tempo: ainda assim avança um passo (aqui, o dia 25 inteiro, que não tem votações).
    $r = (new CargaHistorica($pdo, ['senado' => new SenadoFonte(clienteHistoricoSenado())], relogioEm('2026-11-26 10:00')))->rodar(0);
    igual('2026-11-26', $r['casas']['senado']['proximo_dia']);
    $r = (new CargaHistorica($pdo, ['senado' => new SenadoFonte(clienteHistoricoSenado())], relogioEm('2026-11-26 10:00')))->rodar(60);
    igual(true, $r['concluida']);
    igual(null, $pdo->query("SELECT ultimo_erro FROM carga_historica WHERE casa = 'senado'")->fetchColumn());
});

Testes::add('tarefas: carga histórica pelo endereço, com chave, e situação no status', function (PDO $pdo) {
    $app = appTarefas($pdo, CHAVE_TESTE);
    $cab = ['x-cron-chave' => CHAVE_TESTE];
    igual(403, $app->atender(new Request('POST', '/tarefas/historico'))->status);
    igual(422, $app->atender(new Request('POST', '/tarefas/historico', ['inicio' => 'ontem'], [], '1.1.1.1', $cab))->status);
    $r = $app->atender(new Request('POST', '/tarefas/historico', ['inicio' => '2026-11-23', 'segundos' => '30'], [], '1.1.1.1', $cab));
    igual(200, $r->status, $r->corpo);
    $dados = json_decode($r->corpo, true);
    // A fonte de teste não tem a lista de votações: o erro volta no JSON (200) e o dia fica para depois.
    igual(false, $dados['concluida'], $r->corpo);
    igual(['2026-11-23', '2026-11-24', '2026-11-23'], [$dados['casas']['senado']['inicio'], $dados['casas']['senado']['fim'],
        $dados['casas']['senado']['proximo_dia']]);
    afirmar(str_starts_with((string) $dados['casas']['senado']['erro'], '2026-11-23'), $r->corpo);

    $status = json_decode($app->atender(new Request('GET', '/tarefas/status', [], [], '1.1.1.1', $cab))->corpo, true);
    igual('senado', $status['carga_historica'][0]['casa']);
    afirmar(isset($status['espaco']['votos_parlamentares']), json_encode($status['espaco']));
});

Testes::add('carga histórica: dia que a API recusa 3 vezes seguidas é pulado e anotado', function (PDO $pdo) {
    // 25/11 sem resposta (404) no Senado.
    $cliente = fn () => new ClienteFixture(['senado'], ['#/votacao\\?dataInicio=2026-11-2[46]&#' => []]);
    $rodar = fn () => (new CargaHistorica($pdo, ['senado' => new SenadoFonte($cliente())], relogioEm('2026-11-26 10:00')))->rodar(60, null, '2026-11-24');
    $r1 = $rodar();
    igual('2026-11-25', $r1['casas']['senado']['proximo_dia']);
    igual('2026-11-25', $rodar()['casas']['senado']['proximo_dia'], 'segunda falha ainda não pula');
    $r3 = $rodar();
    afirmar(str_ends_with((string) $r3['casas']['senado']['erro'], '(dia pulado)'), (string) $r3['casas']['senado']['erro']);
    igual(['2026-11-25'], $r3['casas']['senado']['totais']['dias_pulados']);
    $r4 = $rodar();
    igual(true, $r4['concluida'], json_encode($r4));
    igual('2026-11-27', $r4['casas']['senado']['proximo_dia']);
});

Testes::add('carga histórica: dia cheio é gravado aos poucos, uma votação por vez, e continua de onde parou', function (PDO $pdo) {
    $carga = fn () => new CargaHistorica($pdo, ['camara' => new CamaraFonte(clienteHistoricoCamara())], relogioEm('2026-11-25 10:00'));
    // Sem tempo: grava só a primeira votação de 24/11 (sempre ao menos uma) e para no meio do dia.
    $r = $carga()->rodar(0, null, '2026-11-24');
    $c = $r['casas']['camara'];
    igual(false, $r['concluida']);
    igual('2026-11-24', $c['proximo_dia']);
    igual(['dia' => '2026-11-24', 'feitas' => 1], $c['totais']['parcial']);
    igual(0, $c['nesta_chamada']['dias']);
    $antes = (int) $pdo->query("SELECT count(*) FROM votacoes_oficiais WHERE casa = 'camara'")->fetchColumn();
    afirmar($antes <= 1, "gravou {$antes}");

    for ($n = 0; $n < 10 && !$r['concluida']; $n++) {
        $r = $carga()->rodar(0);
    }
    igual(true, $r['concluida'], json_encode($r));
    igual(false, isset($r['casas']['camara']['totais']['parcial']));
    igual(3, $r['casas']['camara']['totais']['votacoes'], 'mesmo total de quando roda de uma vez');
    igual(3, (int) $pdo->query("SELECT count(*) FROM votacoes_oficiais WHERE casa = 'camara'")->fetchColumn());
    igual(8, (int) $pdo->query('SELECT count(*) FROM votos_parlamentares')->fetchColumn());
});
