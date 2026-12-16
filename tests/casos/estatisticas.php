<?php

declare(strict_types=1);

use BoxCidadania\App;
use BoxCidadania\Estatisticas\ConsultaEstatisticas;
use BoxCidadania\Estatisticas\Recalculo;
use BoxCidadania\Http\Request;
use BoxCidadania\Http\Sessao;
use BoxCidadania\Mail\LogMailer;

/**
 * Votação no plenário com votos individuais.
 * @param array<int, string> $votos parlamentar_id => voto
 */
function votacaoEstat(PDO $pdo, string $casa, string $tipo, int $numero, string $data, ?string $resultado, array $votos, ?array $placar = null): int
{
    $stmt = $pdo->prepare('INSERT INTO proposicoes (casa, id_externo, tipo, numero, ano, ementa, votacao_aberta) VALUES (?, ?, ?, ?, 2025, ?, false)
        ON CONFLICT (casa, id_externo) DO UPDATE SET tipo = EXCLUDED.tipo RETURNING id');
    $stmt->execute([$casa, 900000 + $numero, $tipo, $numero, "Ementa do {$tipo} {$numero}"]);
    $prop = (int) $stmt->fetchColumn();
    $stmt = $pdo->prepare('INSERT INTO votacoes_oficiais (casa, id_externo, proposicao_id, data, descricao, resultado, nominal, secreta, votos_sim, votos_nao, abstencoes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id');
    $stmt->execute([$casa, "v{$numero}-" . md5($data), $prop, $data, "Votação nominal do {$tipo} {$numero}", $resultado,
        $votos !== [] ? 'true' : 'false', $placar !== null && $votos === [] ? 'true' : 'false', $placar[0] ?? null, $placar[1] ?? null, $placar[2] ?? null]);
    $id = (int) $stmt->fetchColumn();
    foreach ($votos as $parl => $voto) {
        $pdo->prepare('INSERT INTO votos_parlamentares (votacao_id, casa, parlamentar_id, voto) VALUES (?, ?, ?, ?)')->execute([$id, $casa, $parl, $voto]);
    }
    return $id;
}

/** 3 deputados (2 do PT e 1 do PL) e 2 senadores, e cinco votações. */
function cenarioEstat(PDO $pdo): array
{
    foreach ([[1, 'camara', 'Ana Souza', 'PT', 'PE'], [2, 'camara', 'Bruno Lima', 'PT', 'SP'], [3, 'camara', 'Célia Rocha', 'PL', 'RJ'],
        [4, 'camara', 'Ana Paula Melo', 'PL', 'BA'], [10, 'senado', 'José Antônio', 'MDB', 'PE'], [11, 'senado', 'Maria Silva', 'PSD', 'SP']] as [$id, $casa, $nome, $partido, $uf]) {
        $pdo->prepare('INSERT INTO parlamentares (id, casa, nome, partido, uf) VALUES (?, ?, ?, ?, ?)')->execute([$id, $casa, $nome, $partido, $uf]);
    }
    return [
        // 2 × 1: margem 33,33%
        'pl1' => votacaoEstat($pdo, 'camara', 'PL', 1, '2025-03-10 15:00-03', 'aprovada', [1 => 'sim', 2 => 'sim', 3 => 'nao', 4 => 'obstrucao']),
        // 1 × 1: empate, margem 0
        'pec2' => votacaoEstat($pdo, 'camara', 'PEC', 2, '2025-06-01 15:00-03', 'rejeitada', [1 => 'sim', 2 => 'abstencao', 3 => 'nao']),
        // requerimento: fica de fora
        'req' => votacaoEstat($pdo, 'camara', 'REQ', 3, '2025-06-01 16:00-03', 'aprovada', [1 => 'sim', 2 => 'sim', 3 => 'sim']),
        // simbólica
        'mpv4' => votacaoEstat($pdo, 'camara', 'MPV', 4, '2025-07-01 15:00-03', 'aprovada', []),
        // Senado nominal e secreta
        'pl5' => votacaoEstat($pdo, 'senado', 'PL', 5, '2025-08-01 15:00-03', 'aprovada', [10 => 'sim', 11 => 'nao']),
        'pdl6' => votacaoEstat($pdo, 'senado', 'PDL', 6, '2025-09-01 15:00-03', 'rejeitada', [], [30, 40, 1]),
    ];
}

Testes::add('estatísticas: recálculo conta placar, margem e partidos, sem requerimentos', function (PDO $pdo) {
    $v = cenarioEstat($pdo);
    $r = (new Recalculo($pdo))->recalcular();
    igual(5, $r['votacoes'], 'REQ fica de fora');

    $linha = fn (int $id) => $pdo->query("SELECT * FROM estat_votacoes WHERE votacao_id = {$id}")->fetch(PDO::FETCH_ASSOC);
    $pl1 = $linha($v['pl1']);
    igual([2, 1, 0, 1, 4, 1], [$pl1['sim'], $pl1['nao'], $pl1['abstencao'], $pl1['outros'], $pl1['total_votos'], $pl1['margem']]);
    igual('33.33', (string) $pl1['margem_pct']);
    igual('2025-03-10', $pl1['dia']);
    igual('0.00', (string) $linha($v['pec2'])['margem_pct']);
    $mpv = $linha($v['mpv4']);
    igual([null, null, null], [$mpv['sim'], $mpv['total_votos'], $mpv['margem_pct']], 'simbólica sem placar');
    $pdl = $linha($v['pdl6']);
    igual([30, 40, 1, 71, 10], [$pdl['sim'], $pdl['nao'], $pdl['abstencao'], $pdl['total_votos'], $pdl['margem']], 'secreta usa o placar da fonte');

    $pt = $pdo->query("SELECT * FROM estat_partido_votacao WHERE votacao_id = {$v['pl1']} AND partido = 'PT'")->fetch(PDO::FETCH_ASSOC);
    igual([2, 0, 'sim'], [$pt['sim'], $pt['nao'], $pt['maioria']]);
    $pl = $pdo->query("SELECT * FROM estat_partido_votacao WHERE votacao_id = {$v['pl1']} AND partido = 'PL'")->fetch(PDO::FETCH_ASSOC);
    igual([1, 1, null], [$pl['nao'], $pl['outros'], $pl['maioria']], 'empate no partido fica sem maioria');

    // Recalcular de novo não duplica.
    igual(5, (new Recalculo($pdo))->recalcular()['votacoes']);
    igual(5, (int) $pdo->query('SELECT count(*) FROM estat_votacoes')->fetchColumn());
});

Testes::add('estatísticas: filtros, rankings e parlamentar', function (PDO $pdo) {
    $v = cenarioEstat($pdo);
    (new Recalculo($pdo))->recalcular();
    $c = new ConsultaEstatisticas($pdo);
    $f = static fn (array $q) => ConsultaEstatisticas::filtros($q);

    $resumo = $c->resumo($f([]));
    igual([5, 3, 3, 2], [$resumo['total'], $resumo['nominais'], $resumo['aprovadas'], $resumo['rejeitadas']]);
    igual(['PL', 'PEC', 'MPV', 'PDL'], array_column($resumo['por_tipo'], 'tipo'), 'ordem dos tipos');

    igual(2, $c->resumo($f(['casa' => 'senado']))['total']);
    igual(1, $c->resumo($f(['tipo' => 'pec']))['total']);
    igual(3, $c->resumo($f(['de' => '2025-06-01', 'ate' => '2025-08-01']))['total']);
    igual(3, $c->resumo($f(['de' => '2025-08-01', 'ate' => '2025-06-01']))['total'], 'datas invertidas');
    igual(2, $c->resumo($f(['resultado' => 'rejeitada']))['total']);
    igual('', $f(['de' => '2025-02-30', 'tipo' => 'REQ', 'casa' => 'x', 'partido' => "PT'; --"])['de'] . $f(['tipo' => 'REQ'])['tipo']);

    // Mais disputadas: o empate (PEC 2) não entra porque tem menos de 10 votos Sim + Não; a secreta do Senado entra.
    igual([$v['pdl6']], array_map('intval', array_column($c->maisDisputadas($f([])), 'votacao_id')));
    igual([$v['pl1'], $v['pec2']], array_map('intval', array_column($c->maiorParticipacao($f([]), 'camara'), 'votacao_id')));
    igual([$v['pdl6'], $v['pl5']], array_map('intval', array_column($c->maiorParticipacao($f([]), 'senado'), 'votacao_id')));

    // Partido e voto da maioria do partido.
    igual(2, $c->resumo($f(['partido' => 'PT']))['total']);
    igual(1, $c->resumo($f(['partido' => 'pt', 'voto' => 'sim']))['total']);
    $partidos = array_column($c->porPartido($f(['casa' => 'camara'])), null, 'partido');
    igual(['PT', 'PL'], array_keys($partidos));
    igual([3, 0], [(int) $partidos['PT']['sim'], (int) $partidos['PT']['nao']]);
    igual([1, 1], [(int) $partidos['PT']['com_resultado'], (int) $partidos['PT']['comparaveis']], 'PT votou sim na aprovada; empate na PEC não conta');

    // Parlamentar.
    $ana = $c->parlamentar($f(['parlamentar' => 'camara:1']));
    igual('Ana Souza', $ana['nome']);
    igual(['sim' => 2, 'nao' => 0, 'abstencao' => 0, 'outros' => 0, 'total' => 2], $ana['votos']);
    igual(1, $c->resumo($f(['parlamentar' => 'camara:2', 'voto' => 'abstencao']))['total']);
    igual(1, $c->resumo($f(['parlamentar' => 'camara:4', 'voto' => 'outros']))['total']);
    $lista = $c->lista($f(['parlamentar' => 'camara:3', 'partido' => 'PL']), 1);
    igual(2, $lista['total']);
    igual('nao', $lista['itens'][0]['voto_parlamentar']);
    igual(1, $lista['itens'][0]['placar_partido']['nao']);

    igual(['Ana Paula Melo', 'Ana Souza'], array_column($c->buscarParlamentares('ana'), 'nome'));
    igual(['José Antônio'], array_column($c->buscarParlamentares('jose antonio'), 'nome'), 'sem acento');
    igual([], $c->buscarParlamentares('an'), 'mínimo de 3 letras');
    igual(['MDB', 'PL', 'PSD', 'PT'], $c->partidos());
});

Testes::add('estatísticas: página pública com filtros e busca por nome', function (PDO $pdo) {
    $app = new App($pdo, new Sessao(false), new LogMailer());
    $vazia = $app->atender(new Request('GET', '/estatisticas'));
    igual(200, $vazia->status);
    afirmar(str_contains($vazia->corpo, 'depois da próxima coleta'), 'aviso de sem dados');
    afirmar(str_contains($vazia->corpo, 'Proposta de emenda à Constituição'), 'explica os tipos');

    cenarioEstat($pdo);
    (new Recalculo($pdo))->recalcular();
    $pagina = $app->atender(new Request('GET', '/estatisticas'))->corpo;
    afirmar(str_contains($pagina, 'PDL 6/2025'), 'ranking');
    afirmar(str_contains($pagina, 'Votações mais disputadas') && str_contains($pagina, 'Votações com mais votos'));
    afirmar(!str_contains($pagina, 'REQ 3'), 'sem requerimento');

    // Busca com vários resultados lista para escolher; com um só, já escolhe.
    $varios = $app->atender(new Request('GET', '/estatisticas', ['nome' => 'ana']))->corpo;
    afirmar(str_contains($varios, 'Mais de um parlamentar'), 'lista para escolher');
    $um = $app->atender(new Request('GET', '/estatisticas', ['nome' => 'célia']))->corpo;
    afirmar(str_contains($um, 'Votou em 2 votações nominais'), 'parlamentar escolhido');
    afirmar(str_contains($um, 'Célia Rocha: Não'), 'voto na lista');

    $filtro = $app->atender(new Request('GET', '/estatisticas', ['casa' => 'senado', 'tipo' => 'PL', 'de' => 'lixo<script>']))->corpo;
    afirmar(str_contains($filtro, 'PL 5/2025') && !str_contains($filtro, 'PEC 2/2025'));
    afirmar(!str_contains($filtro, 'lixo<script>'));
});

Testes::add('estatísticas: rankings só com a votação do texto, salvo pedido; "sem partido" unificado', function (PDO $pdo) {
    $pdo->prepare("INSERT INTO parlamentares (id, casa, nome, partido, uf) VALUES (?, 'camara', ?, ?, 'PE')")->execute([71, 'Um', 'S.PART.']);
    $pdo->prepare("INSERT INTO parlamentares (id, casa, nome, partido, uf) VALUES (?, 'camara', ?, ?, 'PE')")->execute([72, 'Dois', 'S/Partido']);
    $votos = [];
    for ($i = 1; $i <= 12; $i++) {
        $votos[100 + $i] = $i <= 6 ? 'sim' : 'nao';
        $pdo->prepare("INSERT INTO parlamentares (id, casa, nome, partido, uf) VALUES (?, 'camara', ?, 'PT', 'PE')")->execute([100 + $i, "P{$i}"]);
    }
    $req = votacaoEstat($pdo, 'camara', 'PL', 50, '2025-05-01 15:00-03', 'aprovada', $votos + [71 => 'sim', 72 => 'sim']);
    $pdo->prepare("UPDATE votacoes_oficiais SET descricao = 'Aprovado o Requerimento de urgência' WHERE id = ?")->execute([$req]);
    (new Recalculo($pdo))->recalcular();
    $c = new ConsultaEstatisticas($pdo);

    igual([], array_column($c->maisDisputadas(ConsultaEstatisticas::filtros([])), 'votacao_id'), 'requerimento fora');
    igual([$req], array_map('intval', array_column($c->maisDisputadas(ConsultaEstatisticas::filtros(['todas' => '1'])), 'votacao_id')));
    igual(['PT', 'SEM PARTIDO'], $c->partidos());
});
