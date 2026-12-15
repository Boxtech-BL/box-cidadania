<?php

declare(strict_types=1);

namespace BoxCidadania\Pauta;

use BoxCidadania\Support\Clock;
use BoxCidadania\Votacao\Materias;
use PDO;

/**
 * Pauta do plenário de hoje até 7 dias à frente, por sessão, para a página inicial.
 * Itens retirados ou adiados ficam de fora (o adiado reaparece na sessão para onde foi), e também os
 * itens de procedimento: só entram os tipos de Materias::TIPOS (PL, PEC, PLP, MPV, PDL, PLV).
 */
final class PautaSemana
{
    public function __construct(private PDO $pdo, private Clock $relogio = new Clock())
    {
    }

    /**
     * @return list<array{casa: string, evento_id: string, data_sessao: \DateTimeImmutable, tipo: ?string,
     *                    pauta_divulgada: bool, itens: list<array<string, mixed>>}>
     */
    public function sessoes(int $dias = 7): array
    {
        $inicio = $this->relogio->agora()->setTime(0, 0);
        $fim = $inicio->modify("+{$dias} days");
        $stmt = $this->pdo->prepare('SELECT casa, evento_id, data_sessao, tipo, pauta_divulgada
            FROM sessoes_plenario WHERE NOT cancelada AND data_sessao >= ? AND data_sessao < ?
            ORDER BY data_sessao, casa, evento_id');
        $stmt->execute([$inicio->format('c'), $fim->format('c')]);
        $sessoes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $sessoes[$s['casa'] . '|' . $s['evento_id']] = [
                'casa' => $s['casa'],
                'evento_id' => $s['evento_id'],
                'data_sessao' => (new \DateTimeImmutable($s['data_sessao']))->setTimezone($inicio->getTimezone()),
                'tipo' => $s['tipo'],
                'pauta_divulgada' => (bool) $s['pauta_divulgada'],
                'itens' => [],
            ];
        }
        if ($sessoes === []) {
            return [];
        }

        $stmt = $this->pdo->prepare("SELECT i.casa, i.evento_id, i.ordem, i.regime, i.situacao_item,
                p.id, p.tipo, p.numero, p.ano, p.ementa, p.resumo, p.resumo_revisado_em, p.link,
                (i.situacao_item IN ('novo', 'mantido') AND i.data_sessao > ?) AS aberta
            FROM pauta_itens i JOIN proposicoes p ON p.id = i.proposicao_id
            WHERE i.data_sessao >= ? AND i.data_sessao < ? AND i.situacao_item NOT IN ('retirado', 'adiado')
                AND " . Materias::sql('p.tipo') . "
            ORDER BY i.ordem NULLS LAST, p.id");
        $stmt->execute([$this->relogio->agora()->format('c'), $inicio->format('c'), $fim->format('c')]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $item['aberta'] = $item['aberta'] === true || $item['aberta'] === 't';
            $chave = $item['casa'] . '|' . $item['evento_id'];
            if (isset($sessoes[$chave])) {
                $sessoes[$chave]['itens'][] = $item;
            }
        }
        return array_values($sessoes);
    }

    /** "PL 1001/2026" */
    public static function identificacao(array $item): string
    {
        $texto = (string) $item['tipo'];
        if ($item['numero'] !== null) {
            $texto .= ' ' . $item['numero'] . ($item['ano'] !== null ? '/' . $item['ano'] : '');
        }
        return $texto;
    }
}
