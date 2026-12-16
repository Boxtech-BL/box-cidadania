<?php

declare(strict_types=1);

namespace BoxCidadania\Coleta;

/**
 * Fonte que sabe listar as votações do plenário de um dia inteiro, sem partir da pauta (carga histórica).
 * A lista e o detalhe são separados porque um dia cheio (até 100 votações na Câmara) não cabe numa chamada.
 *
 * Matéria: ['id_externo' => int, 'tipo' => string, 'numero' => ?int, 'ano' => ?int, 'ementa' => ?string]
 * Cada votação devolvida tem, além dos campos de Fonte, 'materias' => list<Matéria>, em ordem de preferência
 * (a proposição objeto da votação primeiro).
 */
interface FonteHistorica extends Fonte
{
    /**
     * Votações do plenário listadas num dia, ainda sem detalhes, em ordem estável (a carga guarda até qual já gravou).
     * @return list<array<string, mixed>>
     */
    public function votacoesListadas(\DateTimeImmutable $dia): array;

    /**
     * Completa uma votação da lista (detalhe, votos, orientações). Null se não interessa.
     * @param array<string, mixed> $item
     * @param callable(list<array<string, mixed>>): bool $interessa recebe as matérias da votação;
     *        a fonte só busca os votos individuais das votações que interessam.
     * @return array<string, mixed>|null
     */
    public function completarVotacao(array $item, \DateTimeImmutable $dia, callable $interessa): ?array;
}
