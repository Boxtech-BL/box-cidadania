<?php

declare(strict_types=1);

use BoxCidadania\App;
use BoxCidadania\Http\Request;
use BoxCidadania\Http\Sessao;
use BoxCidadania\Mail\LogMailer;
use BoxCidadania\Pauta\PautaSemana;

Testes::add('pauta da semana: sessões com itens na ordem, sem retirados nem adiados', function (PDO $pdo) {
    coletarPautaCamara($pdo, 'rodada1', '2026-11-23 10:00');
    $sessoes = (new PautaSemana($pdo, relogioEm('2026-11-23 10:00')))->sessoes();
    igual(['70001', '70003', '70004'], array_column($sessoes, 'evento_id'));
    igual('2026-11-24 13:55', $sessoes[0]['data_sessao']->format('Y-m-d H:i'));
    igual([1, 2], array_slice(array_map(fn ($i) => $i['ordem'], $sessoes[0]['itens']), 0, 2));
    igual('PL 1001/2026', PautaSemana::identificacao($sessoes[0]['itens'][0]));
    igual([], $sessoes[1]['itens'], 'pauta não divulgada');

    $pdo->exec("UPDATE pauta_itens SET situacao_item = 'retirado' WHERE evento_id = '70001' AND ordem = 1");
    $sessoes = (new PautaSemana($pdo, relogioEm('2026-11-23 10:00')))->sessoes();
    afirmar(!in_array(1, array_map(fn ($i) => $i['ordem'], $sessoes[0]['itens']), true), 'retirado some');

    igual([], (new PautaSemana($pdo, relogioEm('2026-12-20 10:00')))->sessoes(), 'fora da janela');
});

Testes::add('pauta da semana: página inicial sem sessões mostra o aviso', function (PDO $pdo) {
    $app = new App($pdo, new Sessao(false), new LogMailer());
    $pagina = $app->atender(new Request('GET', '/'));
    igual(200, $pagina->status);
    afirmar(str_contains($pagina->corpo, 'Nenhuma sessão deliberativa marcada'), 'aviso de vazio');
});
