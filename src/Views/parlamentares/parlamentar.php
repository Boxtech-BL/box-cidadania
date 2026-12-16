<?php
use BoxCidadania\Parlamentares\Parlamentares;
use BoxCidadania\Support\Grafico;
use BoxCidadania\Votacao\VotacaoService;

/**
 * Tudo o que o app tem sobre o parlamentar.
 * @var array<string, mixed> $p @var list<array<string, mixed>> $exercicios @var list<array<string, mixed>> $partidos
 * @var list<array<string, int>> $presencaAnos @var array<string, mixed> $resumo @var list<int> $anos
 * @var array{ano: int, voto: string} $filtros @var array<string, mixed> $historico @var list<array<string, mixed>> $autoria
 * @var array<string, mixed>|null $comparacao
 */
$parl = $p;
$titulo = $p['nome'];
$cargo = $p['casa'] === 'senado' ? 'Senador(a)' : 'Deputado(a) federal';
$pres = Parlamentares::presenca($p);
$votosParl = VotacaoService::VOTOS_PARLAMENTAR;
$opcoesCidadao = VotacaoService::VOTOS;
$resultados = ['aprovada' => 'aprovada', 'rejeitada' => 'rejeitada'];
$data = static fn ($d) => (new DateTimeImmutable((string) $d))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d/m/Y');
$rotuloVoto = static fn (?string $v): string => $v === null ? '-' : ($votosParl[$v] ?? ucfirst($v));
$taxa = static fn (array $x): string => $x['total'] > 0
    ? VotacaoService::percentual($x['iguais'], $x['total']) . ' (' . $x['iguais'] . ' de ' . $x['total'] . ')'
    : 'sem dados';
$base = '/parlamentar?casa=' . $p['casa'] . '&id=' . (int) $p['id'];
$link = static function (array $mudar) use ($url, $base, $filtros): string {
    $q = array_filter($mudar + $filtros + ['pagina' => 1], static fn ($v) => $v !== '' && $v !== 0 && $v !== 1);
    return $url($base) . ($q ? '&' . http_build_query($q) : '') . '#votos';
};
$tamanho = 120;
$fracaoPresenca = (int) ($p['presenca_votacoes'] ?? 0) > 0 ? (int) $p['presenca_presente'] / (int) $p['presenca_votacoes'] : null;
$classeVoto = static fn (string $v): string => ['sim' => 'sim', 'nao' => 'nao', 'abstencao' => 'abstencao', 'obstrucao' => 'outros'][$v] ?? 'ausente';
?>
<div class="cabecalho-parlamentar">
  <?php require __DIR__ . '/_foto.php'; ?>
  <div>
    <h1><?= e($p['nome']) ?></h1>
    <p><?= e($cargo) ?> · <?= e(trim(($p['partido'] ?? '') . ' - ' . ($p['uf'] ?? ''), ' -')) ?></p>
    <?php if (!$p['em_exercicio']): ?><p class="selo">fora de exercício</p><?php endif; ?>
  </div>
  <?php if ($fracaoPresenca !== null): ?><?= Grafico::rosca($fracaoPresenca, 'Presença nas votações nominais', 'primaria', 96) ?><?php endif; ?>
</div>
<?php if (is_file(__DIR__ . '/_acompanhar.php')) { require __DIR__ . '/_acompanhar.php'; } ?>

<?php
// Os três números principais, no topo. A regra de cada um está nas seções abaixo.
$pctAlinhado = static fn (array $x): ?string => $x['total'] > 0 ? VotacaoService::percentual($x['iguais'], $x['total']) : null;
$destaques = [
    ['Presença nas votações', $pres['percentual'], $pres['percentual'] !== null ? 'legislatura atual' : $pres['texto'], '#presenca'],
    ['Vota com o partido', $pctAlinhado($resumo['maioria_partido']),
        $resumo['maioria_partido']['total'] > 0 ? $resumo['maioria_partido']['iguais'] . ' de ' . $resumo['maioria_partido']['total'] . ' votações' : 'sem votações para comparar', '#como-vota'],
    ['Vota com o Governo', $p['casa'] === 'camara' ? $pctAlinhado($resumo['orientacao_governo']) : null,
        $p['casa'] === 'camara'
            ? ($resumo['orientacao_governo']['total'] > 0 ? $resumo['orientacao_governo']['iguais'] . ' de ' . $resumo['orientacao_governo']['total'] . ' orientações' : 'sem orientações para comparar')
            : 'o Senado não publica a orientação do Governo', '#como-vota'],
];
?>
<div class="destaques-parlamentar">
  <?php foreach ($destaques as [$rotulo, $valor, $detalhe, $ancora]): ?>
    <a class="destaque-numero" href="<?= e($ancora) ?>">
      <span class="rotulo"><?= e($rotulo) ?></span>
      <strong><?= $valor !== null ? e($valor) : '-' ?></strong>
      <span class="nota"><?= e($detalhe) ?></span>
    </a>
  <?php endforeach; ?>
</div>

<nav class="indice" aria-label="Nesta página">
  <a href="#cadastro">Cadastro</a> <a href="#presenca">Presença</a> <a href="#como-vota">Como vota</a>
  <a href="#votos">Todos os votos</a> <a href="#autoria">Autoria</a>
</nav>

<section id="cadastro">
  <h2>Cadastro</h2>
  <dl class="ficha">
    <?php if ($p['nome_civil']): ?><dt>Nome civil</dt><dd><?= e($p['nome_civil']) ?></dd><?php endif; ?>
    <dt>Casa</dt><dd><?= e(Parlamentares::CASAS[$p['casa']]) ?></dd>
    <dt>Partido e estado</dt><dd><?= e(trim(($p['partido'] ?? 'sem partido') . ' - ' . ($p['uf'] ?? ''), ' -')) ?></dd>
    <?php if ($p['situacao'] || $p['condicao']): ?><dt>Mandato</dt><dd><?= e(implode(' · ', array_filter([$p['situacao'], $p['condicao']]))) ?></dd><?php endif; ?>
    <?php if ($p['email']): ?><dt>E-mail</dt><dd><a href="mailto:<?= e($p['email']) ?>"><?= e($p['email']) ?></a></dd><?php endif; ?>
    <?php if ($p['telefone']): ?><dt>Telefone</dt><dd><a href="tel:+55<?= e(preg_replace('/\D/', '', (string) $p['telefone'])) ?>"><?= e($p['telefone']) ?></a></dd><?php endif; ?>
    <?php if ($p['gabinete']): ?><dt>Gabinete</dt><dd><?= e($p['gabinete']) ?></dd><?php endif; ?>
    <?php if ($p['pagina_url']): ?><dt>Página oficial</dt><dd><a href="<?= e($p['pagina_url']) ?>" rel="noopener" target="_blank"><?= e(parse_url((string) $p['pagina_url'], PHP_URL_HOST)) ?></a></dd><?php endif; ?>
    <?php if ($exercicios !== []): ?>
      <dt>Períodos em exercício</dt>
      <dd><?= implode('<br>', array_map(static fn ($e) => e($data($e['inicio']) . ' a ' . ($e['fim'] ? $data($e['fim']) : 'hoje')), $exercicios)) ?></dd>
    <?php endif; ?>
    <?php if ($partidos !== []): ?>
      <dt>Partidos nos votos</dt>
      <dd><?= implode('<br>', array_map(static fn ($x) => e($x['partido'] . ': de ' . $data($x['desde']) . ' a ' . $data($x['ate']) . ' (' . $x['votos'] . ' registros)'), $partidos)) ?></dd>
    <?php endif; ?>
  </dl>
  <p class="nota">Fonte: dados abertos da <?= e(Parlamentares::CASAS[$p['casa']]) ?><?= $p['cadastro_atualizado_em'] ? ', cadastro conferido em ' . e($data($p['cadastro_atualizado_em'])) : '' ?>.
    Partidos nos votos: o partido registrado em cada votação nominal.</p>
</section>

<section id="presenca">
  <h2>Presença nas votações</h2>
  <?php if ($pres['percentual'] !== null): ?>
    <div class="presenca">
      <p><strong><?= e($pres['percentual']) ?></strong> <span class="nota"><?= e($pres['texto']) ?>, desde <?= e($data($p['presenca_desde'])) ?><?= (string) $p['presenca_desde'] === \BoxCidadania\Coleta\Presenca::inicioLegislatura(new DateTimeImmutable()) ? ' (legislatura atual)' : ' (primeiro voto registrado; estimativa até o app consultar os períodos em exercício na Câmara)' ?></span></p></div>
  <?php else: ?>
    <p class="vazio">Presença na legislatura atual <?= e($pres['texto']) ?>.</p>
  <?php endif; ?>
  <?php if ($presencaAnos !== []): ?>
    <?= Grafico::linhas(array_map(static fn ($a) => [
        'rotulo' => (string) $a['ano'],
        'partes' => [['Presente', $a['presente'], 'sim'], ['Ausência justificada', $a['justificadas'], 'abstencao'], ['Ausente', max(0, $a['votacoes'] - $a['presente'] - $a['justificadas']), 'ausente']],
        'texto' => VotacaoService::percentual($a['presente'], $a['votacoes']),
    ], $presencaAnos), 'Presença por ano', null, [['Presente', 'sim'], ['Ausência justificada', 'abstencao'], ['Ausente', 'ausente']]) ?>
    <details class="regra"><summary>Ver a tabela por ano</summary>
    <table class="tabela">
      <thead><tr><th scope="col">Ano</th><th scope="col">Votações nominais</th><th scope="col">Presente</th><th scope="col">Ausências justificadas</th><th scope="col">Presença</th></tr></thead>
      <tbody>
        <?php foreach ($presencaAnos as $a): ?>
          <tr><td><?= (int) $a['ano'] ?></td><td><?= (int) $a['votacoes'] ?></td><td><?= (int) $a['presente'] ?></td><td><?= (int) $a['justificadas'] ?></td>
            <td><?= e(VotacaoService::percentual($a['presente'], $a['votacoes'])) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </details>
  <?php endif; ?>
  <?php require __DIR__ . '/_regra_presenca.php'; ?>
</section>

<section id="como-vota">
  <h2>Como vota</h2>
  <?php if ($resumo['total'] === 0): ?>
    <p class="vazio">Nenhuma votação nominal com registro deste parlamentar no app.</p>
  <?php else: ?>
    <p><?= (int) $resumo['total'] ?> registros em votações nominais:
      <?= e(implode(', ', array_map(static fn ($v, $n) => $rotuloVoto((string) $v) . ' ' . $n, array_keys($resumo['por_voto']), $resumo['por_voto']))) ?>.</p>
    <?= Grafico::barra(array_map(static fn ($v, $n) => [$rotuloVoto((string) $v), $n, $classeVoto((string) $v)], array_keys($resumo['por_voto']), $resumo['por_voto']), 'Registros em votações nominais', true, 'grossa') ?>
    <?php
    $linhasAlinhamento = [['Maioria do partido', $resumo['maioria_partido']]];
    if ($p['casa'] === 'camara') {
        $linhasAlinhamento[] = ['Orientação do partido', $resumo['orientacao_partido']];
        $linhasAlinhamento[] = ['Orientação do Governo', $resumo['orientacao_governo']];
    }
    ?>
    <?= Grafico::linhas(array_map(static fn ($x) => ['rotulo' => $x[0], 'partes' => [['Igual', $x[1]['iguais'], 'primaria'], ['Diferente', $x[1]['total'] - $x[1]['iguais'], 'ausente']],
        'texto' => $x[1]['total'] > 0 ? VotacaoService::percentual($x[1]['iguais'], $x[1]['total']) : 'sem dados'], $linhasAlinhamento), 'Quanto vota junto', null, [['Votou igual', 'primaria'], ['Votou diferente', 'ausente']]) ?>
    <dl class="ficha">
      <dt>Vota com o partido</dt><dd><?= e($taxa($resumo['maioria_partido'])) ?> <span class="nota">votou igual à maioria da bancada do seu partido na votação</span></dd>
      <?php if ($p['casa'] === 'camara'): ?>
        <dt>Segue a orientação do partido</dt><dd><?= e($taxa($resumo['orientacao_partido'])) ?> <span class="nota">votou como o líder do partido (ou do bloco/federação) orientou</span></dd>
        <dt>Vota com o Governo</dt><dd><?= e($taxa($resumo['orientacao_governo'])) ?> <span class="nota">votou como o líder do Governo orientou</span></dd>
      <?php else: ?>
        <dt>Vota com o Governo</dt><dd>não disponível <span class="nota">o Senado não publica nos dados abertos a orientação do Governo e dos partidos em cada votação</span></dd>
      <?php endif; ?>
    </dl>
    <p class="nota">Contam só as votações em que deu voto (sim, não, abstenção ou obstrução), pelo partido na data do voto.
      <?= $p['casa'] === 'camara' ? 'Orientações com "liberado" ficam fora.' : 'O Senado não publica as orientações das bancadas nos dados abertos.' ?>
      <a href="<?= e($url('/estatisticas?parlamentar=' . $p['casa'] . ':' . (int) $p['id'])) ?>">Ver nas estatísticas</a></p>
  <?php endif; ?>

  <h3>Você e <?= e($p['nome']) ?></h3>
  <?php if ($comparacao === null): ?>
    <p class="nota">Entre na sua conta para comparar os seus votos no app com os votos deste parlamentar.</p>
  <?php elseif ($comparacao['itens'] === []): ?>
    <p class="vazio">Nenhuma proposição em que vocês dois tenham votado.</p>
  <?php else: ?>
    <?= Grafico::barra([['Votaram igual', $comparacao['iguais'], 'primaria'], ['Votaram diferente', $comparacao['comparaveis'] - $comparacao['iguais'], 'ausente']], 'Você e ' . $p['nome']) ?>
    <p>Votaram igual em <strong><?= e(VotacaoService::percentual($comparacao['iguais'], $comparacao['comparaveis'])) ?></strong>
      das proposições (<?= (int) $comparacao['iguais'] ?> de <?= (int) $comparacao['comparaveis'] ?>). <span class="nota">Só você vê esta comparação.</span></p>
    <table class="tabela">
      <thead><tr><th scope="col">Proposição</th><th scope="col">Seu voto</th><th scope="col">Voto do parlamentar</th><th scope="col">Igual?</th></tr></thead>
      <tbody>
        <?php foreach ($comparacao['itens'] as $item): ?>
          <tr><td><?php require __DIR__ . '/../votacao/_identificacao.php'; ?></td>
            <td><?= e($opcoesCidadao[$item['meu_voto']] ?? $item['meu_voto']) ?></td>
            <td><?= e($rotuloVoto($item['voto_parlamentar'])) ?></td>
            <td><?= $item['igual'] === null ? '' : ($item['igual'] ? 'sim' : 'não') ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>

<section id="votos">
  <h2>Todos os votos <span class="nota">(<?= (int) $historico['total'] ?>)</span></h2>
  <?php if ($anos !== []): ?>
    <form method="get" action="<?= e($url('/parlamentar')) ?>#votos" class="filtros">
      <input type="hidden" name="casa" value="<?= e($p['casa']) ?>">
      <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
      <label>Ano
        <select name="ano">
          <option value="">Todos</option>
          <?php foreach ($anos as $a): ?><option value="<?= $a ?>"<?= $filtros['ano'] === $a ? ' selected' : '' ?>><?= $a ?></option><?php endforeach; ?>
        </select>
      </label>
      <label>Registro
        <select name="voto">
          <?php foreach (['' => 'Todos', 'presente' => 'Votou', 'sim' => 'Sim', 'nao' => 'Não', 'abstencao' => 'Abstenção', 'obstrucao' => 'Obstrução', 'ausente' => 'Não votou'] as $v => $r): ?>
            <option value="<?= e($v) ?>"<?= $filtros['voto'] === $v ? ' selected' : '' ?>><?= e($r) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <button type="submit" class="botao">Filtrar</button>
    </form>
  <?php endif; ?>
  <?php if ($historico['itens'] === []): ?>
    <p class="vazio">Nenhum registro<?= $filtros['ano'] || $filtros['voto'] ? ' com esses filtros' : '' ?>. Votações simbólicas e secretas não registram cada parlamentar.</p>
  <?php else: ?>
    <div class="rolagem">
      <table class="tabela">
        <thead><tr><th scope="col">Data</th><th scope="col">Proposição</th><th scope="col">Registro</th><th scope="col">Partido na data</th><th scope="col">Maioria do partido</th>
          <?php if ($p['casa'] === 'camara'): ?><th scope="col">Governo orientou</th><?php endif; ?></tr></thead>
        <tbody>
          <?php foreach ($historico['itens'] as $item): ?>
            <tr>
              <td><?= e($data($item['data'])) ?></td>
              <td><?php require __DIR__ . '/../votacao/_identificacao.php'; ?><?= isset($resultados[$item['resultado']]) ? ' <span class="nota">(' . e($resultados[$item['resultado']]) . ')</span>' : '' ?>
                <?php if ($item['descricao']): ?><br><span class="nota"><?= e(mb_strimwidth((string) $item['descricao'], 0, 160, '…')) ?></span><?php endif; ?></td>
              <td><?= e($rotuloVoto($item['voto'])) ?></td>
              <td><?= e((string) $item['partido']) ?><?= $item['partido_da_epoca'] ? '' : ' <span class="nota">(atual)</span>' ?></td>
              <td><?= e($item['maioria_partido'] ? $rotuloVoto($item['maioria_partido']) : '-') ?></td>
              <?php if ($p['casa'] === 'camara'): ?><td><?= e($item['orientacao_governo'] ? $rotuloVoto($item['orientacao_governo']) : '-') ?></td><?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($historico['paginas'] > 1): ?>
      <nav class="paginacao" aria-label="Páginas">
        <?php if ($historico['pagina'] > 1): ?><a href="<?= e($link(['pagina' => $historico['pagina'] - 1])) ?>">Mais recentes</a><?php endif; ?>
        <span>Página <?= (int) $historico['pagina'] ?> de <?= (int) $historico['paginas'] ?></span>
        <?php if ($historico['pagina'] < $historico['paginas']): ?><a href="<?= e($link(['pagina' => $historico['pagina'] + 1])) ?>">Mais antigas</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</section>

<section id="autoria">
  <h2>Proposições de autoria</h2>
  <?php if ($autoria === []): ?>
    <p class="vazio">Nenhuma proposição acompanhada pelo app tem este parlamentar como primeiro autor.</p>
  <?php else: ?>
    <ul class="pauta">
      <?php foreach ($autoria as $item): ?>
        <li><strong><?php require __DIR__ . '/../votacao/_identificacao.php'; ?></strong>
          <?= $item['situacao'] ? '<span class="nota">' . e((string) $item['situacao']) . '</span>' : '' ?>
          <p><?= e((string) $item['ementa']) ?></p></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <p class="nota">Só as proposições que o app acompanha (PL, PEC, PLP, MPV, PDL e PLV que passaram pela pauta ou pelas votações). A fonte informa o autor pelo nome, então um homônimo pode aparecer aqui.</p>
</section>

<p class="nota"><a href="<?= e($url('/parlamentares?uf=' . rawurlencode((string) $p['uf']))) ?>">Outros parlamentares de <?= e((string) $p['uf']) ?></a></p>
