<?php

declare(strict_types=1);

namespace BoxCidadania\Support;

/**
 * Registro de erros em storage/logs/erros-AAAA-MM.log, com um código curto para localizar o registro.
 * Na hospedagem compartilhada o error_log do PHP pode ir para outro lugar, por isso o arquivo próprio.
 */
final class Log
{
    /** @return string código do registro */
    public static function erro(string $titulo, ?\Throwable $e = null): string
    {
        $codigo = bin2hex(random_bytes(4));
        $registro = sprintf("[%s] erro %s: %s\n%s\n\n", date('c'), $codigo, $titulo, $e ? (string) $e : '');
        $pasta = defined('RAIZ') ? RAIZ . '/storage/logs' : sys_get_temp_dir();
        if (@file_put_contents($pasta . '/erros-' . date('Y-m') . '.log', $registro, FILE_APPEND | LOCK_EX) === false) {
            error_log($registro);
        }
        return $codigo;
    }

    /**
     * O registro de um código, procurado nos arquivos dos últimos meses, com e-mails mascarados
     * (para mostrar no log público do GitHub Actions).
     */
    public static function buscar(string $codigo): ?string
    {
        if (!preg_match('/^[a-f0-9]{8}$/', $codigo)) {
            return null;
        }
        $pasta = defined('RAIZ') ? RAIZ . '/storage/logs' : sys_get_temp_dir();
        $arquivos = glob($pasta . '/erros-*.log') ?: [];
        rsort($arquivos);
        foreach (array_slice($arquivos, 0, 3) as $arquivo) {
            $conteudo = (string) file_get_contents($arquivo);
            $pos = strpos($conteudo, "] erro {$codigo}:");
            if ($pos === false) {
                continue;
            }
            $inicio = strrpos(substr($conteudo, 0, $pos), "\n[") ?: -1;
            $fim = strpos($conteudo, "\n\n[", $pos);
            $registro = substr($conteudo, $inicio + 1, ($fim === false ? strlen($conteudo) : $fim) - $inicio - 1);
            return self::mascarar(mb_substr($registro, 0, 6000));
        }
        return null;
    }

    public static function mascarar(string $texto): string
    {
        return (string) preg_replace_callback('/([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*@([A-Za-z0-9.-]+)/',
            static fn ($m) => str_starts_with($m[2], 'boxtech.com.br') ? $m[0] : $m[1] . '***@' . $m[2], $texto);
    }
}
