<?php

declare(strict_types=1);

namespace BoxCidadania\Coleta;

use PDO;

/** Grava cada execução da coleta em coleta_execucoes (sucesso, resumo ou erro) para o painel administrativo. */
final class RegistroColeta
{
    public function __construct(private PDO $pdo)
    {
    }

    /** Uma execução sem fim depois disso foi encerrada pelo servidor (tempo limite do PHP ou do proxy da Locaweb). */
    public const ABANDONADA_MINUTOS = 15;

    /**
     * Marca como falha as execuções que começaram há mais de ABANDONADA_MINUTOS e nunca terminaram:
     * o PHP foi encerrado no meio (tempo limite), sem chance de gravar o fim.
     */
    public function fecharAbandonadas(): int
    {
        return (int) $this->pdo->exec("UPDATE coleta_execucoes SET terminada_em = now(), sucesso = FALSE,
                erro = 'Interrompida: o servidor encerrou a execução antes do fim (provável tempo limite).'
            WHERE terminada_em IS NULL AND iniciada_em < now() - interval '" . self::ABANDONADA_MINUTOS . " minutes'");
    }

    /**
     * @param callable(): array<string, mixed> $tarefa devolve o resumo
     * @return array<string, mixed>
     */
    public function executar(string $casa, string $tipo, callable $tarefa): array
    {
        $stmt = $this->pdo->prepare('INSERT INTO coleta_execucoes (casa, tipo) VALUES (?, ?) RETURNING id');
        $stmt->execute([$casa, $tipo]);
        $id = (int) $stmt->fetchColumn();
        try {
            $resumo = $tarefa();
        } catch (\Throwable $e) {
            $this->pdo->prepare('UPDATE coleta_execucoes SET terminada_em = now(), sucesso = FALSE, erro = ? WHERE id = ?')
                ->execute([mb_substr($e->getMessage(), 0, 2000), $id]);
            throw $e;
        }
        $this->pdo->prepare('UPDATE coleta_execucoes SET terminada_em = now(), sucesso = TRUE, resumo = ? WHERE id = ?')
            ->execute([json_encode($resumo, JSON_UNESCAPED_UNICODE), $id]);
        return $resumo;
    }
}
