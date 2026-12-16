<?php
$titulo = 'Meus votos';
$nomesCasa = ['camara' => 'Câmara', 'senado' => 'Senado'];
$opcoes = \BoxCidadania\Votacao\VotacaoService::VOTOS;
?>
<h1>Meus votos</h1>
<p class="nota">Só você vê esta lista. Os seus votos ficam guardados sem o seu nome ou e-mail. Para apagá-los, use <a href="<?= e($url('/conta')) ?>">Minha conta</a>.</p>
<?php if ($votos === []): ?>
  <p class="vazio">Você ainda não votou. <a href="<?= e($url('/proposicoes?situacao=abertas')) ?>">Ver as proposições que ainda vão ao plenário</a>.</p>
<?php else: ?>
  <?php
  $meusVotos = [];
  $contagem = array_fill_keys(array_keys($opcoes), 0);
  foreach ($votos as $item) {
      $meusVotos[(int) $item['id']] = $item['voto'];
      $contagem[$item['voto']] = ($contagem[$item['voto']] ?? 0) + 1;
  }
  ?>
  <?= \BoxCidadania\Support\Grafico::barra([['A favor', $contagem['a_favor'], 'sim'], ['Contra', $contagem['contra'], 'nao'], ['Abstenção', $contagem['abstencao'], 'abstencao']], 'Seus votos', true, 'grossa') ?>
  <ul class="cartoes" data-cartoes>
    <?php foreach ($votos as $item): $mostrarCasa = true; require __DIR__ . '/_cartao_proposicao.php'; endforeach; ?>
  </ul>
<?php endif; ?>
