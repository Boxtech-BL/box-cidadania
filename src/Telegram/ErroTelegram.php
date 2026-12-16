<?php

declare(strict_types=1);

namespace BoxCidadania\Telegram;

/** Erro da API do Telegram. $codigo é o error_code dela (401 token inválido, 403 bloqueado, 400 chat errado) ou 0 sem conexão. */
final class ErroTelegram extends \RuntimeException
{
    public function __construct(public readonly int $codigo, string $descricao)
    {
        parent::__construct($descricao);
    }

    /** Mensagem em português para o cidadão, sem detalhes técnicos. */
    public function paraUsuario(): string
    {
        $d = strtolower($this->getMessage());
        return match (true) {
            $this->codigo === 401, $this->codigo === 404 => 'O Telegram recusou o token: confira se copiou o token inteiro do @BotFather (ou gere outro com /token).',
            $this->codigo === 403 && str_contains($d, 'blocked') => 'Você bloqueou o seu bot no Telegram. Desbloqueie a conversa com ele e tente de novo.',
            $this->codigo === 403 => 'O bot não pode escrever nesse chat. Abra a conversa com o seu bot e toque em Iniciar (/start).',
            $this->codigo === 400 && str_contains($d, 'chat not found') => 'O Telegram não encontrou esse chat. Mande /start ao seu bot e use "Descobrir meu chat".',
            $this->codigo === 409 => 'O seu bot está ligado a outro serviço (webhook). Use um bot só para o Box Cidadania.',
            $this->codigo === 429 => 'O Telegram pediu para esperar um pouco. Tente de novo em alguns minutos.',
            $this->codigo === 0 => 'Não conseguimos falar com o Telegram agora. Tente de novo mais tarde.',
            default => 'O Telegram recusou o pedido (' . $this->codigo . '). Tente de novo mais tarde.',
        };
    }
}
