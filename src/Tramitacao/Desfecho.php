<?php

declare(strict_types=1);

namespace BoxCidadania\Tramitacao;

/**
 * Traduz a situação de uma proposição (texto da Câmara ou do Senado) num desfecho padronizado.
 * As duas Casas escrevem a situação de jeitos diferentes ("Transformado em Norma Jurídica",
 * "TRANSFORMADA EM NORMA JURÍDICA COM VETO PARCIAL", "Vetado totalmente", "Aguardando Sanção"...),
 * por isso a leitura é por trechos do texto, sem diferenciar maiúsculas e acentos.
 */
final class Desfecho
{
    public const NOMES = [
        'sancionada' => 'Sancionada (virou lei)',
        'sancionada_veto_parcial' => 'Sancionada com veto parcial',
        'vetada_total' => 'Vetada totalmente',
        'promulgada' => 'Promulgada pelo Congresso',
        'convertida' => 'Medida provisória convertida em lei',
        'aguardando_sancao' => 'Aguardando sanção',
        'aguardando_promulgacao' => 'Aguardando promulgação',
        'veto_em_analise' => 'Veto em análise no Congresso',
        'perdeu_eficacia' => 'Perdeu a validade',
        'rejeitada' => 'Rejeitada',
        'arquivada' => 'Arquivada',
        'retirada' => 'Retirada pelo autor',
        'prejudicada' => 'Prejudicada',
    ];

    /** Desfechos que encerram a tramitação. */
    public const FINAIS = ['sancionada', 'sancionada_veto_parcial', 'vetada_total', 'promulgada', 'convertida',
        'perdeu_eficacia', 'rejeitada', 'arquivada', 'retirada', 'prejudicada'];

    public static function deSituacao(string $tipo, ?string $situacao): ?string
    {
        if ($situacao === null || trim($situacao) === '') {
            return null;
        }
        $s = self::simples($situacao);
        $tipo = strtoupper($tipo);
        return match (true) {
            str_contains($s, 'norma juridica') && str_contains($s, 'veto parcial') => 'sancionada_veto_parcial',
            str_contains($s, 'vetad') && (str_contains($s, 'total') || str_contains($s, 'integral')) => 'vetada_total',
            str_contains($s, 'norma juridica') => match ($tipo) {
                'PEC', 'PDL' => 'promulgada',
                'MPV' => 'convertida',
                default => 'sancionada',
            },
            str_contains($s, 'apreciacao do veto') => 'veto_em_analise',
            str_contains($s, 'sancao') => 'aguardando_sancao',
            str_contains($s, 'envio ao executivo') => 'aguardando_sancao',
            str_contains($s, 'promulgacao') => 'aguardando_promulgacao',
            str_contains($s, 'eficacia') || str_contains($s, 'vigencia encerrada') => 'perdeu_eficacia',
            str_contains($s, 'retirad') => 'retirada',
            str_contains($s, 'prejudicad') || str_contains($s, 'prejudicialidade') => 'prejudicada',
            str_contains($s, 'rejeitad') || str_contains($s, 'recusad') => 'rejeitada',
            str_contains($s, 'arquivad') || str_contains($s, 'arquivo') => 'arquivada',
            default => null,
        };
    }

    /** A proposição seguiu para a outra Casa ou para o Congresso (o tempo parado não conta nesta Casa). */
    public static function foraDaCasa(?string $situacao, string $casa): bool
    {
        if ($situacao === null) {
            return false;
        }
        $s = self::simples($situacao);
        if (str_contains($s, 'apreciacao do veto')) {
            return true;
        }
        $outra = $casa === 'camara' ? 'senado' : 'camara';
        return (str_contains($s, 'remetid') || str_contains($s, 'enviada') || str_contains($s, 'apreciacao pel')
                || str_contains($s, 'envio a') || str_contains($s, 'revisao'))
            && (str_contains($s, $outra) || str_contains($s, 'congresso'));
    }

    /** Situação "Mantida", "Rejeitada pelo Plenário"... do veto no Congresso, padronizada. */
    public static function deliberacaoVeto(?string $sigla): ?string
    {
        return match (strtoupper((string) $sigla)) {
            'MANTIDA_MATE', 'MANTIDO', 'MANTIDA' => 'mantido',
            'REJEITADO_PLENARIO', 'REJEITADO', 'REJEITADA' => 'derrubado',
            'MANTIDO_PARCIALMENTE', 'MANTIDA_PARCIALMENTE' => 'derrubado_parcial',
            'PREJUDICADO', 'PREJUDICADA' => 'prejudicado',
            '' => null,
            default => strtolower((string) $sigla),
        };
    }

    public const VETOS = [
        'mantido' => 'Veto mantido',
        'derrubado' => 'Veto derrubado',
        'derrubado_parcial' => 'Veto derrubado em parte',
        'prejudicado' => 'Veto prejudicado',
    ];

    /**
     * Projeto vetado, lido da ementa do veto: "Veto Parcial aposto ao Projeto de Lei nº 2.402, de 2023, que ...".
     * @return array{tipo: string, numero: int, ano: int}|null
     */
    public static function alvoDoVeto(string $ementa): ?array
    {
        $tipos = [
            'projeto de lei de conversao' => 'PLV',
            'projeto de lei complementar' => 'PLP',
            'projeto de lei do congresso nacional' => 'PLN',
            'projeto de lei da camara' => 'PLC',
            'projeto de lei do senado' => 'PLS',
            'projeto de lei' => 'PL',
        ];
        $s = self::simples($ementa);
        if (!preg_match('/aposto (?:ao?|ao o) +(projeto de lei(?: de conversao| complementar| do congresso nacional| da camara| do senado)?)(?: \(cn\))?\s*(?:n[o.]?\s*)?([\d.]+),? de (\d{4})/u', $s, $m)) {
            return null;
        }
        $tipo = $tipos[$m[1]] ?? null;
        if ($tipo === null) {
            return null;
        }
        // Projeto antigo do Senado (PLS/PLC) com o número que teve na Câmara: "(nº 8.254/2014, na Câmara dos Deputados)".
        if (in_array($tipo, ['PLS', 'PLC'], true) && preg_match('/\(n[o.]?\s*([\d.]+)\/(\d{4}),? na camara/u', $s, $c)) {
            return ['tipo' => 'PL', 'numero' => (int) str_replace('.', '', $c[1]), 'ano' => (int) $c[2]];
        }
        return ['tipo' => $tipo, 'numero' => (int) str_replace('.', '', $m[2]), 'ano' => (int) $m[3]];
    }

    /** Minúsculas sem acentos, com "º" virando "o". */
    private static function simples(string $t): string
    {
        $t = mb_strtolower(trim($t));
        return strtr($t, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o',
            'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c', 'º' => 'o', '°' => 'o',
        ]);
    }
}
