<?php

declare(strict_types=1);

namespace BoxCidadania\Coleta;

/**
 * Fonte que informa a tramitação de uma proposição (tarefa 'tramitacao' da coleta).
 *
 * Tramitação: ['data_apresentacao' => ?'AAAA-MM-DD', 'ultima_movimentacao_em' => ?DateTimeImmutable,
 *              'situacao' => ?string, 'em_tramitacao' => ?bool, 'fora_da_casa' => bool,
 *              'desfecho' => ?string (ver Tramitacao\Desfecho), 'norma_gerada' => ?string, 'emendas' => ?int,
 *              'aprovacao_plenario' => ?'AAAA-MM-DD' (quando a fonte informa a data da aprovação no plenário da Casa)]
 * Veto:       ['id' => int, 'identificacao' => string, 'total' => bool, 'ementa' => string,
 *              'data_apresentacao' => ?'AAAA-MM-DD', 'data_deliberacao' => ?'AAAA-MM-DD',
 *              'deliberacao' => ?string (mantido, derrubado, derrubado_parcial, prejudicado; null = pendente),
 *              'alvo' => ?['tipo' => string, 'numero' => int, 'ano' => int], 'norma_gerada' => ?string]
 */
interface FonteTramitacao extends Fonte
{
    /**
     * @param bool $comEmendas false dispensa a contagem das emendas (que pode ser uma consulta pesada)
     * @return array<string, mixed>|null null se a fonte não achar a proposição
     */
    public function tramitacao(int $idExterno, string $tipo, ?int $numero, ?int $ano, bool $comEmendas): ?array;

    /**
     * Vetos lidos pelo Congresso no ano (só o Senado publica; a Câmara devolve lista vazia).
     * @return list<array<string, mixed>>
     */
    public function vetos(int $ano): array;
}
