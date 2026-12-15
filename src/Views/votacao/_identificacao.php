<?php /** @var array<string, mixed> $item */ ?>
<a href="<?= e($url('/proposicao?id=' . (int) $item['id'])) ?>"><?= e(\BoxCidadania\Pauta\PautaSemana::identificacao($item)) ?></a>
