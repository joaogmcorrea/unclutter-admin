# Snippets Module Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.
> **Adaptação deste projeto:** sem suite de testes automatizada (vanilla WP plugin) — testes substituídos por validação manual estruturada por task. Não é repositório git — sem steps de commit; validação fica como ponto final de cada task.

**Goal:** Implementar o módulo Snippets (Fase 4) — gerenciador de snippets PHP estilo Code Snippets com CPT privado, 4 escopos, safe mode, tags, import/export JSON.

**Architecture:** CPT privado `wpat_snippet` armazena código no `post_content`. Engine executa snippets ativos no `init` priority 1 via `eval()` envolto em try/catch + shutdown handler para fatal errors (move snippet pra status `wpat-error`). Safe mode via query string ou constante PHP. UI tem 2 telas: lista no tab `snippets` da settings page e página de edição dedicada (subpágina hidden).

**Tech Stack:** PHP 7.4+, WordPress 5.8+ (CPT API, taxonomy API, custom post status, `wp_enqueue_code_editor`, AJAX), jQuery, CodeMirror (built-in WP).

**Spec de referência:** [_docs/plans/2026-05-22-snippets-module-design.md](2026-05-22-snippets-module-design.md)

---

## Task 1: Skeleton do módulo + registro do CPT, status e taxonomy

**Files:**
- Modify: `files/includes/modules/class-snippets.php` (substituir placeholder)

**Step 1 — Reescrever `class-snippets.php` com:**

```php
<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class WPAT_Snippets {

    const CPT          = 'wpat_snippet';
    const TAXONOMY     = 'wpat_snippet_tag';
    const STATUS_ERROR = 'wpat-error';

    const SCOPE_EVERYWHERE  = 'everywhere';
    const SCOPE_FRONTEND    = 'frontend';
    const SCOPE_ADMIN       = 'admin';
    const SCOPE_SINGLE_USE  = 'single-use';

    const TRANSIENT_EXECUTING = 'wpat_executing_snippet';
    const TRANSIENT_LAST_CRASH = 'wpat_last_crash';

    public function __construct() {
        add_action( 'init', [ $this, 'register_cpt' ], 0 );
        add_action( 'init', [ $this, 'register_taxonomy' ], 0 );
        add_action( 'init', [ $this, 'register_post_status' ], 0 );
        // Execução em init priority 1 (depois de register)
        add_action( 'init', [ $this, 'execute_active_snippets' ], 1 );
    }

    public function register_cpt() {
        register_post_type( self::CPT, [
            'public'             => false,
            'show_ui'            => false,
            'show_in_menu'       => false,
            'show_in_rest'       => false,
            'exclude_from_search'=> true,
            'has_archive'        => false,
            'rewrite'            => false,
            'capability_type'    => 'post',
            'map_meta_cap'       => true,
            'supports'           => [ 'title', 'editor', 'excerpt', 'revisions', 'custom-fields' ],
            'labels'             => [
                'name'          => __( 'Snippets', 'wp-admin-toolkit' ),
                'singular_name' => __( 'Snippet', 'wp-admin-toolkit' ),
            ],
        ] );
    }

    public function register_taxonomy() {
        register_taxonomy( self::TAXONOMY, self::CPT, [
            'public'       => false,
            'show_ui'      => false,
            'hierarchical' => false,
            'rewrite'      => false,
            'labels'       => [
                'name'          => __( 'Tags', 'wp-admin-toolkit' ),
                'singular_name' => __( 'Tag', 'wp-admin-toolkit' ),
            ],
        ] );
    }

    public function register_post_status() {
        register_post_status( self::STATUS_ERROR, [
            'label'                     => _x( 'Erro', 'snippet status', 'wp-admin-toolkit' ),
            'public'                    => false,
            'internal'                  => true,
            'exclude_from_search'       => true,
            'show_in_admin_all_list'    => false,
            'show_in_admin_status_list' => false,
        ] );
    }

    public function execute_active_snippets() {
        // Placeholder — implementado na Task 2
    }
}
```

**Step 2 — Verificação manual:**
- Acessar `/wp-admin/`. Não deve haver fatal error.
- Acessar `/wp-admin/admin.php?page=wp-admin-toolkit` — a aba Snippets ainda mostra o placeholder antigo (template não tocado), mas sem PHP errors no log.

---

## Task 2: Engine de execução (loop, escopo, eval seguro)

**Files:**
- Modify: `files/includes/modules/class-snippets.php`

**Step 1 — Implementar `execute_active_snippets()` e métodos auxiliares:**

```php
public function execute_active_snippets() {
    if ( $this->is_safe_mode() ) {
        return;
    }

    $snippets = get_posts( [
        'post_type'      => self::CPT,
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'orderby'        => 'meta_value_num title',
        'meta_key'       => '_wpat_priority',
        'order'          => 'ASC',
        'no_found_rows'  => true,
    ] );

    foreach ( $snippets as $snippet ) {
        $scope = get_post_meta( $snippet->ID, '_wpat_scope', true ) ?: self::SCOPE_EVERYWHERE;

        if ( ! $this->should_run_in_current_request( $scope, $snippet ) ) {
            continue;
        }

        $this->execute_snippet( $snippet );

        if ( $scope === self::SCOPE_SINGLE_USE ) {
            update_post_meta( $snippet->ID, '_wpat_executed', 1 );
            wp_update_post( [ 'ID' => $snippet->ID, 'post_status' => 'draft' ] );
        }
    }
}

private function should_run_in_current_request( $scope, $snippet ) {
    switch ( $scope ) {
        case self::SCOPE_EVERYWHERE:
            return true;
        case self::SCOPE_ADMIN:
            return is_admin();
        case self::SCOPE_FRONTEND:
            return ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron();
        case self::SCOPE_SINGLE_USE:
            $executed = get_post_meta( $snippet->ID, '_wpat_executed', true );
            return is_admin() && empty( $executed );
        default:
            return false;
    }
}

private function execute_snippet( WP_Post $snippet ) {
    if ( empty( $snippet->post_content ) ) {
        return;
    }

    set_transient( self::TRANSIENT_EXECUTING, $snippet->ID, 30 );

    try {
        eval( $snippet->post_content );
    } catch ( \Throwable $e ) {
        $this->record_error_and_deactivate( $snippet->ID, $e->getMessage() );
    }

    delete_transient( self::TRANSIENT_EXECUTING );
}

private function record_error_and_deactivate( $snippet_id, $message ) {
    update_post_meta( $snippet_id, '_wpat_last_error', $message );
    wp_update_post( [ 'ID' => $snippet_id, 'post_status' => self::STATUS_ERROR ] );
}

private function is_safe_mode() {
    if ( defined( 'WPAT_SAFE_MODE' ) && WPAT_SAFE_MODE ) {
        return true;
    }
    if ( isset( $_GET['wpat_safe_mode'] ) && $_GET['wpat_safe_mode'] === '1' ) {
        return true;
    }
    return false;
}
```

**Step 2 — Verificação manual:**
- Criar manualmente um snippet de teste no banco via WP-CLI: `wp post create --post_type=wpat_snippet --post_status=publish --post_title="Teste" --post_content="error_log('SNIPPET EXECUTOU');"`
- Acessar `/wp-admin/` — verificar `wp-content/debug.log` deve mostrar "SNIPPET EXECUTOU"

---

## Task 3: Crash protection (shutdown handler)

**Files:**
- Modify: `files/includes/modules/class-snippets.php`

**Step 1 — Adicionar shutdown handler no constructor:**

```php
public function __construct() {
    add_action( 'init', [ $this, 'register_cpt' ], 0 );
    add_action( 'init', [ $this, 'register_taxonomy' ], 0 );
    add_action( 'init', [ $this, 'register_post_status' ], 0 );
    add_action( 'init', [ $this, 'execute_active_snippets' ], 1 );

    register_shutdown_function( [ $this, 'catch_fatal_in_snippet' ] );
    add_action( 'admin_notices', [ $this, 'show_crash_notice' ] );
}

public function catch_fatal_in_snippet() {
    $error = error_get_last();
    if ( ! $error ) return;

    $fatal_types = [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ];
    if ( ! in_array( $error['type'], $fatal_types, true ) ) return;

    $executing_id = get_transient( self::TRANSIENT_EXECUTING );
    if ( ! $executing_id ) return;

    // Persiste info do crash pra próxima request mostrar notice
    set_transient( self::TRANSIENT_LAST_CRASH, [
        'snippet_id' => $executing_id,
        'message'    => $error['message'],
        'file'       => $error['file'],
        'line'       => $error['line'],
    ], HOUR_IN_SECONDS );

    // Tenta desativar snippet (pode falhar se DB já corrompido)
    $this->record_error_and_deactivate( $executing_id, $error['message'] );
    delete_transient( self::TRANSIENT_EXECUTING );
}

public function show_crash_notice() {
    if ( ! current_user_can( 'manage_options' ) ) return;

    $crash = get_transient( self::TRANSIENT_LAST_CRASH );
    if ( ! $crash ) return;

    $snippet = get_post( $crash['snippet_id'] );
    $title   = $snippet ? esc_html( $snippet->post_title ) : sprintf( '#%d', $crash['snippet_id'] );
    $edit_url = admin_url( sprintf(
        'admin.php?page=wp-admin-toolkit-snippet-edit&id=%d',
        intval( $crash['snippet_id'] )
    ) );

    echo '<div class="notice notice-error is-dismissible"><p>';
    printf(
        /* translators: 1: snippet title, 2: error message, 3: edit URL */
        esc_html__( '⚠️ O snippet "%1$s" causou um fatal error e foi desativado automaticamente: %2$s. %3$sEditar snippet%4$s', 'wp-admin-toolkit' ),
        $title,
        '<code>' . esc_html( $crash['message'] ) . '</code>',
        '<a href="' . esc_url( $edit_url ) . '">',
        '</a>'
    );
    echo '</p></div>';

    delete_transient( self::TRANSIENT_LAST_CRASH );
}
```

**Step 2 — Verificação manual:**
- Criar snippet com fatal error: `wp post create --post_type=wpat_snippet --post_status=publish --post_title="Bomba" --post_content="undefined_function_xyz();"`
- Acessar `/wp-admin/` — admin não deve quebrar (a fatal é capturada); ao recarregar deve aparecer notice vermelho informando o crash; conferir `wp post get <ID>` mostra status `wpat-error`

---

## Task 4: Integração com Core (submenu hidden + enqueue de assets)

**Files:**
- Modify: `files/includes/class-core.php`

**Step 1 — No método `add_admin_menu()`, após `add_menu_page` existente, adicionar:**

```php
add_submenu_page(
    null, // hidden — não aparece em menu nenhum
    __( 'Editar Snippet', 'wp-admin-toolkit' ),
    '',
    'manage_options',
    'wp-admin-toolkit-snippet-edit',
    [ $this, 'render_snippet_edit_page' ]
);
```

**Step 2 — Adicionar método público em `WPAT_Core`:**

```php
public function render_snippet_edit_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( __( 'Sem permissão.', 'wp-admin-toolkit' ), 403 );
    }
    include WPAT_PATH . 'templates/partials/snippet-edit.php';
}
```

**Step 3 — No método `enqueue_admin_assets( $hook )`, adicionar condicionais para a página de edição e para o tab snippets na lista:**

```php
public function enqueue_admin_assets( $hook ) {
    // ... código existente que já carrega wpat-admin ...

    $is_settings_page = ( $hook === 'toplevel_page_wp-admin-toolkit' );
    $is_snippet_edit  = ( $hook === 'admin_page_wp-admin-toolkit-snippet-edit' );
    $current_tab      = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'admin-panel';

    if ( $is_settings_page || $is_snippet_edit ) {
        wp_enqueue_style(
            'wpat-snippets',
            WPAT_URL . 'assets/css/snippets.css',
            [ 'wpat-admin' ],
            $this->asset_version( 'assets/css/snippets.css' )
        );
    }

    if ( $is_settings_page && $current_tab === 'snippets' ) {
        wp_enqueue_script(
            'wpat-snippets-list',
            WPAT_URL . 'assets/js/snippets-list.js',
            [ 'jquery', 'wpat-admin' ],
            $this->asset_version( 'assets/js/snippets-list.js' ),
            true
        );
    }

    if ( $is_snippet_edit ) {
        wp_enqueue_code_editor( [ 'type' => 'application/x-httpd-php' ] );
        wp_enqueue_script( 'jquery' );
        wp_enqueue_script(
            'wpat-snippets-edit',
            WPAT_URL . 'assets/js/snippets-edit.js',
            [ 'jquery', 'code-editor' ],
            $this->asset_version( 'assets/js/snippets-edit.js' ),
            true
        );
        wp_localize_script( 'wpat-snippets-edit', 'wpatSnippetsEdit', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'wpat_snippet_edit_nonce' ),
            'listUrl' => admin_url( 'admin.php?page=wp-admin-toolkit&tab=snippets' ),
            'strings' => [
                'unsavedChanges' => __( 'Você tem alterações não salvas. Descartar?', 'wp-admin-toolkit' ),
                'confirmDelete'  => __( 'Deletar este snippet permanentemente?', 'wp-admin-toolkit' ),
                'saving'         => __( 'Salvando...', 'wp-admin-toolkit' ),
                'saved'          => __( 'Salvo!', 'wp-admin-toolkit' ),
                'error'          => __( 'Erro ao salvar.', 'wp-admin-toolkit' ),
            ],
        ] );
    }
}
```

**Step 4 — Verificação manual:**
- Acessar `admin.php?page=wp-admin-toolkit-snippet-edit` — espera "Sem permissão" se subscriber, página vazia mas sem erro 404 se admin (template ainda placeholder)
- View source na settings page tab=snippets — confirmar que `snippets-list.js` está enqueueado
- View source na edit page — confirmar `code-editor` style/script enqueueado + `wpatSnippetsEdit` localizado

---

## Task 5: Template da Lista (tab Snippets)

**Files:**
- Modify: `files/templates/partials/snippets.php` (substituir placeholder)

**Step 1 — Substituir conteúdo por listagem completa:**

```php
<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

$snippets = get_posts( [
    'post_type'      => 'wpat_snippet',
    'post_status'    => [ 'publish', 'draft', 'wpat-error' ],
    'posts_per_page' => -1,
    'orderby'        => 'title',
    'order'          => 'ASC',
] );

$all_tags = get_terms( [ 'taxonomy' => 'wpat_snippet_tag', 'hide_empty' => false ] );
$add_new_url = admin_url( 'admin.php?page=wp-admin-toolkit-snippet-edit&action=new' );
$is_safe_mode = ( isset( $_GET['wpat_safe_mode'] ) && $_GET['wpat_safe_mode'] === '1' )
              || ( defined( 'WPAT_SAFE_MODE' ) && WPAT_SAFE_MODE );

$scope_labels = [
    'everywhere'  => __( 'Em todo lugar', 'wp-admin-toolkit' ),
    'frontend'    => __( 'Frontend', 'wp-admin-toolkit' ),
    'admin'       => __( 'Admin', 'wp-admin-toolkit' ),
    'single-use'  => __( 'Uso único', 'wp-admin-toolkit' ),
];
?>

<div class="wpat-section wpat-snippets-list">
    <?php if ( $is_safe_mode ) : ?>
        <div class="wpat-banner wpat-banner-warning">
            <?php esc_html_e( '⚠️ Modo seguro ativo. Snippets não estão sendo executados neste request.', 'wp-admin-toolkit' ); ?>
        </div>
    <?php endif; ?>

    <div class="wpat-snippets-header">
        <h2 class="wpat-section-title"><?php esc_html_e( 'Snippets', 'wp-admin-toolkit' ); ?></h2>
        <a href="<?php echo esc_url( $add_new_url ); ?>" class="wpat-button wpat-button-primary">
            <span class="dashicons dashicons-plus-alt2"></span>
            <?php esc_html_e( 'Adicionar Novo', 'wp-admin-toolkit' ); ?>
        </a>
    </div>

    <div class="wpat-snippets-toolbar">
        <input type="search" class="wpat-snippets-search" placeholder="<?php esc_attr_e( 'Buscar snippets...', 'wp-admin-toolkit' ); ?>" />
        <select class="wpat-snippets-filter-scope">
            <option value=""><?php esc_html_e( 'Todos os escopos', 'wp-admin-toolkit' ); ?></option>
            <?php foreach ( $scope_labels as $val => $label ) : ?>
                <option value="<?php echo esc_attr( $val ); ?>"><?php echo esc_html( $label ); ?></option>
            <?php endforeach; ?>
        </select>
        <select class="wpat-snippets-filter-tag">
            <option value=""><?php esc_html_e( 'Todas as tags', 'wp-admin-toolkit' ); ?></option>
            <?php foreach ( $all_tags as $tag ) : ?>
                <option value="<?php echo esc_attr( $tag->slug ); ?>"><?php echo esc_html( $tag->name ); ?></option>
            <?php endforeach; ?>
        </select>
    </div>

    <?php if ( empty( $snippets ) ) : ?>
        <div class="wpat-empty-state">
            <span class="dashicons dashicons-editor-code"></span>
            <h4><?php esc_html_e( 'Nenhum snippet criado ainda', 'wp-admin-toolkit' ); ?></h4>
            <p><?php esc_html_e( 'Clique em "Adicionar Novo" para começar, ou importe um arquivo JSON abaixo.', 'wp-admin-toolkit' ); ?></p>
        </div>
    <?php else : ?>
        <table class="wpat-snippets-table widefat striped">
            <thead>
                <tr>
                    <th class="check-column"><input type="checkbox" class="wpat-snippets-select-all" /></th>
                    <th><?php esc_html_e( 'Nome', 'wp-admin-toolkit' ); ?></th>
                    <th><?php esc_html_e( 'Escopo', 'wp-admin-toolkit' ); ?></th>
                    <th><?php esc_html_e( 'Tags', 'wp-admin-toolkit' ); ?></th>
                    <th><?php esc_html_e( 'Ativo', 'wp-admin-toolkit' ); ?></th>
                    <th><?php esc_html_e( 'Ações', 'wp-admin-toolkit' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $snippets as $s ) :
                    $scope     = get_post_meta( $s->ID, '_wpat_scope', true ) ?: 'everywhere';
                    $last_err  = get_post_meta( $s->ID, '_wpat_last_error', true );
                    $tags      = wp_get_post_terms( $s->ID, 'wpat_snippet_tag', [ 'fields' => 'names' ] );
                    $edit_url  = admin_url( 'admin.php?page=wp-admin-toolkit-snippet-edit&id=' . $s->ID );
                    $is_active = ( $s->post_status === 'publish' );
                    $is_error  = ( $s->post_status === 'wpat-error' );
                    $tag_slugs = wp_list_pluck( wp_get_post_terms( $s->ID, 'wpat_snippet_tag' ), 'slug' );
                ?>
                <tr class="wpat-snippet-row <?php echo $is_error ? 'is-error' : ''; ?>"
                    data-id="<?php echo esc_attr( $s->ID ); ?>"
                    data-scope="<?php echo esc_attr( $scope ); ?>"
                    data-tags="<?php echo esc_attr( implode( ',', $tag_slugs ) ); ?>"
                    data-title="<?php echo esc_attr( strtolower( $s->post_title ) ); ?>">
                    <td class="check-column"><input type="checkbox" class="wpat-snippet-checkbox" value="<?php echo esc_attr( $s->ID ); ?>" /></td>
                    <td class="wpat-snippet-name">
                        <a href="<?php echo esc_url( $edit_url ); ?>"><strong><?php echo esc_html( $s->post_title ); ?></strong></a>
                        <?php if ( $is_error ) : ?>
                            <span class="wpat-badge wpat-badge-error" title="<?php echo esc_attr( $last_err ); ?>">
                                <?php esc_html_e( 'Erro', 'wp-admin-toolkit' ); ?>
                            </span>
                        <?php endif; ?>
                        <?php if ( $s->post_excerpt ) : ?>
                            <p class="wpat-snippet-description"><?php echo esc_html( wp_trim_words( $s->post_excerpt, 18 ) ); ?></p>
                        <?php endif; ?>
                    </td>
                    <td><span class="wpat-badge wpat-badge-scope wpat-badge-<?php echo esc_attr( $scope ); ?>"><?php echo esc_html( $scope_labels[ $scope ] ?? $scope ); ?></span></td>
                    <td>
                        <?php if ( empty( $tags ) ) : ?>
                            <span class="wpat-muted">—</span>
                        <?php else : ?>
                            <?php foreach ( $tags as $t ) : ?>
                                <span class="wpat-tag-chip"><?php echo esc_html( $t ); ?></span>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </td>
                    <td>
                        <label class="wpat-toggle">
                            <input type="checkbox" class="wpat-snippet-toggle" data-id="<?php echo esc_attr( $s->ID ); ?>" <?php checked( $is_active ); ?> />
                            <span class="wpat-toggle-slider"></span>
                        </label>
                    </td>
                    <td>
                        <a href="<?php echo esc_url( $edit_url ); ?>" class="wpat-icon-button" title="<?php esc_attr_e( 'Editar', 'wp-admin-toolkit' ); ?>"><span class="dashicons dashicons-edit"></span></a>
                        <button type="button" class="wpat-icon-button wpat-snippet-delete" data-id="<?php echo esc_attr( $s->ID ); ?>" title="<?php esc_attr_e( 'Deletar', 'wp-admin-toolkit' ); ?>"><span class="dashicons dashicons-trash"></span></button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="wpat-bulk-actions">
            <select class="wpat-bulk-action-select">
                <option value=""><?php esc_html_e( 'Ação em lote', 'wp-admin-toolkit' ); ?></option>
                <option value="activate"><?php esc_html_e( 'Ativar', 'wp-admin-toolkit' ); ?></option>
                <option value="deactivate"><?php esc_html_e( 'Desativar', 'wp-admin-toolkit' ); ?></option>
                <option value="export"><?php esc_html_e( 'Exportar', 'wp-admin-toolkit' ); ?></option>
                <option value="delete"><?php esc_html_e( 'Deletar', 'wp-admin-toolkit' ); ?></option>
            </select>
            <button type="button" class="wpat-button wpat-bulk-apply"><?php esc_html_e( 'Aplicar', 'wp-admin-toolkit' ); ?></button>
        </div>
    <?php endif; ?>

    <div class="wpat-snippets-import">
        <h3><?php esc_html_e( 'Importar Snippets', 'wp-admin-toolkit' ); ?></h3>
        <p class="wpat-field-note"><?php esc_html_e( 'Snippets importados ficam inativos (draft) por padrão — ative-os manualmente após revisar.', 'wp-admin-toolkit' ); ?></p>
        <form class="wpat-import-form" enctype="multipart/form-data">
            <input type="file" name="snippets_file" accept="application/json,.json" required />
            <button type="submit" class="wpat-button"><?php esc_html_e( 'Importar', 'wp-admin-toolkit' ); ?></button>
        </form>
        <div class="wpat-import-result"></div>
    </div>
</div>
```

**Step 2 — Verificação manual:**
- Abrir `admin.php?page=wp-admin-toolkit&tab=snippets` — confirmar layout renderiza sem PHP errors. Sem snippets: empty state. Com snippets criados pelos testes anteriores: aparecem na tabela.

---

## Task 6: CSS da Lista + Editor

**Files:**
- Create: `files/assets/css/snippets.css`

**Step 1 — Criar arquivo CSS estilo Branda (accent violeta via `var(--wpat-accent)`):**

```css
/* ============================================
   WP Admin Toolkit — Snippets
   ============================================ */

/* Header da lista */
.wpat-snippets-list .wpat-snippets-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 16px;
}

.wpat-snippets-list .wpat-section-title {
    margin: 0;
    font-size: 18px;
    font-weight: 600;
}

/* Toolbar */
.wpat-snippets-toolbar {
    display: flex;
    gap: 8px;
    margin-bottom: 16px;
    align-items: center;
}

.wpat-snippets-toolbar .wpat-snippets-search {
    flex: 1;
    padding: 6px 10px;
    border-radius: 4px;
    border: 1px solid #dcdcde;
}

.wpat-snippets-toolbar select {
    padding: 6px 10px;
    border-radius: 4px;
    border: 1px solid #dcdcde;
    min-width: 160px;
}

/* Banner warning (safe mode) */
.wpat-banner {
    padding: 12px 16px;
    border-radius: 4px;
    margin-bottom: 16px;
    font-weight: 500;
}

.wpat-banner-warning {
    background: #fcf9e8;
    border-left: 4px solid #dba617;
    color: #573b00;
}

/* Empty state */
.wpat-empty-state {
    padding: 48px 24px;
    text-align: center;
    background: #fafafa;
    border-radius: 6px;
    border: 1px dashed #dcdcde;
}

.wpat-empty-state .dashicons {
    font-size: 48px;
    width: 48px;
    height: 48px;
    color: #a7aaad;
    margin-bottom: 12px;
}

.wpat-empty-state h4 {
    margin: 0 0 8px;
    font-size: 16px;
}

.wpat-empty-state p {
    margin: 0;
    color: #646970;
}

/* Tabela */
.wpat-snippets-table {
    margin: 0;
    border-radius: 6px;
    overflow: hidden;
}

.wpat-snippets-table thead th {
    background: #f6f7f7;
    font-weight: 600;
    padding: 10px 12px;
}

.wpat-snippets-table tbody td {
    padding: 12px;
    vertical-align: middle;
}

.wpat-snippets-table tbody tr.is-error {
    background: #fef1f1;
}

.wpat-snippet-name strong a {
    color: #1d2327;
    text-decoration: none;
}

.wpat-snippet-name strong a:hover {
    color: var(--wpat-accent, #4a0ff9);
}

.wpat-snippet-description {
    margin: 4px 0 0;
    color: #646970;
    font-size: 12px;
}

/* Badges */
.wpat-badge {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 10px;
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.3px;
}

.wpat-badge-error {
    background: #d63638;
    color: #fff;
    margin-left: 6px;
}

.wpat-badge-scope {
    background: #f0f0f1;
    color: #3c434a;
}

.wpat-badge-everywhere { background: #f0f0f1; color: #3c434a; }
.wpat-badge-frontend   { background: #e0f2e9; color: #155724; }
.wpat-badge-admin      { background: #e1f3fb; color: #0a4b78; }
.wpat-badge-single-use { background: #fff4e5; color: #804000; }

.wpat-tag-chip {
    display: inline-block;
    padding: 2px 8px;
    margin: 0 4px 4px 0;
    background: #f0f0f1;
    border-radius: 3px;
    font-size: 11px;
    color: #3c434a;
}

.wpat-muted {
    color: #a7aaad;
}

/* Ícones de ação */
.wpat-icon-button {
    background: transparent;
    border: 1px solid transparent;
    padding: 4px 6px;
    border-radius: 3px;
    cursor: pointer;
    color: #646970;
    text-decoration: none;
    display: inline-block;
}

.wpat-icon-button:hover {
    background: #f0f0f1;
    color: #1d2327;
}

.wpat-icon-button .dashicons {
    font-size: 16px;
    width: 16px;
    height: 16px;
    vertical-align: middle;
}

.wpat-snippet-delete:hover {
    color: #d63638;
}

/* Bulk actions */
.wpat-bulk-actions {
    margin-top: 16px;
    display: flex;
    gap: 8px;
    align-items: center;
}

/* Import */
.wpat-snippets-import {
    margin-top: 32px;
    padding-top: 24px;
    border-top: 1px solid #dcdcde;
}

.wpat-snippets-import h3 {
    margin: 0 0 8px;
    font-size: 14px;
}

.wpat-import-form {
    display: flex;
    gap: 8px;
    align-items: center;
}

.wpat-import-result {
    margin-top: 12px;
    font-size: 13px;
}

.wpat-import-result.success { color: #155724; }
.wpat-import-result.error   { color: #842029; }

/* ============================================
   Editor page
   ============================================ */

.wpat-snippet-edit {
    max-width: 1000px;
    margin: 20px auto;
    background: #fff;
    padding: 32px;
    border-radius: 8px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.05);
}

.wpat-snippet-edit-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 24px;
}

.wpat-snippet-edit-back {
    color: #646970;
    text-decoration: none;
    font-size: 13px;
}

.wpat-snippet-edit-back:hover {
    color: var(--wpat-accent, #4a0ff9);
}

.wpat-snippet-edit h2 {
    margin: 0;
    font-size: 22px;
    font-weight: 600;
}

.wpat-field {
    margin-bottom: 20px;
}

.wpat-field label {
    display: block;
    margin-bottom: 6px;
    font-weight: 600;
    font-size: 13px;
}

.wpat-field input[type="text"],
.wpat-field input[type="number"],
.wpat-field textarea {
    width: 100%;
    padding: 8px 10px;
    border: 1px solid #dcdcde;
    border-radius: 4px;
    font-size: 14px;
    box-sizing: border-box;
}

.wpat-field input[type="number"] {
    width: 100px;
}

.wpat-field textarea {
    min-height: 80px;
    font-family: inherit;
}

.wpat-field-help {
    margin-top: 4px;
    font-size: 12px;
    color: #646970;
}

.wpat-scope-options {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.wpat-scope-options label {
    display: flex;
    align-items: center;
    font-weight: 400;
    cursor: pointer;
    gap: 8px;
}

.wpat-code-editor-wrap {
    border: 1px solid #dcdcde;
    border-radius: 4px;
    overflow: hidden;
}

.wpat-code-editor-wrap .CodeMirror {
    height: 400px;
    font-family: Consolas, Monaco, 'Courier New', monospace;
    font-size: 13px;
}

.wpat-snippet-actions {
    margin-top: 24px;
    padding-top: 20px;
    border-top: 1px solid #f0f0f1;
    display: flex;
    gap: 8px;
}

.wpat-snippet-actions .wpat-button-delete {
    margin-left: auto;
    background: #fff;
    color: #d63638;
    border: 1px solid #d63638;
}

.wpat-snippet-actions .wpat-button-delete:hover {
    background: #d63638;
    color: #fff;
}

.wpat-error-banner {
    background: #fef1f1;
    border-left: 4px solid #d63638;
    padding: 12px 16px;
    margin-bottom: 20px;
    border-radius: 4px;
}

.wpat-error-banner strong {
    color: #842029;
}

.wpat-error-banner code {
    display: block;
    margin-top: 6px;
    background: #fff;
    padding: 8px;
    border-radius: 3px;
    font-size: 12px;
}

/* Save status */
.wpat-save-status {
    display: inline-block;
    margin-left: 12px;
    font-size: 13px;
    vertical-align: middle;
}

.wpat-save-status.is-saving { color: #646970; }
.wpat-save-status.is-saved  { color: #008a20; }
.wpat-save-status.is-error  { color: #d63638; }
```

**Step 2 — Verificação manual:**
- Recarregar tab snippets — visual deve estar limpo, alinhado com resto do plugin (fonte, cores, espaçamento Branda).

---

## Task 7: Template do Editor

**Files:**
- Create: `files/templates/partials/snippet-edit.php`

**Step 1 — Criar template completo:**

```php
<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : 'edit';
$id     = isset( $_GET['id'] ) ? intval( $_GET['id'] ) : 0;

$is_new   = ( $action === 'new' || $id === 0 );
$snippet  = $is_new ? null : get_post( $id );

if ( ! $is_new && ( ! $snippet || $snippet->post_type !== 'wpat_snippet' ) ) {
    wp_die( __( 'Snippet não encontrado.', 'wp-admin-toolkit' ), 404 );
}

$title       = $is_new ? '' : $snippet->post_title;
$code        = $is_new ? '' : $snippet->post_content;
$description = $is_new ? '' : $snippet->post_excerpt;
$scope       = $is_new ? 'admin' : ( get_post_meta( $snippet->ID, '_wpat_scope', true ) ?: 'everywhere' );
$priority    = $is_new ? 10 : intval( get_post_meta( $snippet->ID, '_wpat_priority', true ) ?: 10 );
$last_error  = $is_new ? '' : get_post_meta( $snippet->ID, '_wpat_last_error', true );
$is_error    = ( ! $is_new && $snippet->post_status === 'wpat-error' );
$tags        = $is_new ? [] : wp_get_post_terms( $snippet->ID, 'wpat_snippet_tag', [ 'fields' => 'names' ] );
$tags_str    = implode( ', ', $tags );

$list_url = admin_url( 'admin.php?page=wp-admin-toolkit&tab=snippets' );
?>

<div class="wrap wpat-wrap">
    <div class="wpat-snippet-edit">
        <div class="wpat-snippet-edit-header">
            <a href="<?php echo esc_url( $list_url ); ?>" class="wpat-snippet-edit-back">
                <span class="dashicons dashicons-arrow-left-alt"></span>
                <?php esc_html_e( 'Voltar para Snippets', 'wp-admin-toolkit' ); ?>
            </a>
            <h2><?php echo $is_new ? esc_html__( 'Novo Snippet', 'wp-admin-toolkit' ) : esc_html__( 'Editar Snippet', 'wp-admin-toolkit' ); ?></h2>
        </div>

        <?php if ( $is_error && $last_error ) : ?>
            <div class="wpat-error-banner">
                <strong><?php esc_html_e( '⚠️ Este snippet foi desativado automaticamente por causar um fatal error:', 'wp-admin-toolkit' ); ?></strong>
                <code><?php echo esc_html( $last_error ); ?></code>
            </div>
        <?php endif; ?>

        <form id="wpat-snippet-form" data-id="<?php echo esc_attr( $is_new ? 0 : $snippet->ID ); ?>" data-is-new="<?php echo $is_new ? '1' : '0'; ?>">

            <div class="wpat-field">
                <label for="wpat-snippet-title"><?php esc_html_e( 'Nome', 'wp-admin-toolkit' ); ?></label>
                <input type="text" id="wpat-snippet-title" name="title" value="<?php echo esc_attr( $title ); ?>" placeholder="<?php esc_attr_e( 'Ex: Desabilitar Gutenberg', 'wp-admin-toolkit' ); ?>" />
            </div>

            <div class="wpat-field">
                <label for="wpat-snippet-code"><?php esc_html_e( 'Código PHP', 'wp-admin-toolkit' ); ?></label>
                <div class="wpat-code-editor-wrap">
                    <textarea id="wpat-snippet-code" name="code" rows="20"><?php echo esc_textarea( $code ); ?></textarea>
                </div>
                <p class="wpat-field-help"><?php esc_html_e( 'Não inclua a tag <?php — o código é executado dentro de eval. Variáveis $this, $wp_query, etc. estão disponíveis.', 'wp-admin-toolkit' ); ?></p>
            </div>

            <div class="wpat-field">
                <label for="wpat-snippet-description"><?php esc_html_e( 'Descrição / Notas', 'wp-admin-toolkit' ); ?></label>
                <textarea id="wpat-snippet-description" name="description" rows="3"><?php echo esc_textarea( $description ); ?></textarea>
                <p class="wpat-field-help"><?php esc_html_e( 'Documente o que o snippet faz para referência futura.', 'wp-admin-toolkit' ); ?></p>
            </div>

            <div class="wpat-field">
                <label><?php esc_html_e( 'Escopo de execução', 'wp-admin-toolkit' ); ?></label>
                <div class="wpat-scope-options">
                    <label>
                        <input type="radio" name="scope" value="everywhere" <?php checked( $scope, 'everywhere' ); ?> />
                        <?php esc_html_e( 'Em todo lugar (frontend + admin)', 'wp-admin-toolkit' ); ?>
                    </label>
                    <label>
                        <input type="radio" name="scope" value="frontend" <?php checked( $scope, 'frontend' ); ?> />
                        <?php esc_html_e( 'Apenas no frontend', 'wp-admin-toolkit' ); ?>
                    </label>
                    <label>
                        <input type="radio" name="scope" value="admin" <?php checked( $scope, 'admin' ); ?> />
                        <?php esc_html_e( 'Apenas no admin', 'wp-admin-toolkit' ); ?>
                    </label>
                    <label>
                        <input type="radio" name="scope" value="single-use" <?php checked( $scope, 'single-use' ); ?> />
                        <?php esc_html_e( 'Executar uma única vez (single-use)', 'wp-admin-toolkit' ); ?>
                    </label>
                </div>
            </div>

            <div class="wpat-field">
                <label for="wpat-snippet-tags"><?php esc_html_e( 'Tags', 'wp-admin-toolkit' ); ?></label>
                <input type="text" id="wpat-snippet-tags" name="tags" value="<?php echo esc_attr( $tags_str ); ?>" placeholder="<?php esc_attr_e( 'editor, gutenberg, ux', 'wp-admin-toolkit' ); ?>" />
                <p class="wpat-field-help"><?php esc_html_e( 'Separe múltiplas tags por vírgula.', 'wp-admin-toolkit' ); ?></p>
            </div>

            <div class="wpat-field">
                <label for="wpat-snippet-priority"><?php esc_html_e( 'Prioridade de execução', 'wp-admin-toolkit' ); ?></label>
                <input type="number" id="wpat-snippet-priority" name="priority" value="<?php echo esc_attr( $priority ); ?>" min="0" max="999" />
                <p class="wpat-field-help"><?php esc_html_e( 'Default 10. Menor número roda primeiro.', 'wp-admin-toolkit' ); ?></p>
            </div>

            <div class="wpat-snippet-actions">
                <button type="button" class="wpat-button wpat-button-primary" id="wpat-snippet-save"><?php esc_html_e( 'Salvar', 'wp-admin-toolkit' ); ?></button>
                <button type="button" class="wpat-button" id="wpat-snippet-save-activate">
                    <?php echo ( ! $is_new && $snippet->post_status === 'publish' )
                        ? esc_html__( 'Salvar (ativo)', 'wp-admin-toolkit' )
                        : esc_html__( 'Salvar e Ativar', 'wp-admin-toolkit' ); ?>
                </button>
                <span class="wpat-save-status"></span>

                <?php if ( ! $is_new ) : ?>
                    <button type="button" class="wpat-button wpat-button-delete" id="wpat-snippet-delete"><?php esc_html_e( 'Deletar', 'wp-admin-toolkit' ); ?></button>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>
```

**Step 2 — Verificação manual:**
- Acessar `?page=wp-admin-toolkit-snippet-edit&action=new` — form vazio renderiza
- Acessar `?page=wp-admin-toolkit-snippet-edit&id=<ID_de_teste>` — form preenchido com snippet existente
- Acessar com `id=999999` (não existe) — wp_die 404
- CodeMirror ainda não inicializou (JS na próxima task), aparece como textarea raw

---

## Task 8: JavaScript do Editor (CodeMirror + dirty flag + save AJAX)

**Files:**
- Create: `files/assets/js/snippets-edit.js`

**Step 1 — Implementar JS completo:**

```javascript
(function($) {
    'use strict';

    if (typeof wpatSnippetsEdit === 'undefined') return;

    var editor = null;
    var $form = $('#wpat-snippet-form');
    if (!$form.length) return;

    var $title = $('#wpat-snippet-title');
    var $codeTA = $('#wpat-snippet-code');
    var $description = $('#wpat-snippet-description');
    var $tags = $('#wpat-snippet-tags');
    var $priority = $('#wpat-snippet-priority');
    var $status = $('.wpat-save-status');

    var isDirty = false;
    var originalSnapshot = '';

    function snapshot() {
        return JSON.stringify({
            title: $title.val(),
            code: editor ? editor.getValue() : $codeTA.val(),
            description: $description.val(),
            tags: $tags.val(),
            priority: $priority.val(),
            scope: $('input[name="scope"]:checked').val()
        });
    }

    function markDirty() {
        isDirty = (snapshot() !== originalSnapshot);
    }

    function setStatus(state, text) {
        $status.removeClass('is-saving is-saved is-error').addClass('is-' + state).text(text || '');
    }

    function initCodeMirror() {
        if (typeof wp === 'undefined' || !wp.codeEditor) {
            // Fallback: textarea simples
            $codeTA.on('input', markDirty);
            return;
        }
        var settings = wp.codeEditor.initialize($codeTA, {
            codemirror: {
                mode: 'application/x-httpd-php',
                lineNumbers: true,
                indentUnit: 4,
                tabSize: 4,
                indentWithTabs: false,
                lineWrapping: false
            }
        });
        editor = settings.codemirror;
        editor.on('change', markDirty);
    }

    function collectPayload(activate) {
        return {
            action: 'wpat_save_snippet',
            nonce: wpatSnippetsEdit.nonce,
            id: parseInt($form.data('id'), 10) || 0,
            title: $title.val(),
            code: editor ? editor.getValue() : $codeTA.val(),
            description: $description.val(),
            scope: $('input[name="scope"]:checked').val(),
            tags: $tags.val(),
            priority: parseInt($priority.val(), 10) || 10,
            activate: activate ? 1 : 0
        };
    }

    function save(activate) {
        setStatus('saving', wpatSnippetsEdit.strings.saving);
        $.post(wpatSnippetsEdit.ajaxUrl, collectPayload(activate))
            .done(function(resp) {
                if (resp && resp.success) {
                    setStatus('saved', wpatSnippetsEdit.strings.saved);
                    isDirty = false;
                    if (resp.data && resp.data.id) {
                        $form.data('id', resp.data.id);
                        // Se era new e agora salvou, atualizar URL pra modo edit (sem reload)
                        if ($form.data('is-new') === 1 || $form.data('is-new') === '1') {
                            var newUrl = window.location.pathname +
                                '?page=wp-admin-toolkit-snippet-edit&id=' + resp.data.id;
                            window.history.replaceState({}, '', newUrl);
                            $form.data('is-new', 0);
                        }
                    }
                    originalSnapshot = snapshot();
                    setTimeout(function() { setStatus('', ''); }, 2000);
                } else {
                    var msg = (resp && resp.data && resp.data.message) ? resp.data.message : wpatSnippetsEdit.strings.error;
                    setStatus('error', msg);
                }
            })
            .fail(function() {
                setStatus('error', wpatSnippetsEdit.strings.error);
            });
    }

    function deleteSnippet() {
        if (!window.confirm(wpatSnippetsEdit.strings.confirmDelete)) return;
        $.post(wpatSnippetsEdit.ajaxUrl, {
            action: 'wpat_delete_snippet',
            nonce: wpatSnippetsEdit.nonce,
            id: parseInt($form.data('id'), 10) || 0
        }).done(function(resp) {
            if (resp && resp.success) {
                isDirty = false;
                window.location.href = wpatSnippetsEdit.listUrl;
            } else {
                setStatus('error', wpatSnippetsEdit.strings.error);
            }
        });
    }

    // Bind events
    $('#wpat-snippet-save').on('click', function() { save(false); });
    $('#wpat-snippet-save-activate').on('click', function() { save(true); });
    $('#wpat-snippet-delete').on('click', deleteSnippet);

    $title.on('input', markDirty);
    $description.on('input', markDirty);
    $tags.on('input', markDirty);
    $priority.on('input', markDirty);
    $('input[name="scope"]').on('change', markDirty);

    // Beforeunload warning
    $(window).on('beforeunload', function() {
        if (isDirty) {
            return wpatSnippetsEdit.strings.unsavedChanges;
        }
    });

    // Voltar com confirmação
    $('.wpat-snippet-edit-back').on('click', function(e) {
        if (isDirty && !window.confirm(wpatSnippetsEdit.strings.unsavedChanges)) {
            e.preventDefault();
        }
    });

    // Boot
    $(function() {
        initCodeMirror();
        originalSnapshot = snapshot();
    });

})(jQuery);
```

**Step 2 — Verificação manual:**
- Abrir editor de snippet existente — CodeMirror inicializa, linhas numeradas, syntax highlight PHP
- Modificar título → tentar fechar aba → confirm "alterações não salvas" aparece
- Clicar Salvar → vai dar erro AJAX (endpoint ainda não implementado, isso é OK por ora)
- A inicialização do CodeMirror não pode falhar — abrir console e confirmar zero erros JS

---

## Task 9: AJAX endpoints CRUD básico (`save`, `delete`, `toggle`)

**Files:**
- Modify: `files/includes/modules/class-snippets.php`

**Step 1 — Adicionar hooks no constructor:**

```php
public function __construct() {
    add_action( 'init', [ $this, 'register_cpt' ], 0 );
    add_action( 'init', [ $this, 'register_taxonomy' ], 0 );
    add_action( 'init', [ $this, 'register_post_status' ], 0 );
    add_action( 'init', [ $this, 'execute_active_snippets' ], 1 );

    register_shutdown_function( [ $this, 'catch_fatal_in_snippet' ] );
    add_action( 'admin_notices', [ $this, 'show_crash_notice' ] );

    add_action( 'wp_ajax_wpat_save_snippet',   [ $this, 'ajax_save_snippet' ] );
    add_action( 'wp_ajax_wpat_delete_snippet', [ $this, 'ajax_delete_snippet' ] );
    add_action( 'wp_ajax_wpat_toggle_snippet', [ $this, 'ajax_toggle_snippet' ] );
    add_action( 'wp_ajax_wpat_bulk_snippets',  [ $this, 'ajax_bulk_snippets' ] );
    add_action( 'wp_ajax_wpat_export_snippets',[ $this, 'ajax_export_snippets' ] );
    add_action( 'wp_ajax_wpat_import_snippets',[ $this, 'ajax_import_snippets' ] );
}
```

**Step 2 — Implementar handlers:**

```php
private function verify_request( $nonce_action = 'wpat_snippet_edit_nonce' ) {
    check_ajax_referer( $nonce_action, 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( [ 'message' => __( 'Sem permissão.', 'wp-admin-toolkit' ) ], 403 );
    }
}

private function validate_php_syntax( $code ) {
    // Envolve code num return early — não executa, mas dispara ParseError se sintaxe inválida
    $wrapped = 'return; ' . $code;
    try {
        // Avalia em escopo isolado
        $closure = function() use ( $wrapped ) { eval( $wrapped ); };
        $closure();
        return true;
    } catch ( \ParseError $e ) {
        return $e->getMessage();
    } catch ( \Throwable $e ) {
        // Outros erros não-syntax (warning, undefined function): consideramos OK pra salvar
        return true;
    }
}

public function ajax_save_snippet() {
    $this->verify_request();

    $id          = isset( $_POST['id'] ) ? intval( $_POST['id'] ) : 0;
    $title       = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
    $code        = isset( $_POST['code'] ) ? wp_unslash( $_POST['code'] ) : '';
    $description = isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '';
    $scope_raw   = isset( $_POST['scope'] ) ? sanitize_key( $_POST['scope'] ) : 'everywhere';
    $tags_raw    = isset( $_POST['tags'] ) ? wp_unslash( $_POST['tags'] ) : '';
    $priority    = isset( $_POST['priority'] ) ? intval( $_POST['priority'] ) : 10;
    $activate    = ! empty( $_POST['activate'] );

    $valid_scopes = [ 'everywhere', 'frontend', 'admin', 'single-use' ];
    $scope = in_array( $scope_raw, $valid_scopes, true ) ? $scope_raw : 'everywhere';

    if ( empty( $title ) ) {
        $title = __( 'Snippet sem título', 'wp-admin-toolkit' );
    }
    if ( empty( $code ) ) {
        wp_send_json_error( [ 'message' => __( 'O código não pode estar vazio.', 'wp-admin-toolkit' ) ] );
    }

    // Validação de sintaxe
    $syntax_check = $this->validate_php_syntax( $code );
    if ( $syntax_check !== true ) {
        wp_send_json_error( [ 'message' => sprintf(
            __( 'Erro de sintaxe PHP: %s', 'wp-admin-toolkit' ),
            $syntax_check
        ) ] );
    }

    // Status: respeita activate flag, mas se update e estava em wpat-error, religar volta pra draft (ou publish se activate)
    $existing = $id ? get_post( $id ) : null;
    $new_status = $activate ? 'publish' : 'draft';

    $postarr = [
        'post_type'    => self::CPT,
        'post_status'  => $new_status,
        'post_title'   => $title,
        'post_content' => $code,
        'post_excerpt' => $description,
    ];

    if ( $existing && $existing->post_type === self::CPT ) {
        $postarr['ID'] = $existing->ID;
        $post_id = wp_update_post( $postarr, true );
    } else {
        $post_id = wp_insert_post( $postarr, true );
    }

    if ( is_wp_error( $post_id ) ) {
        wp_send_json_error( [ 'message' => $post_id->get_error_message() ] );
    }

    // Meta
    update_post_meta( $post_id, '_wpat_scope', $scope );
    update_post_meta( $post_id, '_wpat_priority', $priority );

    // Limpar erro se reativando
    if ( $new_status === 'publish' ) {
        delete_post_meta( $post_id, '_wpat_last_error' );
    }

    // Reset single-use executed flag se mudou pra single-use
    if ( $scope === 'single-use' ) {
        delete_post_meta( $post_id, '_wpat_executed' );
    }

    // Tags
    $tags_array = array_filter( array_map( 'trim', explode( ',', $tags_raw ) ) );
    wp_set_object_terms( $post_id, $tags_array, self::TAXONOMY, false );

    wp_send_json_success( [ 'id' => $post_id ] );
}

public function ajax_delete_snippet() {
    $this->verify_request();

    $id = isset( $_POST['id'] ) ? intval( $_POST['id'] ) : 0;
    $post = get_post( $id );
    if ( ! $post || $post->post_type !== self::CPT ) {
        wp_send_json_error( [ 'message' => __( 'Snippet não encontrado.', 'wp-admin-toolkit' ) ] );
    }

    $deleted = wp_delete_post( $id, true );
    if ( ! $deleted ) {
        wp_send_json_error( [ 'message' => __( 'Falha ao deletar.', 'wp-admin-toolkit' ) ] );
    }

    wp_send_json_success();
}

public function ajax_toggle_snippet() {
    // Lista usa nonce wpat_nonce geral
    check_ajax_referer( 'wpat_nonce', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( [ 'message' => __( 'Sem permissão.', 'wp-admin-toolkit' ) ], 403 );
    }

    $id = isset( $_POST['id'] ) ? intval( $_POST['id'] ) : 0;
    $post = get_post( $id );
    if ( ! $post || $post->post_type !== self::CPT ) {
        wp_send_json_error( [ 'message' => __( 'Snippet não encontrado.', 'wp-admin-toolkit' ) ] );
    }

    $new_status = ( $post->post_status === 'publish' ) ? 'draft' : 'publish';

    wp_update_post( [ 'ID' => $id, 'post_status' => $new_status ] );

    if ( $new_status === 'publish' ) {
        delete_post_meta( $id, '_wpat_last_error' );
    }

    wp_send_json_success( [ 'status' => $new_status ] );
}
```

**Step 3 — Verificação manual:**
- Abrir editor de snippet, escrever código válido `add_action('init', function() {});`, clicar Salvar → deve salvar OK e status mostrar "Salvo!"
- Escrever código inválido `function ( {{` → deve rejeitar com mensagem de erro de sintaxe
- Clicar Deletar com confirmação → snippet some, redireciona pra lista
- Na lista, toggle ON/OFF inline → status muda no banco (verificar via `wp post get <ID>`)

---

## Task 10: JavaScript da Lista (toggle inline + bulk + busca + import)

**Files:**
- Create: `files/assets/js/snippets-list.js`

**Step 1 — Implementar JS:**

```javascript
(function($) {
    'use strict';

    if (typeof wpatAdmin === 'undefined') return;

    var $search = $('.wpat-snippets-search');
    var $filterScope = $('.wpat-snippets-filter-scope');
    var $filterTag = $('.wpat-snippets-filter-tag');
    var $rows = $('.wpat-snippet-row');
    var $selectAll = $('.wpat-snippets-select-all');
    var $bulkSelect = $('.wpat-bulk-action-select');
    var $bulkApply = $('.wpat-bulk-apply');

    // Filtro live
    function applyFilters() {
        var q = ($search.val() || '').toLowerCase().trim();
        var scope = $filterScope.val();
        var tag = $filterTag.val();
        $rows.each(function() {
            var $r = $(this);
            var title = $r.data('title') || '';
            var rowScope = $r.data('scope') || '';
            var rowTags = (($r.data('tags') || '') + '').split(',');
            var matchQ = !q || title.indexOf(q) !== -1;
            var matchScope = !scope || rowScope === scope;
            var matchTag = !tag || $.inArray(tag, rowTags) !== -1;
            $r.toggle(matchQ && matchScope && matchTag);
        });
    }

    $search.on('input', applyFilters);
    $filterScope.on('change', applyFilters);
    $filterTag.on('change', applyFilters);

    // Select all
    $selectAll.on('change', function() {
        $('.wpat-snippet-checkbox:visible').prop('checked', this.checked);
    });

    // Toggle inline
    $(document).on('change', '.wpat-snippet-toggle', function() {
        var $cb = $(this);
        var id = $cb.data('id');
        var wasChecked = $cb.is(':checked');
        $.post(wpatAdmin.ajaxUrl, {
            action: 'wpat_toggle_snippet',
            nonce: wpatAdmin.nonce,
            id: id
        }).done(function(resp) {
            if (!resp || !resp.success) {
                $cb.prop('checked', !wasChecked);
                alert((resp && resp.data && resp.data.message) || 'Erro');
                return;
            }
            // Remove badge erro se existia (foi religado)
            $cb.closest('tr').removeClass('is-error').find('.wpat-badge-error').remove();
        }).fail(function() {
            $cb.prop('checked', !wasChecked);
        });
    });

    // Delete single
    $(document).on('click', '.wpat-snippet-delete', function() {
        if (!window.confirm('Deletar este snippet permanentemente?')) return;
        var $btn = $(this);
        var id = $btn.data('id');
        $.post(wpatAdmin.ajaxUrl, {
            action: 'wpat_delete_snippet',
            nonce: wpatAdmin.nonce,
            id: id
        }).done(function(resp) {
            if (resp && resp.success) {
                $btn.closest('tr').fadeOut(200, function() { $(this).remove(); });
            } else {
                alert((resp && resp.data && resp.data.message) || 'Erro');
            }
        });
    });

    // Note: delete usa nonce_action geral wpat_nonce que verify_request padrão exige edit nonce.
    // Vamos ajustar: ajax_delete_snippet aceitar wpat_nonce também — ver task 9 helper. Aqui usamos wpatAdmin.nonce.
    // (No backend: a verify_request usa wpat_snippet_edit_nonce; pra delete via lista vamos criar handler que aceita wpat_nonce.)

    // Bulk actions
    $bulkApply.on('click', function() {
        var action = $bulkSelect.val();
        if (!action) return;
        var ids = $('.wpat-snippet-checkbox:checked').map(function() { return $(this).val(); }).get();
        if (ids.length === 0) {
            alert('Selecione pelo menos um snippet.');
            return;
        }
        if (action === 'delete' && !window.confirm('Deletar ' + ids.length + ' snippet(s) permanentemente?')) return;

        if (action === 'export') {
            // Export via form submit (resposta é arquivo download)
            var $form = $('<form>', { method: 'POST', action: wpatAdmin.ajaxUrl });
            $form.append($('<input>', { name: 'action', value: 'wpat_export_snippets' }));
            $form.append($('<input>', { name: 'nonce', value: wpatAdmin.nonce }));
            ids.forEach(function(id) {
                $form.append($('<input>', { name: 'ids[]', value: id }));
            });
            $('body').append($form);
            $form.submit();
            $form.remove();
            return;
        }

        $.post(wpatAdmin.ajaxUrl, {
            action: 'wpat_bulk_snippets',
            nonce: wpatAdmin.nonce,
            bulk_action: action,
            ids: ids
        }).done(function(resp) {
            if (resp && resp.success) {
                window.location.reload();
            } else {
                alert((resp && resp.data && resp.data.message) || 'Erro');
            }
        });
    });

    // Import form
    $('.wpat-import-form').on('submit', function(e) {
        e.preventDefault();
        var formData = new FormData(this);
        formData.append('action', 'wpat_import_snippets');
        formData.append('nonce', wpatAdmin.nonce);

        var $result = $('.wpat-import-result').removeClass('success error').text('Importando...');

        $.ajax({
            url: wpatAdmin.ajaxUrl,
            method: 'POST',
            data: formData,
            processData: false,
            contentType: false
        }).done(function(resp) {
            if (resp && resp.success) {
                $result.addClass('success').text(resp.data.message || 'Importado!');
                setTimeout(function() { window.location.reload(); }, 1500);
            } else {
                $result.addClass('error').text((resp && resp.data && resp.data.message) || 'Erro ao importar');
            }
        }).fail(function() {
            $result.addClass('error').text('Erro de rede ao importar');
        });
    });

})(jQuery);
```

**Step 2 — Ajustar `class-snippets.php` para aceitar `wpat_nonce` (geral) em `ajax_delete_snippet`:**

Mudar a primeira linha do método `ajax_delete_snippet()` (em vez de `$this->verify_request()`):

```php
public function ajax_delete_snippet() {
    // Aceitar tanto nonce de edit quanto nonce geral (vem da lista também)
    $nonce_ok = check_ajax_referer( 'wpat_snippet_edit_nonce', 'nonce', false )
             || check_ajax_referer( 'wpat_nonce', 'nonce', false );
    if ( ! $nonce_ok ) {
        wp_send_json_error( [ 'message' => __( 'Nonce inválido.', 'wp-admin-toolkit' ) ], 403 );
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( [ 'message' => __( 'Sem permissão.', 'wp-admin-toolkit' ) ], 403 );
    }
    // ... resto do método inalterado
}
```

**Step 3 — Verificação manual:**
- Lista: digitar no campo busca → snippets filtram em tempo real
- Selecionar dropdown escopo → só snippets daquele escopo aparecem
- Toggle ON/OFF inline → muda banco, sem reload
- Selecionar 2-3 checkboxes + bulk "Desativar" → todos viram draft
- Delete individual via lixeira → remove a linha

---

## Task 11: AJAX endpoints `bulk`, `export`, `import`

**Files:**
- Modify: `files/includes/modules/class-snippets.php`

**Step 1 — Implementar handlers (depois dos handlers da Task 9):**

```php
public function ajax_bulk_snippets() {
    $nonce_ok = check_ajax_referer( 'wpat_nonce', 'nonce', false )
             || check_ajax_referer( 'wpat_snippet_edit_nonce', 'nonce', false );
    if ( ! $nonce_ok ) {
        wp_send_json_error( [ 'message' => __( 'Nonce inválido.', 'wp-admin-toolkit' ) ], 403 );
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( [ 'message' => __( 'Sem permissão.', 'wp-admin-toolkit' ) ], 403 );
    }

    $bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_key( $_POST['bulk_action'] ) : '';
    $ids = isset( $_POST['ids'] ) && is_array( $_POST['ids'] )
        ? array_map( 'intval', $_POST['ids'] )
        : [];

    if ( empty( $ids ) ) {
        wp_send_json_error( [ 'message' => __( 'Nenhum snippet selecionado.', 'wp-admin-toolkit' ) ] );
    }

    foreach ( $ids as $id ) {
        $post = get_post( $id );
        if ( ! $post || $post->post_type !== self::CPT ) continue;

        switch ( $bulk_action ) {
            case 'activate':
                wp_update_post( [ 'ID' => $id, 'post_status' => 'publish' ] );
                delete_post_meta( $id, '_wpat_last_error' );
                break;
            case 'deactivate':
                wp_update_post( [ 'ID' => $id, 'post_status' => 'draft' ] );
                break;
            case 'delete':
                wp_delete_post( $id, true );
                break;
        }
    }

    wp_send_json_success();
}

public function ajax_export_snippets() {
    // Export via form POST normal — não é ajax (precisa enviar download)
    if ( ! check_ajax_referer( 'wpat_nonce', 'nonce', false ) ) {
        wp_die( __( 'Nonce inválido.', 'wp-admin-toolkit' ), 403 );
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( __( 'Sem permissão.', 'wp-admin-toolkit' ), 403 );
    }

    $ids = isset( $_POST['ids'] ) && is_array( $_POST['ids'] )
        ? array_map( 'intval', $_POST['ids'] )
        : [];

    $args = [
        'post_type'      => self::CPT,
        'post_status'    => [ 'publish', 'draft', 'wpat-error' ],
        'posts_per_page' => -1,
    ];
    if ( ! empty( $ids ) ) {
        $args['post__in'] = $ids;
    }

    $snippets = get_posts( $args );
    $data = [
        'version'     => 1,
        'plugin'      => 'wp-admin-toolkit',
        'exported_at' => gmdate( 'c' ),
        'snippets'    => [],
    ];

    foreach ( $snippets as $s ) {
        $tags = wp_get_post_terms( $s->ID, self::TAXONOMY, [ 'fields' => 'names' ] );
        $data['snippets'][] = [
            'title'       => $s->post_title,
            'code'        => $s->post_content,
            'description' => $s->post_excerpt,
            'scope'       => get_post_meta( $s->ID, '_wpat_scope', true ) ?: 'everywhere',
            'active'      => ( $s->post_status === 'publish' ),
            'tags'        => $tags,
            'priority'    => intval( get_post_meta( $s->ID, '_wpat_priority', true ) ) ?: 10,
        ];
    }

    $json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
    $filename = 'wpat-snippets-' . gmdate( 'Y-m-d' ) . '.json';

    nocache_headers();
    header( 'Content-Type: application/json; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
    header( 'Content-Length: ' . strlen( $json ) );
    echo $json;
    exit;
}

public function ajax_import_snippets() {
    if ( ! check_ajax_referer( 'wpat_nonce', 'nonce', false ) ) {
        wp_send_json_error( [ 'message' => __( 'Nonce inválido.', 'wp-admin-toolkit' ) ], 403 );
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( [ 'message' => __( 'Sem permissão.', 'wp-admin-toolkit' ) ], 403 );
    }

    if ( empty( $_FILES['snippets_file']['tmp_name'] ) ) {
        wp_send_json_error( [ 'message' => __( 'Nenhum arquivo enviado.', 'wp-admin-toolkit' ) ] );
    }

    $contents = file_get_contents( $_FILES['snippets_file']['tmp_name'] );
    if ( empty( $contents ) ) {
        wp_send_json_error( [ 'message' => __( 'Arquivo vazio.', 'wp-admin-toolkit' ) ] );
    }

    $data = json_decode( $contents, true );
    if ( ! is_array( $data ) || empty( $data['snippets'] ) || ! is_array( $data['snippets'] ) ) {
        wp_send_json_error( [ 'message' => __( 'Estrutura de JSON inválida.', 'wp-admin-toolkit' ) ] );
    }
    if ( isset( $data['plugin'] ) && $data['plugin'] !== 'wp-admin-toolkit' ) {
        wp_send_json_error( [ 'message' => __( 'Arquivo não é do WP Admin Toolkit.', 'wp-admin-toolkit' ) ] );
    }

    $imported = 0;
    $errors = 0;
    $valid_scopes = [ 'everywhere', 'frontend', 'admin', 'single-use' ];

    foreach ( $data['snippets'] as $entry ) {
        if ( empty( $entry['code'] ) || empty( $entry['title'] ) ) {
            $errors++;
            continue;
        }

        $title = sanitize_text_field( $entry['title'] );
        $code  = (string) $entry['code'];
        $description = isset( $entry['description'] ) ? sanitize_textarea_field( $entry['description'] ) : '';
        $scope = ( isset( $entry['scope'] ) && in_array( $entry['scope'], $valid_scopes, true ) ) ? $entry['scope'] : 'everywhere';
        $priority = isset( $entry['priority'] ) ? intval( $entry['priority'] ) : 10;
        $tags = ( isset( $entry['tags'] ) && is_array( $entry['tags'] ) ) ? array_map( 'sanitize_text_field', $entry['tags'] ) : [];

        // Tratar duplicata por título — anexar "(importado)"
        $existing_query = get_posts( [
            'post_type'      => self::CPT,
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'title'          => $title,
            'fields'         => 'ids',
        ] );
        if ( ! empty( $existing_query ) ) {
            $title .= ' (' . __( 'importado', 'wp-admin-toolkit' ) . ')';
        }

        $post_id = wp_insert_post( [
            'post_type'    => self::CPT,
            'post_status'  => 'draft', // sempre draft no import
            'post_title'   => $title,
            'post_content' => $code,
            'post_excerpt' => $description,
        ], true );

        if ( is_wp_error( $post_id ) ) {
            $errors++;
            continue;
        }

        update_post_meta( $post_id, '_wpat_scope', $scope );
        update_post_meta( $post_id, '_wpat_priority', $priority );
        if ( ! empty( $tags ) ) {
            wp_set_object_terms( $post_id, $tags, self::TAXONOMY, false );
        }

        $imported++;
    }

    wp_send_json_success( [
        'message' => sprintf(
            /* translators: 1: imported count, 2: errors count */
            __( '%1$d snippet(s) importado(s) (como inativos). %2$d ignorado(s).', 'wp-admin-toolkit' ),
            $imported,
            $errors
        ),
    ] );
}
```

**Step 2 — Verificação manual:**
- Bulk: selecionar 2 snippets, escolher "Desativar", aplicar → recarrega, ambos viraram draft
- Bulk export: selecionar 2 snippets, escolher "Exportar", aplicar → download de `wpat-snippets-2026-05-22.json` com 2 entries
- Import: pegar o JSON exportado, deletar 1 dos snippets exportados, importar JSON de volta → mensagem "2 snippet(s) importado(s) (como inativos). 0 ignorado(s)." e o snippet deletado volta como draft

---

## Task 12: Uninstall cleanup + bump de versão + docs

**Files:**
- Modify: `files/uninstall.php`
- Modify: `files/wp-admin-toolkit.php` (constante `WPAT_VERSION`)
- Modify: `_docs/CHANGELOG.md`
- Modify: `_docs/CONTEXTO.md`
- Modify: `_docs/SCRIPTS-LOGIC.md`
- Modify: `_docs/MEMORIA.md`

**Step 1 — Atualizar `uninstall.php` adicionando limpeza dos dados do CPT:**

Adicionar após as limpezas existentes (não substituir as outras):

```php
// Limpar snippets (CPT + meta + terms)
$snippets = get_posts( [
    'post_type'      => 'wpat_snippet',
    'post_status'    => 'any',
    'posts_per_page' => -1,
    'fields'         => 'ids',
] );
foreach ( $snippets as $snippet_id ) {
    wp_delete_post( $snippet_id, true );
}

// Limpar terms da taxonomy
$terms = get_terms( [
    'taxonomy'   => 'wpat_snippet_tag',
    'hide_empty' => false,
    'fields'     => 'ids',
] );
foreach ( $terms as $term_id ) {
    wp_delete_term( $term_id, 'wpat_snippet_tag' );
}

// Transients do módulo
delete_transient( 'wpat_executing_snippet' );
delete_transient( 'wpat_last_crash' );
```

**Step 2 — Bump da versão em `files/wp-admin-toolkit.php`:**

Mudar `WPAT_VERSION` de `'0.5.3'` para `'0.6.0'` (snippets é MINOR, feature nova compatível).
Atualizar também o header do plugin:
```
Version: 0.6.0
```

**Step 3 — Adicionar entrada em `_docs/CHANGELOG.md`:**

Após `## [Unreleased]`, adicionar bloco:

```markdown
## [0.6.0] - 22/05/2026

### Adicionado
- **Módulo Snippets (Fase 4)**: gerenciador completo de snippets PHP estilo plugin Code Snippets. CPT privado `wpat_snippet`, 4 escopos por snippet (everywhere/frontend/admin/single-use), tags via taxonomy `wpat_snippet_tag`, descrição, prioridade.
- **Engine de execução**: snippets ativos rodam em `init` priority 1 com `eval()` envolto em try/catch. Resolução de escopo baseada em `is_admin()`/`wp_doing_ajax()`/`wp_doing_cron()`.
- **Crash protection**: `register_shutdown_function` detecta fatal errors em snippets via transient sentinel `wpat_executing_snippet`. Snippet quebrado é movido para status customizado `wpat-error`, erro persistido em `_wpat_last_error`, notice admin mostrado na próxima request.
- **Safe mode**: query string `?wpat_safe_mode=1` ou constante `WPAT_SAFE_MODE` em wp-config.php desabilita execução de snippets pra recovery.
- **UI Lista**: tab Snippets com tabela, busca live, filtros (escopo, tag), toggle ON/OFF inline, bulk actions (ativar/desativar/exportar/deletar), banner de safe mode.
- **UI Editor**: subpágina hidden `wp-admin-toolkit-snippet-edit` com CodeMirror modo PHP (via `wp_enqueue_code_editor`), dirty flag com beforeunload warning, validação de sintaxe PHP via ParseError no save (rejeita salvar código sintaticamente inválido), erro persistido em banner.
- **Import/Export JSON**: export de snippets selecionados (ou todos) como arquivo `.json`; import de arquivo `.json` cria snippets como `draft` por padrão.
- **Uninstall**: `uninstall.php` ganha limpeza de todos os posts CPT, terms taxonomy e transients.

### Alterado
- `WPAT_VERSION` bump para `0.6.0`.
- `WPAT_Core::add_admin_menu()` registra subpágina hidden para edit page.
- `WPAT_Core::enqueue_admin_assets()` enqueueia condicionalmente `snippets.css`, `snippets-list.js`, e (na edit page) `code-editor` + `snippets-edit.js`.
```

**Step 4 — Adicionar seção completa em `_docs/SCRIPTS-LOGIC.md`:**

Substituir a seção curta "Módulo Snippets" pelo conteúdo completo (depois da seção Utilities). Estrutura: hooks registrados, AJAX actions, contrato de meta, CPT fields, taxonomy, fluxo de execução.

**Step 5 — Atualizar `_docs/CONTEXTO.md`:**

- Mudar status atual para `## Status Atual — v0.6.0 (22/05/2026)`
- Adicionar entrada de fase no topo:

```markdown
### v0.6.0 — Módulo Snippets (Fase 4) ✅ Implementada
- Gerenciador de snippets PHP estilo Code Snippets plugin. CPT `wpat_snippet`, 4 escopos por snippet, tags, descrição, prioridade.
- Engine executa em `init` p1 com try/catch + shutdown handler pra fatal errors. Snippet quebrado vai pra status `wpat-error`, religar limpa o erro.
- Safe mode via `?wpat_safe_mode=1` ou constante `WPAT_SAFE_MODE`.
- UI: lista no tab snippets (busca live, filtros, toggle inline, bulk) + página de edição dedicada com CodeMirror.
- Import/Export JSON pra mover snippets entre sites — alinhado com workflow de "kit de finalização" do owner.
```

- Atualizar tabela de "Estrutura de Dados" para incluir CPT `wpat_snippet` e taxonomy `wpat_snippet_tag`
- Atualizar "Estrutura de Pastas" trocando `class-snippets.php (placeholder)` → `class-snippets.php ✅ (engine completa)` e adicionar `snippet-edit.php`, `snippets.css`, `snippets-list.js`, `snippets-edit.js`
- Remover do Roadmap a entrada "Fase 4 — Snippets manager"

**Step 6 — Adicionar sessão em `_docs/MEMORIA.md`:**

No topo (acima da Sessão 15), adicionar:

```markdown
## Sessão 16 — 22/05/2026 (v0.6.0 — Módulo Snippets, Fase 4 completa)

### Objetivo
Implementar o módulo Snippets, último placeholder do plugin. Owner pediu editor livre estilo Code Snippets plugin, PHP apenas, CPT privado, 4 escopos, safe mode, tags, import/export JSON.

### Descobertas
- **`wp_enqueue_code_editor( ['type' => 'application/x-httpd-php'] )` é a forma canônica de ter CodeMirror no admin do WP** — built-in desde 4.9. Retorna settings que o JS usa via `wp.codeEditor.initialize(textarea, settings)`. Zero CDN externo, segue color scheme do user.
- **`register_post_status()` precisa rodar em `init`** — mesmo que `internal => true`. Se rodar mais cedo (ex.: `plugins_loaded`), `wp_insert_post` rejeita o status como inválido.
- **`eval('return; ' . $code)` é técnica válida pra detectar ParseError sem executar** — o `return` faz early-exit antes de qualquer side-effect, mas a fase de parsing do PHP roda antes do return, então erros de sintaxe são lançados como `ParseError` capturável.
- **`register_shutdown_function` + transient sentinel** é o padrão consagrado pra detectar fatal errors em código user-supplied. Transient `wpat_executing_snippet` é setado antes de `eval()`, deletado depois. Se shutdown handler ver fatal + transient presente, sabe qual snippet causou.
- **`wp_doing_ajax()` e `wp_doing_cron()` são essenciais pra resolução de escopo "frontend"** — sem isso, AJAX requests e cron jobs (que rodam com `!is_admin()`) executariam snippets "frontend" indevidamente.

### Decisões Tomadas
- **CPT privado em vez de option array**: snippets podem crescer pra dezenas e cada um tem código grande. `wp_posts` escala melhor que option serializada. Bônus: revisions nativas, busca nativa, WP_Query funcional.
- **Status customizado `wpat-error`** em vez de meta `is_broken`: aproveita o sistema nativo de status do WP, distingue visualmente na lista, e excluir desse status da execução (`post_status = 'publish'`) é automático no `get_posts` da engine.
- **Save manual em vez de auto-save com debounce** (diferente dos outros módulos): PHP é arriscado demais pra auto-save em cada keystroke. Botão Salvar explícito + ParseError check antes de persistir.
- **Import sempre como `draft`**: segurança — usuário revisa antes de ativar snippets importados de outras fontes. Mesmo se exportou do próprio site, ativar manualmente força conferência.
- **Fail-soft em crash protection**: se `wp_update_post` falhar dentro do shutdown handler (DB já corrompido), a transient `wpat_last_crash` ainda persiste o info pra mostrar notice. Defense-in-depth.
- **Safe mode via query string ANTES de constante**: query string é o "recovery rápido" (usuário em pânico). Constante é o "recovery permanente" (admin editou wp-config.php).
- **Nonce dual**: lista usa `wpat_nonce` (geral do plugin); editor usa `wpat_snippet_edit_nonce` dedicado. `ajax_delete_snippet` aceita ambos pra cobrir delete tanto do editor quanto da linha da lista.

### Padrões Identificados
- **Sentinel transient + shutdown handler** é o padrão certo pra capturar fatal errors em código não-confiável executado server-side. Try/catch sozinho não pega E_ERROR.
- **CPTs privados (sem UI nativa) com `add_submenu_page(null, ...)`** são úteis quando o plugin quer rotas dedicadas no admin sem poluir o menu WP. Funcionam exatamente como subpáginas normais, só não aparecem.
- **Nonce dedicado por contexto** (lista vs. editor) limita o blast radius: se o nonce da lista vazar (CSRF improvável mas possível), o atacante não consegue editar conteúdo do snippet, só togglear status.

### Problemas Conhecidos / Riscos
- **eval() tem reputation problem**: justificado por capability check (`manage_options`) + safe mode + crash protection. Pra usuário admin que já tem acesso a edit_themes/edit_plugins, eval não é privilege escalation.
- **Single-site only**: não testado em multisite; `register_post_type` por network não foi configurado.
- **`validate_php_syntax` usa closure isolado**, mas `eval` ainda roda no global scope se o ParseError não for trigger. Se o código for `return; <complicado>` e o trecho de avaliação rodar — risco baixíssimo (return é a primeira instrução), mas existe.
- **Snippets podem ter side effects no save** se o ParseError check der falso negativo: variáveis globais, funções definidas no top-level, hooks registrados. Mitigação prática: o `return;` previne. Ainda, se houver classes definidas via `class Foo {}` no topo do snippet, elas seriam carregadas na validação. Considerar em revisão futura.

### Dicas para Próximas Sessões
- **Pra debugar snippet quebrado**: adicionar `?wpat_safe_mode=1` na URL admin → snippets param de rodar. Snippet com fatal já vai estar em `wpat-error` automaticamente.
- **Pra testar single-use sem rebuild**: criar snippet single-use, ativar, recarregar admin → snippet rodou, meta `_wpat_executed=1`, status virou `draft`. Pra rodar de novo, editar e salvar (reset do meta no save).
- **Se for adicionar suporte a CSS/JS no futuro**: criar campo meta `_wpat_type` (php/css/js) e bifurcar o `execute_snippet` por tipo. Estrutura atual está preparada.
- **CodeMirror pode falhar de inicializar** se outro plugin enfileira uma versão conflitante. Fallback no `snippets-edit.js` mantém textarea funcional.
```

**Step 7 — Verificação manual final:**
- Recarregar a settings page — versão exibida (footer/header) mostra 0.6.0
- Tab Snippets continua funcionando
- Desinstalar o plugin via `/wp-admin/plugins.php` (Deletar) → confirmar que `wp_posts` ficou sem `wpat_snippet`, `wp_terms` sem `wpat_snippet_tag`, options/transients limpos

---

## Resumo da implementação

| Task | Esforço estimado | Output principal |
|---|---|---|
| 1 | 10 min | Skeleton + CPT/tax/status |
| 2 | 15 min | Engine de execução |
| 3 | 15 min | Crash protection |
| 4 | 10 min | Core integration |
| 5 | 20 min | Template lista |
| 6 | 20 min | CSS |
| 7 | 20 min | Template editor |
| 8 | 25 min | JS editor (CodeMirror) |
| 9 | 30 min | AJAX CRUD básico |
| 10 | 25 min | JS lista |
| 11 | 25 min | AJAX bulk/export/import |
| 12 | 20 min | Uninstall + version + docs |

**Total estimado:** ~4h de implementação + ~1h de validação manual.

---

## Como executar este plano

Vou executar task por task, em sequência, marcando cada uma no TaskList interno. Após cada task, faço a verificação manual quando possível (não há servidor WP rodando localmente — verificações são por inspeção de código + fluxo lógico). Ao final, sigo o protocolo de versionamento (`_workflows/versione.md`) se autorizado.
