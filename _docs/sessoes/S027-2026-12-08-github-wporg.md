# Sessão 27 — 08/12/2026 — GitHub público e edição WordPress.org

> **Resumo:** o projeto ganhou remoto público (`origin` = github.com/joaogmcorrea/wpadmintoolkit) e a release passou a incluir push + Release no GitHub com o zip. Para o diretório do WordPress.org foi criada uma edição separada, "Site Admin Toolkit" (decisão do owner: nome/slug `site-admin-toolkit`; Snippets fora só nessa edição), porque o diretório recusa plugins que executam código arbitrário e nomes genéricos começando com "WP". O código passou no Plugin Check sem erros nem avisos (v0.9.5) e foi submetido pela conta `joaogcorrea` na 0.9.6 (varredura automática: Pass; slug inicial `site-admin-toolkit`, aguardando revisão manual). Armadilhas: o upload pede atestar que o Plugin Check rodou; `phpcs:ignore` na linha anterior não cobre chamadas `$wpdb` com `prepare` aninhado — usar `phpcs:disable/enable`.

## GitHub

- O repositório estava vazio e público. O histórico inteiro foi enviado (main + 12 tags), com o ok do owner, sabendo que vão junto `_docs/` (sessões citam o cliente Contei) e `_dev/` (senha de teste do Playground, que só vale no site efêmero).
- Descrição, homepage e tópicos preenchidos com `gh repo edit`. A licença no GitHub é detectada pelo arquivo `LICENSE` na raiz (GPL v2, texto da API `gh api /licenses/gpl-2.0`).
- Regra nova (REGRAS_CONDUTA §3/§4 e skill `versionamento`): o ok para versionar inclui o push e a Release; push fora de release continua só quando o owner pedir.

## Diretório do WordPress.org

- A página de envio lista como recusa automática: "plugins that allow arbitrary code insertion/execution… PHP, JavaScript editors". A aba Snippets cai nisso; o CSS do Custom UI não (é CSS fixo do plugin, sem campo livre).
- Em vez de tirar Snippets do plugin dos clientes, o core só carrega o módulo se `class-snippets.php` existir (`WPAT_Core::has_snippets`), e `_docs/empacotar-wporg.sh` gera a edição sem esses arquivos.
- O slug sai do `Plugin Name` e não muda depois de aprovado. O text domain precisa ser igual ao slug: o script troca `'wp-admin-toolkit'` só nas chamadas de tradução (`, 'wp-admin-toolkit')`), porque o mesmo texto é o slug da página `admin.php?page=wp-admin-toolkit`, que fica igual. O arquivo principal continua `wp-admin-toolkit.php` (o guard de cópias depende dele) e o guard reconhece os dois nomes, para avisar se as duas edições estiverem no mesmo site.
- O upload da 0.9.5 foi recusado na hora: `Plugin URI` igual ao `Author URI` (os dois `joaocorrea.design`). O `Plugin URI` passou a ser o repositório no GitHub (v0.9.6) — tag não se reescreve.
- `readme.txt` (em inglês) mora em `_docs/wporg/`; a seção "External services" é exigida: HIBP Pwned Passwords (k-anonimato, 5 caracteres do SHA-1) e a API de checksums do WordPress.org.

## Plugin Check

- Rodado no Playground com `start.sh --wporg` (instala o Plugin Check e monta a edição). Primeira rodada: 89 erros e ~200 avisos; segunda, 77 (apareceram os de prefixo de variáveis globais); terceira, zero.
- Correções reais: escape (`wp_kses` com allowlist no aviso de cópias e na coluna de mídia), `wp_unslash` + `sanitize_text_field` em `$_SERVER`, `wp_delete_file`/`wp_parse_url`/`wp_is_writable`, comentários `translators:`, `Domain Path` removido (não há pasta `languages`), variáveis do `uninstall.php` com prefixo `wpat_`.
- Ignorados com justificativa (o revisor lê): consultas na tabela própria de logs (o `%i` exige WP 6.2+), hooks do núcleo reproduzidos (`menu_order`, `wp_login`, `login_redirect`, `login_footer`), redirect do link externo do Menu Editor (externo por definição), senhas/códigos TOTP nunca passam por `sanitize_text_field`, templates incluídos dentro de método (variáveis locais), segunda etapa do 2FA protegida por token próprio em vez de nonce.
- Conferido depois no Playground: as 7 abas abrem nas duas edições, a lista e o detalhe dos Logs funcionam, o Menu Editor salva um título com aspas e `&` sem barras, `debug.log` vazio.

## v1.0.0

- O owner pediu "só empacote o plugin como 1.0.0": mesmo código da 0.9.6, sem a revisão completa que a skill propõe para major. Primeiro ficou só local (commit, tag, zip): o push foi bloqueado como fora do "só empacote". Depois o owner confirmou e a 1.0.0 foi enviada, com Release no GitHub.
- A pedido do owner, a edição do diretório também foi gerada na 1.0.0 (`files/site-admin-toolkit-1.0.0.zip`, anexada à Release). Enquanto o plugin espera revisão, a página de envio mostra "Upload updated … plugin for review", que troca o pacote sem nova submissão: a 1.0.0 foi enviada por ali e a lista "Submitted files" passou a mostrar 1.0.0 acima da 0.9.6.
