<?php
use BoxCidadania\Auth\AuthService;
use BoxCidadania\Pauta\PautaSemana;
use BoxCidadania\Support\Grafico;
use BoxCidadania\Votacao\Materias;
use BoxCidadania\Votacao\VotacaoService;

$ident = PautaSemana::identificacao($p);
$titulo = $ident;
$nomesCasa = ['camara' => 'Câmara dos Deputados', 'senado' => 'Senado Federal'];
$opcoes = VotacaoService::VOTOS;
$votosParl = VotacaoService::VOTOS_PARLAMENTAR;
$situacoesPauta = ['novo' => 'na pauta', 'mantido' => 'na pauta', 'retirado' => 'retirado de pauta', 'adiado' => 'adiado', 'votado' => 'votado'];
$resultados = ['aprovada' => 'Aprovada', 'rejeitada' => 'Rejeitada'];
$quando = static fn ($d) => (new DateTimeImmutable((string) $d))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d/m/Y \à\s H\hi');
?>
<p class="nota"><a href="<?= e($url('/proposicoes')) ?>">Proposições</a> · <?= e($nomesCasa[$p['casa']] ?? $p['casa']) ?></p>
<h1><?= e($ident) ?> <small class="nota"><?= e(Materias::NOMES[$p['tipo']] ?? '') ?></small></h1>
<p class="ementa"><?= e($p['resumo'] !== null && $p['resumo_revisado_em'] !== null ? $p['resumo'] : $p['ementa']) ?></p>
<?php if ($p['resumo'] !== null && $p['resumo_revisado_em'] !== null): ?><p class="nota">Ementa oficial: <?= e($p['ementa']) ?></p><?php endif; ?>

<dl class="ficha">
  <?php if ($p['autor']): ?><dt>Autor</dt><dd><?= e($p['autor']) ?></dd><?php endif; ?>
  <?php if ($p['tema']): ?><dt>Tema</dt><dd><?= e($p['tema']) ?></dd><?php endif; ?>
  <?php if ($p['situacao']): ?><dt>Situação</dt><dd><?= e($p['situacao']) ?></dd><?php endif; ?>
  <?php if ($p['pauta'] !== []): ?>
    <dt>No plenário</dt>
    <dd><?php foreach ($p['pauta'] as $i => $pi): ?><?= $i > 0 ? '<br>' : '' ?><?= e($quando($pi['data_sessao']) . ' - ' . ($situacoesPauta[$pi['situacao_item']] ?? $pi['situacao_item'])) ?><?php endforeach; ?></dd>
  <?php endif; ?>
  <?php if ($p['link'] || $p['link_inteiro_teor']): ?>
    <dt>Fonte oficial</dt>
    <dd>
      <?php if ($p['link']): ?><a href="<?= e($p['link']) ?>" rel="noopener" target="_blank">Página da proposição</a><?php endif; ?>
      <?php if ($p['link_inteiro_teor']): ?><?= $p['link'] ? ' · ' : '' ?><a href="<?= e($p['link_inteiro_teor']) ?>" rel="noopener" target="_blank">Inteiro teor</a><?php endif; ?>
    </dd>
  <?php endif; ?>
</dl>
<?php if (is_file(__DIR__ . '/_acompanhar.php')) { require __DIR__ . '/_acompanhar.php'; } ?>

<section class="votar" id="votar">
  <h2>Sua opinião</h2>
  <?php if (!$p['aberta']): ?>
    <p class="nota">A sessão do plenário já começou ou a proposição saiu da pauta, mas você ainda pode votar. Votos dados ou mudados a partir daqui também contam no resultado e aparecem à parte, como votos de depois da sessão.</p>
  <?php endif; ?>
  <?php if (!$usuario): ?>
    <p>Para votar, entre na sua conta ou crie uma pelo menu no alto da página. É rápido e não pedimos CPF nem endereço.</p>
  <?php elseif (!AuthService::podeVotar($usuario)): ?>
    <p>Para votar, falta
      <?php if ($usuario['email_verificado_em'] === null): ?>confirmar o seu e-mail<?php endif; ?>
      <?= ($usuario['email_verificado_em'] === null && $usuario['consentimento_politico_em'] === null) ? 'e' : '' ?>
      <?php if ($usuario['consentimento_politico_em'] === null): ?><a href="<?= e($url('/consentimento')) ?>">dar o consentimento para o tratamento da sua opinião política</a><?php endif; ?>.
    </p>
  <?php else: ?>
    <form method="post" action="<?= e($url('/proposicao/votar')) ?>" class="opcoes-voto">
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="proposicao_id" value="<?= (int) $p['id'] ?>">
      <?php foreach ($opcoes as $valor => $rotulo): ?>
        <button type="submit" name="voto" value="<?= e($valor) ?>" class="botao <?= $meuVoto === $valor ? 'escolhido' : 'secundario' ?>" <?= $meuVoto === $valor ? 'aria-pressed="true"' : '' ?>><?= e($rotulo) ?></button>
      <?php endforeach; ?>
    </form>
    <p class="nota"><?= $meuVoto ? 'Seu voto: ' . e($opcoes[$meuVoto]) . ($meuVotoDepois ? ' (dado depois da sessão)' : '') . '. Você pode mudar quando quiser.' : 'Você pode mudar o voto quando quiser.' ?>
      <?php if ($p['aberta']): ?>Votos mudados depois do início da sessão passam a contar como votos de depois da sessão.<?php endif; ?>
      Consulta informal, sem valor oficial.</p>
  <?php endif; ?>
</section>

<section>
  <h2>Votação no plenário</h2>
  <?php if ($votacoes === []): ?>
    <p class="vazio">Ainda não há votação registrada no plenário.</p>
  <?php else: ?>
    <ul class="cartoes" data-cartoes>
      <?php foreach ($votacoes as $v):
          $v += ['tipo' => $p['tipo'], 'numero' => $p['numero'], 'ano' => $p['ano'], 'proposicao_id' => $p['id'], 'votacao_id' => $v['id']];
          $quandoTexto = $quando($v['data']);
          $extraResumo = null;
          $extraCorpo = null;
          $semLink = true;
          require __DIR__ . '/_cartao_votacao.php';
      endforeach; $semLink = false; ?>
    </ul>
  <?php endif; ?>
</section>

<section class="consulta">
  <h2>Resultado da consulta no app</h2>
  <?php if (!$usuario): ?>
    <p>Entre na sua conta para ver o resultado da consulta, comparar com a votação real e ver como votaram os parlamentares do seu estado. Use o menu no alto da página.</p>
  <?php elseif ($consulta === null): ?>
    <p>O resultado aparece depois do seu voto.</p>
  <?php else: ?>
    <?php
    $linhasConsulta = [];
    foreach ($consulta['recortes'] as $nomeRecorte => $r) {
        if ($r['suficiente']) {
            $linhasConsulta[] = ['rotulo' => (string) $nomeRecorte, 'partes' => [['A favor', $r['a_favor'], 'sim'], ['Contra', $r['contra'], 'nao'], ['Abstenção', $r['abstencao'], 'abstencao']],
                'texto' => VotacaoService::percentual($r['a_favor'], $r['total']) . ' a favor'];
        }
    }
    ?>
    <?= Grafico::linhas($linhasConsulta, 'Resultado da consulta no app por recorte', null, [['A favor', 'sim'], ['Contra', 'nao'], ['Abstenção', 'abstencao']]) ?>
    <table class="tabela">
      <caption class="nota">Só mostramos um recorte com <?= (int) $consulta['minimo'] ?> participantes ou mais.</caption>
      <thead><tr><th scope="col">Onde</th><th scope="col">A favor</th><th scope="col">Contra</th><th scope="col">Abstenção</th><th scope="col">Participantes</th></tr></thead>
      <tbody>
        <?php foreach ($consulta['recortes'] as $nome => $r): ?>
          <tr>
            <th scope="row"><?= e((string) $nome) ?></th>
            <?php if ($r['suficiente']): ?>
              <td><?= e(VotacaoService::percentual($r['a_favor'], $r['total'])) ?></td>
              <td><?= e(VotacaoService::percentual($r['contra'], $r['total'])) ?></td>
              <td><?= e(VotacaoService::percentual($r['abstencao'], $r['total'])) ?></td>
              <td><?= e(number_format((int) $r['total'], 0, ',', '.')) ?></td>
            <?php else: ?>
              <td colspan="4" class="nota">menos de <?= (int) $consulta['minimo'] ?> participantes</td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <?php if ($consulta['periodos'] !== []): ?>
      <table class="tabela">
        <caption class="nota">Brasil, separando quem votou antes da sessão do plenário de quem votou depois (já podendo saber o resultado real).</caption>
        <thead><tr><th scope="col">Quando</th><th scope="col">A favor</th><th scope="col">Contra</th><th scope="col">Abstenção</th><th scope="col">Participantes</th></tr></thead>
        <tbody>
          <?php foreach ($consulta['periodos'] as $nome => $r): ?>
            <tr>
              <th scope="row"><?= e((string) $nome) ?></th>
              <?php if ($r['suficiente']): ?>
                <td><?= e(VotacaoService::percentual($r['a_favor'], $r['total'])) ?></td>
                <td><?= e(VotacaoService::percentual($r['contra'], $r['total'])) ?></td>
                <td><?= e(VotacaoService::percentual($r['abstencao'], $r['total'])) ?></td>
                <td><?= e(number_format((int) $r['total'], 0, ',', '.')) ?></td>
              <?php else: ?>
                <td colspan="4" class="nota">menos de <?= (int) $consulta['minimo'] ?> participantes</td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>

    <?php if ($consulta['principal'] === null): ?>
      <p class="nota">A comparação com a votação real aparece quando o plenário votar.</p>
    <?php else: ?>
      <h3>Comparação com a votação real</h3>
      <?php $comp = $consulta['comparacao']; $res = $consulta['principal']['resultado']; ?>
      <?php if ($comp !== null): ?>
        <p>A maioria dos participantes do app foi <strong><?= e(mb_strtolower($opcoes[$comp['maioria']])) ?></strong>, e o plenário
          <strong><?= $res === 'aprovada' ? 'aprovou' : 'rejeitou' ?></strong>:
          <?= $comp['concorda'] ? 'o resultado real foi o mesmo da consulta.' : 'o resultado real foi o oposto da consulta.' ?></p>
        <?php $compAntes = $consulta['comparacaoAntes']; ?>
        <?php if ($consulta['periodos'] !== [] && $compAntes !== null): ?>
          <p class="nota">Só com os votos dados antes da sessão, a maioria foi <?= e(mb_strtolower($opcoes[$compAntes['maioria']])) ?>:
            <?= $compAntes['concorda'] ? 'o mesmo resultado do plenário.' : 'o oposto do resultado do plenário.' ?></p>
        <?php endif; ?>
      <?php elseif (isset($resultados[$res])): ?>
        <p>O plenário <strong><?= $res === 'aprovada' ? 'aprovou' : 'rejeitou' ?></strong>. A consulta no app ainda não tem participantes suficientes (ou deu empate) para comparar.</p>
      <?php endif; ?>
      <?php if ($meuVoto && isset($resultados[$res]) && $meuVoto !== 'abstencao'): ?>
        <p>Seu voto (<?= e(mb_strtolower($opcoes[$meuVoto])) ?>) <?= ($meuVoto === 'a_favor') === ($res === 'aprovada') ? 'coincidiu' : 'não coincidiu' ?> com o resultado do plenário.</p>
      <?php endif; ?>

      <h3>Seus parlamentares (<?= e($usuario['uf']) ?>)</h3>
      <?php if (!$consulta['principal']['nominal']): ?>
        <p class="nota"><?= $consulta['principal']['secreta'] ? 'A votação foi secreta' : 'A votação foi simbólica' ?>: não há registro do voto de cada parlamentar.</p>
      <?php elseif ($consulta['parlamentares'] === []): ?>
        <p class="vazio">Nenhum parlamentar do seu estado encontrado nesta votação.</p>
      <?php else: ?>
        <table class="tabela">
          <thead><tr><th scope="col"><?= $p['casa'] === 'senado' ? 'Senador(a)' : 'Deputado(a)' ?></th><th scope="col">Voto</th><?php if ($meuVoto): ?><th scope="col">Igual ao seu?</th><?php endif; ?></tr></thead>
          <tbody>
            <?php foreach ($consulta['parlamentares'] as $parl): $igual = VotacaoService::coincide($meuVoto, $parl['voto']); ?>
              <tr>
                <td><a href="<?= e($url('/parlamentar?casa=' . $p['casa'] . '&id=' . (int) $parl['id'])) ?>"><?= e($parl['nome']) ?></a><?= $parl['partido'] ? ' <span class="nota">(' . e($parl['partido']) . ')</span>' : '' ?></td>
                <td><?= $parl['voto'] === null ? '<span class="nota">não votou</span>' : e($votosParl[$parl['voto']] ?? ucfirst((string) $parl['voto'])) ?></td>
                <?php if ($meuVoto): ?><td><?= $igual === null ? '' : ($igual ? 'sim' : 'não') ?></td><?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    <?php endif; ?>
  <?php endif; ?>
</section>
