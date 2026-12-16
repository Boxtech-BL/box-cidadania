<?php

declare(strict_types=1);

use BoxCidadania\Acompanhamento\Acompanhamento;
use BoxCidadania\Acompanhamento\EnvioRelatorios;
use BoxCidadania\Acompanhamento\Relatorio;
use BoxCidadania\App;
use BoxCidadania\Http\Request;
use BoxCidadania\Http\Sessao;
use BoxCidadania\Mail\LogMailer;
use BoxCidadania\Support\Cifra;
use BoxCidadania\Support\Pseudonimo;
use BoxCidadania\Telegram\CanalTelegram;
use BoxCidadania\Telegram\TelegramApi;

const TOKEN_TESTE = '123456789:AAHk3xZexemploDeTokenComTrintaECinco9';

/** Telegram falso: guarda as chamadas e responde conforme $respostas[metodo] (array do "result" ou ['erro' => código, 'descricao' => ...]). */
final class TelegramFalso
{
    /** @var list<array{metodo: string, token: string, dados: array<string, mixed>}> */
    public array $chamadas = [];
    /** @var array<string, mixed> */
    public array $respostas;

    public function __construct()
    {
        $this->respostas = [
            'getMe' => ['id' => 123456789, 'is_bot' => true, 'username' => 'maria_cidadania_bot'],
            'getUpdates' => [['update_id' => 1, 'message' => ['chat' => ['id' => 55501, 'type' => 'private', 'first_name' => 'Maria']]]],
            'sendMessage' => ['message_id' => 1],
        ];
    }

    public function fabrica(): \Closure
    {
        return fn (string $token): TelegramApi => new TelegramApi($token, function (string $url, array $dados) {
            preg_match('#/bot([^/]+)/(\w+)$#', $url, $m);
            $this->chamadas[] = ['metodo' => $m[2], 'token' => $m[1], 'dados' => $dados];
            $r = $this->respostas[$m[2]] ?? [];
            if (is_array($r) && isset($r['erro'])) {
                return ['status' => $r['erro'], 'corpo' => json_encode(['ok' => false, 'error_code' => $r['erro'], 'description' => $r['descricao']])];
            }
            return ['status' => 200, 'corpo' => json_encode(['ok' => true, 'result' => $r])];
        });
    }

    /** @return list<string> textos enviados */
    public function mensagens(): array
    {
        return array_values(array_map(static fn ($c) => $c['dados']['text'],
            array_filter($this->chamadas, static fn ($c) => $c['metodo'] === 'sendMessage')));
    }
}

function canalTeste(PDO $pdo, TelegramFalso $tg, string $agora = '2026-12-14 09:30'): CanalTelegram
{
    return new CanalTelegram($pdo, new Cifra(str_repeat('chave-de-teste-', 4), 'telegram'), new RelogioFixo(new DateTimeImmutable($agora)), $tg->fabrica());
}

Testes::add('telegram: cifra do token e divisão de mensagens longas', function () {
    $cifra = new Cifra(str_repeat('chave-de-teste-', 4), 'telegram');
    $guardado = $cifra->cifrar(TOKEN_TESTE);
    afirmar(!str_contains($guardado, 'AAHk3x'), 'não guarda o token em claro');
    afirmar($guardado !== $cifra->cifrar(TOKEN_TESTE), 'nonce aleatório');
    igual(TOKEN_TESTE, $cifra->decifrar($guardado));
    lanca(\RuntimeException::class, fn () => (new Cifra(str_repeat('outra-chave-xx-', 4), 'telegram'))->decifrar($guardado));

    afirmar(TelegramApi::tokenValido(TOKEN_TESTE));
    afirmar(!TelegramApi::tokenValido('123:abc'));
    afirmar(!TelegramApi::tokenValido(TOKEN_TESTE . '/../getMe'), 'nada de caminho extra na URL');

    $texto = implode("\n", array_fill(0, 300, str_repeat('x', 30)));
    $partes = TelegramApi::dividir($texto);
    igual(3, count($partes));
    afirmar(max(array_map('mb_strlen', $partes)) <= TelegramApi::MAX_MENSAGEM);
    igual($texto, implode("\n", $partes), 'divide só entre linhas');
    igual(2, count(TelegramApi::dividir(str_repeat('y', 5000))), 'linha gigante é cortada');
});

Testes::add('telegram: cadastro confere o token, descobre o chat e trata erros do Telegram', function (PDO $pdo) {
    $tg = new TelegramFalso();
    $canal = canalTeste($pdo, $tg);
    $uid = usuarioVerificado($pdo, 'tg@exemplo.com');

    $e = lanca(\DomainException::class, fn () => $canal->salvar($uid, 'não é token'));
    afirmar(str_contains($e->getMessage(), 'BotFather'));
    igual([], $tg->chamadas, 'formato inválido nem chama o Telegram');

    $tg->respostas['getMe'] = ['erro' => 401, 'descricao' => 'Unauthorized'];
    $e = lanca(\DomainException::class, fn () => $canal->salvar($uid, TOKEN_TESTE));
    afirmar(str_contains($e->getMessage(), 'recusou o token'));
    igual(null, $canal->configuracao($uid), 'token recusado não é salvo');

    $tg = new TelegramFalso();
    $tg->respostas['getUpdates'] = [];
    $canal = canalTeste($pdo, $tg);
    $c = $canal->salvar($uid, ' bot' . TOKEN_TESTE . ' ');
    igual(['maria_cidadania_bot', null], [$c['bot_usuario'], $c['chat_id']]);
    afirmar(!array_key_exists('token_cifrado', $c), 'configuração não traz o token');
    $guardado = (string) $pdo->query("SELECT token_cifrado FROM acompanhamento_telegram WHERE usuario_id = {$uid}")->fetchColumn();
    afirmar(str_starts_with($guardado, 'v1:') && !str_contains($guardado, TOKEN_TESTE));
    afirmar(!CanalTelegram::ativo($c), 'sem chat ainda não recebe');

    lanca(\DomainException::class, fn () => $canal->descobrirChat($uid));
    $tg->respostas['getUpdates'] = [
        ['update_id' => 1, 'message' => ['chat' => ['id' => 55501, 'type' => 'private', 'first_name' => 'Maria', 'last_name' => 'Silva']]],
        ['update_id' => 2, 'my_chat_member' => ['chat' => ['id' => -100777, 'type' => 'supergroup', 'title' => 'Família']]],
    ];
    igual(['id' => -100777, 'nome' => 'Família'], $canal->descobrirChat($uid), 'usa a conversa mais recente');
    igual(TOKEN_TESTE, end($tg->chamadas)['token'], 'decifra o token para chamar');

    $c = $canal->salvar($uid, TOKEN_TESTE, '987654');
    igual(987654, (int) $c['chat_id'], 'chat informado à mão');
    lanca(\DomainException::class, fn () => $canal->salvar($uid, TOKEN_TESTE, '12a'));
});

Testes::add('telegram: relatório vai pelo Telegram, só Telegram, volta ao e-mail na falha e pausa após 5', function (PDO $pdo) {
    cenarioAcompanhamento($pdo);
    $tg = new TelegramFalso();
    $relogio = new RelogioFixo(new DateTimeImmutable('2026-12-14 09:30'));
    $canal = new CanalTelegram($pdo, new Cifra(str_repeat('chave-de-teste-', 4), 'telegram'), $relogio, $tg->fabrica());
    $mailer = new LogMailer();
    $acomp = new Acompanhamento($pdo, new Pseudonimo(str_repeat('chave-de-teste-', 4)), $relogio);
    $url = 'https://exemplo.test/cidadania';
    $envio = new EnvioRelatorios($pdo, $mailer, $acomp, new Relatorio($pdo, $url), $url, $relogio, null, null, $canal);
    $ambos = usuarioVerificado($pdo, 'ambos@exemplo.com');
    $so = usuarioVerificado($pdo, 'so@exemplo.com');
    $semChat = usuarioVerificado($pdo, 'semchat@exemplo.com');
    foreach ([$ambos, $so, $semChat] as $uid) {
        $acomp->adicionar($uid, 'camara', 7001);
        $canal->salvar($uid, TOKEN_TESTE);
    }
    $pdo->exec("UPDATE acompanhamento_telegram SET chat_id = NULL WHERE usuario_id = {$semChat}");
    $canal->definirEmail($so, false);
    $pdo->exec("UPDATE acompanhamento_assinaturas SET criado_em = '2026-12-01 10:00-03'");

    $r = $envio->rodar(30, 100);
    igual(3, $r['enviados'], json_encode($r));
    igual(['ambos@exemplo.com', 'semchat@exemplo.com'], array_column($mailer->enviados, 'para'), 'só Telegram não recebe e-mail; sem chat recebe e-mail');
    $msgs = $tg->mensagens();
    igual(2, count($msgs));
    afirmar(str_starts_with($msgs[0], 'Box Cidadania') && str_contains($msgs[0], 'ANA ACOMPANHADA'), substr($msgs[0], 0, 300));
    afirmar(str_contains($msgs[0], 'Você recebe esta mensagem porque') && !str_contains($msgs[0], 'este e-mail'));
    igual(['is_disabled' => true], end($tg->chamadas)['dados']['link_preview_options']);

    // Semana seguinte: Telegram recusa (bot bloqueado). Só-Telegram recebe por e-mail; ambos recebe só o e-mail.
    $tg->respostas['sendMessage'] = ['erro' => 403, 'descricao' => 'Forbidden: bot was blocked by the user'];
    $relogio->momento = new DateTimeImmutable('2026-12-21 09:30');
    $mailer->enviados = [];
    $r = $envio->rodar(30, 100);
    igual([3, 0], [$r['enviados'], $r['falhas']], json_encode($r));
    igual(['ambos@exemplo.com', 'so@exemplo.com', 'semchat@exemplo.com'], array_column($mailer->enviados, 'para'));
    $c = $canal->configuracao($so);
    igual(1, (int) $c['falhas_seguidas']);
    afirmar(str_contains((string) $c['ultimo_erro'], 'bloqueou'));

    // Falha do e-mail depois de o Telegram entregar não faz repetir o relatório.
    $tg->respostas['sendMessage'] = ['message_id' => 2];
    $mailer->falhar = new \RuntimeException('SMTP fora');
    $relogio->momento = new DateTimeImmutable('2026-12-28 09:30');
    $r = $envio->rodar(30, 100);
    igual([2, 1], [$r['enviados'], $r['falhas']], 'ambos e só-Telegram entregues pelo Telegram; sem chat falha no e-mail');
    igual(0, (int) $canal->configuracao($so)['falhas_seguidas'], 'sucesso zera as falhas');

    // Cinco falhas seguidas pausam o Telegram e religam o e-mail.
    $mailer->falhar = null;
    for ($i = 0; $i < CanalTelegram::MAX_FALHAS; $i++) {
        $canal->registrarFalha($so, new \BoxCidadania\Telegram\ErroTelegram(401, 'Unauthorized'));
    }
    $c = $canal->configuracao($so);
    igual([true, true, false], [$c['pausado_em'] !== null, $c['receber_email'], CanalTelegram::ativo($c)]);
    $canal->retomar($so);
    afirmar(CanalTelegram::ativo($canal->configuracao($so)));
});

Testes::add('telegram: páginas do roteiro e da configuração, teste e remoção', function (PDO $pdo) {
    cenarioAcompanhamento($pdo);
    $tg = new TelegramFalso();
    $app = new App($pdo, new Sessao(false), new LogMailer(), relogioEm('2026-12-14 09:30'), null, $tg->fabrica());
    $roteiro = $app->atender(new Request('GET', '/telegram'));
    igual(200, $roteiro->status);
    afirmar(str_contains($roteiro->corpo, '@BotFather') && str_contains($roteiro->corpo, '/newbot') && str_contains($roteiro->corpo, 'getUpdates'));
    igual('/cidadania/entrar', $app->atender(new Request('GET', '/acompanhar/telegram'))->cabecalhos['Location'] ?? null);

    $app->auth->cadastrar(dadosCadastro(), '10.0.0.1');
    $csrf = csrfDe($app->atender(new Request('GET', '/entrar'))->corpo);
    $app->atender(new Request('POST', '/entrar', [], ['email' => 'maria@exemplo.com', 'senha' => 'senha-segura-1', '_csrf' => $csrf]));
    afirmar(str_contains($app->atender(new Request('GET', '/acompanhar'))->corpo, '/acompanhar/telegram'), 'link na página Acompanhar');
    $pagina = $app->atender(new Request('GET', '/acompanhar/telegram'));
    afirmar(str_contains($pagina->corpo, 'Cadastrar o seu bot') && str_contains($pagina->corpo, 'type="password" name="token"'));
    $csrf = csrfDe($pagina->corpo);

    igual(419, $app->atender(new Request('POST', '/acompanhar/telegram/salvar', [], ['token' => TOKEN_TESTE]))->status);
    $app->atender(new Request('POST', '/acompanhar/telegram/salvar', [], ['token' => TOKEN_TESTE, '_csrf' => $csrf]));
    $pagina = $app->atender(new Request('GET', '/acompanhar/telegram'))->corpo;
    afirmar(str_contains($pagina, '@maria_cidadania_bot') && str_contains($pagina, '55501'), 'bot e chat na tela: ' . substr(strip_tags($pagina), strpos(strip_tags($pagina), 'Receber os'), 900));
    afirmar(!str_contains($pagina, 'AAHk3x'), 'o token nunca volta para a tela');

    $app->atender(new Request('POST', '/acompanhar/telegram/testar', [], ['_csrf' => $csrf]));
    igual(1, count($tg->mensagens()));
    afirmar(str_contains($tg->mensagens()[0], 'tudo certo'), 'sem parlamentares: recado curto');
    $app->atender(new Request('POST', '/acompanhar/adicionar', [], ['casa' => 'camara', 'id' => '7001', '_csrf' => $csrf]));
    $app->atender(new Request('POST', '/acompanhar/telegram/testar', [], ['_csrf' => $csrf]));
    afirmar(str_starts_with($tg->mensagens()[1] ?? '', '[TESTE] Prévia do seu relatório'), 'com parlamentares: prévia do relatório: ' . json_encode($tg->mensagens()));

    $tg->respostas['sendMessage'] = ['erro' => 400, 'descricao' => 'Bad Request: chat not found'];
    $app->atender(new Request('POST', '/acompanhar/telegram/testar', [], ['_csrf' => $csrf]));
    afirmar(str_contains($app->atender(new Request('GET', '/acompanhar/telegram'))->corpo, 'não encontrou esse chat'));

    $app->atender(new Request('POST', '/acompanhar/telegram/email', [], ['receber_email' => '0', '_csrf' => $csrf]));
    igual(0, (int) $pdo->query('SELECT count(*) FROM acompanhamento_telegram WHERE receber_email')->fetchColumn());
    $app->atender(new Request('POST', '/acompanhar/telegram/remover', [], ['_csrf' => $csrf]));
    igual(0, (int) $pdo->query('SELECT count(*) FROM acompanhamento_telegram')->fetchColumn());
});
