<section class="destaque">
  <h1>Acompanhe o que o Congresso vai votar e dê a sua opinião</h1>
  <p>Veja as proposições na pauta da Câmara dos Deputados e do Senado Federal, registre se você é a favor, contra ou se abstém, e compare depois com a votação real e com os parlamentares do seu estado.</p>
  <p class="nota">É uma consulta informal entre usuários do app, sem valor estatístico ou oficial.</p>
  <?php if (!$usuario): ?>
    <p><a class="botao" href="<?= e($url('/cadastro')) ?>">Criar conta</a> <a href="<?= e($url('/entrar')) ?>">Já tenho conta</a></p>
  <?php elseif (!\BoxCidadania\Auth\AuthService::podeVotar($usuario)): ?>
    <p>Para votar, falta:
      <?= $usuario['email_verificado_em'] === null ? 'confirmar o seu e-mail' : '' ?>
      <?= ($usuario['email_verificado_em'] === null && $usuario['consentimento_politico_em'] === null) ? 'e' : '' ?>
      <?php if ($usuario['consentimento_politico_em'] === null): ?><a href="<?= e($url('/consentimento')) ?>">dar o consentimento para o tratamento da sua opinião política</a><?php endif; ?>.
    </p>
  <?php endif; ?>
</section>
<section>
  <h2>Pauta da semana</h2>
  <?php if (empty($sessoes)): ?>
    <p class="vazio">Nenhuma sessão deliberativa marcada na Câmara ou no Senado nos próximos 7 dias.</p>
  <?php else: ?>
    <p class="nota">Projetos de lei, PECs, projetos de lei complementar, medidas provisórias e projetos de decreto legislativo. A votação no app fica aberta até o início da sessão. <a href="<?= e($url('/proposicoes')) ?>">Ver todas as proposições</a></p>
    <?php
    $opcoes = \BoxCidadania\Votacao\VotacaoService::VOTOS;
    $meusVotos = $meusVotos ?? [];
    $nomesCasa = ['camara' => 'Câmara dos Deputados', 'senado' => 'Senado Federal'];
    $diasSemana = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
    ?>
    <?php foreach ($sessoes as $sessao): ?>
      <article class="sessao">
        <h3><?= e($nomesCasa[$sessao['casa']] ?? $sessao['casa']) ?>
          <small><?= e($diasSemana[(int) $sessao['data_sessao']->format('w')] . ', ' . $sessao['data_sessao']->format('d/m') . ' às ' . $sessao['data_sessao']->format('H\hi')) ?></small></h3>
        <?php if ($sessao['itens'] === [] && !$sessao['pauta_divulgada']): ?>
          <p class="vazio">Pauta ainda não divulgada.</p>
        <?php elseif ($sessao['itens'] === []): ?>
          <p class="vazio">Nenhum projeto para votar nesta sessão (só requerimentos e outros itens de procedimento).</p>
        <?php else: ?>
          <ul class="pauta">
            <?php foreach ($sessao['itens'] as $item): ?>
              <li>
                <strong><?php require __DIR__ . '/../votacao/_identificacao.php'; ?></strong>
                <?php if ($item['situacao_item'] === 'votado'): ?><span class="selo">votado</span><?php endif; ?>
                <?php if (isset($meusVotos[(int) $item['id']])): ?>
                  <span class="selo meu-voto">seu voto: <?= e(mb_strtolower($opcoes[$meusVotos[(int) $item['id']]])) ?></span>
                <?php elseif ($item['aberta']): ?>
                  <a class="selo acao" href="<?= e($url('/proposicao?id=' . (int) $item['id'] . '#votar')) ?>">votar</a>
                <?php endif; ?>
                <p><?= e($item['resumo'] !== null && $item['resumo_revisado_em'] !== null ? $item['resumo'] : $item['ementa']) ?></p>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/_votacoes_do_dia.php'; ?>
