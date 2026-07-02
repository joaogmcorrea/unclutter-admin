<?php
/**
 * Módulo Snippets
 *
 * Gerenciador de snippets PHP estilo Code Snippets plugin.
 * - CPT privado wpat_snippet armazena código no post_content
 * - 4 escopos por snippet: everywhere, frontend, admin, single-use
 * - Engine executa snippets ativos em init priority 1
 * - Crash protection via register_shutdown_function + transient sentinel
 * - Safe mode via query string ?wpat_safe_mode=1 ou constante WPAT_SAFE_MODE
 * - Import/Export JSON
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WPAT_Snippets {

    const CPT          = 'wpat_snippet';
    const TAXONOMY     = 'wpat_snippet_tag';
    const STATUS_ERROR = 'wpat-error';

    const SCOPE_EVERYWHERE = 'everywhere';
    const SCOPE_FRONTEND   = 'frontend';
    const SCOPE_ADMIN      = 'admin';
    const SCOPE_SINGLE_USE = 'single-use';

    const TRANSIENT_EXECUTING  = 'wpat_executing_snippet';
    const TRANSIENT_LAST_CRASH = 'wpat_last_crash';

    const NONCE_LIST = 'wpat_nonce';

    /**
     * ID do snippet em execução no momento. Vive na instância (não em transient)
     * pra que o shutdown handler saiba qual snippet fatalou SEM writes no banco a
     * cada request. Sendo por-instância/por-processo, também elimina os falsos
     * positivos que um transient global causava entre requests concorrentes.
     */
    private $executing_snippet_id = 0;

    public function __construct() {
        // Registros — priority 0 pra rodar antes da execução (que vem em priority 1).
        add_action( 'init', [ $this, 'register_cpt' ], 0 );
        add_action( 'init', [ $this, 'register_taxonomy' ], 0 );
        add_action( 'init', [ $this, 'register_post_status' ], 0 );

        // Engine de execução de snippets ativos.
        add_action( 'init', [ $this, 'execute_active_snippets' ], 1 );

        // Crash protection: shutdown handler detecta fatal errors via transient sentinel.
        register_shutdown_function( [ $this, 'catch_fatal_in_snippet' ] );
        add_action( 'admin_notices', [ $this, 'show_crash_notice' ] );

        // Editor nativo do WP — metaboxes + save_post hook.
        add_action( 'add_meta_boxes_' . self::CPT, [ $this, 'register_metaboxes' ] );
        add_action( 'save_post_' . self::CPT, [ $this, 'save_metaboxes' ], 10, 2 );
        add_filter( 'redirect_post_location', [ $this, 'add_syntax_error_redirect_arg' ], 10, 2 );
        add_action( 'admin_notices', [ $this, 'show_syntax_error_notice' ] );
        add_filter( 'display_post_states', [ $this, 'add_error_post_state' ], 10, 2 );
        // Renomeia "Trecho" → "Descrição" no edit screen do CPT.
        add_filter( 'gettext_with_context', [ $this, 'rename_excerpt_label' ], 10, 4 );
        // Mantém nossa lista do tab Snippets como redirecionamento natural após salvar.
        add_filter( 'post_updated_messages', [ $this, 'filter_post_updated_messages' ] );

        // AJAX endpoints (save_snippet removido — agora via WP nativo).
        add_action( 'wp_ajax_wpat_delete_snippet',  [ $this, 'ajax_delete_snippet' ] );
        add_action( 'wp_ajax_wpat_toggle_snippet',  [ $this, 'ajax_toggle_snippet' ] );
        add_action( 'wp_ajax_wpat_bulk_snippets',   [ $this, 'ajax_bulk_snippets' ] );
        add_action( 'wp_ajax_wpat_export_snippets', [ $this, 'ajax_export_snippets' ] );
        add_action( 'wp_ajax_wpat_import_snippets', [ $this, 'ajax_import_snippets' ] );
    }

    // ============================================================
    // REGISTROS
    // ============================================================

    public function register_cpt() {
        register_post_type( self::CPT, [
            'public'              => false,
            'show_ui'             => true,   // editor nativo do WP renderiza edit screen
            'show_in_menu'        => false,  // escondido do menu — acesso só via nossa lista
            'show_in_admin_bar'   => false,
            'show_in_nav_menus'   => false,
            'show_in_rest'        => false,  // sem Gutenberg / REST API
            'exclude_from_search' => true,
            'has_archive'         => false,
            'rewrite'             => false,
            // SEGURANÇA: snippets executam PHP arbitrário via eval. Toda capability
            // (inclusive as do editor nativo, acessível por URL direta) é mapeada
            // para manage_options — só admins podem criar/editar/publicar/deletar.
            // Sem isto, um Author/Editor abriria post-new.php?post_type=wpat_snippet
            // e publicaria código = takeover do site.
            'capability_type'     => 'post',
            'map_meta_cap'        => true,
            'capabilities'        => [
                'edit_post'              => 'manage_options',
                'read_post'              => 'manage_options',
                'delete_post'            => 'manage_options',
                'edit_posts'             => 'manage_options',
                'edit_others_posts'      => 'manage_options',
                'delete_posts'           => 'manage_options',
                'delete_others_posts'    => 'manage_options',
                'delete_private_posts'   => 'manage_options',
                'delete_published_posts' => 'manage_options',
                'edit_private_posts'     => 'manage_options',
                'edit_published_posts'   => 'manage_options',
                'publish_posts'          => 'manage_options',
                'read_private_posts'     => 'manage_options',
                'create_posts'           => 'manage_options',
            ],
            // 'editor' removido — usamos metabox custom com CodeMirror.
            'supports'            => [ 'title', 'excerpt', 'revisions', 'custom-fields' ],
            'labels'              => [
                'name'               => __( 'Snippets', 'wp-admin-toolkit' ),
                'singular_name'      => __( 'Snippet', 'wp-admin-toolkit' ),
                'add_new'            => __( 'Adicionar Snippet', 'wp-admin-toolkit' ),
                'add_new_item'       => __( 'Adicionar Novo Snippet', 'wp-admin-toolkit' ),
                'edit_item'          => __( 'Editar Snippet', 'wp-admin-toolkit' ),
                'new_item'           => __( 'Novo Snippet', 'wp-admin-toolkit' ),
                'view_item'          => __( 'Ver Snippet', 'wp-admin-toolkit' ),
                'search_items'       => __( 'Buscar Snippets', 'wp-admin-toolkit' ),
                'not_found'          => __( 'Nenhum snippet encontrado.', 'wp-admin-toolkit' ),
                'not_found_in_trash' => __( 'Nenhum snippet na lixeira.', 'wp-admin-toolkit' ),
            ],
        ] );
    }

    public function register_taxonomy() {
        register_taxonomy( self::TAXONOMY, self::CPT, [
            'public'            => false,
            'show_ui'           => true,   // metabox de tags aparece no edit screen do CPT
            'show_admin_column' => false,
            'show_in_menu'      => false,
            'show_in_rest'      => false,
            'hierarchical'      => false,
            'rewrite'           => false,
            'labels'            => [
                'name'          => __( 'Tags', 'wp-admin-toolkit' ),
                'singular_name' => __( 'Tag', 'wp-admin-toolkit' ),
                'add_new_item'  => __( 'Adicionar nova tag', 'wp-admin-toolkit' ),
                'search_items'  => __( 'Buscar tags', 'wp-admin-toolkit' ),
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

    // ============================================================
    // ENGINE DE EXECUÇÃO
    // ============================================================

    public function execute_active_snippets() {
        if ( $this->is_safe_mode() ) {
            return;
        }

        $snippets = get_posts( [
            'post_type'      => self::CPT,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
            'no_found_rows'  => true,
        ] );

        if ( empty( $snippets ) ) {
            return;
        }

        // Ordena por prioridade (meta) com fallback 10. Prioridade 0 é válida
        // (roda antes) — só cai pro default quando a meta nunca foi setada.
        usort( $snippets, function( $a, $b ) {
            $pa = $this->get_priority( $a->ID );
            $pb = $this->get_priority( $b->ID );
            if ( $pa === $pb ) {
                return strcmp( $a->post_title, $b->post_title );
            }
            return $pa - $pb;
        } );

        foreach ( $snippets as $snippet ) {
            $scope = get_post_meta( $snippet->ID, '_wpat_scope', true ) ?: self::SCOPE_EVERYWHERE;

            if ( ! $this->should_run_in_current_request( $scope, $snippet ) ) {
                continue;
            }

            $this->execute_snippet( $snippet );

            // Single-use: marca como executado e desativa.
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

    /**
     * Retorna a prioridade do snippet. Distingue "meta ausente" (default 10) de
     * "meta = 0" (válida) — get_post_meta retorna '' quando a chave não existe.
     */
    private function get_priority( $snippet_id ) {
        $meta = get_post_meta( $snippet_id, '_wpat_priority', true );
        return ( $meta === '' ) ? 10 : (int) $meta;
    }

    private function execute_snippet( WP_Post $snippet ) {
        if ( empty( $snippet->post_content ) ) {
            return;
        }

        // Sentinel na instância (não em transient) — o shutdown handler lê $this
        // porque register_shutdown_function segura a referência ao objeto.
        $this->executing_snippet_id = (int) $snippet->ID;

        try {
            eval( $snippet->post_content ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
        } catch ( \Throwable $e ) {
            $this->record_error_and_deactivate( $snippet->ID, $e->getMessage() );
        }

        $this->executing_snippet_id = 0;
    }

    private function record_error_and_deactivate( $snippet_id, $message ) {
        update_post_meta( $snippet_id, '_wpat_last_error', $message );
        wp_update_post( [ 'ID' => $snippet_id, 'post_status' => self::STATUS_ERROR ] );
    }

    private function is_safe_mode() {
        // Freio de mão permanente via constante em wp-config.php.
        if ( defined( 'WPAT_SAFE_MODE' ) && WPAT_SAFE_MODE ) {
            return true;
        }
        // Recovery rápido via query string — restrito a admins pra que um visitante
        // anônimo não desligue snippets (que podem implementar bloqueios/redirects).
        // No init os cookies de auth já foram parseados, então current_user_can vale.
        if ( isset( $_GET['wpat_safe_mode'] ) && $_GET['wpat_safe_mode'] === '1' && current_user_can( 'manage_options' ) ) {
            return true;
        }
        return false;
    }

    // ============================================================
    // CRASH PROTECTION
    // ============================================================

    public function catch_fatal_in_snippet() {
        $error = error_get_last();
        if ( ! $error ) {
            return;
        }

        $fatal_types = [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ];
        if ( ! in_array( $error['type'], $fatal_types, true ) ) {
            return;
        }

        // Sentinel na instância: só há snippet em execução se o fatal ocorreu
        // dentro do nosso eval() deste request.
        $executing_id = $this->executing_snippet_id;
        if ( ! $executing_id ) {
            return;
        }

        // Confirmação extra: o fatal precisa ter vindo de código eval'd (o frame
        // carrega o marcador "eval()'d code"). Evita culpar o snippet por um fatal
        // que aconteceu em outro lugar do mesmo request.
        if ( isset( $error['file'] ) && strpos( $error['file'], "eval()'d code" ) === false ) {
            return;
        }

        // Persiste o crash pra próxima request admin mostrar notice.
        set_transient( self::TRANSIENT_LAST_CRASH, [
            'snippet_id' => (int) $executing_id,
            'message'    => $error['message'],
            'file'       => $error['file'],
            'line'       => $error['line'],
        ], HOUR_IN_SECONDS );

        // Tenta desativar — pode falhar se DB já estiver corrompido.
        $this->record_error_and_deactivate( $executing_id, $error['message'] );
        $this->executing_snippet_id = 0;
    }

    public function show_crash_notice() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $crash = get_transient( self::TRANSIENT_LAST_CRASH );
        if ( ! $crash ) {
            return;
        }

        $snippet  = get_post( $crash['snippet_id'] );
        $title    = $snippet ? esc_html( $snippet->post_title ) : sprintf( '#%d', (int) $crash['snippet_id'] );
        // Editor nativo do WP (a subpágina hidden foi removida na v0.7.0).
        $edit_url = get_edit_post_link( (int) $crash['snippet_id'], 'raw' );
        if ( ! $edit_url ) {
            $edit_url = admin_url( sprintf( 'post.php?post=%d&action=edit', (int) $crash['snippet_id'] ) );
        }

        echo '<div class="notice notice-error is-dismissible"><p>';
        printf(
            /* translators: 1: snippet title, 2: error message, 3: opening anchor, 4: closing anchor */
            esc_html__( '⚠️ O snippet "%1$s" causou um fatal error e foi desativado automaticamente. Erro: %2$s. %3$sEditar snippet%4$s', 'wp-admin-toolkit' ),
            $title,
            '<code>' . esc_html( $crash['message'] ) . '</code>',
            '<a href="' . esc_url( $edit_url ) . '">',
            '</a>'
        );
        echo '</p></div>';

        delete_transient( self::TRANSIENT_LAST_CRASH );
    }

    // ============================================================
    // AJAX — HELPERS
    // ============================================================

    /**
     * Verifica nonce da lista + capability. Encerra com wp_send_json_error em falha.
     * (Save de snippet não usa mais AJAX — é via WP nativo + save_post hook.)
     */
    private function verify_request() {
        if ( ! check_ajax_referer( self::NONCE_LIST, 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'Nonce inválido.', 'wp-admin-toolkit' ) ], 403 );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'Sem permissão.', 'wp-admin-toolkit' ) ], 403 );
        }
    }

    /**
     * Valida sintaxe PHP do snippet sem executar E sem declarar nada.
     *
     * IMPORTANTE: NÃO usar eval('return; ...') — o PHP faz early-binding de
     * declarações top-level (function/class) ANTES do return, então validar um
     * snippet que declara uma função já ativa causava "Cannot redeclare" — um
     * fatal NÃO capturável por try/catch (WSOD ao salvar). token_get_all com
     * TOKEN_PARSE roda só o parser: detecta ParseError sem declarar nem executar.
     *
     * Retorna true se OK, ou a mensagem de erro (string) se sintaxe inválida.
     */
    private function validate_php_syntax( $code ) {
        try {
            token_get_all( '<?php ' . $code, TOKEN_PARSE );
            return true;
        } catch ( \ParseError $e ) {
            return $e->getMessage();
        } catch ( \Throwable $e ) {
            // Qualquer outro erro de tokenização — não é erro de sintaxe do usuário.
            return true;
        }
    }

    // ============================================================
    // EDITOR NATIVO WP — METABOXES + SAVE_POST HOOK
    // ============================================================

    /**
     * Registra todas as metaboxes da edit screen do CPT.
     * Hook: add_meta_boxes_wpat_snippet
     */
    public function register_metaboxes() {
        add_meta_box(
            'wpat_snippet_code',
            __( 'Código PHP', 'wp-admin-toolkit' ),
            [ $this, 'render_code_metabox' ],
            self::CPT,
            'normal',
            'high'
        );

        add_meta_box(
            'wpat_snippet_config',
            __( 'Configuração', 'wp-admin-toolkit' ),
            [ $this, 'render_config_metabox' ],
            self::CPT,
            'side',
            'default'
        );

        // Metabox de erro: só registra se snippet está em status wpat-error.
        global $post;
        if ( $post && $post->post_status === self::STATUS_ERROR ) {
            add_meta_box(
                'wpat_snippet_error',
                __( '⚠️ Erro de Execução', 'wp-admin-toolkit' ),
                [ $this, 'render_error_metabox' ],
                self::CPT,
                'side',
                'high'
            );
        }
    }

    public function render_code_metabox( $post ) {
        wp_nonce_field( 'wpat_snippet_metaboxes', 'wpat_snippet_metaboxes_nonce' );
        $code = $post->post_content;
        ?>
        <div class="wpat-code-metabox">
            <textarea name="wpat_snippet_code" id="wpat_snippet_code" rows="20" style="width:100%; font-family: Consolas, Monaco, monospace; font-size: 13px;"><?php echo esc_textarea( $code ); ?></textarea>
            <p class="description"><?php esc_html_e( 'Não inclua a tag <?php — o código é executado dentro de eval. O snippet roda no momento configurado pelo escopo (ver ao lado).', 'wp-admin-toolkit' ); ?></p>
        </div>
        <?php
    }

    public function render_config_metabox( $post ) {
        $scope    = get_post_meta( $post->ID, '_wpat_scope', true ) ?: self::SCOPE_EVERYWHERE;
        $priority = $this->get_priority( $post->ID );
        ?>
        <div class="wpat-config-metabox">
            <p><strong><?php esc_html_e( 'Escopo de execução', 'wp-admin-toolkit' ); ?></strong></p>
            <p>
                <label>
                    <input type="radio" name="wpat_snippet_scope" value="everywhere" <?php checked( $scope, 'everywhere' ); ?> />
                    <?php esc_html_e( 'Em todo lugar', 'wp-admin-toolkit' ); ?>
                </label>
            </p>
            <p>
                <label>
                    <input type="radio" name="wpat_snippet_scope" value="frontend" <?php checked( $scope, 'frontend' ); ?> />
                    <?php esc_html_e( 'Apenas frontend', 'wp-admin-toolkit' ); ?>
                </label>
            </p>
            <p>
                <label>
                    <input type="radio" name="wpat_snippet_scope" value="admin" <?php checked( $scope, 'admin' ); ?> />
                    <?php esc_html_e( 'Apenas admin', 'wp-admin-toolkit' ); ?>
                </label>
            </p>
            <p>
                <label>
                    <input type="radio" name="wpat_snippet_scope" value="single-use" <?php checked( $scope, 'single-use' ); ?> />
                    <?php esc_html_e( 'Executar uma única vez', 'wp-admin-toolkit' ); ?>
                </label>
            </p>

            <p style="margin-top: 16px;"><strong><?php esc_html_e( 'Prioridade', 'wp-admin-toolkit' ); ?></strong></p>
            <p>
                <input type="number" name="wpat_snippet_priority" value="<?php echo esc_attr( $priority ); ?>" min="0" max="999" style="width: 80px;" />
                <span class="description"><?php esc_html_e( '(default 10)', 'wp-admin-toolkit' ); ?></span>
            </p>
        </div>
        <?php
    }

    public function render_error_metabox( $post ) {
        $last_error = get_post_meta( $post->ID, '_wpat_last_error', true );
        ?>
        <div class="wpat-error-metabox">
            <p><strong><?php esc_html_e( 'Este snippet foi desativado automaticamente:', 'wp-admin-toolkit' ); ?></strong></p>
            <p><code style="display:block; background:#fff; padding:8px; border:1px solid #f5c2c7; color:#842029; word-break:break-word;"><?php echo esc_html( $last_error ); ?></code></p>
            <p class="description"><?php esc_html_e( 'Corrija o código e clique em Atualizar — religar limpa o erro automaticamente.', 'wp-admin-toolkit' ); ?></p>
        </div>
        <?php
    }

    /**
     * Hook save_post_wpat_snippet — salva o código (post_content) e metas.
     */
    public function save_metaboxes( $post_id, $post ) {
        // Guards padrão do WP.
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( wp_is_post_revision( $post_id ) ) return;
        if ( wp_is_post_autosave( $post_id ) ) return;
        // Segurança dupla: cap do post (já mapeada pra manage_options no CPT) +
        // checagem explícita de manage_options.
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;
        if ( ! current_user_can( 'manage_options' ) ) return;
        if ( empty( $_POST['wpat_snippet_metaboxes_nonce'] ) ) return;
        if ( ! wp_verify_nonce( $_POST['wpat_snippet_metaboxes_nonce'], 'wpat_snippet_metaboxes' ) ) return;

        // O nonce é global ao CPT: quando o engine faz wp_update_post noutro
        // snippet DURANTE este request (demoção de single-use, auto-desativação),
        // o save_post re-entraria aqui com o $_POST do post que o usuário editou,
        // clobberando o outro snippet. Só processa o post que o form realmente
        // submeteu.
        if ( (int) ( $_POST['post_ID'] ?? 0 ) !== (int) $post_id ) return;

        // 1. Código da nossa metabox (substitui o que WP gravou em post_content).
        $code = isset( $_POST['wpat_snippet_code'] ) ? wp_unslash( $_POST['wpat_snippet_code'] ) : '';

        // 2. Valida sintaxe.
        $syntax_check = $this->validate_php_syntax( $code );

        // Re-update do post — sempre persiste o code; se erro, força draft.
        remove_action( 'save_post_' . self::CPT, [ $this, 'save_metaboxes' ], 10 );

        $update = [
            'ID'           => $post_id,
            // wp_update_post faz wp_unslash internamente antes de gravar; re-slash
            // pra não comer as barras invertidas do código (regex, \n, namespaces).
            'post_content' => wp_slash( $code ),
        ];

        if ( $syntax_check !== true ) {
            $update['post_status'] = 'draft';
            set_transient( 'wpat_syntax_error_' . $post_id, $syntax_check, 60 );
        }

        wp_update_post( $update );
        add_action( 'save_post_' . self::CPT, [ $this, 'save_metaboxes' ], 10, 2 );

        // 3. Metas (escopo, prioridade).
        $valid_scopes = [
            self::SCOPE_EVERYWHERE,
            self::SCOPE_FRONTEND,
            self::SCOPE_ADMIN,
            self::SCOPE_SINGLE_USE,
        ];
        $scope = isset( $_POST['wpat_snippet_scope'] ) && in_array( $_POST['wpat_snippet_scope'], $valid_scopes, true )
            ? $_POST['wpat_snippet_scope']
            : self::SCOPE_EVERYWHERE;
        update_post_meta( $post_id, '_wpat_scope', $scope );

        $priority = isset( $_POST['wpat_snippet_priority'] ) ? (int) $_POST['wpat_snippet_priority'] : 10;
        update_post_meta( $post_id, '_wpat_priority', max( 0, min( 999, $priority ) ) );

        // 4. Se o user salvou com status publish E sintaxe OK, limpa erro anterior (religou).
        $final_post = get_post( $post_id );
        if ( $final_post && $final_post->post_status === 'publish' && $syntax_check === true ) {
            delete_post_meta( $post_id, '_wpat_last_error' );
        }

        // 5. Reset single-use executed flag (snippet foi reeditado).
        if ( $scope === self::SCOPE_SINGLE_USE ) {
            delete_post_meta( $post_id, '_wpat_executed' );
        }
    }

    /**
     * Injeta query var no redirect pós-save quando houve erro de sintaxe.
     */
    public function add_syntax_error_redirect_arg( $location, $post_id ) {
        if ( get_transient( 'wpat_syntax_error_' . $post_id ) ) {
            $location = add_query_arg( 'wpat_syntax_error', '1', $location );
        }
        return $location;
    }

    /**
     * Mostra notice no edit screen quando snippet foi salvo com erro de sintaxe.
     */
    public function show_syntax_error_notice() {
        if ( empty( $_GET['wpat_syntax_error'] ) ) return;

        $screen = get_current_screen();
        if ( ! $screen || $screen->post_type !== self::CPT ) return;

        global $post;
        $post_id = $post ? $post->ID : 0;
        if ( ! $post_id ) return;

        $error = get_transient( 'wpat_syntax_error_' . $post_id );
        if ( ! $error ) return;

        echo '<div class="notice notice-error is-dismissible"><p><strong>'
           . esc_html__( 'Erro de sintaxe PHP — snippet salvo como rascunho:', 'wp-admin-toolkit' )
           . '</strong> <code>' . esc_html( $error ) . '</code></p></div>';

        delete_transient( 'wpat_syntax_error_' . $post_id );
    }

    /**
     * Adiciona estado "Erro" na coluna de status (se algum dia usarmos a list table nativa do WP).
     */
    public function add_error_post_state( $post_states, $post ) {
        if ( $post && $post->post_type === self::CPT && $post->post_status === self::STATUS_ERROR ) {
            $post_states['wpat_error'] = __( 'Erro', 'wp-admin-toolkit' );
        }
        return $post_states;
    }

    /**
     * Renomeia o label "Trecho" pra "Descrição" no edit screen do CPT.
     */
    public function rename_excerpt_label( $translation, $text, $context, $domain ) {
        if ( $domain !== 'default' ) return $translation;
        if ( ! is_admin() ) return $translation;

        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || $screen->post_type !== self::CPT ) return $translation;

        if ( $text === 'Excerpt' ) {
            return __( 'Descrição', 'wp-admin-toolkit' );
        }
        return $translation;
    }

    /**
     * Customiza as mensagens "Post updated/published" pra dizer "Snippet".
     */
    public function filter_post_updated_messages( $messages ) {
        $messages[ self::CPT ] = [
            0  => '',
            1  => __( 'Snippet atualizado.', 'wp-admin-toolkit' ),
            2  => __( 'Campo atualizado.', 'wp-admin-toolkit' ),
            3  => __( 'Campo deletado.', 'wp-admin-toolkit' ),
            4  => __( 'Snippet atualizado.', 'wp-admin-toolkit' ),
            5  => __( 'Snippet restaurado.', 'wp-admin-toolkit' ),
            6  => __( 'Snippet publicado (ativo).', 'wp-admin-toolkit' ),
            7  => __( 'Snippet salvo.', 'wp-admin-toolkit' ),
            8  => __( 'Snippet enviado.', 'wp-admin-toolkit' ),
            9  => __( 'Snippet agendado.', 'wp-admin-toolkit' ),
            10 => __( 'Rascunho do snippet atualizado.', 'wp-admin-toolkit' ),
        ];
        return $messages;
    }

    // ============================================================
    // AJAX — DELETE / TOGGLE
    // ============================================================

    public function ajax_delete_snippet() {
        // Delete vem da lixeira inline da lista — nonce geral do plugin.
        // (O nonce do editor foi removido na v0.7.0 junto com o save via AJAX.)
        $this->verify_request();

        $id   = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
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
        // Toggle inline vem da lista — usa nonce geral.
        if ( ! check_ajax_referer( self::NONCE_LIST, 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'Nonce inválido.', 'wp-admin-toolkit' ) ], 403 );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'Sem permissão.', 'wp-admin-toolkit' ) ], 403 );
        }

        $id   = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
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

    // ============================================================
    // AJAX — BULK / EXPORT / IMPORT
    // ============================================================

    public function ajax_bulk_snippets() {
        $this->verify_request();

        $bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_key( $_POST['bulk_action'] ) : '';
        $ids         = ( isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) )
            ? array_map( 'intval', $_POST['ids'] )
            : [];

        if ( empty( $ids ) ) {
            wp_send_json_error( [ 'message' => __( 'Nenhum snippet selecionado.', 'wp-admin-toolkit' ) ] );
        }

        $valid_actions = [ 'activate', 'deactivate', 'delete' ];
        if ( ! in_array( $bulk_action, $valid_actions, true ) ) {
            wp_send_json_error( [ 'message' => __( 'Ação inválida.', 'wp-admin-toolkit' ) ] );
        }

        foreach ( $ids as $snippet_id ) {
            $post = get_post( $snippet_id );
            if ( ! $post || $post->post_type !== self::CPT ) {
                continue;
            }

            switch ( $bulk_action ) {
                case 'activate':
                    wp_update_post( [ 'ID' => $snippet_id, 'post_status' => 'publish' ] );
                    delete_post_meta( $snippet_id, '_wpat_last_error' );
                    break;
                case 'deactivate':
                    wp_update_post( [ 'ID' => $snippet_id, 'post_status' => 'draft' ] );
                    break;
                case 'delete':
                    wp_delete_post( $snippet_id, true );
                    break;
            }
        }

        wp_send_json_success();
    }

    public function ajax_export_snippets() {
        // Export é form POST normal (envia arquivo) — não JSON response.
        if ( ! check_ajax_referer( self::NONCE_LIST, 'nonce', false ) ) {
            wp_die( esc_html__( 'Nonce inválido.', 'wp-admin-toolkit' ), 403 );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Sem permissão.', 'wp-admin-toolkit' ), 403 );
        }

        $ids = ( isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) )
            ? array_map( 'intval', $_POST['ids'] )
            : [];

        $args = [
            'post_type'      => self::CPT,
            'post_status'    => [ 'publish', 'draft', self::STATUS_ERROR ],
            'posts_per_page' => -1,
        ];
        if ( ! empty( $ids ) ) {
            $args['post__in'] = $ids;
            $args['orderby']  = 'post__in';
        } else {
            $args['orderby'] = 'title';
            $args['order']   = 'ASC';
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
                'scope'       => get_post_meta( $s->ID, '_wpat_scope', true ) ?: self::SCOPE_EVERYWHERE,
                'active'      => ( $s->post_status === 'publish' ),
                'tags'        => is_wp_error( $tags ) ? [] : $tags,
                'priority'    => $this->get_priority( $s->ID ),
            ];
        }

        $json     = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        $filename = 'wpat-snippets-' . gmdate( 'Y-m-d' ) . '.json';

        nocache_headers();
        header( 'Content-Type: application/json; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
        header( 'Content-Length: ' . strlen( $json ) );
        echo $json;
        exit;
    }

    public function ajax_import_snippets() {
        if ( ! check_ajax_referer( self::NONCE_LIST, 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'Nonce inválido.', 'wp-admin-toolkit' ) ], 403 );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'Sem permissão.', 'wp-admin-toolkit' ) ], 403 );
        }

        if ( empty( $_FILES['snippets_file']['tmp_name'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Nenhum arquivo enviado.', 'wp-admin-toolkit' ) ] );
        }

        if ( ! empty( $_FILES['snippets_file']['error'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Erro no upload do arquivo.', 'wp-admin-toolkit' ) ] );
        }

        $tmp_name = $_FILES['snippets_file']['tmp_name'];
        if ( ! is_uploaded_file( $tmp_name ) ) {
            wp_send_json_error( [ 'message' => __( 'Arquivo inválido.', 'wp-admin-toolkit' ) ] );
        }

        // Cap de tamanho — o JSON de export é pequeno; recusa arquivos absurdos
        // antes de carregar tudo na memória.
        if ( filesize( $tmp_name ) > 5 * MB_IN_BYTES ) {
            wp_send_json_error( [ 'message' => __( 'Arquivo muito grande (máx. 5 MB).', 'wp-admin-toolkit' ) ] );
        }

        $contents = file_get_contents( $tmp_name );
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

        $imported     = 0;
        $errors       = 0;
        $valid_scopes = [
            self::SCOPE_EVERYWHERE,
            self::SCOPE_FRONTEND,
            self::SCOPE_ADMIN,
            self::SCOPE_SINGLE_USE,
        ];

        foreach ( $data['snippets'] as $entry ) {
            if ( ! is_array( $entry ) || empty( $entry['code'] ) || empty( $entry['title'] ) ) {
                $errors++;
                continue;
            }

            $title       = sanitize_text_field( $entry['title'] );
            $code        = (string) $entry['code'];
            $description = isset( $entry['description'] ) ? sanitize_textarea_field( $entry['description'] ) : '';
            $scope       = ( isset( $entry['scope'] ) && in_array( $entry['scope'], $valid_scopes, true ) )
                ? $entry['scope']
                : self::SCOPE_EVERYWHERE;
            $priority    = isset( $entry['priority'] ) ? (int) $entry['priority'] : 10;
            $tags        = ( isset( $entry['tags'] ) && is_array( $entry['tags'] ) )
                ? array_map( 'sanitize_text_field', $entry['tags'] )
                : [];

            // Renomeia se já existir um snippet com o mesmo título.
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
                'post_status'  => 'draft', // import sempre como draft (revisar antes de ativar)
                'post_title'   => wp_slash( $title ),
                // Re-slash: wp_insert_post faz unslash antes de gravar; sem isto as
                // barras invertidas do código seriam comidas num roundtrip export→import.
                'post_content' => wp_slash( $code ),
                'post_excerpt' => wp_slash( $description ),
            ], true );

            if ( is_wp_error( $post_id ) ) {
                $errors++;
                continue;
            }

            update_post_meta( $post_id, '_wpat_scope', $scope );
            update_post_meta( $post_id, '_wpat_priority', max( 0, min( 999, $priority ) ) );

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
            'imported' => $imported,
            'errors'   => $errors,
        ] );
    }
}
