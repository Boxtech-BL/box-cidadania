<?php

declare(strict_types=1);

namespace BoxCidadania\Telegram;

use BoxCidadania\Support\Clock;
use BoxCidadania\Support\Cifra;
use PDO;

/**
 * Configuração do bot do Telegram de cada cidadão e entrega das mensagens.
 * O token fica cifrado no banco e só é decifrado aqui, na hora de chamar o Telegram; nunca vai para a tela.
 */
final class CanalTelegram
{
    /** Depois de tantas falhas seguidas nos relatórios, o Telegram é pausado (e o relatório volta ao e-mail). */
    public const MAX_FALHAS = 5;

    /** @var \Closure(string): TelegramApi */
    private \Closure $fabricaApi;

    /** @param null|\Closure(string): TelegramApi $fabricaApi */
    public function __construct(private PDO $pdo, private Cifra $cifra, private Clock $relogio = new Clock(), ?\Closure $fabricaApi = null)
    {
        $this->fabricaApi = $fabricaApi ?? static fn (#[\SensitiveParameter] string $token): TelegramApi => new TelegramApi($token);
    }

    /** @return array<string, mixed>|null configuração sem o token */
    public function configuracao(int $usuarioId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT usuario_id, bot_usuario, chat_id, chat_nome, pausado_em, receber_email, falhas_seguidas,
            ultimo_erro, ultimo_envio_em, criado_em FROM acompanhamento_telegram WHERE usuario_id = ?');
        $stmt->execute([$usuarioId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Pronto para receber: tem chat e não está pausado. */
    public static function ativo(?array $config): bool
    {
        return $config !== null && $config['chat_id'] !== null && $config['pausado_em'] === null;
    }

    /**
     * Confere o token no Telegram (getMe), guarda cifrado e tenta descobrir o chat pelo /start já enviado.
     * Um chat informado à mão tem preferência.
     * @return array<string, mixed> configuração salva
     * @throws \DomainException mensagem para o usuário
     */
    public function salvar(int $usuarioId, #[\SensitiveParameter] string $token, string $chatInformado = ''): array
    {
        $token = trim($token);
        if (str_starts_with(strtolower($token), 'bot')) {
            $token = substr($token, 3); // quem copia da URL da API
        }
        if (!TelegramApi::tokenValido($token)) {
            throw new \DomainException('Esse não parece um token do @BotFather. Ele tem o formato 123456789:AAH... (números, dois-pontos e cerca de 35 letras).');
        }
        $chatInformado = trim($chatInformado);
        if ($chatInformado !== '' && !preg_match('/^-?\d{1,20}$/', $chatInformado)) {
            throw new \DomainException('O chat_id é só um número (pode começar com "-" em grupos).');
        }
        $api = ($this->fabricaApi)($token);
        try {
            $bot = $api->getMe();
            $chat = $chatInformado !== '' ? ['id' => (int) $chatInformado, 'nome' => null] : $api->ultimoChat();
        } catch (ErroTelegram $e) {
            throw new \DomainException($e->paraUsuario());
        }
        $agora = $this->relogio->agora()->format(DATE_ATOM);
        $this->pdo->prepare('INSERT INTO acompanhamento_telegram (usuario_id, token_cifrado, bot_usuario, chat_id, chat_nome, criado_em, atualizado_em)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (usuario_id) DO UPDATE SET token_cifrado = EXCLUDED.token_cifrado, bot_usuario = EXCLUDED.bot_usuario,
                chat_id = EXCLUDED.chat_id, chat_nome = EXCLUDED.chat_nome, pausado_em = NULL, falhas_seguidas = 0,
                ultimo_erro = NULL, atualizado_em = EXCLUDED.atualizado_em')
            ->execute([$usuarioId, $this->cifra->cifrar($token), (string) ($bot['username'] ?? ''), $chat['id'] ?? null,
                $chat['nome'] ?? null, $agora, $agora]);
        return (array) $this->configuracao($usuarioId);
    }

    /**
     * Procura o chat de quem mandou /start ao bot.
     * @throws \DomainException mensagem para o usuário
     */
    public function descobrirChat(int $usuarioId): array
    {
        try {
            $chat = $this->api($usuarioId)->ultimoChat();
        } catch (ErroTelegram $e) {
            throw new \DomainException($e->paraUsuario());
        }
        if ($chat === null) {
            throw new \DomainException('O seu bot ainda não recebeu mensagem. No Telegram, abra a conversa com ele, toque em Iniciar (ou mande /start) e tente de novo.');
        }
        $this->pdo->prepare('UPDATE acompanhamento_telegram SET chat_id = ?, chat_nome = ?, falhas_seguidas = 0, ultimo_erro = NULL, atualizado_em = ? WHERE usuario_id = ?')
            ->execute([$chat['id'], $chat['nome'], $this->relogio->agora()->format(DATE_ATOM), $usuarioId]);
        return $chat;
    }

    /**
     * Envia ao chat cadastrado. Usado no envio de teste (erros viram mensagem para o usuário) e nos relatórios.
     * @throws ErroTelegram
     */
    public function enviar(int $usuarioId, string $texto): void
    {
        $config = $this->configuracao($usuarioId);
        if ($config === null || $config['chat_id'] === null) {
            throw new ErroTelegram(400, 'chat not found');
        }
        $this->api($usuarioId)->enviarTexto((int) $config['chat_id'], $texto);
        $this->pdo->prepare('UPDATE acompanhamento_telegram SET falhas_seguidas = 0, ultimo_erro = NULL, ultimo_envio_em = ? WHERE usuario_id = ?')
            ->execute([$this->relogio->agora()->format(DATE_ATOM), $usuarioId]);
    }

    /** Anota a falha de um relatório; depois de MAX_FALHAS seguidas, pausa e volta a mandar por e-mail. */
    public function registrarFalha(int $usuarioId, \Throwable $e): void
    {
        $erro = $e instanceof ErroTelegram ? $e->paraUsuario() : 'Falha ao enviar pelo Telegram.';
        $agora = $this->relogio->agora()->format(DATE_ATOM);
        $this->pdo->prepare('UPDATE acompanhamento_telegram SET falhas_seguidas = falhas_seguidas + 1, ultimo_erro = ?, atualizado_em = ? WHERE usuario_id = ?')
            ->execute([$erro, $agora, $usuarioId]);
        $this->pdo->prepare('UPDATE acompanhamento_telegram SET pausado_em = ?, receber_email = true WHERE usuario_id = ? AND falhas_seguidas >= ?')
            ->execute([$agora, $usuarioId, self::MAX_FALHAS]);
    }

    public function definirEmail(int $usuarioId, bool $receber): void
    {
        $this->pdo->prepare('UPDATE acompanhamento_telegram SET receber_email = ?, atualizado_em = ? WHERE usuario_id = ?')
            ->execute([$receber ? 'true' : 'false', $this->relogio->agora()->format(DATE_ATOM), $usuarioId]);
    }

    public function pausar(int $usuarioId): void
    {
        $agora = $this->relogio->agora()->format(DATE_ATOM);
        $this->pdo->prepare('UPDATE acompanhamento_telegram SET pausado_em = COALESCE(pausado_em, ?), atualizado_em = ? WHERE usuario_id = ?')
            ->execute([$agora, $agora, $usuarioId]);
    }

    public function retomar(int $usuarioId): void
    {
        $this->pdo->prepare('UPDATE acompanhamento_telegram SET pausado_em = NULL, falhas_seguidas = 0, ultimo_erro = NULL, atualizado_em = ? WHERE usuario_id = ?')
            ->execute([$this->relogio->agora()->format(DATE_ATOM), $usuarioId]);
    }

    /** Apaga o token e o chat. */
    public function remover(int $usuarioId): void
    {
        $this->pdo->prepare('DELETE FROM acompanhamento_telegram WHERE usuario_id = ?')->execute([$usuarioId]);
    }

    private function api(int $usuarioId): TelegramApi
    {
        $stmt = $this->pdo->prepare('SELECT token_cifrado FROM acompanhamento_telegram WHERE usuario_id = ?');
        $stmt->execute([$usuarioId]);
        $guardado = $stmt->fetchColumn();
        if ($guardado === false) {
            throw new \DomainException('Cadastre o seu bot primeiro.');
        }
        return ($this->fabricaApi)($this->cifra->decifrar((string) $guardado));
    }
}
