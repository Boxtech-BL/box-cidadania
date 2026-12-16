<?php

declare(strict_types=1);

namespace BoxCidadania\Acompanhamento;

use BoxCidadania\Support\Clock;
use BoxCidadania\Support\Pseudonimo;
use BoxCidadania\Votacao\Materias;
use BoxCidadania\Votacao\VotacaoService;
use PDO;

/**
 * Quem e o que o usuário acompanha (parlamentares e proposições) e com que frequência recebe o relatório.
 * A assinatura nasce no primeiro parlamentar ou proposição escolhidos (semanal por padrão) e some no descadastro.
 */
final class Acompanhamento
{
    public const MAXIMO = 10;
    public const MAXIMO_PROPOSICOES = 20;

    public function __construct(private PDO $pdo, private Pseudonimo $pseudonimo, private Clock $relogio = new Clock())
    {
    }

    /** @return array<string, mixed>|null */
    public function assinatura(int $usuarioId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM acompanhamento_assinaturas WHERE usuario_id = ?');
        $stmt->execute([$usuarioId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return list<array<string, mixed>> parlamentares acompanhados, em ordem alfabética */
    public function lista(int $usuarioId): array
    {
        $stmt = $this->pdo->prepare('SELECT p.id, p.casa, p.nome, p.partido, p.uf, p.em_exercicio, p.foto_url
            FROM acompanhamentos a JOIN parlamentares p ON p.casa = a.casa AND p.id = a.parlamentar_id
            WHERE a.usuario_id = ?');
        $stmt->execute([$usuarioId]);
        $lista = $stmt->fetchAll(PDO::FETCH_ASSOC);
        usort($lista, static fn ($a, $b) => strcmp(VotacaoService::chaveOrdem($a['nome']), VotacaoService::chaveOrdem($b['nome'])));
        return $lista;
    }

    public function acompanha(int $usuarioId, string $casa, int $id): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM acompanhamentos WHERE usuario_id = ? AND casa = ? AND parlamentar_id = ?');
        $stmt->execute([$usuarioId, $casa, $id]);
        return (bool) $stmt->fetchColumn();
    }

    /** @throws \DomainException com a mensagem para o usuário */
    public function adicionar(int $usuarioId, string $casa, int $id): void
    {
        $existe = $this->pdo->prepare('SELECT 1 FROM parlamentares WHERE casa = ? AND id = ?');
        $existe->execute([$casa, $id]);
        if (!$existe->fetchColumn()) {
            throw new \DomainException('Parlamentar não encontrado.');
        }
        if ($this->acompanha($usuarioId, $casa, $id)) {
            return;
        }
        if (count($this->lista($usuarioId)) >= self::MAXIMO) {
            throw new \DomainException('Você já acompanha ' . self::MAXIMO . ' parlamentares, o máximo. Remova um para incluir outro.');
        }
        $agora = $this->garantirAssinatura($usuarioId);
        $this->pdo->prepare('INSERT INTO acompanhamentos (usuario_id, casa, parlamentar_id, criado_em) VALUES (?, ?, ?, ?)
            ON CONFLICT DO NOTHING')->execute([$usuarioId, $casa, $id, $agora]);
    }

    /** @return string o horário usado */
    private function garantirAssinatura(int $usuarioId): string
    {
        $agora = $this->relogio->agora()->format(DATE_ATOM);
        $this->pdo->prepare('INSERT INTO acompanhamento_assinaturas (usuario_id, criado_em, atualizado_em) VALUES (?, ?, ?)
            ON CONFLICT (usuario_id) DO NOTHING')->execute([$usuarioId, $agora, $agora]);
        return $agora;
    }

    /** @return list<array<string, mixed>> proposições acompanhadas, na ordem em que foram escolhidas */
    public function listaProposicoes(int $usuarioId): array
    {
        $stmt = $this->pdo->prepare('SELECT p.id, p.casa, p.tipo, p.numero, p.ano, p.ementa, p.situacao_tramitacao, p.desfecho
            FROM acompanhamentos_proposicoes a JOIN proposicoes p ON p.id = a.proposicao_id
            WHERE a.usuario_id = ? ORDER BY a.criado_em, p.id');
        $stmt->execute([$usuarioId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function acompanhaProposicao(int $usuarioId, int $proposicaoId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM acompanhamentos_proposicoes WHERE usuario_id = ? AND proposicao_id = ?');
        $stmt->execute([$usuarioId, $proposicaoId]);
        return (bool) $stmt->fetchColumn();
    }

    /** @throws \DomainException com a mensagem para o usuário */
    public function adicionarProposicao(int $usuarioId, int $proposicaoId): void
    {
        $existe = $this->pdo->prepare('SELECT 1 FROM proposicoes WHERE id = ? AND ' . Materias::sql('tipo'));
        $existe->execute([$proposicaoId]);
        if (!$existe->fetchColumn()) {
            throw new \DomainException('Proposição não encontrada.');
        }
        if ($this->acompanhaProposicao($usuarioId, $proposicaoId)) {
            return;
        }
        if (count($this->listaProposicoes($usuarioId)) >= self::MAXIMO_PROPOSICOES) {
            throw new \DomainException('Você já acompanha ' . self::MAXIMO_PROPOSICOES . ' proposições, o máximo. Remova uma para incluir outra.');
        }
        $agora = $this->garantirAssinatura($usuarioId);
        $this->pdo->prepare('INSERT INTO acompanhamentos_proposicoes (usuario_id, proposicao_id, criado_em) VALUES (?, ?, ?)
            ON CONFLICT DO NOTHING')->execute([$usuarioId, $proposicaoId, $agora]);
    }

    public function removerProposicao(int $usuarioId, int $proposicaoId): void
    {
        $this->pdo->prepare('DELETE FROM acompanhamentos_proposicoes WHERE usuario_id = ? AND proposicao_id = ?')
            ->execute([$usuarioId, $proposicaoId]);
    }

    public function remover(int $usuarioId, string $casa, int $id): void
    {
        $this->pdo->prepare('DELETE FROM acompanhamentos WHERE usuario_id = ? AND casa = ? AND parlamentar_id = ?')
            ->execute([$usuarioId, $casa, $id]);
    }

    public function definirFrequencia(int $usuarioId, string $frequencia): void
    {
        if (!isset(Periodo::FREQUENCIAS[$frequencia])) {
            throw new \DomainException('Escolha diária, semanal ou mensal.');
        }
        $agora = $this->relogio->agora()->format(DATE_ATOM);
        $this->pdo->prepare('INSERT INTO acompanhamento_assinaturas (usuario_id, frequencia, criado_em, atualizado_em) VALUES (?, ?, ?, ?)
            ON CONFLICT (usuario_id) DO UPDATE SET frequencia = EXCLUDED.frequencia, atualizado_em = EXCLUDED.atualizado_em')
            ->execute([$usuarioId, $frequencia, $agora, $agora]);
    }

    public function pausar(int $usuarioId): void
    {
        $this->pdo->prepare('UPDATE acompanhamento_assinaturas SET pausado_em = COALESCE(pausado_em, ?), atualizado_em = ? WHERE usuario_id = ?')
            ->execute([$this->relogio->agora()->format(DATE_ATOM), $this->relogio->agora()->format(DATE_ATOM), $usuarioId]);
    }

    /** Ao retomar, o próximo relatório é o do próximo período que terminar (sem mandar o que ficou para trás). */
    public function retomar(int $usuarioId): void
    {
        $a = $this->assinatura($usuarioId);
        if ($a === null) {
            return;
        }
        $fim = Periodo::ultimoConcluido((string) $a['frequencia'], $this->relogio->agora())->fim->format('Y-m-d');
        $this->pdo->prepare('UPDATE acompanhamento_assinaturas SET pausado_em = NULL, falhas_seguidas = 0,
            ultimo_periodo_fim = GREATEST(COALESCE(ultimo_periodo_fim, ?::date), ?::date), atualizado_em = ? WHERE usuario_id = ?')
            ->execute([$fim, $fim, $this->relogio->agora()->format(DATE_ATOM), $usuarioId]);
    }

    /** Para de enviar e esquece as listas de parlamentares e de proposições. */
    public function descadastrar(int $usuarioId): void
    {
        $this->pdo->prepare('DELETE FROM acompanhamento_assinaturas WHERE usuario_id = ?')->execute([$usuarioId]);
    }

    public function tokenDescadastro(int $usuarioId): string
    {
        return $this->pseudonimo->descadastro($usuarioId);
    }

    public function tokenValido(int $usuarioId, string $token): bool
    {
        return $usuarioId > 0 && hash_equals($this->pseudonimo->descadastro($usuarioId), $token);
    }

    /**
     * Parlamentares em exercício para escolher: por nome (sem diferenciar acentos, em todo o país) ou por estado.
     * @return list<array<string, mixed>>
     */
    public function buscarParlamentares(string $uf, string $nome): array
    {
        $nome = trim($nome);
        $sql = 'SELECT id, casa, nome, partido, uf, foto_url FROM parlamentares WHERE em_exercicio';
        $params = [];
        if ($nome !== '') {
            $sql .= " AND translate(lower(nome), 'áàâãäéêèëíîìïóôõòöúûùüçñ', 'aaaaaeeeeiiiiooooouuuucn') LIKE ?";
            $params[] = '%' . VotacaoService::chaveOrdem(str_replace(['%', '_'], '', $nome)) . '%';
        } elseif (preg_match('/^[A-Z]{2}$/', $uf)) {
            $sql .= ' AND uf = ?';
            $params[] = $uf;
        } else {
            return [];
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 100');
        $stmt->execute($params);
        $lista = $stmt->fetchAll(PDO::FETCH_ASSOC);
        usort($lista, static fn ($a, $b) => [$a['casa'] === 'camara', VotacaoService::chaveOrdem($a['nome'])]
            <=> [$b['casa'] === 'camara', VotacaoService::chaveOrdem($b['nome'])]);
        return $lista;
    }
}
