<?php /** @var array<string, mixed> $parl @var int $tamanho 48 ou 120 */ ?>
<?php if (!empty($parl['foto_url']) && preg_match('#^https://www\.(camara|senado)\.leg\.br/#', (string) $parl['foto_url'])): ?>
  <img class="foto foto-<?= (int) $tamanho ?>" src="<?= e($parl['foto_url']) ?>" alt="" loading="lazy" referrerpolicy="no-referrer">
<?php else: ?>
  <span class="foto foto-<?= (int) $tamanho ?>" aria-hidden="true"></span>
<?php endif; ?>
