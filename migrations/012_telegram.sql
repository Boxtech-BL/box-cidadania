-- Relatórios do "Acompanhar" pelo Telegram: o próprio cidadão cria um bot no @BotFather e cadastra o token
-- e o chat em /acompanhar/telegram. O token é guardado cifrado (AES-256-GCM, ver src/Support/Cifra.php) e
-- nunca volta para a tela. Apagado junto com a conta (ON DELETE CASCADE). Ver src/Telegram/.

CREATE TABLE acompanhamento_telegram (
    usuario_id       BIGINT PRIMARY KEY REFERENCES usuarios(id) ON DELETE CASCADE,
    token_cifrado    TEXT NOT NULL,
    bot_usuario      TEXT,                          -- @usuario do bot (do getMe), para mostrar sem mostrar o token
    chat_id          BIGINT,                        -- nulo até o cidadão mandar /start e o app descobrir
    chat_nome        TEXT,
    pausado_em       TIMESTAMPTZ,                   -- nulo = ativo
    receber_email    BOOLEAN NOT NULL DEFAULT true, -- false = só pelo Telegram (volta ao e-mail se o Telegram falhar)
    falhas_seguidas  SMALLINT NOT NULL DEFAULT 0,
    ultimo_erro      TEXT,
    ultimo_envio_em  TIMESTAMPTZ,
    criado_em        TIMESTAMPTZ NOT NULL DEFAULT now(),
    atualizado_em    TIMESTAMPTZ NOT NULL DEFAULT now()
);
