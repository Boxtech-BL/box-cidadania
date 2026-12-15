<?php
use BoxCidadania\Parlamentares\Parlamentares;
use BoxCidadania\Votacao\VotacaoService;

/** @var array<string, mixed> $p @var list<array<string, mixed>> $votos */
$parl = $p;
$titulo = $p['nome'];
$cargo = $p['casa'] === 'senado' ? 'Senador(a)' : 'Deputado(a) federal';
$pres = Parlamentares::presenca($p);
$votosParl = VotacaoService::VOTOS_PARLAMENTAR;
$resultados = ['aprovada' => 'aprovada', 'rejeitada' => 'rejeitada'];
$data = static fn ($d) => (new DateTimeImmutable((string) $d))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d/m/Y');
$tamanho = 120;
?>
<div class="cabecalho-parlamentar">
  <?php require __DIR__ . '/_foto.php'; ?>
  <div>
    <h1><?= e($p['nome']) ?></h1>
    <p><?= e($cargo) ?> · <?= e(trim(($p['partido'] ?? '') . ' - ' . ($p['uf'] ?? ''), ' -')) ?></p>
    <?php if (!$p['em_exercicio']): ?><p class="selo">fora de exercício</p><?php endif; ?>
  </div>
</div>

<dl class="ficha">
  <?php if ($p['nome_civil']): ?><dt>Nome civil</dt><dd><?= e($p['nome_civil']) ?></dd><?php endif; ?>
  <dt>Casa</dt><dd><?= e(Parlamentares::CASAS[$p['casa']]) ?></dd>
  <?php if ($p['situacao'] || $p['condicao']): ?><dt>Mandato</dt><dd><?= e(implode(' · ', array_filter([$p['situacao'], $p['condicao']]))) ?></dd><?php endif; ?>
  <?php if ($p['email']): ?><dt>E-mail</dt><dd><a href="mailto:<?= e($p['email']) ?>"><?= e($p['email']) ?></a></dd><?php endif; ?>
  <?php if ($p['telefone']): ?><dt>Telefone</dt><dd><a href="tel:+55<?= e(preg_replace('/\D/', '', (string) $p['telefone'])) ?>"><?= e($p['telefone']) ?></a></dd><?php endif; ?>
  <?php if ($p['gabinete']): ?><dt>Gabinete</dt><dd><?= e($p['gabinete']) ?></dd><?php endif; ?>
  <?php if ($p['pagina_url']): ?><dt>Página oficial</dt><dd><a href="<?= e($p['pagina_url']) ?>" rel="noopener" target="_blank"><?= e(parse_url((string) $p['pagina_url'], PHP_URL_HOST)) ?></a></dd><?php endif; ?>
</dl>

<section>
  <h2>Presença nas votações</h2>
  <?php if ($pres['percentual'] !== null): ?>
    <p class="presenca"><strong><?= e($pres['percentual']) ?></strong> <span class="nota"><?= e($pres['texto']) ?>, desde <?= e($data($p['presenca_desde'])) ?></span></p>
  <?php else: ?>
    <p class="vazio">Presença <?= e($pres['texto']) ?>.</p>
  <?php endif; ?>
  <?php require __DIR__ . '/_regra_presenca.php'; ?>
</section>

<section>
  <h2>Últimas votações nominais</h2>
  <?php if ($votos === []): ?>
    <p class="vazio">Nenhuma votação nominal com registro deste parlamentar no app.</p>
  <?php else: ?>
    <table class="tabela">
      <thead><tr><th scope="col">Data</th><th scope="col">Proposição</th><th scope="col">Registro</th></tr></thead>
      <tbody>
        <?php foreach ($votos as $item): ?>
          <tr>
            <td><?= e($data($item['data'])) ?></td>
            <td><?php require __DIR__ . '/../votacao/_identificacao.php'; ?><?= isset($resultados[$item['resultado']]) ? ' <span class="nota">(' . e($resultados[$item['resultado']]) . ')</span>' : '' ?></td>
            <td><?= e($votosParl[$item['voto']] ?? ucfirst((string) $item['voto'])) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>

<p class="nota">Fonte: dados abertos da <?= e(Parlamentares::CASAS[$p['casa']]) ?><?= $p['cadastro_atualizado_em'] ? ', cadastro conferido em ' . e($data($p['cadastro_atualizado_em'])) : '' ?>.
  <a href="<?= e($url('/parlamentares?uf=' . rawurlencode((string) $p['uf']))) ?>">Outros parlamentares de <?= e((string) $p['uf']) ?></a></p>
