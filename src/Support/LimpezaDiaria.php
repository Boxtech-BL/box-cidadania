<?php

declare(strict_types=1);

namespace BoxCidadania\Support;

use BoxCidadania\Auth\LimiteTaxa;
use PDO;

/**
 * Limpeza diária: registros de limite de taxa com mais de 30 dias (IPs em hash), tokens vencidos
 * registros de envio dos relatórios com mais de 180 dias e respostas das APIs guardadas em cache há mais de 2 dias.
 */
final class LimpezaDiaria
{
    public function __construct(private PDO $pdo, private string $pastaCacheApi, private Clock $relogio = new Clock())
    {
    }

    public function rodar(): string
    {
        $eventos = (new LimiteTaxa($this->pdo, $this->relogio))->expurgar(30);
        $tokens = $this->pdo->exec("DELETE FROM tokens_usuario WHERE expira_em < now() - interval '7 days'");
        $envios = $this->pdo->exec("DELETE FROM acompanhamento_envios WHERE criado_em < now() - interval '180 days'");
        $cache = 0;
        foreach (glob(rtrim($this->pastaCacheApi, '/') . '/*.json') ?: [] as $arquivo) {
            if (filemtime($arquivo) < time() - 2 * 86400 && @unlink($arquivo)) {
                $cache++;
            }
        }
        return date('c') . " limpeza: {$eventos} eventos de limite, {$tokens} tokens, {$envios} registros de relatórios, {$cache} respostas em cache removidos";
    }
}
