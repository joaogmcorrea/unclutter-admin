# Changelog — Unclutter Admin (antes WP Admin Toolkit)

> **Para Agentes de IA:** registro do que mudou em cada versão, para quem usa o plugin. Mudança nova entra em `[Unreleased]`; a skill `versionamento` transforma o bloco em versão.

## Diretrizes

1. **SemVer** `MAJOR.MINOR.PATCH`, sem `X.10.0` (depois de `X.9.9` vem `(X+1).0.0`). Processo completo na skill `versionamento` (commit + tag git + zip + Release no GitHub).
2. **Entrada curta (~1 KB por versão):** o que mudou para quem usa. Porquês, medições e armadilhas vão para a sessão (`_docs/sessoes/`); hooks e contratos, para o `SCRIPTS-LOGIC.md`. O fiscal (`python3 _docs/docs-check.py`) acusa a entrada mais recente acima de 1,5 KB.
3. **Particípio passado** nas seções: Adicionado, Alterado, Corrigido, Removido.

---

## [Unreleased] - Em desenvolvimento

---

## [1.4.0] - 23/12/2026

### Alterado
- A interface do plugin agora é em **inglês por padrão**, com a tradução para o português do Brasil embutida. Site (ou usuário) com o WordPress em português do Brasil continua vendo tudo em português; nos demais idiomas aparece o inglês.
- Os nomes que o Smart Renaming cria (SITE, LOJA, Painel, Pedidos…) seguem o idioma de quem o liga. Menus já montados mantêm os nomes gravados.
- Datas e números seguem o idioma do WordPress.
- Registros novos dos Logs saem no idioma de quem gerou o evento; os antigos ficam como estavam.

---

## [1.3.2] - 23/12/2026

### Corrigido
- Edição do GitHub: o WordPress não oferece mais a versão do diretório do WordPress.org como atualização. Ela tem o mesmo slug e removeria o módulo Snippets do site. Atualize esta edição pelo zip do GitHub.

---

## [1.3.1] - 17/12/2026

### Alterado
- Segurança: a verificação diária de integridade do WordPress agora vem desligada e só consulta o WordPress.org depois que um admin a liga (ou clica em "Verificar agora"). Quem já salvou a aba Segurança mantém a escolha.
- Edição do WordPress.org: com o WP Admin Toolkit (ou outra cópia) ativo, o plugin não desativa mais nada sozinho. Ele espera e mostra um aviso com o botão "Desativar". Na edição do GitHub, a troca continua automática.

### Corrigido
- Nome de usuário tentado, cabeçalhos de IP, códigos do 2FA e dados do Menu Editor são sanitizados já na leitura.

---

## [1.3.0] - 08/12/2026

### Adicionado
- Opção **"Todos"** em toda configuração por tipo de usuário: Menu Editor (ocultar item ou grupo e "Aplicar Para"), itens da admin bar, Admin Notices e funções obrigatórias do 2FA. "Todos" vale para todo mundo, inclusive tipos de usuário criados depois (na admin bar, também visitantes). Desmarcar um tipo desmarca "Todos"; marcar todos marca "Todos". Configurações já salvas continuam valendo como estão.

### Corrigido
- Ícones de botões (Menu Editor: Novo Grupo, Novo Link, expandir/colapsar; Imagens: Otimizar, Re-otimizar, Remover; Snippets: Adicionar) ficavam abaixo do texto: o WordPress dá `line-height: 1.9` aos dashicons dentro de `.button`. Uma regra única centraliza ícone e texto em todas as telas.

---

## [1.2.0] - 08/12/2026

### Alterado
- O plugin passa a se chamar **Unclutter Admin** (pasta, arquivo e text domain `unclutter-admin`; página `admin.php?page=unclutter-admin`, o link antigo redireciona). Para migrar do WP Admin Toolkit: enviar o zip, ativar (o antigo é desativado sozinho, as configurações continuam) e então excluir o WP Admin Toolkit.
- Senhas vazadas (Have I Been Pwned) agora vêm desligadas: só consultam o serviço externo depois que um admin liga.
- CSS e JS do plugin saem pelas filas do WordPress (`wp_add_inline_style`/`wp_add_inline_script`); o logo da admin bar só é impresso quando a barra aparece.

### Corrigido
- Entradas sanitizadas: URL de retorno do 2FA, cookie de dispositivo lembrado, caminho registrado nos logs e linhas inválidas devolvidas pela aba Segurança; o Menu Editor não ecoa mais o payload recebido em erro.
- Imagens: "Remover tudo" não mexe no limite de tempo do PHP.

---

## [1.1.0] - 08/12/2026

### Adicionado
- Segurança: "Proxies confiáveis" (1–5) para escolher qual IP do `X-Forwarded-For` é o do visitante.
- Smart Renaming: plugins e tipos de conteúdo novos entram sozinhos no grupo certo (SITE, LOJA ou PLUGINS); "Perfil" em CONFIGURAÇÕES para quem não é admin; cabeçalhos de grupo pelo teclado e com 44 px no celular.

### Alterado
- Smart Renaming: SITE vem primeiro na estrutura padrão (Painel no topo); renomes dos submenus do WooCommerce (Pedidos, Clientes, Cupons…). Requer WordPress 6.0+.

### Corrigido
- Menu lateral minimizado ou estreito com grupos: todos os itens aparecem; o grupo da página atual abre sozinho; A-Z respeita acentos.
- Segurança e 2FA: "esqueci a senha" não revela se o e-mail existe; limite de falhas do código por conta; XML-RPC só bloqueia quem tem o prazo do 2FA vencido.
- Snippets: o modo seguro vale até sair (15 min) e o código não é mais alterado ao salvar.
- Utilities: salvar que trancaria o próprio admin é recusado; o checkbox volta se o save falhar.
- Imagens: miniatura nova não apaga as versões WebP/AVIF; "Remover EXIF" pega imagens parciais.
- Logs: tentativas de login seguidas viram uma linha; limpeza pelo WP-Cron.

---

## [1.0.0] - 08/12/2026

### Alterado
- Primeira versão estável: o mesmo código da 0.9.6, que passou no Plugin Check e foi submetido ao diretório do WordPress.org. Sem mudança de funcionalidade.

---

## [0.9.6] - 08/12/2026

### Alterado
- `Plugin URI` aponta para o repositório no GitHub. O diretório do WordPress.org recusa o envio quando ele é igual ao `Author URI`.

---

## [0.9.5] - 08/12/2026

### Adicionado
- Edição para o diretório do WordPress.org, "Site Admin Toolkit" (`_docs/empacotar-wporg.sh`): o mesmo plugin sem a aba Snippets, com `readme.txt`.

### Alterado
- Cabeçalho do plugin ganha `License URI` (GPL v2); o repositório passa a ter o arquivo `LICENSE`.
- A aba Snippets só aparece quando o módulo está no pacote. O aviso de cópias duplicadas reconhece também a edição "Site Admin Toolkit".
- Código revisado pelo Plugin Check do WordPress.org (zero erros e avisos): escape de saída, `wp_unslash` + sanitização nas entradas, `wp_delete_file`/`wp_parse_url`, comentários para tradutores. Sem mudança de comportamento.

---

## [0.9.4] - 08/12/2026

### Corrigido
- Menu Editor: "Novo Link" e "Novo Grupo" sempre abrem limpos. Antes, depois de Cancelar ou fechar, o rascunho (título, ícone, destino) voltava ao reabrir.
- Menu Editor: ícones SVG de plugins (ex.: WP Mail Logging) aparecem no editor, em cinza, mesmo quando o SVG original é branco.
- Menu Editor: um grupo vazio mostra a área "Arraste itens para cá", fácil de acertar. O nome do grupo não quebra mais em duas linhas por causa dos botões.

---

## [0.9.3] - 08/12/2026

### Corrigido
- Menu Editor: escolher, cancelar ou fechar o seletor de ícone não fecha mais o modal "Novo Link", "Novo Grupo" ou "Editar Item"; Esc fecha só o modal de cima.
- Menu Editor: renomear um item mantém o contador (pedidos, comentários, atualizações) no menu lateral, inclusive no formato do WooCommerce.
- Menu Editor: um link customizado para uma página que já está no menu (ex.: Mídia) não move mais o item original para o fim nem herda o submenu dele.
- Menu Editor: renomear, trocar o ícone e ocultar um link customizado agora valem no menu lateral.
- Menu Editor com WooCommerce: o menu lateral segue a ordem do editor (Produtos não é mais puxado para depois de WooCommerce), nos dois modos.
- Smart Renaming: Pagamentos, Marketing e menus de loja entram em LOJA; itens sem grupo ficam sob um grupo "OUTROS", que recolhe.

### Alterado
- Menu Editor: o salvamento automático não recarrega mais a página (a rolagem e os modais ficam onde estão). O botão "Atualizar menu lateral" aparece depois de salvar.
- Menu Editor: na primeira vez que o Smart Renaming é ligado, ele herda os nomes, ícones, ocultos e links do modo plano. A tela avisa que cada modo guarda suas próprias personalizações.
- Menu Editor: o editor mostra o contador atual de cada item, "N subitens" no lugar de "(N)" e onde ficam os separadores. O handle de arraste ficou alinhado.

---

## [0.9.2] - 06/11/2026

### Corrigido
- Smart Renaming: com um grupo oculto (ex.: BLOG), o header dele continuava no menu lateral e "puxava" itens de outro grupo (Páginas e Aparência apareciam sob BLOG, embora o editor os mostrasse em SITE). O mesmo valia para um item oculto individualmente. Agora o menu lateral segue exatamente os grupos do editor.
- Para quem está fora do "Aplicar Para", o menu lateral não ganha mais headers de grupo soltos sobre o menu original.

---

## [0.9.1] - 05/11/2026

### Corrigido
- Excluir uma cópia duplicada do plugin (ex.: a instalada por um zip sem a pasta `wp-admin-toolkit/`, que o WordPress não reconhece como o mesmo plugin) apagava as configurações, snippets e logs da cópia ativa. Agora a exclusão de outra cópia não apaga nada.

### Adicionado
- Aviso na tela de Plugins quando há outra cópia do WP Admin Toolkit instalada.

---

## [0.9.0] - 05/11/2026

### Adicionado
- **Aba Segurança:** bloqueio de força bruta por IP (usuários proibidos, IPs liberados, origem do IP configurável), erros de login genéricos, bloqueio da descoberta de usuários, XML-RPC e senhas de aplicativo desligáveis, PHP bloqueado em `uploads`, integridade do núcleo pelos checksums do WordPress.org, senha forte, senhas vazadas (Have I Been Pwned) e alertas por e-mail.
- **2FA por app autenticador:** códigos de recuperação, "lembrar este dispositivo", obrigatório por função com carência, redefinição pelo admin no perfil e constante `WPAT_DISABLE_2FA` para emergência.
- Eventos de segurança e 2FA na aba Logs.

### Corrigido
- A URL de login customizada carregava o `wp-login.php` antes do `init` (erro fatal em telas de login e avisos de tradução); agora ele é carregado no `wp_loaded`.

> Entrada integral: `_docs/arquivo/0.x/CHANGELOG-v0.9.0-integral.md`.

---

## [0.8.0] - 05/11/2026

> **Imagens, Logs do sistema, Snippets CSS/JS e restrição de acesso em todo o plugin.** Inclui as correções da validação manual da v0.7.1 num WordPress real (2 críticas: admins perdiam `manage_options` e XSS no SVG) — decisão do owner de não lançar uma v0.7.2 separada. Tudo testado de ponta a ponta no WordPress Playground (WP 7.1.4) em 04–05/11/2026.

### Adicionado (Fase 2 da v0.8.0 — Imagens e Logs)
- **Nova aba "Imagens" (módulo `WPAT_Image_Optimizer`) — versões paralelas:** o JPG/PNG/GIF original e as miniaturas do WordPress nunca são alterados; o plugin grava `foto.jpg.webp` / `foto.jpg.avif` ao lado de cada arquivo (original, todos os tamanhos e `original_image`) e entrega no site via `<picture>` (AVIF → WebP → original). Desligar = volta ao `<img>` normal.
  - WebP e AVIF com detecção do suporte do servidor e qualidade separada; miniaturas incluídas; versão que não fica menor é descartada ("sem ganho").
  - Redimensionamento por aresta longa via `big_image_size_threshold` do core (não destrutivo — o original fica como `original_image`).
  - Remoção de EXIF/XMP/IPTC (GPS, câmera) dos JPEGs **sem recompressão** (pula fotos com Orientação ≠ 1); as versões WebP/AVIF nunca carregam metadados.
  - GIF animado: "ignorar" (padrão) ou WebP animado via Imagick — só aceito se o arquivo realmente for animado.
  - Exclusões por padrão de nome (`logo-*`), tamanho mínimo e por imagem ("Não otimizar esta imagem" no anexo).
  - Conversão em lote com progresso, pausar/continuar, "Re-otimizar tudo" e "Remover versões otimizadas" (desfazer geral); coluna "Otimização" e ação "Otimizar agora" na Biblioteca de Mídia; log com totais de economia.
  - Ajuste de quantas imagens do topo carregam sem lazy loading (`wp_omit_loading_attr_threshold`).
  - Migração automática das configurações do modo antigo (WebP no upload).
- **Nova aba "Logs" (módulo `WPAT_System_Logs`) — tabela própria `{prefix}wpat_logs`:**
  - **Atividades** por usuário (4 grupos liga/desliga): login/logout/falhas/redefinição de senha; posts, páginas, snippets e mídia; usuários, plugins, temas e atualizações; configurações do WordPress (antigo → novo) e do plugin (chaves alteradas).
  - **E-mails:** destinatário, assunto, cabeçalhos, status (enviado/falhou + erro) e corpo (decisão do owner); HTML exibido em `<iframe sandbox>` com CSP que bloqueia recursos remotos.
  - **Erros do PHP:** avisos e fatais com arquivo:linha e componente (plugin/tema/core), repetições agrupadas com contador, sem desligar o `debug.log`.
  - Filtros, paginação, exportação CSV (`;` + BOM, proteção contra fórmula), limpar por tipo, retenção em dias + limite de linhas (cron diário `wpat_logs_purge`), anonimização de IP opcional.
  - API `WPAT_System_Logs::log()` para os outros módulos.

### Alterado (Fase 2 da v0.8.0)
- **Modo "converter para WebP no upload e substituir o arquivo" removido** (hook/método `convert_to_webp` e seção WebP da aba Utilities, que agora aponta para a aba Imagens). Sites que já usavam mantêm seus WebP; as configurações migram.
- `collectFormData` (admin.js) passou a coletar `textarea` e `select`.
- Layout do settings: `.wpat-content` e `.wpat-col-right` com `min-width: 0` (tabelas largas não estouram mais a página em telas de 1024px).

### Adicionado (Fase 1 da v0.8.0)
- **Snippets CSS e JS** além de PHP: meta `_wpat_type`; CSS impresso no `<head>` e JS no rodapé (site e/ou admin, conforme o escopo); seletor de tipo no editor com CodeMirror trocando de modo ao vivo; badge e filtro por tipo na lista; `type` no export/import. `</style>`/`<script>` dentro do código são neutralizados; safe mode desliga CSS/JS; CSS/JS não são impressos na página do plugin nem no editor de snippet (telas de recuperação).
- **Trava atômica do single-use** (`wpat_su_lock_<id>` via `INSERT IGNORE`, órfã após 60s) — elimina a execução dupla em requests concorrentes.
- **Restrição de acesso em todo o plugin:** helper `WPAT_Core::user_can_access_plugin()`; aplicado nos AJAX do Menu Editor e dos Snippets e nas telas nativas do CPT (editar, novo, lista, revisões).
- **Menu Editor:** posição de custom item dentro do grupo é salva; separadores nativos do WP preservados no modo flat.

### Alterado (Fase 1 da v0.8.0)
- **Sanitizador SVG reescrito como allowlist** (PHP puro, sem dependência): só elementos/atributos SVG conhecidos passam; DOCTYPE, processing instructions e comentários removidos; `href` restrito por elemento; CSS de `<style>`/`style=""` filtrado. `<style>` volta a ser aceito (exports do Illustrator dependem dele).
- **Smart Rename:** religar reaproveita os grupos salvos em vez de regenerar (nomes, ordem, A-Z, ocultações e custom items preservados). Regenerar só pelo "Restaurar".
- **Modal de ocultar (item e grupo):** item oculto para todos abre com todas as roles marcadas; todas marcadas grava `[]` (vale para roles criadas depois); nenhuma marcada desoculta.
- **Single-use:** religar pela lista ou em lote faz o snippet rodar de novo; erro em single-use mantém o status "Erro" (antes era sobrescrito por rascunho).
- `uninstall.php` também remove as travas `wpat_su_lock_%`.

### Removido (Fase 1 da v0.8.0)
- `error_log` de debug do `ajax_save_menu` (poluíam o `debug.log` de clientes com `WP_DEBUG`).
- `WPAT_Menu_Editor::generate_initial_smart_structure` (substituído por `build_smart_rename_options`).

### Corrigido (Fase 1 da v0.8.0)
- **SVG:** mais 2 vetores de XSS fechados pela allowlist — entidades declaradas no DOCTYPE e `<?xml-stylesheet?>` (XSLT); `onload` no `<svg>` raiz.
- **Menu Editor:** custom item que aponta para uma página já existente no menu (ex.: Posts) sumia do sidebar — agora identificado pelo id HTML, não pelo slug.
- **Menu Editor:** itens de um grupo recolhido no sidebar eram tratados como "ocultos por CSS", sumiam do editor e o auto-save seguinte os removia de `groups[].items`.
- **Menu Editor:** posição de menu decimal (ex.: `99.5`) gerava deprecation no PHP 8.1+ ao adicionar custom items.

### Corrigido (Crítico)
- **Admins perdiam `manage_options` com o plugin ativo** (regressão da v0.7.1): o array `capabilities` do CPT `wpat_snippet` mapeava os meta caps `edit_post`/`read_post`/`delete_post` para `manage_options`, e o WP passava a tratar todo `current_user_can('manage_options')` como `delete_post` sem post (`do_not_allow`) — sumiam "Configurações" e a página do plugin. Trocado por `capability_type => ['wpat_snippet', 'wpat_snippets']` mapeando só os caps primitivos para `manage_options`. Author/Editor seguem bloqueados no CPT.
- **XSS armazenado no sanitizador SVG (2 bypasses):** elementos com prefixo de namespace (`<x:script>`) escapavam porque o filtro comparava `tagName`; agora compara `localName`. URLs com TAB/LF no esquema (`java&#9;script:`) escapavam; o valor do atributo agora é normalizado (remove `\x00-\x20`) antes da checagem. `foreignObject` na lista de tags nunca casava (comparação em minúsculas) — corrigido.

### Corrigido (Importante)
- **Caixa "Código PHP" sumia no editor de snippet** (desde a v0.7.0): ID da metabox igual ao do `<textarea>`; o CodeMirror recebia a `<div>`, dava TypeError e escondia a caixa. Metabox renomeada para `wpat_snippet_code_box`; seletor do `wp.codeEditor.initialize` passou a `textarea#wpat_snippet_code`.
- **Auto-hide de Comentários não tinha efeito em site novo:** a option `wpat_menu_editor` nasce com `enabled = false` na ativação e o Menu Editor só aplica customizações com `enabled = 1`. `maybe_auto_hide_comments_menu` agora também liga `enabled`.
- **Menu Editor exibia (e gravava) ordem errada no modo flat:** `capture_menu` lia `$menu` antes do `uksort` do WP (Posts/Páginas apareciam depois de Comentários). A cópia capturada agora é ordenada com `strnatcasecmp`, igual ao core.

---

## [0.7.1] - 02/07/2026

> Revisão completa de código para lançamento (04 revisores paralelos por módulo). 6 bloqueadores + itens importantes/menores corrigidos. Bugfix/segurança, sem quebra de contrato.

### Corrigido (Crítico — segurança / perda de dados)
- **Escalada de privilégio nos Snippets:** o CPT `wpat_snippet` (`show_ui = true`) usava `capability_type = 'post'`, permitindo que qualquer Author/Editor abrisse `post-new.php?post_type=wpat_snippet` e publicasse PHP arbitrário (eval) — takeover do site. Adicionado array `capabilities` mapeando todas as caps para `manage_options` + checagem explícita de `manage_options` no `save_metaboxes`.
- **Corrupção de código nos Snippets:** `save_metaboxes` e o import passavam o código já-unslashed direto pro `wp_update_post`/`wp_insert_post` (que unslasha de novo), comendo toda barra invertida (`\d`, `\n`, `\WP_Query`). Adicionado `wp_slash()` no persist e no import.
- **WSOD ao salvar snippet ativo com função:** `validate_php_syntax` usava `eval('return; ' . $code)`, que faz early-binding de declarações — revalidar um snippet que declara uma função já ativa dava "Cannot redeclare" (fatal não-capturável). Trocado por `token_get_all(..., TOKEN_PARSE)`, que só parseia (não declara nem executa).
- **Clobber entre snippets:** `save_metaboxes` não comparava `$_POST['post_ID']` com `$post_id`; um `wp_update_post` do engine noutro snippet durante o mesmo request re-entrava no hook com o `$_POST` alheio, sobrescrevendo código/escopo. Adicionada guarda de `post_ID`.
- **XSS armazenado no sanitizador SVG:** `removeAttribute('href')` não removia atributos com namespace (`xlink:href`), deixando passar `<a xlink:href="javascript:...">` — o vetor de XSS mais comum em SVG. Trocado por `removeAttributeNode` (por nó, cobre namespaced); comparação por `localName`.
- **Wipe de option por módulo desconhecido:** `ajax_save_settings` fazia `update_option('wpat_' . $module, [])` pra qualquer `module`, permitindo zerar `wpat_menu_editor_smart` (ou criar options-lixo). Adicionada whitelist explícita (`admin_panel`, `utilities`).

### Corrigido (Importante — funcionalidades quebradas)
- **Auto-hide da página Comentários (v0.5.0) nunca funcionou:** Utilities gravava `hidden_items[] = 'edit-comments.php'` (índice numérico), mas o consumidor espera mapa `slug => roles[]`. Corrigido para `hidden_items['edit-comments.php'] = []`.
- **Redirect de link externo do Menu Editor quebrado:** rodava `wp_redirect` no callback de render (após o header do admin — "headers already sent") e usava `esc_url` (codifica `&` → `&#038;`, trunca a URL). Movido para o hook `load-{$hook}` e trocado por `esc_url_raw`. Parent do `add_submenu_page` de `null` → `''` (evita deprecation no PHP 8.1+).
- **Separadores empilhados no fim do sidebar (modo flat):** `apply_flat_order` não filtrava separadores nativos do WP no apêndice. Adicionado filtro por classe `wp-menu-separator` + regex phantom.
- **Posicionamento de custom items ignorado:** o slug real em `$menu` (`wpat-ext-...`/URL) nunca casava com o id (`custom_...`) usado em `menu_order`/`custom_items[].group`. Adicionado mapa id→slug real, aplicado em `apply_flat_order` e `apply_group_structure` (injeta custom items no grupo escolhido).
- **Botão "Todos" (roles da admin bar) não fazia nada:** seletor `#admin-bar-roles-section input[...]` apontava pro header, não pro `.wpat-checkbox-grid` irmão. Corrigido + dispara auto-save.
- **Auto-save do settings descartava mudanças em voo:** sem fila/debounce, marcar vários toggles rápido salvava só o primeiro e recarregava. Adicionado debounce (500ms) no `autoSave` + fila de save coalescido no `saveSettings`.

### Corrigido (Importante — segurança secundária / robustez)
- **Captura do menu entre usuários:** `capture_menu` sobrescrevia o transient global com o menu (filtrado por capability) de QUALQUER user logado — admin abria o editor com menu incompleto e o save removia os slugs faltantes. Agora só captura para `manage_options`.
- **Safe mode desligável por anônimo:** `?wpat_safe_mode=1` agora exige `manage_options`.
- **Sentinel de crash dos Snippets:** migrado de transient global (falsos positivos entre requests + writes no hot path) para propriedade de instância + confirmação do marcador `eval()'d code`.
- **Restrição de acesso agora vale nos endpoints AJAX** (`wpat_save_settings`, `wpat_get_admin_bar_items`) — fecha o vetor do nonce ainda válido após restringir.
- **XSS por aspas no inline-edit** (rename de item/grupo): construção do `<input>` via objeto jQuery em vez de interpolação em string HTML (relevante em multisite).
- **Sanitizador SVG:** `<style>` adicionado às tags removidas; retorno de `loadXML` verificado (SVG malformado é rejeitado em vez de sobrescrever com arquivo vazio).
- **Link "Editar snippet" do aviso de crash** apontava pra subpágina removida na v0.7.0 → agora usa `get_edit_post_link`.

### Corrigido (Menor)
- Prioridade `0` dos snippets deixou de ser tratada como `10` (helper `get_priority` distingue meta ausente de zero).
- Import de snippets: prioridade clampada (0–999) + cap de tamanho de arquivo (5 MB).
- Busca live da lista de snippets agora usa `mb_strtolower` (funciona com acentos).
- `capture_admin_bar_nodes` só (re)escreve o transient quando expirou (elimina write por pageview).
- `wpat_save_settings` faz `wp_unslash` no payload; `asset_version` checa `file_exists` antes de `filemtime`.
- `wpatSelectedItems` serializado com `wp_json_encode` + flags hex.
- `admin-menu-groups.js` valida que o estado do localStorage é array (evita quebra do agrupamento).

### Removido (código morto)
- Handler `addSeparator()` + binding `#add-separator` no admin.js (botão removido na v0.4.0).
- Elemento `#wpat-status` (admin-page.php) e seus estilos; seletores CSS órfãos (`.wpat-header-actions`, `.wpat-section-header`, `.wpat-coming-soon`, `.toolbar-spacer`, `.menu-subitem-bar`, `.menu-editor-actions`, `@keyframes pulse`).

### Alterado (infra / docs)
- Schema default do hook de ativação alinhado aos contratos reais (`wpat_menu_editor` com `enabled/groups/menu_order/...`; `wpat_utilities` com `webp_resize_*` e `restrict_access_*`).
- `uninstall.php`: remoção de snippets por `post_type` via `$wpdb` (alcança `wpat-error`/trash/auto-draft) + limpeza dos transients `_transient_wpat_%` (inclui `wpat_syntax_error_<id>`).
- Comentários de header stale corrigidos (admin.js "Starter Kit" → "WP Admin Toolkit"; snippets.css "Editor (subpágina)").
- `_docs/SCRIPTS-LOGIC.md` sincronizado com a v0.7.0/0.7.1; criado `_docs/ROADMAP.md` (estava referenciado mas ausente).

---

## [0.7.0] - 22/05/2026

### Alterado
- **Refactor UX do módulo Snippets — agora usa o editor nativo do WordPress.** O CPT `wpat_snippet` passou a `show_ui = true` (continuando `show_in_menu = false` pra esconder do menu lateral). Edição/criação acontece em `post-new.php?post_type=wpat_snippet` e `post.php?post=X&action=edit`. Save é o padrão do WP — botão "Salvar Rascunho" / "Publicar" / "Atualizar" conforme estado, eliminando a confusão dos dois botões "Salvar" e "Salvar e Ativar" da v0.6.0.
- **`editor` removido do `supports` do CPT** — não faz sentido Gutenberg/Classic pra PHP. Em vez disso, registramos metabox custom "Código PHP" (main, position `normal`, priority `high`) com CodeMirror inicializado via `wp_enqueue_code_editor`. O conteúdo é gravado em `post_content` via nosso `save_post_wpat_snippet` hook.
- **Taxonomy `wpat_snippet_tag` passou a `show_ui = true`** — metabox de tags do WP renderiza sozinha no edit screen.
- **Descrição usa metabox nativa de excerpt** (label renomeado de "Trecho" pra "Descrição" via filter `gettext_with_context`).
- **Mensagens "Post updated" / "Post published" customizadas** pra "Snippet atualizado" / "Snippet publicado (ativo)" via filter `post_updated_messages`.
- **Lista (tab Snippets) mantém estilo custom** com toggle inline, busca live, filtros, bulk e import/export — features valiosas que a list table nativa do WP não tem. Apenas os links "Adicionar Novo" (→ `post-new.php?post_type=wpat_snippet`) e "Editar" (→ `get_edit_post_link`) apontam pras URLs nativas agora.

### Adicionado
- **`WPAT_Snippets::register_metaboxes()`** registrando 3 metaboxes: `wpat_snippet_code` (CodeMirror, main), `wpat_snippet_config` (escopo + prioridade, sidebar) e `wpat_snippet_error` (sidebar, condicional — só aparece se status = `wpat-error`).
- **Validação de sintaxe via redirect + admin_notices**: hook `save_post_wpat_snippet` roda `validate_php_syntax`; se falhar, força `post_status = 'draft'`, guarda erro em transient `wpat_syntax_error_<post_id>` (60s) e injeta query var `wpat_syntax_error=1` no redirect via filter `redirect_post_location`. Notice vermelho mostrado no edit screen pelo `admin_notices` (e transient é apagado ao mostrar).
- **`display_post_states` filter** adiciona estado "Erro" pra snippets em status `wpat-error` (útil se alguma list table for usada).
- **CodeMirror inicializa via inline script** anexado ao handle `code-editor` (vs. arquivo JS separado da v0.6.0). Mais simples — `jQuery(function($){ wp.codeEditor.initialize($('#wpat_snippet_code'), settings); })`.

### Removido
- **Subpágina hidden `wp-admin-toolkit-snippet-edit`** (não existe mais — edição via WP nativo).
- **`WPAT_Core::render_snippet_edit_page()`** removido.
- **`add_submenu_page(null, ...)`** no `add_admin_menu` removido.
- **`WPAT_Snippets::ajax_save_snippet`** removido (save agora via `save_post` hook nativo).
- **`files/templates/partials/snippet-edit.php`** deletado.
- **`files/assets/js/snippets-edit.js`** deletado.
- **Constante `WPAT_Snippets::NONCE_EDIT`** removida — usamos apenas `wp_nonce_field('wpat_snippet_metaboxes', ...)` dentro da metabox.
- **Estilos `.wpat-snippet-edit*`** removidos do `snippets.css`; adicionados estilos compactos pras metaboxes (`.wpat-code-metabox`, `.wpat-config-metabox`, `.wpat-error-metabox`).

### Notas de transição
- Snippets criados na v0.6.0 funcionam normalmente. O `post_content` (código), as metas (`_wpat_scope`, `_wpat_priority`, `_wpat_last_error`, `_wpat_executed`) e o status seguem o mesmo schema. Apenas a UI de edição mudou.

---

## [0.6.0] - 22/05/2026

### Adicionado
- **Módulo Snippets (Fase 4)**: gerenciador completo de snippets PHP estilo plugin Code Snippets. CPT privado `wpat_snippet` (não aparece no menu WP), 4 escopos por snippet (`everywhere`/`frontend`/`admin`/`single-use`), tags via taxonomy `wpat_snippet_tag`, descrição, prioridade.
- **Engine de execução**: snippets ativos (`post_status = 'publish'`) rodam em `init` priority 1 via `eval()` envolto em try/catch. Ordenação por meta `_wpat_priority` (default 10) com fallback alfabético. Resolução de escopo respeita `is_admin()`, `wp_doing_ajax()`, `wp_doing_cron()`.
- **Crash protection**: `register_shutdown_function` detecta fatal errors em snippets via transient sentinel `wpat_executing_snippet`. Snippet quebrado é movido para status customizado `wpat-error`, erro persistido em `_wpat_last_error`, notice admin mostrado na próxima request via transient `wpat_last_crash`.
- **Safe mode**: query string `?wpat_safe_mode=1` ou constante `WPAT_SAFE_MODE` em `wp-config.php` desabilita execução de snippets para recovery. Banner amarelo na lista informa quando ativo.
- **UI Lista**: tab Snippets com tabela (nome, escopo, tags, toggle ON/OFF, ações), busca live (filtro JS no client), filtros por escopo e tag, bulk actions (ativar/desativar/exportar/deletar), botão "Adicionar Novo", footer com import JSON, empty state.
- **UI Editor**: subpágina hidden `wp-admin-toolkit-snippet-edit` registrada com `add_submenu_page(null, ...)`. Form com nome, CodeMirror (modo PHP via `wp_enqueue_code_editor`), descrição, escopo (radio), tags (comma-separated), prioridade. Botões "Salvar" e "Salvar e Ativar". Atalho Ctrl+S / Cmd+S salva. Dirty flag dispara confirm em navegação sem salvar.
- **Validação de sintaxe no save**: snippet inválido sintaticamente é rejeitado antes de persistir. Implementado via `eval('return; ' . $code)` envolvendo em closure isolado, capturando `ParseError`.
- **Import/Export JSON**: export de snippets selecionados (ou todos) como arquivo `.json` com formato `{version, plugin, exported_at, snippets[]}`. Import valida estrutura, cria posts como `draft` por padrão, renomeia duplicatas como `(importado)`.
- **Endpoints AJAX**: `wpat_save_snippet`, `wpat_delete_snippet`, `wpat_toggle_snippet`, `wpat_bulk_snippets`, `wpat_export_snippets`, `wpat_import_snippets`. Todos com `manage_options` + nonce check (dual nonce: `wpat_nonce` da lista, `wpat_snippet_edit_nonce` do editor).
- **Uninstall**: limpeza de todos os posts `wpat_snippet`, terms da taxonomy `wpat_snippet_tag` e transients `wpat_executing_snippet` / `wpat_last_crash`.

### Alterado
- `WPAT_VERSION` e header do plugin: `0.5.3` → `0.6.0`.
- `WPAT_Core::add_admin_menu()` registra subpágina hidden `wp-admin-toolkit-snippet-edit` para rota de edição (parent = `null`).
- `WPAT_Core::enqueue_admin_assets()` reescrito: agora carrega assets tanto na settings page quanto na subpágina de edição de snippet. Adiciona `snippets.css` em ambas; `snippets-list.js` só no `tab=snippets`; `code-editor` + `snippets-edit.js` só na subpágina de edição.
- `files/uninstall.php`: adicionada limpeza de terms da taxonomy e transients.

---

## [0.5.3] - 19/05/2026

### Corrigido
- **Regressão da v0.5.2: botões `.active` e o toggle slider apareciam brancos/invisíveis na settings page quando Custom UI estava ON.** Causa: o `replace_all` que substituiu `#4a0ff9` → `var(--wpat-accent)` em toda a `admin.css` acertou também as próprias declarações do override `body.wpat-custom-ui-active .wpat-wrap { --wpat-accent: #4a0ff9 }`, gerando referência circular `--wpat-accent: var(--wpat-accent)`. O CSS engine descarta o valor (variable cycle), o que faz `background: var(--wpat-accent)` cair pro initial (`transparent`) — botões ativos ficavam sem fundo, texto branco em fundo branco. Restauradas as declarações de override com os hex valores literais (`#4a0ff9`, `#3d0dca`, `rgba(74,15,249,0.2)`).

---

## [0.5.2] - 19/05/2026

### Alterado
- **Accent color do plugin agora é condicional ao toggle Custom UI.** Quando Custom UI está OFF, o accent usa WP blue padrão (`#2271b1` / `#135e96` hover) — plugin não impõe sua identidade visual. Quando Custom UI está ON, troca pra violeta brand do design system JC Apps (`#4a0ff9` / `#3d0dca` hover). Implementado via CSS variables `--wpat-accent`, `--wpat-accent-hover`, `--wpat-accent-tint` declaradas em `.wpat-wrap`, com override em `body.wpat-custom-ui-active .wpat-wrap`. Todos os 43 hex hardcoded em `admin.css` substituídos por `var(--wpat-accent-*)`.
- **Novo filter `admin_body_class`** em `WPAT_Admin_Panel::add_custom_ui_body_class()` — adiciona classe `wpat-custom-ui-active` ao `<body>` em todas as pages admin quando o toggle `custom_interface_enabled` está ON. A classe é consumida pelo CSS pra trocar accent.

---

## [0.5.1] - 19/05/2026

### Corrigido
- **Submenus do sidebar não apareciam no hover quando Smart Rename estava ON.** Causa raiz: as regras de overflow em `#adminmenuwrap` no `admin-menu-groups.css` (`overflow-y: auto !important; overflow-x: hidden !important; max-height: calc(100vh - 32px) !important;`) criavam um clipping context que cortava o `.wp-submenu` (renderizado com `position: absolute` à direita do menu item). Mesmo com `#adminmenu { overflow: visible !important }` e `#adminmenumain { overflow: visible !important }`, o parent `#adminmenuwrap` já clipava antes. Removidas as 4 regras de overflow (incluindo a do `body.folded`) — voltamos ao comportamento padrão do WordPress (sidebar rola junto com a página). Trade-off aceito: sites com muitos plugins onde o sidebar excede a viewport precisam rolar a página inteira pra ver tudo, como no WP nativo.

---

## [0.5.0] - 19/05/2026

### Adicionado (rodada 4 — pós-rollback)
- **Utilities — Restringir Acesso ao Plugin**: nova seção com toggle principal `restrict_access_enabled`. Quando ligado, oculta o item "WP Admin Toolkit" do menu admin para tipos de usuário (`restrict_access_roles[]`) selecionados em checkboxes (mesmo padrão de hide_nags_roles). Bônus: sub-toggle `restrict_access_only_current_user` que sobrescreve a lista de roles e libera o plugin **apenas** para o user ID capturado no save (`restrict_access_user_id`). Implementado via early-return em `add_admin_menu()` + defesa adicional em `render_admin_page()` (wp_die 403 se tentar URL direta). Fail-open quando user_id é 0 (config corrompida não tranca o usuário fora).
- **Auto-hide da página Comentários**: ao ligar o toggle `disable_comments_enabled` (transição OFF → ON), automaticamente adiciona `edit-comments.php` ao `hidden_items` do Menu Editor (option ativa: `wpat_menu_editor` ou `wpat_menu_editor_smart` conforme Smart Rename). User pode reverter manualmente via Menu Editor pra deixar Comments visível mesmo com disable_comments ativo. Implementado em `class-utilities.php::maybe_auto_hide_comments_menu` hookado em `update_option_wpat_utilities`.

### Removido (rodada 4)
- **Separadores `wp-menu-separator` após cada grupo do Menu Editor**: o `apply_group_structure()` em `class-menu-editor.php:534` não injeta mais o separator entre grupos. Em estado expandido, a separação visual fica por conta do header LI da `admin-menu-groups.js` (BLOG / SITE / etc.). Em estado folded, os ícones fluem contínuos sem divisores. A regra CSS correspondente em `admin-menu-groups.css` (`body.folded #adminmenu .wp-menu-separator`) também foi removida.

### Adicionado
- **Utilities — Visibilidade em Motores de Busca (ON/OFF)**: atalho direto da option `blog_public` do WP (Configurações → Leitura). Não armazena estado em `wpat_utilities` para evitar dessincronia — a UI lê e escreve direto em `blog_public`. Mostra um warning quando o site está oculto, lembrando de reativar antes do site ir ao ar.
- **Utilities — URL de Login Customizada**: substitui o endereço padrão `/wp-login.php` por um slug à escolha do usuário (default `painel`). Acesso direto a `/wp-login.php` retorna 404 (template do tema ou `wp_die` fallback). Todas as URLs geradas pelo WP via `site_url`, `network_site_url`, `wp_redirect`, `login_url`, `logout_url`, `lostpassword_url` e `register_url` passam por um único filtro que troca `wp-login.php` pelo slug — cobre emails de senha esquecida, `auth_redirect`, etc. Validação rejeita termos reservados (`login`, `wp-login`, `admin`, `wp-admin`, `dashboard`, `wp-content`, `wp-includes`, `wp-json`, `feed`, `wp`, `wordpress`) e cai pro default `painel` se vazio/inválido.

### Alterado
- **Accent color migrou de verde `#1abc9c` para violeta `#4a0ff9`** em todos os pontos do plugin: indicador ativo do sidebar do settings, toggle ligado, botão primário, ícone do header de grupo no Menu Editor, A-Z pill ativo, status indicator "Salvo", separator no sidebar colapsado. Adoção parcial da paleta do design system JC Apps; o resto da identidade Branda (fundo branco, layout duas colunas, sombras sutis, border-radius leve) foi mantida.
- **Custom Interface toggle reescrito** — label agora "Custom UI On/Off". Descrição atualizada explicitando que aplica customizações de layout no admin (220px sidebar, hide welcome panel, ajustes de espaçamento).

### Notas de design (decisão revertida durante a sessão)
- Houve uma tentativa de adotar integralmente o design system Brutalist Dark (fundo preto, tipografia uppercase, zero border-radius, Tabler Icons, restyle global do WP admin chrome). A abordagem foi descartada — "ficou bem ruim" segundo o owner. Resgatamos só o **accent color violeta** da paleta do DS; tudo mais voltou ao estado Branda v0.4.0. Arquivos removidos: `design-system.css`, `wp-admin-theme.css`. Sistema removido: filter `admin_body_class` com classe `wpat-themed`, helper `should_apply_theme()`. Ícones revertidos pra dashicons em toda a settings page. Documentado em `MEMORIA.md` sessão 11.

---

## [0.4.0] - 19/05/2026

### Corrigido (rodada 2 — pós feedback do user)
- **Menu Editor — grupo "some" do sidebar ao reordenar item**: o `findMenuItemBySlug` em `admin-menu-groups.js` falhava pra slugs no formato puro do `page=` param (ex: `elementor-home`, `wp-admin-toolkit`, `hello-elementor`). O `$menu` do WP armazena esses slugs sem a parte `admin.php?page=`, mas o href renderizado os tem. As 3 estratégias de match anteriores (exato, ambos com `?page=`, file base) não cobriam esse caso. Quando o user reordenava itens no editor e um desses slugs virava o primeiro do grupo, o JS não achava o item, NÃO injetava o header, e o grupo sumia visualmente — virava itens avulsos. Adicionada nova checagem #2: `hrefPage[1] === slug` (slug é só o valor de `?page=` no href).
- **Esclarecimento (não-bug)**: a hipótese inicial do user de que "colisão entre o label do grupo PLUGINS e o nome do item plugins.php ocultava o item" não procede no código atual — labels são puramente visuais (`<span class="group-label">`), nunca comparadas com títulos/slugs de itens em PHP nem em JS. O `data-group-id` (interno, lowercase `plugins`) é o identificador real. O sintoma percebido (item não aparece) vinha do mesmo bug acima, não de uma colisão de nomes.

### Adicionado (rodada 3)
- **Menu Editor — ocultar grupo INTEIRO por roles**: novo botão "olho" (`.btn-hide-group`) no header de cada grupo (entre o A-Z e o editar). Click abre o mesmo modal de "Ocultar para Roles" usado pelos items, mas com texto adaptado pra "este GRUPO inteiro". Quando o grupo está ocultado, o header e os items ficam com opacity 0.5 (mesmo tratamento visual dos items via `.is-hidden`). Persistido em `groups[].hidden_roles[]`. No PHP `apply_group_structure` adicionado `should_hide_group($group)` que respeita o filtro de role: ausência da chave = visível; array vazio = ocultar pra todos; array com roles = ocultar pra usuários que têm uma dessas roles. Quando o grupo é ocultado, seus items são marcados como `used_items` (não caem soltos no bloco ungrouped do final do menu). Modal reformulado pra ter dois inputs hidden mutuamente exclusivos (`hide-roles-item-slug` vs `hide-roles-group-id`); o handler de confirm dispatcha pra `saveHideRoles` ou `saveHideGroupRoles` baseado em qual está preenchido. Sanitize_groups preserva `hidden_roles` opcionalmente (mantém o sentinel pattern: chave presente = ocultar; chave ausente = visível).

### Adicionado (rodada 2)
- **Menu Editor — page reload automático após auto-save**: o sidebar do WP é renderizado server-side a cada page load; sem reload o user ficava em "limbo" (editor já mostrando a nova ordem, sidebar ainda antiga). Após o save AJAX retornar success, aguardamos 600ms (pra mostrar o status "Salvo") e disparamos `location.reload(true)`. Se uma nova alteração foi enfileirada nesses 600ms (`autoSaveTimer` reativado), pulamos o reload e deixamos o próximo ciclo cuidar — evita duplo reload e perda de mudanças na fila.
- **Menu Editor — toggle A-Z mais explícito**: o botão de sort por grupo agora mostra o texto "A-Z" ao lado do ícone (antes era só o ícone, ambíguo). Estado ativo virou pill verde sólido (`background: #1abc9c`, texto branco) — contraste forte com o estado off (borda cinza, texto cinza). Title attribute alterna entre "Ordenar itens A-Z" e "Cancelar ordenação A-Z" pra dar feedback de hover também.

---

### Alterado
- **Menu Editor — "Intelligent Renaming" renomeado para "Smart Renaming"** em todos os pontos: label e descrição no template, IDs do toggle (`intelligent_renaming_enabled` → `smart_rename_enabled`), nome do método PHP (`ajax_apply_intelligent_renaming` → `ajax_apply_smart_rename`), AJAX action (`wpat_apply_intelligent_renaming` → `wpat_apply_smart_rename`), propriedade interna (`$intelligent_structure` → `$smart_rename_structure`), método JS (`applyIntelligentRenaming` → `applySmartRename`).
- **Menu Editor — editor sempre ativo, independente do toggle Smart Renaming**: removido o gate visual que escondia o editor enquanto Smart Renaming estava desligado. Agora o toggle só controla o modo de exibição (`grouped` quando ativo, `flat` quando inativo). Em modo flat o editor mostra os itens do menu numa lista única arrastável; em modo grouped mostra os 5 grupos pré-definidos + ungrouped.
- **Menu Editor — desativar Smart Renaming agora preserva dados** em vez de chamar `wpat_reset_menu` (que apagava ambas as options). Novo `disableSmartRename` chama `wpat_toggle_smart_rename` com `enabled=false` e a option `wpat_menu_editor` (modo flat) permanece intacta.

### Adicionado
- **Menu Editor — auto-save com debounce de 2s**: removido o botão "Salvar" do toolbar. Qualquer alteração no editor (reorder, rename, hide, change icon, group edit, toggle de A-Z) agenda um save automático após 2s de inatividade. Indicador de status com 4 estados (`pending` cinza, `saving` spinner cinza, `saved` verde com check, `error` vermelho com X) substitui o feedback de clicar no botão. O save não dispara mais `location.reload` no success (incompatível com edição contínua).
- **Menu Editor — toggle de ordenação alfabética A-Z por grupo (Smart Renaming ON)**: cada `.menu-group-header` ganha um ícone `dashicons-sort` clicável que alterna a flag `sort_alpha` daquele grupo. Quando ativo (verde com background suave), os itens do grupo são ordenados A-Z pelo título tanto no editor (DOM sort) quanto no sidebar real (`apply_group_structure` faz `usort + clean_title` em runtime). A ordem original é cacheada em `$.data('original-order')` na primeira ativação pra permitir restaurar quando o toggle é desligado.
- **Menu Editor — `menu_order` em modo flat**: novo campo na option `wpat_menu_editor` armazena a ordem dos slugs. PHP ganha `apply_flat_order(array $menu_order)` que reordena o `$menu` global segundo a lista salva, anexando itens novos (não-listados) ao final preservando ordem original. JS coleta a ordem do DOM em `collectData` e PHP sanitiza via `sanitize_menu_order` (filtra phantom seps e duplicatas).

### Corrigido
- **Menu Editor — group headers no sidebar colapsado viravam retângulos vazios 36×41**: quando o WP minimiza o admin menu (`body.folded`), o CSS escondia o `.group-label` sem nada no lugar, deixando blocos dark sem conteúdo entre os itens. Solução: no estado folded, o header LI inteiro fica `display: none` e o próprio `wp-menu-separator` (que `apply_group_structure` injeta após cada grupo) vira o divisor visual — linha verde de 1px com 8px de respiro vertical em cada lado. Sem ícones competindo com os ícones dos itens (que era o problema da abordagem inicial de mostrar dashicon do grupo centralizado: o pin de BLOG colava no pin de Posts logo abaixo).

### Corrigido
- **Menu Editor — separators nativos do WP confundidos com itens**: `capture_menu()` detectava separator só quando título E slug eram vazios, mas WP cria os separators nativos com slug não-vazio (`separator1`, `separator2`, `separator-last`). Resultado: eram capturados como itens normais com título vazio, viravam slugs phantom em `groups[].items[]` via `include_all_plugins`, e o sintoma "tento apagar um divider e ele volta" acontecia porque o `renderEditor` no JS replopava o phantom em "Itens Não Agrupados" após o save. Detecção agora é pela classe CSS `wp-menu-separator` em `$item[4]`.
- **Menu Editor — itens "fantasma" no editor que não aparecem no sidebar**: `capture_menu()` rodava em `admin_menu` priority 9999, mas o filtro `current_user_can()` que o WP aplica em `wp-admin/includes/menu.php` corre DEPOIS de todos os hooks `admin_menu`. Resultado: itens registrados em `$menu` mas inacessíveis pro usuário (ex: `edit-tags.php?taxonomy=link_category` com cap `manage_links` ausente) iam pro transient e apareciam no editor sem refletir no sidebar real. Capture agora aplica o mesmo `current_user_can()` que o WP, em itens e submenus.
- **Menu Editor — `intelligent_renaming` casava `edit.php` com `edit.php?post_type=wp_template`**: o duplo `strpos` reverso fazia o slug configurado encaixar dentro do disponível, levando Posts a ser renomeado como "Templates" e duplicado em BLOG e SITE. Match agora é exato + match por parâmetro `?page=` apenas (com `path=` para wc-admin).
- **Menu Editor — `apply_group_structure` empilhava separators nativos órfãos**: depois do reagrupamento, os separators originais do WP (entre seções) eram apendados no final como ungrouped, somando aos separators que cada grupo já injeta. Agora descartamos separators nativos no fluxo ungrouped.

### Alterado
- `ajax_get_menu_structure()` e `sanitize_groups()` agora filtram slugs phantom (`/^separator[-_]?(\d+|last)$/i`) e desduplicam slugs entre grupos no read e no write, o que limpa dados antigos do option na próxima vez que o usuário salvar.

### Adicionado
- **Menu Editor — filtro JS de itens escondidos por CSS de plugins terceiros**: alguns plugins (caso confirmado: Elementor) registram itens no `$menu` do WP mas injetam inline `<style>` com `display:none !important` para escondê-los visualmente. Como o CSS é renderizado depois de `capture_menu`, não há como detectar server-side de forma confiável. Adicionado `MenuEditor.getDomHiddenSlugs()` em [admin.js](files/assets/js/admin.js) que lê `#adminmenu > li.menu-top` no DOM, identifica itens com `display:none`/`visibility:hidden` via `$.css()`, e extrai o slug por 4 caminhos (`?page=`, file+query, `toplevel_page_X` id, `menu-posts-X` id → `edit.php?post_type=X`). `renderEditor()` agora pula esses slugs nos grupos e na seção "Itens Não Agrupados".

---

## [0.3.1] - 18/05/2026

### Corrigido
- **Smart Rename:** grupos colapsáveis (LOJA, BLOG, SITE, PLUGINS, CONFIGURAÇÕES) não apareciam na sidebar admin mesmo após ativar o toggle "Intelligent Renaming". `WPAT_Core::enqueue_menu_groups_assets()` lia apenas `wpat_menu_editor` e ignorava o split de options entre modo padrão e Smart Rename — agora respeita `wpat_smart_rename_enabled` antes de escolher a option, alinhando-se ao restante do código.

---

## [0.3.0] - 18/05/2026

### Alterado
- Renomeação completa de todos os identificadores do projeto: prefixos `etapa2_*` / `etapa1_*` → `wpat_*`, classes CSS `starter-kit-` → `wpat-`, objeto JS `StarterKit` / `etapa2` → `WPAdminToolkit` / `wpatAdmin`, handles de script `etapa2-*` → `wpat-*`, ações AJAX `etapa2_*` → `wpat_*`.
- Variável JS injetada via `wp_localize_script` renomeada de `wp-admin-toolkit` (identificador inválido) para `wpatAdmin`.
- Classe de isenção de notices CSS: `.starter-kit-notice` → `.wpat-notice`.

### Corrigido
- **Segurança crítica:** flag `LIBXML_NOENT` no sanitizador SVG substituído por `LIBXML_NONET` (XXE — XML External Entity injection era possível com entidades externas ativas).
- **Segurança:** cast de boolean no endpoint de toggle do Menu Editor corrigido de coerção de string para `filter_var(FILTER_VALIDATE_BOOLEAN)`.
- **Segurança:** endpoint genérico `wpat_save_settings` bloqueado para `menu_editor` — módulo deve usar endpoint dedicado.
- Referências a variável JS indefinida (`etapa2`) corrigidas para verificação correta de `wpatAdmin`.
- Regra CSS `.hidden { display: none !important; }` duplicada removida.
- 6 chamadas `console.log` de debug removidas do `admin.js`.
- Redirecionamento de links externos: prefixo de slug `etapa2-ext-` → `wpat-ext-`.

### Adicionado
- Helper `asset_version()` extraído em `WPAT_Core` — elimina duplicação do pattern `filemtime` / `WPAT_VERSION`.
- Suporte a redimensionamento por aresta longa no WebP (opção `webp_resize_enabled` + `webp_max_dimension`).

---

## [0.2.0] - 18/05/2026

### Adicionado
- Menu Editor: pivô estratégico para foco em confiabilidade — Smart Rename (agrupamento automático com nome de grupo editável) e Custom Order (posicionamento manual).
- Agrupamento de itens em grupos colapsáveis na sidebar: LOJA, BLOG, SITE, PLUGINS, CONFIGURAÇÕES.

### Corrigido
- Mismatch de nomes de ação AJAX entre frontend e backend no Menu Editor.
- Problema de serialização do jQuery com arrays aninhados.
- Definição de slugs do WooCommerce que impedia o salvamento das customizações.

---

## [0.1.0] - 18/05/2026

### Adicionado
- Estrutura base do plugin: autoloader, classe Core singleton com sistema de módulos, hooks de ativação/desativação.
- Página admin com tabs e salvamento automático em tempo real (sem botão "Salvar").
- Interface estilo Branda: sidebar branca, indicador verde (#1abc9c), layout duas colunas, seções com linhas sutis.
- Módulo Admin Panel: Custom Interface CSS, Admin Bar Logo (upload via Media Library), ocultação de itens da Admin Bar por role.
- Módulo Utilities: SVG Upload, conversão WebP (slider de qualidade), Hide Admin Nags por role.

---
<!--
TEMPLATE DE VERSÃO PARA O AGENTE COPIAR/COLAR:

## [X.X.X] - DD/MM/AAAA

### Adicionado
- 

### Alterado
- 

### Corrigido
- 

### Removido
- 

-->
