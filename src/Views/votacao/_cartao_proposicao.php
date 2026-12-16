<?php
/**
 * Cartão recolhido de uma proposição (pauta e lista). O resumo mostra a identificação,
 * a situação e o começo do texto; a ementa inteira e o link abrem no clique.
 * @var array<string, mixed> $item @var array<int, string> $meusVotos @var bool $mostrarCasa
 */
use BoxCidadania\Pauta\PautaSemana;
use BoxCidadania\Votacao\Materias;
use BoxCidadania\Votacao\VotacaoService;

$textoItem = (string) ($item['resumo'] !== null && $item['resumo_revisado_em'] !== null ? $item['resumo'] : $item['ementa']);
$votoItem = $meusVotos[(int) $item['id']] ?? null;
$abertaItem = !empty($item['aberta']);
?>
<li>
  <details class="cartao" id="proposicao-<?= (int) $item['id'] ?>">
    <summary>
      <span class="cartao-titulo">
        <strong><?= e(PautaSemana::identificacao($item)) ?></strong>
        <span class="nota"><?= e(Materias::NOMES[$item['tipo']] ?? '') ?></span>
        <?php if (!empty($mostrarCasa)): ?><span class="selo casa"><?= e($item['casa'] === 'senado' ? 'Senado' : 'Câmara') ?></span><?php endif; ?>
        <?php if (($item['situacao_item'] ?? null) === 'votado'): ?><span class="selo">votado no plenário</span><?php endif; ?>
        <?php if ($votoItem !== null): ?>
          <span class="selo meu-voto">seu voto: <?= e(mb_strtolower(VotacaoService::VOTOS[$votoItem] ?? $votoItem)) ?></span>
        <?php elseif ($abertaItem): ?>
          <span class="selo acao">votação aberta</span>
        <?php elseif (array_key_exists('aberta', $item)): ?>
          <span class="selo pendente">encerrada</span>
        <?php endif; ?>
      </span>
      <?php if (empty($semPrevia)): ?><span class="cartao-sub"><?= e($textoItem) ?></span><?php endif; ?>
    </summary>
    <div class="cartao-corpo">
      <p><?= e($textoItem) ?></p>
      <?php if (!empty($item['tema'])): ?><p class="nota">Tema: <?= e((string) $item['tema']) ?></p><?php endif; ?>
      <a class="botao<?= $abertaItem && $votoItem === null ? '' : ' secundario' ?>" href="<?= e($url('/proposicao?id=' . (int) $item['id'] . ($abertaItem ? '#votar' : ''))) ?>"><?= $abertaItem ? ($votoItem === null ? 'Ver e votar' : 'Ver e mudar o voto') : 'Ver a proposição e o resultado' ?></a>
    </div>
  </details>
</li>
