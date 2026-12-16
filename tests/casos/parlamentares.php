<?php

declare(strict_types=1);

use BoxCidadania\App;
use BoxCidadania\Coleta\Camara\CamaraFonte;
use BoxCidadania\Coleta\ColetorCadastro;
use BoxCidadania\Coleta\ColetorParlamentares;
use BoxCidadania\Coleta\Normaliza;
use BoxCidadania\Coleta\Presenca;
use BoxCidadania\Coleta\Senado\SenadoFonte;
use BoxCidadania\Http\Request;
use BoxCidadania\Http\Sessao;
use BoxCidadania\Mail\LogMailer;

/** @return list<array{0: string, 1: ?string}> */
function exerciciosDe(PDO $pdo, string $casa, int $id): array
{
    $stmt = $pdo->prepare('SELECT inicio, fim FROM parlamentares_exercicios WHERE casa = ? AND parlamentar_id = ? ORDER BY inicio');
    $stmt->execute([$casa, $id]);
    return array_map(fn ($l) => [$l['inicio'], $l['fim']], $stmt->fetchAll());
}

Testes::add('parlamentares: períodos em exercício da Câmara a partir do histórico fora de ordem', function () {
    $historico = json_decode((string) file_get_contents(RAIZ . '/tests/fixtures/camara/cadastro/deputados_204500_historico.json'), true)['dados'];
    igual([
        ['inicio' => '2023-02-01', 'fim' => '2024-09-01'],
        ['inicio' => '2025-03-10', 'fim' => null],
    ], CamaraFonte::exercicios($historico), 'troca de partido não fecha o período; licença fecha');
    igual([], CamaraFonte::exercicios([]));
    igual('(61) 3215-5414', Normaliza::telefone('3215-5414'));
    igual('(61) 3303-6333', Normaliza::telefone('33036333'));
    igual('(61) 3303-6333', Normaliza::telefone('6133036333'));
    igual('Ana Exemplo da Silva', Normaliza::nomeProprio('ANA EXEMPLO DA SILVA'));
    igual('Ana de Tal', Normaliza::nomeProprio('Ana de Tal'));
});

Testes::add('parlamentares: cadastro da Câmara em lote, sem CPF, com falhas contadas', function (PDO $pdo) {
    $http = new ClienteFixture(['camara/resultados', 'camara/cadastro']);
    $fonte = new CamaraFonte($http);
    (new ColetorParlamentares($pdo))->coletar($fonte);
    $d = $pdo->query("SELECT * FROM parlamentares WHERE casa = 'camara' AND id = 204500")->fetch();
    igual(null, $d['cadastro_atualizado_em'], 'a lista da Câmara não completa o cadastro');
    afirmar(ColetorCadastro::temPendentes($pdo, 'camara'));

    $resumo = (new ColetorCadastro($pdo))->coletar($fonte);
    igual(['atualizados' => 1, 'falhas' => 2, 'restantes' => 2], $resumo);
    $d = $pdo->query("SELECT * FROM parlamentares WHERE casa = 'camara' AND id = 204500")->fetch();
    igual('Ana Exemplo da Silva', $d['nome_civil']);
    igual('dep.anaexemplo@camara.leg.br', $d['email']);
    igual('(61) 3215-5414', $d['telefone']);
    igual('Gabinete 414, Anexo 4, 4º andar', $d['gabinete']);
    igual('Exercício', $d['situacao']);
    igual('Titular', $d['condicao']);
    igual('https://www.camara.leg.br/deputados/204500', $d['pagina_url']);
    igual('https://www.camara.leg.br/internet/deputado/bandep/204500.jpg', $d['foto_url']);
    afirmar($d['cadastro_atualizado_em'] !== null);
    afirmar(!array_key_exists('cpf', $d));
    igual([['2023-02-01', '2024-09-01'], ['2025-03-10', null]], exerciciosDe($pdo, 'camara', 204500));

    // Nova rodada: só os que faltam; a lista semanal não apaga o cadastro completo.
    $http->chamadas = [];
    (new ColetorCadastro($pdo))->coletar($fonte);
    afirmar(!in_array('https://dadosabertos.camara.leg.br/api/v2/deputados/204500', $http->chamadas, true), 'não repete quem já está em dia');
    (new ColetorParlamentares($pdo))->coletar($fonte);
    igual('Ana Exemplo da Silva', $pdo->query("SELECT nome_civil FROM parlamentares WHERE casa = 'camara' AND id = 204500")->fetchColumn());

    // Todas falhando: a tarefa falha (aparece no status), em vez de passar em silêncio.
    $pdo->exec("UPDATE parlamentares SET cadastro_atualizado_em = NULL WHERE casa = 'camara'");
    lanca(\BoxCidadania\Coleta\ErroApi::class, fn () => (new ColetorCadastro($pdo))->coletar(new CamaraFonte(new ClienteFixture(['camara/resultados']))));
});

Testes::add('parlamentares: cadastro do Senado vem completo na lista', function (PDO $pdo) {
    (new ColetorParlamentares($pdo))->coletar(new SenadoFonte(clienteSenado()));
    $s = $pdo->query("SELECT * FROM parlamentares WHERE casa = 'senado' AND id = 6001")->fetch();
    igual('Helena Exemplo Senadora', $s['nome_civil']);
    igual('sen.helena@senado.leg.br', $s['email']);
    igual('(61) 3303-6333', $s['telefone']);
    igual('https://www.senado.leg.br/senadores/img/fotos-oficiais/senador6001.jpg', $s['foto_url']);
    igual('https://www25.senado.leg.br/web/senadores/senador/-/perfil/6001', $s['pagina_url']);
    igual('Titular', $s['condicao']);
    afirmar($s['cadastro_atualizado_em'] !== null);
    igual([['2023-02-01', '2024-05-31'], ['2024-10-01', null]], exerciciosDe($pdo, 'senado', 6001));
    igual(false, ColetorCadastro::temPendentes($pdo, 'senado'));
});

Testes::add('parlamentares: presença pela mesma regra nas duas casas', function (PDO $pdo) {
    igual('presente', Presenca::classificar('obstrucao'));
    igual('presente', Presenca::classificar('presidente (art. 51 risf)'));
    igual('presente', Presenca::classificar('p-nrv'));
    igual('justificada', Presenca::classificar('ls'));
    igual('justificada', Presenca::classificar('mis'));
    igual('ausente', Presenca::classificar('ncom'));
    igual('ausente', Presenca::classificar(null));
    igual('2023-02-01', Presenca::inicioLegislatura(new DateTimeImmutable('2026-12-15')));
    igual('2023-02-01', Presenca::inicioLegislatura(new DateTimeImmutable('2027-01-20')));
    igual('2027-02-01', Presenca::inicioLegislatura(new DateTimeImmutable('2027-02-01')));

    $prop = criarProposicao($pdo);
    $pdo->exec("INSERT INTO parlamentares (id, casa, nome, uf) VALUES
        (1, 'senado', 'Senadora Um', 'PE'), (2, 'camara', 'Deputado Dois', 'PE'), (3, 'camara', 'Deputada Sem Cadastro', 'PE'),
        (4, 'camara', 'Suplente Antigo', 'PE')");
    $pdo->exec("UPDATE parlamentares SET em_exercicio = FALSE WHERE id = 4");
    $pdo->exec("INSERT INTO parlamentares_exercicios (casa, parlamentar_id, inicio, fim) VALUES
        ('senado', 1, '2023-02-01', NULL), ('camara', 2, '2026-11-02', NULL)");
    $votacao = function (string $casa, string $id, string $data, bool $nominal = true) use ($pdo, $prop): int {
        $stmt = $pdo->prepare('INSERT INTO votacoes_oficiais (casa, id_externo, proposicao_id, data, nominal) VALUES (?, ?, ?, ?, ?) RETURNING id');
        $stmt->execute([$casa, $id, $prop, $data, $nominal ? 'true' : 'false']);
        return (int) $stmt->fetchColumn();
    };
    $voto = fn (int $v, string $casa, int $p, string $voto) => $pdo->prepare('INSERT INTO votos_parlamentares (votacao_id, casa, parlamentar_id, voto) VALUES (?, ?, ?, ?)')->execute([$v, $casa, $p, $voto]);

    // Senado: sim, presente sem votar, licença (justificada), não compareceu; uma secreta e uma de 2022 não contam.
    $voto($votacao('senado', 's1', '2026-11-03 16:00'), 'senado', 1, 'sim');
    $voto($votacao('senado', 's2', '2026-11-04 16:00'), 'senado', 1, 'p-nrv');
    $voto($votacao('senado', 's3', '2026-11-05 16:00'), 'senado', 1, 'ls');
    $voto($votacao('senado', 's4', '2026-11-10 16:00'), 'senado', 1, 'ncom');
    $votacao('senado', 's5', '2026-11-11 16:00', false);
    $voto($votacao('senado', 's6', '2022-05-10 16:00'), 'senado', 1, 'sim');

    // Câmara: em exercício desde 02/11. Antes disso não conta; depois, ausente numa (a Câmara não lista quem faltou).
    $votacao('camara', 'c0', '2026-10-20 20:00');
    $c1 = $votacao('camara', 'c1', '2026-11-03 20:00');
    $voto($c1, 'camara', 2, 'obstrucao');
    $voto($c1, 'camara', 3, 'sim');
    $voto($c1, 'camara', 4, 'sim');
    $voto($votacao('camara', 'c2', '2026-11-04 20:00'), 'camara', 2, 'nao');
    $votacao('camara', 'c3', '2026-11-05 20:00');

    $r = Presenca::recalcular($pdo, 'senado', new DateTimeImmutable('2026-12-15'));
    igual(['parlamentares' => 1, 'com_presenca' => 1, 'desde' => '2023-02-01'], $r);
    $s = $pdo->query("SELECT presenca_votacoes, presenca_presente, presenca_justificadas FROM parlamentares WHERE casa = 'senado' AND id = 1")->fetch(PDO::FETCH_NUM);
    igual([4, 2, 1], $s);

    Presenca::recalcular($pdo, 'camara', new DateTimeImmutable('2026-12-15'));
    $c = $pdo->query("SELECT id, presenca_votacoes, presenca_presente, presenca_justificadas FROM parlamentares WHERE casa = 'camara' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    igual([2, 3, 2, 0], $c[0], 'deputado em exercício');
    igual([3, 3, 1, 0], $c[1], 'sem períodos: estimada do primeiro voto (03/11) até hoje');
    igual([4, null, null, null], $c[2], 'fora de exercício não é calculado');

    $p = $pdo->query("SELECT * FROM parlamentares WHERE casa = 'senado' AND id = 1")->fetch();
    $texto = \BoxCidadania\Parlamentares\Parlamentares::presenca($p);
    igual('50%', $texto['percentual']);
    igual('presente em 2 de 4 votações nominais; 2 ausências, 1 justificada', $texto['texto']);
});

Testes::add('http: seus parlamentares e página do parlamentar', function (PDO $pdo) {
    (new ColetorParlamentares($pdo))->coletar(new SenadoFonte(clienteSenado()));
    Presenca::recalcular($pdo, 'senado', new DateTimeImmutable('2026-12-15'));
    $pdo->exec("INSERT INTO parlamentares (id, casa, nome, partido, uf) VALUES (7, 'camara', 'Zé Deputado', 'PARTA', 'PE')");
    $sessao = new Sessao(false);
    $app = new App($pdo, $sessao, new LogMailer(), relogioEm('2026-12-15 10:00'));

    $semUf = $app->atender(new Request('GET', '/parlamentares'));
    igual(200, $semUf->status);
    afirmar(str_contains($semUf->corpo, 'Helena Senadora') && str_contains($semUf->corpo, 'Júlia Senadora'), 'sem filtro: todos os estados');

    $pe = $app->atender(new Request('GET', '/parlamentares', ['uf' => 'pe']))->corpo;
    afirmar(str_contains($pe, 'Parlamentares de Pernambuco'), 'público, com escolha de estado');
    afirmar(str_contains($pe, 'Helena Senadora') && str_contains($pe, 'Igor Senador') && str_contains($pe, 'Zé Deputado'));
    afirmar(!str_contains($pe, 'Júlia Senadora'), 'senadora de SP fora');
    afirmar(str_contains($pe, 'sen.helena@senado.leg.br'));
    afirmar(str_contains($pe, 'nenhuma votação nominal registrada no período'));
    afirmar(str_contains($pe, 'Como a presença é calculada'));
    afirmar(strpos($pe, 'Helena Senadora') < strpos($pe, 'Igor Senador'), 'ordem alfabética');

    $eleitor = eleitorPronto($pdo);
    $sessao->set('usuario_id', (int) $eleitor['id']);
    $meus = $app->atender(new Request('GET', '/parlamentares'))->corpo;
    afirmar(str_contains($meus, '<h1>Seus parlamentares'), 'quem entrou vê o próprio estado');
    afirmar(str_contains($meus, 'Helena Senadora'));

    $pagina = $app->atender(new Request('GET', '/parlamentar', ['casa' => 'senado', 'id' => '6001']));
    igual(200, $pagina->status);
    foreach (['Helena Exemplo Senadora', 'Senado Federal', '(61) 3303-6333', 'mailto:sen.helena@senado.leg.br',
        'foto?casa=senado&amp;id=6001', 'Presença nas votações', 'Nenhuma votação nominal com registro', 'o Senado não publica a orientação do Governo'] as $trecho) {
        afirmar(str_contains($pagina->corpo, $trecho), "falta {$trecho}");
    }
    igual(404, $app->atender(new Request('GET', '/parlamentar', ['casa' => 'senado', 'id' => '999']))->status);
    igual(404, $app->atender(new Request('GET', '/parlamentar', ['casa' => 'x', 'id' => '6001']))->status);
});

Testes::add('lista de parlamentares: filtros, rankings de presença, partidos e voto numa votação', function (PDO $pdo) {
    $prop = criarProposicao($pdo);
    $pdo->exec("INSERT INTO parlamentares (id, casa, nome, partido, uf, presenca_votacoes, presenca_presente, presenca_justificadas) VALUES
        (1, 'camara', 'Ana Alta', 'PA', 'PE', 20, 19, 0), (2, 'camara', 'Bruno Baixo', 'PA', 'SP', 20, 5, 0),
        (3, 'camara', 'Carla Média', 'PB', 'PE', 20, 12, 0), (4, 'senado', 'Davi Senador', 'PB', 'PE', 20, 18, 2),
        (5, 'camara', 'Eva Poucas', 'PC', 'PE', 3, 0, 0), (6, 'camara', 'Fábio Faltou', 'PB', 'PE', 20, 10, 0)");
    $pdo->exec("INSERT INTO parlamentares_exercicios (casa, parlamentar_id, inicio, fim) VALUES
        ('camara', 1, '2023-02-01', NULL), ('camara', 2, '2023-02-01', NULL), ('camara', 3, '2023-02-01', NULL),
        ('camara', 5, '2023-02-01', NULL), ('camara', 6, '2023-02-01', NULL)");
    $stmt = $pdo->prepare("INSERT INTO votacoes_oficiais (casa, id_externo, proposicao_id, data, nominal, votos_sim, votos_nao) VALUES ('camara', 'v1', ?, '2026-12-10 20:00', TRUE, 2, 1) RETURNING id");
    $stmt->execute([$prop]);
    $v = (int) $stmt->fetchColumn();
    $ins = $pdo->prepare('INSERT INTO votos_parlamentares (votacao_id, casa, parlamentar_id, voto, partido) VALUES (?, ?, ?, ?, ?)');
    $ins->execute([$v, 'camara', 1, 'sim', 'PA']);
    $ins->execute([$v, 'camara', 2, 'nao', 'PA']);
    $ins->execute([$v, 'camara', 3, 'sim', 'PX']); // mudou de partido depois: vale o da data do voto
    $ins->execute([$v, 'camara', 5, 'obstrucao', 'PC']);

    $app = new App($pdo, new Sessao(false), new LogMailer(), relogioEm('2026-12-15 10:00'));
    $get = fn (array $q) => $app->atender(new Request('GET', '/parlamentares', $q))->corpo;
    $ordem = function (string $html, array $nomes): void {
        $pos = array_map(fn ($n) => strpos($html, $n), $nomes);
        afirmar(!in_array(false, $pos, true) && $pos === array_values(array_unique($pos)) && $pos == (function ($p) { sort($p); return $p; })($pos),
            'ordem esperada: ' . implode(', ', $nomes));
    };

    $camara = $get(['casa' => 'camara']);
    afirmar(str_contains($camara, '<h1>Deputados') && !str_contains($camara, 'Davi Senador'), 'filtro por Casa');
    $ordem($camara, ['Ana Alta', 'Bruno Baixo', 'Carla Média', 'Eva Poucas', 'Fábio Faltou']);

    $partido = $get(['partido' => 'PB']);
    afirmar(str_contains($partido, 'Carla Média') && str_contains($partido, 'Davi Senador') && !str_contains($partido, 'Ana Alta'), 'filtro por partido');
    afirmar(!str_contains($get(['partido' => 'INEXISTENTE']), '<h1>Parlamentares do'), 'partido inválido é ignorado');

    $presentes = $get(['ordem' => 'presentes']);
    $ordem($presentes, ['Ana Alta', 'Davi Senador', 'Carla Média', 'Fábio Faltou', 'Bruno Baixo']);
    afirmar(!str_contains($presentes, 'Eva Poucas'), 'menos de ' . \BoxCidadania\Parlamentares\Parlamentares::MINIMO_RANKING . ' votações fica fora do ranking');
    afirmar(str_contains($presentes, '1º'));
    $ordem($get(['ordem' => 'ausentes', 'casa' => 'camara', 'uf' => 'PE']), ['Fábio Faltou', 'Carla Média', 'Ana Alta']);

    // Partidos: soma das presenças ÷ soma das votações. PA 24/40 = 60%; PB (3 parlamentares) 40/60 = 66,7%.
    $partidos = $get(['ver' => 'partidos', 'ordem' => 'presentes']);
    $ordem($partidos, ['<strong>PB</strong>', '<strong>PA</strong>', '<strong>PC</strong>']);
    afirmar(str_contains($partidos, '60%'), 'presença do PA');
    $soCamaraPe = $get(['ver' => 'partidos', 'casa' => 'camara', 'uf' => 'PE', 'ordem' => 'ausentes']);
    $ordem($soCamaraPe, ['<strong>PC</strong>', '<strong>PB</strong>', '<strong>PA</strong>']);
    $soPa = $get(['ver' => 'partidos', 'partido' => 'PA']);
    afirmar(str_contains($soPa, '<strong>PA</strong>') && !str_contains($soPa, '<strong>PB</strong>'), 'pesquisa por partido');

    // Uma votação: voto de cada um; quem estava em exercício e não votou aparece como ausente; o senador fica de fora.
    $vot = $get(['votacao' => (string) $v]);
    afirmar(str_contains($vot, '<h1>Como votaram'), 'título da votação');
    afirmar(!str_contains($vot, 'Davi Senador'), 'só a casa da votação');
    afirmar(preg_match('/Fábio Faltou.*?voto-ausente/s', $vot) === 1, 'ausente sem registro');
    afirmar(preg_match('/Bruno Baixo.*?voto-nao/s', $vot) === 1);
    afirmar(preg_match('/Carla Média<\/a><\/td>\s*<td>PX/s', $vot) === 1, 'partido da data do voto');
    $ordem($get(['votacao' => (string) $v, 'ordem' => 'ausentes']), ['Fábio Faltou', 'Ana Alta', 'Bruno Baixo']);
    $sim = $get(['votacao' => (string) $v, 'voto' => 'sim']);
    afirmar(str_contains($sim, 'Ana Alta') && str_contains($sim, 'Carla Média') && !str_contains($sim, 'Bruno Baixo'), 'filtro pelo voto');
    $pa = $get(['votacao' => (string) $v, 'partido' => 'PA']);
    afirmar(str_contains($pa, 'Ana Alta') && !str_contains($pa, 'Carla Média'));

    $f = (new \BoxCidadania\Parlamentares\Parlamentares($pdo))->filtros(['votacao' => (string) $v]);
    $placar = (new \BoxCidadania\Parlamentares\Parlamentares($pdo))->partidosNaVotacaoPlacar(['ordem' => 'nome'] + $f);
    $porSigla = array_column($placar, null, 'partido');
    igual(['sim' => 1, 'nao' => 1, 'ausente' => 0, 'maioria' => null], array_intersect_key($porSigla['PA'], ['sim' => 1, 'nao' => 1, 'ausente' => 0, 'maioria' => 1]), 'PA empatado');
    igual([1, 1, null], [$porSigla['PB']['parlamentares'], $porSigla['PB']['ausente'], $porSigla['PB']['maioria']], 'PB: só o Fábio, ausente');
    igual('sim', $porSigla['PX']['maioria']);
    afirmar(str_contains($get(['votacao' => (string) $v, 'ver' => 'partidos']), 'Maioria'));
    afirmar(!str_contains($get(['votacao' => '999999']), 'Como votaram'), 'votação inexistente é ignorada');
});

Testes::add('página inicial: votações do dia anterior, quem faltou e partidos', function (PDO $pdo) {
    $prop = criarProposicao($pdo);
    $pdo->exec("INSERT INTO parlamentares (id, casa, nome, partido, uf) VALUES
        (11, 'camara', 'Ana A', 'PA', 'PE'), (12, 'camara', 'Bia A', 'PA', 'SP'), (13, 'camara', 'Caio A', 'PX', 'RJ'),
        (21, 'camara', 'Davi B', 'PB', 'PE'), (22, 'camara', 'Eva B', 'PB', 'BA'), (23, 'camara', 'Fábio B', 'PB', 'MG'),
        (31, 'camara', 'Gil C', 'PC', 'AC'), (41, 'camara', 'Hugo Licenciado', 'PB', 'AM'),
        (51, 'senado', 'Iara Senadora', 'PS', 'PE')");
    // Hugo estava licenciado no dia; os outros não têm período (cadastro ainda não consultado) e contam por estarem em exercício.
    $pdo->exec("INSERT INTO parlamentares_exercicios (casa, parlamentar_id, inicio, fim) VALUES ('camara', 41, '2023-02-01', '2026-12-01')");
    $votacao = function (string $casa, string $id, string $data) use ($pdo, $prop): int {
        $stmt = $pdo->prepare("INSERT INTO votacoes_oficiais (casa, id_externo, proposicao_id, data, nominal, resultado, votos_sim, votos_nao)
            VALUES (?, ?, ?, ?, true, 'aprovada', 5, 1) RETURNING id");
        $stmt->execute([$casa, $id, $prop, $data]);
        return (int) $stmt->fetchColumn();
    };
    $voto = fn (int $v, string $casa, int $p, string $voto, ?string $partido = null) => $pdo->prepare('INSERT INTO votos_parlamentares (votacao_id, casa, parlamentar_id, voto, partido) VALUES (?, ?, ?, ?, ?)')->execute([$v, $casa, $p, $voto, $partido]);

    $votacao('camara', 'antiga', '2026-12-01 20:00');       // fora da janela de 7 dias
    $votacao('camara', 'hoje', '2026-12-15 15:00');         // hoje não é "dia anterior"
    $votacao('camara', 'semana', '2026-12-09 20:00');       // dia anterior mais antigo que 10/12
    $v1 = $votacao('camara', 'v1', '2026-12-10 19:00');
    $v2 = $votacao('camara', 'v2', '2026-12-10 23:30');     // 23h30 em Brasília ainda é 10/12
    foreach ([11, 12] as $id) {
        $voto($v1, 'camara', $id, 'sim');
        $voto($v2, 'camara', $id, 'nao');
    }
    $voto($v1, 'camara', 13, 'obstrucao', 'PA');            // votou pelo PA, hoje está no PX
    $voto($v2, 'camara', 13, 'sim', 'PA');
    $voto($v1, 'camara', 21, 'sim');
    $voto($v2, 'camara', 21, 'sim');
    $voto($v1, 'camara', 22, 'sim');                         // só uma das duas: presente no dia
    $s1 = $votacao('senado', 's1', '2026-12-09 16:00');
    $voto($s1, 'senado', 51, 'ls');

    $resumo = (new \BoxCidadania\Parlamentares\VotacoesDoDia($pdo, relogioEm('2026-12-15 10:00')))->resumo();
    igual(['camara', 'senado'], array_column($resumo, 'casa'));
    $c = $resumo[0];
    igual('2026-12-10', $c['dia']->format('Y-m-d'));
    igual(['v1', 'v2'], array_map(fn ($v) => $pdo->query("SELECT id_externo FROM votacoes_oficiais WHERE id = {$v['votacao_id']}")->fetchColumn(), $c['votacoes']));
    igual(7, $c['esperados'], 'sem o licenciado');
    igual(5, $c['presentes']);
    igual(['Fábio B', 'Gil C'], array_column($c['faltaram'], 'nome'));
    igual([false, false], array_column($c['faltaram'], 'justificada'));
    $pa = $c['maior_presenca'][0];
    igual(['PA', 3, 1.0], [$pa['partido'], $pa['parlamentares'], $pa['presenca']], 'Caio conta no PA, partido da data do voto');
    igual(['PB'], array_column($c['maior_ausencia'], 'partido'), 'PC (1 deputado) fica fora; PB não se repete');
    igual(0.5, $c['maior_ausencia'][0]['presenca']); // Davi 2/2, Eva 1/2, Fábio 0/2 => 3/6

    $s = $resumo[1];
    igual('2026-12-09', $s['dia']->format('Y-m-d'));
    igual([true], array_column($s['faltaram'], 'justificada'));
    igual([], $s['maior_presenca'], 'menos de 3 senadores no partido');

    $inicio = (new App($pdo, new Sessao(false), new LogMailer(), relogioEm('2026-12-15 10:00')))->atender(new Request('GET', '/'))->corpo;
    foreach (['Votações do dia anterior', 'quinta-feira, 10/12', '5 de 7', 'Partidos com maior presença', 'Partidos com maior ausência',
        'Quem faltou (2)', 'Gil C', 'ausência justificada', 'quarta-feira, 09/12'] as $trecho) {
        afirmar(str_contains($inicio, $trecho), "falta {$trecho}");
    }
    $vazio = (new App($pdo, new Sessao(false), new LogMailer(), relogioEm('2027-03-01 10:00')))->atender(new Request('GET', '/'))->corpo;
    afirmar(str_contains($vazio, 'Nenhuma votação nominal no plenário nos últimos 7 dias'));
});

Testes::add('página do parlamentar: tudo o que o app tem (períodos, partidos, presença por ano, alinhamento, votos, autoria)', function (PDO $pdo) {
    $pdo->exec("INSERT INTO parlamentares (id, casa, nome, partido, uf, nome_civil, email) VALUES
        (70, 'camara', 'Zé Deputado', 'PB', 'PE', 'José da Silva', 'dep.ze@camara.leg.br'),
        (71, 'camara', 'Ana Colega', 'PB', 'PE', NULL, NULL), (72, 'camara', 'Bia Colega', 'PB', 'SP', NULL, NULL)");
    $pdo->exec("INSERT INTO parlamentares_exercicios (casa, parlamentar_id, inicio, fim) VALUES
        ('camara', 70, '2023-02-01', '2023-12-12'), ('camara', 70, '2024-04-12', NULL)");
    $prop = function (int $n, ?string $autor = null) use ($pdo): int {
        $stmt = $pdo->prepare("INSERT INTO proposicoes (casa, id_externo, tipo, numero, ano, ementa, autor) VALUES ('camara', ?, 'PL', ?, 2024, ?, ?) RETURNING id");
        $stmt->execute([700000 + $n, $n, "Ementa {$n}", $autor]);
        return (int) $stmt->fetchColumn();
    };
    $votacao = function (int $prop, string $id, string $data) use ($pdo): int {
        $stmt = $pdo->prepare("INSERT INTO votacoes_oficiais (casa, id_externo, proposicao_id, data, nominal, resultado) VALUES ('camara', ?, ?, ?, true, 'aprovada') RETURNING id");
        $stmt->execute([$id, $prop, $data]);
        return (int) $stmt->fetchColumn();
    };
    $voto = fn (int $v, int $p, string $voto, ?string $partido) => $pdo->prepare("INSERT INTO votos_parlamentares (votacao_id, casa, parlamentar_id, voto, partido) VALUES (?, 'camara', ?, ?, ?)")->execute([$v, $p, $voto, $partido]);
    $ori = fn (int $v, string $bancada, string $o) => $pdo->prepare('INSERT INTO orientacoes_bancadas (votacao_id, bancada, orientacao) VALUES (?, ?, ?)')->execute([$v, $bancada, $o]);

    $p1 = $prop(1, 'Zé Deputado');
    $p2 = $prop(2, 'Deputado Zé Deputado e outros');
    $p3 = $prop(3, 'Outro Autor');
    // 2023, pelo PA: votou sim; o partido (PA) votou sim; Governo orientou não.
    $v1 = $votacao($p1, 'h1', '2023-05-10 20:00');
    $voto($v1, 70, 'sim', 'PA');
    $voto($v1, 71, 'sim', 'PA');
    $voto($v1, 72, 'sim', 'PA');
    $ori($v1, 'Fdr PA-PZ', 'Sim');
    $ori($v1, 'Governo', 'Não');
    // Janeiro de 2024: licenciado, a votação não conta para ele.
    $votacao($p3, 'h2', '2024-01-20 20:00');
    // 2024, já no PB: votou não contra a maioria do PB (sim) e com o Governo (não); faltou a outra.
    $v3 = $votacao($p2, 'h3', '2024-05-10 20:00');
    $voto($v3, 70, 'nao', 'PB');
    $voto($v3, 71, 'sim', 'PB');
    $voto($v3, 72, 'sim', 'PB');
    $ori($v3, 'PB', 'Liberado');
    $ori($v3, 'Governo', 'Não');
    $votacao($p3, 'h4', '2024-06-10 20:00');
    (new \BoxCidadania\Estatisticas\Recalculo($pdo))->recalcular();

    $perfil = new \BoxCidadania\Parlamentares\PerfilParlamentar($pdo);
    igual([['partido' => 'PB', 'desde' => '2024-05-10', 'ate' => '2024-05-10', 'votos' => 1], ['partido' => 'PA', 'desde' => '2023-05-10', 'ate' => '2023-05-10', 'votos' => 1]],
        array_map(fn ($x) => ['partido' => $x['partido'], 'desde' => $x['desde'], 'ate' => $x['ate'], 'votos' => $x['votos']], $perfil->partidos('camara', 70)));
    igual([['ano' => 2024, 'votacoes' => 2, 'presente' => 1, 'justificadas' => 0], ['ano' => 2023, 'votacoes' => 1, 'presente' => 1, 'justificadas' => 0]],
        $perfil->presencaPorAno('camara', 70), 'a de janeiro/2024 (licença) não conta');
    $r = $perfil->resumoVotos('camara', 70);
    igual(['nao' => 1, 'sim' => 1], $r['por_voto']);
    igual(['total' => 2, 'iguais' => 1], $r['maioria_partido']);
    igual(['total' => 1, 'iguais' => 1], $r['orientacao_partido'], 'PA dentro da federação conta; liberado não');
    igual(['total' => 2, 'iguais' => 1], $r['orientacao_governo']);
    igual([2024, 2023], $perfil->anos('camara', 70));
    $h = $perfil->historico('camara', 70, ['ano' => 2024]);
    igual(1, $h['total']);
    igual(['nao', 'PB', 'sim', 'nao'], [$h['itens'][0]['voto'], $h['itens'][0]['partido'], $h['itens'][0]['maioria_partido'], $h['itens'][0]['orientacao_governo']]);
    igual(1, $perfil->historico('camara', 70, ['voto' => 'sim'])['total']);
    igual([2, 1], array_map(fn ($x) => (int) $x['numero'], $perfil->autoria('camara', 'Zé Deputado')), 'nome com prefixo e "e outros"');

    // Página: pública, com tudo; a comparação com o usuário só para quem entrou.
    $sessao = new Sessao(false);
    $app = new App($pdo, $sessao, new LogMailer(), relogioEm('2026-12-15 10:00'));
    $pagina = $app->atender(new Request('GET', '/parlamentar', ['casa' => 'camara', 'id' => '70']));
    igual(200, $pagina->status);
    foreach (['José da Silva', 'dep.ze@camara.leg.br', 'Períodos em exercício', '12/04/2024 a hoje', 'PA: de 10/05/2023 a 10/05/2023',
        '<span class="rotulo">Vota com o partido</span>', '1 de 2 votações', '<span class="rotulo">Vota com o Governo</span>', '1 de 2 orientações', '50% (1 de 2)', 'Todos os votos', 'PL 1/2024', 'PL 2/2024',
        'Entre na sua conta para comparar', 'parlamentar=camara:70', 'entre na sua conta pelo menu'] as $trecho) {
        afirmar(str_contains($pagina->corpo, $trecho), "falta {$trecho}");
    }
    $filtrada = $app->atender(new Request('GET', '/parlamentar', ['casa' => 'camara', 'id' => '70', 'ano' => '2023']))->corpo;
    afirmar(str_contains($filtrada, 'Todos os votos <span class="nota">(1)</span>'));

    $eleitor = eleitorPronto($pdo);
    $sessao->set('usuario_id', (int) $eleitor['id']);
    $pdo->prepare("INSERT INTO votos_cidadania (pseudonimo_usuario, proposicao_id, voto, uf) VALUES (?, ?, 'a_favor', 'PE'), (?, ?, 'contra', 'PE')")
        ->execute([$pseudo = (new \BoxCidadania\Support\Pseudonimo(str_repeat('chave-de-teste-', 4)))->usuario((int) $eleitor['id']), $p1, $pseudo, $p2]);
    $logado = $app->atender(new Request('GET', '/parlamentar', ['casa' => 'camara', 'id' => '70']))->corpo;
    afirmar(str_contains($logado, 'Votaram igual em <strong>100%</strong>'), 'a favor = sim; contra = não');
});

Testes::add('coleta: a presença é recalculada na mesma rodada em que o cadastro traz os períodos', function (PDO $pdo) {
    $fonte = new CamaraFonte(new ClienteFixture(['camara/resultados', 'camara/cadastro']));
    (new ColetorParlamentares($pdo))->coletar($fonte);
    Presenca::recalcular($pdo, 'camara', new DateTimeImmutable('2026-12-15'));
    igual(null, $pdo->query("SELECT presenca_votacoes FROM parlamentares WHERE casa = 'camara' AND id = 204500")->fetchColumn(), 'sem períodos ainda');

    // 3h da manhã: nada agendado além do cadastro pendente. Antes, a presença não rodava (closure copiava $mudou).
    $linhas = [];
    (new \BoxCidadania\Coleta\ExecucaoColeta($pdo, ['camara' => $fonte], relogioEm('2026-12-16 03:00')))
        ->rodar(false, null, null, function (string $l) use (&$linhas) { $linhas[] = $l; });
    afirmar((bool) array_filter($linhas, fn ($l) => str_contains($l, 'camara cadastro:')), implode("\n", $linhas));
    afirmar((bool) array_filter($linhas, fn ($l) => str_contains($l, 'camara presenca:')), implode("\n", $linhas));
    igual(0, (int) $pdo->query("SELECT presenca_votacoes FROM parlamentares WHERE casa = 'camara' AND id = 204500")->fetchColumn(), 'calculada (nenhuma votação)');

    // Calculada sem períodos e os períodos chegando depois por outro caminho: pendente de novo.
    $pdo->exec("UPDATE parlamentares SET presenca_votacoes = NULL WHERE casa = 'camara' AND id = 204500");
    $linhas = [];
    (new \BoxCidadania\Coleta\ExecucaoColeta($pdo, ['camara' => new CamaraFonte(new ClienteFixture([]))], relogioEm('2026-12-16 03:00')))
        ->rodar(false, null, 'presenca', function (string $l) use (&$linhas) { $linhas[] = $l; });
    afirmar((bool) array_filter($linhas, fn ($l) => str_contains($l, 'camara presenca:')), implode("\n", $linhas));
});

Testes::add('fotos: servidas pelo app, com cache, validação do conteúdo e desenho neutro quando falta', function (PDO $pdo) {
    $pasta = sys_get_temp_dir() . '/fotos-teste-' . bin2hex(random_bytes(4));
    $pdo->exec("INSERT INTO parlamentares (id, casa, nome, foto_url) VALUES
        (1, 'camara', 'Com foto', 'https://www.camara.leg.br/internet/deputado/bandep/1.jpg'),
        (2, 'senado', 'Outro site', 'https://exemplo.com/2.jpg'),
        (3, 'senado', 'Falha', 'https://www.senado.leg.br/senadores/img/fotos-oficiais/senador3.jpg')");
    $jpeg = "\xFF\xD8\xFF\xE0" . str_repeat('x', 100);
    $chamadas = [];
    $baixar = function (string $url) use (&$chamadas, $jpeg) {
        $chamadas[] = $url;
        return str_contains($url, 'bandep') ? ['tipo' => 'image/jpeg', 'corpo' => $jpeg] : null;
    };
    $fotos = new \BoxCidadania\Parlamentares\FotoParlamentar($pdo, $pasta, $baixar);

    igual(['image/jpeg', $jpeg], array_values(array_slice($fotos->foto('camara', 1), 0, 2)));
    $fotos->foto('camara', 1);
    igual(1, count($chamadas), 'segunda vez vem do cache');
    igual('image/svg+xml', $fotos->foto('senado', 2)['tipo'], 'host fora das casas não é baixado');
    igual('image/svg+xml', $fotos->foto('senado', 3)['tipo']);
    $fotos->foto('senado', 3);
    igual(2, count($chamadas), 'depois de uma falha, espera antes de tentar de novo');
    igual('image/svg+xml', $fotos->foto('camara', 999)['tipo']);

    igual(null, \BoxCidadania\Parlamentares\FotoParlamentar::validar('<html>bloqueado</html>', 200, 'image/jpeg'), 'HTML disfarçado não passa');
    igual(null, \BoxCidadania\Parlamentares\FotoParlamentar::validar($jpeg, 403, 'image/jpeg'));
    igual('image/png', \BoxCidadania\Parlamentares\FotoParlamentar::validar("\x89PNG\r\n", 200, 'text/plain')['tipo']);

    // Página aponta para /foto (mesmo endereço do app, dentro da política de segurança).
    $app = new App($pdo, new Sessao(false), new LogMailer(), relogioEm('2026-12-16 10:00'));
    $pagina = $app->atender(new Request('GET', '/parlamentar', ['casa' => 'camara', 'id' => '1']))->corpo;
    afirmar(str_contains($pagina, 'src="/cidadania/foto?casa=camara&amp;id=1"'), 'img aponta para o app');
    afirmar(!str_contains($pagina, 'camara.leg.br/internet'), 'nada de link direto para a foto');
    $r = $app->atender(new Request('GET', '/foto', ['casa' => 'x', 'id' => '1']));
    igual([200, 'image/svg+xml'], [$r->status, $r->cabecalhos['Content-Type']]);
    array_map('unlink', glob($pasta . '/*') ?: []);
    @rmdir($pasta);
});
