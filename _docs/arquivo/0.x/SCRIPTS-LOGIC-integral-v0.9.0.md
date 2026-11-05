# Scripts & Lógica — WP Admin Toolkit

> **Para Agentes de IA:** Este documento mapeia todos os arquivos de script do projeto e descreve o que cada um faz, os hooks registrados, as ações AJAX e o contrato de opções no banco. **Consulte antes de modificar qualquer código** e **atualize ao criar/alterar arquivos**.

---

## Status: v0.9.0 (05/11/2026)

### Mudanças de contrato na v0.8.0 (resumo — detalhes nas seções abaixo)
- **Core:** `WPAT_Core::user_can_access_plugin()` (público, estático) — regra "Restringir Acesso ao Plugin" para os módulos. `current_user_can_access_plugin()` virou público. Só chamar em request, nunca em construtor (o módulo é criado dentro do construtor do Core).
- **Restrição de acesso:** todos os AJAX do Menu Editor (`wpat_get_menu_structure`, `wpat_save_menu`, `wpat_reset_menu`, `wpat_apply_smart_rename`, `wpat_toggle_smart_rename`) e dos Snippets (`wpat_delete_snippet`, `wpat_toggle_snippet`, `wpat_bulk_snippets`, `wpat_import_snippets` → JSON 403 "Sem acesso ao plugin."; `wpat_export_snippets` → `wp_die` 403). Telas nativas do CPT (`load-post.php`, `load-post-new.php`, `load-edit.php`, `load-revision.php`) → `guard_native_screens` (`wp_die` 403).
- **Snippets — tipos:** post meta `_wpat_type` = `php` | `css` | `js` (ausente/inválido = `php`). Campo POST `wpat_snippet_type`. CSS impresso em `wp_head`/`admin_head` @99 (`<style id="wpat-snippet-<id>-css">`), JS em `wp_footer`/`admin_footer` @99 via `wp_print_inline_script_tag` (`id="wpat-snippet-<id>-js"`). Hooks só registrados se há snippet na fila. `</style` e `<script`/`</script` neutralizados. Single-use só vale p/ PHP (coagido p/ everywhere). Safe mode desliga CSS/JS. CSS/JS **não** são impressos na página do plugin nem no edit screen do CPT (telas de recuperação).
- **Snippets — single-use:** trava atômica na option `wpat_su_lock_<id>` (valor `time()`, autoload `no`, via `INSERT IGNORE`; órfã após 60s). `_wpat_executed` é marcado ANTES do eval. Religar pela lista/bulk apaga `_wpat_executed` (roda de novo). Erro no single-use mantém `wpat-error` (antes era sobrescrito por draft).
- **Snippets — edit screen:** handle inline `wpat-snippet-edit` + global `window.wpatSnippetEditor = {settings:{php,css,js}}`; trocar o tipo reconstrói o CodeMirror. Metabox `wpat_snippet_code_box` / `textarea#wpat_snippet_code`.
- **Snippets — export JSON:** campo `type` (version continua 1). Import: sem `type` → php; tipo inválido → ignorado.
- **Menu Editor:** `groups[].items[]` aceita ids de custom item (`custom_<ts>`) na posição real dentro do grupo; `custom_items[].group` é recalculado no save (fallback p/ dados antigos: fim do grupo). `menu_order` (flat) também guarda custom ids na posição. Custom items em `$menu` identificados pelo id HTML `menu-custom-<id>` (mapa `custom_item_refs`), não pelo slug. Ids órfãos de custom items removidos no save.
- **Menu Editor — Smart Rename:** ligar reaproveita `wpat_menu_editor_smart` se já tem estrutura (resposta `preserved: true`); só gera do zero se não houver. `generate_initial_smart_structure` removido → `build_smart_rename_options`/`enable_smart_mode`/`has_smart_structure`.
- **Menu Editor — flat:** separadores nativos do WP preservados (ancorados ao item visível anterior no menu ordenado como o core; sem duplicados/início/fim). Smart continua sem separadores (decisão v0.5.0).
- **Menu Editor — modal de ocultar:** `[]` abre com todas as roles marcadas; aplicar com todas marcadas grava `[]` (vale p/ roles futuras); nenhuma = remove a chave. Igual para `groups[].hidden_roles`.
- **Menu Editor:** `error_log` de debug removidos do `ajax_save_menu`.
- **SVG:** sanitizador por **allowlist** (ver seção SVG Sanitizer).
- **uninstall.php:** apaga também `wpat_su_lock_%`.

### v0.9.0 — Ordem de carregamento e URL de login customizada
- `WPAT_Core::load_modules()`: **logs → security → two_factor →** admin_panel → menu_editor → utilities → snippets → images. Logs primeiro (handler de erros cedo); Segurança/2FA antes do Utilities por garantia.
- `WPAT_Utilities::maybe_intercept_custom_login()` (construtor/`plugins_loaded`) só **identifica** o slug, marca `is_custom_login_request` e define `$pagenow = 'wp-login.php'`; o carregamento real é `load_custom_login_page()` no `wp_loaded` @PHP_INT_MAX (declara `global $error, $interim_login, $action, $user_login` antes do `require wp-login.php`). **Nunca** voltar a incluir o `wp-login.php` antes do `init`.

### v0.9.0 — Módulo Segurança (`includes/modules/class-security.php`)
- **Options:** `wpat_security` (22 chaves: `bf_enabled` true, `bf_max_failures` 10 [3–100], `bf_window_minutes` 30, `bf_lockout_minutes` 60, `bf_forbidden_usernames`, `bf_whitelist`, `ip_source` remote_addr|cf_connecting_ip|x_forwarded_for|x_real_ip, `mask_login_errors` true, `block_user_enumeration` true, `disable_xmlrpc` false, `disable_app_passwords` false, `block_php_uploads` false, `integrity_enabled` true, `strong_passwords` true + `strong_passwords_scope` publishers|all, `breached_passwords` true + `breached_passwords_scope` admins|publishers|all, `alert_recipients`, `alert_on_lockout` true, `alert_on_admin_login` false, `alert_admin_login_new_ip_only` true, `alert_on_integrity` true); `wpat_security_lockouts` (ip → {until, reason, username, created, failures, source}; máx. 1000); `wpat_security_integrity` (último resultado).
- **User meta:** `_wpat_security_login_ips`, `_wpat_security_breached`. **Transients:** `wpat_sec_*`. **Cron:** `wpat_security_integrity_check` (diário).
- **Hooks principais:** `authenticate` @1 (checa bloqueio; remove os autenticadores do core para IP bloqueado) e @PHP_INT_MAX (força o erro, mascara mensagens, agenda checagem HIBP); `wp_login_failed`, `lostpassword_post`, `application_password_failed_authentication`, `application_password_is_api_request`, `wpat_2fa_failed`; `template_redirect` @1, `rest_pre_dispatch`, `oembed_response_data`, `wp_sitemaps_add_provider`; `xmlrpc_enabled`/`xmlrpc_methods`/`wp_headers`; `wp_is_application_passwords_available`; `user_profile_update_errors`, `validate_password_reset`, WooCommerce.
- **API estática:** `get_client_ip()`, `is_ip_locked($ip)`, `send_alert($subject, $message)`, `lockout_message($ip)`, `deactivate()`, `uninstall_cleanup()`, `remove_uploads_htaccess_block()`.
- **AJAX** (nonce `wpat_security` + `manage_options` + restrição): `wpat_security_save_settings`, `wpat_security_unlock_ip`, `wpat_security_clear_lockouts`, `wpat_security_run_integrity`, `wpat_security_test_alert`. JS `wpatSecurity`.

### v0.9.0 — Módulo 2FA (`includes/modules/class-two-factor.php`)
- **Option `wpat_2fa`:** `enabled` true, `required_roles` [], `grace_days` 7 [0–90], `remember_device_days` 30 [0–90], `xmlrpc_policy` block_password|allow, `required_since` {role: ts}. Constante de emergência `WPAT_DISABLE_2FA`.
- **User meta `_wpat_2fa_*`:** `secret` (`s1:` sodium | `o1:` AES-GCM, chave derivada de `wp_salt('auth')`), `enabled`, `last_step` (anti-replay), `recovery` (uma linha por hash `wp_hash_password`), `enrolled_at`, `grace_started`, `devices`. Transients `wpat_2fa_lt_*` (token do login, 5 min / 15 min no cadastro forçado), `wpat_2fa_pending_*`, `wpat_2fa_vf_*`; travas `wpat_2fa_lock_*`; cookie `wpat_2fa_rd_*`.
- **Fluxo:** `wp_login` @-100000 revoga o cookie e mostra a etapa do código (`login_header()`), que posta em `wp_login_url()?action=wpat_2fa` (`login_form_wpat_2fa`); com o código certo seta o cookie e refaz o `wp_login` protegido. `authenticate` @100 bloqueia XML-RPC por senha. Cada código errado: `do_action('wpat_2fa_failed', $user_login, $ip)`.
- **AJAX** (nonce `wpat_2fa`): admin → `wpat_2fa_save_settings`, `wpat_2fa_admin_reset`; próprio usuário → `wpat_2fa_begin_enroll`, `wpat_2fa_confirm_enroll`, `wpat_2fa_disable`, `wpat_2fa_regenerate_codes`, `wpat_2fa_forget_devices`. JS `wpat2FA`; QR em `assets/js/wpat-qrcode.js` (`window.wpatQR`).

### v0.8.0 — Módulo Imagens (`includes/modules/class-image-optimizer.php`)
- **Arquitetura "versões paralelas":** sidecars `<arquivo>.webp` / `<arquivo>.avif` ao lado do original, de cada sub-tamanho e do `original_image`. Originais nunca alterados (exceto remoção de EXIF sem recompressão, se ligada).
- **Option `wpat_images`:** `enabled`, `formats[]` (webp|avif), `quality_webp` (80), `quality_avif` (60), `optimize_thumbnails`, `resize_enabled`, `max_dimension` (100–8192, 2560), `strip_exif`, `animated_gif` (skip|webp), `exclude_patterns` (uma por linha, `*`), `exclude_min_kb`, `delivery_picture`, `lazy_eager_count` ('' ou 0–20). Salva pelo `ajax_save_settings` do core (módulo `images`). Migração do modo antigo (`wpat_utilities.webp_*`) no construtor e na ativação.
- **Options auxiliares:** `wpat_images_log` (300 últimas entradas, autoload no), `wpat_images_stats` (`sources, sidecars, before, after`).
- **Post meta:** `_wpat_img_optimized` = `{status, formats, updated, reason, errors, attempt, exif, files:{rel:{src, webp, avif}}}` (por formato: >0 bytes, 0 = não existe, -1 = em andamento); `_wpat_img_exclude` = 1.
- **Hooks:** `wp_generate_attachment_metadata` @99 (otimiza; orçamento ~20s); `delete_attachment` (apaga sidecars); `big_image_size_threshold` @20 (se resize); `wp_omit_loading_attr_threshold` @20 (se lazy definido); frontend: `wp_content_img_tag` @99, `wp_get_attachment_image` @99, `the_content`/`the_excerpt`/`widget_*` @13 (desfaz `<picture>` aninhado); `attachment_fields_to_edit/save`; Biblioteca: `manage_media_columns`, `manage_media_custom_column`, `media_row_actions`.
- **Editores próprios (só durante a gravação dos sidecars, via `wp_image_editors`):** `WPAT_Image_Editor_Imagick` (remove TODOS os metadados, mantém ICC — o `strip_meta` do core preserva EXIF/XMP) e `WPAT_Image_Editor_GD` (converte paleta → truecolor antes de WebP/AVIF — o GD recusa paleta).
- **Entrega `<picture>`:** `<source>` AVIF e WebP com o `srcset` COMPLETO da `<img>`; candidato sem versão no formato usa o do formato seguinte (AVIF → WebP) ou a URL original. Formato pulado só se nenhum candidato tem sidecar dele. Sem `srcset`, exige sidecar do `src`. Sem id de anexo, checa o disco e exige arquivo > 0 byte.
- **AJAX (nonce `wpat_nonce` + `manage_options` + restrição):** `wpat_images_scan`, `wpat_images_process_batch` (`force`, `since`), `wpat_images_remove_all`, `wpat_images_optimize_one` (`id`), `wpat_images_clear_log`.
- **JS:** `assets/js/images.js` (objeto `wpatImages`; salva via checkbox-ponte `#wpat-images-save-bridge`), inline `wpatImagesMedia` na Biblioteca. CSS `assets/css/images.css`.

### v0.8.0 — Módulo Logs (`includes/modules/class-system-logs.php`)
- **Tabela `{prefix}wpat_logs`:** `id, created_at (UTC), type (activity|email|error), level, action, object_type, object_id, user_id, user_login, user_role, ip, message, context (JSON), hash, count, last_seen`. Índices `type_created`, `user_id`, `hash`. Criada/atualizada por `dbDelta` quando `wpat_logs_db_version` ≠ `DB_VERSION` (1.0.0).
- **Option `wpat_logs`:** `activity_enabled`, `activity_auth`, `activity_content`, `activity_users_plugins_themes`, `activity_settings`, `email_enabled`, `email_store_body` (true), `error_enabled`, `error_include_notices`, `retention_days` (90), `max_rows` (50000), `anonymize_ip`. Salva pelo AJAX próprio.
- **Cron:** `wpat_logs_purge` (diário; também roda ao salvar). Limpo na desativação e no uninstall.
- **Captura:** erros do PHP por `set_error_handler` ENCADEADO (bufferizados e gravados no shutdown; dedupe por hash em 24h → `count`/`last_seen`); fatais via shutdown + `wp_php_error_args`. E-mail: `wp_mail` (PHP_INT_MAX), `pre_wp_mail`, `phpmailer_init`, `wp_mail_succeeded`, `wp_mail_failed`. Atividades: ver hooks no relatório da sessão 21 da MEMORIA.
- **AJAX (nonce `wpat_logs` + `manage_options` + restrição):** `wpat_logs_query`, `wpat_logs_get_entry`, `wpat_logs_export` (CSV `;` + BOM), `wpat_logs_clear`, `wpat_logs_save_settings`.
- **API:** `WPAT_System_Logs::log($type, $action, $message, $context, $level, $object_type, $object_id)`. Filtro `wpat_logs_skip_post_type`.
- **Carregado PRIMEIRO** em `WPAT_Core::load_modules()` (o handler de erros precisa entrar cedo). Assets `logs.js`/`logs.css` só na aba `logs`.

---

## Arquivo Principal (`files/`)

| Arquivo | Tipo | Descrição |
|---------|------|-----------|
| `files/wp-admin-toolkit.php` | PHP | Entry point do plugin. Define constantes, registra autoloader, hooks de ativação/desativação. |
| `files/uninstall.php` | PHP | Limpa todas as options e transients do banco quando o plugin é desinstalado. |

### Constantes
```php
WPAT_VERSION  // versão atual (string)
WPAT_FILE     // caminho absoluto do arquivo principal
WPAT_PATH     // diretório raiz do plugin (com barra)
WPAT_URL      // URL raiz do plugin (com barra)
WPAT_BASENAME // basename do plugin (para plugin_action_links etc.)
```

### Autoloader
Mapeia classes `WPAT_*` para arquivos `includes/class-*.php` e `includes/modules/class-*.php` via `spl_autoload_register`. Convenção: `WPAT_Admin_Panel` → `class-admin-panel.php`.

### Hook de Ativação
Cria as options com valores padrão (apenas se não existirem):
- `wpat_admin_panel`, `wpat_menu_editor`, `wpat_utilities`

---

## Core (`files/includes/class-core.php`)

Singleton `WPAT_Core`. Inicializado via `add_action('plugins_loaded', 'wpat_init')`.

### Hooks Registrados
| Hook | Prioridade | Método | Descrição |
|------|-----------|--------|-----------|
| `admin_menu` | padrão | `add_admin_menu()` | Registra página de administração |
| `admin_enqueue_scripts` | padrão | `enqueue_admin_assets()` | Carrega assets da página de settings |
| `admin_enqueue_scripts` | 99 | `enqueue_menu_groups_assets()` | Carrega assets dos grupos colapsáveis (condicional) |
| `wp_ajax_wpat_save_settings` | — | `ajax_save_settings()` | Salva configurações dos módulos |
| `wp_ajax_wpat_get_admin_bar_items` | — | `ajax_get_admin_bar_items()` | Retorna nós capturados da admin bar |

### Página Admin
- **Slug:** `wp-admin-toolkit`
- **Hook de carregamento:** `toplevel_page_wp-admin-toolkit`
- **Template:** `files/templates/admin-page.php`
- **Tabs:** `admin-panel`, `menu-editor`, `utilities`, `snippets`

### Assets Enfileirados (página de settings)
| Handle | Tipo | Arquivo |
|--------|------|---------|
| `wpat-admin` | CSS + JS | `assets/css/admin.css`, `assets/js/admin.js` |
| `jquery-ui-sortable` | JS | WordPress built-in |
| `wp-util` | JS | WordPress built-in |

### Objeto JS Localizado
```js
wpatAdmin = {
    ajaxUrl: '',
    nonce: '',
    isSmartRenameEnabled: bool,
    strings: { saving, saved, error, selectImage, useImage, confirmDelete, ... }
}
```

### Assets de Grupos (todas as páginas admin)
Carregados condicionalmente se `enabled` e `groups` estiverem definidos na option ativa do Menu Editor — `wpat_menu_editor_smart` quando `wpat_smart_rename_enabled = true`, caso contrário `wpat_menu_editor`. Mesma lógica usada pelo constructor de `WPAT_Menu_Editor` e pelo partial.

| Handle | Tipo | Arquivo |
|--------|------|---------|
| `wpat-menu-groups` | CSS + JS | `assets/css/admin-menu-groups.css`, `assets/js/admin-menu-groups.js` |

```js
wpatMenuGroups = { groups: [...] }
```

### `asset_version($relative_path)`
Helper privado: retorna `filemtime()` em modo `WP_DEBUG`, caso contrário `WPAT_VERSION`. Evita cache em dev sem poluir query strings em produção.

---

## Módulo Admin Panel (`files/includes/modules/class-admin-panel.php`)

### Hooks Registrados
| Hook | Condição | Descrição |
|------|----------|-----------|
| `admin_head` | `custom_interface_enabled` | Injeta CSS customizado (sidebar 220px, cor #2d343c, oculta welcome panel/dashboard site health, padding admin bar) |
| `admin_body_class` | sempre | `add_custom_ui_body_class()` — adiciona classe `wpat-custom-ui-active` ao body quando `custom_interface_enabled` está ON. CSS da settings page (admin.css) consome a classe pra trocar accent (WP blue → violeta brand) |
| `admin_head` + `wp_head` | `admin_bar_logo` | Injeta CSS pra substituir logo na admin bar |
| `admin_bar_menu` prioridade 999 | sempre | Captura nós da admin bar para transient |
| `admin_bar_menu` prioridade 9999 | `admin_bar_items` | Oculta itens da admin bar por role |

### Accent color do plugin — sistema condicional
- A settings page do plugin tem accent color que muda baseado em `custom_interface_enabled`:
  - **OFF**: `--wpat-accent: #2271b1` (WP blue padrão), `--wpat-accent-hover: #135e96`, `--wpat-accent-tint: rgba(34, 113, 177, 0.2)`
  - **ON**: `--wpat-accent: #4a0ff9` (violeta brand DS), `--wpat-accent-hover: #3d0dca`, `--wpat-accent-tint: rgba(74, 15, 249, 0.2)`
- Variables declaradas em `.wpat-wrap` no `admin.css`. Override em `body.wpat-custom-ui-active .wpat-wrap` quando a classe está presente no body (injetada pelo filter).
- Todos os 43 usos de accent em `admin.css` consomem via `var(--wpat-accent-*)` — não há hex hardcoded.

### Options Contract — `wpat_admin_panel`
```php
[
    'custom_interface_enabled' => bool,
    'admin_bar_logo'           => int,   // attachment ID
    'admin_bar_items'          => [],    // slugs a ocultar
    'admin_bar_roles'          => [],    // roles que veem os itens ocultos
]
```

---

## Módulo Menu Editor (`files/includes/modules/class-menu-editor.php`)

### Hooks Registrados
| Hook | Prioridade | Método | Descrição |
|------|-----------|--------|-----------|
| `admin_menu` | 9999 | `capture_menu()` | Captura estrutura original do menu |
| `admin_menu` | 99999 | `apply_customizations()` | Aplica renomes, ocultar, ícones, grupos |
| `wp_ajax_wpat_get_menu_structure` | — | `ajax_get_menu_structure()` | Retorna estrutura atual do menu |
| `wp_ajax_wpat_save_menu` | — | `ajax_save_menu()` | Salva configurações do Menu Editor |
| `wp_ajax_wpat_reset_menu` | — | `ajax_reset_menu()` | Reseta Menu Editor para padrão |
| `wp_ajax_wpat_apply_smart_rename` | — | `ajax_apply_smart_rename()` | Aplica estrutura de Smart Renaming |
| `wp_ajax_wpat_toggle_smart_rename` | — | `ajax_toggle_smart_rename()` | Liga/desliga modo Smart Rename |

### Options Contract — `wpat_menu_editor`
```php
[
    'enabled'       => bool,
    'menu_order'    => [],   // modo flat (Smart Renaming OFF): ordem dos slugs salvos pelo editor
    'hidden_items'  => [],   // slugs ocultos
    'renamed_items' => [],   // slug => novo_nome
    'icon_changes'  => [],   // slug => dashicon
    'groups'        => [],   // grupos colapsáveis (label, icon, items[], sort_alpha, hidden_roles?)
    'custom_items'  => [],   // itens adicionados pelo usuário
]
```

### Options Contract — `wpat_menu_editor_smart`
Usado quando `wpat_smart_rename_enabled = true`. Mesma estrutura de `wpat_menu_editor`, mas preenchida pelo Smart Renaming automático.

#### Schema interno de cada grupo em `groups[]`
```php
[
    'id'           => string,   // slug interno único (lowercase: 'loja', 'blog', 'site', 'plugins', 'configuracoes')
    'label'        => string,   // texto visível no header (uppercase por convenção)
    'icon'         => string,   // dashicon class (ex: 'dashicons-store')
    'items'        => string[], // slugs dos items na ordem de exibição
    'sort_alpha'   => bool,     // se true, items são ordenados A-Z pelo título no apply_group_structure
    'collapsed'    => bool,     // estado inicial de colapso no sidebar (não-persistido entre sessões — usa localStorage)
    'hidden_roles' => string[], // OPCIONAL: ausente = grupo visível pra todos; presente (mesmo vazio) = ocultar; com roles = ocultar pra users dessas roles
]
```

### Option Auxiliar
- `wpat_smart_rename_enabled` (bool) — liga/desliga o modo Smart Rename globalmente.

### Transient
- `wpat_original_menu` (TTL: `DAY_IN_SECONDS`) — snapshot da estrutura original do menu capturada no `admin_menu` antes das customizações.

### Smart Renaming Structure
Grupos predefinidos: `loja` (WooCommerce), `blog`, `site`, `plugins`, `configuracoes`. Usados como ponto de partida quando Smart Rename é ativado.

### Higiene de captura e de groups
- `capture_menu()` detecta separators do WP pela classe CSS `wp-menu-separator` em `$item[4]` (não por título vazio) — os separators nativos do WP (`separator1`, `separator2`, `separator-last`) têm slug não-vazio e seriam capturados como itens normais com a checagem antiga.
- `capture_menu()` aplica `current_user_can()` em itens e submenus, espelhando o filtro que o WP roda depois do hook `admin_menu` — sem isso o editor mostraria itens que o usuário não consegue ver no sidebar.
- Helper privado `is_phantom_separator_slug($slug)` (regex `^separator[-_]?(\d+|last)$/i`) é a referência para detectar slugs phantom legados em `groups[].items[]`. É usado em `apply_group_structure`, `ajax_get_menu_structure` e `sanitize_groups`.
- `ajax_get_menu_structure` e `sanitize_groups` desduplicam slugs entre grupos. `apply_group_structure` já dedup por `used_items` em runtime; persistir duplicado só polui o option.
- Match do `ajax_apply_smart_rename` é exato + match por `?page=` (com `path=` opcional para wc-admin). O duplo `strpos` antigo (`$avail ⊃ $slug` e reverso) gerava falsos positivos como `edit.php` ⊃ `edit.php?post_type=wp_template`.

---

## Módulo Utilities (`files/includes/modules/class-utilities.php`)

### Hooks Registrados
| Hook | Condição | Descrição |
|------|----------|-----------|
| `upload_mimes` | `svg_upload_enabled` | Adiciona `image/svg+xml` aos mimes permitidos |
| `wp_check_filetype_and_ext` | `svg_upload_enabled` | Corrige detecção de tipo para `.svg` |
| `wp_handle_upload_prefilter` | `svg_upload_enabled` | Sanitiza SVG com `DOMDocument` antes do upload |
| `big_image_size_threshold` → `__return_false` | `webp_resize_enabled` | Desativa threshold do WP para redimensionamento manual |
| `wp_handle_upload` | `webp_conversion_enabled` | Converte JPEG/PNG/GIF para WebP no upload |
| `admin_init` prioridade 999 | `hide_admin_nags` | Remove admin notices (por role) |
| `pre_option_default_comment_status` → `'closed'` | `disable_comments_enabled` | Força comentários fechados em novos posts |
| `pre_option_close_comments_for_old_posts` → `'1'` | `disable_comments_enabled` | Encerra automaticamente comentários em posts antigos |
| `pre_option_close_comments_days_old` → `'1'` | `disable_comments_enabled` | Encerra após 1 dia (override do valor configurado em Discussão) |
| `site_url` / `network_site_url` / `wp_redirect` / `login_url` / `logout_url` / `lostpassword_url` / `register_url` | `custom_login_url_enabled` | Reescreve `wp-login.php` no URL gerado para o slug customizado |
| `login_init` prioridade 0 | `custom_login_url_enabled` | Bloqueia acesso direto a `/wp-login.php` (404) quando flag `is_custom_login_request` é falsa |
| `update_option_wpat_utilities` | sempre | Detecta transição OFF → ON do `disable_comments_enabled` e adiciona `edit-comments.php` ao `hidden_items` do Menu Editor |

### Options Contract — `wpat_utilities`
```php
[
    'svg_upload_enabled'              => bool,
    'webp_conversion_enabled'         => bool,
    'webp_quality'                    => int,    // 1–100, padrão 80
    'webp_keep_original'              => bool,
    'webp_resize_enabled'             => bool,
    'webp_max_dimension'              => int,    // px, clamp 100–4096
    'hide_admin_nags'                 => bool,
    'hide_nags_roles'                 => [],     // roles afetadas (vazio = todas)
    'disable_comments_enabled'        => bool,
    'custom_login_url_enabled'        => bool,
    'custom_login_slug'               => string, // sanitizado via WPAT_Utilities::sanitize_login_slug, default 'painel'
    'restrict_access_enabled'         => bool,   // toggle principal: oculta plugin do menu admin
    'restrict_access_roles'           => [],     // roles a ocultar (vazio = mostra pra todos)
    'restrict_access_only_current_user' => bool, // sobrescreve a lista de roles: só mostra pro user_id salvo
    'restrict_access_user_id'         => int,    // capturado no save quando only_current_user = true
]
```

### Restrict Access ao Plugin — fluxo
- `WPAT_Core::current_user_can_access_plugin()` é a fonte da verdade. Avalia em ordem:
  1. Toggle OFF → libera (acesso normal via `manage_options`).
  2. Toggle ON + `only_current_user = true` → só passa quem tem `get_current_user_id() === restrict_access_user_id`. Se `user_id` for 0 (corrupção/config inexistente), libera (fail-open).
  3. Toggle ON + lista de roles preenchida → bloqueia se a role do user atual está em `restrict_access_roles`.
- `add_admin_menu()` chama o helper antes de `add_menu_page()` — sem o registro, o item de menu não aparece e a URL `admin.php?page=wp-admin-toolkit` retorna o erro padrão do WP ("Você não tem permissão...").
- `render_admin_page()` chama o helper de novo (defense-in-depth) e responde `wp_die(403)` caso alguém force o caminho.

### Auto-hide da página Comentários quando disable_comments ON
- Hook `update_option_wpat_utilities` em `WPAT_Utilities::maybe_auto_hide_comments_menu()` detecta transição OFF → ON do `disable_comments_enabled`.
- Adiciona `'edit-comments.php'` em `hidden_items[]` do option ativo do Menu Editor (respeitando `wpat_smart_rename_enabled`).
- Não remove na transição ON → OFF (preserva escolha do user no Menu Editor).
- User pode manualmente remover de `hidden_items` no Menu Editor pra manter Comments visível mesmo com disable_comments ativo.

### Custom Login URL — fluxo
- O constructor de `WPAT_Utilities` roda em `plugins_loaded` priority 10 e, quando a feature está ligada, chama `maybe_intercept_custom_login()` imediatamente: parse do `REQUEST_URI`, normaliza removendo o `home_path` da instalação, compara o segmento final com o slug.
- **Match com slug** → seta flag `is_custom_login_request = true`, força `$pagenow = 'wp-login.php'` e faz `require_once ABSPATH . 'wp-login.php'` seguido de `exit`. O wp-login.php reusa o `wp-load.php` já carregado (não recursa) e enxerga `$_GET`/`$_POST` intactos — então `action=logout/lostpassword/etc.` funcionam normalmente via o mesmo slug.
- **Acesso a `/wp-login.php` direto** → o request entra no flow normal do core; quando `do_action('login_init')` dispara dentro do `wp-login.php`, o callback `block_direct_login_access` percebe que a flag continua falsa e envia 404 (`get_404_template()` do tema, ou `wp_die` como fallback).
- **Slug reservado** → `sanitize_login_slug` rejeita `login`, `wp-login`, `admin`, `wp-admin`, `dashboard`, `wp-content`, `wp-includes`, `wp-json`, `feed`, `wp`, `wordpress` e retorna `painel` como fallback seguro.

### Search Engine Visibility — atalho
- Não há hook próprio. O toggle no template lê `get_option('blog_public', 1)` e o handler `ajax_save_settings` (em `class-core.php`, `case 'utilities'`) faz `update_option('blog_public', ...)` direto — o campo `search_engine_visible` no payload **não é armazenado** em `wpat_utilities` (a fonte de verdade continua sendo `blog_public`).

### SVG Sanitizer (`sanitize_svg_content`)
Usa `DOMDocument::loadXML()` com flags `LIBXML_NONET | LIBXML_NOBLANKS`. **Allowlist** (v0.8.0): raiz tem que ser `<svg>` no namespace SVG (ou sem namespace) — senão rejeita. Remove DOCTYPE (entidades internas), processing instructions, comentários e entity refs. Só passam elementos de `$svg_allowed_elements` (formas, texto, gradientes, filtros `fe*`, `use`, `image`, `a`, `style`…; **fora** `script`, `foreignObject`, `animate`/`set`, `feImage`, `metadata`) e atributos de `$svg_allowed_attributes` + `data-*`/`aria-*`, sem namespace ou `xlink:href`/`xlink:title`/`xml:space`/`xml:lang`. Comparação sempre por `localName` em minúsculas. `href`: `<a>` aceita http(s)/mailto/relativo/`#`; `<image>` só `#` ou `data:image/(png|jpeg|gif|webp);base64`; demais só `#id`. Valores normalizados sem `\x00-\x20` antes de checar esquema. `<style>` e `style=""` passam com CSS filtrado (`@import` e `url()` não-`#` removidos; `expression(`/`javascript:`/`-moz-binding`/`behavior:` zeram o CSS; `<` removido). Helpers: `sanitize_svg_node`, `sanitize_svg_attributes`, `is_safe_svg_href`, `sanitize_svg_css`.

**IMPORTANTE:** Usar `LIBXML_NONET` (bloqueia rede), **nunca** `LIBXML_NOENT` (expande entidades externas — XXE).

### WebP Conversion (`convert_to_webp`)
- Usa `wp_get_image_editor()` (suporta Imagick e GD)
- Redimensiona por aresta longa se `webp_resize_enabled` (parâmetro único `$max_dimension` com `crop=false`)
- Salva arquivo `.webp` no mesmo diretório, deleta original se `webp_keep_original = false`
- Protegido por `try/catch` + `Throwable` para erros de memória/biblioteca

### Hide Admin Nags (`do_hide_admin_nags`)
- `remove_all_actions('admin_notices')` + `remove_all_actions('all_admin_notices')`
- CSS no `admin_head` esconde `.notice:not(.wpat-notice)`, `.update-nag`, `.updated`, `.error`, `.is-dismissible`

---

## Módulo Snippets (`files/includes/modules/class-snippets.php`)

Gerenciador de snippets PHP. A partir de v0.7.0 a **edição usa o editor nativo do WP** (`show_ui = true` no CPT, com metaboxes custom). A **lista** continua sendo nossa custom no tab Snippets da settings page.

### Constantes da classe
```php
WPAT_Snippets::CPT              = 'wpat_snippet'
WPAT_Snippets::TAXONOMY         = 'wpat_snippet_tag'
WPAT_Snippets::STATUS_ERROR     = 'wpat-error'
WPAT_Snippets::SCOPE_EVERYWHERE = 'everywhere'
WPAT_Snippets::SCOPE_FRONTEND   = 'frontend'
WPAT_Snippets::SCOPE_ADMIN      = 'admin'
WPAT_Snippets::SCOPE_SINGLE_USE = 'single-use'
WPAT_Snippets::TRANSIENT_EXECUTING  = 'wpat_executing_snippet'
WPAT_Snippets::TRANSIENT_LAST_CRASH = 'wpat_last_crash'
WPAT_Snippets::NONCE_LIST = 'wpat_nonce'
```

### Hooks Registrados
| Hook | Prioridade | Método | Descrição |
|------|-----------|--------|-----------|
| `init` | 0 | `register_cpt()` | Registra CPT `wpat_snippet` (`show_ui = true`, `show_in_menu = false`, sem `editor` no supports) |
| `init` | 0 | `register_taxonomy()` | Registra taxonomy `wpat_snippet_tag` (`show_ui = true`) |
| `init` | 0 | `register_post_status()` | Registra status custom `wpat-error` (internal) |
| `init` | 1 | `execute_active_snippets()` | Carrega snippets publish, ordena por prioridade, executa os do escopo |
| shutdown function | — | `catch_fatal_in_snippet()` | Detecta fatal error em snippet via transient sentinel |
| `admin_notices` | padrão | `show_crash_notice()` | Notice vermelho após crash em snippet |
| `admin_notices` | padrão | `show_syntax_error_notice()` | Notice quando snippet foi salvo com parse error (forçado a draft) |
| `add_meta_boxes_wpat_snippet` | padrão | `register_metaboxes()` | Registra metaboxes Código PHP, Configuração e Erro (condicional) |
| `save_post_wpat_snippet` | 10 | `save_metaboxes($post_id, $post)` | Salva `post_content` + metas + valida sintaxe |
| `redirect_post_location` | 10 | `add_syntax_error_redirect_arg()` | Injeta `?wpat_syntax_error=1` no redirect quando há erro |
| `display_post_states` | 10 | `add_error_post_state()` | Mostra "Erro" como estado em snippets `wpat-error` |
| `gettext_with_context` | 10 | `rename_excerpt_label()` | Troca "Trecho" por "Descrição" no edit screen do CPT |
| `post_updated_messages` | padrão | `filter_post_updated_messages()` | Mensagens "Snippet atualizado" / "publicado (ativo)" |
| `wp_ajax_wpat_delete_snippet` | — | `ajax_delete_snippet()` | Deleta snippet (chamado da lixeira inline da lista) |
| `wp_ajax_wpat_toggle_snippet` | — | `ajax_toggle_snippet()` | Alterna publish/draft inline na lista |
| `wp_ajax_wpat_bulk_snippets` | — | `ajax_bulk_snippets()` | Ativar/desativar/deletar em lote |
| `wp_ajax_wpat_export_snippets` | — | `ajax_export_snippets()` | Export JSON via form POST (file download) |
| `wp_ajax_wpat_import_snippets` | — | `ajax_import_snippets()` | Import JSON via multipart upload (cria como draft) |

### Metaboxes do edit screen nativo
| Metabox | Posição | Prioridade | Render |
|---------|---------|------------|--------|
| `wpat_snippet_code` | `normal` | `high` | Textarea `wpat_snippet_code` → CodeMirror PHP. Grava em `post_content` via save_metaboxes |
| `wpat_snippet_config` | `side` | `default` | Radio escopo + input prioridade. Grava em `_wpat_scope` e `_wpat_priority` |
| `wpat_snippet_error` | `side` | `high` | Condicional (só se `post_status === 'wpat-error'`). Mostra `_wpat_last_error` |

Tags e Descrição usam as metaboxes nativas (`wpat_snippet_tag` taxonomy box e `Excerpt` box). Não há código nosso pra elas além de configurar a taxonomy com `show_ui = true` e o CPT com `supports = ['excerpt']`.

### CPT Contract — `wpat_snippet`
| Campo | Storage | Notas |
|---|---|---|
| Título | `post_title` | Nome do snippet (fallback "Snippet sem título") |
| Código PHP | `post_content` | Sem `<?php` — adicionado em runtime no eval |
| Descrição | `post_excerpt` | Notas/documentação |
| Status ativo | `post_status` | `publish` (ativo), `draft` (inativo), `wpat-error` (auto-desativado por crash), `trash` |

CPT registrado com `public = false`, **`show_ui = true`** (edit screen nativo, desde v0.7.0), `show_in_menu = false`, `exclude_from_search = true`. Sem REST, sem rewrite. Suporta `title`, `excerpt`, `revisions`, `custom-fields` (**sem `editor`** — usamos metabox custom com CodeMirror). **SEGURANÇA (v0.7.1):** `capability_type = 'post'` + `map_meta_cap = true` + array `capabilities` mapeando TODAS as caps (edit/read/delete/publish/create) para `manage_options`. Sem isto, com `show_ui = true`, um Author/Editor abriria `post-new.php?post_type=wpat_snippet` e publicaria PHP arbitrário (eval) = takeover do site.

### Meta Contract por snippet
```php
'_wpat_type'       => string,  // php | css | js (ausente = php) — v0.8.0
'_wpat_scope'      => string,  // everywhere | frontend | admin | single-use (single-use só p/ php)
'_wpat_priority'   => int,     // ordem de execução (default 10)
'_wpat_executed'   => bool,    // single-use: marca que já rodou (set em runtime)
'_wpat_last_error' => string,  // mensagem do último fatal error (limpo ao reativar)
```

### Taxonomy `wpat_snippet_tag`
Não-hierárquica, sem UI nativa do WP. Apenas usada via setter/getter no template e em `wp_set_object_terms()` no save.

### Resolução de escopo (`should_run_in_current_request`)
| Escopo | Condição |
|---|---|
| `everywhere` | sempre |
| `admin` | `is_admin() === true` |
| `frontend` | `!is_admin() && !wp_doing_ajax() && !wp_doing_cron()` |
| `single-use` | `is_admin() === true` E `_wpat_executed != true`; após executar, marca meta e muda status pra `draft` |

### Crash protection — fluxo
1. `execute_snippet()` marca `$this->executing_snippet_id = $snippet_id` (propriedade de INSTÂNCIA, não transient — desde v0.7.1) antes do `eval`, e zera após.
2. `eval()` envolto em try/catch — `\Throwable` (inclui `\Error`, `\Exception`) é capturado e dispara `record_error_and_deactivate()`.
3. Para fatal errors NÃO capturáveis (E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), o `register_shutdown_function([$this, 'catch_fatal_in_snippet'])` lê `$this->executing_snippet_id` (o objeto sobrevive ao shutdown) + confirma que `error_get_last()['file']` contém o marcador `eval()'d code`.
4. Se houver match: snippet → `wpat-error`, erro persistido em `_wpat_last_error`, transient `wpat_last_crash` (info do crash) setada por 1h.
5. Na próxima request admin, `show_crash_notice()` lê a transient, mostra notice vermelho com link "Editar snippet" (→ `get_edit_post_link`, editor nativo) e apaga a transient.

> **Por que instância e não transient (v0.7.1):** o sentinel via transient era global entre requests — um fatal em request concorrente B lia o sentinel do request A e desativava um snippet saudável (falso positivo). Além disso, escrevia 2 rows no options table por snippet POR request. A propriedade de instância é por-processo (elimina o falso positivo) e não faz write nenhum no hot path.

### Safe mode
- Query string `?wpat_safe_mode=1` (per-request recovery) — **restrito a `manage_options`** (v0.7.1): visitante anônimo não desliga snippets.
- Constante `WPAT_SAFE_MODE = true` em `wp-config.php` (permanent recovery, sem checagem de capability).
- Quando ativo, `execute_active_snippets()` retorna sem executar nada.
- Template da lista mostra banner amarelo.

### Validação de sintaxe no save
`validate_php_syntax()` usa **`token_get_all('<?php ' . $code, TOKEN_PARSE)`** dentro de try/catch (`\ParseError`) — desde v0.7.1. **NÃO usar `eval('return; ...')`:** o PHP faz early-binding de declarações top-level (function/class) ANTES do return, então validar um snippet que declara uma função já ativa causava "Cannot redeclare" — fatal NÃO capturável = WSOD ao salvar. `token_get_all` roda só o parser: detecta erro de sintaxe sem declarar nem executar.

### Nonce (lista)
- **`wpat_nonce`** (geral do plugin, já localizado pelo Core): usado em TODOS os endpoints AJAX da lista (delete, toggle, bulk, export, import).
- O save do snippet **não usa AJAX** — é via `save_post_wpat_snippet` com nonce `wpat_snippet_metaboxes` (renderizado por `wp_nonce_field` na metabox de código). O `save_metaboxes` valida: `edit_post` + `manage_options` + nonce + `$_POST['post_ID'] === $post_id` (guarda anti-clobber, v0.7.1).

### Templates
- `files/templates/partials/snippets.php` — lista (renderizada dentro do tab `snippets` da settings page). Edição em si usa o edit screen nativo do WP (`post.php` / `post-new.php`).

### Assets JS
- `files/assets/js/snippets-list.js` — filtros live, toggle inline, bulk, import. Usa `wpatAdmin.nonce`.
- CodeMirror do edit screen: inicializado via inline script anexado ao handle `code-editor` (não há mais arquivo JS dedicado).

### Import/Export — formato JSON
```json
{
  "version": 1,
  "plugin": "wp-admin-toolkit",
  "exported_at": "2026-05-22T14:30:00Z",
  "snippets": [
    {
      "title": "Desabilitar Gutenberg",
      "code": "add_filter('use_block_editor_for_post', '__return_false');",
      "description": "Força editor clássico",
      "scope": "admin",
      "active": true,
      "tags": ["editor", "gutenberg"],
      "priority": 10
    }
  ]
}
```
- Import: snippets criados como `draft` por padrão; títulos duplicados ganham sufixo `(importado)`.

---

## Assets JS

### `files/assets/js/admin.js` — Classe `WPAdminToolkit`

Objeto JS principal da página de settings. Responsabilidades:
- Inicialização de todos os módulos de UI (tabs, toggles, sliders)
- Salvamento automático em tempo real via AJAX (`wpatAdmin.ajaxUrl`, action `wpat_save_settings`)
- Media Library (upload de logo da admin bar)
- Captura e listagem de itens da admin bar (action `wpat_get_admin_bar_items`)
- Menu Editor: drag & drop (jQuery UI Sortable), renomeação inline, grupos, custom items, auto-save 2s
- Smart Renaming: toggle (`wpat_toggle_smart_rename`) e aplicação automática (`wpat_apply_smart_rename`); o editor sempre carrega — o toggle só controla `data-mode` (`grouped` vs `flat`)
- A-Z por grupo: `MenuEditor.sortGroupItems($group, alpha)` ordena os `<li>` no DOM e guarda ordem original em `$.data('original-order')` pra restaurar; persistido em `group.sort_alpha` no PHP via `apply_group_structure + usort + clean_title`
- Auto-save: `markChanged()` → `scheduleAutoSave()` debounce de 2s; `setStatus(state, text)` controla 4 estados visuais (`pending`/`saving`/`saved`/`error`); sem reload no success
- `MenuEditor.getDomHiddenSlugs()` lê `#adminmenu > li.menu-top` no DOM, identifica itens escondidos via CSS (`display:none`/`visibility:hidden`) por plugins terceiros, e devolve os slugs em 4 formatos possíveis. `renderEditor()` usa esse retorno pra pular itens fantasma que não aparecem no sidebar real (caso confirmado: Elementor injetando inline CSS pra esconder `#menu-posts-elementor_library` e `#toplevel_page_elementor`).

**Nonce:** `wpatAdmin.nonce` (verificado em todos os endpoints AJAX com `check_ajax_referer('wpat_nonce', 'nonce')`).

### `files/assets/js/admin-menu-groups.js`

Carregado em **todas** as páginas admin (não só na página de settings) quando grupos estão configurados. Lê `wpatMenuGroups.groups` e injeta os grupos colapsáveis diretamente na sidebar do WordPress. Persiste estado colapsado em `localStorage` (chave `wpat_collapsed_groups`).

---

## Assets CSS

### `files/assets/css/admin.css`

CSS da interface da página de settings — Branda style com accent violeta `#4a0ff9` (paleta do design system JC Apps). Prefixo de classes: `.wpat-`. Fundo branco, layout duas colunas, sombras sutis, border-radius leve. Ícones dashicons em tudo.

### `files/assets/css/admin-menu-groups.css`

Estilos dos grupos colapsáveis na sidebar do WordPress (carregado globalmente). Mantém paleta WP nativa (`#1d2327` bg, `#9ea3a8` text-mute) com accent violeta `rgba(74, 15, 249, 0.45)` no separator do estado folded.

### `files/assets/css/snippets.css`

CSS do módulo Snippets — cobre tanto a lista (tab snippets da settings page) quanto a página de edição (subpágina hidden). Tabela compacta, badges de escopo coloridas (`.wpat-badge-frontend`, `.wpat-badge-admin`, etc.), empty state, banner de safe mode, CodeMirror wrap. Reusa `var(--wpat-accent)` declarada em `admin.css`.

---

## Templates

| Arquivo | Descrição |
|---------|-----------|
| `files/templates/admin-page.php` | Layout principal com tabs. URL: `admin.php?page=wp-admin-toolkit`. |
| `files/templates/partials/admin-panel.php` | Partial do módulo Admin Panel. |
| `files/templates/partials/menu-editor.php` | Partial do módulo Menu Editor. |
| `files/templates/partials/utilities.php` | Partial do módulo Utilities. |
| `files/templates/partials/snippets.php` | Lista de snippets (renderizada no tab `snippets`). Edição em si usa edit screen nativo do WP via `show_ui = true`. |

---

## Contrato de Opções Completo

| Option | Módulo | Tipo |
|--------|--------|------|
| `wpat_admin_panel` | Admin Panel | array |
| `wpat_menu_editor` | Menu Editor | array |
| `wpat_menu_editor_smart` | Menu Editor (Smart mode) | array |
| `wpat_utilities` | Utilities | array |
| `wpat_smart_rename_enabled` | Menu Editor | bool |

### Post Types e Taxonomies

| Item | Módulo | Tipo |
|------|--------|------|
| `wpat_snippet` (CPT) | Snippets | Posts — `post_title` = nome, `post_content` = código PHP, `post_excerpt` = descrição |
| `wpat_snippet_tag` (taxonomy) | Snippets | Tags livres, não-hierárquica |
| `wpat-error` (post status) | Snippets | Status custom para snippets auto-desativados por fatal error |

### Transients

| Transient | TTL | Descrição |
|-----------|-----|-----------|
| `wpat_original_menu` | `DAY_IN_SECONDS` | Snapshot do menu original antes das customizações |
| `wpat_admin_bar_nodes` | `HOUR_IN_SECONDS` | Nós capturados da admin bar (para listagem no settings) |
| `wpat_executing_snippet` | 30s | Sentinel — ID do snippet em execução. Lido pelo shutdown handler |
| `wpat_last_crash` | `HOUR_IN_SECONDS` | Info do último fatal error detectado (id, mensagem, file, line) |

---

## Ações AJAX — Mapa Completo

| Action | Arquivo | Permissão | Descrição |
|--------|---------|-----------|-----------|
| `wpat_save_settings` | class-core.php | `manage_options` | Salva `admin_panel` ou `utilities` (menu_editor bloqueado) |
| `wpat_get_admin_bar_items` | class-core.php | `manage_options` | Retorna transient `wpat_admin_bar_nodes` |
| `wpat_get_menu_structure` | class-menu-editor.php | `manage_options` | Retorna estrutura atual do menu |
| `wpat_save_menu` | class-menu-editor.php | `manage_options` | Salva configurações do Menu Editor |
| `wpat_reset_menu` | class-menu-editor.php | `manage_options` | Reseta Menu Editor |
| `wpat_apply_smart_rename` | class-menu-editor.php | `manage_options` | Aplica Smart Rename automático |
| `wpat_toggle_smart_rename` | class-menu-editor.php | `manage_options` | Liga/desliga modo Smart Rename |
| `wpat_delete_snippet` | class-snippets.php | `manage_options` | Deleta snippet inline da lista (nonce: `wpat_nonce`) |
| `wpat_toggle_snippet` | class-snippets.php | `manage_options` | Toggle publish/draft inline (nonce: `wpat_nonce`) |
| `wpat_bulk_snippets` | class-snippets.php | `manage_options` | Bulk activate/deactivate/delete (nonce: `wpat_nonce`) |
| `wpat_export_snippets` | class-snippets.php | `manage_options` | Export JSON via form POST (response = file download) |
| `wpat_import_snippets` | class-snippets.php | `manage_options` | Import JSON via multipart upload (cria como draft) |

**Todos os endpoints:** verificam nonce com `wpat_nonce` (geral do plugin) e capability com `current_user_can('manage_options')`. **`wpat_save_settings` e `wpat_get_admin_bar_items` também checam `current_user_can_access_plugin()`** (v0.7.1) — um admin restringido com página aberta antes da restrição não pode continuar salvando (nem remover a própria restrição) com nonce ainda válido. **Save de snippet NÃO é via AJAX** desde v0.7.0 — usa o save_post nativo do WP através do hook `save_post_wpat_snippet`, com nonce `wpat_snippet_metaboxes` injetado em `render_code_metabox` via `wp_nonce_field()`.

> **Nota (v0.7.1):** `wpat_save_settings` faz whitelist explícita de módulos (`admin_panel`, `utilities`). Antes, um `module` desconhecido caía no switch sem case e `update_option('wpat_<module>', [])` ZERAVA options existentes (ex.: `wpat_menu_editor_smart`) ou criava options-lixo.
