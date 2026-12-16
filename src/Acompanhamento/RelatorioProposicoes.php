<?php

declare(strict_types=1);

namespace BoxCidadania\Acompanhamento;

use BoxCidadania\Pauta\PautaSemana;
use BoxCidadania\Support\Clock;
use BoxCidadania\Tramitacao\Desfecho;
use BoxCidadania\Votacao\VotacaoService;
use PDO;

/**
 * Parte do relatório por e-mail sobre as proposições que o usuário acompanha.
 *
 * Para cada uma: a situação atual (tramitação, desfecho, próxima sessão com ela na pauta), as novidades do
 * período (inclusão ou retirada da pauta, votações no plenário, movimentação na tramitação, vetos) e a
 * consulta do app. O resultado da consulta segue a regra da ficha: só aparece depois que o usuário votou
 * (a votação no app continua aberta mesmo depois da sessão); antes disso o e-mail só convida a votar.
 *
 * A tramitação vem da tarefa 'tramitacao' da coleta (src/Tramitacao/ColetorTramitacao.php), que guarda a
 * situação e a data do último andamento, sem o histórico: a novidade é "houve movimentação em tal dia".
 */
final class RelatorioProposicoes
{
    private const CASAS = ['camara' => 'Câmara', 'senado' => 'Senado'];
    private const DELIBERACAO_VETO = [
        'mantido' => 'mantido', 'derrubado' => 'derrubado', 'derrubado_parcial' => 'derrubado em parte', 'prejudicado' => 'declarado prejudicado',
    ];

    public function __construct(
        private PDO $pdo,
        private VotacaoService $votacao,
        private string $urlBase,
        private Clock $relogio = new Clock(),
    ) {
    }

    /**
     * @param array<string, mixed> $usuario linha de usuarios (id e uf)
     * @return list<array<string, mixed>>
     */
    public function montar(array $usuario, Periodo $periodo): array
    {
        $stmt = $this->pdo->prepare('SELECT proposicao_id FROM acompanhamentos_proposicoes WHERE usuario_id = ? ORDER BY criado_em, proposicao_id');
        $stmt->execute([(int) $usuario['id']]);
        $itens = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            $item = $this->daProposicao($usuario, (int) $pid, $periodo);
            if ($item !== null) {
                $itens[] = $item;
            }
        }
        return $itens;
    }

    /** @return array<string, mixed>|null */
    public function daProposicao(array $usuario, int $proposicaoId, Periodo $periodo): ?array
    {
        $p = $this->votacao->ficha($proposicaoId);
        if ($p === null) {
            return null;
        }
        [$de, $ate] = $periodo->limites();
        $novidades = [];

        // Pauta do plenário: inclusão vista no período; retirada ou adiamento numa sessão do período.
        $stmt = $this->pdo->prepare("SELECT data_sessao, situacao_item, visto_primeiro_em FROM pauta_itens
            WHERE proposicao_id = :id AND ((visto_primeiro_em >= :de AND visto_primeiro_em < :ate)
                OR (situacao_item IN ('retirado', 'adiado') AND data_sessao >= :de AND data_sessao < :ate))");
        $stmt->execute(['id' => $proposicaoId, 'de' => $de, 'ate' => $ate]);
        $ini = new \DateTimeImmutable($de);
        $fim = new \DateTimeImmutable($ate);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $i) {
            $visto = new \DateTimeImmutable((string) $i['visto_primeiro_em']);
            if ($visto >= $ini && $visto < $fim) {
                $novidades[] = [$i['visto_primeiro_em'], 'incluída na pauta do plenário da sessão de ' . self::diaHora($i['data_sessao']) . '.'];
            }
            if ($i['situacao_item'] === 'retirado') {
                $novidades[] = [$i['data_sessao'], 'retirada da pauta da sessão de ' . self::dia($i['data_sessao']) . '.'];
            } elseif ($i['situacao_item'] === 'adiado') {
                $novidades[] = [$i['data_sessao'], 'votação adiada na sessão de ' . self::dia($i['data_sessao']) . '.'];
            }
        }

        // Votações no plenário.
        $todas = $this->votacao->votacoesOficiais($proposicaoId);
        foreach (array_reverse($todas) as $v) {
            $quando = new \DateTimeImmutable((string) $v['data']);
            if ($quando >= $ini && $quando < $fim) {
                $novidades[] = [$v['data'], self::textoVotacao($v)];
            }
        }

        // Tramitação: só a data do último andamento é conhecida.
        if ($p['ultima_movimentacao_em'] !== null) {
            $quando = new \DateTimeImmutable((string) $p['ultima_movimentacao_em']);
            if ($quando >= $ini && $quando < $fim) {
                $novidades[] = [$p['ultima_movimentacao_em'], 'movimentação na tramitação'
                    . ($p['situacao_tramitacao'] ? ' (situação: ' . self::resumir((string) $p['situacao_tramitacao'], 100) . ').' : '.')];
            }
        }

        // Vetos: apresentação e análise pelo Congresso.
        $stmt = $this->pdo->prepare('SELECT identificacao, total, data_apresentacao, data_deliberacao, deliberacao FROM vetos
            WHERE proposicao_id = ? ORDER BY data_apresentacao NULLS LAST, id');
        $stmt->execute([$proposicaoId]);
        $diaIni = $periodo->inicio->format('Y-m-d');
        $diaFim = $periodo->fim->format('Y-m-d');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $veto) {
            $nome = ($veto['total'] ? 'veto total' : 'veto parcial') . ' (' . $veto['identificacao'] . ')';
            if ($veto['data_apresentacao'] !== null && $veto['data_apresentacao'] >= $diaIni && $veto['data_apresentacao'] <= $diaFim) {
                $novidades[] = [$veto['data_apresentacao'], 'o Presidente da República enviou o ' . $nome . ' ao Congresso.'];
            }
            if ($veto['data_deliberacao'] !== null && $veto['data_deliberacao'] >= $diaIni && $veto['data_deliberacao'] <= $diaFim) {
                $novidades[] = [$veto['data_deliberacao'], 'o Congresso analisou o ' . $nome . ': '
                    . (self::DELIBERACAO_VETO[$veto['deliberacao']] ?? 'resultado ainda não informado') . '.'];
            }
        }
        usort($novidades, static fn ($a, $b) => strcmp(self::ordem($a[0]), self::ordem($b[0])));

        // Próxima sessão com a proposição na pauta.
        $proxima = null;
        $agora = $this->relogio->agora();
        foreach ($p['pauta'] as $i) {
            if (in_array($i['situacao_item'], ['novo', 'mantido'], true) && new \DateTimeImmutable((string) $i['data_sessao']) > $agora
                && ($proxima === null || $i['data_sessao'] < $proxima)) {
                $proxima = $i['data_sessao'];
            }
        }

        return [
            'proposicao' => $p,
            'novidades' => $novidades,
            'proxima_sessao' => $proxima,
            'consulta' => $this->consulta($usuario, $p, $todas, $de, $ate),
        ];
    }

    /** @return array<string, mixed> */
    private function consulta(array $usuario, array $p, array $votacoes, string $de, string $ate): array
    {
        $meuVoto = $this->votacao->votoDe((int) $usuario['id'], (int) $p['id']);
        // Mesma regra da ficha: o resultado só aparece depois do voto do usuário.
        if ($meuVoto === null) {
            return ['visivel' => false, 'meu_voto' => null];
        }
        $pais = $this->votacao->resultado((int) $p['id']);
        $recortes = ['Brasil' => $pais];
        if (!empty($usuario['uf'])) {
            $recortes[(string) $usuario['uf']] = $this->votacao->resultado((int) $p['id'], (string) $usuario['uf']);
        }
        $novos = null;
        if ($pais['suficiente']) {
            $stmt = $this->pdo->prepare('SELECT count(*) FROM votos_cidadania WHERE proposicao_id = ? AND criado_em >= ? AND criado_em < ?');
            $stmt->execute([(int) $p['id'], $de, $ate]);
            $novos = (int) $stmt->fetchColumn();
        }
        $principal = VotacaoService::votacaoPrincipal($votacoes);
        // Passada a sessão, a comparação com o plenário usa só quem votou antes dela, sem saber o resultado real.
        $base = $p['aberta'] ? $pais : $this->votacao->resultado((int) $p['id'], null, null, false);
        return [
            'visivel' => true,
            'meu_voto' => $meuVoto,
            'aberta' => $p['aberta'],
            'recortes' => $recortes,
            'novos' => $novos,
            'resultado_real' => $principal['resultado'] ?? null,
            'comparacao' => $principal ? VotacaoService::comparar($base, $principal['resultado']) : null,
        ];
    }

    /** @param list<array<string, mixed>> $itens */
    public static function temNovidade(array $itens): bool
    {
        foreach ($itens as $item) {
            if ($item['novidades'] !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Linhas do bloco "Proposições que você acompanha" (texto puro).
     * @param list<array<string, mixed>> $itens
     * @return list<string>
     */
    public function linhas(array $itens, Periodo $periodo): array
    {
        $linha = str_repeat('=', 60);
        $t = ['', $linha, 'PROPOSIÇÕES QUE VOCÊ ACOMPANHA', $linha];
        foreach ($itens as $item) {
            $p = $item['proposicao'];
            $t[] = '';
            $t[] = PautaSemana::identificacao($p) . ' (' . (self::CASAS[$p['casa']] ?? $p['casa']) . ') - ' . self::resumir((string) $p['ementa'], 180);
            $t[] = '  ' . $this->urlBase . '/proposicao?id=' . (int) $p['id'];

            $situacao = [];
            if ($p['desfecho'] !== null && isset(Desfecho::NOMES[$p['desfecho']])) {
                $situacao[] = Desfecho::NOMES[$p['desfecho']] . ($p['norma_gerada'] ? ' - ' . $p['norma_gerada'] : '');
            } elseif ($p['fora_da_casa']) {
                $situacao[] = 'Saiu ' . ($p['casa'] === 'senado' ? 'do Senado' : 'da Câmara') . ' e seguiu na outra Casa ou no Congresso';
            } elseif ($p['situacao_tramitacao']) {
                $situacao[] = self::resumir((string) $p['situacao_tramitacao'], 120);
            }
            if ($p['ultima_movimentacao_em'] !== null) {
                $situacao[] = 'última movimentação em ' . self::dia($p['ultima_movimentacao_em'], 'd/m/Y');
            }
            if ($situacao !== []) {
                $t[] = '  Situação: ' . implode('; ', $situacao) . '.';
            }
            if ($item['proxima_sessao'] !== null) {
                $t[] = '  Na pauta do plenário da sessão de ' . self::diaHora($item['proxima_sessao']) . '.';
            }

            if ($item['novidades'] === []) {
                $t[] = '  Sem novidades ' . ($periodo->frequencia === 'diaria' ? 'no dia.' : 'no período.');
            } else {
                $t[] = '  Novidades:';
                foreach ($item['novidades'] as [$quando, $texto]) {
                    $t[] = '  - ' . self::dia($quando) . ': ' . $texto;
                }
            }
            foreach ($this->linhasConsulta($item['consulta'], $p) as $l) {
                $t[] = '  ' . $l;
            }
        }
        return $t;
    }

    /** @return list<string> */
    private function linhasConsulta(array $c, array $p): array
    {
        if (!$c['visivel']) {
            return ['Consulta do app: você ainda não votou. O resultado aparece depois do seu voto.',
                'Votar: ' . $this->urlBase . '/proposicao?id=' . (int) $p['id'] . '#votar'];
        }
        $l = ['Consulta do app: seu voto foi ' . mb_strtolower(VotacaoService::VOTOS[$c['meu_voto']]) . '.'];
        foreach ($c['recortes'] as $nome => $r) {
            $l[] = $nome . ': ' . ($r['suficiente']
                ? VotacaoService::percentual($r['a_favor'], $r['total']) . ' a favor, ' . VotacaoService::percentual($r['contra'], $r['total'])
                    . ' contra, ' . VotacaoService::percentual($r['abstencao'], $r['total']) . ' abstenção ('
                    . number_format((int) $r['total'], 0, ',', '.') . ' participantes).'
                : 'menos de ' . $this->votacao->minimo() . ' participantes, resultado ainda não divulgado.');
        }
        if ($c['novos']) {
            $l[] = number_format((int) $c['novos'], 0, ',', '.') . ($c['novos'] === 1 ? ' voto novo' : ' votos novos') . ' no período.';
        }
        if ($c['comparacao'] !== null) {
            $l[] = 'A maioria do app' . ($c['aberta'] ? '' : ' (votos de antes da sessão)') . ' foi ' . mb_strtolower(VotacaoService::VOTOS[$c['comparacao']['maioria']]) . ' e o plenário '
                . ($c['resultado_real'] === 'aprovada' ? 'aprovou' : 'rejeitou') . ': '
                . ($c['comparacao']['concorda'] ? 'mesmo resultado.' : 'resultado oposto ao da consulta.');
        }
        return $l;
    }

    private static function textoVotacao(array $v): string
    {
        $t = 'votação no plenário' . ($v['descricao'] ? ' (' . self::resumir((string) $v['descricao'], 90) . ')' : '') . ': ';
        $t .= match ($v['resultado']) {
            'aprovada' => 'aprovada',
            'rejeitada' => 'rejeitada',
            null, '' => 'resultado ainda não informado',
            default => (string) $v['resultado'],
        };
        if ($v['nominal'] && $v['votos_sim'] !== null) {
            $t .= ' - Sim ' . (int) $v['votos_sim'] . ', Não ' . (int) $v['votos_nao']
                . ($v['abstencoes'] !== null ? ', Abstenção ' . (int) $v['abstencoes'] : '');
        } elseif ($v['secreta']) {
            $t .= ' (votação secreta)';
        } elseif (!$v['nominal']) {
            $t .= ' (votação simbólica, sem registro do voto de cada parlamentar)';
        }
        return $t . '.';
    }

    /** Chave de ordenação: data e hora no fuso do app (aceita DATE e TIMESTAMPTZ). */
    private static function ordem(string $quando): string
    {
        return self::local($quando)->format('Y-m-d H:i:s');
    }

    private static function local(string $quando): \DateTimeImmutable
    {
        $fuso = new \DateTimeZone(date_default_timezone_get());
        return strlen($quando) === 10
            ? new \DateTimeImmutable($quando, $fuso)
            : (new \DateTimeImmutable($quando))->setTimezone($fuso);
    }

    private static function dia(mixed $quando, string $formato = 'd/m'): string
    {
        return self::local((string) $quando)->format($formato);
    }

    private static function diaHora(mixed $quando): string
    {
        return self::local((string) $quando)->format('d/m \à\s H\hi');
    }

    private static function resumir(string $texto, int $max): string
    {
        $texto = trim((string) preg_replace('/\s+/', ' ', $texto));
        return mb_strlen($texto) > $max ? rtrim(mb_substr($texto, 0, $max - 1)) . '…' : $texto;
    }
}
