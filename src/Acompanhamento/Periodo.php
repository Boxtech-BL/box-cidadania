<?php

declare(strict_types=1);

namespace BoxCidadania\Acompanhamento;

/**
 * Período coberto por um relatório, em dias inteiros no fuso do app (inicio e fim inclusivos, à meia-noite).
 *
 *   diária:  o dia anterior;
 *   semanal: a semana anterior, de segunda a domingo (enviada na segunda);
 *   mensal:  o mês anterior (enviado no dia 1º).
 */
final class Periodo
{
    public const FREQUENCIAS = ['diaria' => 'diário', 'semanal' => 'semanal', 'mensal' => 'mensal'];
    private const MESES = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro',
        'outubro', 'novembro', 'dezembro'];

    private function __construct(
        public readonly string $frequencia,
        public readonly \DateTimeImmutable $inicio,
        public readonly \DateTimeImmutable $fim,
    ) {
    }

    /** O último período já terminado antes de hoje. */
    public static function ultimoConcluido(string $frequencia, \DateTimeImmutable $agora): self
    {
        $hoje = $agora->setTimezone(new \DateTimeZone(date_default_timezone_get()))->setTime(0, 0);
        return match ($frequencia) {
            'diaria' => new self('diaria', $hoje->modify('-1 day'), $hoje->modify('-1 day')),
            // "last sunday" é sempre antes de hoje (num domingo, volta 7 dias).
            'semanal' => new self('semanal', $hoje->modify('last sunday')->modify('-6 days'), $hoje->modify('last sunday')),
            'mensal' => new self('mensal', $hoje->modify('first day of last month'), $hoje->modify('last day of last month')),
            default => throw new \InvalidArgumentException("frequência inválida: {$frequencia}"),
        };
    }

    /** Início do período e início do dia seguinte ao fim, para comparar com colunas TIMESTAMPTZ. */
    public function limites(): array
    {
        return [$this->inicio->format(DATE_ATOM), $this->fim->modify('+1 day')->format(DATE_ATOM)];
    }

    public function descricao(): string
    {
        return match ($this->frequencia) {
            'diaria' => $this->fim->format('d/m/Y'),
            'semanal' => 'de ' . $this->inicio->format('d/m') . ' a ' . $this->fim->format('d/m/Y'),
            default => self::MESES[(int) $this->inicio->format('n') - 1] . ' de ' . $this->inicio->format('Y'),
        };
    }
}
