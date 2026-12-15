<?php

declare(strict_types=1);

namespace BoxCidadania\Http;

use BoxCidadania\Parlamentares\Parlamentares;

/**
 * "Seus parlamentares" (senadores e deputados de um estado) e a página de cada parlamentar.
 * São dados públicos das casas (cadastro, presença e votos no plenário), por isso abertos a todos;
 * quem entrou na conta vê o próprio estado sem precisar escolher.
 */
final class ParlamentaresController
{
    public function __construct(private Parlamentares $parlamentares, private AuthController $paginas)
    {
    }

    public function registrar(Router $r): void
    {
        $r->get('/parlamentares', fn (Request $q) => $this->doEstado($q));
        $r->get('/parlamentar', fn (Request $q) => $this->pagina($q));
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
        return $this->paginas->pagina('parlamentares/parlamentar', [
            'p' => $p,
            'votos' => $this->parlamentares->ultimosVotos($casa, $id),
        ]);
    }
}
