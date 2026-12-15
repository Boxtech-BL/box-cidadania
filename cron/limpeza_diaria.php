<?php

declare(strict_types=1);

// Limpeza diária (1x por dia). Roda pelo workflow agendado do GitHub (/tarefas/limpeza) ou aqui:
//   php /home/SEU_LOGIN/public_html/cidadania/cron/limpeza_diaria.php
// Ver src/Support/LimpezaDiaria.php.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/config/bootstrap.php';

$pdo = \BoxCidadania\Support\Database::conectar();
echo (new \BoxCidadania\Support\LimpezaDiaria($pdo, RAIZ . '/storage/cache/api'))->rodar() . PHP_EOL;
