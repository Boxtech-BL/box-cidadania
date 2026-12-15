<?php
/** @var bool $valido @var ?string $feito */
$titulo = 'Relatórios por e-mail';
?>
<h1><?= e($titulo) ?></h1>
<?php if (!$valido): ?>
  <p>Este link não é válido. Entre na sua conta e use <a href="<?= e($url('/acompanhar')) ?>">Acompanhar</a> para mudar os relatórios.</p>
<?php elseif ($feito === 'descadastrado'): ?>
  <p class="aviso" role="status">Pronto: você não vai mais receber os relatórios dos parlamentares.</p>
  <p>Mudou de ideia? Entre na conta e escolha de novo em <a href="<?= e($url('/acompanhar')) ?>">Acompanhar</a>.</p>
<?php elseif ($feito === 'pausado'): ?>
  <p class="aviso" role="status">Relatórios pausados. A sua lista de parlamentares continua salva.</p>
  <p>Para retomar, entre na conta e use <a href="<?= e($url('/acompanhar')) ?>">Acompanhar</a>.</p>
<?php elseif ($assinatura === null): ?>
  <p>Você não está inscrito em nenhum relatório.</p>
<?php else: ?>
  <p>Você recebe o relatório dos parlamentares que acompanha no Box Cidadania. O que deseja fazer?</p>
  <form method="post" action="<?= e($url('/acompanhar/descadastrar')) ?>" class="inline">
    <input type="hidden" name="u" value="<?= (int) $u ?>">
    <input type="hidden" name="t" value="<?= e($t) ?>">
    <button type="submit" class="botao">Descadastrar</button>
  </form>
  <?php if ($assinatura['pausado_em'] === null): ?>
    <form method="post" action="<?= e($url('/acompanhar/descadastrar')) ?>" class="inline">
      <input type="hidden" name="u" value="<?= (int) $u ?>">
      <input type="hidden" name="t" value="<?= e($t) ?>">
      <input type="hidden" name="acao" value="pausar">
      <button type="submit" class="botao secundario">Só pausar</button>
    </form>
  <?php endif; ?>
<?php endif; ?>
