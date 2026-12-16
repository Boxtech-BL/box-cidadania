<?php
/** @var list<array<string, mixed>> $ultimasVotacoes de VotacoesDoDia::resumo() */
use BoxCidadania\Support\Grafico;
use BoxCidadania\Votacao\VotacaoService;

$nomesCasa = ['camara' => 'Câmara dos Deputados', 'senado' => 'Senado Federal'];
$diasSemana = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
$resultadosTxt = ['aprovada' => 'aprovada', 'rejeitada' => 'rejeitada'];
$pct = static fn (float $x): string => number_format(100 * $x, 0, ',', '.') . '%';
?>
<section class="votacoes-dia" id="votacoes-dia">
  <h2>Votações do dia anterior</h2>
  <?php if ($ultimasVotacoes === []): ?>
    <p class="vazio">Nenhuma votação nominal no plenário nos últimos <?= \BoxCidadania\Parlamentares\VotacoesDoDia::DIAS_ATRAS ?> dias.</p>
  <?php else: ?>
    <p class="nota">Último dia com votações nominais em cada casa. Faltou quem estava em exercício e não registrou presença em nenhuma votação nominal do dia. <a href="<?= e($url('/parlamentares')) ?>">Como a presença é calculada</a></p>
    <?php foreach ($ultimasVotacoes as $r): ?>
      <article class="sessao">
        <div class="faixa-casa <?= e($r['casa']) ?>">
          <h3><?= e($nomesCasa[$r['casa']] ?? $r['casa']) ?>
            <small><?= e($diasSemana[(int) $r['dia']->format('w')] . ', ' . $r['dia']->format('d/m')) ?> · <?= count($r['votacoes']) === 1 ? '1 votação nominal' : count($r['votacoes']) . ' votações nominais' ?></small></h3>
        </div>

        <ul class="cartoes" data-cartoes>
          <?php foreach ($r['votacoes'] as $v): $quandoTexto = null; $extraResumo = null; $extraCorpo = null; require __DIR__ . '/../votacao/_cartao_votacao.php'; endforeach; ?>
        </ul>

        <div class="presenca-dia">
          <?= Grafico::rosca($r['esperados'] > 0 ? $r['presentes'] / $r['esperados'] : null, 'Presença no dia', 'primaria', 84) ?>
          <p><strong><?= (int) $r['presentes'] ?> de <?= (int) $r['esperados'] ?></strong> parlamentares em exercício registraram presença
            (<?= e(VotacaoService::percentual((int) $r['presentes'], (int) $r['esperados'])) ?>).</p>
        </div>

        <?php if ($r['maior_presenca'] !== [] || $r['maior_ausencia'] !== []): ?>
          <div class="partidos-dia">
            <?php foreach (['maior_presenca' => 'Partidos com maior presença', 'maior_ausencia' => 'Partidos com maior ausência'] as $chave => $rotulo): ?>
              <?php if ($r[$chave] !== []): ?>
                <div>
                  <h4><?= e($rotulo) ?></h4>
                  <?php
                  $linhasPartido = array_map(static fn ($x) => [
                      'rotulo' => $x['partido'],
                      'partes' => [[$chave === 'maior_presenca' ? 'Presença' : 'Ausência', round(100 * ($chave === 'maior_presenca' ? $x['presenca'] : 1 - $x['presenca'])), $chave === 'maior_presenca' ? 'sim' : 'nao']],
                      'texto' => $pct($chave === 'maior_presenca' ? $x['presenca'] : 1 - $x['presenca']) . ' (' . (int) $x['parlamentares'] . ' parl.)',
                  ], $r[$chave]);
                  ?>
                  <?= Grafico::linhas($linhasPartido, $rotulo, 100) ?>
                </div>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
          <p class="nota">Entre parênteses, quantos parlamentares o partido tem em exercício. Partidos com <?= \BoxCidadania\Parlamentares\VotacoesDoDia::MINIMO_PARTIDO ?> ou mais parlamentares em exercício, pelo partido na data do voto. A taxa conta cada votação nominal do dia.</p>
        <?php endif; ?>

        <?php if ($r['faltaram'] === []): ?>
          <p>Ninguém faltou.</p>
        <?php else: ?>
          <details class="faltas">
            <summary>Quem faltou (<?= count($r['faltaram']) ?>)</summary>
            <ul class="lista-faltas">
              <?php foreach ($r['faltaram'] as $f): ?>
                <li><a href="<?= e($url('/parlamentar?casa=' . $r['casa'] . '&id=' . (int) $f['id'])) ?>"><?= e($f['nome']) ?></a>
                  <span class="nota"><?= e(trim(($f['partido'] ?? '') . ' - ' . ($f['uf'] ?? ''), ' -')) ?><?= $f['justificada'] ? ', ausência justificada' : '' ?></span></li>
              <?php endforeach; ?>
            </ul>
            <?php if ($r['casa'] === 'camara'): ?><p class="nota">A Câmara não publica as justificativas de ausência nos dados abertos.</p><?php endif; ?>
          </details>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  <?php endif; ?>
</section>
