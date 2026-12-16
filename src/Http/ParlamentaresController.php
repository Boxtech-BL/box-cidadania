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

    private function doEstado(Request $q): Response
    {
        $usuario = $this->paginas->usuarioAtual();
        $uf = strtoupper(trim($q->input('uf')));
        if ($uf === '' && $usuario !== null) {
            $uf = (string) $usuario['uf'];
        }
        $valida = (bool) preg_match('/^[A-Z]{2}$/', $uf);
        $grupos = $valida ? $this->parlamentares->doEstado($uf) : ['senado' => [], 'camara' => []];
        return $this->paginas->pagina('parlamentares/estado', [
            'uf' => $valida ? $uf : '',
            'grupos' => $grupos,
            'doUsuario' => $usuario !== null && $valida && $uf === $usuario['uf'],
        ]);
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
