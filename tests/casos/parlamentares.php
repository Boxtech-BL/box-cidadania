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
    igual([3, null, null, null], $c[1], 'sem períodos em exercício a presença fica nula');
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
    afirmar(str_contains($semUf->corpo, 'Escolha um estado'));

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
        'senador6001.jpg', 'Presença nas votações', 'Nenhuma votação nominal com registro'] as $trecho) {
        afirmar(str_contains($pagina->corpo, $trecho), "falta {$trecho}");
    }
    igual(404, $app->atender(new Request('GET', '/parlamentar', ['casa' => 'senado', 'id' => '999']))->status);
    igual(404, $app->atender(new Request('GET', '/parlamentar', ['casa' => 'x', 'id' => '6001']))->status);
});
