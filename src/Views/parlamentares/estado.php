<?php
use BoxCidadania\Pauta\PautaSemana;
use BoxCidadania\Parlamentares\Parlamentares;
use BoxCidadania\Support\Grafico;
use BoxCidadania\Votacao\VotacaoService;

/**
 * Lista de parlamentares com filtros (Casa, estado, partido, votação), rankings de presença e visão por partido.
 * @var array{casa: string, uf: string, partido: string, ordem: string, ver: string, votacao: int, voto: string} $f
 * @var array<string, mixed>|null $votacao @var list<array<string, mixed>> $votacoes @var list<string> $partidos
 * @var bool $doUsuario @var array<string, mixed>|null $lista @var list<array<string, mixed>> $votos
 * @var list<array<string, mixed>> $placarPartidos @var list<array<string, mixed>> $porPartido
 */
$nomeUf = '';
foreach ($ufs as $u) {
    if ($u['sigla'] === $f['uf']) {
        $nomeUf = $u['nome'];
    }
}
$casas = ['' => 'Câmara e Senado', 'camara' => 'Câmara (deputados)', 'senado' => 'Senado (senadores)'];
$cargo = ['camara' => 'Deputado(a)', 'senado' => 'Senador(a)'];
$data = static fn ($d) => (new DateTimeImmutable((string) $d))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d/m/Y');
$rotuloVotacao = static fn (array $v): string => $data($v['data']) . ' · ' . ($v['casa'] === 'senado' ? 'Senado' : 'Câmara') . ' · '
    . PautaSemana::identificacao($v) . ($v['descricao'] ? ' · ' . mb_strimwidth((string) $v['descricao'], 0, 70, '…') : '');
// Links mantêm os filtros atuais; a página volta para 1 quando algo muda.
$link = static function (array $mudar = []) use ($url, $f): string {
    $q = array_filter($mudar + $f, static fn ($v) => $v !== '' && $v !== 0 && $v !== null);
    if (($q['pagina'] ?? 0) === 1) {
        unset($q['pagina']);
    }
    if (($q['ordem'] ?? '') === 'nome') {
        unset($q['ordem']);
    }
    if (($q['ver'] ?? '') === 'parlamentares') {
        unset($q['ver']);
    }
    if (!empty($q['votacao'])) {
        unset($q['casa']); // a casa vem da votação
    }
    return $url('/parlamentares') . '?' . http_build_query($q + ['todos' => 1]);
};
$pct = static fn (int $parte, int $total): string => $total > 0 ? VotacaoService::percentual($parte, $total) : '-';
$classeCategoria = ['sim' => 'sim', 'nao' => 'nao', 'abstencao' => 'abstencao', 'obstrucao' => 'outros', 'outros' => 'outros', 'justificada' => 'ausente', 'ausente' => 'ausente'];
$ranking = $f['ordem'] !== 'nome';

if ($doUsuario) {
    $titulo = 'Seus parlamentares';
} elseif ($votacao) {
    $titulo = 'Como votaram: ' . PautaSemana::identificacao($votacao);
} else {
    $partes = array_filter([$f['casa'] === 'camara' ? 'Deputados' : ($f['casa'] === 'senado' ? 'Senadores' : 'Parlamentares'),
        $f['partido'] !== '' ? 'do ' . $f['partido'] : '', $nomeUf !== '' ? 'de ' . $nomeUf : '']);
    $titulo = implode(' ', $partes);
}
?>
<h1><?= e($titulo) ?><?= $f['uf'] !== '' ? ' <span class="nota">(' . e($f['uf']) . ')</span>' : '' ?></h1>

<nav class="abas" aria-label="Ver por">
  <a href="<?= e($link(['ver' => 'parlamentares'])) ?>"<?= $f['ver'] === 'parlamentares' ? ' aria-current="page"' : '' ?>>Parlamentares</a>
  <a href="<?= e($link(['ver' => 'partidos', 'voto' => ''])) ?>"<?= $f['ver'] === 'partidos' ? ' aria-current="page"' : '' ?>>Partidos</a>
</nav>

<form method="get" action="<?= e($url('/parlamentares')) ?>" class="filtros">
  <input type="hidden" name="ver" value="<?= e($f['ver']) ?>">
  <input type="hidden" name="todos" value="1">
  <label>Votação
    <select name="votacao">
      <option value="">Nenhuma (presença no período)</option>
      <?php $temEscolhida = false; foreach ($votacoes as $v): $temEscolhida = $temEscolhida || (int) $v['votacao_id'] === $f['votacao']; ?>
        <option value="<?= (int) $v['votacao_id'] ?>"<?= (int) $v['votacao_id'] === $f['votacao'] ? ' selected' : '' ?>><?= e($rotuloVotacao($v)) ?></option>
      <?php endforeach; ?>
      <?php if ($votacao && !$temEscolhida): ?><option value="<?= (int) $votacao['votacao_id'] ?>" selected><?= e($rotuloVotacao($votacao)) ?></option><?php endif; ?>
    </select>
  </label>
  <label>Casa
    <select name="casa"<?= $votacao ? ' disabled' : '' ?>>
      <?php foreach ($casas as $valor => $rotulo): ?>
        <option value="<?= e($valor) ?>"<?= $valor === $f['casa'] ? ' selected' : '' ?>><?= e($rotulo) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>Estado
    <select name="uf">
      <option value="">Todos</option>
      <?php foreach ($ufs as $u): ?>
        <option value="<?= e($u['sigla']) ?>"<?= $u['sigla'] === $f['uf'] ? ' selected' : '' ?>><?= e($u['nome']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>Partido
    <select name="partido">
      <option value="">Todos</option>
      <?php foreach ($partidos as $sigla): ?>
        <option value="<?= e($sigla) ?>"<?= $sigla === $f['partido'] ? ' selected' : '' ?>><?= e($sigla) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php if ($votacao && $f['ver'] === 'parlamentares'): ?>
    <label>Voto
      <select name="voto">
        <option value="">Todos</option>
        <?php foreach (Parlamentares::CATEGORIAS as $valor => $rotulo): ?>
          <option value="<?= e($valor) ?>"<?= $valor === $f['voto'] ? ' selected' : '' ?>><?= e($rotulo) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  <?php endif; ?>
  <label>Ordem
    <select name="ordem">
      <?php foreach (Parlamentares::ORDENS as $valor => $rotulo): ?>
        <option value="<?= e($valor) ?>"<?= $valor === $f['ordem'] ? ' selected' : '' ?>><?= e($rotulo) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <button type="submit" class="botao">Filtrar</button>
</form>
<?php if ($doUsuario): ?>
  <p class="nota">Mostrando o seu estado. <a href="<?= e($link(['uf' => ''])) ?>">Ver todos os estados</a>.</p>
<?php endif; ?>

<?php if ($votacao): ?>
  <?php /* ---------- Uma votação: voto de cada parlamentar ou placar por partido ---------- */ ?>
  <ul class="cartoes">
    <?php $v = $votacao; $quandoTexto = $data($votacao['data']) . ' · ' . Parlamentares::CASAS[$votacao['casa']]; $extraResumo = null; $extraCorpo = null; $resumoSimples = false; $semVerVotos = true;
      require __DIR__ . '/../votacao/_cartao_votacao.php'; $semVerVotos = false; ?>
  </ul>

  <?php if ($f['ver'] === 'partidos'): ?>
    <?php if ($placarPartidos === []): ?>
      <p class="vazio">Nenhum partido encontrado com esses filtros.</p>
    <?php else: ?>
      <div class="rolagem">
        <table class="tabela">
          <caption class="nota">Partido na data da votação. Presença = quem registrou voto (inclusive "presente sem voto") entre os que estavam em exercício no dia.</caption>
          <thead><tr><?php if ($ranking): ?><th>#</th><?php endif; ?><th>Partido</th><th>Sim</th><th>Não</th><th>Abst.</th><th>Obstr.</th><th>Sem voto</th><th>Ausentes</th><th>Presença</th><th>Maioria</th></tr></thead>
          <tbody>
            <?php foreach ($placarPartidos as $i => $x): ?>
              <tr>
                <?php if ($ranking): ?><td><?= $i + 1 ?>º</td><?php endif; ?>
                <td><a href="<?= e($link(['ver' => 'parlamentares', 'partido' => $x['partido']])) ?>"><strong><?= e($x['partido']) ?></strong></a> <span class="nota">(<?= (int) $x['parlamentares'] ?>)</span></td>
                <td><?= (int) $x['sim'] ?></td><td><?= (int) $x['nao'] ?></td><td><?= (int) $x['abstencao'] ?></td><td><?= (int) $x['obstrucao'] ?></td>
                <td><?= (int) $x['outros'] ?></td>
                <td><?= (int) $x['ausente'] + (int) $x['justificada'] ?><?= $x['justificada'] ? ' <span class="nota">(' . (int) $x['justificada'] . ' just.)</span>' : '' ?></td>
                <td><strong><?= e($pct((int) $x['presentes'], (int) $x['parlamentares'])) ?></strong></td>
                <td><?= $x['maioria'] ? e(Parlamentares::CATEGORIAS[$x['maioria']]) : '<span class="nota">empate</span>' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  <?php else: ?>
    <?php
    $contagem = array_fill_keys(array_keys(Parlamentares::CATEGORIAS), 0);
    foreach ($votos as $l) {
        $contagem[$l['categoria']]++;
    }
    ?>
    <p><strong><?= count($votos) ?></strong> <?= count($votos) === 1 ? 'parlamentar' : 'parlamentares' ?> com esses filtros:
      <?= e(implode(', ', array_map(static fn ($c, $n) => Parlamentares::CATEGORIAS[$c] . ' ' . $n, array_keys(array_filter($contagem)), array_filter($contagem)))) ?>.</p>
    <?= Grafico::barra(array_map(static fn ($c, $n) => [Parlamentares::CATEGORIAS[$c], $n, $classeCategoria[$c]], array_keys($contagem), $contagem), 'Votos com esses filtros', true, 'grossa') ?>
    <?php if ($votos === []): ?>
      <p class="vazio">Nenhum parlamentar encontrado com esses filtros.</p>
    <?php else: ?>
      <div class="rolagem">
        <table class="tabela">
          <caption class="nota">Partido na data da votação. Estava em exercício no dia e não tem registro = ausente.</caption>
          <thead><tr><th>Parlamentar</th><th>Partido</th><th>UF</th><th>Voto</th></tr></thead>
          <tbody>
            <?php foreach ($votos as $l): ?>
              <tr>
                <td><a href="<?= e($url('/parlamentar?casa=' . $l['casa'] . '&id=' . (int) $l['id'])) ?>"><?= e($l['nome']) ?></a></td>
                <td><?= e($l['partido'] ?? '-') ?></td>
                <td><?= e($l['uf'] ?? '-') ?></td>
                <td><span class="selo voto-<?= e($classeCategoria[$l['categoria']]) ?>"><?= e(Parlamentares::CATEGORIAS[$l['categoria']]) ?></span>
                  <?php if ($l['voto'] !== null && !isset(Parlamentares::CATEGORIAS[$l['voto']])): ?><span class="nota"><?= e(VotacaoService::VOTOS_PARLAMENTAR[$l['voto']] ?? $l['voto']) ?></span><?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  <?php endif; ?>
  <p class="nota">Fonte: dados abertos da <?= e(Parlamentares::CASAS[$votacao['casa']]) ?>. <a href="<?= e($url('/proposicao?id=' . (int) $votacao['proposicao_id'])) ?>">Ver a proposição</a>.</p>

<?php elseif ($f['ver'] === 'partidos'): ?>
  <?php /* ---------- Presença no período, somada por partido ---------- */ ?>
  <?php if ($porPartido === []): ?>
    <p class="vazio">Nenhum partido encontrado com esses filtros.</p>
  <?php else: ?>
    <div class="rolagem">
      <table class="tabela">
        <caption class="nota">Presença do partido = presenças de todos os seus parlamentares em exercício ÷ votações nominais em que cada um deveria estar.</caption>
        <thead><tr><?php if ($ranking): ?><th>#</th><?php endif; ?><th>Partido</th><th>Deputados</th><th>Senadores</th><th>Votações</th><th>Presença</th><th>Ausências</th><th>Justificadas</th></tr></thead>
        <tbody>
          <?php foreach ($porPartido as $i => $x): ?>
            <tr>
              <?php if ($ranking): ?><td><?= $i + 1 ?>º</td><?php endif; ?>
              <td><a href="<?= e($link(['ver' => 'parlamentares', 'partido' => $x['partido']])) ?>"><strong><?= e($x['partido']) ?></strong></a></td>
              <td><?= (int) $x['deputados'] ?></td>
              <td><?= (int) $x['senadores'] ?></td>
              <td><?= (int) $x['votacoes'] ?></td>
              <td><strong><?= e($pct((int) $x['presente'], (int) $x['votacoes'])) ?></strong>
                <?php if ($x['votacoes'] > 0): ?><?= Grafico::barra([['Presente', (int) $x['presente'], 'sim'], ['Ausente', (int) $x['votacoes'] - (int) $x['presente'], 'ausente']], 'Presença', false) ?><?php endif; ?></td>
              <td><?= (int) $x['votacoes'] - (int) $x['presente'] ?></td>
              <td><?= (int) $x['justificadas'] ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if (array_sum(array_column($porPartido, 'sem_presenca')) > 0): ?>
      <p class="nota"><?= (int) array_sum(array_column($porPartido, 'sem_presenca')) ?> parlamentares ainda sem presença calculada não entram na soma.</p>
    <?php endif; ?>
  <?php endif; ?>
  <?php require __DIR__ . '/_regra_presenca.php'; ?>
  <p class="nota">Fonte: dados abertos da Câmara dos Deputados e do Senado Federal.</p>

<?php else: ?>
  <?php /* ---------- Parlamentares em exercício, com ranking de presença ---------- */ ?>
  <p><strong><?= (int) $lista['total'] ?></strong> <?= $lista['total'] === 1 ? 'parlamentar' : 'parlamentares' ?>
    <?= $ranking ? '(no ranking só entra quem tem pelo menos ' . Parlamentares::MINIMO_RANKING . ' votações no período)' : '' ?></p>
  <?php if ($lista['itens'] === []): ?>
    <p class="vazio">Nenhum parlamentar encontrado com esses filtros. A lista é atualizada uma vez por semana.</p>
  <?php else: ?>
    <ol class="parlamentares" start="<?= (int) $lista['inicio'] + 1 ?>">
      <?php foreach ($lista['itens'] as $i => $parl): $pres = Parlamentares::presenca($parl); $tamanho = 48; ?>
        <li>
          <?php require __DIR__ . '/_foto.php'; ?>
          <div>
            <?php if ($ranking): ?><span class="posicao"><?= (int) $lista['inicio'] + $i + 1 ?>º</span><?php endif; ?>
            <a href="<?= e($url('/parlamentar?casa=' . $parl['casa'] . '&id=' . (int) $parl['id'])) ?>"><strong><?= e($parl['nome']) ?></strong></a>
            <span class="nota"><?= e($cargo[$parl['casa']] . ' · ' . trim(($parl['partido'] ?? '') . ' - ' . $parl['uf'], ' -')) ?></span>
            <br><span class="nota">Presença: <?= $pres['percentual'] !== null ? '<strong>' . e($pres['percentual']) . '</strong> (' . e($pres['texto']) . ')' : e($pres['texto']) ?></span>
            <?php if ((int) ($parl['presenca_votacoes'] ?? 0) > 0): ?>
              <?= Grafico::barra([['Presente', (int) $parl['presenca_presente'], 'sim'], ['Ausente', (int) $parl['presenca_votacoes'] - (int) $parl['presenca_presente'], 'ausente']], 'Presença', false) ?>
            <?php endif; ?>
            <?php if ($parl['email']): ?><br><a class="nota" href="mailto:<?= e($parl['email']) ?>"><?= e($parl['email']) ?></a><?php endif; ?>
            <?php if ($parl['telefone']): ?><span class="nota"> · <?= e($parl['telefone']) ?></span><?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ol>
    <?php if ($lista['paginas'] > 1): ?>
      <nav class="paginacao" aria-label="Páginas">
        <?php if ($lista['pagina'] > 1): ?><a href="<?= e($link(['pagina' => $lista['pagina'] - 1])) ?>">Anteriores</a><?php endif; ?>
        <span>Página <?= (int) $lista['pagina'] ?> de <?= (int) $lista['paginas'] ?></span>
        <?php if ($lista['pagina'] < $lista['paginas']): ?><a href="<?= e($link(['pagina' => $lista['pagina'] + 1])) ?>">Próximas</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
  <?php require __DIR__ . '/_regra_presenca.php'; ?>
  <p class="nota">Fonte: dados abertos da Câmara dos Deputados e do Senado Federal.<?= $ranking ? '' : ' Ordem alfabética.' ?></p>
<?php endif; ?>
