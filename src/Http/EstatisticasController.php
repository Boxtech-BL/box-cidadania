<?php

declare(strict_types=1);

namespace BoxCidadania\Http;

use BoxCidadania\Estatisticas\ConsultaEstatisticas;

/**
 * Página pública de estatísticas das votações no plenário (/estatisticas).
 * Só mostra votações reais da Câmara e do Senado; nada da consulta do app aparece aqui.
 */
final class EstatisticasController
{
    public function __construct(private ConsultaEstatisticas $consulta, private AuthController $paginas)
    {
    }

    public function registrar(Router $r): void
    {
        $r->get('/estatisticas', fn (Request $q) => $this->pagina($q));
    }

    private function pagina(Request $q): Response
    {
        $f = ConsultaEstatisticas::filtros($q->query);

        // Busca por nome: com um só resultado o parlamentar já fica escolhido; com vários, a página lista para escolher.
        $candidatos = [];
        if ($f['parlamentar'] === '' && $f['nome'] !== '') {
            $candidatos = $this->consulta->buscarParlamentares($f['nome']);
            if (count($candidatos) === 1) {
                $f['parlamentar'] = $candidatos[0]['casa'] . ':' . $candidatos[0]['id'];
                $candidatos = [];
            }
        }
        $parlamentar = $this->consulta->parlamentar($f);
        if ($parlamentar === null) {
            $f['parlamentar'] = '';
        } else {
            $f['nome'] = '';
        }

        $participacao = [];
        foreach (['camara', 'senado'] as $casa) {
            $casaFiltro = $parlamentar !== null ? (string) $parlamentar['casa'] : $f['casa'];
            if ($casaFiltro === '' || $casaFiltro === $casa) {
                $participacao[$casa] = $this->consulta->maiorParticipacao($f, $casa);
            }
        }

        return $this->paginas->pagina('estatisticas/pagina', [
            'filtros' => $f,
            'candidatos' => $candidatos,
            'parlamentar' => $parlamentar,
            'resumo' => $this->consulta->resumo($f),
            'disputadas' => $this->consulta->maisDisputadas($f),
            'participacao' => $participacao,
            'partidos' => $this->consulta->porPartido($f),
            'lista' => $this->consulta->lista($f, (int) $q->input('pagina')),
            'listaPartidos' => $this->consulta->partidos(),
            'paradas' => $this->consulta->maisParadas($f),
            'rapidas' => $this->consulta->maisRapidas($f),
            'emendas' => $this->consulta->emendas($f),
            'desfechos' => $this->consulta->desfechos($f),
            'vetos' => $this->consulta->vetos($f),
            'cobertura' => $this->consulta->coberturaTramitacao(),
            'atualizacao' => $this->consulta->atualizacao(),
            'periodo' => $this->consulta->periodo(),
        ]);
    }
}
