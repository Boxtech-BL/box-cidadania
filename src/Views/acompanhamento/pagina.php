<?php
use BoxCidadania\Acompanhamento\Acompanhamento;
use BoxCidadania\Acompanhamento\Periodo;
use BoxCidadania\Pauta\PautaSemana;
use BoxCidadania\Tramitacao\Desfecho;

/**
 * @var array<string, mixed>|null $assinatura
 * @var list<array<string, mixed>> $acompanhados
 * @var list<string> $chavesAcompanhados
 * @var array{nome: string, uf: string} $busca
 * @var list<array<string, mixed>> $opcoes
 * @var list<array<string, mixed>> $proposicoes
 */
$titulo = 'Acompanhar meu Deputado ou Senador';
$frequencia = (string) ($assinatura['frequencia'] ?? 'semanal');
$pausado = $assinatura !== null && $assinatura['pausado_em'] !== null;
$cargo = static fn (array $p): string => $p['casa'] === 'senado' ? 'Senador(a)' : 'Deputado(a) federal';
$explica = [
    'diaria' => 'todo dia de manhã, com as votações do dia anterior (só nos dias com novidade)',
    'semanal' => 'toda segunda-feira, com a semana anterior (segunda a domingo)',
    'mensal' => 'no dia 1º, com o mês anterior',
];
$tamanho = 48;
?>
<h1><?= e($titulo) ?></h1>
<p>Escolha até <?= Acompanhamento::MAXIMO ?> deputados federais ou senadores e receba por e-mail um relatório da atuação de cada um: como votou em cada votação nominal do plenário, presença e ausências, as proposições votadas e quando votou diferente da maioria do partido.</p>
<p>Você também pode acompanhar até <?= Acompanhamento::MAXIMO_PROPOSICOES ?> proposições, pelo botão "Acompanhar por e-mail" na página de cada uma: o mesmo e-mail traz a pauta, as votações no plenário, a tramitação e o resultado da consulta do app.</p>

<?php if ($usuario['email_verificado_em'] === null): ?>
  <p class="alerta">Os relatórios só são enviados depois que você confirmar o seu e-mail.</p>
<?php endif; ?>

<section>
  <h2>Quem você acompanha <span class="nota">(<?= count($acompanhados) ?> de <?= Acompanhamento::MAXIMO ?>)</span></h2>
  <?php if ($acompanhados === []): ?>
    <p class="vazio">Nenhum parlamentar ainda. Escolha abaixo.</p>
  <?php else: ?>
    <ul class="parlamentares">
      <?php foreach ($acompanhados as $parl): ?>
        <li>
          <?php require __DIR__ . '/../parlamentares/_foto.php'; ?>
          <div>
            <a href="<?= e($url('/parlamentar?casa=' . $parl['casa'] . '&id=' . (int) $parl['id'])) ?>"><strong><?= e($parl['nome']) ?></strong></a>
            <span class="nota"><?= e($cargo($parl)) ?> · <?= e(trim(($parl['partido'] ?? '') . ' - ' . ($parl['uf'] ?? ''), ' -')) ?><?= $parl['em_exercicio'] ? '' : ' · fora de exercício' ?></span>
            <form method="post" action="<?= e($url('/acompanhar/remover')) ?>">
              <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
              <input type="hidden" name="casa" value="<?= e($parl['casa']) ?>">
              <input type="hidden" name="id" value="<?= (int) $parl['id'] ?>">
              <button type="submit" class="link">Remover</button>
            </form>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>

<section>
  <h2>Proposições que você acompanha <span class="nota">(<?= count($proposicoes) ?> de <?= Acompanhamento::MAXIMO_PROPOSICOES ?>)</span></h2>
  <?php if ($proposicoes === []): ?>
    <p class="vazio">Nenhuma proposição ainda. Abra uma em <a href="<?= e($url('/proposicoes')) ?>">Proposições</a> e use "Acompanhar por e-mail".</p>
  <?php else: ?>
    <ul class="acompanhadas">
      <?php foreach ($proposicoes as $prop): ?>
        <li>
          <a href="<?= e($url('/proposicao?id=' . (int) $prop['id'])) ?>"><strong><?= e(PautaSemana::identificacao($prop)) ?></strong></a>
          <span class="nota"><?= $prop['casa'] === 'senado' ? 'Senado' : 'Câmara' ?><?php
            $sit = $prop['desfecho'] !== null ? (Desfecho::NOMES[$prop['desfecho']] ?? null) : $prop['situacao_tramitacao'];
            echo $sit ? ' · ' . e(mb_strimwidth((string) $sit, 0, 80, '…')) : '';
          ?></span>
          <br><span class="nota"><?= e(mb_strimwidth((string) $prop['ementa'], 0, 160, '…')) ?></span>
          <form method="post" action="<?= e($url('/acompanhar/remover-proposicao')) ?>" class="inline">
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="id" value="<?= (int) $prop['id'] ?>">
            <button type="submit" class="link">Remover</button>
          </form>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>

<section>
  <h2>Frequência do e-mail</h2>
  <form method="post" action="<?= e($url('/acompanhar/frequencia')) ?>" class="formulario">
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <?php foreach (Periodo::FREQUENCIAS as $valor => $rotulo): ?>
      <label class="marcar"><input type="radio" name="frequencia" value="<?= e($valor) ?>"<?= $valor === $frequencia ? ' checked' : '' ?>>
        <span><strong><?= e(ucfirst($rotulo)) ?></strong> <span class="nota"><?= e($explica[$valor]) ?></span></span></label>
    <?php endforeach; ?>
    <div><button type="submit" class="botao">Salvar frequência</button></div>
  </form>
  <?php if ($assinatura !== null): ?>
    <div class="acompanhar">
      Situação: <?= $pausado ? '<span class="selo pendente">pausado</span>' : '<span class="selo">ativo</span>' ?>
      <form method="post" action="<?= e($url($pausado ? '/acompanhar/retomar' : '/acompanhar/pausar')) ?>" class="inline">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <button type="submit" class="botao secundario"><?= $pausado ? 'Retomar os relatórios' : 'Pausar os relatórios' ?></button>
      </form>
    </div>
  <?php endif; ?>
  <p><a href="<?= e($url('/acompanhar/previa')) ?>">Ver como fica o relatório</a></p>
</section>

<section>
  <h2>Escolher parlamentares</h2>
  <form method="get" action="<?= e($url('/acompanhar')) ?>" class="filtros">
    <label>Estado
      <select name="uf">
        <?php foreach ($ufs as $u): ?>
          <option value="<?= e($u['sigla']) ?>"<?= $u['sigla'] === $busca['uf'] ? ' selected' : '' ?>><?= e($u['nome']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Ou busque pelo nome
      <input type="search" name="nome" value="<?= e($busca['nome']) ?>" placeholder="em todo o país">
    </label>
    <button type="submit" class="botao">Buscar</button>
  </form>
  <?php if ($opcoes === []): ?>
    <p class="vazio">Nenhum parlamentar em exercício encontrado.</p>
  <?php else: ?>
    <ul class="parlamentares">
      <?php foreach ($opcoes as $parl): $ja = in_array($parl['casa'] . ':' . $parl['id'], $chavesAcompanhados, true); ?>
        <li>
          <?php require __DIR__ . '/../parlamentares/_foto.php'; ?>
          <div>
            <a href="<?= e($url('/parlamentar?casa=' . $parl['casa'] . '&id=' . (int) $parl['id'])) ?>"><strong><?= e($parl['nome']) ?></strong></a>
            <span class="nota"><?= e($cargo($parl)) ?> · <?= e(trim(($parl['partido'] ?? '') . ' - ' . ($parl['uf'] ?? ''), ' -')) ?></span>
            <?php if ($ja): ?>
              <span class="selo">acompanhando</span>
            <?php else: ?>
              <form method="post" action="<?= e($url('/acompanhar/adicionar')) ?>">
                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="casa" value="<?= e($parl['casa']) ?>">
                <input type="hidden" name="id" value="<?= (int) $parl['id'] ?>">
                <button type="submit" class="link">+ Acompanhar</button>
              </form>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>

<section>
  <h2>Receber pelo Telegram</h2>
  <p>Prefere o Telegram? Cadastre um bot seu e receba o mesmo relatório por lá, junto com o e-mail ou no lugar dele.
    <a href="<?= e($url('/acompanhar/telegram')) ?>">Configurar o Telegram</a> · <a href="<?= e($url('/telegram')) ?>">Como criar o bot</a></p>
</section>
