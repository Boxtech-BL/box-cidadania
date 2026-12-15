<?php
use BoxCidadania\Estatisticas\ConsultaEstatisticas as C;
use BoxCidadania\Pauta\PautaSemana;
use BoxCidadania\Votacao\Materias;
use BoxCidadania\Votacao\VotacaoService;

$titulo = 'Estatísticas';
$nomesCasa = ['camara' => 'Câmara', 'senado' => 'Senado'];
$votosParl = VotacaoService::VOTOS_PARLAMENTAR;
$num = static fn ($n): string => $n === null ? '-' : number_format((int) $n, 0, ',', '.');
$pct = static fn ($parte, $total): string => VotacaoService::percentual($parte === null ? null : (int) $parte, $total === null ? null : (int) $total);
$dia = static fn ($d): string => (new DateTimeImmutable((string) $d))->format('d/m/Y');
$quando = static fn ($d): string => (new DateTimeImmutable((string) $d))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d/m/Y \à\s H\hi');
$link = static fn (array $extra) => $url('/estatisticas') . '?' . http_build_query(array_filter($extra + $filtros, static fn ($v) => $v !== '' && $v !== null));
$placar = static function (array $v) use ($num): string {
    if ($v['sim'] === null && $v['nao'] === null) {
        return $v['nominal'] || $v['secreta'] ? 'placar não informado' : 'votação simbólica';
    }
    $t = $num($v['sim']) . ' Sim × ' . $num($v['nao']) . ' Não';
    if ((int) $v['abstencao'] > 0) {
        $t .= ' · ' . $num($v['abstencao']) . ' abst.';
    }
    if ((int) $v['outros'] > 0) {
        $t .= ' · ' . $num($v['outros']) . ' outros';
    }
    return $t;
};
$votacao = static function (array $v) use ($url, $nomesCasa, $dia): string {
    $res = ['aprovada' => 'aprovada', 'rejeitada' => 'rejeitada'][$v['resultado'] ?? ''] ?? ($v['resultado'] ?: 'sem resultado');
    return '<a href="' . e($url('/proposicao?id=' . (int) $v['proposicao_id'])) . '">' . e(PautaSemana::identificacao($v)) . '</a>'
        . ' <span class="nota">' . e($nomesCasa[$v['casa']] ?? $v['casa']) . ', ' . e($dia($v['dia'])) . ', ' . e($res) . '</span>';
};
$filtrado = array_filter(['de' => $filtros['de'], 'ate' => $filtros['ate'], 'casa' => $filtros['casa'], 'tipo' => $filtros['tipo'],
    'resultado' => $filtros['resultado'], 'partido' => $filtros['partido'], 'parlamentar' => $filtros['parlamentar']]) !== [];
?>
<h1>Estatísticas das votações</h1>
<p class="nota">Votações reais no plenário da Câmara e do Senado sobre projetos de lei (PL), propostas de emenda à Constituição (PEC),
  projetos de lei complementar (PLP), medidas provisórias (MPV e PLV) e projetos de decreto legislativo (PDL).
  Requerimentos e outros itens de procedimento não entram. Nada da consulta do app aparece aqui.
  <?php if ($atualizacao): ?>Atualizado em <?= e($quando($atualizacao['atualizado_em'])) ?>, a cada coleta.<?php else: ?>Ainda sem dados: as estatísticas aparecem depois da próxima coleta.<?php endif; ?>
  <?php if ($periodo['de']): ?>Dados de <?= e($dia($periodo['de'])) ?> a <?= e($dia($periodo['ate'])) ?>.<?php endif; ?></p>

<details class="tipos">
  <summary>O que é cada tipo de proposição</summary>
  <dl class="ficha">
    <?php foreach (Materias::DESCRICOES as $tipo => $texto): ?>
      <dt><abbr title="<?= e(Materias::NOMES[$tipo]) ?>"><?= e($tipo) ?></abbr></dt>
      <dd><strong><?= e(Materias::NOMES[$tipo]) ?>.</strong> <?= e($texto) ?></dd>
    <?php endforeach; ?>
  </dl>
</details>

<form method="get" action="<?= e($url('/estatisticas')) ?>" class="filtros" role="search">
  <label>De <input type="date" name="de" value="<?= e($filtros['de']) ?>" min="<?= e((string) $periodo['de']) ?>" max="<?= e((string) $periodo['ate']) ?>"></label>
  <label>Até <input type="date" name="ate" value="<?= e($filtros['ate']) ?>" min="<?= e((string) $periodo['de']) ?>" max="<?= e((string) $periodo['ate']) ?>"></label>
  <label>Casa
    <select name="casa">
      <option value="">Câmara e Senado</option>
      <?php foreach ($nomesCasa as $v => $n): ?><option value="<?= e($v) ?>" <?= $filtros['casa'] === $v ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Tipo
    <select name="tipo">
      <option value="">Todos</option>
      <?php foreach (Materias::NOMES as $v => $n): ?><option value="<?= e($v) ?>" <?= $filtros['tipo'] === $v ? 'selected' : '' ?>><?= e($v . ' - ' . $n) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Resultado
    <select name="resultado">
      <option value="">Todos</option>
      <?php foreach (C::RESULTADOS as $v => $n): ?><option value="<?= e($v) ?>" <?= $filtros['resultado'] === $v ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Partido
    <select name="partido">
      <option value="">Todos</option>
      <?php foreach ($listaPartidos as $pt): ?><option value="<?= e($pt) ?>" <?= $filtros['partido'] === $pt ? 'selected' : '' ?>><?= e($pt) ?></option><?php endforeach; ?>
    </select>
  </label>
  <?php if ($parlamentar): ?>
    <label>Deputado ou senador
      <select name="parlamentar">
        <option value="<?= e($filtros['parlamentar']) ?>" selected><?= e($parlamentar['nome']) ?></option>
        <option value="">Todos (limpar)</option>
      </select>
    </label>
  <?php else: ?>
    <label>Deputado ou senador <input type="search" name="nome" value="<?= e($filtros['nome']) ?>" placeholder="Parte do nome"></label>
  <?php endif; ?>
  <label>Voto
    <select name="voto">
      <option value="">Qualquer</option>
      <?php foreach (C::VOTOS as $v => $n): ?><option value="<?= e($v) ?>" <?= $filtros['voto'] === $v ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?>
    </select>
  </label>
  <button type="submit" class="botao">Filtrar</button>
</form>
<p class="nota">O filtro de voto vale para o deputado ou senador escolhido. Sem ele, vale para a maioria do partido escolhido.
  <?php if ($filtrado): ?><a href="<?= e($url('/estatisticas')) ?>">Limpar filtros</a><?php endif; ?></p>
<?php if ($filtros['voto'] !== '' && !$parlamentar && $filtros['partido'] === ''): ?>
  <p class="alerta">Escolha um deputado, senador ou partido para filtrar pelo voto.</p>
<?php endif; ?>

<?php if ($candidatos !== []): ?>
  <div class="alerta">
    <p>Mais de um parlamentar com esse nome. Escolha:</p>
    <ul>
      <?php foreach ($candidatos as $c): ?>
        <li><a href="<?= e($link(['nome' => '', 'parlamentar' => $c['casa'] . ':' . $c['id']])) ?>"><?= e($c['nome']) ?></a>
          <span class="nota"><?= e(trim(($c['partido'] ?? '') . '-' . ($c['uf'] ?? ''), '-')) ?>, <?= e($nomesCasa[$c['casa']]) ?><?= $c['em_exercicio'] ? '' : ', fora do mandato' ?></span></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php elseif ($filtros['nome'] !== '' && !$parlamentar): ?>
  <p class="alerta">Nenhum deputado ou senador com votos registrados tem esse nome. Digite pelo menos 3 letras.</p>
<?php endif; ?>

<?php if ($parlamentar): $pv = $parlamentar['votos']; ?>
  <section>
    <h2><?= e($parlamentar['nome']) ?> <small class="nota"><?= e(trim(($parlamentar['partido'] ?? '') . '-' . ($parlamentar['uf'] ?? ''), '-')) ?>, <?= e($nomesCasa[$parlamentar['casa']]) ?><?= $parlamentar['em_exercicio'] ? '' : ', fora do mandato' ?></small></h2>
    <?php if ($pv['total'] === 0): ?>
      <p class="vazio">Nenhum voto registrado nas votações deste filtro.</p>
    <?php else: ?>
      <p>Votou em <?= $num($pv['total']) ?> votações nominais deste filtro:
        <?= $num($pv['sim']) ?> Sim (<?= $pct($pv['sim'], $pv['total']) ?>), <?= $num($pv['nao']) ?> Não (<?= $pct($pv['nao'], $pv['total']) ?>),
        <?= $num($pv['abstencao']) ?> abstenções e <?= $num($pv['outros']) ?> obstruções ou outros registros.</p>
    <?php endif; ?>
    <?php if (isset($parlamentar['presenca_votacoes']) && $parlamentar['presenca_votacoes'] !== null && (int) $parlamentar['presenca_votacoes'] > 0): ?>
      <p>Presença nas votações nominais do mandato<?= !empty($parlamentar['presenca_desde']) ? ' desde ' . e($dia($parlamentar['presenca_desde'])) : '' ?>:
        <strong><?= $pct($parlamentar['presenca_presente'], $parlamentar['presenca_votacoes']) ?></strong>
        (<?= $num($parlamentar['presenca_presente']) ?> de <?= $num($parlamentar['presenca_votacoes']) ?>).</p>
    <?php endif; ?>
  </section>
<?php endif; ?>

<section>
  <h2>Resumo</h2>
  <?php if ($resumo['total'] === 0): ?>
    <p class="vazio">Nenhuma votação com esses filtros.</p>
  <?php else: ?>
    <p><?= $num($resumo['total']) ?> votações sobre <?= $num($resumo['proposicoes']) ?> proposições, <?= $num($resumo['nominais']) ?> delas nominais (com o voto de cada parlamentar):
      <?= $num($resumo['aprovadas']) ?> aprovadas e <?= $num($resumo['rejeitadas']) ?> rejeitadas.</p>
    <div class="rolagem">
      <table class="tabela">
        <thead><tr><th>Tipo</th><th>Votações</th><th>Nominais</th><th>Aprovadas</th><th>Rejeitadas</th><th>Proposições</th></tr></thead>
        <tbody>
          <?php foreach ($resumo['por_tipo'] as $t): ?>
            <tr><td><abbr title="<?= e(Materias::NOMES[$t['tipo']] ?? '') ?>"><?= e($t['tipo']) ?></abbr></td><td><?= $num($t['total']) ?></td><td><?= $num($t['nominais']) ?></td>
              <td><?= $num($t['aprovadas']) ?></td><td><?= $num($t['rejeitadas']) ?></td><td><?= $num($t['proposicoes']) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="nota">Uma proposição costuma ter várias votações: o texto principal, destaques, emendas e requerimentos sobre ela.
      "Aprovada" e "rejeitada" se referem a cada votação, não ao destino final da proposição.</p>
  <?php endif; ?>
</section>

<section>
  <h2>Votações mais disputadas</h2>
  <p class="nota">As de menor diferença entre os votos Sim e Não, em proporção dos dois somados. Exemplo: 250 × 240 é uma diferença de 2%.
    Só entram votações com pelo menos <?= C::MINIMO_DISPUTA ?> votos Sim ou Não.</p>
  <?php if ($disputadas === []): ?>
    <p class="vazio">Nenhuma votação com placar nesses filtros.</p>
  <?php else: ?>
    <ol class="ranking">
      <?php foreach ($disputadas as $v): ?>
        <li><?= $votacao($v) ?><br><strong><?= e($placar($v)) ?></strong> · diferença de <?= $num($v['margem']) ?> votos (<?= e(number_format((float) $v['margem_pct'], 1, ',', '.')) ?>%)
          <?php if ($v['descricao']): ?><br><span class="nota"><?= e(mb_strimwidth((string) $v['descricao'], 0, 180, '…')) ?></span><?php endif; ?></li>
      <?php endforeach; ?>
    </ol>
  <?php endif; ?>
</section>

<section>
  <h2>Votações com mais votos</h2>
  <p class="nota">As de maior participação: mais votos registrados (Sim, Não, abstenção, obstrução e outros). Câmara e Senado aparecem
    separados porque a Câmara tem 513 cadeiras e o Senado 81.</p>
  <?php foreach ($participacao as $casa => $listaCasa): ?>
    <h3><?= e($nomesCasa[$casa]) ?></h3>
    <?php if ($listaCasa === []): ?>
      <p class="vazio">Nenhuma votação com placar nesses filtros.</p>
    <?php else: ?>
      <ol class="ranking">
        <?php foreach ($listaCasa as $v): ?>
          <li><?= $votacao($v) ?><br><strong><?= $num($v['total_votos']) ?> votos</strong> · <?= e($placar($v)) ?></li>
        <?php endforeach; ?>
      </ol>
    <?php endif; ?>
  <?php endforeach; ?>
</section>

<section>
  <h2>Votos por partido</h2>
  <?php if ($partidos === []): ?>
    <p class="vazio">Nenhuma votação nominal nesses filtros.</p>
  <?php else: ?>
    <p class="nota">Soma dos votos dos parlamentares de cada partido nas votações nominais do filtro. "Com o resultado" é a parte das votações em que a
      maioria do partido votou como o plenário decidiu (Sim na aprovada, Não na rejeitada). O partido é o da época do voto; quando a coleta não o
      registrou, é o partido atual do parlamentar.</p>
    <div class="rolagem">
      <table class="tabela">
        <thead><tr><th>Partido</th><th>Votações</th><th>Sim</th><th>Não</th><th>Abst.</th><th>Outros</th><th>Com o resultado</th></tr></thead>
        <tbody>
          <?php foreach ($partidos as $pt): $soma = (int) $pt['sim'] + (int) $pt['nao'] + (int) $pt['abstencao'] + (int) $pt['outros']; ?>
            <tr>
              <td><a href="<?= e($link(['partido' => $pt['partido'], 'pagina' => ''])) ?>"><?= e($pt['partido']) ?></a></td>
              <td><?= $num($pt['votacoes']) ?></td>
              <td><?= $num($pt['sim']) ?> <span class="nota"><?= $pct($pt['sim'], $soma) ?></span></td>
              <td><?= $num($pt['nao']) ?> <span class="nota"><?= $pct($pt['nao'], $soma) ?></span></td>
              <td><?= $num($pt['abstencao']) ?></td>
              <td><?= $num($pt['outros']) ?></td>
              <td><?= $pct($pt['com_resultado'], $pt['comparaveis']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<section id="votacoes">
  <h2>Votações</h2>
  <?php if ($lista['itens'] === []): ?>
    <p class="vazio">Nenhuma votação com esses filtros.</p>
  <?php else: ?>
    <p class="nota"><?= $lista['total'] === 1 ? '1 votação' : e($num($lista['total']) . ' votações') ?>, das mais recentes para as mais antigas.</p>
    <ul class="pauta">
      <?php foreach ($lista['itens'] as $v): ?>
        <li>
          <strong><?= $votacao($v) ?></strong>
          <span class="selo"><?= e($placar($v)) ?></span>
          <?php if ($parlamentar): ?>
            <span class="selo meu-voto"><?= e($parlamentar['nome']) ?>: <?= e($votosParl[$v['voto_parlamentar'] ?? ''] ?? ($v['voto_parlamentar'] ? ucfirst((string) $v['voto_parlamentar']) : 'sem registro')) ?></span>
          <?php endif; ?>
          <?php if (!empty($v['placar_partido'])): $pp = $v['placar_partido']; ?>
            <span class="selo meu-voto"><?= e($filtros['partido']) ?>: <?= $num($pp['sim']) ?> Sim, <?= $num($pp['nao']) ?> Não<?= (int) $pp['abstencao'] + (int) $pp['outros'] > 0 ? ', ' . $num((int) $pp['abstencao'] + (int) $pp['outros']) . ' outros' : '' ?></span>
          <?php endif; ?>
          <p><?= e(mb_strimwidth((string) ($v['descricao'] ?: $v['ementa']), 0, 240, '…')) ?></p>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($lista['paginas'] > 1): ?>
      <nav class="paginacao" aria-label="Páginas">
        <?php if ($lista['pagina'] > 1): ?><a href="<?= e($link(['pagina' => $lista['pagina'] - 1]) . '#votacoes') ?>">Anteriores</a><?php endif; ?>
        <span>Página <?= (int) $lista['pagina'] ?> de <?= (int) $lista['paginas'] ?></span>
        <?php if ($lista['pagina'] < $lista['paginas']): ?><a href="<?= e($link(['pagina' => $lista['pagina'] + 1]) . '#votacoes') ?>">Próximas</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</section>

<section>
  <h2>Em preparação</h2>
  <p class="nota">Tempo de tramitação (propostas há mais tempo paradas e as aprovadas mais rápido), número de emendas, sanção, veto e veto derrubado
    dependem de dados que a coleta ainda não busca. Eles entram numa próxima atualização.</p>
</section>
