<?php /** Botão "Acompanhar por e-mail" na ficha da proposição. Usa $p, $usuario, $csrf, $url e $acompanhando (null = recurso indisponível). */ ?>
<?php if (isset($acompanhando) && $acompanhando !== null): ?>
  <div class="acompanhar">
    <?php if ($usuario): ?>
      <form method="post" action="<?= e($url($acompanhando ? '/acompanhar/remover-proposicao' : '/acompanhar/adicionar-proposicao')) ?>" class="inline">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
        <input type="hidden" name="voltar" value="proposicao">
        <button type="submit" class="botao secundario"><?= $acompanhando ? 'Deixar de acompanhar' : 'Acompanhar por e-mail' ?></button>
      </form>
      <span class="nota"><?= $acompanhando ? 'Você recebe as novidades desta proposição no seu relatório por e-mail.' : 'Receba no seu relatório por e-mail a pauta, as votações, a tramitação e o resultado da consulta.' ?>
        <a href="<?= e($url('/acompanhar')) ?>">ver o que você acompanha</a></span>
    <?php else: ?>
      <p class="nota">Para acompanhar esta proposição por e-mail, entre na sua conta pelo menu no alto da página.</p>
    <?php endif; ?>
  </div>
<?php endif; ?>
