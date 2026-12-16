<?php

declare(strict_types=1);

use BoxCidadania\App;
use BoxCidadania\Auth\ErroValidacao;
use BoxCidadania\Coleta\Camara\CamaraFonte;
use BoxCidadania\Coleta\ColetorResultados;
use BoxCidadania\Http\Request;
use BoxCidadania\Http\Sessao;
use BoxCidadania\Mail\LogMailer;
use BoxCidadania\Pauta\PautaSemana;
use BoxCidadania\Support\Pseudonimo;
use BoxCidadania\Votacao\VotacaoService;

/** Proposição com um item de pauta numa sessão da Câmara. Devolve o id da proposição. */
function itemNaPauta(PDO $pdo, string $tipo, int $numero, string $dataSessao, string $evento = '80001'): int
{
    $pdo->prepare("INSERT INTO sessoes_plenario (casa, evento_id, data_sessao, tipo, pauta_divulgada) VALUES ('camara', ?, ?, 'Sessão Deliberativa', true)
        ON CONFLICT DO NOTHING")->execute([$evento, $dataSessao]);
    $stmt = $pdo->prepare("INSERT INTO proposicoes (casa, id_externo, tipo, numero, ano, ementa) VALUES ('camara', ?, ?, ?, 2026, ?) RETURNING id");
    $stmt->execute([800000 + $numero, $tipo, $numero, "Ementa do {$tipo} {$numero}"]);
    $id = (int) $stmt->fetchColumn();
    $pdo->prepare("INSERT INTO pauta_itens (casa, evento_id, data_sessao, proposicao_id, ordem) VALUES ('camara', ?, ?, ?, ?)")
        ->execute([$evento, $dataSessao, $id, $numero]);
    return $id;
}

/** Usuário com e-mail confirmado e consentimento político. @return array<string, mixed> */
function eleitorPronto(PDO $pdo, string $email = 'eleitor@exemplo.com'): array
{
    [$auth] = montarAuth($pdo);
    $id = $auth->cadastrar(dadosCadastro(['email' => $email, 'consentimento_politico' => true]), '10.9.' . random_int(0, 255) . '.1');
    $pdo->prepare('UPDATE usuarios SET email_verificado_em = now() WHERE id = ?')->execute([$id]);
    return $auth->buscarPorId($id);
}

function servicoVotacao(PDO $pdo, RelogioFixo $relogio, int $minimo = 100): VotacaoService
{
    return new VotacaoService($pdo, new Pseudonimo(str_repeat('chave-de-teste-', 4)), $relogio, $minimo);
}

Testes::add('votação: pauta e lista só com matérias principais, sem requerimentos', function (PDO $pdo) {
    $pl = itemNaPauta($pdo, 'PL', 10, '2026-11-24 14:00');
    $req = itemNaPauta($pdo, 'REQ', 11, '2026-11-24 14:00');
    itemNaPauta($pdo, 'MSC', 12, '2026-11-25 14:00', '80002');
    $relogio = relogioEm('2026-11-23 10:00');

    $sessoes = (new PautaSemana($pdo, $relogio))->sessoes();
    igual([$pl], array_map(fn ($i) => (int) $i['id'], $sessoes[0]['itens']));
    igual(true, $sessoes[0]['itens'][0]['aberta']);
    igual([], $sessoes[1]['itens'], 'sessão só com procedimento');

    $servico = servicoVotacao($pdo, $relogio);
    igual([$pl], array_map(fn ($i) => (int) $i['id'], $servico->lista([])['itens']));
    igual(null, $servico->ficha($req));

    $app = new App($pdo, new Sessao(false), new LogMailer(), $relogio);
    $inicio = $app->atender(new Request('GET', '/'))->corpo;
    afirmar(str_contains($inicio, 'PL 10/2026'));
    afirmar(!str_contains($inicio, 'REQ 11/2026'), 'requerimento fora da página inicial');
    afirmar(str_contains($inicio, 'só requerimentos e outros itens de procedimento'));
    afirmar(str_contains($inicio, '/cidadania/proposicao?id=' . $pl . '#votar'), 'link para votar');
    igual(404, $app->atender(new Request('GET', '/proposicao', ['id' => (string) $req]))->status);
});

Testes::add('votação: filtros da lista por casa, tipo, situação e número', function (PDO $pdo) {
    $aberta = itemNaPauta($pdo, 'PL', 20, '2026-11-24 14:00');
    $pec = itemNaPauta($pdo, 'PEC', 21, '2026-11-20 14:00', '80000');
    $servico = servicoVotacao($pdo, relogioEm('2026-11-23 10:00'));
    $ids = fn (array $f) => array_map(fn ($i) => (int) $i['id'], $servico->lista($f)['itens']);
    igual([$aberta, $pec], $ids([]), 'abertas primeiro');
    igual([$aberta], $ids(['situacao' => 'abertas']));
    igual([$pec], $ids(['situacao' => 'encerradas']));
    igual([$pec], $ids(['tipo' => 'pec']));
    igual([], $ids(['casa' => 'senado']));
    igual([$aberta], $ids(['q' => 'PL 20/2026']));
    igual([$pec], $ids(['q' => 'pec 21']));
    igual([$aberta], $ids(['q' => 'do PL 20']));
    igual([], $ids(['q' => '100%']), 'curinga do LIKE é texto');
});

Testes::add('votação: exige conta pronta, aceita mudar o voto e marca o voto dado depois da sessão', function (PDO $pdo) {
    $id = itemNaPauta($pdo, 'PL', 30, '2026-11-24 14:00');
    $relogio = relogioEm('2026-11-23 10:00');
    $servico = servicoVotacao($pdo, $relogio);
    $eleitor = eleitorPronto($pdo);

    $semConsentimento = ['consentimento_politico_em' => null] + $eleitor;
    lanca(ErroValidacao::class, fn () => $servico->votar($semConsentimento, $id, 'a_favor'));
    lanca(ErroValidacao::class, fn () => $servico->votar($eleitor, $id, 'talvez'));

    $servico->votar($eleitor, $id, 'a_favor');
    $servico->votar($eleitor, $id, 'contra');
    igual('contra', $servico->votoDe((int) $eleitor['id'], $id));
    $linha = $pdo->query('SELECT * FROM votos_cidadania')->fetchAll();
    igual(1, count($linha), 'um voto por pessoa');
    igual(['PE', 2611606], [$linha[0]['uf'], (int) $linha[0]['municipio']]);
    afirmar(!in_array((string) $eleitor['id'], array_map('strval', $linha[0]), true), 'sem id do usuário');

    igual(['voto' => 'contra', 'depois_da_sessao' => false], $servico->meuVoto((int) $eleitor['id'], $id));

    $relogio->momento = new DateTimeImmutable('2026-11-24 14:00');
    igual(false, $servico->ficha($id)['aberta'], 'sessão começou');
    $servico->votar($eleitor, $id, 'contra');
    igual(['voto' => 'contra', 'depois_da_sessao' => false], $servico->meuVoto((int) $eleitor['id'], $id), 'repetir o voto não muda a marca');
    $servico->votar($eleitor, $id, 'a_favor');
    igual(['voto' => 'a_favor', 'depois_da_sessao' => true], $servico->meuVoto((int) $eleitor['id'], $id), 'mudar depois marca');

    $outro = eleitorPronto($pdo, 'outro@exemplo.com');
    $servico->votar($outro, $id, 'contra');
    igual(true, $servico->meuVoto((int) $outro['id'], $id)['depois_da_sessao'], 'primeiro voto depois da sessão');

    $pdo->exec("UPDATE pauta_itens SET situacao_item = 'retirado'");
    $relogio->momento = new DateTimeImmutable('2026-11-23 10:00');
    igual(false, $servico->ficha($id)['aberta'], 'retirado fecha');
});

Testes::add('votação: resultado separa os votos de antes e de depois da sessão', function (PDO $pdo) {
    $id = itemNaPauta($pdo, 'PL', 41, '2026-11-24 14:00');
    $ins = $pdo->prepare('INSERT INTO votos_cidadania (pseudonimo_usuario, proposicao_id, voto, uf, depois_da_sessao) VALUES (?, ?, ?, ?, ?)');
    foreach ([['a_favor', false], ['a_favor', false], ['contra', true]] as $n => [$voto, $depois]) {
        $ins->execute([str_pad((string) $n, 64, '0'), $id, $voto, 'PE', $depois ? 'true' : 'false']);
    }
    $servico = servicoVotacao($pdo, relogioEm('2026-11-25 10:00'), 1);
    igual(3, $servico->resultado($id)['total']);
    igual(['total' => 2, 'a_favor' => 2], array_intersect_key($servico->resultado($id, null, null, false), ['total' => 0, 'a_favor' => 0]));
    igual(['total' => 1, 'contra' => 1], array_intersect_key($servico->resultado($id, null, null, true), ['total' => 0, 'contra' => 0]));
});

Testes::add('votação: resultado só aparece com o mínimo de participantes em cada recorte', function (PDO $pdo) {
    $id = itemNaPauta($pdo, 'PL', 40, '2026-11-24 14:00');
    $ins = $pdo->prepare('INSERT INTO votos_cidadania (pseudonimo_usuario, proposicao_id, voto, uf, municipio) VALUES (?, ?, ?, ?, ?)');
    foreach ([['a_favor', 'PE', 2611606], ['a_favor', 'PE', 2611606], ['contra', 'PE', null], ['abstencao', 'SP', null]] as $n => [$voto, $uf, $mun]) {
        $ins->execute([str_pad((string) $n, 64, 'x'), $id, $voto, $uf, $mun]);
    }
    $servico = servicoVotacao($pdo, relogioEm('2026-11-23 10:00'), 3);
    igual(['suficiente' => true, 'total' => 4, 'a_favor' => 2, 'contra' => 1, 'abstencao' => 1], $servico->resultado($id));
    igual(3, $servico->resultado($id, 'PE')['total']);
    igual(['suficiente' => false, 'total' => null, 'a_favor' => null, 'contra' => null, 'abstencao' => null],
        $servico->resultado($id, 'PE', 2611606), 'município com 2 votos fica escondido');
    igual(false, $servico->resultado($id, 'SP')['suficiente']);
    igual('50%', VotacaoService::percentual(2, 4));

    igual(['maioria' => 'a_favor', 'concorda' => true], VotacaoService::comparar($servico->resultado($id), 'aprovada'));
    igual(['maioria' => 'a_favor', 'concorda' => false], VotacaoService::comparar($servico->resultado($id), 'rejeitada'));
    igual(null, VotacaoService::comparar($servico->resultado($id, 'SP'), 'aprovada'), 'sem mínimo não compara');
    igual(null, VotacaoService::comparar($servico->resultado($id), null));
    igual(true, VotacaoService::coincide('contra', 'nao'));
    igual(false, VotacaoService::coincide('a_favor', 'obstrucao'));
    igual(null, VotacaoService::coincide(null, 'sim'));
});

Testes::add('votação: votação principal e parlamentares do estado em ordem alfabética', function (PDO $pdo) {
    coletarPautaCamara($pdo, 'rodada1', '2026-11-23 10:00');
    (new ColetorResultados($pdo, relogioEm('2026-11-24 23:00')))->coletar(new CamaraFonte(new ClienteFixture(['camara/resultados'])));
    $pdo->exec("INSERT INTO parlamentares (id, casa, nome, partido, uf) VALUES (1, 'camara', 'Álvaro Ausente', 'PARTX', 'PE')");
    $pdo->exec("INSERT INTO parlamentares (id, casa, nome, partido, uf, em_exercicio) VALUES (2, 'camara', 'Antigo Fora', 'PARTX', 'PE', false)");
    $propId = (int) $pdo->query('SELECT id FROM proposicoes WHERE id_externo = 2400001')->fetchColumn();
    $servico = servicoVotacao($pdo, relogioEm('2026-11-25 10:00'));

    $votacoes = $servico->votacoesOficiais($propId);
    $principal = VotacaoService::votacaoPrincipal($votacoes);
    igual('2400001-50', $pdo->query("SELECT id_externo FROM votacoes_oficiais WHERE id = {$principal['id']}")->fetchColumn());

    $lista = $servico->parlamentaresDoEstado((int) $principal['id'], 'camara', 'PE');
    igual('Álvaro Ausente', $lista[0]['nome'], 'acento não muda a ordem');
    igual(null, $lista[0]['voto'], 'não votou');
    $nomes = array_column($lista, 'nome');
    afirmar(!in_array('Antigo Fora', $nomes, true), 'fora de exercício e sem voto fica de fora');
    $esperado = (int) $pdo->query("SELECT count(*) FROM parlamentares p WHERE p.uf = 'PE' AND p.casa = 'camara' AND (p.em_exercicio
        OR EXISTS (SELECT 1 FROM votos_parlamentares v WHERE v.parlamentar_id = p.id AND v.votacao_id = {$principal['id']}))")->fetchColumn();
    igual($esperado, count($lista));
    afirmar(count($lista) >= 2, 'deputados de PE que votaram');
    afirmar(in_array('sim', array_column($lista, 'voto'), true));
});

Testes::add('http: ficha pública sem resultado; quem entrou vota, muda e vê a comparação', function (PDO $pdo) {
    $id = itemNaPauta($pdo, 'PL', 50, '2026-11-24 14:00');
    $pdo->exec("INSERT INTO votacoes_oficiais (casa, id_externo, proposicao_id, data, resultado, nominal, votos_sim, votos_nao, abstencoes)
        VALUES ('camara', 'x-1', {$id}, '2026-11-24 19:00', 'aprovada', true, 300, 100, 2)");
    $votacaoId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO parlamentares (id, casa, nome, partido, uf) VALUES (7, 'camara', 'Zé Deputado', 'PARTA', 'PE'), (8, 'camara', 'Ana Deputada', 'PARTB', 'PE')");
    $pdo->exec("INSERT INTO votos_parlamentares (votacao_id, casa, parlamentar_id, voto) VALUES ({$votacaoId}, 'camara', 7, 'nao')");

    $relogio = relogioEm('2026-11-23 10:00');
    $sessao = new Sessao(false);
    $app = new App($pdo, $sessao, new LogMailer(), $relogio);

    $anonima = $app->atender(new Request('GET', '/proposicao', ['id' => (string) $id]));
    igual(200, $anonima->status);
    afirmar(str_contains($anonima->corpo, 'Para votar, entre na sua conta'));
    afirmar(str_contains($anonima->corpo, 'Sim 300 · Não 100'), 'votação real é pública');
    afirmar(str_contains($anonima->corpo, 'Entre na sua conta para ver o resultado da consulta'));
    afirmar(!str_contains($anonima->corpo, 'Seus parlamentares'), 'comparação só para quem entrou');
    $csrf = $sessao->csrf();
    igual('/cidadania/entrar', $app->atender(new Request('POST', '/proposicao/votar', [], ['_csrf' => $csrf, 'proposicao_id' => (string) $id, 'voto' => 'a_favor']))->cabecalhos['Location']);

    $eleitor = eleitorPronto($pdo);
    $sessao->set('usuario_id', (int) $eleitor['id']);
    $ficha = $app->atender(new Request('GET', '/proposicao', ['id' => (string) $id]))->corpo;
    afirmar(str_contains($ficha, 'value="a_favor"'), 'botões de voto');
    afirmar(str_contains($ficha, 'depois do seu voto'), 'resultado escondido antes de votar');
    $csrf = csrfDe($ficha);
    igual(419, $app->atender(new Request('POST', '/proposicao/votar', [], ['proposicao_id' => (string) $id, 'voto' => 'a_favor']))->status);

    $r = $app->atender(new Request('POST', '/proposicao/votar', [], ['_csrf' => $csrf, 'proposicao_id' => (string) $id, 'voto' => 'contra']));
    igual('/cidadania/proposicao?id=' . $id, $r->cabecalhos['Location']);
    $ficha = $app->atender(new Request('GET', '/proposicao', ['id' => (string) $id]))->corpo;
    afirmar(str_contains($ficha, 'Voto registrado: Contra'));
    afirmar(str_contains($ficha, 'menos de 100 participantes'));
    afirmar(str_contains($ficha, 'não coincidiu'), 'seu voto x plenário');
    afirmar(strpos($ficha, 'Ana Deputada') < strpos($ficha, 'Zé Deputado'), 'ordem alfabética');
    afirmar(str_contains($ficha, 'não votou'));

    $lista = $app->atender(new Request('GET', '/proposicoes', ['situacao' => 'abertas']))->corpo;
    afirmar(str_contains($lista, 'seu voto: contra'));
    afirmar(str_contains($app->atender(new Request('GET', '/'))->corpo, 'seu voto: contra'));
    afirmar(str_contains($app->atender(new Request('GET', '/meus-votos'))->corpo, 'PL 50/2026'));

    $relogio->avancar('+2 days');
    $app->atender(new Request('POST', '/proposicao/votar', [], ['_csrf' => $csrf, 'proposicao_id' => (string) $id, 'voto' => 'a_favor']));
    $ficha = $app->atender(new Request('GET', '/proposicao', ['id' => (string) $id]))->corpo;
    afirmar(str_contains($ficha, 'Voto registrado: A favor'), 'vota depois da sessão');
    afirmar(str_contains($ficha, 'ainda pode votar'));
    afirmar(str_contains($ficha, '(dado depois da sessão)'));
    afirmar(str_contains($ficha, 'Depois da sessão'), 'Brasil separado em antes e depois');
});
