<?php

declare(strict_types=1);

namespace BoxCidadania\Http;

use BoxCidadania\Acompanhamento\Acompanhamento;
use BoxCidadania\Auth\ErroValidacao;
use BoxCidadania\Parlamentares\VotacoesDoDia;
use BoxCidadania\Pauta\PautaSemana;
use BoxCidadania\Votacao\VotacaoService;

/**
 * Lista e ficha das proposições, voto do cidadão e "Meus votos".
 * Regra: o resultado da consulta, a comparação com a votação real e os parlamentares do estado
 * só aparecem para quem entrou na conta.
 */
final class VotacaoController
{
    public function __construct(
        private VotacaoService $votacao,
        private AuthController $paginas,
        private Sessao $sessao,
        private string $prefixo,
        private PautaSemana $pauta,
        private VotacoesDoDia $votacoesDoDia,
        private ?Acompanhamento $acompanhamento = null,
    ) {
    }

    public function registrar(Router $r): void
    {
        $r->get('/', fn (Request $q) => $this->inicio());
        $r->get('/proposicoes', fn (Request $q) => $this->lista($q));
        $r->get('/proposicao', fn (Request $q) => $this->ficha($q));
        $r->post('/proposicao/votar', fn (Request $q) => $this->votar($q));
        $r->get('/meus-votos', fn (Request $q) => $this->meusVotos());
    }

    private function inicio(): Response
    {
        $usuario = $this->paginas->usuarioAtual();
        return $this->paginas->pagina('paginas/inicio', [
            'sessoes' => $this->pauta->sessoes(),
            'ultimasVotacoes' => $this->votacoesDoDia->resumo(),
            'meusVotos' => $usuario ? $this->votacao->votosDoUsuario((int) $usuario['id']) : [],
        ]);
    }

    private function lista(Request $q): Response
    {
        $filtros = [
            'casa' => $q->input('casa'),
            'tipo' => $q->input('tipo'),
            'situacao' => $q->input('situacao'),
            'q' => mb_substr($q->input('q'), 0, 100),
        ];
        $usuario = $this->paginas->usuarioAtual();
        return $this->paginas->pagina('votacao/lista', [
            'filtros' => $filtros,
            'lista' => $this->votacao->lista($filtros, (int) $q->input('pagina')),
            'meusVotos' => $usuario ? $this->votacao->votosDoUsuario((int) $usuario['id']) : [],
        ]);
    }

    private function ficha(Request $q): Response
    {
        $ficha = $this->votacao->ficha((int) $q->input('id'));
        if ($ficha === null) {
            return new Response('', 404);
        }
        $usuario = $this->paginas->usuarioAtual();
        $votacoes = $this->votacao->votacoesOficiais((int) $ficha['id']);
        $dados = ['p' => $ficha, 'votacoes' => $votacoes, 'meuVoto' => null, 'meuVotoDepois' => false, 'consulta' => null,
            'acompanhando' => $this->acompanhamento === null ? null : false];
        if ($usuario !== null && $this->acompanhamento !== null) {
            $dados['acompanhando'] = $this->acompanhamento->acompanhaProposicao((int) $usuario['id'], (int) $ficha['id']);
        }

        if ($usuario !== null) {
            $registro = $this->votacao->meuVoto((int) $usuario['id'], (int) $ficha['id']);
            $meuVoto = $registro['voto'] ?? null;
            $dados['meuVoto'] = $meuVoto;
            $dados['meuVotoDepois'] = $registro['depois_da_sessao'] ?? false;
            // O resultado da consulta só aparece depois do voto do usuário, para não influenciar quem
            // ainda vai votar (a votação no app continua aberta mesmo depois da sessão do plenário).
            if ($meuVoto !== null) {
                $principal = VotacaoService::votacaoPrincipal($votacoes);
                $pais = $this->votacao->resultado((int) $ficha['id']);
                $antes = $this->votacao->resultado((int) $ficha['id'], null, null, false);
                $dados['consulta'] = [
                    'minimo' => $this->votacao->minimo(),
                    'recortes' => array_filter([
                        'Brasil' => $pais,
                        $usuario['uf'] => $this->votacao->resultado((int) $ficha['id'], $usuario['uf']),
                        ($this->paginas->municipioUsuario($usuario) ?? '') => $usuario['municipio']
                            ? $this->votacao->resultado((int) $ficha['id'], $usuario['uf'], (int) $usuario['municipio'])
                            : null,
                    ], static fn ($r, $k) => $r !== null && $k !== '', ARRAY_FILTER_USE_BOTH),
                    'principal' => $principal,
                    // Passada a sessão, o Brasil também aparece separado em votos de antes e de depois dela.
                    'periodos' => $ficha['aberta'] ? [] : [
                        'Antes da sessão' => $antes,
                        'Depois da sessão' => $this->votacao->resultado((int) $ficha['id'], null, null, true),
                    ],
                    'comparacao' => $principal ? VotacaoService::comparar($pais, $principal['resultado']) : null,
                    // A mesma comparação só com quem votou sem saber o resultado real.
                    'comparacaoAntes' => $principal ? VotacaoService::comparar($antes, $principal['resultado']) : null,
                    'parlamentares' => $principal && $principal['nominal']
                        ? $this->votacao->parlamentaresDoEstado((int) $principal['id'], (string) $ficha['casa'], (string) $usuario['uf'])
                        : [],
                ];
            }
        }
        return $this->paginas->pagina('votacao/ficha', $dados);
    }

    private function votar(Request $q): Response
    {
        if (!$this->sessao->csrfValido($q->input('_csrf'))) {
            return new Response('Sessão expirada. Volte, recarregue a página e tente de novo.', 419, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $id = (int) $q->input('proposicao_id');
        $usuario = $this->paginas->usuarioAtual();
        if ($usuario === null) {
            $this->sessao->aviso('Entre na sua conta para votar.');
            return $this->ir('/entrar');
        }
        try {
            $this->votacao->votar($usuario, $id, $q->input('voto'));
            $this->sessao->aviso('Voto registrado: ' . VotacaoService::VOTOS[$q->input('voto')]
                . '. Você pode mudar o voto quando quiser.');
        } catch (ErroValidacao $e) {
            $this->sessao->aviso(implode(' ', $e->erros));
        }
        return $this->ir('/proposicao?id=' . $id);
    }

    private function meusVotos(): Response
    {
        $usuario = $this->paginas->usuarioAtual();
        if ($usuario === null) {
            return $this->ir('/entrar');
        }
        return $this->paginas->pagina('votacao/meus_votos', ['votos' => $this->votacao->historicoDoUsuario((int) $usuario['id'])]);
    }

    private function ir(string $caminho): Response
    {
        return Response::redirecionar(rtrim($this->prefixo, '/') . $caminho);
    }
}
