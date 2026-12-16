<?php

declare(strict_types=1);

namespace BoxCidadania\Support;

/**
 * Cifra segredos de usuários guardados no banco (hoje, o token do bot do Telegram) com AES-256-GCM.
 * A chave é derivada da PSEUDONYM_KEY (que já não pode mudar), então não há outra variável para configurar.
 * Formato: "v1:" + base64(nonce de 12 bytes + tag de 16 bytes + texto cifrado).
 */
final class Cifra
{
    private string $chave;

    public function __construct(string $segredo, string $finalidade)
    {
        if (strlen($segredo) < 32) {
            throw new \InvalidArgumentException('A chave de cifra precisa ter ao menos 32 caracteres.');
        }
        $this->chave = hash_hmac('sha256', 'cifra:' . $finalidade, $segredo, true);
    }

    public static function doAmbiente(string $finalidade): self
    {
        return new self(Env::obrigatorio('PSEUDONYM_KEY'), $finalidade);
    }

    public function cifrar(string $texto): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cifrado = openssl_encrypt($texto, 'aes-256-gcm', $this->chave, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cifrado === false) {
            throw new \RuntimeException('Falha ao cifrar.');
        }
        return 'v1:' . base64_encode($nonce . $tag . $cifrado);
    }

    public function decifrar(string $guardado): string
    {
        $bruto = str_starts_with($guardado, 'v1:') ? base64_decode(substr($guardado, 3), true) : false;
        if ($bruto === false || strlen($bruto) < 29) {
            throw new \RuntimeException('Segredo guardado em formato inválido.');
        }
        $texto = openssl_decrypt(substr($bruto, 28), 'aes-256-gcm', $this->chave, OPENSSL_RAW_DATA, substr($bruto, 0, 12), substr($bruto, 12, 16));
        if ($texto === false) {
            throw new \RuntimeException('Não foi possível decifrar o segredo (chave trocada?).');
        }
        return $texto;
    }
}
