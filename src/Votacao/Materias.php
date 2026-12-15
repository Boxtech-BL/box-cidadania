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

    /** Explicação curta de cada tipo, para a página de estatísticas. */
    public const DESCRICOES = [
        'PL' => 'Cria, muda ou revoga leis ordinárias, que são a maior parte das leis do país. Pode ser apresentado por deputados, '
            . 'senadores, comissões, pelo Presidente da República, por tribunais superiores, pela Procuradoria-Geral da República '
            . 'e por iniciativa popular. É aprovado pela maioria dos presentes (com pelo menos metade da Casa presente), passa '
            . 'pela Câmara e pelo Senado e vai à sanção ou ao veto do Presidente.',
        'PEC' => 'Muda o texto da Constituição. Só pode ser apresentada por um terço dos deputados ou dos senadores, pelo Presidente '
            . 'ou por mais da metade das Assembleias Legislativas. Precisa de três quintos dos votos, em dois turnos, em cada Casa '
            . '(308 deputados e 49 senadores). Não vai à sanção: é promulgada pelas Mesas da Câmara e do Senado.',
        'PLP' => 'Trata dos assuntos que a Constituição reserva para lei complementar, como normas gerais de tributos e de finanças '
            . 'públicas. Precisa da maioria absoluta de cada Casa (257 deputados e 41 senadores) e vai à sanção ou ao veto.',
        'MPV' => 'Ato do Presidente da República com força de lei desde a publicação, para casos de relevância e urgência. Vale por '
            . '60 dias, prorrogáveis por mais 60, e perde a validade se o Congresso não a aprovar nesse prazo. Depois de 45 dias '
            . 'sem votação, tranca a pauta da Casa em que estiver.',
        'PDL' => 'Trata de assuntos que só o Congresso decide, como aprovar tratados internacionais, sustar atos do Executivo que '
            . 'passem do poder de regulamentar e aprovar concessões de rádio e TV. Não vai à sanção: é promulgado pelo '
            . 'presidente do Congresso.',
        'PLV' => 'É a medida provisória com o texto alterado pelo Congresso. Aprovado nas duas Casas, vai à sanção ou ao veto do Presidente.',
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
