<?php

declare(strict_types=1);

namespace BoxCidadania;

use BoxCidadania\Acompanhamento\Acompanhamento;
use BoxCidadania\Acompanhamento\EnvioRelatorios;
use BoxCidadania\Acompanhamento\Relatorio;
use BoxCidadania\Acompanhamento\RelatorioProposicoes;
use BoxCidadania\Auth\AuthService;
use BoxCidadania\Auth\LimiteTaxa;
use BoxCidadania\Coleta\Camara\CamaraFonte;
use BoxCidadania\Coleta\ClienteHttpCurl;
use BoxCidadania\Coleta\Senado\SenadoFonte;
use BoxCidadania\Http\AcompanhamentoController;
use BoxCidadania\Http\AuthController;
use BoxCidadania\Estatisticas\ConsultaEstatisticas;
use BoxCidadania\Http\CronController;
use BoxCidadania\Http\EstatisticasController;
use BoxCidadania\Http\ParlamentaresController;
use BoxCidadania\Http\TelegramController;
use BoxCidadania\Http\Request;
use BoxCidadania\Http\Response;
use BoxCidadania\Http\Router;
use BoxCidadania\Http\Sessao;
use BoxCidadania\Http\View;
use BoxCidadania\Http\VotacaoController;
use BoxCidadania\Parlamentares\FotoParlamentar;
use BoxCidadania\Parlamentares\Parlamentares;
use BoxCidadania\Parlamentares\PerfilParlamentar;
use BoxCidadania\Parlamentares\VotacoesDoDia;
use BoxCidadania\Pauta\PautaSemana;
use BoxCidadania\Votacao\VotacaoService;
use BoxCidadania\Mail\LogMailer;
use BoxCidadania\Mail\Mailer;
use BoxCidadania\Mail\SmtpMailer;
use BoxCidadania\Support\Cifra;
use BoxCidadania\Support\Clock;
use BoxCidadania\Support\Env;
use BoxCidadania\Support\Pseudonimo;
use BoxCidadania\Telegram\CanalTelegram;
use PDO;

require_once __DIR__ . '/Http/funcoes.php';

/** Monta os serviços a partir do .env e atende a requisição. */
final class App
{
    public readonly AuthService $auth;
    public readonly Router $router;
    public readonly VotacaoService $votacao;
    public readonly string $prefixo;

    public function __construct(
        public readonly PDO $pdo,
        public readonly Sessao $sessao,
        public readonly Mailer $mailer,
        Clock $relogio = new Clock(),
        ?\Closure $fontesColeta = null,
        ?\Closure $fabricaTelegram = null,
    ) {
        $urlBase = rtrim(Env::get('APP_URL', 'http://localhost:8000'), '/');
        $this->prefixo = rtrim((string) parse_url($urlBase, PHP_URL_PATH), '/');

        $this->auth = new AuthService(
            $pdo,
            $mailer,
            Pseudonimo::doAmbiente(),
            new LimiteTaxa($pdo, $relogio),
            $relogio,
            $urlBase,
            Env::get('TERMOS_VERSAO', 'rascunho'),
            Env::get('CONSENTIMENTO_POLITICO_VERSAO', 'rascunho'),
            Env::int('MAX_CADASTROS_POR_IP_DIA', 5),
            Env::int('MAX_LOGIN_FALHAS_15MIN', 10),
        );

        $prefixo = $this->prefixo;
        $view = new View(__DIR__ . '/Views', [
            'appNome' => Env::get('APP_NAME', 'Box Cidadania'),
            'url' => static fn (string $caminho): string => $prefixo . $caminho,
        ]);
        $this->router = new Router();
        $paginas = new AuthController($this->auth, $sessao, $view, $pdo, $prefixo);
        $paginas->registrar($this->router);
        $this->votacao = new VotacaoService($pdo, Pseudonimo::doAmbiente(), $relogio, Env::int('RESULTADO_MINIMO', 100));
        (new EstatisticasController(new ConsultaEstatisticas($pdo), $paginas))->registrar($this->router);
        (new ParlamentaresController(new Parlamentares($pdo), $paginas, new PerfilParlamentar($pdo), Pseudonimo::doAmbiente(),
            new FotoParlamentar($pdo, RAIZ . '/storage/cache/fotos')))->registrar($this->router);
        $acompanhamento = new Acompanhamento($pdo, Pseudonimo::doAmbiente(), $relogio);
        (new VotacaoController($this->votacao, $paginas, $sessao, $prefixo, new PautaSemana($pdo, $relogio), new VotacoesDoDia($pdo, $relogio),
            $acompanhamento))->registrar($this->router);
        $envio = new EnvioRelatorios($pdo, $mailer, $acompanhamento, new Relatorio($pdo, $urlBase), $urlBase, $relogio,
            RAIZ . '/storage/cache/relatorios.lock', new RelatorioProposicoes($pdo, $this->votacao, $urlBase, $relogio),
            $telegram = new CanalTelegram($pdo, Cifra::doAmbiente('telegram'), $relogio, $fabricaTelegram));
        (new AcompanhamentoController($acompanhamento, $envio, $paginas, $sessao, new LimiteTaxa($pdo, $relogio),
            Pseudonimo::doAmbiente(), $prefixo))->registrar($this->router);
        (new TelegramController($telegram, $acompanhamento, $envio, $paginas, $sessao, new LimiteTaxa($pdo, $relogio),
            Pseudonimo::doAmbiente(), $prefixo))->registrar($this->router);
        (new CronController($pdo, $fontesColeta ?? self::fontesColeta(...), Env::get('CRON_CHAVE'), $relogio, $envio))->registrar($this->router);
    }

    /** @return array<string, \BoxCidadania\Coleta\Fonte> */
    public static function fontesColeta(): array
    {
        $http = ClienteHttpCurl::padrao();
        return ['camara' => new CamaraFonte($http), 'senado' => new SenadoFonte($http)];
    }

    public static function criarMailer(): Mailer
    {
        return Env::get('MAIL_DRIVER', 'log') === 'smtp'
            ? SmtpMailer::doAmbiente()
            : new LogMailer(RAIZ . '/storage/mail');
    }

    public function atender(Request $req): Response
    {
        $resposta = $this->router->despachar($req);
        if ($resposta->status === 404 && $resposta->corpo === '') {
            return new Response('<!doctype html><meta charset="utf-8"><title>Página não encontrada</title>'
                . '<p>Página não encontrada. <a href="' . e($this->prefixo . '/') . '">Voltar ao início</a></p>', 404);
        }
        return $resposta;
    }
}
