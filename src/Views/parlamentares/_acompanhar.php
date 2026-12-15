<?php /** Botão "Acompanhar por e-mail" na página do parlamentar. Usa $p, $usuario, $csrf e $url. */ ?>
<?php if (!empty($p['em_exercicio'])): ?>
  <div class="acompanhar">
    <?php if ($usuario): ?>
      <form method="post" action="<?= e($url('/acompanhar/adicionar')) ?>" class="inline">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="casa" value="<?= e((string) $p['casa']) ?>">
        <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
        <input type="hidden" name="voltar" value="parlamentar">
        <button type="submit" class="botao secundario">Acompanhar por e-mail</button>
      </form>
      <a href="<?= e($url('/acompanhar')) ?>" class="nota">ver quem você acompanha</a>
    <?php else: ?>
      <a href="<?= e($url('/entrar')) ?>" class="botao secundario">Entre para acompanhar por e-mail</a>
    <?php endif; ?>
  </div>
<?php endif; ?>
