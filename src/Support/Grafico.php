<?php

declare(strict_types=1);

namespace BoxCidadania\Support;

/**
 * Gráficos simples em SVG gerados no servidor: sem biblioteca, sem JavaScript e
 * compatíveis com a CSP (só atributos SVG, nada de style inline). As cores vêm das
 * classes no estilo.css (sim, nao, abstencao, outros, ausente, primaria...).
 * Cada gráfico tem um texto equivalente em aria-label para leitores de tela.
 */
final class Grafico
{
    /** Classes de cor conhecidas pelo CSS. */
    public const CLASSES = ['sim', 'nao', 'abstencao', 'outros', 'ausente', 'primaria', 'destaque', 'neutro'];

    /**
     * Barra empilhada (ex.: placar Sim × Não × Abstenção), com legenda opcional.
     *
     * @param list<array{0: string, 1: int|float|null, 2: string}> $partes [rótulo, valor, classe]
     */
    public static function barra(array $partes, string $titulo = '', bool $legenda = true, string $extra = ''): string
    {
        $partes = array_values(array_filter($partes, static fn ($p) => (float) $p[1] > 0));
        $total = array_sum(array_map(static fn ($p) => (float) $p[1], $partes));
        if ($total <= 0) {
            return '';
        }
        $descricao = [];
        $rects = '';
        $x = 0.0;
        foreach ($partes as [$rotulo, $valor, $classe]) {
            $largura = 100 * (float) $valor / $total;
            $descricao[] = $rotulo . ' ' . self::numero($valor) . ' (' . self::pct($largura) . ')';
            $rects .= '<rect x="' . self::f($x) . '" y="0" width="' . self::f($largura) . '" height="10" class="' . self::classe($classe) . '">'
                . '<title>' . e($rotulo . ': ' . self::numero($valor) . ' (' . self::pct($largura) . ')') . '</title></rect>';
            $x += $largura;
        }
        $aria = ($titulo !== '' ? $titulo . ': ' : '') . implode(', ', $descricao);
        $html = '<div class="grafico-barra ' . e($extra) . '">'
            . '<svg class="barra-svg" viewBox="0 0 100 10" preserveAspectRatio="none" role="img" aria-label="' . e($aria) . '" focusable="false">' . $rects . '</svg>';
        if ($legenda) {
            $html .= '<ul class="legenda" aria-hidden="true">';
            foreach ($partes as [$rotulo, $valor, $classe]) {
                $html .= '<li><svg viewBox="0 0 10 10" class="ponto"><rect width="10" height="10" rx="2" class="' . self::classe($classe) . '"/></svg>'
                    . e($rotulo) . ' <strong>' . e(self::numero($valor)) . '</strong> <span>' . e(self::pct(100 * (float) $valor / $total)) . '</span></li>';
            }
            $html .= '</ul>';
        }
        return $html . '</div>';
    }

    /**
     * Rosca com um percentual no centro (ex.: presença).
     *
     * @param float|null $fracao entre 0 e 1; null mostra o anel vazio com "-"
     */
    public static function rosca(?float $fracao, string $rotulo, string $classe = 'primaria', int $tamanho = 120, ?string $centro = null): string
    {
        $fracao = $fracao === null ? null : max(0.0, min(1.0, $fracao));
        $centro ??= $fracao === null ? '-' : self::pct(100 * $fracao);
        $r = 15.9155; // circunferência = 100
        $arco = $fracao === null ? '' : '<circle cx="21" cy="21" r="' . $r . '" class="arco ' . self::classe($classe) . '" stroke-dasharray="'
            . self::f(100 * $fracao) . ' ' . self::f(100 - 100 * $fracao) . '" stroke-dashoffset="25"/>';
        return '<svg class="rosca" width="' . $tamanho . '" height="' . $tamanho . '" viewBox="0 0 42 42" role="img" aria-label="' . e($rotulo . ': ' . $centro) . '" focusable="false">'
            . '<circle cx="21" cy="21" r="' . $r . '" class="trilho"/>' . $arco
            . '<text x="21" y="21" class="rosca-texto" text-anchor="middle" dominant-baseline="central">' . e($centro) . '</text></svg>';
    }

    /**
     * Lista de barras horizontais, uma por linha (ex.: presença por ano, votos por partido).
     * Cada linha pode ter várias partes empilhadas. Com $escala, as barras são proporcionais
     * a esse máximo; sem ela, cada linha ocupa 100% e as partes viram proporções da linha.
     *
     * @param list<array{rotulo: string, partes: list<array{0: string, 1: int|float|null, 2: string}>, texto?: string, link?: string|null}> $linhas
     * @param list<array{0: string, 1: string}> $legenda [rótulo, classe]
     */
    public static function linhas(array $linhas, string $titulo, ?float $escala = null, array $legenda = []): string
    {
        if ($linhas === []) {
            return '';
        }
        $html = '<figure class="grafico-linhas"><figcaption class="sr">' . e($titulo) . '</figcaption>';
        if ($legenda !== []) {
            $html .= '<ul class="legenda" aria-hidden="true">';
            foreach ($legenda as [$rotulo, $classe]) {
                $html .= '<li><svg viewBox="0 0 10 10" class="ponto"><rect width="10" height="10" rx="2" class="' . self::classe($classe) . '"/></svg>' . e($rotulo) . '</li>';
            }
            $html .= '</ul>';
        }
        $html .= '<dl>';
        foreach ($linhas as $l) {
            $soma = array_sum(array_map(static fn ($p) => (float) $p[1], $l['partes']));
            $base = $escala !== null && $escala > 0 ? $escala : $soma;
            $rects = '';
            $desc = [];
            $x = 0.0;
            foreach ($l['partes'] as [$rotulo, $valor, $classe]) {
                if ((float) $valor <= 0 || $base <= 0) {
                    continue;
                }
                $w = min(100 - $x, 100 * (float) $valor / $base);
                $desc[] = ($rotulo !== '' ? $rotulo . ' ' : '') . self::numero($valor);
                $rects .= '<rect x="' . self::f($x) . '" y="0" width="' . self::f($w) . '" height="10" class="' . self::classe($classe) . '">'
                    . '<title>' . e(($rotulo !== '' ? $rotulo . ': ' : '') . self::numero($valor)) . '</title></rect>';
                $x += $w;
            }
            $nome = !empty($l['link']) ? '<a href="' . e($l['link']) . '">' . e($l['rotulo']) . '</a>' : e($l['rotulo']);
            $texto = $l['texto'] ?? self::numero($soma);
            $html .= '<div class="linha"><dt>' . $nome . '</dt><dd>'
                . '<svg class="barra-svg" viewBox="0 0 100 10" preserveAspectRatio="none" role="img" aria-label="' . e($l['rotulo'] . ': ' . ($desc ? implode(', ', $desc) : '0')) . '" focusable="false">'
                . '<rect x="0" y="0" width="100" height="10" class="trilho"/>' . $rects . '</svg>'
                . '<span class="valor">' . e($texto) . '</span></dd></div>';
        }
        return $html . '</dl></figure>';
    }

    /** Percentual inteiro no formato brasileiro (ex.: "62%"). */
    public static function pct(float $valor): string
    {
        return number_format($valor, 0, ',', '.') . '%';
    }

    private static function numero(int|float|null $v): string
    {
        return number_format((float) $v, 0, ',', '.');
    }

    private static function f(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.') ?: '0';
    }

    private static function classe(string $c): string
    {
        return in_array($c, self::CLASSES, true) ? $c : 'neutro';
    }
}
