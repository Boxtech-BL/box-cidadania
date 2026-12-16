<?php
use BoxCidadania\Auth\AuthService;
use BoxCidadania\Parlamentares\VotacoesDoDia;
use BoxCidadania\Support\Grafico;
use BoxCidadania\Votacao\VotacaoService;

/**
 * Página inicial: Câmara e Senado em blocos separados. Cada bloco tem listas suspensas
 * (pauta da semana, votações do dia anterior, presença) que só mostram o conteúdo no clique.
 * @var list<array<string, mixed>> $sessoes de PautaSemana::sessoes() @var list<array<string, mixed>> $ultimasVotacoes de VotacoesDoDia::resumo()
 */
$meusVotos = $meusVotos ?? [];
$casas = ['camara' => 'Câmara dos Deputados', 'senado' => 'Senado Federal'];
$diasSemana = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
$pct = static fn (float $x): string => number_format(100 * $x, 0, ',', '.') . '%';
$sessoesPorCasa = array_fill_keys(array_keys($casas), []);
foreach ($sessoes ?? [] as $s) {
    $sessoesPorCasa[$s['casa']][] = $s;
}
$votacoesPorCasa = [];
foreach ($ultimasVotacoes ?? [] as $r) {
    $votacoesPorCasa[$r['casa']] = $r;
}
$plural = static fn (int $n, string $um, string $varios): string => $n === 1 ? "1 {$um}" : "{$n} {$varios}";
?>
<section class="destaque">
  <h1>Acompanhe o que o Congresso vai votar e dê a sua opinião</h1>
  <p>Veja as proposições na pauta da Câmara dos Deputados e do Senado Federal, registre se você é a favor, contra ou se abstém, e compare depois com a votação real e com os parlamentares do seu estado.</p>
  <p class="nota">É uma consulta informal entre usuários do app, sem valor estatístico ou oficial.</p>
  <?php if ($usuario && !AuthService::podeVotar($usuario)): ?>
    <p class="falta">Para votar, falta:
      <?= $usuario['email_verificado_em'] === null ? 'confirmar o seu e-mail' : '' ?>
      <?= ($usuario['email_verificado_em'] === null && $usuario['consentimento_politico_em'] === null) ? 'e' : '' ?>
      <?php if ($usuario['consentimento_politico_em'] === null): ?><a href="<?= e($url('/consentimento')) ?>">dar o consentimento para o tratamento da sua opinião política</a><?php endif; ?>.
    </p>
  <?php endif; ?>
  <nav class="atalhos" aria-label="Atalhos">
    <a href="#camara">Câmara dos Deputados</a>
    <a href="#senado">Senado Federal</a>
    <a href="<?= e($url('/estatisticas')) ?>">Estatísticas</a>
    <a href="<?= e($url('/parlamentares')) ?>"><?= $usuario ? 'Seus parlamentares' : 'Parlamentares' ?></a>
  </nav>
  <p class="credito-foto">Foto: Geraldo Magela/Agência Senado, CC BY 2.0</p>
</section>

<?php foreach ($casas as $casa => $nomeCasa):
    $listaSessoes = $sessoesPorCasa[$casa];
    $qtdItens = array_sum(array_map(static fn ($s) => count($s['itens']), $listaSessoes));
    $r = $votacoesPorCasa[$casa] ?? null;
?>
<section class="casa" id="<?= e($casa) ?>">
  <div class="faixa-casa <?= e($casa) ?>"><h2><?= e($nomeCasa) ?></h2></div>

  <details class="grupo">
    <summary>
      <span class="grupo-titulo">Pauta da semana</span>
      <span class="selo<?= $qtdItens > 0 ? ' acao' : ' casa' ?>"><?= $listaSessoes === [] ? 'sem sessão marcada' : e($plural($qtdItens, 'proposição', 'proposições')) ?></span>
    </summary>
    <div class="grupo-corpo">
      <?php if ($listaSessoes === []): ?>
        <p class="vazio">Nenhuma sessão deliberativa marcada nos próximos 7 dias.</p>
      <?php else: ?>
        <p class="nota">Projetos de lei, PECs, projetos de lei complementar, medidas provisórias e projetos de decreto legislativo. Você pode votar antes ou depois da sessão; os votos dados antes aparecem à parte no resultado.</p>
        <?php foreach ($listaSessoes as $sessao): ?>
          <h3 class="sessao-dia"><?= e(ucfirst($diasSemana[(int) $sessao['data_sessao']->format('w')]) . ', ' . $sessao['data_sessao']->format('d/m') . ' às ' . $sessao['data_sessao']->format('H\hi')) ?></h3>
          <?php if ($sessao['itens'] === [] && !$sessao['pauta_divulgada']): ?>
            <p class="vazio">Pauta ainda não divulgada.</p>
          <?php elseif ($sessao['itens'] === []): ?>
            <p class="vazio">Nenhum projeto para votar nesta sessão (só requerimentos e outros itens de procedimento).</p>
          <?php else: ?>
            <ul class="cartoes" data-cartoes>
              <?php foreach ($sessao['itens'] as $item): $mostrarCasa = false; $semPrevia = true; require __DIR__ . '/../votacao/_cartao_proposicao.php'; endforeach; ?>
            </ul>
          <?php endif; ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </details>

  <details class="grupo">
    <summary>
      <span class="grupo-titulo">Votações do dia anterior</span>
      <span class="selo casa"><?= $r === null ? 'nenhuma recente' : e($r['dia']->format('d/m') . ' · ' . $plural(count($r['votacoes']), 'votação', 'votações')) ?></span>
    </summary>
    <div class="grupo-corpo">
      <?php if ($r === null): ?>
        <p class="vazio">Nenhuma votação nominal no plenário nos últimos <?= VotacoesDoDia::DIAS_ATRAS ?> dias.</p>
      <?php else: ?>
        <p class="nota"><?= e(ucfirst($diasSemana[(int) $r['dia']->format('w')]) . ', ' . $r['dia']->format('d/m')) ?>: último dia com votações nominais.</p>
        <ul class="cartoes" data-cartoes>
          <?php foreach ($r['votacoes'] as $v): $quandoTexto = null; $extraResumo = null; $extraCorpo = null; $resumoSimples = true; require __DIR__ . '/../votacao/_cartao_votacao.php'; endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </details>

  <?php if ($r !== null): ?>
    <details class="grupo">
      <summary>
        <span class="grupo-titulo">Presença no dia</span>
        <span class="selo casa"><?= e(VotacaoService::percentual((int) $r['presentes'], (int) $r['esperados'])) ?> presentes</span>
      </summary>
      <div class="grupo-corpo">
        <div class="presenca-dia">
          <?= Grafico::rosca($r['esperados'] > 0 ? $r['presentes'] / $r['esperados'] : null, 'Presença no dia', 'primaria', 84) ?>
          <p><strong><?= (int) $r['presentes'] ?> de <?= (int) $r['esperados'] ?></strong> parlamentares em exercício registraram presença
            (<?= e(VotacaoService::percentual((int) $r['presentes'], (int) $r['esperados'])) ?>) em <?= e($diasSemana[(int) $r['dia']->format('w')] . ', ' . $r['dia']->format('d/m')) ?>.</p>
        </div>
        <?php if ($r['maior_presenca'] !== [] || $r['maior_ausencia'] !== []): ?>
          <div class="partidos-dia">
            <?php foreach (['maior_presenca' => 'Partidos com maior presença', 'maior_ausencia' => 'Partidos com maior ausência'] as $chave => $rotulo): ?>
              <?php if ($r[$chave] !== []): ?>
                <div>
                  <h4><?= e($rotulo) ?></h4>
                  <?= Grafico::linhas(array_map(static fn ($x) => [
                      'rotulo' => $x['partido'],
                      'partes' => [[$chave === 'maior_presenca' ? 'Presença' : 'Ausência', round(100 * ($chave === 'maior_presenca' ? $x['presenca'] : 1 - $x['presenca'])), $chave === 'maior_presenca' ? 'sim' : 'nao']],
                      'texto' => $pct($chave === 'maior_presenca' ? $x['presenca'] : 1 - $x['presenca']) . ' (' . (int) $x['parlamentares'] . ' parl.)',
                  ], $r[$chave]), $rotulo, 100) ?>
                </div>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
          <p class="nota">Entre parênteses, quantos parlamentares o partido tem em exercício. Partidos com <?= VotacoesDoDia::MINIMO_PARTIDO ?> ou mais parlamentares em exercício, pelo partido na data do voto. A taxa conta cada votação nominal do dia.</p>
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
        <p class="nota">Faltou quem estava em exercício e não registrou presença em nenhuma votação nominal do dia. <a href="<?= e($url('/parlamentares')) ?>">Como a presença é calculada</a></p>
      </div>
    </details>
  <?php endif; ?>
</section>
<?php endforeach; ?>

<p class="nota"><a href="<?= e($url('/proposicoes')) ?>">Ver todas as proposições</a> · <a href="<?= e($url('/estatisticas')) ?>">Ver as estatísticas das votações</a></p>
