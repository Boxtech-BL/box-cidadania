<?php

declare(strict_types=1);

namespace BoxCidadania\Mail;

use BoxCidadania\Support\Env;

/**
 * Cliente SMTP mínimo (SSL na porta 465 ou STARTTLS na 587) com AUTH LOGIN.
 * Suficiente para o SMTP da Locaweb sem depender de bibliotecas.
 */
final class SmtpMailer implements Mailer
{
    /** @var resource|null */
    private $conexao = null;

    public function __construct(
        private string $host,
        private int $porta,
        private string $criptografia,
        private string $usuario,
        private string $senha,
        private string $remetente,
        private string $nomeRemetente,
    ) {
    }

    /**
     * A porta manda no tipo de criptografia: 465 é SSL direto e 587 é STARTTLS ("tls"). Com a combinação
     * trocada no .env (ex.: 587 com ssl) a conexão falha na hora com "Unknown error", então corrige aqui.
     */
    public static function criptografiaDaPorta(int $porta, string $criptografia): string
    {
        return match ($porta) {
            465 => 'ssl',
            587 => 'tls',
            default => $criptografia,
        };
    }

    public static function doAmbiente(): self
    {
        return new self(
            Env::obrigatorio('MAIL_HOST'),
            Env::int('MAIL_PORT', 465),
            self::criptografiaDaPorta(Env::int('MAIL_PORT', 465), (string) Env::get('MAIL_ENCRYPTION', 'ssl')),
            Env::get('MAIL_USER', ''),
            Env::get('MAIL_PASS', ''),
            Env::obrigatorio('MAIL_FROM'),
            Env::get('MAIL_FROM_NAME', 'Box Cidadania'),
        );
    }

    public function enviar(string $para, string $assunto, string $texto, array $cabecalhos = []): void
    {
        try {
            $resposta = $this->enviarSmtp($para, $assunto, $texto, $cabecalhos);
            self::registrar($para, $assunto, 'ok: ' . $resposta);
        } catch (\Throwable $e) {
            self::registrar($para, $assunto, 'ERRO: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Uma linha por e-mail em storage/logs/email-AAAA-MM.log (destinatário mascarado), com a resposta final
     * do servidor ("queued as ..."), que é o que o suporte da Locaweb pede para rastrear uma mensagem.
     */
    private static function registrar(string $para, string $assunto, string $resultado): void
    {
        if (!defined('RAIZ')) {
            return;
        }
        $linha = sprintf("[%s] para=%s assunto=%s %s\n", date('c'), \BoxCidadania\Support\Log::mascarar($para),
            json_encode($assunto, JSON_UNESCAPED_UNICODE), (string) preg_replace('/\s+/', ' ', $resultado));
        @file_put_contents(RAIZ . '/storage/logs/email-' . date('Y-m') . '.log', $linha, FILE_APPEND | LOCK_EX);
    }

    /** Últimas linhas do registro de envios (para o diagnóstico). @return list<string> */
    public static function ultimosEnvios(int $quantos = 20): array
    {
        $arquivos = glob(RAIZ . '/storage/logs/email-*.log') ?: [];
        rsort($arquivos);
        $linhas = [];
        foreach (array_slice($arquivos, 0, 2) as $arquivo) {
            $linhas = array_merge(file($arquivo, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], $linhas);
        }
        return array_slice($linhas, -$quantos);
    }

    /** @param array<string, string> $cabecalhos @return string resposta do servidor ao fim do DATA */
    private function enviarSmtp(string $para, string $assunto, string $texto, array $cabecalhos): string
    {
        $endereco = ($this->criptografia === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->porta;
        $conexao = @stream_socket_client($endereco, $erroNum, $erroMsg, 20);
        if ($conexao === false) {
            throw new \RuntimeException("SMTP: não conectou em {$this->host}: {$erroMsg}");
        }
        $this->conexao = $conexao;
        stream_set_timeout($conexao, 20);
        try {
            $this->esperar(220);
            $dominio = (string) (parse_url((string) Env::get('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost');
            $this->comando("EHLO {$dominio}", 250);
            if ($this->criptografia === 'tls') {
                $this->comando('STARTTLS', 220);
                if (!stream_socket_enable_crypto($conexao, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('SMTP: falha ao iniciar TLS');
                }
                $this->comando("EHLO {$dominio}", 250);
            }
            if ($this->usuario !== '') {
                $this->comando('AUTH LOGIN', 334);
                $this->comando(base64_encode($this->usuario), 334);
                $this->comando(base64_encode($this->senha), 235);
            }
            $this->comando("MAIL FROM:<{$this->remetente}>", 250);
            $this->comando("RCPT TO:<{$para}>", [250, 251]);
            $this->comando('DATA', 354);

            $linhas = [
                'From: ' . mb_encode_mimeheader($this->nomeRemetente, 'UTF-8') . " <{$this->remetente}>",
                "To: <{$para}>",
                'Subject: ' . mb_encode_mimeheader($assunto, 'UTF-8'),
                'Date: ' . date(DATE_RFC2822),
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $dominio . '>',
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];
            foreach ($cabecalhos as $nome => $valor) {
                // Sem quebras de linha: um valor nunca pode criar outro cabeçalho.
                $linhas[] = (string) preg_replace('/[\r\n]+/', ' ', $nome . ': ' . $valor);
            }
            $corpo = chunk_split(base64_encode($texto));
            fwrite($conexao, implode("\r\n", $linhas) . "\r\n\r\n" . $corpo . "\r\n.\r\n");
            $aceito = $this->esperar(250);
            try {
                $this->comando('QUIT', 221);
            } catch (\RuntimeException) {
                // A mensagem já foi aceita; uma resposta estranha ao QUIT não é falha de envio.
            }
            return $aceito;
        } finally {
            fclose($conexao);
            $this->conexao = null;
        }
    }

    /**
     * Diagnóstico sem enviar nada: conecta, EHLO, (STARTTLS), AUTH e MAIL FROM/RCPT TO com o próprio
     * remetente, depois RSET e QUIT. Devolve cada passo com a resposta do servidor (sem a senha).
     * @return list<string>
     */
    public function diagnosticar(): array
    {
        $passos = [sprintf('config: host=%s porta=%d criptografia=%s usuario=%s senha=%s remetente=%s',
            $this->host, $this->porta, $this->criptografia, $this->usuario === '' ? '(vazio)' : $this->usuario,
            $this->senha === '' ? '(vazia)' : '(definida, ' . strlen($this->senha) . ' caracteres)', $this->remetente)];
        $ip = gethostbyname($this->host);
        $passos[] = 'dns: ' . $this->host . ' -> ' . $ip;
        $endereco = ($this->criptografia === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->porta;
        $inicio = microtime(true);
        $conexao = @stream_socket_client($endereco, $erroNum, $erroMsg, 20);
        if ($conexao === false) {
            $passos[] = sprintf('conexão: FALHOU em %.1fs (%d) %s', microtime(true) - $inicio, $erroNum, $erroMsg ?: (error_get_last()['message'] ?? ''));
            return $passos;
        }
        $passos[] = sprintf('conexão: ok em %.1fs', microtime(true) - $inicio);
        $this->conexao = $conexao;
        stream_set_timeout($conexao, 20);
        $dominio = (string) (parse_url((string) Env::get('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost');
        $etapas = [[null, 220, 'saudação']];
        $etapas[] = ["EHLO {$dominio}", 250, 'EHLO'];
        if ($this->criptografia === 'tls') {
            $etapas[] = ['STARTTLS', 220, 'STARTTLS'];
        }
        try {
            foreach ($etapas as [$linha, $esperado, $nome]) {
                if ($linha !== null) {
                    fwrite($conexao, $linha . "\r\n");
                }
                $passos[] = $nome . ': ' . $this->resposta($esperado);
            }
            if ($this->criptografia === 'tls') {
                if (!stream_socket_enable_crypto($conexao, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    $passos[] = 'TLS: FALHOU';
                    return $passos;
                }
                fwrite($conexao, "EHLO {$dominio}\r\n");
                $passos[] = 'EHLO após TLS: ' . $this->resposta(250);
            }
            if ($this->usuario !== '') {
                foreach ([['AUTH LOGIN', 334, 'AUTH LOGIN'], [base64_encode($this->usuario), 334, 'usuário'],
                          [base64_encode($this->senha), 235, 'senha']] as [$linha, $esperado, $nome]) {
                    fwrite($conexao, $linha . "\r\n");
                    $passos[] = $nome . ': ' . $this->resposta($esperado);
                }
            }
            foreach ([["MAIL FROM:<{$this->remetente}>", 250, 'MAIL FROM'], ["RCPT TO:<{$this->remetente}>", 250, 'RCPT TO (o próprio remetente)'],
                      ['RSET', 250, 'RSET'], ['QUIT', 221, 'QUIT']] as [$linha, $esperado, $nome]) {
                fwrite($conexao, $linha . "\r\n");
                $passos[] = $nome . ': ' . $this->resposta($esperado);
            }
        } catch (\RuntimeException $e) {
            $passos[] = 'PAROU: ' . $e->getMessage();
        } finally {
            fclose($conexao);
            $this->conexao = null;
        }
        return $passos;
    }

    /** Lê a resposta e devolve "ok (código texto)"; lança se o código não for o esperado. */
    private function resposta(int $esperado): string
    {
        $texto = '';
        while (($linha = fgets($this->conexao, 515)) !== false) {
            $texto .= $linha;
            if (strlen($linha) < 4 || $linha[3] === ' ') {
                break;
            }
        }
        $texto = trim((string) preg_replace('/\s+/', ' ', $texto));
        if ((int) substr($texto, 0, 3) !== $esperado) {
            throw new \RuntimeException("esperava {$esperado}, veio: " . ($texto === '' ? '(nada, conexão encerrada ou tempo esgotado)' : $texto));
        }
        return 'ok (' . mb_substr($texto, 0, 160) . ')';
    }

    /** @param int|list<int> $esperado */
    private function comando(string $linha, int|array $esperado): void
    {
        fwrite($this->conexao, $linha . "\r\n");
        $this->esperar($esperado);
    }

    /** @param int|list<int> $esperado */
    private function esperar(int|array $esperado): string
    {
        $resposta = '';
        while (($linha = fgets($this->conexao, 515)) !== false) {
            $resposta .= $linha;
            if (strlen($linha) < 4 || $linha[3] === ' ') {
                break;
            }
        }
        $codigo = (int) substr($resposta, 0, 3);
        if (!in_array($codigo, (array) $esperado, true)) {
            throw new \RuntimeException('SMTP: resposta inesperada: ' . trim($resposta));
        }
        return trim($resposta);
    }
}
