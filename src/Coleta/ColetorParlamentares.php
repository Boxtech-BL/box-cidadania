<?php

declare(strict_types=1);

namespace BoxCidadania\Coleta;

use BoxCidadania\Support\Transacao;
use PDO;

/** Carrega os deputados e senadores em exercício (dados iniciais e atualização semanal). */
final class ColetorParlamentares
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<string, int> */
    public function coletar(Fonte $fonte): array
    {
        $casa = $fonte->casa();
        $lista = $fonte->parlamentares();
        $atual = $this->pdo->prepare('SELECT count(*) FROM parlamentares WHERE casa = ? AND em_exercicio');
        $atual->execute([$casa]);
        $emExercicio = (int) $atual->fetchColumn();
        // Proteção contra resposta incompleta da API: não tira do exercício metade da casa de uma vez.
        if ($lista === [] || ($emExercicio > 0 && count($lista) < $emExercicio / 2)) {
            throw new ErroApi("Lista de parlamentares da {$casa} incompleta: " . count($lista) . " (havia {$emExercicio}).");
        }
        Transacao::executar($this->pdo, function () use ($casa, $lista) {
            foreach ($lista as $p) {
                self::gravar($this->pdo, $casa, $p, true);
                self::gravarCadastro($this->pdo, $casa, (int) $p['id'], $p);
            }
            $ids = '{' . implode(',', array_map(fn ($p) => (int) $p['id'], $lista)) . '}';
            $this->pdo->prepare('UPDATE parlamentares SET em_exercicio = FALSE, atualizado_em = now()
                WHERE casa = ? AND em_exercicio AND NOT (id = ANY (?::bigint[]))')->execute([$casa, $ids]);
        });
        return ['em_exercicio' => count($lista)];
    }

    /**
     * Insere ou atualiza um parlamentar. Pelos votos (emExercicio = false) só atualiza nome, partido e UF,
     * sem mudar se está em exercício.
     * @param array{id: int, nome: string, partido: ?string, uf: ?string} $p
     */
    public static function gravar(PDO $pdo, string $casa, array $p, bool $emExercicio): void
    {
        $uf = self::uf($pdo, $p['uf']);
        $sql = 'INSERT INTO parlamentares (id, casa, nome, partido, uf, em_exercicio, atualizado_em) VALUES (?, ?, ?, ?, ?, ?, now())
            ON CONFLICT (casa, id) DO UPDATE SET nome = EXCLUDED.nome, partido = COALESCE(EXCLUDED.partido, parlamentares.partido),
                uf = COALESCE(EXCLUDED.uf, parlamentares.uf), atualizado_em = now()'
            . ($emExercicio ? ', em_exercicio = TRUE' : '');
        // Quem aparece só pelos votos entra fora do exercício (ex.: quem já saiu do mandato); a lista
        // semanal de parlamentares em exercício é que marca quem está no mandato.
        $pdo->prepare($sql)->execute([$p['id'], $casa, $p['nome'], $p['partido'], $uf, $emExercicio ? 'true' : 'false']);
    }

    /**
     * Carga histórica: insere de uma vez os parlamentares que ainda não existem, fora do exercício,
     * sem mexer nos que já existem (o partido de um voto antigo não pode trocar o partido atual).
     * @param list<array{id: int, nome: string, partido: ?string, uf: ?string}> $lista
     */
    public static function inserirFaltantes(PDO $pdo, string $casa, array $lista): void
    {
        foreach (array_chunk($lista, 200) as $lote) {
            $valores = [];
            $params = [];
            foreach ($lote as $p) {
                $valores[] = '(?, ?, ?, ?, ?, FALSE, now())';
                array_push($params, $p['id'], $casa, $p['nome'], $p['partido'], self::uf($pdo, $p['uf']));
            }
            $pdo->prepare('INSERT INTO parlamentares (id, casa, nome, partido, uf, em_exercicio, atualizado_em) VALUES '
                . implode(', ', $valores) . ' ON CONFLICT (casa, id) DO NOTHING')->execute($params);
        }
    }

    private static function uf(PDO $pdo, ?string $uf): ?string
    {
        static $ufs = null;
        $ufs ??= array_flip($pdo->query('SELECT sigla FROM ufs')->fetchAll(PDO::FETCH_COLUMN));
        return $uf !== null && isset($ufs[strtoupper($uf)]) ? strtoupper($uf) : null;
    }

    public const CAMPOS_CADASTRO = ['nome_civil', 'foto_url', 'email', 'telefone', 'gabinete', 'situacao', 'condicao', 'pagina_url'];

    /**
     * Grava os dados cadastrais que vieram (campo ausente ou nulo mantém o valor anterior) e, se vierem,
     * os períodos em exercício. Com 'completo' => true marca o cadastro como atualizado.
     * @param array<string, mixed> $c ver Fonte (Cadastro)
     */
    public static function gravarCadastro(PDO $pdo, string $casa, int $id, array $c): void
    {
        $sets = [];
        $valores = [];
        foreach (self::CAMPOS_CADASTRO as $campo) {
            if (isset($c[$campo]) && is_string($c[$campo]) && $c[$campo] !== '') {
                $sets[] = "{$campo} = ?";
                $valores[] = mb_substr($c[$campo], 0, 500);
            }
        }
        if (!empty($c['completo'])) {
            $sets[] = 'cadastro_atualizado_em = now()';
        }
        if ($sets !== []) {
            $valores[] = $casa;
            $valores[] = $id;
            $pdo->prepare('UPDATE parlamentares SET ' . implode(', ', $sets) . ' WHERE casa = ? AND id = ?')->execute($valores);
        }
        if (isset($c['exercicios']) && is_array($c['exercicios'])) {
            $pdo->prepare('DELETE FROM parlamentares_exercicios WHERE casa = ? AND parlamentar_id = ?')->execute([$casa, $id]);
            $ins = $pdo->prepare('INSERT INTO parlamentares_exercicios (casa, parlamentar_id, inicio, fim) VALUES (?, ?, ?, ?)
                ON CONFLICT (casa, parlamentar_id, inicio) DO UPDATE SET fim = EXCLUDED.fim');
            foreach ($c['exercicios'] as $e) {
                $ins->execute([$casa, $id, $e['inicio'], $e['fim'] ?? null]);
            }
        }
    }
}
