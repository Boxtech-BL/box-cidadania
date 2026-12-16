<?php

declare(strict_types=1);

namespace BoxCidadania\Telegram;

/**
 * Chamadas à Bot API do Telegram (https://core.telegram.org/bots/api) com o token do bot do próprio cidadão.
 * O transporte é injetável para os testes não usarem a rede.
 */
final class TelegramApi
{
    /** Limite do Telegram por mensagem é 4096 caracteres; sobra folga para o cabeçalho "(1/3)". */
    public const MAX_MENSAGEM = 4000;

    /** @var callable(string, array<string, mixed>): array{status: int, corpo: string} */
    private $transporte;

    /** @param null|callable(string, array<string, mixed>): array{status: int, corpo: string} $transporte */
    public function __construct(#[\SensitiveParameter] private string $token, ?callable $transporte = null)
    {
        if (!self::tokenValido($token)) {
            throw new \InvalidArgumentException('Token de bot em formato inválido.');
        }
        $this->transporte = $transporte ?? [self::class, 'curl'];
    }

    /** Formato do @BotFather: número do bot, dois-pontos e 35 caracteres (aceita variações de tamanho). */
    public static function tokenValido(#[\SensitiveParameter] string $token): bool
    {
        return (bool) preg_match('/^\d{5,15}:[A-Za-z0-9_-]{30,60}$/', $token);
    }

    /** @return array<string, mixed> dados do bot (id, username, first_name) */
    public function getMe(): array
    {
        return $this->chamar('getMe', []);
    }

    /**
     * Último chat que escreveu ao bot (mensagem privada ou grupo), lido das atualizações pendentes.
     * @return array{id: int, nome: string}|null
     */
    public function ultimoChat(): ?array
    {
        $atualizacoes = $this->chamar('getUpdates', ['limit' => 100, 'timeout' => 0, 'allowed_updates' => ['message', 'my_chat_member']]);
        $achado = null;
        foreach ($atualizacoes as $u) {
            $chat = $u['message']['chat'] ?? $u['my_chat_member']['chat'] ?? null;
            if (is_array($chat) && isset($chat['id'])) {
                $nome = $chat['title'] ?? trim(($chat['first_name'] ?? '') . ' ' . ($chat['last_name'] ?? ''));
                $achado = ['id' => (int) $chat['id'], 'nome' => (string) ($nome ?: ($chat['username'] ?? ''))];
            }
        }
        return $achado;
    }

    /** Envia texto simples (sem formatação), dividido em partes quando passa do limite do Telegram. */
    public function enviarTexto(int $chatId, string $texto): void
    {
        $partes = self::dividir($texto);
        foreach ($partes as $i => $parte) {
            if (count($partes) > 1) {
                $parte = '(' . ($i + 1) . '/' . count($partes) . ")\n" . $parte;
                if ($i > 0) {
                    usleep(400_000); // o Telegram aceita cerca de 1 mensagem por segundo no mesmo chat
                }
            }
            $this->chamar('sendMessage', [
                'chat_id' => $chatId,
                'text' => $parte,
                'link_preview_options' => ['is_disabled' => true],
            ]);
        }
    }

    /** @return list<string> partes de até MAX_MENSAGEM caracteres, quebrando entre linhas */
    public static function dividir(string $texto): array
    {
        $partes = [];
        $atual = '';
        foreach (explode("\n", rtrim($texto)) as $linha) {
            while (mb_strlen($linha) > self::MAX_MENSAGEM) { // linha sozinha grande demais
                if ($atual !== '') {
                    $partes[] = $atual;
                    $atual = '';
                }
                $partes[] = mb_substr($linha, 0, self::MAX_MENSAGEM);
                $linha = mb_substr($linha, self::MAX_MENSAGEM);
            }
            $candidato = $atual === '' ? $linha : $atual . "\n" . $linha;
            if (mb_strlen($candidato) > self::MAX_MENSAGEM) {
                $partes[] = $atual;
                $atual = $linha;
            } else {
                $atual = $candidato;
            }
        }
        if (trim($atual) !== '') {
            $partes[] = $atual;
        }
        return $partes;
    }

    /**
     * @param array<string, mixed> $dados
     * @return mixed o campo "result"
     */
    private function chamar(string $metodo, array $dados): mixed
    {
        $resposta = ($this->transporte)('https://api.telegram.org/bot' . $this->token . '/' . $metodo, $dados);
        $json = json_decode($resposta['corpo'], true);
        if (!is_array($json)) {
            throw new ErroTelegram($resposta['status'] === 0 ? 0 : $resposta['status'], $resposta['status'] === 0 ? 'sem conexão' : 'resposta inválida');
        }
        if (($json['ok'] ?? false) !== true) {
            throw new ErroTelegram((int) ($json['error_code'] ?? $resposta['status']), (string) ($json['description'] ?? 'erro'));
        }
        return $json['result'] ?? null;
    }

    /**
     * @param array<string, mixed> $dados
     * @return array{status: int, corpo: string}
     */
    public static function curl(#[\SensitiveParameter] string $url, array $dados): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($dados, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: BoxCidadania/1.0'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
        ]);
        $corpo = curl_exec($ch);
        $status = $corpo === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ['status' => $status, 'corpo' => (string) $corpo];
    }
}
