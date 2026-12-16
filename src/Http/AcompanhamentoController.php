<?php

declare(strict_types=1);

namespace BoxCidadania\Http;

use BoxCidadania\Acompanhamento\Acompanhamento;
use BoxCidadania\Acompanhamento\EnvioRelatorios;
use BoxCidadania\Auth\LimiteTaxa;
use BoxCidadania\Support\Pseudonimo;

/**
 * "Acompanhar meu Deputado ou Senador" e as proposições acompanhadas (área logada) e o descadastro pelo
 * link do e-mail (sem login).
 */
final class AcompanhamentoController
{
    /** Envios de teste por usuário a cada 24 h. */
    public const MAX_TESTES_DIA = 3;

    public function __construct(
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
        $r->get('/acompanhar', fn (Request $q) => $this->logado(fn (array $u) => $this->pagina($q, $u)));
        $r->get('/acompanhar/previa', fn (Request $q) => $this->logado(fn (array $u) => $this->previa($q, $u)));
        foreach (['adicionar', 'remover', 'adicionar-proposicao', 'remover-proposicao', 'frequencia', 'pausar', 'retomar', 'enviar-teste'] as $acao) {
            $r->post('/acompanhar/' . $acao, fn (Request $q) => $this->protegido($q, fn (array $u) => $this->acao($acao, $q, $u)));
        }
        // Sem login e sem CSRF: vale o código do link. O POST também atende o botão "cancelar inscrição"
        // do Gmail e do Outlook (List-Unsubscribe-Post). O GET só mostra a página, porque antivírus de
        // e-mail abrem os links sozinhos.
        $r->get('/acompanhar/descadastrar', fn (Request $q) => $this->paginaDescadastro($q));
        $r->post('/acompanhar/descadastrar', fn (Request $q) => $this->descadastrar($q));
    }

    /** @param array<string, mixed> $u */
    private function pagina(Request $q, array $u): Response
    {
        $uid = (int) $u['id'];
        $nome = trim($q->input('nome'));
        $uf = strtoupper(trim($q->input('uf'))) ?: (string) $u['uf'];
        $acompanhados = $this->acompanhamento->lista($uid);
        $chaves = array_map(static fn ($p) => $p['casa'] . ':' . $p['id'], $acompanhados);
        return $this->paginas->pagina('acompanhamento/pagina', [
            'assinatura' => $this->acompanhamento->assinatura($uid),
            'acompanhados' => $acompanhados,
            'chavesAcompanhados' => $chaves,
            'proposicoes' => $this->acompanhamento->listaProposicoes($uid),
            'busca' => ['nome' => $nome, 'uf' => $uf],
            'opcoes' => $this->acompanhamento->buscarParlamentares($uf, $nome),
        ]);
    }

    /** @param array<string, mixed> $u */
    private function previa(Request $q, array $u): Response
    {
        $assinatura = $this->acompanhamento->assinatura((int) $u['id']);
        $frequencia = (string) ($assinatura['frequencia'] ?? 'semanal');
        if (in_array($q->input('frequencia'), ['diaria', 'semanal', 'mensal'], true)) {
            $frequencia = $q->input('frequencia');
        }
        return $this->paginas->pagina('acompanhamento/previa', [
            'previa' => $this->envio->previa((int) $u['id'], $frequencia),
            'frequencia' => $frequencia,
            'temLista' => $this->temLista((int) $u['id']),
        ]);
    }

    /** @param array<string, mixed> $u */
    private function acao(string $acao, Request $q, array $u): Response
    {
        $uid = (int) $u['id'];
        $casa = $q->input('casa');
        $id = (int) $q->input('id');
        $voltar = match (true) {
            $q->input('voltar') === 'parlamentar' && in_array($casa, ['camara', 'senado'], true) => '/parlamentar?casa=' . $casa . '&id=' . $id,
            $q->input('voltar') === 'proposicao' && $id > 0 => '/proposicao?id=' . $id,
            default => '/acompanhar',
        };
        try {
            switch ($acao) {
                case 'adicionar':
                    $this->acompanhamento->adicionar($uid, $casa, $id);
                    $this->sessao->aviso($u['email_verificado_em'] === null
                        ? 'Parlamentar incluído. Confirme o seu e-mail para começar a receber os relatórios.'
                        : 'Parlamentar incluído no seu relatório por e-mail.');
                    break;
                case 'remover':
                    $this->acompanhamento->remover($uid, $casa, $id);
                    $this->sessao->aviso('Parlamentar removido do seu relatório.');
                    break;
                case 'adicionar-proposicao':
                    $this->acompanhamento->adicionarProposicao($uid, $id);
                    $this->sessao->aviso($u['email_verificado_em'] === null
                        ? 'Proposição incluída. Confirme o seu e-mail para começar a receber os relatórios.'
                        : 'Proposição incluída no seu relatório por e-mail.');
                    break;
                case 'remover-proposicao':
                    $this->acompanhamento->removerProposicao($uid, $id);
                    $this->sessao->aviso('Proposição removida do seu relatório.');
                    break;
                case 'frequencia':
                    $this->acompanhamento->definirFrequencia($uid, $q->input('frequencia'));
                    $this->sessao->aviso('Frequência atualizada.');
                    break;
                case 'pausar':
                    $this->acompanhamento->pausar($uid);
                    $this->sessao->aviso('Relatórios pausados. Retome quando quiser.');
                    break;
                case 'retomar':
                    $this->acompanhamento->retomar($uid);
                    $this->sessao->aviso('Relatórios retomados: o próximo chega ao fim do próximo período.');
                    break;
                case 'enviar-teste':
                    return $this->enviarTeste($u);
            }
        } catch (\DomainException $e) {
            $this->sessao->aviso($e->getMessage());
        }
        return $this->ir($voltar);
    }

    /** @param array<string, mixed> $u */
    private function enviarTeste(array $u): Response
    {
        $uid = (int) $u['id'];
        $chave = $this->pseudonimo->usuario($uid);
        $assinatura = $this->acompanhamento->assinatura($uid);
        if ($u['email_verificado_em'] === null) {
            $this->sessao->aviso('Confirme o seu e-mail antes de receber relatórios.');
        } elseif (!$this->temLista($uid)) {
            $this->sessao->aviso('Escolha ao menos um parlamentar ou uma proposição antes.');
        } elseif ($this->limite->excedeu('relatorio_teste', $chave, self::MAX_TESTES_DIA, 86400)) {
            $this->sessao->aviso('Você já pediu ' . self::MAX_TESTES_DIA . ' envios de teste hoje. Tente amanhã.');
        } else {
            $this->limite->registrar('relatorio_teste', $chave);
            try {
                $this->envio->enviarTeste($uid, (string) $u['email'], (string) ($assinatura['frequencia'] ?? 'semanal'));
                $this->sessao->aviso('Enviamos o relatório para ' . $u['email'] . '. Se não chegar em alguns minutos, olhe a caixa de spam.');
            } catch (\Throwable $e) {
                $codigo = \BoxCidadania\Support\Log::erro('envio de teste do relatório', $e);
                $this->sessao->aviso("Não conseguimos enviar o e-mail agora (código {$codigo}). Tente de novo mais tarde.");
            }
        }
        return $this->ir('/acompanhar/previa');
    }

    private function temLista(int $uid): bool
    {
        return $this->acompanhamento->lista($uid) !== [] || $this->acompanhamento->listaProposicoes($uid) !== [];
    }

    private function paginaDescadastro(Request $q): Response
    {
        $uid = (int) $q->input('u');
        $token = $q->input('t');
        if (!$this->acompanhamento->tokenValido($uid, $token)) {
            return $this->paginas->pagina('acompanhamento/descadastrar', ['valido' => false, 'feito' => null], 404);
        }
        return $this->paginas->pagina('acompanhamento/descadastrar', [
            'valido' => true,
            'feito' => null,
            'u' => $uid,
            't' => $token,
            'assinatura' => $this->acompanhamento->assinatura($uid),
        ]);
    }

    private function descadastrar(Request $q): Response
    {
        $uid = (int) $q->input('u');
        $token = $q->input('t');
        if (!$this->acompanhamento->tokenValido($uid, $token)) {
            return $this->paginas->pagina('acompanhamento/descadastrar', ['valido' => false, 'feito' => null], 404);
        }
        $pausar = $q->input('acao') === 'pausar';
        $pausar ? $this->acompanhamento->pausar($uid) : $this->acompanhamento->descadastrar($uid);
        return $this->paginas->pagina('acompanhamento/descadastrar', ['valido' => true, 'feito' => $pausar ? 'pausado' : 'descadastrado']);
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
