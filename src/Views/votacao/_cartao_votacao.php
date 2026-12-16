<?php
/**
 * Cartão recolhido de uma votação no plenário. Resumo: proposição, resultado e a barra do placar.
 * Ao abrir: placar com números, descrição e link para a proposição.
 * @var array<string, mixed> $v com proposicao_id|id, tipo, numero, ano, resultado, votos_sim, votos_nao, abstencoes, descricao
 * @var string|null $quandoTexto @var string|null $extraResumo HTML já escapado @var string|null $extraCorpo HTML já escapado
 */
use BoxCidadania\Pauta\PautaSemana;
use BoxCidadania\Support\Grafico;

$resultadoV = $v['resultado'] ?? null;
$rotuloRes = ['aprovada' => 'aprovada', 'rejeitada' => 'rejeitada'][$resultadoV] ?? null;
$simV = $v['votos_sim'] ?? $v['sim'] ?? null;
$naoV = $v['votos_nao'] ?? $v['nao'] ?? null;
$absV = $v['abstencoes'] ?? $v['abstencao'] ?? null;
$outV = $v['outros'] ?? null;
$temPlacar = $simV !== null || $naoV !== null;
$partesV = [['Sim', $simV, 'sim'], ['Não', $naoV, 'nao'], ['Abstenção', $absV, 'abstencao'], ['Outros', $outV, 'outros']];
$propId = (int) ($v['proposicao_id'] ?? $v['id']);
?>
<li>
  <details class="cartao"<?= isset($v['votacao_id']) ? ' id="votacao-' . e((string) $v['votacao_id']) . '"' : '' ?>>
    <summary>
      <span class="cartao-titulo">
        <strong><?= e(PautaSemana::identificacao($v)) ?></strong>
        <?php if ($rotuloRes): ?><span class="selo <?= e($resultadoV) ?>"><?= e($rotuloRes) ?></span><?php endif; ?>
        <?php if (!empty($quandoTexto)): ?><span class="nota"><?= e($quandoTexto) ?></span><?php endif; ?>
        <?php if ($temPlacar && empty($resumoSimples)): ?><span class="nota placar">Sim <?= (int) $simV ?> · Não <?= (int) $naoV ?><?= $absV ? ' · Abstenção ' . (int) $absV : '' ?></span><?php endif; ?>
        <?= $extraResumo ?? '' ?>
      </span>
      <?php if (!empty($resumoSimples)): ?>
      <?php elseif ($temPlacar): ?>
        <?= Grafico::barra($partesV, 'Placar', false) ?>
      <?php elseif (!empty($v['secreta'])): ?>
        <span class="cartao-sub">votação secreta</span>
      <?php elseif (array_key_exists('nominal', $v) && !$v['nominal']): ?>
        <span class="cartao-sub">votação simbólica (sem voto individual)</span>
      <?php endif; ?>
    </summary>
    <div class="cartao-corpo">
      <?php if ($temPlacar): ?><?= Grafico::barra($partesV, 'Placar', true, 'grossa') ?><?php endif; ?>
      <?php if ($temPlacar && !empty($resumoSimples)): ?><p class="nota placar">Sim <?= (int) $simV ?> · Não <?= (int) $naoV ?><?= $absV ? ' · Abstenção ' . (int) $absV : '' ?></p><?php endif; ?>
      <?php if (!empty($v['descricao'])): ?><p><?= e((string) $v['descricao']) ?></p><?php elseif (!empty($v['ementa'])): ?><p><?= e((string) $v['ementa']) ?></p><?php endif; ?>
      <?= $extraCorpo ?? '' ?>
      <?php if ($temPlacar && isset($v['votacao_id']) && empty($semVerVotos) && ($v['nominal'] ?? true) && empty($v['secreta'])): ?>
        <a class="botao secundario" href="<?= e($url('/parlamentares?votacao=' . (int) $v['votacao_id'])) ?>">Como votou cada parlamentar</a>
      <?php endif; ?>
      <?php if (empty($semLink)): ?><a class="botao secundario" href="<?= e($url('/proposicao?id=' . $propId)) ?>">Ver a proposição</a><?php endif; ?>
    </div>
  </details>
</li>
