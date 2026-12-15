<?php

declare(strict_types=1);

// Carga histórica das votações do plenário (Câmara e Senado), pela linha de comando (SSH ou desenvolvimento).
// Na hospedagem, quem chama é o workflow manual .github/workflows/carga-historica.yml, pelo endereço /tarefas/historico.
//   php cron/carga_historica.php                          continua de onde parou, até terminar
//   php cron/carga_historica.php --casa=senado
//   php cron/carga_historica.php --inicio=2021-12-01 --reiniciar

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/config/bootstrap.php';

use BoxCidadania\Coleta\Camara\CamaraFonte;
use BoxCidadania\Coleta\CargaHistorica;
use BoxCidadania\Coleta\ClienteHttpCurl;
use BoxCidadania\Coleta\Senado\SenadoFonte;
use BoxCidadania\Support\Database;
use BoxCidadania\Support\Migrator;

$opcoes = getopt('', ['casa:', 'inicio:', 'reiniciar']);

$pdo = Database::conectar();
(new Migrator($pdo, RAIZ . '/migrations'))->migrarSeNecessario(RAIZ . '/storage/cache/migracao.txt');

$http = ClienteHttpCurl::padrao();
$carga = new CargaHistorica(
    $pdo,
    ['camara' => new CamaraFonte($http), 'senado' => new SenadoFonte($http)],
    arquivoTrava: RAIZ . '/storage/cache/carga-historica.lock',
);
$reiniciar = isset($opcoes['reiniciar']);
$errosSeguidos = 0;
do {
    $r = $carga->rodar(60, $opcoes['casa'] ?? null, $opcoes['inicio'] ?? null, $reiniciar);
    $reiniciar = false;
    if ($r['ocupado']) {
        fwrite(STDERR, "Outra carga está rodando.\n");
        exit(1);
    }
    $erro = false;
    foreach ($r['casas'] as $casa => $c) {
        echo date('c') . " {$casa}: próximo dia {$c['proximo_dia']} de {$c['fim']}, "
            . json_encode($c['nesta_chamada']) . ($c['erro'] ? " ERRO {$c['erro']}" : '') . "\n";
        $erro = $erro || $c['erro'];
    }
    $errosSeguidos = $erro ? $errosSeguidos + 1 : 0;
} while (!$r['concluida'] && $errosSeguidos < 5);

exit($r['concluida'] ? 0 : 1);
