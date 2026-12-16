<?php

declare(strict_types=1);

namespace BoxCidadania\Http;

use BoxCidadania\Parlamentares\FotoParlamentar;
use BoxCidadania\Parlamentares\Parlamentares;
use BoxCidadania\Parlamentares\PerfilParlamentar;
use BoxCidadania\Support\Pseudonimo;

/**
 * "Seus parlamentares" (senadores e deputados de um estado) e a página de cada parlamentar.
 * São dados públicos das casas (cadastro, presença e votos no plenário), por isso abertos a todos;
 * quem entrou na conta vê o próprio estado sem precisar escolher.
 */
final class ParlamentaresController
{
    public function __construct(
        private Parlamentares $parlamentares,
        private AuthController $paginas,
        private PerfilParlamentar $perfil,
        private Pseudonimo $pseudonimo,
        private ?FotoParlamentar $fotos = null,
    ) {
    }

    public function registrar(Router $r): void
    {
        $r->get('/parlamentares', fn (Request $q) => $this->doEstado($q));
        $r->get('/parlamentar', fn (Request $q) => $this->pagina($q));
        $r->get('/foto', fn (Request $q) => $this->foto($q));
    }

    /** Foto oficial servida pelo app (ver FotoParlamentar). */
    private function foto(Request $q): Response
    {
        $casa = $q->input('casa');
        $foto = $this->fotos !== null && isset(Parlamentares::CASAS[$casa])
            ? $this->fotos->foto($casa, (int) $q->input('id'))
            : FotoParlamentar::semFoto();
        return new Response($foto['corpo'], 200, [
            'Content-Type' => $foto['tipo'],
            'Cache-Control' => 'public, max-age=' . $foto['cache'],
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Lista com filtros (Casa, estado, partido, votação), rankings de presença e a visão por partido.
     * Quem entrou na conta e abre a página sem filtros vê o próprio estado.
     */
    private function doEstado(Request $q): Response
    {
        $usuario = $this->paginas->usuarioAtual();
        $consulta = array_map(static fn ($v) => is_string($v) ? $v : '', $q->query);
        $semFiltro = !array_intersect_key(array_filter($consulta, static fn ($v) => $v !== ''),
            array_flip(['uf', 'casa', 'partido', 'ordem', 'ver', 'votacao', 'voto', 'pagina', 'todos']));
        if ($semFiltro && $usuario !== null) {
            $consulta['uf'] = (string) $usuario['uf'];
        }
        $f = $this->parlamentares->filtros($consulta);
        $votacao = $f['votacao'] ? $this->parlamentares->votacao($f['votacao']) : null;
        $dados = [
            'f' => $f,
            'votacao' => $votacao,
            'votacoes' => $this->parlamentares->votacoesParaFiltro($votacao ? '' : $f['casa']),
            'partidos' => $votacao ? $this->parlamentares->partidosNaVotacao($f['votacao']) : $this->parlamentares->partidosEmExercicio(),
            'doUsuario' => $usuario !== null && $semFiltro,
            'lista' => null,
            'votos' => [],
            'placarPartidos' => [],
            'porPartido' => [],
        ];
        if ($votacao && $f['ver'] === 'partidos') {
            $dados['placarPartidos'] = $this->parlamentares->partidosNaVotacaoPlacar($f);
        } elseif ($votacao) {
            $dados['votos'] = $this->parlamentares->votosNaVotacao($f);
        } elseif ($f['ver'] === 'partidos') {
            $dados['porPartido'] = $this->parlamentares->porPartido($f);
        } else {
            $dados['lista'] = $this->parlamentares->lista($f, (int) $q->input('pagina', '1'));
        }
        return $this->paginas->pagina('parlamentares/estado', $dados);
    }

    private function pagina(Request $q): Response
    {
        $casa = $q->input('casa');
        $id = (int) $q->input('id');
        $p = $this->parlamentares->buscar($casa, $id);
        if ($p === null) {
            return new Response('', 404);
        }
        $anos = $this->perfil->anos($casa, $id);
        $filtros = [
            'ano' => in_array((int) $q->input('ano'), $anos, true) ? (int) $q->input('ano') : 0,
            'voto' => in_array($q->input('voto'), ['sim', 'nao', 'abstencao', 'obstrucao', 'presente', 'ausente'], true) ? $q->input('voto') : '',
        ];
        $usuario = $this->paginas->usuarioAtual();
        return $this->paginas->pagina('parlamentares/parlamentar', [
            'p' => $p,
            'exercicios' => $this->perfil->exercicios($casa, $id),
            'partidos' => $this->perfil->partidos($casa, $id),
            'presencaAnos' => $this->perfil->presencaPorAno($casa, $id),
            'resumo' => $this->perfil->resumoVotos($casa, $id),
            'anos' => $anos,
            'filtros' => $filtros,
            'historico' => $this->perfil->historico($casa, $id, $filtros, (int) $q->input('pagina')),
            'autoria' => $this->perfil->autoria($casa, (string) $p['nome']),
            // Comparação com os votos do próprio usuário: só para quem entrou na conta.
            'comparacao' => $usuario ? $this->perfil->comparacaoComUsuario($this->pseudonimo->usuario((int) $usuario['id']), $casa, $id) : null,
        ]);
    }
}
