<?php

declare(strict_types=1);

// Coleta da pauta, dos resultados e dos parlamentares da Câmara e do Senado, de hora em hora.
// Na Locaweb compartilhada o cron do painel só roda das 2h às 3h, por isso quem chama de hora em hora
// é o workflow agendado do GitHub (.github/workflows/coleta-agendada.yml), pelo endereço /tarefas/coletar.
// Este arquivo faz o mesmo pela linha de comando (SSH ou desenvolvimento):
//   php cron/coletar.php                    o que estiver agendado para esta hora (ver src/Coleta/AgendaColeta.php)
//   php cron/coletar.php --forcar           tudo agora
//   php cron/coletar.php --forcar --casa=camara
//   php cron/coletar.php --forcar --so=pauta   (parlamentares, cadastro, pauta, resultados ou presenca)

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/config/bootstrap.php';

use BoxCidadania\Coleta\Camara\CamaraFonte;
use BoxCidadania\Coleta\ClienteHttpCurl;
use BoxCidadania\Coleta\ExecucaoColeta;
use BoxCidadania\Coleta\Senado\SenadoFonte;
use BoxCidadania\Support\Database;
use BoxCidadania\Support\Migrator;

$opcoes = getopt('', ['forcar', 'casa:', 'so:']);

$pdo = Database::conectar();
(new Migrator($pdo, RAIZ . '/migrations'))->migrarSeNecessario(RAIZ . '/storage/cache/migracao.txt');

$http = ClienteHttpCurl::padrao();
$execucao = new ExecucaoColeta(
    $pdo,
    ['camara' => new CamaraFonte($http), 'senado' => new SenadoFonte($http)],
    arquivoTrava: RAIZ . '/storage/cache/coletar.lock',
);
$resultado = $execucao->rodar(
    isset($opcoes['forcar']),
    $opcoes['casa'] ?? null,
    $opcoes['so'] ?? null,
    static function (string $linha): void {
        echo $linha . "\n";
    },
);

exit($resultado['falhou'] ? 1 : 0);
