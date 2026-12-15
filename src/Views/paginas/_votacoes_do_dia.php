<?php
/** @var list<array<string, mixed>> $ultimasVotacoes de VotacoesDoDia::resumo() */
use BoxCidadania\Votacao\VotacaoService;

$nomesCasa = ['camara' => 'Câmara dos Deputados', 'senado' => 'Senado Federal'];
$diasSemana = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
$resultadosTxt = ['aprovada' => 'aprovada', 'rejeitada' => 'rejeitada'];
$pct = static fn (float $x): string => number_format(100 * $x, 0, ',', '.') . '%';
?>
<section class="votacoes-dia">
  <h2>Votações do dia anterior</h2>
  <?php if ($ultimasVotacoes === []): ?>
    <p class="vazio">Nenhuma votação nominal no plenário nos últimos <?= \BoxCidadania\Parlamentares\VotacoesDoDia::DIAS_ATRAS ?> dias.</p>
  <?php else: ?>
    <p class="nota">Último dia com votações nominais em cada casa. Faltou quem estava em exercício e não registrou presença em nenhuma votação nominal do dia. <a href="<?= e($url('/parlamentares')) ?>">Como a presença é calculada</a></p>
    <?php foreach ($ultimasVotacoes as $r): ?>
      <article class="sessao">
        <h3><?= e($nomesCasa[$r['casa']] ?? $r['casa']) ?>
          <small><?= e($diasSemana[(int) $r['dia']->format('w')] . ', ' . $r['dia']->format('d/m')) ?></small></h3>

        <ul class="pauta">
          <?php foreach ($r['votacoes'] as $item): ?>
            <li>
              <strong><?php require __DIR__ . '/../votacao/_identificacao.php'; ?></strong>
              <?php if (isset($resultadosTxt[$item['resultado']])): ?><span class="selo"><?= e($resultadosTxt[$item['resultado']]) ?></span><?php endif; ?>
              <?php if ($item['votos_sim'] !== null): ?><span class="nota placar">Sim <?= (int) $item['votos_sim'] ?> · Não <?= (int) $item['votos_nao'] ?><?= $item['abstencoes'] ? ' · Abstenção ' . (int) $item['abstencoes'] : '' ?></span><?php endif; ?>
              <?php if ($item['descricao']): ?><p class="nota"><?= e(mb_strimwidth((string) $item['descricao'], 0, 220, '…')) ?></p><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>

        <p><strong><?= (int) $r['presentes'] ?> de <?= (int) $r['esperados'] ?></strong> parlamentares em exercício registraram presença
          (<?= e(VotacaoService::percentual((int) $r['presentes'], (int) $r['esperados'])) ?>).</p>

        <?php if ($r['maior_presenca'] !== [] || $r['maior_ausencia'] !== []): ?>
          <div class="partidos-dia">
            <?php foreach (['maior_presenca' => 'Partidos com maior presença', 'maior_ausencia' => 'Partidos com maior ausência'] as $chave => $rotulo): ?>
              <?php if ($r[$chave] !== []): ?>
                <div>
                  <h4><?= e($rotulo) ?></h4>
                  <ol>
                    <?php foreach ($r[$chave] as $x): ?>
                      <li><?= e($x['partido']) ?>: <?= e($pct($chave === 'maior_presenca' ? $x['presenca'] : 1 - $x['presenca'])) ?>
                        <?= $chave === 'maior_presenca' ? 'de presença' : 'de ausência' ?> <span class="nota">(<?= (int) $x['parlamentares'] ?> parlamentares)</span></li>
                    <?php endforeach; ?>
                  </ol>
                </div>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
          <p class="nota">Partidos com <?= \BoxCidadania\Parlamentares\VotacoesDoDia::MINIMO_PARTIDO ?> ou mais parlamentares em exercício, pelo partido na data do voto. A taxa conta cada votação nominal do dia.</p>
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
