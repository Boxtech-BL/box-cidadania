<?php

declare(strict_types=1);

namespace BoxCidadania\Coleta;

/**
 * Fonte que sabe listar as votações do plenário de um dia inteiro, sem partir da pauta (carga histórica).
 *
 * Matéria: ['id_externo' => int, 'tipo' => string, 'numero' => ?int, 'ano' => ?int, 'ementa' => ?string]
 * Cada votação devolvida tem, além dos campos de Fonte, 'materias' => list<Matéria>, em ordem de preferência
 * (a proposição objeto da votação primeiro).
 */
interface FonteHistorica extends Fonte
{
    /**
     * @param callable(list<array<string, mixed>>): bool $interessa recebe as matérias da votação;
     *        a fonte só busca os votos individuais das votações que interessam e só devolve essas.
     * @return list<array<string, mixed>>
     */
    public function votacoesDoDia(\DateTimeImmutable $dia, callable $interessa): array;
}
