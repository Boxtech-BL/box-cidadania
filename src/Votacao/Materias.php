<?php

declare(strict_types=1);

namespace BoxCidadania\Votacao;

/**
 * Tipos de proposição que entram na pauta pública e na votação do app.
 * Itens de procedimento (requerimentos, mensagens, ofícios etc.) ficam de fora.
 * PLV (projeto de lei de conversão) é a medida provisória depois de alterada pela Câmara.
 */
final class Materias
{
    public const TIPOS = ['PL', 'PEC', 'PLP', 'MPV', 'PDL', 'PLV'];

    public const NOMES = [
        'PL' => 'Projeto de lei',
        'PEC' => 'Proposta de emenda à Constituição',
        'PLP' => 'Projeto de lei complementar',
        'MPV' => 'Medida provisória',
        'PDL' => 'Projeto de decreto legislativo',
        'PLV' => 'Projeto de lei de conversão (medida provisória alterada)',
    ];

    public static function principal(?string $tipo): bool
    {
        return in_array(strtoupper((string) $tipo), self::TIPOS, true);
    }

    /** Trecho SQL "coluna IN ('PL', ...)" com os tipos fixos acima (sem entrada do usuário). */
    public static function sql(string $coluna): string
    {
        return $coluna . " IN ('" . implode("', '", self::TIPOS) . "')";
    }
}
