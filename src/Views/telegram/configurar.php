<?php
/**
 * @var array<string, mixed>|null $telegram configuração sem o token
 * @var array<string, mixed>|null $assinatura
 * @var bool $temLista
 */
$titulo = 'Receber os relatórios pelo Telegram';
$pausado = $telegram !== null && $telegram['pausado_em'] !== null;
$campoCsrf = '<input type="hidden" name="_csrf" value="' . e($csrf) . '">';
?>
<h1><?= e($titulo) ?></h1>
<p><a href="<?= e($url('/acompanhar')) ?>">Voltar para Acompanhar</a></p>
<p>Além do e-mail (ou no lugar dele), o relatório dos parlamentares que você acompanha pode chegar numa conversa do Telegram, mandado por um bot que é <strong>seu</strong>: você cria o bot no @BotFather, cola aqui o token dele e manda um "oi" para ele. Não sabe como? Siga o <a href="<?= e($url('/telegram')) ?>">passo a passo para criar o bot</a> (leva uns 3 minutos).</p>

<?php if (!$temLista): ?>
  <p class="alerta">Você ainda não escolheu nenhum parlamentar nem proposição. <a href="<?= e($url('/acompanhar')) ?>">Escolha em Acompanhar</a> para começar a receber os relatórios.</p>
<?php endif; ?>

<?php if ($telegram === null): ?>
  <section>
    <h2>Cadastrar o seu bot</h2>
    <form method="post" action="<?= e($url('/acompanhar/telegram/salvar')) ?>" class="formulario" autocomplete="off">
      <?= $campoCsrf ?>
      <label>Token do bot (o @BotFather manda ao criar o bot)
        <input type="password" name="token" required autocomplete="off" spellcheck="false" placeholder="123456789:AAH..." inputmode="text">
      </label>
      <label>chat_id <span class="nota">(opcional: deixe em branco e o app descobre sozinho depois que você mandar /start ao bot)</span>
        <input type="text" name="chat_id" inputmode="numeric" pattern="-?[0-9]{1,20}" autocomplete="off">
      </label>
      <div><button type="submit" class="botao">Salvar e conferir no Telegram</button></div>
      <p class="nota">O token é guardado cifrado e nunca é mostrado de volta, nem para você. Ele só é usado para mandar os seus relatórios.</p>
    </form>
  </section>
<?php else: ?>
  <section>
    <h2>Seu bot</h2>
    <ul class="dados">
      <li>Bot: <strong>@<?= e((string) $telegram['bot_usuario']) ?></strong>
        <?php if ($telegram['bot_usuario']): ?>(<a href="https://t.me/<?= e(rawurlencode((string) $telegram['bot_usuario'])) ?>" rel="noopener" target="_blank">abrir no Telegram</a>)<?php endif; ?></li>
      <li>Token: guardado cifrado <span class="nota">(não é mostrado)</span></li>
      <li>Chat: <?php if ($telegram['chat_id'] === null): ?><span class="selo pendente">ainda não encontrado</span>
        <?php else: ?><strong><?= e((string) $telegram['chat_id']) ?></strong><?= $telegram['chat_nome'] ? ' (' . e((string) $telegram['chat_nome']) . ')' : '' ?><?php endif; ?></li>
      <li>Situação: <?= $telegram['chat_id'] === null ? '<span class="selo pendente">falta o chat</span>'
        : ($pausado ? '<span class="selo pendente">pausado</span>' : '<span class="selo">ativo</span>') ?></li>
      <?php if ($telegram['ultimo_envio_em']): ?>
        <li>Última mensagem: <?= e((new DateTimeImmutable((string) $telegram['ultimo_envio_em']))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d/m/Y H:i')) ?></li>
      <?php endif; ?>
    </ul>
    <?php if ($telegram['ultimo_erro']): ?>
      <p class="alerta">Último problema: <?= e((string) $telegram['ultimo_erro']) ?><?= $pausado && (int) $telegram['falhas_seguidas'] > 0 ? ' Pausamos o Telegram e os relatórios voltaram para o e-mail. Corrija e clique em "Retomar".' : '' ?></p>
    <?php endif; ?>

    <?php if ($telegram['chat_id'] === null): ?>
      <p>No Telegram, abra a conversa com <strong>@<?= e((string) $telegram['bot_usuario']) ?></strong>, toque em <strong>Iniciar</strong> (ou mande <code>/start</code>) e depois clique abaixo.</p>
      <form method="post" action="<?= e($url('/acompanhar/telegram/descobrir')) ?>" class="inline"><?= $campoCsrf ?>
        <button type="submit" class="botao">Descobrir meu chat</button></form>
    <?php else: ?>
      <div class="acompanhar">
        <form method="post" action="<?= e($url('/acompanhar/telegram/testar')) ?>" class="inline"><?= $campoCsrf ?>
          <button type="submit" class="botao">Enviar mensagem de teste</button></form>
        <form method="post" action="<?= e($url($pausado ? '/acompanhar/telegram/retomar' : '/acompanhar/telegram/pausar')) ?>" class="inline"><?= $campoCsrf ?>
          <button type="submit" class="botao secundario"><?= $pausado ? 'Retomar o Telegram' : 'Pausar o Telegram' ?></button></form>
        <form method="post" action="<?= e($url('/acompanhar/telegram/descobrir')) ?>" class="inline"><?= $campoCsrf ?>
          <button type="submit" class="botao secundario">Trocar de chat</button></form>
      </div>
      <p class="nota">O teste manda a prévia do seu relatório (até <?= \BoxCidadania\Http\TelegramController::MAX_TESTES_DIA ?> por dia). "Trocar de chat" usa a última conversa que escreveu ao bot, por exemplo um grupo onde você o adicionou.</p>
    <?php endif; ?>
  </section>

  <section>
    <h2>Por onde receber</h2>
    <form method="post" action="<?= e($url('/acompanhar/telegram/email')) ?>" class="formulario"><?= $campoCsrf ?>
      <label class="marcar"><input type="radio" name="receber_email" value="1"<?= $telegram['receber_email'] ? ' checked' : '' ?>>
        <span><strong>Telegram e e-mail</strong></span></label>
      <label class="marcar"><input type="radio" name="receber_email" value="0"<?= $telegram['receber_email'] ? '' : ' checked' ?>>
        <span><strong>Só Telegram</strong> <span class="nota">se o Telegram falhar, o relatório daquele período vai por e-mail</span></span></label>
      <div><button type="submit" class="botao">Salvar</button></div>
    </form>
    <p class="nota">A frequência (diária, semanal ou mensal) e os parlamentares são os mesmos do e-mail: mude em <a href="<?= e($url('/acompanhar')) ?>">Acompanhar</a>.</p>
  </section>

  <section>
    <h2>Trocar ou remover o bot</h2>
    <form method="post" action="<?= e($url('/acompanhar/telegram/salvar')) ?>" class="formulario" autocomplete="off"><?= $campoCsrf ?>
      <label>Novo token <span class="nota">(se você gerou outro no @BotFather ou quer usar outro bot)</span>
        <input type="password" name="token" required autocomplete="off" spellcheck="false" placeholder="123456789:AAH...">
      </label>
      <div><button type="submit" class="botao secundario">Trocar o token</button></div>
    </form>
    <form method="post" action="<?= e($url('/acompanhar/telegram/remover')) ?>"><?= $campoCsrf ?>
      <button type="submit" class="link">Remover o bot (apaga o token e o chat daqui)</button></form>
  </section>
<?php endif; ?>
