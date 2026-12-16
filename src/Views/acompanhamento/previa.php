<?php
use BoxCidadania\Acompanhamento\Periodo;

/** @var array{periodo: Periodo, itens: list<array<string, mixed>>, proposicoes: list<array<string, mixed>>, novidade: bool, assunto: string, texto: string} $previa @var string $frequencia @var bool $temLista */
$titulo = 'Prévia do relatório';
?>
<h1><?= e($titulo) ?></h1>
<p><a href="<?= e($url('/acompanhar')) ?>">Voltar para Acompanhar</a></p>
<form method="get" action="<?= e($url('/acompanhar/previa')) ?>" class="filtros">
  <label>Período
    <select name="frequencia">
      <?php foreach (Periodo::FREQUENCIAS as $valor => $rotulo): ?>
        <option value="<?= e($valor) ?>"<?= $valor === $frequencia ? ' selected' : '' ?>><?= e(ucfirst($rotulo)) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <button type="submit" class="botao">Ver</button>
</form>
<?php if (!$temLista): ?>
  <p class="vazio">Escolha ao menos um parlamentar ou uma proposição para ver o relatório.</p>
<?php else: ?>
  <p class="nota">Assunto: <?= e($previa['assunto']) ?></p>
  <pre class="previa-email"><?= e($previa['texto']) ?></pre>
  <form method="post" action="<?= e($url('/acompanhar/enviar-teste')) ?>">
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <button type="submit" class="botao secundario">Enviar este relatório para o meu e-mail</button>
    <span class="nota">(até 3 por dia; usa a frequência salva)</span>
  </form>
<?php endif; ?>
