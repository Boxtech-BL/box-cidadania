<?php
$titulo = 'Proposições';
$nomesCasa = ['camara' => 'Câmara', 'senado' => 'Senado'];
$votos = \BoxCidadania\Votacao\VotacaoService::VOTOS;
$consulta = static fn (array $extra) => '?' . http_build_query(array_filter($extra + $filtros, static fn ($v) => $v !== '' && $v !== null));
?>
<h1>Proposições</h1>
<p class="nota">Projetos de lei, propostas de emenda à Constituição, projetos de lei complementar, medidas provisórias e projetos de decreto legislativo que passaram pela pauta do plenário. Requerimentos e outros itens de procedimento não entram.</p>

<form method="get" action="<?= e($url('/proposicoes')) ?>" class="filtros" role="search">
  <label>Busca <input type="search" name="q" value="<?= e($filtros['q']) ?>" placeholder="Tema, texto ou PL 1234/2026"></label>
  <label>Casa
    <select name="casa">
      <option value="">Câmara e Senado</option>
      <?php foreach ($nomesCasa as $v => $n): ?><option value="<?= e($v) ?>" <?= $filtros['casa'] === $v ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Tipo
    <select name="tipo">
      <option value="">Todos</option>
      <?php foreach (\BoxCidadania\Votacao\Materias::NOMES as $v => $n): ?><option value="<?= e($v) ?>" <?= strtoupper($filtros['tipo']) === $v ? 'selected' : '' ?>><?= e($v . ' - ' . $n) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Votação no app
    <select name="situacao">
      <option value="">Abertas e encerradas</option>
      <option value="abertas" <?= $filtros['situacao'] === 'abertas' ? 'selected' : '' ?>>Abertas</option>
      <option value="encerradas" <?= $filtros['situacao'] === 'encerradas' ? 'selected' : '' ?>>Encerradas</option>
    </select>
  </label>
  <button type="submit" class="botao">Filtrar</button>
</form>

<?php if ($lista['itens'] === []): ?>
  <p class="vazio">Nenhuma proposição encontrada com esses filtros.</p>
<?php else: ?>
  <p class="nota"><?= $lista['total'] === 1 ? '1 proposição' : e($lista['total'] . ' proposições') ?></p>
  <ul class="pauta">
    <?php foreach ($lista['itens'] as $item): ?>
      <li>
        <strong><?php require __DIR__ . '/_identificacao.php'; ?></strong>
        <span class="nota"><?= e($nomesCasa[$item['casa']] ?? $item['casa']) ?></span>
        <?= $item['aberta'] ? '<span class="selo">votação aberta</span>' : '<span class="selo pendente">encerrada</span>' ?>
        <?php if (isset($meusVotos[(int) $item['id']])): ?><span class="selo meu-voto">seu voto: <?= e(mb_strtolower($votos[$meusVotos[(int) $item['id']]])) ?></span><?php endif; ?>
        <p><?= e($item['resumo'] !== null && $item['resumo_revisado_em'] !== null ? $item['resumo'] : $item['ementa']) ?></p>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php if ($lista['paginas'] > 1): ?>
    <nav class="paginacao" aria-label="Páginas">
      <?php if ($lista['pagina'] > 1): ?><a href="<?= e($url('/proposicoes') . $consulta(['pagina' => $lista['pagina'] - 1])) ?>">Anteriores</a><?php endif; ?>
      <span>Página <?= (int) $lista['pagina'] ?> de <?= (int) $lista['paginas'] ?></span>
      <?php if ($lista['pagina'] < $lista['paginas']): ?><a href="<?= e($url('/proposicoes') . $consulta(['pagina' => $lista['pagina'] + 1])) ?>">Próximas</a><?php endif; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>
