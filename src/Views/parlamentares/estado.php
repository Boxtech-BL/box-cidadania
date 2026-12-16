<?php
use BoxCidadania\Parlamentares\Parlamentares;

/** @var string $uf @var array{senado: list<array<string, mixed>>, camara: list<array<string, mixed>>} $grupos @var bool $doUsuario */
$nomeUf = '';
foreach ($ufs as $u) {
    if ($u['sigla'] === $uf) {
        $nomeUf = $u['nome'];
    }
}
$titulo = $doUsuario ? 'Seus parlamentares' : ($uf !== '' ? 'Parlamentares de ' . $nomeUf : 'Parlamentares');
$secoes = ['senado' => ['Senadores', 'Senador(a)'], 'camara' => ['Deputados federais', 'Deputado(a)']];
$tamanho = 48;
?>
<h1><?= e($titulo) ?><?= $uf !== '' ? ' <span class="nota">(' . e($uf) . ')</span>' : '' ?></h1>

<form method="get" action="<?= e($url('/parlamentares')) ?>" class="filtros">
  <label>Estado
    <select name="uf">
      <option value="">Escolha</option>
      <?php foreach ($ufs as $u): ?>
        <option value="<?= e($u['sigla']) ?>"<?= $u['sigla'] === $uf ? ' selected' : '' ?>><?= e($u['nome']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <button type="submit" class="botao">Ver</button>
</form>

<?php if ($uf === ''): ?>
  <p class="vazio">Escolha um estado para ver os senadores e deputados federais em exercício.<?= $usuario ? '' : ' Quem entra na conta vê o próprio estado direto.' ?></p>
<?php else: ?>
  <?php foreach ($secoes as $casa => [$rotulo]): ?>
    <section>
      <div class="faixa-casa <?= e($casa) ?>"><h2><?= e($rotulo) ?> <small>(<?= count($grupos[$casa]) ?>)</small></h2></div>
      <?php if ($grupos[$casa] === []): ?>
        <p class="vazio">Nenhum parlamentar encontrado. A lista é atualizada uma vez por semana.</p>
      <?php else: ?>
        <ul class="parlamentares">
          <?php foreach ($grupos[$casa] as $parl): $pres = Parlamentares::presenca($parl); ?>
            <li>
              <?php require __DIR__ . '/_foto.php'; ?>
              <div>
                <a href="<?= e($url('/parlamentar?casa=' . $casa . '&id=' . (int) $parl['id'])) ?>"><strong><?= e($parl['nome']) ?></strong></a>
                <span class="nota"><?= e(trim(($parl['partido'] ?? '') . ' - ' . $parl['uf'], ' -')) ?></span>
                <br><span class="nota">Presença: <?= $pres['percentual'] !== null ? '<strong>' . e($pres['percentual']) . '</strong> (' . e($pres['texto']) . ')' : e($pres['texto']) ?></span>
                <?php if ((int) ($parl['presenca_votacoes'] ?? 0) > 0): ?>
                  <?= \BoxCidadania\Support\Grafico::barra([['Presente', (int) $parl['presenca_presente'], 'sim'], ['Ausente', (int) $parl['presenca_votacoes'] - (int) $parl['presenca_presente'], 'ausente']], 'Presença', false) ?>
                <?php endif; ?>
                <?php if ($parl['email']): ?><br><a class="nota" href="mailto:<?= e($parl['email']) ?>"><?= e($parl['email']) ?></a><?php endif; ?>
                <?php if ($parl['telefone']): ?><span class="nota"> · <?= e($parl['telefone']) ?></span><?php endif; ?>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
  <?php require __DIR__ . '/_regra_presenca.php'; ?>
  <p class="nota">Fonte: dados abertos da Câmara dos Deputados e do Senado Federal. Ordem alfabética.</p>
<?php endif; ?>
