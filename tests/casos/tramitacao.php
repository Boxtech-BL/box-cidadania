<?php

declare(strict_types=1);

use BoxCidadania\App;
use BoxCidadania\Coleta\Camara\CamaraFonte;
use BoxCidadania\Coleta\Senado\SenadoFonte;
use BoxCidadania\Estatisticas\ConsultaEstatisticas;
use BoxCidadania\Estatisticas\Recalculo;
use BoxCidadania\Http\Request;
use BoxCidadania\Http\Sessao;
use BoxCidadania\Mail\LogMailer;
use BoxCidadania\Tramitacao\ColetorTramitacao;
use BoxCidadania\Tramitacao\Desfecho;

Testes::add('tramitação: desfecho, fora da Casa e projeto vetado lidos do texto', function (PDO $pdo) {
    igual('sancionada', Desfecho::deSituacao('PL', 'Transformado em Norma Jurídica'));
    igual('sancionada_veto_parcial', Desfecho::deSituacao('PL', 'TRANSFORMADA EM NORMA JURÍDICA COM VETO PARCIAL'));
    igual('promulgada', Desfecho::deSituacao('PEC', 'Transformado em Norma Jurídica'));
    igual('convertida', Desfecho::deSituacao('MPV', 'Transformado em Norma Jurídica'));
    igual('vetada_total', Desfecho::deSituacao('PL', 'Vetado totalmente'));
    igual('aguardando_sancao', Desfecho::deSituacao('PL', 'Aguardando Remessa à Sanção'));
    igual('veto_em_analise', Desfecho::deSituacao('PL', 'Aguardando Apreciação do Veto'));
    igual('perdeu_eficacia', Desfecho::deSituacao('MPV', 'Perdeu a Eficácia'));
    igual('arquivada', Desfecho::deSituacao('PL', 'ARQUIVADA AO FINAL DA LEGISLATURA'));
    igual(null, Desfecho::deSituacao('PL', 'Aguardando Parecer do Relator na Comissão'));
    igual(null, Desfecho::deSituacao('PL', 'Pronta para Pauta'));

    afirmar(Desfecho::foraDaCasa('Aguardando Apreciação pelo Senado Federal', 'camara'));
    afirmar(Desfecho::foraDaCasa('REMETIDA À CÂMARA DOS DEPUTADOS', 'senado'));
    afirmar(!Desfecho::foraDaCasa('Aguardando Designação de Relator(a)', 'camara'));

    igual(['tipo' => 'PL', 'numero' => 2402, 'ano' => 2023],
        Desfecho::alvoDoVeto('Veto Parcial aposto ao Projeto de Lei nº 2.402, de 2023, que "Dispõe sobre..."'));
    igual(['tipo' => 'PLV', 'numero' => 12, 'ano' => 2024],
        Desfecho::alvoDoVeto('Veto Total aposto ao Projeto de Lei de Conversão nº 12, de 2024 (oriundo da Medida Provisória nº 1.200)'));
    igual(['tipo' => 'PLP', 'numero' => 68, 'ano' => 2024],
        Desfecho::alvoDoVeto('Veto Parcial aposto ao Projeto de Lei Complementar nº 68, de 2024, que "Institui o IBS"'));
    igual(['tipo' => 'PL', 'numero' => 8254, 'ano' => 2014],
        Desfecho::alvoDoVeto('Veto Total aposto ao Projeto de Lei do Senado nº 332, de 2011 (nº 8.254/2014, na Câmara dos Deputados), que "Concede"'));
    igual(['tipo' => 'PLN', 'numero' => 4, 'ano' => 2023],
        Desfecho::alvoDoVeto('Veto Parcial aposto ao Projeto de Lei do Congresso Nacional nº 4, de 2023, que "Dispõe sobre a LDO"'));
    igual(null, Desfecho::alvoDoVeto('Mensagem qualquer'));

    igual('mantido', Desfecho::deliberacaoVeto('MANTIDA_MATE'));
    igual('derrubado', Desfecho::deliberacaoVeto('REJEITADO_PLENARIO'));
    igual('derrubado_parcial', Desfecho::deliberacaoVeto('MANTIDO_PARCIALMENTE'));
    igual(null, Desfecho::deliberacaoVeto(null));
});

/** Fontes com respostas montadas aqui (as URLs de /processo só diferem na query). */
function fontesTramitacao(): array
{
    $camara = new ClienteFixture([], [
        '#/proposicoes/501/relacionadas#' => ['dados' => [
            ['siglaTipo' => 'EMC'], ['siglaTipo' => 'EMP'], ['siglaTipo' => 'EMC-A'], ['siglaTipo' => 'PRLP'], ['siglaTipo' => 'EMA'],
        ]],
        '#/proposicoes/501$#' => ['dados' => [
            'id' => 501, 'siglaTipo' => 'PL', 'numero' => 10, 'ano' => 2022, 'dataApresentacao' => '2022-03-01T10:00',
            'statusProposicao' => ['dataHora' => '2023-01-10T15:00', 'descricaoSituacao' => 'Aguardando Parecer'],
        ]],
        '#/proposicoes/502/relacionadas#' => ['dados' => []],
        '#/proposicoes/502$#' => ['dados' => [
            'id' => 502, 'siglaTipo' => 'PL', 'numero' => 2402, 'ano' => 2023, 'dataApresentacao' => '2023-05-02T10:00',
            'statusProposicao' => ['dataHora' => '2024-01-12T00:00', 'descricaoSituacao' => 'Transformado em Norma Jurídica'],
        ]],
        '#/proposicoes/503#' => ['dados' => [
            'id' => 503, 'siglaTipo' => 'PL', 'numero' => 30, 'ano' => 2024, 'dataApresentacao' => '2024-02-01T10:00',
            'statusProposicao' => ['dataHora' => '2024-06-01T00:00', 'descricaoSituacao' => 'Aguardando Apreciação pelo Senado Federal'],
        ]],
    ]);
    $senado = new ClienteFixture([], [
        '#/processo\?sigla=VET&ano=2024#' => [[
            'id' => 8615115, 'identificacao' => 'VET 2/2024', 'dataApresentacao' => '2024-01-15', 'dataDeliberacao' => '2024-05-09',
            'siglaTipoDeliberacao' => 'REJEITADO_PLENARIO', 'normaGerada' => 'Lei nº 14.810 de 12/01/2024',
            'ementa' => 'Veto Parcial aposto ao Projeto de Lei nº 2.402, de 2023, que "Dispõe sobre cargos"',
        ], [
            'id' => 8615200, 'identificacao' => 'VET 9/2024', 'dataApresentacao' => '2024-03-01',
            'ementa' => 'Veto Total aposto ao Projeto de Lei nº 999, de 2023, que "Outra coisa"',
        ]],
        '#/processo\?sigla=VET#' => [],
        '#/processo\?codigoMateria=601#' => [[
            'id' => 9001, 'codigoMateria' => 601, 'tramitando' => 'Sim', 'dataApresentacao' => '2024-04-01',
            'situacaoAtual' => 'MATÉRIA COM A RELATORIA', 'dataSituacaoAtual' => '2024-05-01',
        ]],
        '#/processo/9001$#' => ['autuacoes' => [['situacoes' => [
            ['descricao' => 'AGUARDANDO DESIGNAÇÃO DO RELATOR', 'inicio' => '2024-04-02'],
            ['descricao' => 'MATÉRIA COM A RELATORIA', 'inicio' => '2024-05-20'],
        ]]]],
        '#/processo/emenda\?codigoMateria=601#' => [['id' => 1], ['id' => 2], ['id' => 3]],
        '#/processo\?codigoMateria=602#' => [[
            'id' => 9002, 'codigoMateria' => 602, 'tramitando' => 'Não', 'dataApresentacao' => '2024-04-01',
            'dataDeliberacao' => '2024-04-10', 'siglaTipoDeliberacao' => 'APROVADA_NO_PLENARIO',
            'normaGerada' => 'Lei nº 15.000 de 01/05/2024',
        ]],
        '#/processo/emenda\?codigoMateria=602#' => [],
    ]);
    return [new CamaraFonte($camara, 'https://camara.test/api/v2'), new SenadoFonte($senado, 'https://senado.test/dadosabertos'), $senado];
}

function proposicaoTram(PDO $pdo, string $casa, int $idExterno, string $tipo, int $numero, int $ano): int
{
    $stmt = $pdo->prepare('INSERT INTO proposicoes (casa, id_externo, tipo, numero, ano, ementa, votacao_aberta) VALUES (?, ?, ?, ?, ?, ?, false) RETURNING id');
    $stmt->execute([$casa, $idExterno, $tipo, $numero, $ano, "Ementa do {$tipo} {$numero}/{$ano}"]);
    return (int) $stmt->fetchColumn();
}

Testes::add('tramitação: fontes leem apresentação, andamento, emendas, desfecho e vetos', function (PDO $pdo) {
    [$camara, $senado] = fontesTramitacao();
    $t = $camara->tramitacao(501, 'PL', 10, 2022, true);
    igual(['2022-03-01', '2023-01-10', 'Aguardando Parecer', true, false, null, 3],
        [$t['data_apresentacao'], $t['ultima_movimentacao_em']->format('Y-m-d'), $t['situacao'], $t['em_tramitacao'], $t['fora_da_casa'], $t['desfecho'], $t['emendas']]);
    $t = $camara->tramitacao(502, 'PL', 2402, 2023, false);
    igual([false, 'sancionada', null], [$t['em_tramitacao'], $t['desfecho'], $t['emendas']]);
    $t = $camara->tramitacao(503, 'PL', 30, 2024, false);
    igual([true, true], [$t['em_tramitacao'], $t['fora_da_casa']], 'seguiu para o Senado');

    $t = $senado->tramitacao(601, 'PL', 1, 2024, true);
    igual(['2024-04-01', '2024-05-20', 'Matéria com a relatoria', true, 3, null],
        [$t['data_apresentacao'], $t['ultima_movimentacao_em']->format('Y-m-d'), $t['situacao'], $t['em_tramitacao'], $t['emendas'], $t['aprovacao_plenario']]);
    $t = $senado->tramitacao(602, 'PL', 2, 2024, true);
    igual([false, 'sancionada', 'Lei nº 15.000 de 01/05/2024', '2024-04-10', 0],
        [$t['em_tramitacao'], $t['desfecho'], $t['norma_gerada'], $t['aprovacao_plenario'], $t['emendas']]);

    $vetos = $senado->vetos(2024);
    igual(2, count($vetos));
    igual([false, 'derrubado', ['tipo' => 'PL', 'numero' => 2402, 'ano' => 2023]], [$vetos[0]['total'], $vetos[0]['deliberacao'], $vetos[0]['alvo']]);
    igual([true, null], [$vetos[1]['total'], $vetos[1]['deliberacao']]);
    igual([], $camara->vetos(2024));
});

Testes::add('tramitação: coletor grava, liga vetos e a página mostra os rankings', function (PDO $pdo) {
    [$camara, $senado] = fontesTramitacao();
    $parada = proposicaoTram($pdo, 'camara', 501, 'PL', 10, 2022);
    $lei = proposicaoTram($pdo, 'camara', 502, 'PL', 2402, 2023);
    $noSenado = proposicaoTram($pdo, 'camara', 503, 'PL', 30, 2024);
    $relatoria = proposicaoTram($pdo, 'senado', 601, 'PL', 1, 2024);
    $aprovada = proposicaoTram($pdo, 'senado', 602, 'PL', 2, 2024);
    proposicaoTram($pdo, 'camara', 504, 'REQ', 5, 2024);

    afirmar(ColetorTramitacao::temPendentes($pdo, 'camara'));
    $r = (new ColetorTramitacao($pdo))->coletar($camara);
    igual([3, 0, 0], [$r['atualizadas'], $r['falhas'], $r['restantes']], 'REQ fica de fora');
    afirmar(!ColetorTramitacao::temPendentes($pdo, 'camara'), 'nada vencido logo depois');

    // Votação do texto na Câmara: aprovação 300 dias depois da apresentação; a do requerimento não conta.
    $pdo->prepare("INSERT INTO votacoes_oficiais (casa, id_externo, proposicao_id, data, descricao, resultado, nominal)
        VALUES ('camara', 'r1', ?, '2023-05-10 15:00-03', 'Aprovado o Requerimento de urgência', 'aprovada', false),
               ('camara', 't1', ?, '2023-06-01 15:00-03', 'Aprovado o Projeto de Lei nº 2.402, de 2023', 'aprovada', false)")
        ->execute([$lei, $lei]);

    $r = (new ColetorTramitacao($pdo))->coletar($senado);
    igual([2, 2], [$r['vetos'], $r['atualizadas']]);
    igual($lei, (int) $pdo->query('SELECT proposicao_id FROM vetos WHERE id = 8615115')->fetchColumn(), 'veto ligado ao projeto');
    afirmar(!ColetorTramitacao::temPendentes($pdo, 'senado'));

    (new Recalculo($pdo))->recalcular();
    $c = new ConsultaEstatisticas($pdo);
    $f = ConsultaEstatisticas::filtros([]);

    $paradas = $c->maisParadas($f);
    igual([$parada, $relatoria], array_map('intval', array_column($paradas, 'proposicao_id')), 'a que foi ao Senado fica de fora');

    $rapidas = array_column($c->maisRapidas($f), 'dias_ate_aprovacao', 'proposicao_id');
    igual([$aprovada => 9, $lei => 30], array_map('intval', $rapidas), 'Senado pela data da fonte; Câmara pela votação do texto');
    igual([$lei], array_map('intval', array_keys(array_column($c->maisRapidas(ConsultaEstatisticas::filtros(['casa' => 'camara'])), null, 'proposicao_id'))));

    $emendas = $c->emendas($f);
    igual(['proposicoes' => 5, 'emendas' => 6, 'com_emendas' => 2], $emendas['total']);
    igual([$relatoria, $parada], array_map('intval', array_column($emendas['lista'], 'proposicao_id')), 'empate: a mais recente primeiro');

    $desfechos = $c->desfechos($f);
    igual(['sancionada' => 2], $desfechos, 'o PL 2402 tem veto parcial, mas a situação da Câmara manda');

    $vetos = $c->vetos($f);
    igual([2, 1, ['derrubado' => 1, 'pendente' => 1]], [$vetos['total'], $vetos['parciais'], $vetos['contagem']]);
    igual('VET 2/2024', $vetos['derrubados'][0]['identificacao']);
    igual(1, $c->vetos(ConsultaEstatisticas::filtros(['de' => '2024-02-01']))['total']);

    $pagina = (new App($pdo, new Sessao(false), new LogMailer()))->atender(new Request('GET', '/estatisticas'))->corpo;
    afirmar(str_contains($pagina, 'Paradas há mais tempo') && str_contains($pagina, 'PL 10/2022'));
    afirmar(str_contains($pagina, 'Aprovadas mais rápido') && str_contains($pagina, '9 dias'));
    afirmar(str_contains($pagina, 'VET 2/2024') && str_contains($pagina, 'Veto derrubado'));
    afirmar(!str_contains($pagina, 'Em preparação'));
});

Testes::add('tramitação: execução abandonada vira falha e a tramitação só usa o tempo que sobra', function (PDO $pdo) {
    $pdo->exec("INSERT INTO coleta_execucoes (casa, tipo, iniciada_em) VALUES ('senado', 'tramitacao', now() - interval '1 hour'),
        ('camara', 'pauta', now() - interval '1 minute')");
    igual(1, (new \BoxCidadania\Coleta\RegistroColeta($pdo))->fecharAbandonadas());
    igual([false, false], $pdo->query("SELECT sucesso, terminada_em IS NULL FROM coleta_execucoes WHERE tipo = 'tramitacao'")->fetch(PDO::FETCH_NUM));
    afirmar((bool) $pdo->query("SELECT terminada_em IS NULL FROM coleta_execucoes WHERE tipo = 'pauta'")->fetchColumn(), 'a recente continua aberta');

    [$camara] = fontesTramitacao();
    proposicaoTram($pdo, 'camara', 501, 'PL', 10, 2022);
    $linhas = [];
    $saida = static function (string $l) use (&$linhas): void {
        $linhas[] = $l;
    };
    // Sem tempo na chamada: não roda e avisa.
    (new \BoxCidadania\Coleta\ExecucaoColeta($pdo, ['camara' => $camara], relogioEm('2026-12-15 03:00'), null, 20, 45))
        ->rodar(false, null, 'tramitacao', $saida);
    afirmar(str_contains(implode("\n", $linhas), 'sem tempo nesta chamada'), implode("\n", $linhas));
    afirmar(ColetorTramitacao::temPendentes($pdo, 'camara'));

    // Com tempo: roda e recalcula estat_proposicoes.
    $linhas = [];
    (new \BoxCidadania\Coleta\ExecucaoColeta($pdo, ['camara' => $camara], relogioEm('2026-12-15 03:00'), null, 140, 45))
        ->rodar(false, null, 'tramitacao', $saida);
    $texto = implode("\n", $linhas);
    afirmar(str_contains($texto, 'camara tramitacao: {') && str_contains($texto, 'estatisticas: {"proposicoes":1}'), $texto);
    afirmar(!ColetorTramitacao::temPendentes($pdo, 'camara'));
});
