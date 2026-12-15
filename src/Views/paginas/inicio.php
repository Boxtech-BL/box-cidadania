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
    <p class="nota">A votação no app abre em breve. Por enquanto, veja o que está na pauta.</p>
    <?php
    $nomesCasa = ['camara' => 'Câmara dos Deputados', 'senado' => 'Senado Federal'];
    $diasSemana = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
    ?>
    <?php foreach ($sessoes as $sessao): ?>
      <article class="sessao">
        <h3><?= e($nomesCasa[$sessao['casa']] ?? $sessao['casa']) ?>
          <small><?= e($diasSemana[(int) $sessao['data_sessao']->format('w')] . ', ' . $sessao['data_sessao']->format('d/m') . ' às ' . $sessao['data_sessao']->format('H\hi')) ?></small></h3>
        <?php if ($sessao['itens'] === []): ?>
          <p class="vazio">Pauta ainda não divulgada.</p>
        <?php else: ?>
          <ul class="pauta">
            <?php foreach ($sessao['itens'] as $item): ?>
              <li>
                <strong><?php if ($item['link']): ?><a href="<?= e($item['link']) ?>" rel="noopener" target="_blank"><?= e(\BoxCidadania\Pauta\PautaSemana::identificacao($item)) ?></a><?php else: ?><?= e(\BoxCidadania\Pauta\PautaSemana::identificacao($item)) ?><?php endif; ?></strong>
                <?php if ($item['situacao_item'] === 'votado'): ?><span class="selo">votado</span><?php endif; ?>
                <p><?= e($item['resumo'] !== null && $item['resumo_revisado_em'] !== null ? $item['resumo'] : $item['ementa']) ?></p>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  <?php endif; ?>
</section>
