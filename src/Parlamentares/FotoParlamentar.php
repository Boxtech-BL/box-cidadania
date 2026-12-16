<?php

declare(strict_types=1);

namespace BoxCidadania\Parlamentares;

use PDO;

/**
 * Serve a foto oficial do parlamentar pelo próprio app (/foto?casa=...&id=...).
 *
 * Antes a página apontava direto para camara.leg.br e senado.leg.br, e as fotos não apareciam em produção
 * (redirecionamento para outro endereço, barrado pela política de segurança, ou bloqueio de link externo).
 * Servindo daqui: a foto passa pela política 'self', o IP do visitante não vai para os sites das casas
 * e cada foto é baixada uma vez por semana. Sem foto (ou se o download falhar), devolve um desenho neutro.
 */
final class FotoParlamentar
{
    public const VALIDADE_SEGUNDOS = 7 * 86400;
    public const FALHA_SEGUNDOS = 6 * 3600;   // depois de uma falha, espera antes de tentar de novo
    public const MAXIMO_BYTES = 1_000_000;
    private const HOSTS = '#^https?://(www\.)?(camara|senado)\.leg\.br/#';

    /** @var callable(string): ?array{tipo: string, corpo: string} */
    private $baixar;

    public function __construct(private PDO $pdo, private string $pasta, ?callable $baixar = null)
    {
        $this->baixar = $baixar ?? [self::class, 'curl'];
    }

    /** @return array{tipo: string, corpo: string, cache: int} */
    public function foto(string $casa, int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT foto_url FROM parlamentares WHERE casa = ? AND id = ?');
        $stmt->execute([$casa, $id]);
        $url = $stmt->fetchColumn();
        if (!is_string($url) || !preg_match(self::HOSTS, $url)) {
            return self::semFoto();
        }
        if (!is_dir($this->pasta)) {
            @mkdir($this->pasta, 0775, true);
        }
        $arquivo = rtrim($this->pasta, '/') . '/' . $casa . '-' . $id . '-' . substr(sha1($url), 0, 10);
        $idade = is_file($arquivo) ? time() - (int) filemtime($arquivo) : null;
        $falhou = is_file($arquivo . '.falha') && time() - (int) filemtime($arquivo . '.falha') < self::FALHA_SEGUNDOS;
        if ($idade === null || $idade > self::VALIDADE_SEGUNDOS) {
            $baixada = $falhou ? null : ($this->baixar)($url);
            if ($baixada !== null) {
                @file_put_contents($arquivo, $baixada['corpo'], LOCK_EX);
                @file_put_contents($arquivo . '.tipo', $baixada['tipo'], LOCK_EX);
                @unlink($arquivo . '.falha');
                return $baixada + ['cache' => 86400];
            }
            if (!$falhou) {
                @touch($arquivo . '.falha');
            }
            if ($idade === null) {
                return self::semFoto();
            }
            // Falhou mas há uma cópia antiga: usa a antiga.
        }
        $tipo = is_file($arquivo . '.tipo') ? trim((string) file_get_contents($arquivo . '.tipo')) : 'image/jpeg';
        return ['tipo' => $tipo, 'corpo' => (string) file_get_contents($arquivo), 'cache' => 86400];
    }

    /** @return array{tipo: string, corpo: string, cache: int} */
    public static function semFoto(): array
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 160"><rect width="120" height="160" fill="#d5dde6"/>'
            . '<circle cx="60" cy="62" r="26" fill="#aab8c6"/><path d="M18 160c4-34 22-50 42-50s38 16 42 50z" fill="#aab8c6"/></svg>';
        return ['tipo' => 'image/svg+xml', 'corpo' => $svg, 'cache' => 3600];
    }

    /** @return array{tipo: string, corpo: string}|null */
    public static function curl(string $url): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => 'BoxCidadania/1.0',
            CURLOPT_MAXFILESIZE => self::MAXIMO_BYTES,
        ]);
        $corpo = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $tipo = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        return self::validar(is_string($corpo) ? $corpo : null, $status, $tipo);
    }

    /** Só aceita imagem JPEG, PNG ou WebP de verdade (pelo conteúdo, não só pelo cabeçalho). */
    public static function validar(?string $corpo, int $status, string $tipo): ?array
    {
        if ($corpo === null || $status !== 200 || $corpo === '' || strlen($corpo) > self::MAXIMO_BYTES) {
            return null;
        }
        $real = match (true) {
            str_starts_with($corpo, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($corpo, "\x89PNG") => 'image/png',
            str_starts_with($corpo, 'RIFF') && substr($corpo, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
        return $real === null ? null : ['tipo' => $real, 'corpo' => $corpo];
    }
}
