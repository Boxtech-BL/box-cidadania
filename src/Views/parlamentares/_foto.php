<?php /** @var array<string, mixed> $parl @var int $tamanho 48 ou 120. A foto vem de /foto (ver FotoParlamentar). */ ?>
<img class="foto foto-<?= (int) $tamanho ?>" src="<?= e($url('/foto?casa=' . rawurlencode((string) $parl['casa']) . '&id=' . (int) $parl['id'])) ?>" alt="" loading="lazy">
