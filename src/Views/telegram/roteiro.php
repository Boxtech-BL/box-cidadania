<?php
$titulo = 'Como criar o seu bot do Telegram';
?>
<div class="pagina-telegram">
<h1><?= e($titulo) ?></h1>
<p>O Box Cidadania pode mandar o relatório dos parlamentares que você acompanha numa conversa do Telegram. Para isso você cria um bot, que é seu, e cadastra no app o <strong>token</strong> dele (a "senha" do bot) e o <strong>chat</strong> onde quer receber. Leva uns 3 minutos e é de graça. Dá para fazer pelo celular ou pelo computador.</p>

<ol class="roteiro">
  <li>
    <h3>Abra o Telegram e procure o @BotFather</h3>
    <p>Na busca do Telegram, digite <code>BotFather</code> e abra o que tem o <strong>selo azul de verificado</strong> e o nome exato <code>@BotFather</code>. Ele é o robô oficial do Telegram para criar bots. Desconfie de nomes parecidos.</p>
    <p>Se preferir, abra direto: <a href="https://t.me/BotFather" rel="noopener" target="_blank">t.me/BotFather</a>.</p>
  </li>
  <li>
    <h3>Crie o bot com /newbot</h3>
    <p>Toque em <strong>Iniciar</strong> (ou mande <code>/start</code>) e depois mande <code>/newbot</code>. O BotFather faz duas perguntas:</p>
    <p><strong>Nome do bot</strong>: o que aparece na conversa. Pode ser qualquer um, por exemplo <code>Meu Box Cidadania</code>.</p>
    <p><strong>Usuário do bot</strong>: precisa ser único e <strong>terminar em "bot"</strong>, sem espaços, por exemplo <code>maria_cidadania_bot</code>. Se já existir, ele pede outro.</p>
  </li>
  <li>
    <h3>Copie o token</h3>
    <p>O BotFather responde com uma mensagem que tem o token, parecido com:</p>
    <pre>123456789:AAHk3xZ-exemplo_de_token_9fQwErTyUi</pre>
    <p>Toque no token para copiar. <strong>Não mande o token para ninguém</strong>: quem tem o token controla o bot. O Box Cidadania guarda o token cifrado e nunca mostra de volta.</p>
  </li>
  <li>
    <h3>Mande um "oi" para o seu bot</h3>
    <p>Na mesma resposta, o BotFather mostra o link do seu bot (<code>t.me/maria_cidadania_bot</code>). Abra e toque em <strong>Iniciar</strong> (ou mande <code>/start</code>). <strong>Esse passo é obrigatório</strong>: o Telegram só deixa um bot escrever para quem falou com ele primeiro.</p>
    <p>O bot não vai responder nada agora. Tudo bem.</p>
  </li>
  <li>
    <h3>Cadastre no Box Cidadania</h3>
    <p>Entre na sua conta e vá em <a href="<?= e($url('/acompanhar/telegram')) ?>">Acompanhar &gt; Telegram</a>. Cole o token e clique em <strong>Salvar e conferir no Telegram</strong>. O app confere o token e descobre sozinho o seu <strong>chat_id</strong> (o número da conversa) a partir do "oi" que você mandou.</p>
    <p>Se aparecer "ainda não encontrado", mande <code>/start</code> de novo para o bot e clique em <strong>Descobrir meu chat</strong>.</p>
  </li>
  <li>
    <h3>Mande uma mensagem de teste</h3>
    <p>Clique em <strong>Enviar mensagem de teste</strong>. A prévia do seu relatório chega na conversa com o bot. Pronto: os próximos relatórios chegam por lá, na mesma frequência escolhida para o e-mail. Você escolhe se quer receber também por e-mail ou só pelo Telegram.</p>
  </li>
</ol>

<section>
  <h2>Perguntas comuns</h2>
  <h3>Quero descobrir o chat_id sozinho</h3>
  <p>Não precisa, o app descobre. Mas, se quiser: depois de mandar <code>/start</code> ao bot, abra no navegador o endereço abaixo, trocando <code>SEU_TOKEN</code> pelo token, e procure o número depois de <code>"chat":{"id":</code>. Esse é o chat_id (em grupos ele começa com <code>-</code>).</p>
  <pre>https://api.telegram.org/botSEU_TOKEN/getUpdates</pre>
  <p class="nota">Esse endereço é do próprio Telegram. Não cole o token em sites ou bots de terceiros que dizem "descobrir o seu ID".</p>

  <h3>Posso receber num grupo?</h3>
  <p>Pode. Adicione o seu bot ao grupo, mande no grupo <code>/start@usuario_do_seu_bot</code> e, no Box Cidadania, clique em <strong>Trocar de chat</strong>. O app passa a usar o grupo.</p>

  <h3>Como paro de receber?</h3>
  <p>Em <a href="<?= e($url('/acompanhar/telegram')) ?>">Acompanhar &gt; Telegram</a>: <strong>Pausar o Telegram</strong> (os relatórios voltam só para o e-mail) ou <strong>Remover o bot</strong> (apagamos o token e o chat). Para apagar o bot de vez, mande <code>/deletebot</code> ao @BotFather.</p>

  <h3>Acho que o token vazou</h3>
  <p>Mande <code>/revoke</code> ao @BotFather e escolha o bot: ele cria um token novo e o antigo para de funcionar. Depois cole o token novo em <strong>Trocar o token</strong>.</p>

  <h3>O bot pode ler as minhas conversas?</h3>
  <p>Não. Um bot só vê as mensagens mandadas para ele mesmo (ou comandos para ele num grupo). O Box Cidadania só usa o bot para mandar os seus relatórios e, quando você pede, para achar o chat do seu "oi".</p>
</section>

<p><a class="botao" href="<?= e($url('/acompanhar/telegram')) ?>">Cadastrar o meu bot</a></p>
</div>
