<?php

declare(strict_types=1);

namespace BoxCidadania\Coleta\Senado;

use BoxCidadania\Coleta\ClienteHttp;
use BoxCidadania\Coleta\ErroApi;
use BoxCidadania\Coleta\FonteHistorica;
use BoxCidadania\Coleta\FonteTramitacao;
use BoxCidadania\Tramitacao\Desfecho;
use BoxCidadania\Coleta\Normaliza as N;

/**
 * Dados Abertos do Senado Federal (https://legis.senado.leg.br/dadosabertos, documentação em /docs).
 * As respostas JSON são convertidas de XML: listas de um elemento vêm como objeto (ver Normaliza::lista)
 * e os nomes de campo variam entre serviços, por isso a leitura aceita mais de um caminho.
 */
final class SenadoFonte implements FonteHistorica, FonteTramitacao
{
    public const BASE = 'https://legis.senado.leg.br/dadosabertos';

    public function __construct(private ClienteHttp $http, private string $base = self::BASE)
    {
    }

    public function casa(): string
    {
        return 'senado';
    }

    public function sessoes(\DateTimeImmutable $inicio, \DateTimeImmutable $fim): array
    {
        $sessoes = [];
        for ($dia = $inicio->setTime(0, 0); $dia <= $fim; $dia = $dia->modify('+1 day')) {
            $resposta = $this->http->getJson("{$this->base}/plenario/agenda/dia/{$dia->format('Ymd')}.json");
            foreach (N::lista(N::caminho($resposta, 'AgendaPlenario.Sessoes.Sessao')) as $s) {
                if (!is_array($s)) {
                    continue;
                }
                $casaSessao = N::texto($s['SiglaCasa'] ?? null);
                if ($casaSessao !== null && $casaSessao !== 'SF') {
                    continue; // sessões do Congresso Nacional ficam de fora
                }
                $tipo = N::texto(N::primeiro($s, 'TipoSessao', 'DescricaoTipoSessao', 'NomeTipoSessao')) ?? '';
                if (!self::ehDeliberativa($tipo)) {
                    continue;
                }
                $codigo = N::texto(N::primeiro($s, 'CodigoSessao', 'Codigo'));
                $data = N::dataHora(
                    N::texto(N::primeiro($s, 'DataSessao', 'Data')) ?? $dia->format('Y-m-d'),
                    N::texto(N::primeiro($s, 'HoraInicioSessao', 'HoraSessao', 'Hora')) ?? '14:00',
                );
                if ($codigo === null || $data === null || isset($sessoes[$codigo])) {
                    continue;
                }
                $situacao = N::texto(N::primeiro($s, 'SituacaoSessao', 'DescricaoSituacaoSessao'));
                $cancelada = $situacao !== null && stripos($situacao, 'cancelad') !== false;
                $itens = $cancelada ? [] : $this->itens($s);
                $sessoes[$codigo] = [
                    'evento_id' => $codigo,
                    'data_sessao' => $data,
                    'tipo' => $tipo,
                    'situacao' => $situacao,
                    'cancelada' => $cancelada,
                    'pauta' => $itens === [] ? null : $itens,
                ];
            }
        }
        return array_values($sessoes);
    }

    public static function ehDeliberativa(string $tipo): bool
    {
        return stripos($tipo, 'deliberativa') !== false && !preg_match('/n[aã]o\s+deliberativa/iu', $tipo);
    }

    /** @return list<array<string, mixed>> */
    private function itens(array $sessao): array
    {
        $materias = N::primeiro($sessao, 'Materias.Materia', 'Itens.Item', 'OrdemDoDia.Materias.Materia');
        $itens = [];
        $vistos = [];
        foreach (N::lista($materias) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $id = N::inteiro(N::primeiro($m, 'CodigoMateria', 'IdentificacaoMateria.CodigoMateria', 'Materia.CodigoMateria'));
            if ($id === null || isset($vistos[$id])) {
                continue;
            }
            $vistos[$id] = true;
            $itens[] = [
                'id_externo' => $id,
                'tipo' => N::texto(N::primeiro($m, 'SiglaMateria', 'IdentificacaoMateria.SiglaSubtipoMateria', 'SiglaSubtipoMateria')) ?? '?',
                'numero' => N::inteiro(N::primeiro($m, 'NumeroMateria', 'IdentificacaoMateria.NumeroMateria')),
                'ano' => N::inteiro(N::primeiro($m, 'AnoMateria', 'IdentificacaoMateria.AnoMateria')),
                'ementa' => N::texto(N::primeiro($m, 'Ementa', 'EmentaMateria', 'TextoEmenta', 'DadosBasicosMateria.EmentaMateria')) ?? '',
                'ordem' => N::inteiro(N::primeiro($m, 'SequenciaOrdem', 'NumeroOrdem', 'Ordem')),
                'regime' => N::texto(N::primeiro($m, 'DescricaoTipoTurno', 'Turno', 'Regime')),
                'situacao_fonte' => N::texto(N::primeiro($m, 'SituacaoItem', 'DescricaoSituacaoItem', 'Resultado')),
            ];
        }
        return $itens;
    }

    public function detalhes(int $idExterno): ?array
    {
        $resposta = $this->http->getJson("{$this->base}/materia/{$idExterno}.json", 6 * 3600);
        $m = N::caminho($resposta, 'DetalheMateria.Materia');
        if (!is_array($m)) {
            return null;
        }
        $autores = [];
        foreach (N::lista(N::caminho($m, 'Autoria.Autor')) as $a) {
            if (is_array($a) && ($nome = N::texto($a['NomeAutor'] ?? null))) {
                $autores[] = $nome;
            }
        }
        $assunto = N::texto(N::primeiro($m, 'Assunto.AssuntoEspecifico.Descricao', 'Assunto.AssuntoGeral.Descricao'));
        $situacao = null;
        foreach (N::lista(N::caminho($m, 'SituacaoAtual.Autuacoes.Autuacao')) as $aut) {
            $situacao = N::texto(N::caminho((array) $aut, 'Situacao.DescricaoSituacao')) ?? $situacao;
        }
        return [
            'tipo' => N::texto(N::caminho($m, 'IdentificacaoMateria.SiglaSubtipoMateria')),
            'numero' => N::inteiro(N::caminho($m, 'IdentificacaoMateria.NumeroMateria')),
            'ano' => N::inteiro(N::caminho($m, 'IdentificacaoMateria.AnoMateria')),
            'ementa' => N::texto(N::caminho($m, 'DadosBasicosMateria.EmentaMateria')),
            'autor' => $autores ? $autores[0] . (count($autores) > 1 ? ' e outros' : '') : null,
            'tema' => $assunto,
            'situacao' => $situacao,
            'link' => 'https://www25.senado.leg.br/web/atividade/materias/-/materia/' . $idExterno,
            'link_inteiro_teor' => $this->textoIntegral($idExterno),
        ];
    }

    private function textoIntegral(int $idExterno): ?string
    {
        try {
            $resposta = $this->http->getJson("{$this->base}/materia/textos/{$idExterno}.json", 24 * 3600);
        } catch (ErroApi) {
            return null; // o texto é opcional: a ficha da matéria já tem o link
        }
        foreach (N::lista(N::caminho($resposta, 'TextoMateria.Materia.Textos.Texto')) as $t) {
            if (is_array($t) && ($url = N::texto($t['UrlTexto'] ?? null))) {
                return $url; // o primeiro é o texto inicial
            }
        }
        return null;
    }

    /**
     * Carga histórica: usa o serviço novo /votacao (o /plenario/lista/votacao está marcado como descontinuado).
     * Ele já traz a ementa; os códigos das votações são os mesmos do serviço antigo.
     */
    public function votacoesDoDia(\DateTimeImmutable $dia, callable $interessa): array
    {
        $resposta = $this->http->getJson("{$this->base}/votacao?" . http_build_query([
            'dataInicio' => $dia->format('Y-m-d'),
            'dataFim' => $dia->format('Y-m-d'),
        ]));
        $votacoes = [];
        foreach (N::lista($resposta) as $v) {
            if (!is_array($v)) {
                continue;
            }
            $casaSessao = N::texto($v['casaSessao'] ?? null);
            if ($casaSessao !== null && $casaSessao !== 'SF') {
                continue; // sessões do Congresso Nacional
            }
            $id = N::texto((string) ($v['codigoSessaoVotacao'] ?? ''));
            $materia = N::inteiro($v['codigoMateria'] ?? null);
            if ($id === null || $materia === null) {
                continue;
            }
            $materias = [[
                'id_externo' => $materia,
                'tipo' => N::texto($v['sigla'] ?? null) ?? '?',
                'numero' => N::inteiro($v['numero'] ?? null),
                'ano' => N::inteiro($v['ano'] ?? null),
                'ementa' => N::texto($v['ementa'] ?? null),
            ]];
            if (!$interessa($materias)) {
                continue;
            }
            $secreta = strtoupper((string) ($v['votacaoSecreta'] ?? 'N')) === 'S';
            $votos = [];
            $contagem = ['sim' => 0, 'nao' => 0, 'abstencao' => 0];
            if (!$secreta) {
                foreach (N::lista($v['votos'] ?? []) as $vp) {
                    $cod = is_array($vp) ? N::inteiro($vp['codigoParlamentar'] ?? null) : null;
                    if ($cod === null) {
                        continue;
                    }
                    $valor = N::voto((string) ($vp['siglaVotoParlamentar'] ?? $vp['descricaoVotoParlamentar'] ?? ''));
                    if (isset($contagem[$valor])) {
                        $contagem[$valor]++;
                    }
                    $votos[] = [
                        'parlamentar_id' => $cod,
                        'nome' => N::texto($vp['nomeParlamentar'] ?? null) ?? '?',
                        'partido' => N::texto($vp['siglaPartidoParlamentar'] ?? null),
                        'uf' => N::texto($vp['siglaUFParlamentar'] ?? null),
                        'voto' => $valor,
                    ];
                }
            }
            $resultado = N::texto($v['resultadoVotacao'] ?? null);
            // O serviço novo costuma vir sem os totais: contados pelos votos quando a votação é aberta.
            $total = static fn (string $campo, string $chave): ?int => N::inteiro($v[$campo] ?? null) ?? ($votos ? $contagem[$chave] : null);
            $votacoes[] = [
                'id_externo' => $id,
                'evento_id' => N::texto((string) ($v['codigoSessao'] ?? '')),
                'data' => N::dataHora(N::texto($v['dataSessao'] ?? null)) ?? $dia,
                'descricao' => N::texto($v['descricaoVotacao'] ?? null),
                'resultado' => self::resultado($resultado),
                'secreta' => $secreta,
                'proposicoes' => [$materia],
                'materias' => $materias,
                'votos_sim' => $total('totalVotosSim', 'sim'),
                'votos_nao' => $total('totalVotosNao', 'nao'),
                'abstencoes' => $total('totalVotosAbstencao', 'abstencao'),
                'votos' => $votos,
                'orientacoes' => [],
            ];
        }
        return $votacoes;
    }

    private static function resultado(?string $resultado): ?string
    {
        return match (true) {
            $resultado === null => null,
            strtoupper($resultado) === 'A' || stripos($resultado, 'aprovad') === 0 => 'aprovada',
            strtoupper($resultado) === 'R' || stripos($resultado, 'rejeitad') === 0 => 'rejeitada',
            default => mb_strtolower($resultado),
        };
    }

    public function votacoes(string $eventoId, \DateTimeImmutable $dataSessao, callable $interessa): array
    {
        $resposta = $this->http->getJson("{$this->base}/plenario/lista/votacao/{$dataSessao->format('Ymd')}.json");
        $votacoes = [];
        foreach (N::lista(N::caminho($resposta, 'ListaVotacoes.Votacoes.Votacao')) as $v) {
            if (!is_array($v)) {
                continue;
            }
            $sessao = N::texto($v['CodigoSessao'] ?? null);
            if ($sessao !== null && $sessao !== $eventoId) {
                continue;
            }
            $id = N::texto(N::primeiro($v, 'CodigoSessaoVotacao', 'CodigoVotacao'));
            $materia = N::inteiro(N::primeiro($v, 'CodigoMateria', 'IdentificacaoMateria.CodigoMateria'));
            if ($id === null || $materia === null || !$interessa([$materia])) {
                continue;
            }
            $secreta = strtoupper((string) ($v['Secreta'] ?? 'N')) === 'S';
            $votos = [];
            if (!$secreta) {
                foreach (N::lista(N::primeiro($v, 'Votos.VotoParlamentar', 'Votos.Voto')) as $vp) {
                    if (!is_array($vp)) {
                        continue;
                    }
                    $cod = N::inteiro(N::primeiro($vp, 'CodigoParlamentar', 'IdentificacaoParlamentar.CodigoParlamentar'));
                    if ($cod === null) {
                        continue;
                    }
                    $votos[] = [
                        'parlamentar_id' => $cod,
                        'nome' => N::texto(N::primeiro($vp, 'NomeParlamentar', 'IdentificacaoParlamentar.NomeParlamentar')) ?? '?',
                        'partido' => N::texto(N::primeiro($vp, 'SiglaPartido', 'IdentificacaoParlamentar.SiglaPartidoParlamentar')),
                        'uf' => N::texto(N::primeiro($vp, 'SiglaUF', 'IdentificacaoParlamentar.UfParlamentar')),
                        'voto' => N::voto((string) N::primeiro($vp, 'SiglaVoto', 'Voto', 'DescricaoVoto')),
                    ];
                }
            }
            $resultado = N::texto($v['Resultado'] ?? null);
            $votacoes[] = [
                'id_externo' => $id,
                'evento_id' => $sessao ?? $eventoId,
                'data' => N::dataHora(N::texto($v['DataSessao'] ?? null), N::texto($v['HoraInicio'] ?? null)) ?? $dataSessao,
                'descricao' => N::texto(N::primeiro($v, 'DescricaoVotacao', 'DescricaoObjetivoProcesso')),
                'resultado' => self::resultado($resultado),
                'secreta' => $secreta,
                'proposicoes' => [$materia],
                'votos_sim' => N::inteiro($v['TotalVotosSim'] ?? null),
                'votos_nao' => N::inteiro($v['TotalVotosNao'] ?? null),
                'abstencoes' => N::inteiro($v['TotalVotosAbstencao'] ?? null),
                'votos' => $votos,
                'orientacoes' => [],
            ];
        }
        return $votacoes;
    }

    public function parlamentares(): array
    {
        $resposta = $this->http->getJson("{$this->base}/senador/lista/atual.json", 12 * 3600);
        $lista = [];
        foreach (N::lista(N::caminho($resposta, 'ListaParlamentarEmExercicio.Parlamentares.Parlamentar')) as $p) {
            $id = is_array($p) ? N::caminho($p, 'IdentificacaoParlamentar') : null;
            if (!is_array($id) || !isset($id['CodigoParlamentar'])) {
                continue;
            }
            $lista[] = [
                'id' => (int) $id['CodigoParlamentar'],
                'nome' => N::texto($id['NomeParlamentar'] ?? null) ?? '?',
                'partido' => N::texto($id['SiglaPartidoParlamentar'] ?? null),
                'uf' => N::texto($id['UfParlamentar'] ?? null),
                'nome_civil' => N::texto($id['NomeCompletoParlamentar'] ?? null),
                'foto_url' => self::https(N::texto($id['UrlFotoParlamentar'] ?? null)),
                'email' => N::texto($id['EmailParlamentar'] ?? null),
                'telefone' => self::telefone($id),
                'gabinete' => null, // a lista do Senado não informa o gabinete
                'situacao' => 'Exercício',
                'condicao' => N::texto(N::caminho($p, 'Mandato.DescricaoParticipacao')),
                'pagina_url' => self::https(N::texto($id['UrlPaginaParlamentar'] ?? null)),
                'exercicios' => self::exercicios(N::caminho($p, 'Mandato.Exercicios.Exercicio')),
                'completo' => true,
            ];
        }
        return $lista;
    }

    /** A lista de senadores em exercício já traz o cadastro completo. */
    public function cadastro(int $id): ?array
    {
        return null;
    }

    /** @return list<array{inicio: string, fim: ?string}>|null null quando a fonte não informa */
    private static function exercicios(mixed $exercicios): ?array
    {
        $periodos = [];
        foreach (N::lista($exercicios) as $e) {
            $inicio = is_array($e) ? N::dataHora(N::texto($e['DataInicio'] ?? null)) : null;
            if ($inicio === null) {
                continue;
            }
            $fim = N::dataHora(N::texto($e['DataFim'] ?? null));
            $periodos[] = ['inicio' => $inicio->format('Y-m-d'), 'fim' => $fim?->format('Y-m-d')];
        }
        return $periodos === [] ? null : $periodos;
    }

    private static function telefone(array $identificacao): ?string
    {
        foreach (N::lista(N::caminho($identificacao, 'Telefones.Telefone')) as $t) {
            if (is_array($t) && strtolower((string) ($t['IndicadorFax'] ?? '')) !== 'sim' && ($n = N::texto($t['NumeroTelefone'] ?? null))) {
                return N::telefone($n);
            }
        }
        return null;
    }

    private static function https(?string $url): ?string
    {
        return $url === null ? null : (preg_replace('#^http://#', 'https://', $url) ?? $url);
    }

    /**
     * Usa o serviço novo de processos (/processo), que traz apresentação, se ainda tramita, situação atual e norma gerada.
     * O último andamento só vem no detalhe do processo, que é consultado apenas enquanto a matéria tramita.
     */
    public function tramitacao(int $idExterno, string $tipo, ?int $numero, ?int $ano, bool $comEmendas): ?array
    {
        $lista = $this->http->getJson("{$this->base}/processo?" . http_build_query(['codigoMateria' => $idExterno]), 6 * 3600);
        $p = N::lista($lista)[0] ?? null;
        if (!is_array($p)) {
            return null;
        }
        $tramitando = N::texto($p['tramitando'] ?? null);
        $emTramitacao = $tramitando === null ? null : mb_strtolower($tramitando) === 'sim';
        $situacao = N::texto($p['situacaoAtual'] ?? null);
        $ultima = N::dataHora(N::texto($p['dataSituacaoAtual'] ?? null));

        if ($emTramitacao && ($idProcesso = N::inteiro($p['id'] ?? null)) !== null) {
            $det = $this->http->getJson("{$this->base}/processo/{$idProcesso}", 6 * 3600);
            foreach (N::lista($det['autuacoes'] ?? []) as $autuacao) {
                foreach (N::lista($autuacao['situacoes'] ?? []) as $sit) {
                    $inicio = N::dataHora(N::texto($sit['inicio'] ?? null));
                    if ($inicio !== null && ($ultima === null || $inicio >= $ultima)) {
                        $ultima = $inicio;
                        $situacao = N::texto($sit['descricao'] ?? null) ?? $situacao;
                    }
                }
            }
        }
        $norma = N::texto($p['normaGerada'] ?? null);
        $desfecho = Desfecho::deSituacao($tipo, $situacao);
        if ($desfecho === null && $norma !== null) {
            $desfecho = Desfecho::deSituacao($tipo, 'transformada em norma juridica');
        }

        $emendas = null;
        if ($comEmendas) {
            $emendas = count(N::lista($this->http->getJson("{$this->base}/processo/emenda?" . http_build_query(['codigoMateria' => $idExterno]), 24 * 3600)));
        }
        return [
            'data_apresentacao' => N::dataHora(N::texto($p['dataApresentacao'] ?? null))?->format('Y-m-d'),
            'ultima_movimentacao_em' => $ultima,
            // O Senado escreve a situação em maiúsculas: "AGUARDANDO DESIGNAÇÃO DO RELATOR" vira "Aguardando designação do relator".
            'situacao' => $situacao !== null && mb_strtoupper($situacao) === $situacao
                ? mb_strtoupper(mb_substr($situacao, 0, 1)) . mb_strtolower(mb_substr($situacao, 1)) : $situacao,
            'em_tramitacao' => $emTramitacao,
            'fora_da_casa' => Desfecho::foraDaCasa($situacao, 'senado')
                || in_array($desfecho, ['aguardando_sancao', 'aguardando_promulgacao', 'veto_em_analise'], true),
            'desfecho' => $desfecho,
            'norma_gerada' => $norma,
            'emendas' => $emendas,
            'aprovacao_plenario' => str_starts_with(strtoupper((string) N::texto($p['siglaTipoDeliberacao'] ?? null)), 'APROVAD')
                ? N::texto($p['dataDeliberacao'] ?? null) : null,
        ];
    }

    public function vetos(int $ano): array
    {
        $vetos = [];
        $lista = $this->http->getJson("{$this->base}/processo?" . http_build_query(['sigla' => 'VET', 'ano' => $ano]), 12 * 3600);
        foreach (N::lista($lista) as $v) {
            $id = N::inteiro($v['id'] ?? null);
            $ementa = N::texto($v['ementa'] ?? null);
            if ($id === null || $ementa === null) {
                continue;
            }
            $vetos[] = [
                'id' => $id,
                'identificacao' => N::texto($v['identificacao'] ?? null) ?? "VET ?/{$ano}",
                'total' => preg_match('/^\s*veto (total|integral)/iu', $ementa) === 1,
                'ementa' => $ementa,
                'data_apresentacao' => N::texto($v['dataApresentacao'] ?? null),
                'data_deliberacao' => N::texto($v['dataDeliberacao'] ?? null),
                'deliberacao' => Desfecho::deliberacaoVeto(N::texto($v['siglaTipoDeliberacao'] ?? null)),
                'alvo' => Desfecho::alvoDoVeto($ementa),
                'norma_gerada' => N::texto($v['normaGerada'] ?? null),
            ];
        }
        return $vetos;
    }
}
