<?php

declare(strict_types=1);

namespace BoxCidadania\Http;

use BoxCidadania\Acompanhamento\Acompanhamento;
use BoxCidadania\Acompanhamento\EnvioRelatorios;
use BoxCidadania\Auth\LimiteTaxa;
use BoxCidadania\Support\Log;
use BoxCidadania\Support\Pseudonimo;
use BoxCidadania\Telegram\CanalTelegram;
use BoxCidadania\Telegram\ErroTelegram;

/**
 * Relatórios pelo Telegram: roteiro público para criar o bot (/telegram) e, na área logada,
 * cadastro do token e do chat, envio de teste, pausa e remoção (/acompanhar/telegram).
 */
final class TelegramController
{
    /** Envios de teste por usuário a cada 24 h. */
    public const MAX_TESTES_DIA = 5;
    /** Tentativas de salvar ou descobrir o chat por hora (cada uma chama o Telegram). */
    public const MAX_TENTATIVAS_HORA = 20;

    public function __construct(
        private CanalTelegram $canal,
        private Acompanhamento $acompanhamento,
        private EnvioRelatorios $envio,
        private AuthController $paginas,
        private Sessao $sessao,
        private LimiteTaxa $limite,
        private Pseudonimo $pseudonimo,
        private string $prefixo,
    ) {
    }

    public function registrar(Router $r): void
    {
        $r->get('/telegram', fn (Request $q) => $this->paginas->pagina('telegram/roteiro'));
        $r->get('/acompanhar/telegram', fn (Request $q) => $this->logado(fn (array $u) => $this->pagina($u)));
        foreach (['salvar', 'descobrir', 'testar', 'email', 'pausar', 'retomar', 'remover'] as $acao) {
            $r->post('/acompanhar/telegram/' . $acao, fn (Request $q) => $this->protegido($q, fn (array $u) => $this->acao($acao, $q, $u)));
        }
    }

    /** @param array<string, mixed> $u */
    private function pagina(array $u): Response
    {
        $uid = (int) $u['id'];
        return $this->paginas->pagina('telegram/configurar', [
            'telegram' => $this->canal->configuracao($uid),
            'assinatura' => $this->acompanhamento->assinatura($uid),
            'temLista' => $this->temLista($uid),
        ]);
    }

    /** @param array<string, mixed> $u */
    private function acao(string $acao, Request $q, array $u): Response
    {
        $uid = (int) $u['id'];
        $chave = $this->pseudonimo->usuario($uid);
        try {
            if (in_array($acao, ['salvar', 'descobrir'], true)) {
                if ($this->limite->excedeu('telegram_config', $chave, self::MAX_TENTATIVAS_HORA, 3600)) {
                    throw new \DomainException('Muitas tentativas seguidas. Espere uma hora e tente de novo.');
                }
                $this->limite->registrar('telegram_config', $chave);
            }
            switch ($acao) {
                case 'salvar':
                    $config = $this->canal->salvar($uid, $q->input('token'), $q->input('chat_id'));
                    $this->sessao->aviso($config['chat_id'] === null
                        ? 'Bot @' . $config['bot_usuario'] . ' cadastrado. Agora abra a conversa com ele no Telegram, toque em Iniciar e clique em "Descobrir meu chat".'
                        : 'Bot @' . $config['bot_usuario'] . ' cadastrado e chat encontrado. Mande uma mensagem de teste para conferir.');
                    break;
                case 'descobrir':
                    $chat = $this->canal->descobrirChat($uid);
                    $this->sessao->aviso('Chat encontrado' . ($chat['nome'] !== '' ? ' (' . $chat['nome'] . ')' : '') . '. Mande uma mensagem de teste para conferir.');
                    break;
                case 'testar':
                    $this->testar($u);
                    break;
                case 'email':
                    $this->canal->definirEmail($uid, $q->input('receber_email') === '1');
                    $this->sessao->aviso($q->input('receber_email') === '1'
                        ? 'Você vai receber os relatórios pelo Telegram e por e-mail.'
                        : 'Você vai receber os relatórios só pelo Telegram. Se o Telegram falhar, o relatório vai por e-mail.');
                    break;
                case 'pausar':
                    $this->canal->pausar($uid);
                    $this->sessao->aviso('Telegram pausado: os relatórios vão só por e-mail até você retomar.');
                    break;
                case 'retomar':
                    $this->canal->retomar($uid);
                    $this->sessao->aviso('Telegram retomado.');
                    break;
                case 'remover':
                    $this->canal->remover($uid);
                    $this->sessao->aviso('Bot removido: apagamos o token e o chat. Os relatórios continuam por e-mail. Se quiser, apague o bot no @BotFather com /deletebot.');
                    break;
            }
        } catch (\DomainException $e) {
            $this->sessao->aviso($e->getMessage());
        }
        return $this->ir('/acompanhar/telegram');
    }

    /** Manda a prévia do relatório (ou um recado curto, se ainda não há parlamentares) para o chat cadastrado. */
    private function testar(array $u): void
    {
        $uid = (int) $u['id'];
        $chave = $this->pseudonimo->usuario($uid);
        if ($this->limite->excedeu('telegram_teste', $chave, self::MAX_TESTES_DIA, 86400)) {
            throw new \DomainException('Você já pediu ' . self::MAX_TESTES_DIA . ' mensagens de teste hoje. Tente amanhã.');
        }
        $this->limite->registrar('telegram_teste', $chave);
        if (!$this->temLista($uid)) {
            $texto = "Box Cidadania: tudo certo! Este bot vai mandar os relatórios do que você acompanha no Box Cidadania.\n\n"
                . 'Escolha parlamentares ou proposições em ' . $this->urlAbsoluta('/acompanhar');
        } else {
            $assinatura = $this->acompanhamento->assinatura($uid);
            $previa = $this->envio->previa($uid, (string) ($assinatura['frequencia'] ?? 'semanal'));
            $texto = EnvioRelatorios::textoTelegram($previa['texto'], '[TESTE] Prévia do seu relatório');
        }
        try {
            $this->canal->enviar($uid, $texto);
            $this->sessao->aviso('Mensagem de teste enviada. Confira no Telegram.');
        } catch (ErroTelegram $e) {
            throw new \DomainException($e->paraUsuario());
        } catch (\RuntimeException $e) {
            $codigo = Log::erro('teste do Telegram', $e);
            throw new \DomainException("Não conseguimos enviar agora (código {$codigo}).");
        }
    }

    private function temLista(int $uid): bool
    {
        return $this->acompanhamento->lista($uid) !== [] || $this->acompanhamento->listaProposicoes($uid) !== [];
    }

    private function urlAbsoluta(string $caminho): string
    {
        return rtrim(\BoxCidadania\Support\Env::get('APP_URL', ''), '/') . $caminho;
    }

    /** @param callable(array<string, mixed>): Response $acao */
    private function logado(callable $acao): Response
    {
        $usuario = $this->paginas->usuarioAtual();
        return $usuario === null ? $this->ir('/entrar') : $acao($usuario);
    }

    /** @param callable(array<string, mixed>): Response $acao */
    private function protegido(Request $q, callable $acao): Response
    {
        if (!$this->sessao->csrfValido($q->input('_csrf'))) {
            return new Response('Sessão expirada. Volte, recarregue a página e tente de novo.', 419, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        return $this->logado($acao);
    }

    private function ir(string $caminho): Response
    {
        return Response::redirecionar(rtrim($this->prefixo, '/') . $caminho);
    }
}
