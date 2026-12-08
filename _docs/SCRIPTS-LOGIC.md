# Scripts & Lógica — WP Admin Toolkit

> **Para agentes de IA — este arquivo é o MAPA do plugin.** Diz o que cada arquivo faz hoje, os contratos (options, post types, metas, transients, AJAX, hooks) e os invariantes que mordem ao mexer, no formato `⚠️ … porque …`.
> - **O código é a verdade.** Se o mapa divergir de `files/`, vale o código: corrija a linha do mapa.
> - **Como manter:** criou um arquivo ou mudou o papel de um? Edite a linha dele no mapa e a seção do módulo. Cada linha com no máximo 400 caracteres; mais de um invariante vai numa linha `| ↳ ⚠️ | … |` logo abaixo.
> - **Sem história aqui:** nada de data nem de versão como relato ("mudou na versão X", "antes era"). História mora em `_docs/sessoes/S<nnn>-….md` e no `_docs/CHANGELOG.md`; aqui entra no máximo o ponteiro `Sessão N`.
> - Versão integral anterior (com a narrativa): `_docs/arquivo/0.x/SCRIPTS-LOGIC-integral-v0.9.0.md`. Fiscal: `_docs/docs-check.py`. Orçamento deste arquivo: 100 KB.

---

## Mapa de arquivos

### Raiz do plugin (`files/`)

| arquivo | o que faz hoje · quem consome · ⚠️ principal |
|---|---|
| `wp-admin-toolkit.php` | Entry point: header do plugin, constantes `WPAT_*`, autoloader, `wpat_init()` no `plugins_loaded`, ativação (cria options default), desativação (crons, bloco do `.htaccess`) e a guarda de cópias no admin. · WordPress; `empacotar.sh` lê a versão. · ⚠️ header `Version:` e `define('WPAT_VERSION')` precisam ser iguais, porque o empacotador recusa a tag quando divergem. |
| `uninstall.php` | Limpeza total ao excluir o plugin (nenhuma, se há outra cópia instalada): sidecars e metas de imagem, options, tabela de logs, crons, user metas de Segurança/2FA, snippets (todos os status), termos, transients `wpat_*` e travas. · WordPress, com o plugin NÃO carregado. · ⚠️ toda option/tabela/cron/meta nova precisa ser espelhada aqui. |
| ↳ ⚠️ | guarda de cópia primeiro, com `return` (não `exit`: o WP ainda apaga a pasta) · CPT e taxonomia registrados localmente antes de `get_terms` (sem o plugin não existem) · snippets buscados por `post_type` no `$wpdb`, porque `post_status=any` não alcança `wpat-error`/trash · sidecars apagados antes do meta que os lista, só `<arquivo>.webp/.avif` dentro do uploads (realpath). |

### `includes/`

| arquivo | o que faz hoje · quem consome · ⚠️ principal |
|---|---|
| `class-core.php` | Singleton `WPAT_Core`: instancia os módulos em ordem fixa, menu `wp-admin-toolkit`, página com 7 abas, assets da settings page e do edit screen de snippet, AJAX `wpat_save_settings`/`wpat_get_admin_bar_items`, regra "Restringir Acesso". · Todos os módulos e templates. · ⚠️ ver "Ordem de carregamento e Core". · `has_snippets()`: Snippets é opcional. |
| ↳ ⚠️ | `WPAT_Core::user_can_access_plugin()` só em tempo de request, nunca em construtor de módulo, porque os módulos nascem dentro do construtor do Core e `get_instance()` recriaria o singleton em loop · `wpat_save_settings` aceita só `admin_panel`, `utilities`, `images`, porque módulo desconhecido gravaria `[]` por cima de uma option. |
| `class-duplicate-guard.php` | `WPAT_Duplicate_Guard`: acha outras cópias do plugin (arquivo `wp-admin-toolkit.php` + nome em `NAMES`, as duas edições, qualquer pasta), protege a exclusão delas (`pre_uninstall_plugin` apaga o `uninstall.php` da outra cópia antes de o WP incluí-lo) e avisa na tela de Plugins. · `wp-admin-toolkit.php` (admin), `uninstall.php`. · Sessão 24. |
| ↳ ⚠️ | options/snippets/logs são os mesmos para todas as cópias: o `uninstall.php` de qualquer uma apagaria os da que fica · sem conseguir apagar o arquivo, interrompe a exclusão (fail closed) · aviso no `pre_current_active_plugins`, não no `admin_notices` (o "Ocultar Admin Notices" o esvazia) |

### `includes/modules/`

| arquivo | o que faz hoje · quem consome · ⚠️ principal |
|---|---|
| `class-admin-panel.php` | `WPAT_Admin_Panel`: CSS "Custom Interface" no `admin_head`, classe `wpat-custom-ui-active` no body, logo da admin bar, captura e ocultação de nós da admin bar por role. · Option `wpat_admin_panel`; `admin.css` (accent), `partials/admin-panel.php`. · ⚠️ a captura só grava o transient quando ele está ausente, porque gravar a cada pageview é write no hot path. |
| `class-menu-editor.php` | `WPAT_Menu_Editor`: captura o menu original, aplica ocultar/renomear/ícones/custom items/ordem (flat ou grupos Smart), 5 AJAX do editor, Smart Renaming. · `admin.js` (MenuEditor), `admin-menu-groups.js`, `partials/menu-editor.php`. · ⚠️ toda leitura/escrita escolhe a option pelo flag `wpat_smart_rename_enabled` (Sessão 3). |
| ↳ ⚠️ | `$menu` não está ordenado no `admin_menu`: `sort_like_core()` (uksort + filtro `menu_order`) antes de capturar/reordenar · a ordem final é travada nos filtros `custom_menu_order`/`menu_order` (WooCommerce reordena depois, Sessão 26) · custom items pelo id HTML `menu-custom-<id>` (`$menu[5]`) e slug único (Sessão 20/26) · captura só p/ `manage_options`. |
| `class-utilities.php` | `WPAT_Utilities`: upload de SVG com sanitizador por allowlist, ocultar admin notices por role, fechar comentários (`pre_option_*`), URL de login customizada, auto-ocultar Comentários no Menu Editor. · Option `wpat_utilities`; `partials/utilities.php`. · ⚠️ `wp-login.php` só é carregado no `wp_loaded`, nunca antes do `init` (Sessão 22). |
| ↳ ⚠️ | SVG: `LIBXML_NONET`, nunca `LIBXML_NOENT` (XXE) · comparar por `localName` minúsculo e remover atributos com `removeAttributeNode`, porque prefixo/namespace escapava da checagem (Sessão 18, Sessão 19). |
| `class-snippets.php` | `WPAT_Snippets`: CPT `wpat_snippet` (PHP/CSS/JS), engine no `init` @1 (eval do PHP, fila de impressão CSS/JS), crash protection, single-use com trava atômica, safe mode, metaboxes do editor nativo, 5 AJAX da lista, import/export JSON. · `partials/snippets.php`, `snippets-list.js`, script inline do edit screen (via Core). · ⚠️ ver seção Snippets. |
| ↳ ⚠️ | `capability_type` próprio (`wpat_snippet`/`wpat_snippets`) com caps primitivos = `manage_options`, porque mapear meta caps para `manage_options` tira do admin o acesso ao site todo (Sessão 19) · validar sintaxe com `token_get_all(TOKEN_PARSE)`, nunca `eval('return;…')` (Sessão 18). |
| `class-image-optimizer.php` | `WPAT_Image_Optimizer`: gera sidecars `.webp`/`.avif` ao lado de cada arquivo do anexo (upload, regeneração, lote), entrega via `<picture>`, coluna e ação na Biblioteca, log e totais, 5 AJAX. · Core (save `images`, `get_js_config`), `images.js`, `partials/images.php`, `uninstall.php`. · ⚠️ nunca alterar nem apagar o original e as miniaturas do WP. |
| ↳ ⚠️ | Toda gravação de meta passa por `write_meta()`, porque `wpat_images_stats` é delta do meta · `on_generate_metadata` nunca quebra o upload (try/catch, devolve o metadata) · não reaproveitar o `WP_Image_Editor` depois de `save()` · sidecar só vale com `filesize > 0` (Sessão 21). |
| `class-image-editor-imagick.php` | `WPAT_Image_Editor_Imagick`: no `_save` remove todos os metadados (EXIF/XMP/IPTC/comentários) e mantém só o perfil ICC. · Injetado via `filter_image_editors` só durante a gravação de sidecars. · ⚠️ classe declarada dentro de `if (class_exists('WP_Image_Editor_Imagick', false))`, porque a classe-mãe só existe depois do require do core. |
| `class-image-editor-gd.php` | `WPAT_Image_Editor_GD extends WP_Image_Editor_GD`: converte paleta → truecolor (com alfa) antes de salvar WebP/AVIF. · Mesmo filtro, só na sessão de codificação. · ⚠️ declaração condicional igual à do Imagick; sem a conversão, GIF e PNG de 8 bits saem com 0 byte. |
| `class-system-logs.php` | `WPAT_System_Logs`: tabela `{prefix}wpat_logs` (dbDelta), registro de atividades, e-mails e erros PHP, retenção por cron, 5 AJAX, API `WPAT_System_Logs::log()`. · Segurança e 2FA chamam `log()`; `logs.js`, `partials/logs.php`. · ⚠️ é o primeiro módulo carregado (handler de erros cedo). |
| ↳ ⚠️ | Erros PHP vão para buffer e só são gravados no shutdown, porque o handler pode disparar no meio de uma query do `$wpdb` · toda gravação salva e restaura o estado do `$wpdb` (insert_id, rows_affected, last_error) · hooks só para grupos ligados · nada derruba o site (try/catch + `suppress_errors`). |
| `class-security.php` | `WPAT_Security`: força bruta por IP, erros de login mascarados, anti-enumeração, XML-RPC e senhas de aplicativo, bloco PHP no `uploads/.htaccess`, integridade do núcleo (cron), senha forte/vazada (HIBP), alertas por e-mail, 5 AJAX. · 2FA (API estática), `security.js`, `partials/security.php`, `uninstall.php`. |
| ↳ ⚠️ | Hooks de login no construtor, nunca no `init` · bloquear IP exige tirar os autenticadores do core no `authenticate` @1 e reforçar o erro @`PHP_INT_MAX`, porque o core @20 ignora um `WP_Error` recebido (Sessão 22) · callbacks fail-open · arquivo incluível sozinho (uninstall). |
| `class-two-factor.php` | `WPAT_Two_Factor`: TOTP (RFC 6238) com segredo cifrado, códigos de recuperação, dispositivos lembrados, etapa de código no login (`action=wpat_2fa`), cadastro forçado por função com prazo, seção do perfil, coluna na lista de usuários, 7 AJAX. · `two-factor.js`, `wpat-qrcode.js`, `partials/security-2fa.php`. |
| ↳ ⚠️ | Fail closed para quem tem 2FA ativo, fail-open para quem não tem · `wp_login` @-100000, antes de qualquer outro callback, porque na 1ª etapa o login ainda não aconteceu · sem `__()` em `get_settings()`/sanitize, porque rodam no `plugins_loaded` e carregam o textdomain cedo demais (Sessão 22). |

### `templates/` e `templates/partials/`

| arquivo | o que faz hoje · quem consome · ⚠️ principal |
|---|---|
| `admin-page.php` | Layout da settings page: sidebar de abas, cabeçalho e `switch` que inclui o partial da aba. · `WPAT_Core::render_admin_page()` (variáveis `$tabs`, `$current_tab`, `$options`, `$roles`). · ⚠️ aba nova = entrada em `$tabs` no Core + `case` aqui. |
| `partials/admin-panel.php` | Aba Admin Panel: toggle Custom Interface, logo (Media Library), itens da admin bar (lista via AJAX) e roles. · `#wpat-form data-module="admin_panel"` → auto-save do `admin.js`. |
| `partials/menu-editor.php` | Aba Menu Editor: toggle Smart Renaming, contêiner do editor (montado pelo `admin.js` via AJAX), "Aplicar Para" e modais (novo grupo, novo link, editar item, ícone, ocultar por role). · `admin.js` (MenuEditor). · ⚠️ lê a option conforme `wpat_smart_rename_enabled`. |
| `partials/utilities.php` | Aba Utilities: SVG, nota que aponta a conversão WebP para a aba Imagens, admin notices + roles, comentários, visibilidade em buscadores (`blog_public`), URL de login com preview, Restringir Acesso. · `#wpat-form data-module="utilities"` → auto-save do `admin.js`. |
| `partials/security.php` | Aba Segurança (`#wpat-security`): login, exposição de dados, arquivos, senhas, alertas; inclui `security-2fa.php` no fim. · `security.js` (campos `data-wpat-sec-setting`). · ⚠️ não usar `#wpat-form`, `.wpat-main-toggle`, `.wpat-suboption`, `.wpat-save-btn`, porque o `admin.js` salvaria pelo endpoint genérico. |
| `partials/security-2fa.php` | Seção 2FA da aba Segurança (`#wpat-2fa-settings`): ligar, funções obrigatórias, prazos, política XML-RPC, contadores. · `two-factor.js` (`wpat_2fa_save_settings`). · ⚠️ mesmas classes proibidas; fica fora do `#wpat-security` para os handlers do `security.js` não pegarem os campos. |
| `partials/images.php` | Aba Imagens (`#wpat-images-app`): form de configurações (`#wpat-form data-module="images"`), lote com progresso, log. · `admin.js` (auto-save) + `images.js`. · ⚠️ checkbox-ponte `#wpat-images-save-bridge` sem `name`; lote e log ficam fora do form. |
| `partials/snippets.php` | Aba Snippets: lista custom (busca, filtros tipo/escopo/tag, toggle, bulk, import/export, banner de safe mode); "Adicionar" leva a `post-new.php?post_type=wpat_snippet`. · `snippets-list.js`. · ⚠️ não abrir wrapper `.wpat-wrap` (o layout já abre). |
| `partials/logs.php` | Aba Logs (`#wpat-logs`): sub-abas Atividades/E-mails/Erros/Configurações, filtros, tabelas vazias, modal de detalhes. · `logs.js` preenche por AJAX. · ⚠️ mesmas classes proibidas do `admin.js`. |

### `assets/js/`

| arquivo | o que faz hoje · quem consome · ⚠️ principal |
|---|---|
| `admin.js` | `WPAdminToolkit` da settings page: auto-save de `#wpat-form` (`wpat_save_settings`), media picker do logo, itens da admin bar, MenuEditor (drag & drop, grupos, custom items, ícones, ocultar, A-Z, auto-save sem reload, Smart). · `wpatAdmin`. · ⚠️ escuta `#wpat-form`, `.wpat-main-toggle`, `.wpat-suboption`, `.wpat-save-btn` globalmente; modal do editor fecha só a si (`closeModal`). |
| ↳ ⚠️ | `getDomHiddenSlugs()` tira a classe `.collapsed` dos grupos antes de medir, porque grupo recolhido parecia "oculto por CSS" e o auto-save apagava itens (Sessão 20) · há código de UI WebP (`initWebpToggle`, `.wpat-webp-options`) sem markup correspondente: inerte. |
| `admin-menu-groups.js` | Em toda tela admin com grupos: injeta headers colapsáveis no `#adminmenu`, marca itens com `data-group`, guarda o estado recolhido em `localStorage['wpat_collapsed_groups']`. · `wpatMenuGroups.groups`. · ⚠️ itens do grupo = `<li>` com a classe `wpat-group-<id>` gravada pelo PHP, nunca casados pelo href (Sessão 25); valor não-array no localStorage é descartado. |
| `snippets-list.js` | Lista de snippets: filtros live (busca, tipo, escopo, tag), toggle inline, bulk, import (multipart), export (form POST). · `wpatAdmin.nonce` (`wpat_nonce`). · ⚠️ linha sem `data-type` conta como `php`. |
| `images.js` | Aba Imagens: dispara `change` na ponte para o auto-save, lote (`scan`/`process_batch`/`remove_all`) com Pausar/Continuar/Cancelar, log. · `wpatAdmin` + `wpatImages`. · ⚠️ o estado do lote vive no meta de cada anexo; o JS só repete chamadas. |
| `logs.js` | Aba Logs: listas por AJAX com filtros/paginação/ordenação, modal, export CSV, limpar por tipo, auto-save das configurações, hash `#logs-<tipo>`. · `wpatLogs`. · ⚠️ texto de log só via `.text()`/atributos; corpo HTML de e-mail só num `<iframe sandbox>` via `srcdoc`. |
| `security.js` | Aba Segurança: auto-save (`wpat_security_save_settings`), lista de IPs bloqueados (desbloquear/limpar), integridade sob demanda, e-mail de teste. · `wpatSecurity`. · ⚠️ usuário tentado e nomes de arquivo vêm do atacante: só `.text()`, nunca `.html()`. |
| `two-factor.js` | JS puro (sem jQuery) para três telas: etapa do login (QR, códigos, teclado numérico), perfil (ativar, reconfigurar, desativar, códigos, dispositivos, reset por admin) e seção 2FA da aba Segurança. · `wpat2FA`, `wpatQR`. · ⚠️ sem jQuery porque o `wp-login.php` não o carrega; o único `innerHTML` é o SVG do `wpatQR`. |
| `wpat-qrcode.js` | Gerador de QR (ISO/IEC 18004) sem dependências: modo byte, nível M, versões 1–10 (≤ 213 bytes). API `wpatQR.encode/toCanvas/toSvg`. · `two-factor.js`. · ⚠️ o QR do segredo nunca pode vir de serviço externo; o servidor limita issuer/conta para a URI caber na versão 10. |

### `assets/css/`

| arquivo | o que faz hoje · quem consome · ⚠️ principal |
|---|---|
| `admin.css` | Visual da settings page (estilo Branda, prefixo `.wpat-`), variáveis de accent em `.wpat-wrap` com override em `body.wpat-custom-ui-active .wpat-wrap`. · Settings page; os CSS de aba herdam `--wpat-accent`. · ⚠️ accent só via `var(--wpat-accent*)`; replace global do hex troca também a declaração da variável e cria referência circular (Sessão 15). |
| `admin-menu-groups.css` | Headers de grupo no sidebar nativo (expandido e folded), com as cores nativas do WP e sem accent. · Toda tela admin com grupos. · ⚠️ nada de `overflow` no `#adminmenuwrap`, porque corta os submenus (Sessão 13). |
| `snippets.css` | Lista de snippets e metaboxes do edit screen (badges de tipo/escopo, empty state, banner de safe mode, CodeMirror). · Settings page (todas as abas) e edit screen do CPT, pelo Core. |
| `images.css` | Aba Imagens (lote, progresso, log, ajuda), escopado em `#wpat-images-app` / `.wpat-img-*`. · Só na aba `images`. |
| `logs.css` | Aba Logs (sub-abas, filtros, tabelas, modal), escopado em `.wpat-logs`. · Só na aba `logs`. |
| `security.css` | Aba Segurança, escopado em `.wpat-security`. · Só na aba `security`. · ⚠️ a coluna direita tem ~300px numa tela de 1024px: nada de largura fixa maior fora de wrapper com rolagem. |
| `two-factor.css` | 2FA em quatro escopos: `.wpat-2fa-login`, `.wpat-2fa-profile`, `.column-wpat_2fa`/`.wpat-2fa-badge`, `.wpat-2fa-settings`. · Login (dep. `login`), perfil, lista de usuários, aba Segurança. |

### Ferramentas fora do plugin

| arquivo | o que faz hoje · quem consome · ⚠️ principal |
|---|---|
| `_dev/playground/start.sh` | Sobe o WordPress Playground (CLI 3.1.59, PHP 8.3, SQLite) em `127.0.0.1:9400` com o plugin montado de uma CÓPIA de `files/` em `~/Library/Caches/wpat-playground/plugin` (sem `.DS_Store` nem `*.zip`); gera as imagens de teste. · `.claude/launch.json` → `wpat-playground`. · ⚠️ nunca montar `files/` direto: "Excluir plugin" no WP de teste apagaria o código-fonte. |
| `_dev/playground/blueprint.json` | Passos do Playground: `WP_DEBUG`/`WP_DEBUG_LOG`, ativa o plugin, cria `author1`/`editor1`, abre na página do plugin. · `start.sh`. · Site efêmero: cada start é um WordPress zerado. |
| `_dev/playground/blueprint-woo.json` + `mu/wpat-test-badges.php` | Modo `start.sh --woo` (launch `wpat-playground-woo`): instala o WooCommerce e cria menus com badge aninhado e ícone SVG branco, para testar o Menu Editor. |
| `_dev/playground/blueprint-wporg.json` | Modo `start.sh --wporg` (launch `wpat-playground-wporg`): monta a edição WordPress.org (`empacotar-wporg.sh --dev`) e ativa o Plugin Check (Ferramentas → Plugin Check). |
| `_dev/playground/mu/wpat-test-helper.php` | MU-plugin de teste: `?wpat_test_as=<login>` troca de usuário sem senha; `?wpat_test_dump=<ação>` inspeciona e prepara estado (options, posts, snippets, logs, anexos, cron, mail, usuários `tfa_*`). · `start.sh` monta em `mu-plugins`. · ⚠️ só responde em `127.0.0.1:9400`/`localhost:9400` e nunca entra no pacote. |
| `_dev/playground/testimg/gen.php` | Gera com GD as imagens-base de teste (foto 3000×2000, PNG, logo, JPG de 1 KB, GIF). · `start.sh`, saída em `~/Library/Caches/wpat-playground/testimg`, servida em `/wp-content/wpat-testimg/`. |
| `_dev/playground/testimg/mk.py` | Injeta EXIF/GPS/XMP/comentário e Orientation 6 nos JPEGs e monta um GIF animado de 2 quadros. · `start.sh`, depois do `gen.php`. |
| `_dev/playground/README.md` | Como subir o ambiente, requisitos (Node em `~/.local/node`, PHP com GD, Python 3) e lista de ações do helper. |
| `_docs/docs-check.py` | Fiscal dos docs (só stdlib, Python 3.9+): orçamentos em bytes, linha > 400 caracteres e história neste mapa, entrada do CHANGELOG, rascunhos, sessões, ponteiros, versão × CHANGELOG × tag × zip; `--regenerar` reescreve o índice do MEMORIA.md. · `/fechar-sessao`, `versionamento`. · ⚠️ só propõe: vermelho não fecha sessão nem versiona sem o owner aceitar. |
| `_docs/empacotar.sh` | Gera `files/wp-admin-toolkit-X.Y.Z.zip` com `git archive` da tag `vX.Y.Z:files`, tudo sob a pasta `wp-admin-toolkit/`, e apaga o zip anterior (fica um só; `files/*.zip` está no `.gitignore`). · Release. · ⚠️ recusa se a tag não existe ou se `Version`/`WPAT_VERSION` dentro dela divergem; mudanças depois da tag não entram. |
| `_docs/empacotar-wporg.sh` + `_docs/wporg/readme.txt` | Edição WordPress.org: `files/site-admin-toolkit-X.Y.Z.zip` (tag) ou `--dev` (`files/`). Sem Snippets, nome "Site Admin Toolkit", text domain `site-admin-toolkit` só no gettext, `readme.txt`. · ⚠️ arquivo principal e slug da página não mudam; o guard fica fora da troca de nome. |

---

## Ordem de carregamento e Core

### Boot
1. `plugins_loaded` (p10) → `wpat_init()` → `WPAT_Core::get_instance()`.
2. Construtor do Core: `load_modules()`, depois `init_hooks()`.
3. Módulos, nesta ordem (chave em `$this->modules`, lida por `WPAT_Core::get_module($name)`): `logs` → `security` → `two_factor` → `admin_panel` → `menu_editor` → `utilities` → `snippets` → `images`.

- ⚠️ Logs primeiro, porque o handler de erros PHP precisa estar instalado antes de os outros módulos dispararem avisos.
- ⚠️ Segurança e 2FA antes do Utilities, porque registram hooks de login no construtor e a URL de login customizada desvia o request de login; a ordem é mantida por garantia mesmo com o `wp-login.php` carregado no `wp_loaded`.
- ⚠️ Logs, Segurança e 2FA enfileiram assets no `admin_enqueue_scripts` @20, porque são construídos antes de o Core registrar os próprios hooks (@10) e precisam vir depois do `wpat-admin`.

### Autoloader
- `spl_autoload_register`: `WPAT_X_Y` → tira o prefixo, minúsculas, `_` → `-` → procura `includes/class-x-y.php` e depois `includes/modules/class-x-y.php`.
- Exemplos: `WPAT_Admin_Panel` → `includes/modules/class-admin-panel.php`; `WPAT_Image_Editor_GD` → `includes/modules/class-image-editor-gd.php`.
- ⚠️ classe e arquivo precisam seguir a convenção, porque o autoloader falha em silêncio e o erro só aparece no primeiro uso.

### Constantes
```php
WPAT_VERSION  // versão atual — igual ao header "Version:" do plugin
WPAT_FILE     // caminho absoluto do arquivo principal
WPAT_PATH     // diretório do plugin (com barra)
WPAT_URL      // URL do plugin (com barra)
WPAT_BASENAME // basename do plugin
// Opcionais, definidas pelo dono do site no wp-config.php:
WPAT_SAFE_MODE   // true → nenhum snippet roda (PHP, CSS e JS)
WPAT_DISABLE_2FA // true → 2FA desligado (emergência)
```

### Ativação e desativação
- **Ativação** (só cria o que não existe): `wpat_admin_panel`, `wpat_menu_editor` (inclui `apply_to_roles`), `wpat_utilities` com defaults, e `wpat_images` via `WPAT_Image_Optimizer::build_initial_options()`; depois `flush_rewrite_rules()`.
- ⚠️ `wpat_images` é calculado antes do loop criar `wpat_utilities`, porque a migração lê as chaves `webp_*` antigas do Utilities e detecta suporte a AVIF.
- `wpat_security`, `wpat_2fa` e `wpat_logs` não são criadas na ativação: os módulos usam `get_defaults()` até o primeiro save.
- **Desativação:** `flush_rewrite_rules()`, `wp_clear_scheduled_hook('wpat_logs_purge')`, `WPAT_Security::deactivate()` (cron de integridade + bloco do `uploads/.htaccess`). Os dois crons se reagendam no `init` e o bloco volta pelo `maybe_sync_uploads_htaccess` ao reativar.

### Hooks do Core
| Hook | Prioridade | Método | Faz |
|---|---|---|---|
| `admin_menu` | 10 | `add_admin_menu()` | Registra a página (só se `current_user_can_access_plugin()`) |
| `admin_enqueue_scripts` | 10 | `enqueue_admin_assets($hook)` | Assets da settings page e do edit screen do CPT |
| `admin_enqueue_scripts` | 99 | `enqueue_menu_groups_assets()` | Grupos colapsáveis em toda tela admin (condicional) |
| `wp_ajax_wpat_save_settings` | — | `ajax_save_settings()` | Save genérico de `admin_panel`, `utilities`, `images` |
| `wp_ajax_wpat_get_admin_bar_items` | — | `ajax_get_admin_bar_items()` | Devolve o transient `wpat_admin_bar_nodes` |

### Página de configurações
- Slug `wp-admin-toolkit`; hook de tela `toplevel_page_wp-admin-toolkit`; cap `manage_options`; ícone `dashicons-admin-tools`; posição 80.
- Abas (`?tab=`, nesta ordem): `admin-panel` (padrão), `menu-editor`, `utilities`, `security`, `images`, `snippets`, `logs`.
- `$options` entregue ao template: `admin_panel`, `menu_editor` (option escolhida pelo flag smart), `utilities`, `images` (`WPAT_Image_Optimizer::get_options()`); `$roles` = `wp_roles()->get_names()`.
- Snippets são editados no edit screen nativo (`post.php` / `post-new.php`); não existe subpágina oculta.

### Assets
| Handle | Arquivo | Onde carrega | Quem enfileira |
|---|---|---|---|
| `wpat-snippets` (CSS) | `snippets.css` | Settings page (todas as abas) e edit screen do CPT | Core |
| `wpat-admin` (CSS+JS) | `admin.css`, `admin.js` | Settings page; JS depende de `jquery`, `jquery-ui-sortable`, `wp-util`; + `wp_enqueue_media()` | Core |
| `wpat-snippets-list` | `snippets-list.js` | Aba `snippets` | Core |
| `wpat-images` (CSS+JS) | `images.css`, `images.js` | Aba `images` (localiza `wpatImages`) | Core |
| `wpat-snippet-edit` | inline, sem `src` | Edit screen do CPT (+ `wp_enqueue_code_editor` por tipo) | Core |
| `wpat-menu-groups` (CSS+JS) | `admin-menu-groups.*` | Toda tela admin, se a option ativa tem `enabled` e `groups` | Core @99 |
| `wpat-logs` (CSS+JS) | `logs.*` | Aba `logs` | Logs @20 |
| `wpat-security` (CSS+JS) | `security.*` | Aba `security` | Segurança @20 |
| `wpat-two-factor` (CSS+JS) + `wpat-qrcode` | `two-factor.*`, `wpat-qrcode.js` | Perfil, `users.php`, aba `security`, etapa do login | 2FA @20 / login |
| `wpat-images-media` (CSS+JS) | inline | `upload.php` (Biblioteca) | Imagens |

- ⚠️ `wp_enqueue_code_editor` é chamado uma vez por tipo (css, js, php — PHP por último), porque cada chamada enfileira os linters daquele tipo e `wp.codeEditor.defaultSettings` precisa terminar como PHP. Syntax highlighting desligado no perfil → `settings: null` e fica a textarea.
- ⚠️ `enqueue_menu_groups_assets()` lê a option ativa pelo flag smart, porque ler só `wpat_menu_editor` sumia com os grupos do modo Smart (Sessão 3).

### Objetos JS localizados
```js
wpatAdmin = {                       // handle wpat-admin (settings page)
  ajaxUrl, nonce,                   // nonce = wp_create_nonce('wpat_nonce')
  isSmartRenameEnabled: bool,
  strings: { saving, saved, error, selectImage, useImage, confirmDelete, saveButton,
             invalidFormat, noItems, noItemsFound, loadError }
}
wpatMenuGroups = { groups: [...] }  // groups da option ativa do Menu Editor
wpatImages = { batchSize, strings: {...}, statusLabels: {...} }   // aba images
window.wpatSnippetEditor = { settings: { php, css, js } | null }  // edit screen do CPT
// wpatLogs, wpatSecurity, wpat2FA, window.wpatImagesMedia: ver seções dos módulos
```

### `asset_version($relative_path)`
- `filemtime()` do arquivo quando `WP_DEBUG` está ligado (e o arquivo existe); senão `WPAT_VERSION`. Evita cache em dev sem poluir a query string em produção.
- Existe no Core (privado) e em cópias próprias em Logs, Segurança e 2FA. Handles inline (`wpat-snippet-edit`, `wpat-images-media`) usam `WPAT_VERSION`.

### Restringir Acesso ao Plugin
- Fonte da verdade: `WPAT_Core::current_user_can_access_plugin()` (público); atalho estático `WPAT_Core::user_can_access_plugin()`. Os módulos usam um wrapper que libera se o Core não existir.
- Ordem de avaliação: `restrict_access_enabled` OFF → libera; `restrict_access_only_current_user` ON → só passa `restrict_access_user_id` (0 = fail-open); senão bloqueia quem tem alguma role de `restrict_access_roles` (lista vazia = libera).
- Onde vale:
  - menu: `add_admin_menu()` não registra a página (a URL cai no "sem permissão" do WP);
  - `render_admin_page()`: `wp_die` 403 (defesa em profundidade);
  - AJAX do Core, Menu Editor, Snippets, Imagens, Logs, Segurança e as ações de admin do 2FA (`wpat_2fa_save_settings`, `wpat_2fa_admin_reset`): JSON 403 "Sem acesso ao plugin.";
  - downloads (`wpat_export_snippets`, `wpat_logs_export`): `wp_die` 403;
  - telas nativas do CPT (`load-post.php`, `load-post-new.php`, `load-edit.php`, `load-revision.php`) → `WPAT_Snippets::guard_native_screens()` (`wp_die` 403) e, de novo, no `save_metaboxes`.
- ⚠️ cada endpoint rechecа a regra, porque o nonce vale 12–24h e um admin restringido com a página aberta continuaria salvando (até removendo a própria restrição).
- `restrict_access_user_id` é capturado no save quando "apenas usuário atual" está ON; com ele OFF o id anterior é preservado. Usuário salvo que não existe mais → libera (senão ninguém entraria).
- O save recusa (mensagem no toast) roles que incluem a do próprio usuário (ele se trancaria fora) e "Ocultar Admin Notices" ligado sem nenhuma role (lista vazia = todas).

### Endpoint genérico `wpat_save_settings`
- Checa nonce `wpat_nonce` + `manage_options` + restrição. `module` ∈ {`admin_panel`, `utilities`, `images`}; `menu_editor` → erro "Use o endpoint dedicado"; outro → "Módulo inválido.".
- `settings` passa por `wp_unslash` antes do sanitize, porque o WP aplica magic quotes em `$_POST`.
- `admin_panel`: bool/absint/`sanitize_text_field`/`sanitize_key`. `utilities`: ver Utilities. `images`: `WPAT_Image_Optimizer::sanitize_options()`.
- `search_engine_visible` (aba Utilities) grava direto `blog_public` (1/0) e não entra em `wpat_utilities`.
- ⚠️ a option é regravada inteira com o que a tela mandou: chave ausente no POST vira false/vazio.

---

## Módulo Admin Panel

`includes/modules/class-admin-panel.php` · classe `WPAT_Admin_Panel` · option `wpat_admin_panel` lida no construtor.

### Hooks registrados
| Hook | Prioridade | Condição | Faz |
|---|---|---|---|
| `admin_head` | 999 | `custom_interface_enabled` | `<style id="wpat-custom-interface">`: sidebar 220px `#2d343c`, conteúdo deslocado, padding da admin bar, esconde welcome panel e site health do dashboard |
| `admin_body_class` | 10 | sempre (devolve intacto se OFF) | Adiciona `wpat-custom-ui-active` |
| `admin_head` + `wp_head` | 10 | `admin_bar_logo` | `<style id="wpat-admin-bar-logo">`: logo da admin bar = imagem (`full`), esconde o submenu do logo |
| `admin_bar_menu` | 999 | sempre | Nós de 1º nível com título → transient `wpat_admin_bar_nodes` (1h), só se ausente |
| `admin_bar_menu` | 9999 | sempre (sai se lista vazia; o snapshot `wpat_admin_bar_nodes` só é gravado no admin, fora de AJAX, por admin) | Remove `admin_bar_items` para quem tem role em `admin_bar_roles` (`guest` = visitante deslogado) |

### Contrato — `wpat_admin_panel`
```php
[
    'custom_interface_enabled' => bool,
    'admin_bar_logo'           => int,      // attachment ID (0 = sem logo)
    'admin_bar_items'          => string[], // ids de nós da admin bar a ocultar (o save só troca a lista se o form mandou admin_bar_items_loaded = a lista carregou; id salvo fora do snapshot aparece marcado)
    'admin_bar_roles'          => string[], // roles afetadas (vazio = ninguém)
]
```

### Accent da settings page
- `.wpat-wrap` declara `--wpat-accent: #2271b1`, `--wpat-accent-hover: #135e96`, `--wpat-accent-tint: rgba(34,113,177,.2)` (azul do WP).
- `body.wpat-custom-ui-active .wpat-wrap` troca para `#4a0ff9`, `#3d0dca`, `rgba(74,15,249,.2)` (violeta do design system).
- Os CSS de aba (`images`, `logs`, `security`, `snippets`, `two-factor`) consomem `var(--wpat-accent)`; `admin-menu-groups.css` não usa accent.
- ⚠️ a classe é server-side: o novo accent só aparece depois de recarregar a página.
- ⚠️ ao trocar o hex, editar só as declarações; replace global cria `--wpat-accent: var(--wpat-accent)` (Sessão 15).

---

## Módulo Menu Editor

`includes/modules/class-menu-editor.php` · classe `WPAT_Menu_Editor` · o construtor lê o flag e carrega `wpat_menu_editor_smart` ou `wpat_menu_editor`.

### Hooks registrados
| Hook | Prioridade | Método | Faz |
|---|---|---|---|
| `admin_menu` | 9999 | `capture_menu()` | Snapshot do menu original → transient `wpat_original_menu` |
| `admin_menu` | 99999 | `apply_customizations()` | Ocultar, renomear, ícones, custom items, ordem |
| `custom_menu_order` / `menu_order` | `PHP_INT_MAX` | `filter_*` | Devolvem a ordem final de `$menu` quando reordenamos (senão passam direto) |
| `wp_ajax_wpat_get_menu_structure` | — | `ajax_get_menu_structure()` | Snapshot + estado atual para o editor |
| `wp_ajax_wpat_save_menu` | — | `ajax_save_menu()` | Salva na option do modo atual |
| `wp_ajax_wpat_reset_menu` | — | `ajax_reset_menu()` | Flag false, apaga as duas options e o transient |
| `wp_ajax_wpat_apply_smart_rename` | — | `ajax_apply_smart_rename()` | Liga o Smart (reusa ou gera a estrutura) |
| `wp_ajax_wpat_toggle_smart_rename` | — | `ajax_toggle_smart_rename()` | `enabled=true` → igual ao apply; `false` → só desliga o flag |

Todos os AJAX: nonce `wpat_nonce` + `manage_options` + `deny_if_no_plugin_access()` (JSON 403).

### Contrato — `wpat_menu_editor` (modo flat) e `wpat_menu_editor_smart` (modo Smart), mesmo schema
```php
[
    'enabled'        => int,       // 1 = aplica; ausente/0 = nada é aplicado
    'menu_order'     => string[],  // flat: refs (slugs e ids custom_<ts>) na ordem do editor
    'hidden_items'   => [ ref => string[] ], // [] = oculto p/ todas as roles; [roles] = só p/ elas; chave ausente = visível
    'renamed_items'  => [ ref => string ],   // submenu como 'pai::sub'
    'icon_changes'   => [ slug => 'dashicons-…' ], // só itens de 1º nível
    'groups'         => array[],   // ver schema do grupo
    'custom_items'   => [ [ 'id' => 'custom_<ts>', 'type' => 'link|separator|label',
                            'title', 'icon', 'url', 'group' ] ],
    'apply_to_roles' => string[],  // vazio = aplica p/ todos; senão só p/ essas roles
    'known_items'    => string[],  // só Smart: slugs de 1º nível conhecidos (ver auto_grouped_refs)
    'last_modified'  => string,    // current_time('mysql'), conferido após o save
]
```

### Schema de cada grupo em `groups[]`
```php
[
    'id'           => string,   // sanitize_key; Smart usa loja|blog|site|plugins|configuracoes
    'label'        => string,   // texto do header (maiúsculas por convenção)
    'icon'         => string,   // classe dashicon
    'items'        => string[], // refs na ordem de exibição (slugs e ids custom_<ts>)
    'collapsed'    => bool,     // estado inicial; o real fica no localStorage do navegador
    'sort_alpha'   => bool,     // true = itens A-Z pelo título (já renomeado) em runtime
    'hidden_roles' => string[], // OPCIONAL: ausente = visível; [] = oculto p/ todos; [roles] = oculto p/ elas
]
```

### Option auxiliar e transient
- `wpat_smart_rename_enabled` (bool): modo global. true → `wpat_menu_editor_smart`; false → `wpat_menu_editor`.
- `wpat_original_menu` (transient, `DAY_IN_SECONDS`): lista de `{type: menu|separator, id, title, badge, title_raw, capability, slug, icon, position, classes, submenu[]}` — `title` em texto puro, `badge` = número do contador (ou `''`). Apagado pelo reset (o save não apaga: ligar o Smart logo depois de um save precisa dele).

### Captura (`capture_menu`)
- Só para `manage_options`: o snapshot é global e o menu de um editor faria o save do admin apagar slugs dos grupos.
- Ordena uma cópia com `sort_like_core()`: uksort + `menu_order` se `custom_menu_order` (mesmo critério do `sort_menu()` do core).
- Badge = `<span>` com `awaiting-mod|update-plugins|menu-counter|count-N`, aninhado; o fim é achado contando `<span>`/`</span>` (`split_title_badges`).
- Separator = classe `wp-menu-separator` em `$item[4]` (ou título e slug vazios): os nativos têm slug.
- Aplica `current_user_can()` em itens e submenus, espelhando o filtro do WP (Sessão 4).

### Aplicação (`apply_customizations`)
- Sai se `enabled` vazio ou se `apply_to_roles` não casa com o usuário.
- Ordem: 1 ocultar → 2 renomear (mantém os badges do título original) → 3 ícones → 4 custom items → 5 reordenar (Smart → `apply_group_structure`; flat com `menu_order` → `apply_flat_order`) → 6 `final_menu_order` para os filtros do core.
- **Flat:** refs salvas primeiro, o resto no fim na ordem visual do WP. Separators nativos reinseridos ancorados ao item visível anterior: nunca no início, nunca dois seguidos, nunca no fim. Slug duplicado: só a 1ª ocorrência.
- **Smart:** grupos na ordem salva; grupo com `hidden_roles` aplicável some inteiro (itens consumidos); `sort_alpha` pelo título limpo sem acento (`remove_accents`, igual ao `localeCompare` do editor); item novo (fora dos grupos e de `known_items`) entra no fim do grupo padrão (`auto_grouped_refs`, mesmo se o grupo está oculto p/ o usuário; grupo padrão inexistente → OUTROS) com o rótulo da estrutura se não tem renome (`auto_renames`, também no editor); sem separators entre grupos (Sessão 12); item fora de grupo vai pro fim com a classe do grupo virtual `wpat-outros` ("OUTROS", `get_sidebar_groups()` → Core); custom item só com `custom_items[].group` (legado) no fim do grupo.
- ⚠️ cada item agrupado ganha a classe `wpat-group-<id>` em `$menu[4]` (`class` do `<li>`): o `admin-menu-groups.js` monta headers por ela, porque casar pelo href puxava itens de outro grupo (Sessão 25).
- **Custom items:** posição = maior inteira + 1 (cast `int`); cap `read`; separator/label fora do `$menu`; rename/ícone/ocultar chaveados pelo id aplicados aqui; link externo → slug `wpat-ext-<id>` (página oculta que redireciona no `load-<hook>`); interno → URL + `wpat_link=<id>` (slug nunca igual a um nativo; slug de página vira `admin.php?page=`).

### Save (`ajax_save_menu`)
- Recebe um JSON único em `menu_data` (`stripslashes` + `json_decode`); cada chave tem sanitizador próprio.
- `reconcile_custom_items_with_groups()`: o grupo cujo `items[]` contém o id vira `custom_items[].group`; ids no formato `custom_<10+ dígitos | 13 hex>` sem custom item correspondente saem de `groups` e `menu_order`.
- Grava na option do modo atual e confere `last_modified`; divergência → erro "Falha ao verificar salvamento".
- Smart: `known_items` = slugs de 1º nível que o editor carregou (campo `known_items` do JS; cliente antigo → snapshot; sem nenhum → mantém o anterior). O que ficou fora dos grupos foi escolha do usuário.
- O editor devolve ao grupo os refs que não mostrou (item escondido por CSS de plugin, plugin desativado): `unrenderedRefs` no `admin.js`. Sem isso o save os tirava do grupo.

### Smart Renaming
- Ligar (`enable_smart_mode()`): se `wpat_menu_editor_smart` tem estrutura, reusa e garante `enabled = 1` (`preserved: true`); senão gera com `build_smart_rename_options()`. Option Smart inexistente (1ª ativação) → herda do plano renomes, ocultos, ícones, custom items (sem grupo) e `apply_to_roles`.
- Estrutura padrão, nesta ordem: `site` (+ CPTs de plugin/tema), `loja` (só com WooCommerce; + todo item de loja: slug `wc-*`/`woocommerce*`/produto/pedido/cupom ou cap de loja), `blog`, `plugins` (o resto não-core), `configuracoes`; item num grupo não entra em outro; ordem dos itens = lista fixa (sem `sort_alpha`). Personalizações já salvas vencem as automáticas.
- Match dos itens (`match_menu_slug`): exato, depois por `page=` com mesmo `tab=` e `path=` contido; nunca `strpos` solto, porque `edit.php` casava com `edit.php?post_type=wp_template` (Sessão 4). Slug só de submenu (Pedidos, Clientes… do Woo) ganha só o renome `pai::sub`; `extra_renames` (`profile.php` → Perfil) vale mesmo fora do snapshot.
- Grava `known_items`. `upgrade_smart_option()` (1× no `capture_menu` do admin, option sem `known_items`): renome de submenu sem pai vira `pai::sub`, esses slugs saem dos grupos, `known_items` = menu atual.
- ⚠️ grava a option antes do flag: falha no meio deixa o modo flat intacto.
- Desligar: só o flag; as duas options ficam. Regenerar do zero = "Restaurar" (reset) e ligar de novo.

### Invariantes
- ⚠️ quem lê/escreve as options do editor escolhe pela flag: Core (`enqueue_menu_groups_assets`, `render_admin_page`), partial, Utilities (auto-hide) e o próprio módulo.
- ⚠️ `is_phantom_separator_slug()` (`^separator[-_]?(\d+|last)$`) filtra slugs fantasmas em `apply_*`, `ajax_get_menu_structure`, `sanitize_groups` e `sanitize_menu_order`.
- ⚠️ slugs são desduplicados entre grupos no get e no save; `apply_group_structure` também deduplica em runtime.
- ⚠️ listas de roles salvas com `array_values`: chave não sequencial vira objeto no JSON.
- ⚠️ modal de ocultar: nenhuma role marcada = remove a chave; todas marcadas = grava `[]` (vale para roles futuras); `[]` abre com todas marcadas. Igual para `groups[].hidden_roles` (Sessão 6).
- ⚠️ `ajax_get_menu_structure` relê flag e option do banco, porque `$this->options` do construtor pode estar defasado depois de um toggle no mesmo carregamento.
- No `admin.js`: o editor sempre carrega; o toggle muda `data-mode` (`grouped`/`flat`); auto-save com debounce de 2 s, um save por vez, **nunca recarrega** (botão "Atualizar menu lateral"); `flushSave()` antes de recarregar ou trocar o modo; `sendBeacon` no `pagehide` (Sessão 26).

---

## Módulo Utilities

`includes/modules/class-utilities.php` · classe `WPAT_Utilities` · option `wpat_utilities` lida no construtor.

### Hooks registrados
| Hook | Prioridade | Condição | Faz |
|---|---|---|---|
| `upload_mimes` | 10 | `svg_upload_enabled` | Adiciona `svg => image/svg+xml` |
| `wp_check_filetype_and_ext` | 10 | `svg_upload_enabled` | Força ext/type de `.svg` |
| `wp_handle_upload_prefilter` | 10 | `svg_upload_enabled` | `sanitize_svg_content()` |
| `admin_init` | 999 | `hide_admin_nags` | Esconde notices (se role casa ou lista vazia) |
| `pre_option_default_comment_status` → `'closed'` | 10 | `disable_comments_enabled` | Novos posts com comentários fechados |
| `pre_option_close_comments_for_old_posts` → `'1'` | 10 | `disable_comments_enabled` | Encerra comentários de posts antigos |
| `pre_option_close_comments_days_old` → `'1'` | 10 | `disable_comments_enabled` | Depois de 1 dia |
| `site_url`, `network_site_url`, `wp_redirect`, `login_url`, `logout_url`, `lostpassword_url`, `register_url` | 10 | `custom_login_url_enabled` | Troca `wp-login.php` pelo slug |
| `login_init` | 0 | `custom_login_url_enabled` | 404 em acesso direto ao `wp-login.php` |
| `wp_loaded` | `PHP_INT_MAX` | login customizado e request = slug | `load_custom_login_page()` |
| `update_option_wpat_utilities` | 10 | sempre | `maybe_auto_hide_comments_menu()` |

### Contrato — `wpat_utilities`
```php
[
    'svg_upload_enabled'                => bool,
    'hide_admin_nags'                   => bool,
    'hide_nags_roles'                   => string[], // vazio = todas as roles
    'disable_comments_enabled'          => bool,
    'custom_login_url_enabled'          => bool,
    'custom_login_slug'                 => string,   // WPAT_Utilities::sanitize_login_slug(); fallback 'painel'
    'restrict_access_enabled'           => bool,
    'restrict_access_roles'             => string[], // roles bloqueadas (vazio = ninguém)
    'restrict_access_only_current_user' => bool,     // vence a lista de roles
    'restrict_access_user_id'           => int,      // capturado no save
]
// Chaves webp_* podem existir em instalações antigas: só a migração do módulo Imagens
// as lê, e somem no próximo save desta aba (o sanitize não as reescreve).
```

### URL de login customizada
- `maybe_intercept_custom_login()` roda no construtor (`plugins_loaded`): path do `REQUEST_URI` sem barras → remove o caminho da instalação (subdiretório) → compara com o slug.
- Casou: `is_custom_login_request = true`, `$pagenow = 'wp-login.php'` e agenda `load_custom_login_page()` no `wp_loaded` @`PHP_INT_MAX`.
- `load_custom_login_page()` declara `global $error, $interim_login, $action, $user_login` e faz `require_once ABSPATH . 'wp-login.php'; exit;`.
- `/wp-login.php` direto: o `login_init` @0 encontra a flag falsa → 404 (template 404 do tema ou `wp_die` 404).
- `?action=logout|lostpassword|…` funciona pelo slug (GET/POST intactos). URLs geradas passam pelos filtros, inclusive `wp_lostpassword_url()` (mensagem mascarada da Segurança) e o POST da etapa do 2FA.
- Slugs reservados (viram `painel`): `login`, `wp-login`, `admin`, `wp-admin`, `dashboard`, `wp-content`, `wp-includes`, `wp-json`, `feed`, `wp`, `wordpress`.
- ⚠️ nunca incluir o `wp-login.php` antes do `init`, porque telas que enfileiram scripts dão fatal (`AUTOSAVE_INTERVAL`), traduções disparam "too early" e módulos posteriores não registram hooks (Sessão 22).
- ⚠️ sem os `global`, o `login_header()` não enxerga as variáveis que o topo do `wp-login.php` cria dentro do método.

### Auto-ocultar Comentários
- `maybe_auto_hide_comments_menu($old, $new)`: só na transição OFF → ON de `disable_comments_enabled`.
- Na option ativa do Menu Editor (pelo flag smart): `hidden_items['edit-comments.php'] = []` e `enabled = 1`.
- ⚠️ `hidden_items` é mapa `slug => roles[]`, nunca lista, porque índice numérico não casa em `hide_menu_items()`.
- ⚠️ `enabled = 1` é necessário, porque a ativação cria a option com `enabled = false` e o item oculto não teria efeito.
- ON → OFF não reexibe (respeita a escolha feita no Menu Editor); o usuário reexibe pelo editor (Sessão 12).

### Visibilidade em buscadores
- Sem hook próprio: o partial lê `get_option('blog_public', 1)` e o save genérico grava `blog_public` (ver Core).

### Sanitizador de SVG (`sanitize_svg_content`)
- `DOMDocument::loadXML($content, LIBXML_NONET | LIBXML_NOBLANKS)`. Parse falhou → upload recusado com mensagem (não grava vazio nem deixa passar).
- Raiz precisa ser `<svg>` no namespace SVG ou sem namespace; senão recusa.
- Remove DOCTYPE (entidades internas), nós de documento fora da raiz (PI `xml-stylesheet`), comentários, PIs e entity refs.
- Elementos: só `$svg_allowed_elements` (formas, texto, gradientes, `use`, `image`, `a`, `style`, filtros `fe*`); ficam fora `script`, `foreignObject`, `animate`/`set`, `feImage`, `metadata` e qualquer outro namespace.
- Atributos: `$svg_allowed_attributes` + `data-*`/`aria-*`; namespaces aceitos: nenhum, `xlink:href|title`, `xml:space|lang`. A raiz também passa por `sanitize_svg_attributes()`.
- `href`: `<a>` aceita http(s), mailto, relativo e `#`; `<image>` só `#` ou `data:image/(png|jpe?g|gif|webp);base64`; o resto só `#id`. O valor é compactado sem `\x00-\x20\x7f` antes de checar o esquema.
- Qualquer atributo cujo valor contenha `javascript:`, `vbscript:`, `livescript:` ou `mhtml:` sai.
- CSS (`<style>` e `style=""`): `<` removido, `@import` fora, `url()` só `#ref`; `expression(`, `javascript:`, `vbscript:`, `-moz-binding`, `behavior:` zeram o CSS.
- ⚠️ `LIBXML_NONET` sim, `LIBXML_NOENT` nunca, porque expande entidades externas (XXE).
- ⚠️ comparar sempre `localName` em minúsculas e remover com `removeAttributeNode`, porque `tagName`/`removeAttribute` deixam passar prefixos e atributos com namespace.

### Ocultar admin notices
- `admin_init` @999: `remove_all_actions('admin_notices')` + `remove_all_actions('all_admin_notices')` e CSS no `admin_head` escondendo `.notice:not(.wpat-notice)`, `.update-nag`, `.updated`, `.error`, `.is-dismissible`.
- ⚠️ aviso que precisa sobreviver é registrado no `admin_init` depois de 999 (Segurança @1000, 2FA @`PHP_INT_MAX`).

---

## Módulo Snippets

`includes/modules/class-snippets.php` · classe `WPAT_Snippets`. Edição no editor nativo do WP (CPT com `show_ui`); a lista é a nossa, na aba Snippets.

### Constantes da classe
```php
WPAT_Snippets::CPT                  = 'wpat_snippet'
WPAT_Snippets::TAXONOMY             = 'wpat_snippet_tag'
WPAT_Snippets::STATUS_ERROR         = 'wpat-error'
WPAT_Snippets::SCOPE_EVERYWHERE     = 'everywhere'
WPAT_Snippets::SCOPE_FRONTEND       = 'frontend'
WPAT_Snippets::SCOPE_ADMIN          = 'admin'
WPAT_Snippets::SCOPE_SINGLE_USE     = 'single-use'
WPAT_Snippets::TYPE_PHP / TYPE_CSS / TYPE_JS = 'php' / 'css' / 'js'
WPAT_Snippets::TRANSIENT_LAST_CRASH = 'wpat_last_crash'
WPAT_Snippets::TRANSIENT_EXECUTING  = 'wpat_executing_snippet' // não usado em runtime; só o uninstall apaga
WPAT_Snippets::NONCE_LIST           = 'wpat_nonce'
WPAT_Snippets::LOCK_OPTION_PREFIX   = 'wpat_su_lock_'
WPAT_Snippets::LOCK_TTL             = 60   // s; trava mais velha = órfã
WPAT_Snippets::OUTPUT_PRIORITY      = 99   // head/footer de CSS/JS
```

### Hooks registrados
| Hook | Prioridade | Método | Faz |
|---|---|---|---|
| `init` | 0 | `register_cpt()`, `register_taxonomy()`, `register_post_status()` | CPT, tags e status `wpat-error` |
| `init` | 1 | `execute_active_snippets()` | Engine (PHP executa; CSS/JS entram na fila) |
| shutdown function | — | `catch_fatal_in_snippet()` | Fatal dentro do eval → `wpat-error`; libera trava de single-use |
| `admin_notices` | 10 | `show_crash_notice()`, `show_syntax_error_notice()` | Avisos de crash e de sintaxe |
| `add_meta_boxes_wpat_snippet` | 10 | `register_metaboxes()` | Código, Configuração, Erro (condicional) |
| `save_post_wpat_snippet` | 10 | `save_metaboxes($post_id, $post)` | Código + metas + validação |
| `redirect_post_location` | 10 | `add_syntax_error_redirect_arg()` | `?wpat_syntax_error=1` |
| `display_post_states` | 10 | `add_error_post_state()` | Estado "Erro" |
| `gettext_with_context` | 10 | `rename_excerpt_label()` | "Trecho" → "Descrição" no CPT |
| `post_updated_messages` | 10 | `filter_post_updated_messages()` | Mensagens "Snippet …" |
| `load-post.php`, `load-post-new.php`, `load-edit.php`, `load-revision.php` | 10 | `guard_native_screens()` | Restringir Acesso nas telas nativas (`wp_die` 403) |
| `wp_head`/`admin_head` | 99 | `print_css_snippets()` | Só se há CSS na fila |
| `wp_footer`/`admin_footer` | 99 | `print_js_snippets()` | Só se há JS na fila |
| `wp_ajax_wpat_delete_snippet`, `_toggle_snippet`, `_bulk_snippets`, `_export_snippets`, `_import_snippets` | — | `ajax_*` | Lista (ver AJAX) |

### CPT `wpat_snippet`
| Campo | Storage | Notas |
|---|---|---|
| Título | `post_title` | Nome do snippet |
| Código | `post_content` | Sem `<?php` / `<style>` / `<script>` |
| Descrição | `post_excerpt` | Metabox nativa de excerpt, rotulada "Descrição" |
| Ativo | `post_status` | `publish` = ativo, `draft` = inativo, `wpat-error` = auto-desativado, `trash` |

- Registro: `public` false, `show_ui` true, `show_in_menu` false, sem admin bar, nav menus, REST, archive e rewrite; `exclude_from_search` true; `supports` = `title`, `excerpt`, `revisions`, `custom-fields` (sem `editor`).
- Capabilities: `capability_type => ['wpat_snippet', 'wpat_snippets']`, `map_meta_cap => true`, todos os caps primitivos (`edit_posts`, `publish_posts`, `create_posts`, `delete_*`, `edit_*`, `read_private_posts`) = `manage_options`.
- ⚠️ nunca mapear meta caps (`edit_post`, `delete_post`, `read_post`) direto para `manage_options`, porque o WP passa a tratar `manage_options` como meta cap no site inteiro e o admin perde Configurações e a página do plugin (Sessão 19).
- ⚠️ sem os caps mapeados, um Author/Editor abriria `post-new.php?post_type=wpat_snippet` e publicaria PHP (eval) = takeover do site (Sessão 18).
- Status `wpat-error`: `internal`, fora de buscas e das listas de status.
- Taxonomia `wpat_snippet_tag`: não hierárquica, `public` false, `show_ui` true (metabox nativa de tags no edit screen), sem menu, REST e rewrite.

### Meta por snippet
```php
'_wpat_type'       => string, // php | css | js — ausente ou inválido = php (sem migração)
'_wpat_scope'      => string, // everywhere | frontend | admin | single-use (single-use só p/ php)
'_wpat_priority'   => int,    // 0–999; ausente = 10; 0 é válido (roda antes)
'_wpat_executed'   => 1,      // single-use já rodou (gravado ANTES do eval)
'_wpat_last_error' => string, // último erro; limpo ao religar
```

### Engine (`execute_active_snippets`, `init` @1)
- Sai em safe mode. Busca todos os `publish`, ordena por `_wpat_priority` e depois título.
- CSS/JS → `queue_output_snippet()` (fora do eval, da validação e do fluxo de crash). PHP → escopo → `execute_single_use()` ou `execute_snippet()` (eval). No fim, `register_output_hooks()`.

| Escopo | PHP executa quando | CSS/JS imprime quando |
|---|---|---|
| `everywhere` | sempre | sempre (exceto AJAX e cron) |
| `admin` | `is_admin()` | `is_admin()` (exceto AJAX e cron) |
| `frontend` | `!is_admin() && !wp_doing_ajax() && !wp_doing_cron()` | `!is_admin()` (exceto AJAX e cron) |
| `single-use` | tela do admin aberta por `manage_options`, fora de AJAX/cron, e `_wpat_executed` vazio | tratado como `everywhere` |

### Impressão de CSS/JS
- CSS: `<style id="wpat-snippet-<id>-css">` em `wp_head`/`admin_head` @99 (depois do `wp_print_styles`, ganha na cascata).
- JS: `wp_print_inline_script_tag($js, ['id' => 'wpat-snippet-<id>-js'])` em `wp_footer`/`admin_footer` @99 (depois do `wp_print_footer_scripts`, libs do rodapé já existem; o filtro de atributos permite nonce de CSP).
- Neutralização: `</style` → `<\/style`; o `s` de `<script` e `</script` → `s` / `S`. Regex falhou → não imprime (fail-closed).
- ⚠️ nada é impresso na settings page nem nas telas do CPT (`is_recovery_screen()`), porque um CSS/JS de admin quebrado impediria abrir e corrigir o snippet.
- ⚠️ single-use não existe para CSS/JS: save, import e engine coagem para `everywhere`.

### Single-use
1. `acquire_single_use_lock()`: `INSERT IGNORE` em `wp_options` de `wpat_su_lock_<id>` (valor `time()`, autoload `no`). Trava viva → sai. Trava com mais de 60 s = órfã: apaga só se o valor ainda é o lido e tenta de novo.
2. Com a trava, relê `_wpat_executed` sem object cache.
3. Grava `_wpat_executed` ANTES do eval, porque fatal ou `exit` não podem fazê-lo rodar a cada request admin.
4. Executa; sucesso → `draft`; `\Throwable` → mantém `wpat-error`.
5. Libera no `finally` e, para fatal/`exit`, no shutdown handler.
- ⚠️ `add_option()` não é trava atômica (lê e depois faz `INSERT … ON DUPLICATE KEY UPDATE`); `INSERT IGNORE` é o padrão do `WP_Upgrader::create_lock()` e funciona no SQLite do Playground (Sessão 20).
- Religar pela lista/bulk ou salvar com escopo single-use apaga `_wpat_executed` (roda de novo).

### Crash protection
- `$executing_snippet_id` (propriedade da instância) recebe o id antes do eval e zera depois; `\Throwable` → `record_error_and_deactivate()` (meta `_wpat_last_error` + status `wpat-error`).
- Shutdown: erro fatal (`E_ERROR`, `E_PARSE`, `E_CORE_ERROR`, `E_COMPILE_ERROR`) + sentinel preenchido + `error_get_last()['file']` contendo `eval()'d code` → transient `wpat_last_crash` (1h) + desativa.
- `show_crash_notice()` (só `manage_options`): mostra o aviso com link para o editor nativo e apaga o transient.
- ⚠️ sentinel na instância, nunca em transient, porque transient global culpava snippet saudável a partir de fatal de request concorrente e gravava no banco a cada request.

### Safe mode
- `WPAT_SAFE_MODE` true no `wp-config.php` (sem checar capability) ou `?wpat_safe_mode=1` só para `manage_options`: grava `wpat_safe_mode_<uid>` (15 min), que vale para os requests seguintes do usuário (AJAX da lista inclusive); `=0` sai. Aviso em toda tela admin com o link de sair.
- Avisos do módulo (crash, sintaxe, safe mode) registrados no `admin_init` @`PHP_INT_MAX` com a classe `wpat-notice`, que o "Ocultar Admin Notices" poupa.
- ⚠️ gravações do post do snippet passam por `without_kses()`: sem `unfiltered_html` (visitante, cron, `DISALLOW_UNFILTERED_HTML`) o kses trocava `->` por `-&gt;` e destruía o código.
- Desliga PHP, CSS e JS; a lista mostra banner.
- ⚠️ a query string exige `manage_options`, porque um visitante não pode desligar snippets que implementam bloqueios/redirects.

### Edit screen (metaboxes)
| Metabox | Posição | Prioridade | Conteúdo |
|---|---|---|---|
| `wpat_snippet_code_box` | `normal` | `high` | Título "Código PHP/CSS/JavaScript"; `textarea#wpat_snippet_code` (nome `wpat_snippet_code`); nonce `wpat_snippet_metaboxes` no campo `wpat_snippet_metaboxes_nonce`; 3 textos de ajuda, só o do tipo visível |
| `wpat_snippet_config` | `side` | `default` | `select#wpat_snippet_type`, rádios `wpat_snippet_scope` (single-use oculto/disabled fora de PHP), `wpat_snippet_priority` 0–999 |
| `wpat_snippet_error` | `side` | `high` | Só em `wpat-error`: mostra `_wpat_last_error` |

- ⚠️ id da metabox ≠ id da textarea, porque `$('#wpat_snippet_code')` pegaria a `<div>` da metabox e o CodeMirror quebraria escondendo o código (Sessão 19).
- Script inline (`WPAT_Snippets::get_edit_screen_script()`, no handle `wpat-snippet-edit` do Core): lê `window.wpatSnippetEditor.settings`; trocar o tipo recria o CodeMirror (`toTextArea()` + `wp.codeEditor.initialize`) com as settings do tipo, troca título/ajuda e alterna single-use (marcado → volta para "Em todo lugar" antes de desabilitar).

### Save (`save_metaboxes`)
- Guards: autosave, revisão, `edit_post` + `manage_options`, nonce, Restringir Acesso e `$_POST['post_ID'] === $post_id`.
- ⚠️ a guarda de `post_ID` existe porque `wp_update_post` em outro snippet no mesmo request (rebaixar single-use, auto-desativar) reentraria aqui com o `$_POST` do snippet editado.
- Tipo: whitelist; ausente no POST mantém o atual.
- Código: `wp_unslash` do POST e `wp_slash` no `wp_update_post`, porque o update faz unslash e comeria as barras do código; o próprio hook é removido e recolocado em volta do update.
- PHP: `validate_php_syntax()` = `token_get_all('<?php ' . $code, TOKEN_PARSE)` em try/catch `\ParseError`. Erro → salva como `draft` + transient `wpat_syntax_error_<id>` (60 s) → `?wpat_syntax_error=1` → notice.
- ⚠️ nunca validar com `eval('return; ' . $code)`, porque o PHP declara funções/classes antes do `return` e "Cannot redeclare" é fatal não capturável (Sessão 18).
- Metas: tipo, escopo (single-use só PHP), prioridade com clamp 0–999. `publish` + sintaxe OK limpa `_wpat_last_error`; escopo single-use apaga `_wpat_executed`.

### AJAX da lista
- Nonce `wpat_nonce` (`wpatAdmin.nonce`). `verify_request()` = nonce + `manage_options` + Restringir Acesso → JSON 403. Export usa `wp_die` 403 (é download).
- `wpat_delete_snippet` (`id`): `wp_delete_post(force)`.
- `wpat_toggle_snippet` (`id`, `active=1|0`): aplica o estado pedido (sem `active`, inverte); já no estado pedido → nada; ao publicar apaga `_wpat_last_error` e `_wpat_executed`.
- `wpat_bulk_snippets` (`bulk_action` = `activate|deactivate|delete`, `ids[]`): activate também limpa erro e executed.

### Import/Export JSON
```json
{
  "version": 1,
  "plugin": "wp-admin-toolkit",
  "exported_at": "2026-05-22T14:30:00+00:00",
  "snippets": [
    { "title": "Desabilitar Gutenberg", "type": "php",
      "code": "add_filter('use_block_editor_for_post', '__return_false');",
      "description": "Força editor clássico", "scope": "admin", "active": true,
      "tags": ["editor", "gutenberg"], "priority": 10 }
  ]
}
```
- Export (form POST, `ids[]` opcional): status `publish`, `draft`, `wpat-error`; arquivo `wpat-snippets-<Y-m-d>.json`. `version` continua 1 porque `type` é aditivo.
- Import (multipart `snippets_file`): ≤ 5 MB; `plugin` diferente → recusa; sem `type` → php; `type` fora da whitelist → entrada ignorada (nunca reinterpretar como PHP); escopo inválido → `everywhere`; sempre `draft`; título repetido ganha ` (importado)`; `wp_slash` no conteúdo.

---

## Módulo Imagens

`includes/modules/class-image-optimizer.php` · classe `WPAT_Image_Optimizer` + editores `WPAT_Image_Editor_Imagick` / `WPAT_Image_Editor_GD`.

### Arquitetura "versões paralelas"
- Para cada arquivo do anexo (principal, cada sub-tamanho e o `original_image`), grava ao lado `<arquivo>.webp` e/ou `<arquivo>.avif` (ex.: `foto-300x200.jpg.webp`).
- Entrega no frontend via `<picture>` (AVIF → WebP → `<img>` original).
- ⚠️ o original e as miniaturas do WP nunca são alterados nem apagados; única exceção opcional e sem perda: remover segmentos EXIF/XMP/IPTC de JPEG (`strip_exif`), sem recompressão.
- Desligar a entrega só para de servir; "Remover versões otimizadas" apaga os sidecars.
- Anexo convertido pela antiga conversão WebP do Utilities é um WebP comum: só recebe sidecar AVIF.

### Hooks registrados
| Hook | Prioridade | Condição | Faz |
|---|---|---|---|
| `wp_generate_attachment_metadata` | 99 | sempre | `on_generate_metadata()`: upload novo (se `enabled`) ou regeneração de anexo com meta (sempre) |
| `delete_attachment` | 10 | sempre | Apaga sidecars e meta antes de o WP apagar o anexo |
| `big_image_size_threshold` | 20 | `resize_enabled` | Devolve `max_dimension` (WP guarda o original como `original_image`) |
| `wp_omit_loading_attr_threshold` | 20 | `lazy_eager_count !== ''` | Quantas imagens do topo ficam sem `loading="lazy"` |
| `wp_content_img_tag` | 99 | `delivery_picture` e fora do admin | `<img>` do conteúdo → `<picture>` |
| `wp_get_attachment_image` | 99 | idem | Imagens de templates (destacada, logo, galerias) |
| `the_content`, `the_excerpt`, `widget_text_content`, `widget_block_content` | 13 | idem | `unwrap_nested_pictures()` desfaz `<picture>` aninhado |
| `attachment_fields_to_edit` / `_save` | 10 | sempre | Checkbox "Não otimizar esta imagem" (`_wpat_img_exclude`) |
| `manage_media_columns`, `manage_media_custom_column`, `media_row_actions` | 10 | admin | Coluna de estado e ação "Otimizar agora" |
| `admin_enqueue_scripts` | 10 | admin | `wpat-images-media` inline em `upload.php` |
| `wp_ajax_wpat_images_*` (5) | — | sempre | Ver AJAX |

### Contrato — `wpat_images`
```php
[
    'enabled'             => bool,     // false — otimizar no upload
    'formats'             => string[], // ['webp'] + 'avif' se o servidor grava AVIF
    'quality_webp'        => int,      // 80 (1–100)
    'quality_avif'        => int,      // 60 (1–100)
    'optimize_thumbnails' => bool,     // true — também os sub-tamanhos
    'resize_enabled'      => bool,     // false
    'max_dimension'       => int,      // 2560 (100–8192)
    'strip_exif'          => bool,     // false
    'animated_gif'        => string,   // 'skip' | 'webp'
    'exclude_patterns'    => string,   // uma regra por linha, '*' curinga (≤ 100 × 200 chars)
    'exclude_min_kb'      => int,      // 0 (0–102400) — arquivo menor é pulado
    'delivery_picture'    => bool,     // true
    'lazy_eager_count'    => int|'',   // '' = padrão do WP; senão 0–20
]
```
- `get_options()` mescla com `get_defaults()`; a detecção de AVIF (que carrega os editores) só roda se a option salva não tem `formats`.
- Criação: `build_initial_options()` na ativação e `maybe_migrate()` no construtor (atualização sem ativação). Com `wpat_utilities.webp_conversion_enabled`: `enabled`, `formats = ['webp']`, qualidade e resize antigos. Uma vez criada, nunca mais migra.
- Save: `wpat_save_settings` com `module=images` → `sanitize_options()`. Checkbox desmarcado = ausente = nenhum formato; `lazy_eager_count` vazio ou "NaN" → `''`.

### Options auxiliares
- `wpat_images_log`: as 300 entradas mais recentes `{t, id, file, format, before, after, status, msg}` (status `ok|nogain|skipped|excluded|exif|removed|error`), autoload `no`.
- `wpat_images_stats`: `{sources, sidecars, before, after}`, autoload `no`; zerada ao fim de "Remover tudo".

### Post meta
```php
'_wpat_img_optimized' => [
    'status'  => 'optimized|partial|pending|excluded|skipped',
    'formats' => string[], // formatos ativos quando foi processado
    'updated' => int,      // timestamp
    'reason'  => '' | 'time' | 'error' | 'crashed' | 'missing' | 'animated' | 'nothing' | 'excluded',
    'errors'  => int,      // unidades que falharam
    'attempt' => int,      // execuções iniciadas sem terminar
    'exif'    => bool,     // remoção de EXIF já rodou
    'files'   => [ '<relativo ao uploads>' => [ 'src' => bytes, 'webp' => bytes|0|-1, 'avif' => bytes|0|-1 ] ],
    //                               > 0 = sidecar existe · 0 = sem sidecar · -1 = em andamento
],
'_wpat_img_exclude' => 1, // "Não otimizar esta imagem"
```

### Engine (`process_attachment`)
- Orçamentos: upload 20 s por anexo; lote 15 s e 3 anexos por request; remoção 25 por request; `MAX_ATTEMPTS` 2 execuções interrompidas antes de desistir (`reason = crashed`).
- Elegíveis: `image/jpeg`, `image/png`, `image/gif`; `image/webp` de origem só recebe AVIF; nunca SVG.
- Formatos gerados = marcados ∩ suportados (`wp_image_editor_supports`). Formatos entregues = marcados, sem checar suporte (sidecar AVIF já gerado continua válido).
- Passos: exclusões (meta ou padrão) → GIF animado (`skip` deixa o anexo intocado) → retomar `pending` ou recomeçar → arquivos (principal, sub-tamanhos do menor ao maior, `original_image`) → EXIF → codificação com orçamento → meta.
- Sempre termina gravando um status com os formatos ativos, porque o lote pegaria o mesmo anexo para sempre. Exceção inesperada → `mark_failed()` grava `partial`/`error` mantendo a lista de arquivos.
- GIF animado com `animated_gif = webp` → WebP animado direto no Imagick (`coalesceImages`), porque os editores do WP só leem o 1º quadro.
- ⚠️ arquivo com nome de sidecar que já é anexo de verdade (`is_foreign_file`) nunca é sobrescrito nem apagado.
- ⚠️ `original_image` com EXIF Orientation ≠ 1 é girado antes de codificar, porque o sidecar sai sem EXIF e apareceria deitado.

### Sessão de codificação
- `begin_encoding_session()` adiciona, @`PHP_INT_MAX`: `wp_editor_set_quality` (força a qualidade do formato), `image_editor_output_format` neutro (nenhum mapeamento troca a extensão do destino) e `wp_image_editors` (põe as subclasses WPAT na frente). `end_encoding_session()` remove os três.
- ⚠️ Imagick: o `strip_meta()` do core preserva EXIF/XMP/IPTC e só roda ao redimensionar, por isso a subclasse faz `stripImage()` e devolve o ICC (Sessão 21).
- ⚠️ GD: `imagewebp`/`imageavif` recusam imagem com paleta e o sidecar sairia com 0 byte, por isso a subclasse converte para truecolor com alfa (Sessão 21).
- ⚠️ não reaproveitar o `WP_Image_Editor` depois de um `save()`, porque ele passa a apontar para o arquivo recém-gravado e quebra se esse sidecar for descartado por "sem ganho".
- ⚠️ sidecar com 0 byte é descartado, porque alguns codificadores "dão certo" e gravam vazio.

### Entrega `<picture>`
- Só no frontend real: fora de admin, AJAX, REST/JSON, XML-RPC, feeds e AMP (`should_deliver()`).
- Com id de anexo: usa só o meta (sem `file_exists` por imagem); anexo sem meta não é tocado. Sem id (`<img>` colada apontando para o uploads): olha o disco e exige arquivo > 0 byte.
- `<source>` na ordem AVIF, WebP com o `srcset` COMPLETO da `<img>`: candidato sem versão no formato usa a do formato seguinte (AVIF → WebP) ou a URL original. Formato só é pulado se nenhum candidato tem sidecar dele. Sem `srcset`, exige sidecar do `src`. `sizes` copiado quando o srcset usa descritor `w`.
- A `<img>` original fica exatamente como veio (loading, decoding, fetchpriority, class, style, width/height).
- ⚠️ `<img>` com lazy loader de terceiros (`data-src`…) não é embrulhada, porque o `<source srcset>` carregaria a imagem na hora.
- ⚠️ registro `$wrapped_registry` (md5 da tag) + `unwrap_nested_pictures` @13 evitam `<picture>` dentro de `<picture>` quando o mesmo HTML passa duas vezes pelo filtro (galeria via shortcode, passe `template` do tema de blocos).

### AJAX
- Nonce `wpat_nonce` + `manage_options` + Restringir Acesso (`verify_ajax()`, JSON 403).
- `wpat_images_scan`: contadores. `wpat_images_process_batch` (`force`, `since`): processa um lote; `since` > 0 = "Re-otimizar tudo" (também anexos com meta mais antigo que o início da rodada).
- `wpat_images_remove_all`: apaga sidecars e metas em lotes de 25. `wpat_images_optimize_one` (`id`, `resume`): Biblioteca; repete enquanto `pending`. `wpat_images_clear_log`: só o log (totais intactos).

### JS
- `images.js` (aba) usa `wpatAdmin` + `wpatImages`; salva via a ponte `#wpat-images-save-bridge`, porque o `admin.js` só escuta checkboxes.
- `window.wpatImagesMedia = {ajaxUrl, nonce, working, error}` (inline, `upload.php`): ação "Otimizar agora" na coluna.

---

## Módulo Logs

`includes/modules/class-system-logs.php` · classe `WPAT_System_Logs` · primeiro módulo carregado.

### Tabela `{prefix}wpat_logs`
```sql
id BIGINT UNSIGNED AUTO_INCREMENT PK, created_at DATETIME (UTC, sem DEFAULT),
type VARCHAR(20) -- activity|email|error
level VARCHAR(10) -- info|notice|warning|error|critical
action VARCHAR(64), object_type VARCHAR(32), object_id BIGINT UNSIGNED,
user_id BIGINT UNSIGNED, user_login VARCHAR(60), user_role VARCHAR(64), ip VARCHAR(45),
message TEXT, context LONGTEXT (JSON), hash CHAR(32), count INT UNSIGNED DEFAULT 1, last_seen DATETIME
KEY type_created (type, created_at), KEY user_id (user_id), KEY hash (hash)
```
- `maybe_install()` no construtor: `dbDelta` só quando `wpat_logs_db_version` ≠ `DB_VERSION` (`1.0.0`). Falhou → transient `wpat_logs_install_failed` (1h) de backoff, porque senão o dbDelta rodaria em todo request.
- ⚠️ existência conferida com `SELECT 1 FROM tabela`, não `SHOW TABLES LIKE`, porque o escape do `esc_like` engana o SQLite do Playground.
- ⚠️ SQL só "à moda dbDelta" e sem nada específico de engine (sem `DELETE … LIMIT`), porque o Playground roda SQLite.

### Contrato — `wpat_logs` (autoload sim)
```php
[
    'activity_enabled'              => bool, // true
    'activity_auth'                 => bool, // true — login, logout, falha, senha
    'activity_content'              => bool, // true — posts, mídia
    'activity_users_plugins_themes' => bool, // true
    'activity_settings'             => bool, // true — options do core e do plugin
    'email_enabled'                 => bool, // true
    'email_store_body'              => bool, // true (decisão do owner; corpo ≤ 100 KB)
    'error_enabled'                 => bool, // true
    'error_include_notices'         => bool, // false — notices/deprecated
    'retention_days'                => int,  // 90 (1–3650)
    'max_rows'                      => int,  // 50000 (1000–1000000)
    'anonymize_ip'                  => bool, // false
]
```
- `sanitize_settings($input, $current)`: chave ausente no input mantém o valor atual (POST parcial não zera o resto); o atual também passa pelo sanitize.

### Hooks registrados
| Hook | Prioridade | Condição | Faz |
|---|---|---|---|
| `set_error_handler` + shutdown | — | `error_enabled` | `install_error_handlers()` no construtor |
| `wp_php_error_args` | 1 | `error_enabled` | Captura o fatal antes da tela "erro crítico" do WP |
| `wp_login`, `wp_logout`, `wp_login_failed`, `retrieve_password`, `after_password_reset` | 10 | `activity_auth` | Autenticação (o `after_password_reset` aceita 1 argumento: a senha nova nem chega) |
| `transition_post_status`, `post_updated`, `untrashed_post`, `before_delete_post`, `deleted_post`, `add_attachment`, `edit_attachment`, `delete_attachment` | 10 | `activity_content` | Conteúdo |
| `user_register`, `delete_user`, `deleted_user`, `set_user_role`, `profile_update`, `activated_plugin`, `deactivated_plugin`, `delete_plugin`, `deleted_plugin`, `upgrader_pre_install`, `upgrader_process_complete`, `switch_theme`, `delete_theme`, `deleted_theme`, `_core_updated_successfully` | 10 | `activity_users_plugins_themes` | Usuários, plugins, temas, core |
| `updated_option`, `added_option` | 10 | `activity_settings` | Options do core (`core_setting_labels()`) e do plugin (`wpat_option_names()`) |
| `wp_mail`, `pre_wp_mail`, `phpmailer_init` | `PHP_INT_MAX` | `email_enabled` | Registro do e-mail |
| `wp_mail_succeeded`, `wp_mail_failed` | 10 | `email_enabled` | Resultado |
| `init` | 10 | sempre | `maybe_schedule_purge()` (cron diário) |
| `wpat_logs_purge` | 10 | sempre | `purge()` |
| `admin_enqueue_scripts` | 20 | sempre | `logs.*` só na aba `logs` |
| `wp_ajax_wpat_logs_*` (5) | — | sempre | Ver AJAX |

### Captura de erros PHP
- `set_error_handler` ENCADEADO: repassa todos os argumentos ao handler anterior e devolve o retorno dele; sem anterior devolve `false` (o PHP segue para debug.log/display).
- Respeita `error_reporting()` (pula o que foi silenciado com `@`); notices/deprecated só com `error_include_notices`; no máximo 50 erros DISTINTOS por request.
- Buffer em memória → gravado no shutdown; um segundo `register_shutdown_function` pega avisos de shutdown functions de outros plugins.
- Dedupe: hash de (errno, arquivo relativo, linha, mensagem); mesmo hash nas últimas 24h soma `count` e atualiza `last_seen`.
- Fatais (`FATAL_ERRNOS` = 1, 4, 16, 64, 256, 4096) pelo shutdown e pelo filtro `wp_php_error_args` (o drop-in `php-error.php` pode dar `die()` antes do nosso shutdown).
- ⚠️ erros gerados enquanto o módulo grava não entram (guardas `$writing`/`$flushing`), porque viraria loop.
- ⚠️ `E_STRICT` aparece só como literal, porque referenciar a constante gera aviso no PHP 8.4+.

### Registro de atividades
- Dedupe por request (`once("acao:objeto")`); snapshots tirados antes de exclusões/atualizações (o objeto some depois).
- Post types: sempre registra `wpat_snippet`, `wp_template`, `wp_template_part`, `wp_navigation`, `wp_block`, `custom_css`; ignora revisões, menus, changesets, oEmbed, estilos globais, fontes, `scheduled-action` e pedidos legados do WooCommerce; demais: só se `show_ui`. Filtro `wpat_logs_skip_post_type($skip, $post_type)`.
- Options do plugin: registra só as CHAVES alteradas (valores podem ser grandes); tipos normalizados para não acusar mudança fantasma.
- ⚠️ `wp_get_current_user()` só depois do `init`, porque chamar cedo fixa o usuário antes de plugins de autenticação (JWT, senhas de aplicativo) registrarem `determine_current_user`.

### Registro de e-mails
- `wp_mail` @`PHP_INT_MAX`: cria a linha com status `pending` (pilha, porque `wp_mail` pode ser chamado dentro de `wp_mail`), destinatários, assunto, headers, anexos e corpo (se `email_store_body`).
- `pre_wp_mail`: retorno não nulo de plugin SMTP/API → `external` (truthy) ou `blocked` (falsy), porque nenhum hook de resultado dispara depois.
- `phpmailer_init`: só lê tipo de conteúdo e remetente efetivo. `wp_mail_succeeded` → `sent`; `wp_mail_failed` → `failed` (cria a linha se não havia pendente).
- ⚠️ nenhum callback de e-mail pode atrapalhar o envio (try/catch, devolve o valor original).

### Retenção
- Cron `wpat_logs_purge` diário (agendado no `init`, 1h depois) e também logo após salvar as configurações.
- Apaga por `retention_days` (erros contam pelo `last_seen`) e mantém só as `max_rows` mais recentes (corte por id).

### API e contratos
- `WPAT_System_Logs::log($type, $action, $message, $context = [], $level = 'info', $object_type = '', $object_id = 0)`: nunca lança exceção; devolve o id ou 0; respeita `<type>_enabled`.
- Quem chama: Segurança (`security_lockout`, `security_unlock`, `security_breached_password`, `security_hibp_unavailable`, `security_integrity_issue`, `security_integrity_error`) e 2FA (`2fa_*`).
- `context` ≤ 256 KB de JSON; `message` ≤ 4000 caracteres. `anonymize_ip` mascara o IP antes de gravar.

### AJAX
- Nonce `wpat_logs` (`wpatLogs.nonce`) + `manage_options` + Restringir Acesso (`verify_ajax()`; JSON 403, `wp_die` 403 no export).
- `wpat_logs_query` (tipo, filtros, página de 50, ordenação), `wpat_logs_get_entry` (detalhe), `wpat_logs_export` (CSV `;` + BOM UTF-8, no máximo 50 000 linhas em blocos de 1000), `wpat_logs_clear` (por tipo), `wpat_logs_save_settings` (grava e roda `purge()`).
- ⚠️ CSV passa por `csv_safe()` (prefixa `'` em valores começando com `=`, `+`, `-`, `@`, TAB, CR), porque usernames de login falho vêm do atacante (injeção de fórmula).
- ⚠️ `wpat_logs_clear` grava `logs_cleared` DEPOIS do DELETE, porque apagar logs é o que alguém faria para esconder rastros e o registro precisa sobreviver mesmo limpando "Atividades".

---

## Módulo Segurança

`includes/modules/class-security.php` · classe `WPAT_Security`. Sem firewall: só o que o WP faz com segurança via hooks; ideias da análise do Wordfence, código próprio (Sessão 22).

### Contrato — `wpat_security` (autoload sim: o construtor lê em todo request)
```php
[
    'bf_enabled'                    => bool,   // true
    'bf_max_failures'               => int,    // 10 (3–100)
    'bf_window_minutes'             => int,    // 30 (1–1440)
    'bf_lockout_minutes'            => int,    // 60 (1–10080)
    'bf_forbidden_usernames'        => string, // "admin\nadministrator\nroot"
    'bf_whitelist'                  => string, // IPs/CIDR, um por linha (≤ 500 linhas)
    'ip_source'                     => string, // remote_addr | cf_connecting_ip | x_forwarded_for | x_real_ip
    'mask_login_errors'             => bool,   // true
    'block_user_enumeration'        => bool,   // true
    'disable_xmlrpc'                => bool,   // false
    'disable_app_passwords'         => bool,   // false
    'block_php_uploads'             => bool,   // false
    'integrity_enabled'             => bool,   // true
    'strong_passwords'              => bool,   // true
    'strong_passwords_scope'        => string, // publishers | all
    'breached_passwords'            => bool,   // true
    'breached_passwords_scope'      => string, // admins | publishers | all
    'alert_recipients'              => string, // e-mails, um por linha (≤ 20); vazio = admin_email
    'alert_on_lockout'              => bool,   // true
    'alert_on_admin_login'          => bool,   // false
    'alert_admin_login_new_ip_only' => bool,   // true
    'alert_on_integrity'            => bool,   // true
]
```
- Defaults: liga o que é seguro em qualquer site; desliga o que pode afetar integrações ao atualizar (XML-RPC, senhas de aplicativo, `.htaccess`).
- `sanitize_settings($input, $current, &$report)`: chave ausente mantém o atual; linhas inválidas de whitelist e destinatários voltam em `$report`.

### Outras options, metas e cron
- `wpat_security_lockouts` (autoload `no`): `ip => {until, reason, username, created, failures, source}`; no máximo 1000 (mantém os que expiram por último); apagada quando vazia.
- `wpat_security_integrity` (autoload `no`): último resultado da verificação.
- User meta `_wpat_security_login_ips` (últimos 10 IPs de cada admin) e `_wpat_security_breached` (impressão da senha vazada; some quando a senha muda).
- Cron `wpat_security_integrity_check` diário, agendado em horário aleatório nas próximas 1–6h.
- Transients: ver "Post types, taxonomias e transients".

### Hooks registrados
| Hook | Prioridade | Condição | Faz |
|---|---|---|---|
| `authenticate` | 1 | sempre | `auth_guard_start`: IP bloqueado (com credenciais) → tira os autenticadores do core |
| `authenticate` | `PHP_INT_MAX` | sempre | `auth_guard_end`: impõe o bloqueio, mascara mensagens, agenda checagem HIBP |
| `wp_login` | 10 | sempre | IPs do admin + alerta de login de admin |
| `wp_login_failed`, `lostpassword_post`, `application_password_failed_authentication` | 10 | `bf_enabled` | Contam falhas |
| `application_password_is_api_request` | 99 | `bf_enabled` | IP bloqueado não autentica por senha de aplicativo na REST |
| `wpat_2fa_failed` | 10 | `bf_enabled` | Código 2FA errado conta como senha errada |
| `template_redirect` @1, `rest_pre_dispatch`, `oembed_response_data`, `wp_sitemaps_add_provider` | 10 | `block_user_enumeration` | `?author=` → 404, `/wp/v2/users` restrito, autor fora do oEmbed, sem sitemap de usuários |
| `xmlrpc_enabled` → false, `xmlrpc_methods` → [], `wp_headers` (sem `X-Pingback`), `template_redirect`, `remove_action('wp_head','rsd_link')` | `PHP_INT_MAX` | `disable_xmlrpc` | Desliga XML-RPC inteiro, inclusive pingback e multicall |
| `wp_is_application_passwords_available` → false; nota no perfil | `PHP_INT_MAX` / 20 | `disable_app_passwords` | Senhas de aplicativo |
| `init` / `wpat_security_integrity_check` / `admin_init` | 10 | sempre | Agenda cron, roda integridade, `maybe_sync_uploads_htaccess` |
| `user_profile_update_errors`, `validate_password_reset`, `woocommerce_save_account_details_errors`, `woocommerce_process_registration_errors` | 20 | senha forte ou vazada | Valida senha nova |
| `show_user_profile`, `edit_user_profile`, `user_new_form`, `resetpass_form` | 1 / 10 | senha forte ou vazada | Nota com as regras |
| `admin_init` | 1000 | `breached_passwords` | Aviso de senha vazada (depois do "Ocultar notices" @999) |
| `admin_enqueue_scripts` | 20 | sempre | `security.*` só na aba `security` |
| `wp_ajax_wpat_security_*` (5) | — | sempre | Ver AJAX |

### Força bruta
- `register_failure($ip, $username, $source)`: janela FIXA a partir da 1ª falha, guardada no transient `wpat_sec_fail_<md5(ip)>`; ao chegar em `bf_max_failures` → `lock_ip()` por `bf_lockout_minutes` + log + alerta.
- Usuário proibido que NÃO existe no site → bloqueio imediato; se existe, conta como qualquer falha.
- Conta: `wp_login_failed` (só `invalid_username`, `invalid_email`, `incorrect_password`), "esqueci a senha" para usuário inexistente, senha de aplicativo errada na REST, código 2FA errado.
- Whitelist (IP ou CIDR) nunca bloqueia. `is_ip_locked()` é falso com a proteção desligada, porque desligar tem que parar de bloquear na hora.
- O bloqueio vale só para autenticação (login, XML-RPC, senhas de aplicativo, "esqueci a senha"); o site continua navegável.
- ⚠️ `auth_guard_start` só age com usuário e senha preenchidos, porque o `wp-login.php` chama `wp_signon()` vazio em todo GET e geraria "login_failed" a cada visita.
- ⚠️ `on_app_password_failed` não conta dentro do `authenticate` (`$auth_depth`), porque ali o `wp_login_failed` já conta (contaria 2×).

### IP do visitante
- `get_client_ip()`: `REMOTE_ADDR` por padrão; cabeçalho (`CF-Connecting-IP`, `X-Forwarded-For`, `X-Real-IP`) só se o admin escolheu, sempre validado com `filter_var`; sem valor válido cai no `REMOTE_ADDR`. `X-Forwarded-For` (`pick_forwarded_ip`): último IP público da direita (cada proxy acrescenta à direita; o começo é do cliente), pulando saltos privados.
- `mask_login_errors` também mascara o "esqueci a senha": conta inexistente recebe o mesmo redirect do sucesso (`lostpassword_errors`, só no wp-login.php) e a confirmação diz "se a conta existir".
- Integridade: `issue_keys` (até `INTEGRITY_KEYS_CAP`) = já alertados; "novo" sai da lista completa; verificação parcial une com as chaves anteriores.
- ⚠️ nunca confiar em cabeçalho por padrão, porque qualquer cliente pode enviar `X-Forwarded-For`.

### Erros de login mascarados
- `mask_auth_error()` troca a MENSAGEM de `invalid_username`, `invalid_email`, `incorrect_password` por uma genérica com link para "esqueci a senha"; o CÓDIGO é mantido (contagem, Logs e o "shake" dependem dele).
- Mensagens do 2FA e o bloqueio (`wpat_locked`) passam intactos.

### Anti-enumeração
- `?author=N` no front → 404 (exceto quem tem `list_users`).
- REST `/wp/v2/users` e `/users/<id>`: só para quem lista usuários, o próprio usuário e quem edita conteúdo (seletor de autor do editor de blocos); visitante → 401; cobre `_embed`.
- oEmbed sem `author_name`/`author_url`; sitemap `users` desligado.

### PHP na pasta de uploads
- Bloco `# BEGIN WP Admin Toolkit` … `# END WP Admin Toolkit` no `uploads/.htaccess` negando `php[3-8]`, `phtml`, `phar`, `pht`, `phps` (Apache 2.2 e 2.4).
- Ligar no save aplica e confere; falha → volta a desligado e a UI mostra o motivo. Nginx/IIS não leem `.htaccess`: a aba mostra o snippet de Nginx em vez de fingir proteção.
- `maybe_sync_uploads_htaccess()` (`admin_init`, só admin, fora de AJAX, no máximo a cada 12h via `wpat_sec_htaccess_sync`) reaplica o bloco se sumiu.
- Desativação e uninstall removem o bloco.

### Integridade do núcleo
- `run_integrity_check($context)`: compara arquivos fora de `wp-content/` com os checksums oficiais do WordPress.org (`get_core_checksums`) no locale do PACOTE instalado (`$wp_local_package`), não no idioma do site.
- Reporta modificados, ausentes (exceto `readme.html`, `license.txt`, `wp-config-sample.php`, `wp-admin/install.php`, `xmlrpc.php`) e PHP desconhecido (lista ≤ 200); grava em `wpat_security_integrity`; alerta só para itens novos.
- Manual: trava `wpat_sec_integrity_lock` (120 s) contra dois cliques; saída do `get_core_checksums` descartada com `ob_start`, porque o `trigger_error` dele quebraria o JSON.

### Senhas
- Senha forte (`password_rule_failures`): falhas `length`, `username` (contém usuário/e-mail), `common` (`COMMON_WORDS`, também depois de desfazer o "leet"), `repeat`, `sequence`, `classes` (variedade de caracteres). Escopo `publishers` (quem publica) ou `all`.
- Senha vazada: HIBP Pwned Passwords por k-anonimato (só os 5 primeiros hex do SHA-1 saem do servidor), timeout 4 s. Na troca/cadastro (só se a senha passou nas regras) recusa com `wpat_breached_password`; no login checa depois da resposta.
- ⚠️ no login, só o SHA-1 fica em memória até o shutdown (`run_pending_breach_check`), nunca em banco, cron ou log; com PHP-FPM/LiteSpeed a resposta é entregue antes da chamada externa, senão o timeout cai para 2 s.
- Resultado cacheado por usuário + impressão da senha (`wpat_sec_hibp_<uid>_<fp>`: 1 dia; 1h se a API falhou); API fora → log no máximo 1×/h.

### Alertas
- `send_alert($subject, $message, $bypass_quota = false)`: texto puro, rodapé com link da aba; destinatários = `alert_recipients` ou `admin_email`.
- Teto global de 50 e-mails/hora (`wpat_sec_alerts`) e de 10 alertas de bloqueio/hora (`wpat_sec_lock_alerts`), porque um ataque distribuído não pode virar gerador de spam (o log continua).
- Login de admin: guarda sempre os últimos 10 IPs (assim ligar "só IP novo" depois não dispara em todo login).

### API estática (contratos com 2FA, uninstall e templates)
- `get_client_ip()`, `is_ip_locked($ip)`, `register_failure()`, `lockout_message($ip)`, `send_alert()`, `get_settings()`, `get_lockouts()`, `unlock_ip()`, `clear_lockouts()`, `run_integrity_check()`, `uploads_htaccess_status()`, `detect_ip_sources()`, `forbidden_usernames_existing()`, `deactivate()`, `uninstall_cleanup()`, `remove_uploads_htaccess_block()`.
- ⚠️ o arquivo não executa nada no escopo global e não depende de outras classes, porque o `uninstall.php` o inclui sozinho.

### AJAX
- Nonce `wpat_security` (`wpatSecurity.nonce`) + `manage_options` + Restringir Acesso (`verify_ajax()`, JSON 403).
- `wpat_security_save_settings` (`settings[]`; aplica `.htaccess`, reagenda integridade; devolve settings, inválidos, status do `.htaccess`, IP atual), `wpat_security_unlock_ip` (`ip`), `wpat_security_clear_lockouts`, `wpat_security_run_integrity` (409 se já rodando), `wpat_security_test_alert` (ignora a cota).

---

## Módulo 2FA

`includes/modules/class-two-factor.php` · classe `WPAT_Two_Factor`. Configuração na aba Segurança (`partials/security-2fa.php`); uso pessoal no perfil.

### Contrato — `wpat_2fa` (autoload sim)
```php
[
    'enabled'              => bool,     // true
    'required_roles'       => string[], // [] — funções obrigadas a usar 2FA
    'grace_days'           => int,      // 7 (0–90) — prazo para configurar
    'remember_device_days' => int,      // 30 (0–90); 0 = não oferece "lembrar"
    'xmlrpc_policy'        => string,   // block_password | allow
    'required_since'       => [ role => timestamp ], // interno: quando cada função virou obrigatória
]
```
- `is_enforcing()` = `enabled` e sem `WPAT_DISABLE_2FA` e com criptografia disponível (sodium ou AES-256-GCM). Fora disso, os hooks de login nem são registrados.
- `required_since`: mantém a data das funções que continuam obrigatórias, "agora" para as novas e descarta as removidas (se voltarem, o prazo recomeça). `public_settings()` tira esse campo do JS.
- Funções validadas contra `wp_roles()` só no save, porque no `plugins_loaded` isso instanciaria o `WP_Roles` antes do core.

### User meta (`_wpat_2fa_*`)
- `_wpat_2fa_secret`: segredo cifrado — `s1:` + base64(nonce 24 + caixa) [libsodium secretbox] ou `o1:` + base64(iv 12 + tag 16 + cifrado) [AES-256-GCM]; chave de 32 bytes derivada de `wp_salt('auth')`.
- `_wpat_2fa_enabled` (`'1'` = ativo; ausente = inativo), `_wpat_2fa_last_step` (anti-replay), `_wpat_2fa_enrolled_at`, `_wpat_2fa_grace_started`.
- `_wpat_2fa_recovery`: UMA linha de usermeta por código (hash `wp_hash_password`), 10 códigos de 10 caracteres sem 0/o/1/l/i.
- `_wpat_2fa_devices`: `[{id, hash (HMAC do validador), created, expires, label}]`, no máximo 20.
- ⚠️ trocar as chaves do `wp-config.php` torna os segredos ilegíveis; os códigos de recuperação continuam valendo para o usuário reconfigurar (por isso `wp_hash_password` e não HMAC com salt).
- ⚠️ "ativo" depende só da flag: segredo sumido/ilegível continua exigindo código (fail closed; entra com recuperação ou reset de admin).
- ⚠️ consumo de código de recuperação é atômico porque cada hash é uma linha e só um `delete_user_meta(…, $hash)` concorrente devolve true.

### TOTP
- RFC 6238: SHA-1, 6 dígitos, 30 s, segredo de 20 bytes em Base32. Aceita ±1 passo e recusa passo ≤ `_wpat_2fa_last_step`.
- URI `otpauth://` com issuer (filtro `wpat_2fa_issuer`) e conta limitados a 40 bytes cada, porque precisa caber no QR versão 10-M.

### Hooks registrados
| Hook | Prioridade | Condição | Faz |
|---|---|---|---|
| `admin_enqueue_scripts` | 20 | sempre | Assets no perfil, `users.php` e aba `security` |
| `show_user_profile`, `edit_user_profile` | 10 | sempre | Seção 2FA do perfil |
| `manage_users_columns`, `manage_users_custom_column` | 10 | sempre | Coluna `wpat_2fa` |
| `login_form_wpat_2fa` | 10 | sempre | `handle_login_step()` (form antigo com módulo desligado volta para o login) |
| `profile_update`, `after_password_reset` | 10 | sempre | Trocar a senha esquece os dispositivos lembrados |
| `wp_ajax_wpat_2fa_*` (7) | — | sempre | Ver AJAX |
| `wp_login` | -100000 | `is_enforcing()` | `on_wp_login()`: 1ª etapa |
| `set_logged_in_cookie` | 10 | `is_enforcing()` | Guarda o token de sessão para revogar |
| `authenticate` | 100 | `is_enforcing()` | `xmlrpc_guard()` |
| `application_password_did_authenticate` | 10 | `is_enforcing()` | Marca autenticação por senha de aplicativo |
| `shake_error_codes` | 10 | `is_enforcing()` | Códigos do 2FA sacodem o form |
| `admin_init` | `PHP_INT_MAX` | `is_enforcing()` | Aviso do prazo (depois do "Ocultar notices" @999) |
| `admin_init` | 1 | `is_enforcing()` | `maybe_force_enrollment_redirect()` |

### Fluxo de login
1. O WP valida usuário e senha e dispara `wp_login` com os cookies já emitidos.
2. `on_wp_login` @-100000 decide: `none` → segue; `verify` com dispositivo lembrado → segue; contexto confiável (XML-RPC, WP-CLI, cron) → segue.
3. Request sem HTML (AJAX, REST, JSON) → revoga o login e `wp_die` 403 ("entre pela página de login").
4. Revoga cookie + sessão (`abort_login`), cria token aleatório de 256 bits (campo oculto; no servidor só o hash como chave do transient `wpat_2fa_lt_*`, preso ao usuário e IP) e renderiza a página de código (`login_header()`), que posta em `wp_login_url()?action=wpat_2fa`.
5. Prazo esgotado sem 2FA (`enroll`): gera segredo, mostra QR + chave e exige confirmar com código; depois mostra os códigos de recuperação.
6. Código certo → emite o cookie, opcionalmente lembra o dispositivo, e re-dispara `wp_login` com a guarda `$completing`, porque Logs/Segurança precisam registrar o login de verdade.
- Token: 5 min na verificação, 15 min no cadastro forçado; 5 tentativas por token; `save_token()` mantém o vencimento original.
- Cada código errado: `do_action('wpat_2fa_failed', $user_login, $ip)` (a Segurança conta como senha errada); IP bloqueado vê a mensagem de bloqueio.
- ⚠️ trava atômica `wpat_2fa_lock_<hash>` (`INSERT IGNORE`, 30 s, liberada no shutdown) pega ANTES de ler o transient, porque N POSTs simultâneos com o mesmo token multiplicariam o limite de tentativas.
- ⚠️ no cadastro forçado tudo é preparado ANTES de revogar o cookie, porque se algo falhar quem ainda não tem 2FA entra normalmente.
- ⚠️ `redirect_to` e `rememberme` ficam no transient, porque o POST da etapa do código não pode trocá-los.

### Dispositivos lembrados
- Cookie `wpat_2fa_rd_<16 hex de HMAC(user)>` (`httponly`, `secure` com HTTPS, `SameSite=Lax`), valor `seletor.validador.vencimento.assinatura`.
- A assinatura HMAC barra cookie forjado sem consultar o banco; o meta guarda só o HMAC do validador (permite revogar). Gravado em `COOKIEPATH` e `SITECOOKIEPATH`, porque o `wp-login.php` e a URL de login customizada usam caminhos diferentes.
- Expira em `remember_device_days`; trocar a senha ou "Esquecer dispositivos" apaga todos.

### XML-RPC
- `xmlrpc_policy = block_password`: login por SENHA DA CONTA é recusado para quem tem 2FA e para quem deveria ter (`login_requirement()` = `enroll`) (o XML-RPC não pede código). Senhas de aplicativo continuam valendo (o `application_password_did_authenticate` dispara antes do @100).

### Funções obrigatórias e prazo
- Usuário de função obrigatória sem 2FA: aviso no admin com os dias restantes (`grace_state`); prazo esgotado → cadastro forçado no próximo login.
- Sessão aberta com prazo esgotado: `maybe_force_enrollment_redirect()` restringe o painel ao perfil até configurar; só GET de tela (POST, AJAX e uploads em andamento seguem).

### AJAX
- Nonce `wpat_2fa` (`wpat2FA.nonce`).
- Próprio usuário (`guard_self()`: nonce + logado + `is_enforcing`): `wpat_2fa_begin_enroll` (reconfigurar exige confirmar posse), `wpat_2fa_confirm_enroll`, `wpat_2fa_disable` (recusado se a função exige 2FA), `wpat_2fa_regenerate_codes` (exige `verify_owner`: códigos novos passariam no verify de reconfigurar/desativar), `wpat_2fa_forget_devices`.
- Etapa do código no login: além de 5 tentativas por token, 10 falhas por usuário somando logins travam 15 min (`wpat_2fa_lf_<uid>`, log `2fa_user_locked` + alerta).
- Admin (`guard_admin()`: nonce + `manage_options` + Restringir Acesso): `wpat_2fa_save_settings`, `wpat_2fa_admin_reset` (`can_admin_reset()`: `edit_user` no alvo e nunca a própria conta).
- `verify_owner()`: código do app, código de recuperação ou senha; trava `vf|<uid>` e no máximo 5 falhas por 15 min (`wpat_2fa_vf_<uid>`), porque quem roubou a sessão não pode testar códigos à vontade.
- Cadastro pelo perfil: segredo pendente em `wpat_2fa_pending_<uid>` (15 min).

### JS e assets
- `two-factor.js` + `two-factor.css` + `wpat-qrcode.js` (quando há QR). Login: deps `login`, sem jQuery.
- `wpat2FA` = `{context: login|profile|settings, strings}`; fora do login também `ajaxUrl` e `nonce` (a etapa do login não usa AJAX).

---

## Contrato de opções completo

| Option | Módulo | Tipo | Autoload | Criada por |
|---|---|---|---|---|
| `wpat_admin_panel` | Admin Panel | array | sim | ativação / save genérico |
| `wpat_menu_editor` | Menu Editor (flat) | array | sim | ativação / `wpat_save_menu` |
| `wpat_menu_editor_smart` | Menu Editor (Smart) | array | sim | Smart Renaming / `wpat_save_menu` |
| `wpat_smart_rename_enabled` | Menu Editor | bool | sim | toggle / reset |
| `wpat_utilities` | Utilities | array | sim | ativação / save genérico |
| `wpat_images` | Imagens | array | sim | ativação, `maybe_migrate()`, save genérico |
| `wpat_images_log` | Imagens | array (≤ 300) | não | engine |
| `wpat_images_stats` | Imagens | array | não | `write_meta()` |
| `wpat_logs` | Logs | array | sim | `wpat_logs_save_settings` |
| `wpat_logs_db_version` | Logs | string | sim | `install()` |
| `wpat_security` | Segurança | array | sim | `wpat_security_save_settings` |
| `wpat_security_lockouts` | Segurança | array (≤ 1000) | não | bloqueios |
| `wpat_security_integrity` | Segurança | array | não | verificação de integridade |
| `wpat_2fa` | 2FA | array | sim | `wpat_2fa_save_settings` |
| `wpat_su_lock_<id>` | Snippets | `time()` | não | trava do single-use (`INSERT IGNORE`) |
| `wpat_2fa_lock_<hash>` | 2FA | `time()` | não | trava do login/perfil (`INSERT IGNORE`) |
| `blog_public` (core) | Utilities | int | — | save genérico (atalho; não é nossa) |

- Options vigiadas pelos Logs (`wpat_option_names()`): `wpat_admin_panel`, `wpat_utilities`, `wpat_menu_editor`, `wpat_menu_editor_smart`, `wpat_smart_rename_enabled`, `wpat_images`, `wpat_logs`, `wpat_security`, `wpat_2fa`. Option nova do plugin entra nessa lista e no `uninstall.php`.

---

## Post types, taxonomias e transients

### Post types, status e taxonomias
| Item | Módulo | Notas |
|---|---|---|
| `wpat_snippet` (CPT) | Snippets | `post_title` = nome, `post_content` = código, `post_excerpt` = descrição; caps = `manage_options` |
| `wpat-error` (post status) | Snippets | Snippet auto-desativado por erro; `internal` |
| `wpat_snippet_tag` (taxonomia) | Snippets | Tags livres, não hierárquica, metabox nativa |

### Tabela própria
| Tabela | Módulo | Notas |
|---|---|---|
| `{prefix}wpat_logs` | Logs | Versão em `wpat_logs_db_version`; apagada no uninstall |

### Post meta e user meta
| Chave | Onde | Módulo |
|---|---|---|
| `_wpat_type`, `_wpat_scope`, `_wpat_priority`, `_wpat_executed`, `_wpat_last_error` | post (`wpat_snippet`) | Snippets |
| `_wpat_img_optimized`, `_wpat_img_exclude` | post (anexo) | Imagens |
| `_wpat_security_login_ips`, `_wpat_security_breached` | user | Segurança |
| `_wpat_2fa_secret`, `_enabled`, `_last_step`, `_recovery`, `_enrolled_at`, `_grace_started`, `_devices` | user | 2FA |

### Transients
| Transient | TTL | Módulo | Descrição |
|---|---|---|---|
| `wpat_original_menu` | `DAY_IN_SECONDS` | Menu Editor | Snapshot do menu antes das customizações |
| `wpat_admin_bar_nodes` | `HOUR_IN_SECONDS` | Admin Panel | Nós de 1º nível da admin bar (lista na settings page) |
| `wpat_last_crash` | `HOUR_IN_SECONDS` | Snippets | `{snippet_id, message, file, line}` do último fatal |
| `wpat_syntax_error_<id>` | 60 s | Snippets | Mensagem do parse error para o notice pós-save |
| `wpat_logs_install_failed` | `HOUR_IN_SECONDS` | Logs | Backoff do dbDelta |
| `wpat_sec_fail_<md5(ip)>` | janela restante (≥ 60 s) | Segurança | `{count, first}` da janela de falhas |
| `wpat_sec_hibp_<uid>_<fp>` | 1 dia (1h se API falhou) | Segurança | Checagem HIBP no login já feita |
| `wpat_sec_hibp_down` | `HOUR_IN_SECONDS` | Segurança | "HIBP indisponível" registrado |
| `wpat_sec_alerts` / `wpat_sec_lock_alerts` | `HOUR_IN_SECONDS` | Segurança | Contadores de alertas por hora |
| `wpat_sec_integrity_lock` | 120 s | Segurança | Verificação manual em andamento |
| `wpat_sec_htaccess_sync` | 12h | Segurança | Última reaplicação do bloco do `.htaccess` |
| `wpat_2fa_lt_<sha256>` | 5 min / 15 min | 2FA | Token da etapa de código / cadastro forçado |
| `wpat_2fa_pending_<uid>` | 15 min | 2FA | Cadastro pendente pelo perfil |
| `wpat_2fa_vf_<uid>` | 15 min | 2FA | Falhas de `verify_owner` |
| `wpat_2fa_lf_<uid>` | 15 min | 2FA | Falhas do código no login, por usuário |

- `wpat_executing_snippet` não é mais gravado (o sentinel é a propriedade da instância); a constante e o `delete_transient` do uninstall continuam.
- ⚠️ todo transient do plugin começa com `wpat_`, porque o uninstall varre `_transient_wpat_%` e `_transient_timeout_wpat_%`.

### Cron e cookies
| Item | Módulo | Notas |
|---|---|---|
| `wpat_logs_purge` (diário) | Logs | Agendado no `init`; limpo na desativação e no uninstall |
| `wpat_security_integrity_check` (diário) | Segurança | Horário aleatório; limpo na desativação e no uninstall |
| cookie `wpat_2fa_rd_<hmac>` | 2FA | Dispositivo lembrado; `httponly`, `secure` quando HTTPS |

---

## Ações AJAX — mapa completo

Nenhuma ação `wp_ajax_nopriv_*`: tudo exige login.

| Action | Arquivo (`includes/…class-*.php`) | Nonce | Permissão | Descrição |
|---|---|---|---|---|
| `wpat_save_settings` | core | `wpat_nonce` | admin | Save de `admin_panel`, `utilities` ou `images` |
| `wpat_get_admin_bar_items` | core | `wpat_nonce` | admin | Devolve `wpat_admin_bar_nodes` |
| `wpat_get_menu_structure` | menu-editor | `wpat_nonce` | admin | Snapshot + estado do editor |
| `wpat_save_menu` | menu-editor | `wpat_nonce` | admin | Salva o Menu Editor (`menu_data` JSON) |
| `wpat_reset_menu` | menu-editor | `wpat_nonce` | admin | Restaura o padrão |
| `wpat_apply_smart_rename` | menu-editor | `wpat_nonce` | admin | Liga o Smart (reusa ou gera) |
| `wpat_toggle_smart_rename` | menu-editor | `wpat_nonce` | admin | Liga/desliga o flag Smart |
| `wpat_delete_snippet` | snippets | `wpat_nonce` | admin | Apaga snippet (`id`) |
| `wpat_toggle_snippet` | snippets | `wpat_nonce` | admin | `publish` ↔ `draft` |
| `wpat_bulk_snippets` | snippets | `wpat_nonce` | admin | activate/deactivate/delete em lote |
| `wpat_export_snippets` | snippets | `wpat_nonce` | admin | Download JSON (form POST; erro = `wp_die` 403) |
| `wpat_import_snippets` | snippets | `wpat_nonce` | admin | Import multipart (sempre `draft`) |
| `wpat_images_scan` | image-optimizer | `wpat_nonce` | admin | Contadores da biblioteca |
| `wpat_images_process_batch` | image-optimizer | `wpat_nonce` | admin | Processa um lote (`force`, `since`) |
| `wpat_images_remove_all` | image-optimizer | `wpat_nonce` | admin | Apaga sidecars e metas em lotes |
| `wpat_images_optimize_one` | image-optimizer | `wpat_nonce` | admin | Um anexo (`id`, `resume`) |
| `wpat_images_clear_log` | image-optimizer | `wpat_nonce` | admin | Limpa o log |
| `wpat_logs_query` | system-logs | `wpat_logs` | admin | Lista paginada com filtros |
| `wpat_logs_get_entry` | system-logs | `wpat_logs` | admin | Detalhe de um registro |
| `wpat_logs_export` | system-logs | `wpat_logs` | admin | Download CSV (erro = `wp_die` 403) |
| `wpat_logs_clear` | system-logs | `wpat_logs` | admin | Apaga um tipo (registra `logs_cleared`) |
| `wpat_logs_save_settings` | system-logs | `wpat_logs` | admin | Salva `wpat_logs` e roda o expurgo |
| `wpat_security_save_settings` | security | `wpat_security` | admin | Salva `wpat_security` (+ `.htaccess`) |
| `wpat_security_unlock_ip` | security | `wpat_security` | admin | Desbloqueia um IP |
| `wpat_security_clear_lockouts` | security | `wpat_security` | admin | Remove todos os bloqueios |
| `wpat_security_run_integrity` | security | `wpat_security` | admin | Verificação manual (409 se em andamento) |
| `wpat_security_test_alert` | security | `wpat_security` | admin | E-mail de teste (ignora a cota) |
| `wpat_2fa_save_settings` | two-factor | `wpat_2fa` | admin | Salva `wpat_2fa` |
| `wpat_2fa_admin_reset` | two-factor | `wpat_2fa` | admin + `edit_user` | Zera o 2FA de outro usuário |
| `wpat_2fa_begin_enroll` | two-factor | `wpat_2fa` | logado (própria conta) | Novo segredo pendente |
| `wpat_2fa_confirm_enroll` | two-factor | `wpat_2fa` | logado (própria conta) | Confirma com código e ativa |
| `wpat_2fa_disable` | two-factor | `wpat_2fa` | logado + `verify_owner` | Desativa (se a função não exige) |
| `wpat_2fa_regenerate_codes` | two-factor | `wpat_2fa` | logado + `verify_owner` | Novos códigos de recuperação |
| `wpat_2fa_forget_devices` | two-factor | `wpat_2fa` | logado (própria conta) | Esquece dispositivos lembrados |

- **admin** = `manage_options` + Restringir Acesso (`WPAT_Core::user_can_access_plugin()`); falha → JSON 403 ("Sem acesso ao plugin." na restrição).
- ⚠️ nome da ação idêntico no JS e no PHP (causa clássica de falha silenciosa, Sessão 1).
- ⚠️ save de snippet NÃO é AJAX: vai pelo `save_post_wpat_snippet` com nonce `wpat_snippet_metaboxes`.
- ⚠️ `wpat_save_settings` faz whitelist de módulos, porque `module` desconhecido regravaria `wpat_<module>` com `[]` (zerando, por exemplo, `wpat_menu_editor_smart`).
