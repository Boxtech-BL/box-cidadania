<?php /** @var callable $url */ ?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e(($titulo ?? null) ? $titulo . ' - ' . $appNome : $appNome) ?></title>
  <meta name="theme-color" content="#12355b">
  <link rel="manifest" href="<?= e($url('/manifest.webmanifest')) ?>">
  <link rel="icon" href="<?= e($url('/assets/icone.svg')) ?>" type="image/svg+xml">
  <link rel="stylesheet" href="<?= e($url('/assets/estilo.css?v=3')) ?>">
  <script src="<?= e($url('/assets/app.js?v=2')) ?>" defer data-base="<?= e($url('')) ?>"></script>
</head>
<body>
  <a class="pular" href="#conteudo">Pular para o conteúdo</a>
  <?php
  $caminhoAtual = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
  $atual = static fn (string $rota): string => str_ends_with(rtrim($caminhoAtual, '/'), $rota) ? ' aria-current="page"' : '';
  ?>
  <header class="topo" id="topo">
    <div class="topo-dentro">
      <a class="marca" href="<?= e($url('/')) ?>"><img src="<?= e($url('/assets/icone.svg')) ?>" alt="" width="32" height="32"><span><?= e($appNome) ?><small>Você e o Congresso</small></span></a>
      <button type="button" class="menu-botao" aria-expanded="false" aria-controls="menu-principal">Menu</button>
      <nav aria-label="Principal" id="menu-principal">
        <a href="<?= e($url('/proposicoes')) ?>"<?= $atual('/proposicoes') ?>>Proposições</a>
        <a href="<?= e($url('/estatisticas')) ?>"<?= $atual('/estatisticas') ?>>Estatísticas</a>
        <a href="<?= e($url('/parlamentares')) ?>"<?= $atual('/parlamentares') ?>><?= $usuario ? 'Seus parlamentares' : 'Parlamentares' ?></a>
        <?php if ($usuario): ?>
          <a href="<?= e($url('/meus-votos')) ?>"<?= $atual('/meus-votos') ?>>Meus votos</a>
          <a href="<?= e($url('/acompanhar')) ?>"<?= $atual('/acompanhar') ?>>Acompanhar</a>
          <a href="<?= e($url('/conta')) ?>"<?= $atual('/conta') ?>>Minha conta</a>
          <form method="post" action="<?= e($url('/sair')) ?>" class="inline">
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <button type="submit" class="link">Sair</button>
          </form>
        <?php else: ?>
          <a href="<?= e($url('/entrar')) ?>" class="entrar"<?= $atual('/entrar') ?>>Entrar</a>
          <a href="<?= e($url('/cadastro')) ?>" class="botao"<?= $atual('/cadastro') ?>>Criar conta</a>
        <?php endif; ?>
      </nav>
    </div>
  </header>
  <main id="conteudo">
    <?php if ($aviso): ?><p class="aviso" role="status"><?= e($aviso) ?></p><?php endif; ?>
    <?php if ($usuario && $usuario['email_verificado_em'] === null): ?>
      <div class="alerta">
        Confirme o seu e-mail para poder votar. Não recebeu?
        <form method="post" action="<?= e($url('/reenviar-verificacao')) ?>" class="inline">
          <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
          <button type="submit" class="link">Enviar de novo</button>
        </form>
      </div>
    <?php endif; ?>
    <?= $conteudo ?>
  </main>
  <footer class="rodape">
    <div class="rodape-dentro">
      <p><strong><?= e($appNome) ?></strong> é um app independente, sem ligação com a Câmara dos Deputados, o Senado Federal ou partidos. A consulta é informal entre usuários do app, sem valor estatístico ou oficial.</p>
      <p>Dados: dados abertos da Câmara dos Deputados e do Senado Federal.</p>
      <p><a href="<?= e($url('/termos')) ?>">Termos de uso</a> · <a href="<?= e($url('/privacidade')) ?>">Política de privacidade</a></p>
      <p class="creditos">Fotos (reduzidas): Congresso Nacional, Geraldo Magela/Agência Senado; Plenário da Câmara dos Deputados e Plenário do Senado, Jonas Pereira/Agência Senado.
        Licença <a href="https://creativecommons.org/licenses/by/2.0/deed.pt-br" rel="noopener license" target="_blank">CC BY 2.0</a>, via
        <a href="https://commons.wikimedia.org/wiki/File:Congresso_Nacional_(28082801224).jpg" rel="noopener" target="_blank">Wikimedia Commons</a>
        (<a href="https://commons.wikimedia.org/wiki/File:Plen%C3%A1rio_do_Congresso_(21630525922).jpg" rel="noopener" target="_blank">Câmara</a>,
        <a href="https://commons.wikimedia.org/wiki/File:Plen%C3%A1rio_do_Senado_(27892785047).jpg" rel="noopener" target="_blank">Senado</a>).
        Fotos dos parlamentares: Câmara dos Deputados e Senado Federal.</p>
    </div>
  </footer>
</body>
</html>
