<?php
$titulo = 'Meus votos';
$nomesCasa = ['camara' => 'Câmara', 'senado' => 'Senado'];
$opcoes = \BoxCidadania\Votacao\VotacaoService::VOTOS;
?>
<h1>Meus votos</h1>
<p class="nota">Só você vê esta lista. Os seus votos ficam guardados sem o seu nome ou e-mail. Para apagá-los, use <a href="<?= e($url('/conta')) ?>">Minha conta</a>.</p>
<?php if ($votos === []): ?>
  <p class="vazio">Você ainda não votou. <a href="<?= e($url('/proposicoes?situacao=abertas')) ?>">Ver as votações abertas</a>.</p>
<?php else: ?>
  <ul class="pauta">
    <?php foreach ($votos as $item): ?>
      <li>
        <strong><?php require __DIR__ . '/_identificacao.php'; ?></strong>
        <span class="nota"><?= e($nomesCasa[$item['casa']] ?? $item['casa']) ?></span>
        <span class="selo meu-voto"><?= e($opcoes[$item['voto']] ?? $item['voto']) ?></span>
        <?= $item['aberta'] ? '<span class="selo">ainda dá para mudar</span>' : '' ?>
        <p><?= e($item['resumo'] !== null && $item['resumo_revisado_em'] !== null ? $item['resumo'] : $item['ementa']) ?></p>
      </li>
    <?php endforeach; ?>
  </ul>
<?php endif; ?>
