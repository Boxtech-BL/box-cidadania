# Box Cidadania

Aplicação web em que o cidadão acompanha as proposições em votação na Câmara dos Deputados e no Senado Federal, registra a sua opinião (a favor, contra ou abstenção) numa **consulta informal, sem valor oficial**, e depois compara com a votação real e com os parlamentares do seu estado.

É independente do App Box Suas Contas: não compartilha usuários, banco nem dados.

PHP 8.1+ e PostgreSQL, sem Composer, sem Node e sem Docker no servidor, no mesmo modelo do SGI Boxtech: roda direto na hospedagem compartilhada da Locaweb e é publicado pelo GitHub Actions por FTP.

## Situação

| Etapa | Situação |
| --- | --- |
| 1. Banco e cadastro | pronta |
| 2. Coleta da Câmara | pronta (falta conferir com a API real) |
| 3. Coleta do Senado | pronta (falta conferir com a API real) |
| 4. Votação e resultados | pronta (avisos por e-mail ficam para depois) |
| Acompanhar parlamentar por e-mail | pronta (falta conferir o SMTP em produção) |
| 5. Painel administrativo | a fazer |
| 6. Painel público | a fazer |
| 7. Publicação | workflow pronto; falta configurar a hospedagem |

### O que a etapa 1 entrega

- Banco com as 8 tabelas do escopo (`usuarios`, `proposicoes`, `pauta_itens`, `pauta_historico`, `votacoes_oficiais`, `votos_parlamentares`, `parlamentares`, `votos_cidadania`) e as de apoio (`ufs`, `municipios`, `consentimentos`, `tokens_usuario`, `eventos_limite`, `auditoria_admin`), com 27 UFs e 5.571 municípios com código IBGE.
- Cadastro com e-mail e senha (Argon2id), estado e município opcional. Não pede CPF, endereço nem localização.
- Confirmação do e-mail por link (48 h), obrigatória para votar; reenvio limitado a 3 por hora.
- Login com bloqueio após 10 falhas em 15 minutos (por IP e e-mail) e mensagem igual para e-mail inexistente e senha errada.
- Recuperação de senha por link (1 h, uso único; um pedido novo invalida o anterior), sem revelar se o e-mail existe.
- Termos de uso e política de privacidade no cadastro e, em destaque e separado, o **consentimento para tratamento de opinião política** (LGPD, art. 5º, II), versionado em `consentimentos`. Ele pode ser dado no cadastro ou depois, e é exigido antes do primeiro voto.
- Minha conta: trocar estado e município, apagar os votos, retirar o consentimento (o que apaga os votos) e excluir a conta com a senha.
- Limite de contas por IP (padrão 5 por dia). O IP só é guardado como HMAC e apagado depois de 30 dias.
- Votos em `votos_cidadania` sem o id do usuário: a ligação é por `pseudonimo_usuario` = HMAC-SHA256(`PSEUDONYM_KEY`, id).
- PWA: manifest, ícone e service worker que só guarda CSS e JS (páginas e dados sempre vêm da rede); tema claro e escuro.

Os textos de termos, privacidade e consentimento são **rascunhos** e precisam da revisão do advogado antes da publicação.

### O que as etapas 2 e 3 entregam (coleta)

- **Pauta em janela móvel** de hoje até 7 dias à frente, nas duas casas, só com sessões deliberativas do plenário:
  - Câmara: `GET /eventos?idOrgao=180` (Plenário) (segue o link `next` e deduplica por id, sem confiar no total), `GET /eventos/{id}/pauta`, `GET /proposicoes/{id}`, `/autores` e `/temas`. As sessões extraordinárias entram porque o filtro é pela descrição do tipo ("Sessão Deliberativa ...") e não por um código fixo.
  - Senado: `GET /plenario/agenda/dia/{AAAAMMDD}.json` para cada dia da janela (fora as sessões do Congresso e as não deliberativas), `GET /materia/{codigo}.json` e `/materia/textos/{codigo}.json`.
- **Mudanças da pauta** a cada execução: cada item fica `novo`, `mantido`, `retirado`, `adiado` ou `votado`, e toda mudança vai para `pauta_historico` (inclusive `reincluido` e `remarcado`). Saiu da pauta da sessão: retirado; passou para uma sessão posterior, sessão cancelada ou fora da agenda: adiado. Quando a fonte diz "Retirado de pauta" ou "Adiada", vale o que ela diz.
- **Pauta ainda não divulgada**: sessão futura com pauta vazia fica com `sessoes_plenario.pauta_divulgada = false` e nenhum item é dado como retirado.
- **Votação no app** (`proposicoes.votacao_aberta`): aberta enquanto a proposição tiver item novo ou mantido em sessão que ainda não começou. O cidadão pode votar ou mudar o voto também depois disso: o voto dado ou mudado fora desse período fica com `votos_cidadania.depois_da_sessao = true` e, passada a sessão, a ficha mostra o Brasil separado em antes e depois da sessão (e a comparação com o plenário só com os votos de antes). O resultado da consulta só aparece depois do voto do próprio usuário.
- **Resultados** das sessões dos últimos 2 dias (cobre a noite da sessão e o dia seguinte; cada execução regrava a votação, sem duplicar):
  - Câmara: `GET /eventos/{id}/votacoes`, `/votacoes/{id}`, `/votacoes/{id}/votos` e `/votacoes/{id}/orientacoes`. Os votos e orientações só são buscados para votações de proposições acompanhadas.
  - Senado: `GET /plenario/lista/votacao/{AAAAMMDD}.json`.
  - Votação simbólica (sem votos) e votação secreta (Senado) ficam com `nominal = false` e só o resultado; não entram em "Seus parlamentares".
- **Parlamentares em exercício** (`GET /deputados` e `GET /senador/lista/atual.json`) no primeiro uso e toda segunda às 7h. Uma lista com menos da metade dos que estavam em exercício é recusada (resposta incompleta da API).
- **Boas maneiras com as APIs**: user-agent `BoxCidadania/1.0 (+contato)`, 0,5 s entre chamadas ao mesmo host, cache em `storage/cache/api` (detalhes por 6 h, autores e temas por 24 h) e novas tentativas em 429 e 5xx.
- **Acompanhamento**: cada execução fica em `coleta_execucoes` (casa, tipo, sucesso, resumo com contagens ou o erro), para o painel administrativo da etapa 5. Se a agenda falhar, nada é alterado.

Os campos das respostas foram escritos a partir da documentação oficial e testados com respostas de exemplo em `tests/fixtures/`. Na primeira execução com as APIs reais, rode o workflow "Coleta agendada" (ou `php cron/coletar.php --forcar`) e confira `coleta_execucoes`: o Senado em especial muda nomes de campo entre serviços, e a leitura aceita mais de um caminho, mas pode precisar de ajuste.


### Carga histórica das votações (desde dez/2021)

Para a comparação com a votação real valer também para matérias já votadas, as votações do plenário da Câmara e do Senado desde 01/12/2021 são carregadas uma vez, com o resultado, os votos nominais e (na Câmara) a orientação das bancadas, nas mesmas tabelas da coleta (`proposicoes`, `votacoes_oficiais`, `votos_parlamentares`, `orientacoes_bancadas`).

- **Como rodar**: Actions > Carga histórica > Run workflow. O workflow chama `/tarefas/historico` (mesma `CRON_CHAVE`) várias vezes seguidas; cada chamada grava votações por cerca de 45 s (uma transação por votação) e o servidor guarda em `carga_historica` o dia e a votação em que parou. Se parar no meio, rode de novo: continua de onde parou. Com SSH: `php cron/carga_historica.php`.
- **O que entra**: só votações ligadas a PL, PEC, PLP, MPV, PDL e PLV. A proposição entra com a sessão já encerrada (todo voto nela conta como de depois da sessão) e aparece em "Todas as proposições" ordenada pela data da última votação. Na Câmara a fonte é `/votacoes?idOrgao=180` dia a dia; no Senado, o serviço novo `/dadosabertos/votacao` (o `/plenario/lista/votacao` está marcado como descontinuado).
- **Parlamentares que saíram do mandato** entram pelos votos com `em_exercicio = falso` e aparecem só nas votações em que votaram. Um voto antigo não troca o partido atual de quem está no mandato; o partido da época fica em `votos_parlamentares.partido`.
- **Volume estimado**: ~7 mil votações e ~1,5 milhão de votos individuais (Câmara ~420 por votação nominal), algo como 150 a 250 MB com índices. `/tarefas/status` mostra o andamento e o espaço de cada tabela.
### O que a etapa 4 entrega (votação e resultados)

- **Só matérias principais**: PL, PEC, PLP, MPV, PDL e PLV (a medida provisória depois de alterada pela Câmara), em `src/Votacao/Materias.php`. Requerimentos, mensagens e outros itens de procedimento não aparecem na pauta pública, na lista nem na votação. Sessão que só tem esses itens mostra "Nenhum projeto para votar nesta sessão".
- **Lista** (`/proposicoes`) com busca por texto ou número ("PL 1234/2026") e filtros por casa, tipo e situação da votação no app; **ficha** (`/proposicao?id=`) com ementa, autor, tema, passagens pelo plenário e links oficiais.
- **Voto** a favor, contra ou abstenção, que pode ser trocado até o horário previsto da sessão. A abertura é conferida na hora do voto (item novo ou mantido em sessão que ainda não começou), sem esperar a próxima coleta. Exige e-mail confirmado e consentimento político. Guarda o estado e o município do momento do voto e nunca o id do usuário.
- **Votação no plenário** (público): cada votação real com resultado e placar, ou o aviso de votação simbólica ou secreta.
- **Só para quem entrou na conta**: resultado da consulta no Brasil, no estado e no município do usuário, cada recorte só com `RESULTADO_MINIMO` participantes ou mais (padrão 100); comparação da maioria do app com o resultado do plenário; o voto do usuário contra o resultado; e **Seus parlamentares**, os deputados ou senadores do estado em ordem alfabética com o voto de cada um (ou "não votou") e se coincide com o do usuário. A comparação usa a votação nominal mais recente da proposição. O resultado da consulta só aparece depois do voto do usuário ou do fim da votação, para não influenciar quem ainda vai votar.
- **Meus votos** (`/meus-votos`): a lista dos votos do usuário; apagar os votos e a conta continua em Minha conta.

### Acompanhar meu Deputado ou Senador (`/acompanhar`)

Na área logada, o usuário escolhe até 10 deputados federais ou senadores (do estado dele ou por nome, no país todo) e recebe por e-mail um relatório da atuação de cada um:

- **Frequência**: diária (de manhã, com o dia anterior, e só nos dias em que houve votação), semanal (segunda-feira, com a semana de segunda a domingo) ou mensal (dia 1º, com o mês anterior). Padrão: semanal.
- **Conteúdo** (texto puro): para cada parlamentar, presença no período (mesma regra de `src/Coleta/Presenca.php`), cada votação nominal do plenário com o voto ou a ausência, o resultado, as proposições votadas com link para a ficha, as vezes em que votou diferente da maioria do próprio partido e a presença na legislatura.
- **Pausar e descadastrar**: na página `/acompanhar` e pelo link do e-mail, que funciona sem login (`/acompanhar/descadastrar?u=&t=`, código HMAC com `PSEUDONYM_KEY`). O e-mail leva `List-Unsubscribe` e `List-Unsubscribe-Post` (RFC 8058), então o Gmail e o Outlook mostram o botão "cancelar inscrição" de um clique. O link abre uma página com os botões "Descadastrar" e "Só pausar", porque antivírus de e-mail abrem links sozinhos e um GET não pode descadastrar ninguém.
- **Prévia e teste**: `/acompanhar/previa` mostra o relatório do último período e envia para o próprio e-mail (até 3 por dia), útil para conferir o SMTP.
- **Envio**: workflow "Relatórios por e-mail" de hora em hora das 9h às 20h, chamando `/tarefas/relatorios` (mesma `CRON_CHAVE`) em lotes de ~40 s. Só envia para e-mail confirmado. Respeita `RELATORIOS_MAX_POR_HORA` (padrão 200); o que sobra vai na hora seguinte. Falha de SMTP é tentada de novo na hora seguinte e, depois de 3 falhas, o período é pulado. Cada envio fica em `acompanhamento_envios` (apagado após 180 dias).
- Tabelas: `acompanhamento_assinaturas`, `acompanhamentos` e `acompanhamento_envios` (migration 011), todas apagadas junto com a conta.
- **Telegram** (`/acompanhar/telegram`, roteiro público em `/telegram`): o cidadão cria o próprio bot no @BotFather e cadastra o token; o app confere com `getMe` e descobre o chat pelo `/start` que a pessoa mandou ao bot (`getUpdates`), ou aceita o chat_id digitado. O token fica cifrado com AES-256-GCM (chave derivada da `PSEUDONYM_KEY`, `src/Support/Cifra.php`) e nunca volta para a tela. O relatório vai pelo Telegram e por e-mail, ou só pelo Telegram; se o Telegram falhar, aquele período vai por e-mail, e depois de 5 falhas seguidas o Telegram é pausado. Botão de teste manda a prévia (até 5 por dia). Tabela `acompanhamento_telegram` (migration 012). O servidor precisa alcançar `api.telegram.org` por HTTPS.

### Estatísticas (`/estatisticas`)

Página pública só com as votações reais no plenário (nada da consulta do app), sobre PL, PEC, PLP, MPV, PLV e PDL:

- **Filtros**: período, casa, tipo, resultado da votação, partido, deputado ou senador (busca por nome, sem diferenciar acentos) e voto. O voto vale para o parlamentar escolhido ou, sem ele, para a maioria do partido.
- **O que é cada tipo** de proposição, com quórum e se vai à sanção.
- **Resumo** por tipo, **votações mais disputadas** (menor diferença entre Sim e Não, em proporção dos dois, com pelo menos 10 votos), **votações com mais votos** (Câmara e Senado separados), **votos por partido** (com a parte das votações em que a maioria do partido votou como o plenário decidiu) e a lista das votações.
- Lê só das tabelas `estat_votacoes`, `estat_partido_votacao` e `estat_atualizacao` (migration 010), recalculadas no fim de cada coleta por `src/Estatisticas/Recalculo.php` (DELETE + INSERT ... SELECT numa transação). O partido é o da época do voto quando `votos_parlamentares.partido` existe; senão, o atual.
- **Tramitação** (tarefa `tramitacao` da coleta, `src/Tramitacao/`, migration 011): apresentação, último andamento, situação, desfecho e número de emendas de cada proposição acompanhada, em lotes de até `TRAMITACAO_SEGUNDOS` (padrão 45) por casa, rodados por último e só com o tempo que sobra da chamada (`COLETA_LIMITE_SEGUNDOS`, padrão 140, abaixo dos ~180 s em que o proxy da Locaweb corta a resposta), das nunca consultadas para as mais antigas. Quem tramita é revisto todo dia; quem terminou, a cada 30 dias. Câmara: `GET /proposicoes/{id}` e `/relacionadas` (emendas EMC, EMP, EMR, EMA...). Senado: `GET /processo?codigoMateria=`, `/processo/{id}` (último andamento, só enquanto tramita) e `/processo/emenda?codigoMateria=`.
- **Vetos**: todos os vetos lidos pelo Congresso nos últimos 6 anos (`GET /processo?sigla=VET&ano=` do Senado), uma vez por dia, com a decisão (mantido, derrubado, derrubado em parte) e o projeto vetado lido da ementa.
- Rankings de tramitação: paradas há mais tempo (só em tramitação na própria Casa), aprovadas mais rápido (apresentação na Casa até a primeira aprovação do texto no plenário), mais emendas, desfechos (sancionada, vetada, promulgada...) e vetos. O tempo de elaboração antes da apresentação não existe nas fontes oficiais.

## Estrutura

```
public/       index.php (único ponto de entrada), assets, manifest, service worker
src/          Auth (cadastro, login, consentimento), Coleta (Câmara, Senado, pauta, resultados), Http (rotas, sessão, páginas), Mail, Support, Views
config/       bootstrap.php (autoload e .env)
migrations/   SQL numerado; aplicado sozinho no primeiro acesso depois de cada publicação
cron/         tarefas agendadas (coleta de hora em hora, limpeza diária e carga histórica)
bin/          migrar.php
tests/        rodar.php, casos/ e fixtures/ (respostas de exemplo das APIs)
storage/      logs, e-mails em modo log e cache (fora do Git)
```

Só `public/` é servido pelo navegador. O `.htaccess` da raiz manda tudo para `public/` e bloqueia `src/`, `config/`, `migrations/`, `cron/`, `bin/`, `tests/`, `storage/` e arquivos começados por ponto (como o `.env`); cada uma dessas pastas tem também o seu `.htaccess` com `Require all denied`.

## Rodar localmente

Requisitos: PHP 8.1+ com `pdo_pgsql` e `mbstring`, e PostgreSQL 12+.

```bash
createuser -P cidadania            # senha: cidadania
createdb -O cidadania cidadania
createdb -O cidadania cidadania_test

cp .env.example .env
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # cole em PSEUDONYM_KEY no .env
php bin/migrar.php
php -S 127.0.0.1:8000 -t public public/index.php
```

Com `MAIL_DRIVER=log`, os e-mails (confirmação e recuperação) são gravados em `storage/mail/`.

## Testes

```bash
CIDADANIA_TESTE_DB="pgsql://cidadania:cidadania@127.0.0.1:5432/cidadania_test" php tests/rodar.php
php tests/rodar.php cadastro     # só os testes com "cadastro" no nome
```

O schema `public` do banco de teste é apagado e recriado a cada execução. Com `CIDADANIA_TESTE_SCHEMA=cidadania`, os testes rodam nesse schema, como em produção no banco do SGI. No GitHub, os testes rodam em PHP 8.1 e 8.5 com PostgreSQL 16 a cada pull request.

## Publicar na Locaweb

1. **PHP.** No painel da hospedagem, confira se o site usa PHP 8.1 ou mais novo.
2. **Banco.** Crie um banco PostgreSQL no painel e anote host, porta, nome, usuário e senha.
3. **Pasta.** A publicação vai para `public_html/cidadania/` (o site fica em `https://www.boxtech.com.br/cidadania`). Para um subdomínio, crie-o no painel e aponte `LOCAWEB_PASTA` para a pasta dele.
4. **Publicação automática.** Em **Settings > Secrets and variables > Actions** do repositório, crie os secrets `LOCAWEB_FTP_SERVIDOR`, `LOCAWEB_FTP_USUARIO` e `LOCAWEB_FTP_SENHA` (e, se precisar, as variables `LOCAWEB_PASTA` e `LOCAWEB_FTP_PROTOCOLO`). A cada push no `main`, o workflow `publicar-locaweb.yml` roda os testes e, se passarem, envia os arquivos por FTP. Também dá para rodar à mão em **Actions > Publicar Box Cidadania na Locaweb > Run workflow**.
5. **Configuração.** Na pasta publicada, crie o `.env` a partir do `.env.example` (pelo gerenciador de arquivos ou FTP) com:
   - `APP_ENV=production` e `APP_URL` com o endereço do passo 3, sem barra no final;
   - os dados do banco do passo 2. Para usar o mesmo banco do SGI, repita host, porta, nome, usuário e senha dele e ponha `DB_SCHEMA=cidadania`: as tabelas do Box Cidadania ficam nesse schema, separadas das do SGI (que ficam no `public`);
   - `PSEUDONYM_KEY` com 64 caracteres aleatórios. **Guarde uma cópia segura e nunca troque**: sem ela os votos deixam de ser ligados às contas;
   - `MAIL_DRIVER=smtp` e os dados da conta de e-mail da Locaweb (`email-ssl.com.br`, porta 465, SSL).
   O `.env` nunca vai no repositório nem no FTP, e a publicação não o apaga.
6. **Primeiro acesso.** Abra o endereço: as tabelas e os dados de UFs e municípios são criados sozinhos. Depois de cada publicação, as migrations novas também são aplicadas no primeiro acesso.
7. **Tarefas agendadas.** Na hospedagem compartilhada da Locaweb o cron do painel só roda das 2h às 3h, então quem chama a coleta de hora em hora (7h às 22h) e a limpeza diária (2h37) é o workflow `.github/workflows/coleta-agendada.yml`, pelos endereços `/tarefas/coletar` e `/tarefas/limpeza`. Gere uma chave com `php -r "echo bin2hex(random_bytes(32));"` e ponha a mesma em dois lugares: `CRON_CHAVE=...` no `.env` do servidor e o secret `CRON_CHAVE` em Settings > Secrets and variables > Actions. Sem a chave no `.env`, esses endereços respondem 404. Para a primeira coleta, rode Actions > Coleta agendada > Run workflow: o log mostra o resultado e as últimas execuções (`/tarefas/status`). O script decide o que rodar em cada hora: pauta e resultados nos dias úteis às 7h, 12h e 18h e de hora em hora das 14h às 22h nos dias com sessão marcada; parlamentares na segunda às 7h; o cadastro individual dos deputados (nome civil, gabinete, telefone, períodos em exercício) em lotes de até 150 (no máximo 60 segundos por chamada) até completar, e de novo a cada 7 dias; a presença é recalculada sempre que parlamentares, cadastro ou resultados mudam. Com SSH, o mesmo pela linha de comando: `php cron/coletar.php --forcar` (opções `--casa=camara|senado` e `--so=parlamentares|cadastro|pauta|resultados|presenca`) e `php cron/limpeza_diaria.php`.

Se o site mostrar "Algo deu errado", o detalhe fica em `storage/logs/erros-AAAA-MM.log`, procurando pelo código do erro que aparece na página.

O HTTPS já é forçado pelo nginx da Locaweb. Não ponha redirecionamento por `%{HTTPS}` no `.htaccess`: o Apache recebe a conexão já sem criptografia e a regra entra em laço.
