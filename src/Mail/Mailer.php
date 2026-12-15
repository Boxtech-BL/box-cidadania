<?php

declare(strict_types=1);

namespace BoxCidadania\Mail;

interface Mailer
{
    /** @param array<string, string> $cabecalhos cabeçalhos extras (ex.: List-Unsubscribe) */
    public function enviar(string $para, string $assunto, string $texto, array $cabecalhos = []): void;
}
