<?php
/**
 * Módulo Snippets
 *
 * Gerenciador de snippets PHP, CSS e JS estilo Code Snippets plugin.
 * - CPT privado wpat_snippet armazena código no post_content
 * - Tipo por snippet na meta _wpat_type: php | css | js (meta ausente = php,
 *   então snippets antigos continuam funcionando sem migração)
 * - 4 escopos por snippet: everywhere, frontend, admin, single-use (single-use só PHP)
 * - Engine em init priority 1: PHP roda via eval; CSS/JS entram numa fila e são
 *   impressos em <style> (wp_head/admin_head) e <script> (wp_footer/admin_footer)
 * - Crash protection via register_shutdown_function + sentinel de instância (só PHP)
 * - Single-use protegido por trava atômica no options table (wpat_su_lock_<id>)
 * - Safe mode via ?wpat_safe_mode=1 (vale 15 min para aquele admin; =0 sai) ou
 *   constante WPAT_SAFE_MODE (desliga PHP, CSS e JS)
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

    // Tipos de snippet (meta _wpat_type). Meta ausente = TYPE_PHP.
    const TYPE_PHP = 'php';
    const TYPE_CSS = 'css';
    const TYPE_JS  = 'js';

    // Trava do single-use: option wpat_su_lock_<id> com o time() da aquisição.
    // Trava mais velha que LOCK_TTL segundos é considerada órfã (request morreu
    // sem liberar) e pode ser roubada.
    const LOCK_OPTION_PREFIX = 'wpat_su_lock_';
    const LOCK_TTL           = 60;

    // Prioridade dos hooks de impressão de CSS/JS. Tarde de propósito: o CSS sai
    // depois do wp_print_styles (8) pra ganhar na cascata dos estilos do tema, e o
    // JS sai depois do wp_print_footer_scripts (20) pra que libs enfileiradas no
    // rodapé (ex.: jQuery de alguns temas) já existam quando o snippet rodar.
    const OUTPUT_PRIORITY = 99;

    /**
     * ID do snippet em execução no momento. Vive na instância (não em transient)
     * pra que o shutdown handler saiba qual snippet fatalou SEM writes no banco a
     * cada request. Sendo por-instância/por-processo, também elimina os falsos
     * positivos que um transient global causava entre requests concorrentes.
     */
    private $executing_snippet_id = 0;

    /**
     * ID do single-use que está com a trava neste momento. O finally do
     * execute_single_use() NÃO roda quando o eval dá fatal ou chama exit/die —
     * o shutdown handler usa este ID pra liberar a trava nesses casos.
     */
    private $single_use_lock_id = 0;

    /**
     * Fila de snippets CSS/JS que valem para este request, montada no init e
     * impressa nos hooks de head/footer. Formato: [ 'css' => [ id => code ], 'js' => [...] ].
     * Ordem de inserção = ordem de prioridade (o engine já ordena antes de enfileirar).
     */
    private $output_queue = [
        self::TYPE_CSS => [],
        self::TYPE_JS  => [],
    ];

    // Modo seguro "grudado" por usuário: ?wpat_safe_mode=1 vale por SAFE_MODE_TTL
    // para os requests desse admin (inclusive o AJAX da lista), não só para um request.
    const SAFE_MODE_TRANSIENT_PREFIX = 'wpat_safe_mode_';
    const SAFE_MODE_TTL              = 900; // 15 min

    /** Cache do is_safe_mode() no request (null = ainda não calculado). */
    private $safe_mode = null;

    public function __construct() {
        // Registros — priority 0 pra rodar antes da execução (que vem em priority 1).
        add_action( 'init', [ $this, 'register_cpt' ], 0 );
        add_action( 'init', [ $this, 'register_taxonomy' ], 0 );
        add_action( 'init', [ $this, 'register_post_status' ], 0 );

        // Engine de execução de snippets ativos.
        add_action( 'init', [ $this, 'execute_active_snippets' ], 1 );

        // Crash protection: shutdown handler detecta fatal errors via transient sentinel.
        register_shutdown_function( [ $this, 'catch_fatal_in_snippet' ] );
        // Avisos (crash, sintaxe, modo seguro) registrados no admin_init @PHP_INT_MAX:
        // o "Ocultar Admin Notices" (Utilities) faz remove_all_actions('admin_notices')
        // no admin_init @999 e levaria junto o aviso de que um snippet foi desativado.
        add_action( 'admin_init', [ $this, 'register_admin_notices' ], PHP_INT_MAX );

        // Editor nativo do WP — metaboxes + save_post hook.
        add_action( 'add_meta_boxes_' . self::CPT, [ $this, 'register_metaboxes' ] );
        add_action( 'save_post_' . self::CPT, [ $this, 'save_metaboxes' ], 10, 2 );
        add_filter( 'redirect_post_location', [ $this, 'add_syntax_error_redirect_arg' ], 10, 2 );
        add_filter( 'display_post_states', [ $this, 'add_error_post_state' ], 10, 2 );
        // Renomeia "Trecho" → "Descrição" no edit screen do CPT.
        add_filter( 'gettext_with_context', [ $this, 'rename_excerpt_label' ], 10, 4 );
        // Mantém nossa lista do tab Snippets como redirecionamento natural após salvar.
        add_filter( 'post_updated_messages', [ $this, 'filter_post_updated_messages' ] );

        // Restringir Acesso ao Plugin (Utilities) também vale pras telas nativas do
        // CPT — elas são acessíveis por URL direta mesmo com show_in_menu = false.
        // load-* roda no admin.php ANTES de post.php/edit.php processarem qualquer
        // ação, então cobre tanto abrir a tela quanto o POST de salvar/lixeira.
        // (Só registra o hook aqui; a checagem em si acontece em tempo de request.)
        add_action( 'load-post.php',     [ $this, 'guard_native_screens' ] );
        add_action( 'load-post-new.php', [ $this, 'guard_native_screens' ] );
        add_action( 'load-edit.php',     [ $this, 'guard_native_screens' ] );
        // Revisões: sem isto um admin restrito ainda conseguiria restaurar uma
        // revisão antiga de um snippet (= trocar o código que roda).
        add_action( 'load-revision.php', [ $this, 'guard_native_screens' ] );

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
            //
            // ATENÇÃO: os meta caps (edit_post/read_post/delete_post) NÃO podem ser
            // mapeados para um cap primitivo como manage_options. O WP registra cada
            // meta cap custom em $post_type_meta_caps; mapear para manage_options faz
            // TODO current_user_can('manage_options') do site virar delete_post sem
            // post → do_not_allow (admin perde Configurações e a página do plugin).
            // Por isso capability_type próprio: os meta caps viram edit_wpat_snippet /
            // read_wpat_snippet / delete_wpat_snippet (nomes únicos) e o map_meta_cap
            // os resolve para os caps primitivos abaixo, todos = manage_options.
            'capability_type'     => [ 'wpat_snippet', 'wpat_snippets' ],
            'map_meta_cap'        => true,
            'capabilities'        => [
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
                'name'               => __( 'Snippets', 'unclutter-admin' ),
                'singular_name'      => __( 'Snippet', 'unclutter-admin' ),
                'add_new'            => __( 'Adicionar Snippet', 'unclutter-admin' ),
                'add_new_item'       => __( 'Adicionar Novo Snippet', 'unclutter-admin' ),
                'edit_item'          => __( 'Editar Snippet', 'unclutter-admin' ),
                'new_item'           => __( 'Novo Snippet', 'unclutter-admin' ),
                'view_item'          => __( 'Ver Snippet', 'unclutter-admin' ),
                'search_items'       => __( 'Buscar Snippets', 'unclutter-admin' ),
                'not_found'          => __( 'Nenhum snippet encontrado.', 'unclutter-admin' ),
                'not_found_in_trash' => __( 'Nenhum snippet na lixeira.', 'unclutter-admin' ),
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
                'name'          => __( 'Tags', 'unclutter-admin' ),
                'singular_name' => __( 'Tag', 'unclutter-admin' ),
                'add_new_item'  => __( 'Adicionar nova tag', 'unclutter-admin' ),
                'search_items'  => __( 'Buscar tags', 'unclutter-admin' ),
            ],
        ] );
    }

    public function register_post_status() {
        register_post_status( self::STATUS_ERROR, [
            'label'                     => _x( 'Erro', 'snippet status', 'unclutter-admin' ),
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
            $type  = self::get_snippet_type( $snippet->ID );
            $scope = get_post_meta( $snippet->ID, '_wpat_scope', true ) ?: self::SCOPE_EVERYWHERE;

            // CSS/JS não executam nada no servidor: só entram na fila de impressão.
            // Por isso ficam fora do eval, da validação de sintaxe e do fluxo de
            // crash/wpat-error (que existem por causa do eval).
            if ( $type !== self::TYPE_PHP ) {
                $this->queue_output_snippet( $snippet, $type, $scope );
                continue;
            }

            if ( ! $this->should_run_in_current_request( $scope, $snippet ) ) {
                continue;
            }

            if ( $scope === self::SCOPE_SINGLE_USE ) {
                $this->execute_single_use( $snippet );
                continue;
            }

            $this->execute_snippet( $snippet );
        }

        $this->register_output_hooks();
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
                // Só num request de tela do admin aberto por um admin: is_admin() também
                // é true no admin-ajax.php (anônimo inclusive) e o snippet rodaria com
                // um visitante/assinante como usuário atual.
                if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'manage_options' ) ) {
                    return false;
                }
                $executed = get_post_meta( $snippet->ID, '_wpat_executed', true );
                return empty( $executed );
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

    /**
     * Executa um snippet PHP via eval.
     *
     * Retorna false quando o snippet lançou \Throwable (já gravado como
     * wpat-error), true caso contrário — o single-use usa isso pra não
     * sobrescrever o status wpat-error com draft.
     */
    private function execute_snippet( WP_Post $snippet ) {
        if ( empty( $snippet->post_content ) ) {
            return true;
        }

        // Sentinel na instância (não em transient) — o shutdown handler lê $this
        // porque register_shutdown_function segura a referência ao objeto.
        $this->executing_snippet_id = (int) $snippet->ID;

        $ok = true;
        try {
            eval( $snippet->post_content ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
        } catch ( \Throwable $e ) {
            $this->record_error_and_deactivate( $snippet->ID, $e->getMessage() );
            $ok = false;
        }

        $this->executing_snippet_id = 0;
        return $ok;
    }

    // ============================================================
    // SINGLE-USE — TRAVA CONTRA EXECUÇÃO DUPLA
    // ============================================================

    /**
     * Executa um snippet single-use no máximo uma vez, mesmo com requests admin
     * concorrentes.
     *
     * Sem a trava, dois requests simultâneos passavam ambos pelo check de
     * _wpat_executed (lido do cache, antes de qualquer um gravar) e rodavam o
     * snippet duas vezes. Fluxo:
     *   1. Trava atômica (INSERT IGNORE no options) — quem perde a corrida sai.
     *   2. Com a trava, relê _wpat_executed direto do banco (sem object cache):
     *      o outro request pode ter terminado entre o check barato e a trava.
     *   3. Marca executado ANTES do eval — se o eval der fatal/exit, o snippet não
     *      volta a rodar a cada request admin.
     *   4. Executa e rebaixa pra draft (como sempre foi), exceto se o snippet
     *      lançou erro: aí mantém wpat-error pra o usuário ver o que houve.
     *   5. Libera a trava no finally (e no shutdown handler, pra fatal/exit).
     */
    private function execute_single_use( WP_Post $snippet ) {
        $snippet_id = (int) $snippet->ID;

        if ( ! $this->acquire_single_use_lock( $snippet_id ) ) {
            return; // outro request está executando este snippet agora
        }
        $this->single_use_lock_id = $snippet_id;

        try {
            wp_cache_delete( $snippet_id, 'post_meta' );
            if ( get_post_meta( $snippet_id, '_wpat_executed', true ) ) {
                return; // outro request já executou (o finally ainda libera a trava)
            }

            update_post_meta( $snippet_id, '_wpat_executed', 1 );

            if ( $this->execute_snippet( $snippet ) ) {
                self::set_snippet_status( $snippet_id, 'draft' );
            }
        } finally {
            $this->single_use_lock_id = 0;
            $this->release_single_use_lock( $snippet_id );
        }
    }

    /**
     * Tenta pegar a trava do single-use. Retorna true se este request ficou com ela.
     *
     * Por que INSERT IGNORE direto e não add_option(): o add_option faz
     * get_option() e depois INSERT ... ON DUPLICATE KEY UPDATE — se dois requests
     * passam juntos pelo get_option (ou o object cache diz "não existe"), o
     * segundo INSERT vira UPDATE e ainda retorna sucesso quando o time() mudou.
     * INSERT IGNORE é atômico de verdade (1 linha = trava nossa, 0 = já existia).
     * Mesmo padrão do core em WP_Upgrader::create_lock() — e por isso também é
     * suportado pelo driver SQLite do Playground.
     */
    private function acquire_single_use_lock( $snippet_id ) {
        global $wpdb;

        $option = self::LOCK_OPTION_PREFIX . (int) $snippet_id;

        // No máximo 2 tentativas: a normal + uma depois de remover trava órfã.
        for ( $attempt = 0; $attempt < 2; $attempt++ ) {
            $inserted = $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $option,
                (string) time()
            ) );
            if ( $inserted ) {
                return true;
            }

            // Já existe trava: lê direto do banco (o object cache pode estar defasado).
            $locked_at = $wpdb->get_var( $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                $option
            ) );

            if ( $locked_at !== null && ( time() - (int) $locked_at ) < self::LOCK_TTL ) {
                return false; // trava viva — outro request está rodando o snippet
            }

            // Trava órfã (request morreu sem liberar). Apaga SÓ se o valor ainda é o
            // que lemos: se outro request já roubou a trava velha e gravou um time()
            // novo, não apagamos a trava fresca dele.
            if ( $locked_at !== null ) {
                $wpdb->query( $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                    $option,
                    $locked_at
                ) );
            }
        }

        return false;
    }

    private function release_single_use_lock( $snippet_id ) {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s",
            self::LOCK_OPTION_PREFIX . (int) $snippet_id
        ) );
    }

    // ============================================================
    // CSS / JS — FILA E IMPRESSÃO
    // ============================================================

    /**
     * Coloca um snippet CSS/JS na fila de impressão se o escopo vale pra este request.
     */
    private function queue_output_snippet( WP_Post $snippet, $type, $scope ) {
        // single-use não tem sentido pra CSS/JS (é impresso em toda página, não
        // "executado uma vez"). O save/import já coagem; aqui cobre dado legado.
        if ( $scope === self::SCOPE_SINGLE_USE ) {
            $scope = self::SCOPE_EVERYWHERE;
        }

        if ( ! $this->should_output_in_current_request( $scope ) ) {
            return;
        }

        $code = trim( (string) $snippet->post_content );
        if ( $code === '' ) {
            return;
        }

        $this->output_queue[ $type ][ (int) $snippet->ID ] = $code;
    }

    /**
     * Resolução de escopo pra CSS/JS. Diferente do PHP: o que importa é se o
     * request vai renderizar um <head>/rodapé do frontend ou do admin.
     */
    private function should_output_in_current_request( $scope ) {
        // AJAX e cron não renderizam página — não há onde imprimir.
        if ( wp_doing_ajax() || wp_doing_cron() ) {
            return false;
        }

        switch ( $scope ) {
            case self::SCOPE_EVERYWHERE:
                return true;
            case self::SCOPE_ADMIN:
                return is_admin();
            case self::SCOPE_FRONTEND:
                return ! is_admin();
            default:
                return false;
        }
    }

    /**
     * Pendura a impressão só quando há algo na fila — zero custo nos requests
     * sem snippets CSS/JS ativos.
     */
    private function register_output_hooks() {
        $is_admin = is_admin();

        if ( ! empty( $this->output_queue[ self::TYPE_CSS ] ) ) {
            add_action( $is_admin ? 'admin_head' : 'wp_head', [ $this, 'print_css_snippets' ], self::OUTPUT_PRIORITY );
        }
        if ( ! empty( $this->output_queue[ self::TYPE_JS ] ) ) {
            add_action( $is_admin ? 'admin_footer' : 'wp_footer', [ $this, 'print_js_snippets' ], self::OUTPUT_PRIORITY );
        }
    }

    /**
     * Na página do plugin e no editor de snippet NÃO imprime CSS/JS de snippets:
     * são as telas de recuperação — um JS de admin quebrado (ou um CSS que esconda
     * o body) não pode impedir o usuário de abrir o snippet e corrigi-lo.
     */
    private function is_recovery_screen() {
        if ( ! is_admin() || ! function_exists( 'get_current_screen' ) ) {
            return false;
        }
        $screen = get_current_screen();
        if ( ! $screen ) {
            return false;
        }
        return $screen->id === 'toplevel_page_unclutter-admin' || $screen->post_type === self::CPT;
    }

    public function print_css_snippets() {
        if ( $this->is_recovery_screen() ) {
            return;
        }
        foreach ( $this->output_queue[ self::TYPE_CSS ] as $snippet_id => $css ) {
            $css = self::neutralize_css( $css );
            if ( $css === '' ) {
                continue;
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS de admin (manage_options); </style já neutralizado.
            printf( "<style id=\"wpat-snippet-%d-css\">\n%s\n</style>\n", (int) $snippet_id, $css );
        }
    }

    public function print_js_snippets() {
        if ( $this->is_recovery_screen() ) {
            return;
        }
        foreach ( $this->output_queue[ self::TYPE_JS ] as $snippet_id => $js ) {
            $js = self::neutralize_js( $js );
            if ( $js === '' ) {
                continue;
            }
            // wp_print_inline_script_tag (WP 5.7+) em vez de echo: passa pelo filtro
            // wp_inline_script_attributes, então plugins de CSP conseguem injetar nonce.
            wp_print_inline_script_tag( $js, [ 'id' => 'wpat-snippet-' . (int) $snippet_id . '-js' ] );
        }
    }

    /**
     * Impede que o CSS feche o <style> antes da hora: "</style" (qualquer caixa)
     * vira "<\/style". Em CSS, "\/" é escape do próprio "/", então dentro de
     * strings/comentários (únicos lugares onde isso aparece num CSS válido) o
     * valor não muda. Retorna '' se o regex falhar — fail-closed, não imprime.
     */
    private static function neutralize_css( $css ) {
        $out = preg_replace( '~</(style)~i', '<\\\\/$1', $css );
        return is_string( $out ) ? $out : '';
    }

    /**
     * Impede que o JS feche (ou bagunce) o <script>: troca o "s" de "<script" e
     * "</script" (qualquer caixa) pelo escape unicode \u0073 / \u0053.
     *
     * Por que unicode e não só "<\/script": \u0073 é válido em strings, template
     * literals, regex E identificadores, então não quebra nem casos raros como
     * `a</script/.test(b)`. E neutralizar também o "<script" de abertura evita o
     * "double escaped state" do parser HTML (`<!--<script>` dentro do JS faz o
     * </script> seguinte NÃO fechar a tag). Mesma técnica do WP 7 no
     * wp_get_inline_script_tag — lá o core não acha mais nada pra escapar, então
     * não há escape duplo. Retorna '' se o regex falhar (fail-closed).
     */
    private static function neutralize_js( $js ) {
        $out = preg_replace_callback(
            '~<(/?)(s)(cript)~i',
            function ( $m ) {
                return '<' . $m[1] . ( $m[2] === 's' ? '\u0073' : '\u0053' ) . $m[3];
            },
            $js
        );
        return is_string( $out ) ? $out : '';
    }

    // ============================================================
    // TIPOS
    // ============================================================

    /**
     * Whitelist de tipos.
     */
    public static function get_valid_types() {
        return [ self::TYPE_PHP, self::TYPE_CSS, self::TYPE_JS ];
    }

    /**
     * Textos do snippets-list.js (localizados pelo Core como wpatSnippetsList).
     * Moram aqui para sumirem junto com o módulo na edição do WordPress.org.
     */
    public static function get_list_js_strings() {
        return [
            'toggleError'   => __( 'Erro ao alternar.', 'unclutter-admin' ),
            'networkError'  => __( 'Erro de rede.', 'unclutter-admin' ),
            'confirmDelete' => __( 'Deletar este snippet permanentemente?', 'unclutter-admin' ),
            'deleteError'   => __( 'Erro ao deletar.', 'unclutter-admin' ),
            'selectOne'     => __( 'Selecione pelo menos um snippet.', 'unclutter-admin' ),
            /* translators: %d: number of snippets */
            'confirmBulkDelete' => __( 'Deletar %d snippet(s) permanentemente?', 'unclutter-admin' ),
            'bulkError'     => __( 'Erro na ação em lote.', 'unclutter-admin' ),
            'importing'     => __( 'Importando...', 'unclutter-admin' ),
            'imported'      => __( 'Importado!', 'unclutter-admin' ),
            'importError'   => __( 'Erro ao importar.', 'unclutter-admin' ),
            'importNetworkError' => __( 'Erro de rede ao importar.', 'unclutter-admin' ),
        ];
    }

    /**
     * Rótulos dos tipos (lista, filtro e select do edit screen).
     */
    public static function get_type_labels() {
        return [
            self::TYPE_PHP => __( 'PHP', 'unclutter-admin' ),
            self::TYPE_CSS => __( 'CSS', 'unclutter-admin' ),
            self::TYPE_JS  => __( 'JavaScript', 'unclutter-admin' ),
        ];
    }

    /**
     * Tipo do snippet. Meta ausente (snippets criados antes do v2) ou valor fora
     * da whitelist = php — por isso nenhum snippet antigo precisa de migração.
     */
    public static function get_snippet_type( $snippet_id ) {
        $type = get_post_meta( $snippet_id, '_wpat_type', true );
        return in_array( $type, self::get_valid_types(), true ) ? $type : self::TYPE_PHP;
    }

    private function record_error_and_deactivate( $snippet_id, $message ) {
        update_post_meta( $snippet_id, '_wpat_last_error', $message );
        self::set_snippet_status( $snippet_id, self::STATUS_ERROR );
    }

    /**
     * Roda $callback com os filtros do kses desligados e os religa depois — só se
     * estavam ligados. wp_update_post regrava o post inteiro, e o kses (ativo para
     * quem não tem unfiltered_html: visitante num fatal do frontend, cron,
     * DISALLOW_UNFILTERED_HTML) passaria o código pelo wp_filter_post_kses:
     * "->" virava "-&gt;" e o snippet quebrava ao ser religado.
     */
    private static function without_kses( callable $callback ) {
        $had_kses = ( false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
        if ( $had_kses ) {
            kses_remove_filters();
        }
        try {
            return $callback();
        } finally {
            if ( $had_kses ) {
                kses_init_filters();
            }
        }
    }

    /**
     * Troca só o status do snippet, sem passar o código pelo kses. Continua via
     * wp_update_post (e não $wpdb direto) para o transition_post_status chegar ao
     * módulo Logs.
     */
    private static function set_snippet_status( $snippet_id, $status ) {
        return self::without_kses( function () use ( $snippet_id, $status ) {
            return wp_update_post( [ 'ID' => (int) $snippet_id, 'post_status' => $status ] );
        } );
    }

    /**
     * Modo seguro ativo neste request? Público porque a lista (partial) mostra o banner.
     */
    public function is_safe_mode() {
        if ( $this->safe_mode !== null ) {
            return $this->safe_mode;
        }
        $this->safe_mode = $this->compute_safe_mode();
        return $this->safe_mode;
    }

    /** Modo seguro vem da constante (não dá para sair pela UI)? */
    public static function is_safe_mode_constant() {
        return defined( 'WPAT_SAFE_MODE' ) && WPAT_SAFE_MODE;
    }

    private function compute_safe_mode() {
        // Freio de mão permanente via constante em wp-config.php.
        if ( self::is_safe_mode_constant() ) {
            return true;
        }
        // Recovery via query string — restrito a admins pra que um visitante
        // anônimo não desligue snippets (que podem implementar bloqueios/redirects).
        // No init os cookies de auth já foram parseados, então current_user_can vale.
        if ( ! current_user_can( 'manage_options' ) ) {
            return false;
        }
        $key = self::SAFE_MODE_TRANSIENT_PREFIX . get_current_user_id();

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- freio de emergência só para manage_options; liga/desliga apenas o modo seguro do próprio usuário.
        $param = isset( $_GET['wpat_safe_mode'] ) ? sanitize_key( wp_unslash( $_GET['wpat_safe_mode'] ) ) : null;
        if ( $param === '1' ) {
            // Só uma navegação de página grava a flag: um <img>/fetch de outro site
            // apontando para ?wpat_safe_mode=1 vale só para aquele request (navegadores
            // antigos sem Sec-Fetch-Dest seguem gravando).
            $dest = isset( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ? sanitize_key( wp_unslash( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ) : '';
            if ( $dest !== '' && $dest !== 'document' ) {
                return true;
            }
            // Grava a flag: os próximos requests deste admin (links de edição, AJAX
            // para desativar o snippet) não carregam a query string. Sem isto um
            // fatal num hook admin_init de snippet também derrubava esse AJAX.
            set_transient( $key, 1, self::SAFE_MODE_TTL );
            return true;
        }
        if ( $param === '0' ) {
            delete_transient( $key );
            return false;
        }
        return (bool) get_transient( $key );
    }

    // ============================================================
    // CRASH PROTECTION
    // ============================================================

    public function catch_fatal_in_snippet() {
        // Single-use interrompido no meio do eval (fatal OU exit/die): o finally do
        // execute_single_use() não roda nesses casos, então a trava ficaria até
        // virar órfã (LOCK_TTL). _wpat_executed já foi gravado antes do eval, então
        // liberar aqui não permite reexecução.
        if ( $this->single_use_lock_id ) {
            $lock_id                  = $this->single_use_lock_id;
            $this->single_use_lock_id = 0;
            $this->release_single_use_lock( $lock_id );
        }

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

    /**
     * admin_init @PHP_INT_MAX — depois do remove_all_actions('admin_notices') do
     * "Ocultar Admin Notices" (@999), como fazem Segurança e 2FA.
     */
    public function register_admin_notices() {
        add_action( 'admin_notices', [ $this, 'show_crash_notice' ] );
        add_action( 'admin_notices', [ $this, 'show_syntax_error_notice' ] );
        add_action( 'admin_notices', [ $this, 'show_safe_mode_notice' ] );
    }

    /**
     * Aviso em todo o admin enquanto o modo seguro está ligado para este usuário,
     * com o link para sair (?wpat_safe_mode=0 apaga a flag).
     */
    public function show_safe_mode_notice() {
        if ( ! current_user_can( 'manage_options' ) || ! $this->is_safe_mode() ) {
            return;
        }
        // Na aba Snippets o banner da própria lista já diz isso (com o mesmo link).
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só decide onde mostrar o aviso.
        if ( isset( $_GET['page'], $_GET['tab'] ) && $_GET['page'] === 'unclutter-admin' && $_GET['tab'] === 'snippets' ) {
            return;
        }
        // Sem is-dismissible e com .wpat-notice: o CSS do "Ocultar Admin Notices" poupa essa classe.
        echo '<div class="notice notice-warning wpat-notice"><p>' . wp_kses_post( self::get_safe_mode_message() ) . '</p></div>';
    }

    /**
     * Texto do aviso de modo seguro (notice global e banner da lista).
     */
    public static function get_safe_mode_message() {
        $message = esc_html__( '⚠️ Modo seguro dos Snippets ativo: nenhum snippet (PHP, CSS e JS) está sendo executado para você.', 'unclutter-admin' );
        if ( self::is_safe_mode_constant() ) {
            return $message . ' ' . esc_html__( 'Ele está ligado pela constante WPAT_SAFE_MODE no wp-config.php.', 'unclutter-admin' );
        }
        return $message . ' ' . sprintf(
            /* translators: %d: minutes */
            esc_html__( 'Dura %d minutos desde que foi ligado.', 'unclutter-admin' ),
            (int) ( self::SAFE_MODE_TTL / MINUTE_IN_SECONDS )
        ) . ' <a href="' . esc_url( add_query_arg( 'wpat_safe_mode', '0' ) ) . '">' . esc_html__( 'Sair do modo seguro', 'unclutter-admin' ) . '</a>';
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

        // Sem is-dismissible e com .wpat-notice: sobrevive ao CSS do "Ocultar Admin Notices".
        echo '<div class="notice notice-error wpat-notice"><p>';
        printf(
            /* translators: 1: snippet title, 2: error message, 3: opening anchor, 4: closing anchor */
            esc_html__( '⚠️ O snippet "%1$s" causou um fatal error e foi desativado automaticamente. Erro: %2$s. %3$sEditar snippet%4$s', 'unclutter-admin' ),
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
            wp_send_json_error( [ 'message' => __( 'Nonce inválido.', 'unclutter-admin' ) ], 403 );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'Sem permissão.', 'unclutter-admin' ) ], 403 );
        }
        // O nonce vale 12–24h: um admin que foi restringido com a lista aberta não
        // pode continuar ativando/deletando/importando snippets com ele.
        if ( ! $this->user_can_access_plugin() ) {
            wp_send_json_error( [ 'message' => __( 'Sem acesso ao plugin.', 'unclutter-admin' ) ], 403 );
        }
    }

    /**
     * Regra "Restringir Acesso ao Plugin" (Utilities), exposta pelo Core.
     *
     * Só chamar em tempo de request (handlers/hooks), NUNCA no construtor: este
     * módulo é instanciado DENTRO do construtor do Core, quando
     * WPAT_Core::$instance ainda é null — get_instance() criaria outro Core
     * (recursão infinita).
     */
    private function user_can_access_plugin() {
        if ( ! class_exists( 'WPAT_Core' ) || ! method_exists( 'WPAT_Core', 'user_can_access_plugin' ) ) {
            return true;
        }
        return WPAT_Core::user_can_access_plugin();
    }

    /**
     * Hooks load-post.php / load-post-new.php / load-edit.php / load-revision.php — bloqueia as telas
     * nativas do CPT pra quem está restrito pelo "Restringir Acesso ao Plugin".
     */
    public function guard_native_screens() {
        if ( $this->get_native_screen_post_type() !== self::CPT ) {
            return;
        }
        if ( $this->user_can_access_plugin() ) {
            return;
        }
        wp_die( esc_html__( 'Você não tem permissão para acessar esta página.', 'unclutter-admin' ), 403 );
    }

    /**
     * Post type da tela nativa atual, lido do request (mesma lógica que o core
     * usa em post.php / post-new.php / edit.php). Não depende de
     * get_current_screen() pra não amarrar a ordem de inicialização do admin.php.
     */
    private function get_native_screen_post_type() {
        global $pagenow;

        if ( $pagenow === 'post.php' ) {
            // GET ?post=X (abrir, lixeira) ou POST post_ID (salvar).
            $post_id = 0;
            if ( isset( $_GET['post'] ) ) {
                $post_id = (int) $_GET['post'];
            } elseif ( isset( $_POST['post_ID'] ) ) {
                $post_id = (int) $_POST['post_ID'];
            }
            return $post_id ? (string) get_post_type( $post_id ) : '';
        }

        if ( $pagenow === 'revision.php' ) {
            // ?revision=X (ver/restaurar) ou ?from=X&to=Y (comparar): tipo do post pai.
            $revision_id = isset( $_GET['revision'] ) ? (int) $_GET['revision'] : ( isset( $_GET['to'] ) ? (int) $_GET['to'] : 0 );
            $parent_id   = $revision_id ? wp_get_post_parent_id( $revision_id ) : 0;
            return $parent_id ? (string) get_post_type( $parent_id ) : '';
        }

        // post-new.php e edit.php: post_type na query string/form (default 'post').
        return isset( $_REQUEST['post_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['post_type'] ) ) : 'post';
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
        global $post;

        // Título reflete o tipo salvo; o JS do edit screen troca ao vivo quando o
        // usuário muda o select (lê data-box-title da <option>).
        $type = ( $post && $post->ID ) ? self::get_snippet_type( $post->ID ) : self::TYPE_PHP;

        // ID da metabox != ID do <textarea> (#wpat_snippet_code). Com IDs iguais,
        // $('#wpat_snippet_code') pega a <div> da metabox, o CodeMirror quebra
        // (TypeError) e esconde a caixa inteira — o código some da tela.
        add_meta_box(
            'wpat_snippet_code_box',
            $this->get_code_box_title( $type ),
            [ $this, 'render_code_metabox' ],
            self::CPT,
            'normal',
            'high'
        );

        add_meta_box(
            'wpat_snippet_config',
            __( 'Configuração', 'unclutter-admin' ),
            [ $this, 'render_config_metabox' ],
            self::CPT,
            'side',
            'default'
        );

        // Metabox de erro: só registra se snippet está em status wpat-error.
        if ( $post && $post->post_status === self::STATUS_ERROR ) {
            add_meta_box(
                'wpat_snippet_error',
                __( '⚠️ Erro de Execução', 'unclutter-admin' ),
                [ $this, 'render_error_metabox' ],
                self::CPT,
                'side',
                'high'
            );
        }
    }

    /**
     * Título da metabox de código por tipo ("Código PHP", "Código CSS"...).
     */
    private function get_code_box_title( $type ) {
        $labels = self::get_type_labels();
        /* translators: %s: snippet type label (PHP, CSS, JavaScript) */
        return sprintf( __( 'Código %s', 'unclutter-admin' ), $labels[ $type ] ?? $labels[ self::TYPE_PHP ] );
    }

    public function render_code_metabox( $post ) {
        wp_nonce_field( 'wpat_snippet_metaboxes', 'wpat_snippet_metaboxes_nonce' );
        $code = $post->post_content;
        $type = self::get_snippet_type( $post->ID );

        // Os 3 textos de ajuda são renderizados e só o do tipo atual fica visível.
        // Assim o texto certo aparece mesmo sem JS, e o JS só alterna o [hidden].
        $help = [
            self::TYPE_PHP => __( 'Não inclua a tag <?php — o código é executado dentro de eval. O snippet roda no momento configurado pelo escopo (ver ao lado).', 'unclutter-admin' ),
            self::TYPE_CSS => __( 'Não inclua as tags <style></style> — o CSS é impresso dentro de um <style> no <head> (wp_head no frontend, admin_head no admin), conforme o escopo (ver ao lado).', 'unclutter-admin' ),
            self::TYPE_JS  => __( 'Não inclua as tags <script></script> — o JavaScript é impresso dentro de um <script> no rodapé (wp_footer no frontend, admin_footer no admin), conforme o escopo (ver ao lado).', 'unclutter-admin' ),
        ];
        ?>
        <div class="wpat-code-metabox">
            <textarea name="wpat_snippet_code" id="wpat_snippet_code" rows="20" style="width:100%; font-family: Consolas, Monaco, monospace; font-size: 13px;"><?php echo esc_textarea( $code ); ?></textarea>
            <?php foreach ( $help as $help_type => $help_text ) : ?>
                <p class="description wpat-code-help" data-type="<?php echo esc_attr( $help_type ); ?>"<?php echo ( $help_type === $type ) ? '' : ' hidden'; ?>><?php echo esc_html( $help_text ); ?></p>
            <?php endforeach; ?>
        </div>
        <?php
    }

    public function render_config_metabox( $post ) {
        $type     = self::get_snippet_type( $post->ID );
        $is_php   = ( $type === self::TYPE_PHP );
        $scope    = get_post_meta( $post->ID, '_wpat_scope', true ) ?: self::SCOPE_EVERYWHERE;
        $priority = $this->get_priority( $post->ID );

        // single-use só existe pra PHP — mesmo que um dado legado tenha
        // single-use num CSS/JS, mostra o escopo efetivo (everywhere).
        if ( ! $is_php && $scope === self::SCOPE_SINGLE_USE ) {
            $scope = self::SCOPE_EVERYWHERE;
        }
        ?>
        <div class="wpat-config-metabox">
            <p><label for="wpat_snippet_type"><strong><?php esc_html_e( 'Tipo', 'unclutter-admin' ); ?></strong></label></p>
            <p>
                <select name="wpat_snippet_type" id="wpat_snippet_type" class="wpat-type-select">
                    <?php foreach ( self::get_type_labels() as $type_value => $type_label ) : ?>
                        <option value="<?php echo esc_attr( $type_value ); ?>" data-box-title="<?php echo esc_attr( $this->get_code_box_title( $type_value ) ); ?>" <?php selected( $type, $type_value ); ?>>
                            <?php echo esc_html( $type_label ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </p>

            <p style="margin-top: 16px;"><strong><?php esc_html_e( 'Escopo de execução', 'unclutter-admin' ); ?></strong></p>
            <p>
                <label>
                    <input type="radio" name="wpat_snippet_scope" value="everywhere" <?php checked( $scope, 'everywhere' ); ?> />
                    <?php esc_html_e( 'Em todo lugar', 'unclutter-admin' ); ?>
                </label>
            </p>
            <p>
                <label>
                    <input type="radio" name="wpat_snippet_scope" value="frontend" <?php checked( $scope, 'frontend' ); ?> />
                    <?php esc_html_e( 'Apenas frontend', 'unclutter-admin' ); ?>
                </label>
            </p>
            <p>
                <label>
                    <input type="radio" name="wpat_snippet_scope" value="admin" <?php checked( $scope, 'admin' ); ?> />
                    <?php esc_html_e( 'Apenas admin', 'unclutter-admin' ); ?>
                </label>
            </p>
            <?php // Escondido + disabled para CSS/JS (o JS do edit screen alterna ao vivo; o save também coage). ?>
            <p class="wpat-scope-single-use"<?php echo $is_php ? '' : ' hidden'; ?>>
                <label>
                    <input type="radio" name="wpat_snippet_scope" value="single-use" <?php checked( $scope, 'single-use' ); ?> <?php disabled( ! $is_php ); ?> />
                    <?php esc_html_e( 'Executar uma única vez', 'unclutter-admin' ); ?>
                </label>
            </p>

            <p style="margin-top: 16px;"><strong><?php esc_html_e( 'Prioridade', 'unclutter-admin' ); ?></strong></p>
            <p>
                <input type="number" name="wpat_snippet_priority" value="<?php echo esc_attr( $priority ); ?>" min="0" max="999" style="width: 80px;" />
                <span class="description"><?php esc_html_e( '(default 10)', 'unclutter-admin' ); ?></span>
            </p>
        </div>
        <?php
    }

    public function render_error_metabox( $post ) {
        $last_error = get_post_meta( $post->ID, '_wpat_last_error', true );
        ?>
        <div class="wpat-error-metabox">
            <p><strong><?php esc_html_e( 'Este snippet foi desativado automaticamente:', 'unclutter-admin' ); ?></strong></p>
            <p><code style="display:block; background:#fff; padding:8px; border:1px solid #f5c2c7; color:#842029; word-break:break-word;"><?php echo esc_html( $last_error ); ?></code></p>
            <p class="description"><?php esc_html_e( 'Corrija o código e clique em Atualizar — religar limpa o erro automaticamente.', 'unclutter-admin' ); ?></p>
        </div>
        <?php
    }

    /**
     * JS do edit screen (inline, enfileirado pelo Core em enqueue_admin_assets).
     * Mora aqui, ao lado do markup das metaboxes, porque depende dos seletores
     * delas (#wpat_snippet_type, .wpat-code-help, .wpat-scope-single-use).
     *
     * Espera window.wpatSnippetEditor = { settings: { php: {...}, css: {...}, js: {...} } | null }
     * — settings = retorno do wp_enqueue_code_editor por tipo; null quando o
     * usuário desligou o syntax highlighting no perfil (fica a textarea pura,
     * mas o select ainda alterna ajuda/título/single-use).
     *
     * Troca de tipo RECRIA o CodeMirror (toTextArea + wp.codeEditor.initialize
     * com as settings do novo tipo) em vez de só setOption('mode'): assim o lint,
     * o autoCloseTags etc. ficam os do tipo certo, pelo mesmo caminho que o WP
     * usa. O toTextArea() devolve o conteúdo pra textarea antes — nada se perde
     * (só o histórico de desfazer, aceitável numa troca de tipo).
     */
    public static function get_edit_screen_script() {
        return <<<'JS'
jQuery(function ($) {
    'use strict';

    var cfg        = window.wpatSnippetEditor || {};
    var $textarea  = $('textarea#wpat_snippet_code');
    var $type      = $('#wpat_snippet_type');
    var $singleUse = $('.wpat-scope-single-use');
    var instance   = null;

    function initEditor(type) {
        if (!cfg.settings || typeof wp === 'undefined' || !wp.codeEditor || !$textarea.length) {
            return;
        }
        var settings = cfg.settings[type] || cfg.settings.php;
        if (!settings) {
            return;
        }
        if (instance && instance.codemirror) {
            instance.codemirror.toTextArea();
        }
        instance = wp.codeEditor.initialize($textarea, settings);
    }

    function applyType(type) {
        var isPhp = (type === 'php');

        $('.wpat-code-help').each(function () {
            this.hidden = (this.getAttribute('data-type') !== type);
        });

        var title = $type.find('option:selected').attr('data-box-title');
        if (title) {
            $('#wpat_snippet_code_box .hndle').first().text(title);
        }

        // single-use é só PHP: se estava marcado, cai pra "Em todo lugar" antes de
        // desabilitar (radio disabled não é enviado no POST).
        var $suInput = $singleUse.find('input');
        if (!isPhp && $suInput.is(':checked')) {
            $('input[name="wpat_snippet_scope"][value="everywhere"]').prop('checked', true);
        }
        $suInput.prop('disabled', !isPhp);
        $singleUse.prop('hidden', !isPhp);
    }

    var current = $type.val() || 'php';
    applyType(current);
    initEditor(current);

    $type.on('change', function () {
        current = $(this).val() || 'php';
        applyType(current);
        initEditor(current);
    });
});
JS;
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
        // Restringir Acesso ao Plugin. O load-post.php já barra o POST antes de
        // chegar aqui; esta é a defesa em profundidade pra qualquer outro caminho
        // que dispare save_post com o nosso nonce.
        if ( ! $this->user_can_access_plugin() ) return;

        // O nonce é global ao CPT: quando o engine faz wp_update_post noutro
        // snippet DURANTE este request (demoção de single-use, auto-desativação),
        // o save_post re-entraria aqui com o $_POST do post que o usuário editou,
        // clobberando o outro snippet. Só processa o post que o form realmente
        // submeteu.
        if ( (int) ( $_POST['post_ID'] ?? 0 ) !== (int) $post_id ) return;

        // 0. Tipo (whitelist). Ausente no POST = mantém o atual (que já cai em
        // php quando a meta não existe).
        $type = self::get_snippet_type( $post_id );
        if ( isset( $_POST['wpat_snippet_type'] ) ) {
            $posted_type = sanitize_key( wp_unslash( $_POST['wpat_snippet_type'] ) );
            if ( in_array( $posted_type, self::get_valid_types(), true ) ) {
                $type = $posted_type;
            }
        }

        // 1. Código da nossa metabox (substitui o que WP gravou em post_content).
        $code = isset( $_POST['wpat_snippet_code'] ) ? wp_unslash( $_POST['wpat_snippet_code'] ) : '';

        // 2. Valida sintaxe — só PHP. CSS/JS não passam por eval, então não há
        // fatal a prevenir nem parser PHP que faça sentido aplicar.
        $syntax_check = ( $type === self::TYPE_PHP ) ? $this->validate_php_syntax( $code ) : true;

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

        // Sem kses: com DISALLOW_UNFILTERED_HTML o admin não tem unfiltered_html e
        // o código seria gravado com "->" virando "-&gt;".
        self::without_kses( function () use ( $update ) {
            return wp_update_post( $update );
        } );
        add_action( 'save_post_' . self::CPT, [ $this, 'save_metaboxes' ], 10, 2 );

        // 3. Metas (tipo, escopo, prioridade).
        $valid_scopes = [
            self::SCOPE_EVERYWHERE,
            self::SCOPE_FRONTEND,
            self::SCOPE_ADMIN,
            self::SCOPE_SINGLE_USE,
        ];
        $scope = isset( $_POST['wpat_snippet_scope'] ) && in_array( $_POST['wpat_snippet_scope'], $valid_scopes, true )
            ? $_POST['wpat_snippet_scope']
            : self::SCOPE_EVERYWHERE;
        // single-use só faz sentido pra PHP (CSS/JS são impressos em toda página).
        // O edit screen já esconde a opção; aqui garante no servidor.
        if ( $type !== self::TYPE_PHP && $scope === self::SCOPE_SINGLE_USE ) {
            $scope = self::SCOPE_EVERYWHERE;
        }
        update_post_meta( $post_id, '_wpat_type', $type );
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

        // .wpat-notice sem is-dismissible: sobrevive ao CSS do "Ocultar Admin Notices".
        echo '<div class="notice notice-error wpat-notice"><p><strong>'
           . esc_html__( 'Erro de sintaxe PHP — snippet salvo como rascunho:', 'unclutter-admin' )
           . '</strong> <code>' . esc_html( $error ) . '</code></p></div>';

        delete_transient( 'wpat_syntax_error_' . $post_id );
    }

    /**
     * Adiciona estado "Erro" na coluna de status (se algum dia usarmos a list table nativa do WP).
     */
    public function add_error_post_state( $post_states, $post ) {
        if ( $post && $post->post_type === self::CPT && $post->post_status === self::STATUS_ERROR ) {
            $post_states['wpat_error'] = __( 'Erro', 'unclutter-admin' );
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
            return __( 'Descrição', 'unclutter-admin' );
        }
        return $translation;
    }

    /**
     * Customiza as mensagens "Post updated/published" pra dizer "Snippet".
     */
    public function filter_post_updated_messages( $messages ) {
        $messages[ self::CPT ] = [
            0  => '',
            1  => __( 'Snippet atualizado.', 'unclutter-admin' ),
            2  => __( 'Campo atualizado.', 'unclutter-admin' ),
            3  => __( 'Campo deletado.', 'unclutter-admin' ),
            4  => __( 'Snippet atualizado.', 'unclutter-admin' ),
            5  => __( 'Snippet restaurado.', 'unclutter-admin' ),
            6  => __( 'Snippet publicado (ativo).', 'unclutter-admin' ),
            7  => __( 'Snippet salvo.', 'unclutter-admin' ),
            8  => __( 'Snippet enviado.', 'unclutter-admin' ),
            9  => __( 'Snippet agendado.', 'unclutter-admin' ),
            10 => __( 'Rascunho do snippet atualizado.', 'unclutter-admin' ),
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
            wp_send_json_error( [ 'message' => __( 'Snippet não encontrado.', 'unclutter-admin' ) ] );
        }

        $deleted = wp_delete_post( $id, true );
        if ( ! $deleted ) {
            wp_send_json_error( [ 'message' => __( 'Falha ao deletar.', 'unclutter-admin' ) ] );
        }

        wp_send_json_success();
    }

    public function ajax_toggle_snippet() {
        // Toggle inline vem da lista — usa nonce geral (mesmas checagens do
        // verify_request: nonce, manage_options e Restringir Acesso).
        $this->verify_request();

        $id   = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
        $post = get_post( $id );
        if ( ! $post || $post->post_type !== self::CPT ) {
            wp_send_json_error( [ 'message' => __( 'Snippet não encontrado.', 'unclutter-admin' ) ] );
        }

        // A lista manda o estado desejado (active=1|0) e ele é aplicado como veio:
        // inverter o que está no banco desincronizava com duplo clique ou com a aba
        // aberta enquanto outra mudava o snippet. Sem o campo (cliente antigo), inverte.
        if ( isset( $_POST['active'] ) ) {
            $new_status = ( (string) wp_unslash( $_POST['active'] ) === '1' ) ? 'publish' : 'draft';
        } else {
            $new_status = ( $post->post_status === 'publish' ) ? 'draft' : 'publish';
        }

        // Já está no estado pedido: nada a fazer (e não rearma um single-use ativo).
        if ( $post->post_status === $new_status ) {
            wp_send_json_success( [ 'status' => $new_status ] );
        }

        self::set_snippet_status( $id, $new_status );

        if ( $new_status === 'publish' ) {
            delete_post_meta( $id, '_wpat_last_error' );
            // Religar um single-use pela lista = "rodar de novo" (mesmo efeito de
            // salvar no editor). Sem isto ele ficava ativo mas nunca executava.
            delete_post_meta( $id, '_wpat_executed' );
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
            wp_send_json_error( [ 'message' => __( 'Nenhum snippet selecionado.', 'unclutter-admin' ) ] );
        }

        $valid_actions = [ 'activate', 'deactivate', 'delete' ];
        if ( ! in_array( $bulk_action, $valid_actions, true ) ) {
            wp_send_json_error( [ 'message' => __( 'Ação inválida.', 'unclutter-admin' ) ] );
        }

        foreach ( $ids as $snippet_id ) {
            $post = get_post( $snippet_id );
            if ( ! $post || $post->post_type !== self::CPT ) {
                continue;
            }

            switch ( $bulk_action ) {
                case 'activate':
                    self::set_snippet_status( $snippet_id, 'publish' );
                    delete_post_meta( $snippet_id, '_wpat_last_error' );
                    delete_post_meta( $snippet_id, '_wpat_executed' ); // single-use roda de novo
                    break;
                case 'deactivate':
                    self::set_snippet_status( $snippet_id, 'draft' );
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
            wp_die( esc_html__( 'Nonce inválido.', 'unclutter-admin' ), 403 );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Sem permissão.', 'unclutter-admin' ), 403 );
        }
        // wp_die (não JSON) porque o export é form POST com resposta de download.
        if ( ! $this->user_can_access_plugin() ) {
            wp_die( esc_html__( 'Sem acesso ao plugin.', 'unclutter-admin' ), 403 );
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
            'plugin'      => 'unclutter-admin',
            'exported_at' => gmdate( 'c' ),
            'snippets'    => [],
        ];

        foreach ( $snippets as $s ) {
            $tags = wp_get_post_terms( $s->ID, self::TAXONOMY, [ 'fields' => 'names' ] );
            // "type" é campo novo do v2, mas o "version" do JSON continua 1: é
            // aditivo, e o import trata ausência como php (arquivos antigos seguem
            // válidos).
            $data['snippets'][] = [
                'title'       => $s->post_title,
                'type'        => self::get_snippet_type( $s->ID ),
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
        // Nonce, manage_options e Restringir Acesso.
        $this->verify_request();

        if ( empty( $_FILES['snippets_file']['tmp_name'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Nenhum arquivo enviado.', 'unclutter-admin' ) ] );
        }

        if ( ! empty( $_FILES['snippets_file']['error'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Erro no upload do arquivo.', 'unclutter-admin' ) ] );
        }

        $tmp_name = $_FILES['snippets_file']['tmp_name'];
        if ( ! is_uploaded_file( $tmp_name ) ) {
            wp_send_json_error( [ 'message' => __( 'Arquivo inválido.', 'unclutter-admin' ) ] );
        }

        // Cap de tamanho — o JSON de export é pequeno; recusa arquivos absurdos
        // antes de carregar tudo na memória.
        if ( filesize( $tmp_name ) > 5 * MB_IN_BYTES ) {
            wp_send_json_error( [ 'message' => __( 'Arquivo muito grande (máx. 5 MB).', 'unclutter-admin' ) ] );
        }

        $contents = file_get_contents( $tmp_name );
        if ( empty( $contents ) ) {
            wp_send_json_error( [ 'message' => __( 'Arquivo vazio.', 'unclutter-admin' ) ] );
        }

        $data = json_decode( $contents, true );
        if ( ! is_array( $data ) || empty( $data['snippets'] ) || ! is_array( $data['snippets'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Estrutura de JSON inválida.', 'unclutter-admin' ) ] );
        }
        // 'wp-admin-toolkit': exports de quando o plugin tinha o nome antigo.
        if ( isset( $data['plugin'] ) && ! in_array( $data['plugin'], [ 'unclutter-admin', 'wp-admin-toolkit' ], true ) ) {
            wp_send_json_error( [ 'message' => __( 'Arquivo não é do Unclutter Admin.', 'unclutter-admin' ) ] );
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

            // Tipo: ausente (export de antes do v2) = php. Presente mas fora da
            // whitelist = entrada ignorada — reinterpretar código de um tipo
            // desconhecido como PHP (eval) seria pior que pular.
            if ( ! isset( $entry['type'] ) ) {
                $type = self::TYPE_PHP;
            } elseif ( is_string( $entry['type'] ) && in_array( $entry['type'], self::get_valid_types(), true ) ) {
                $type = $entry['type'];
            } else {
                $errors++;
                continue;
            }

            $title       = sanitize_text_field( $entry['title'] );
            $code        = (string) $entry['code'];
            $description = isset( $entry['description'] ) ? sanitize_textarea_field( $entry['description'] ) : '';
            $scope       = ( isset( $entry['scope'] ) && in_array( $entry['scope'], $valid_scopes, true ) )
                ? $entry['scope']
                : self::SCOPE_EVERYWHERE;
            // single-use só existe pra PHP (mesma regra do save_metaboxes).
            if ( $type !== self::TYPE_PHP && $scope === self::SCOPE_SINGLE_USE ) {
                $scope = self::SCOPE_EVERYWHERE;
            }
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
                $title .= ' (' . __( 'importado', 'unclutter-admin' ) . ')';
            }

            // Sem kses (mesmo motivo do save): título e descrição já vêm sanitizados acima.
            $post_id = self::without_kses( function () use ( $title, $code, $description ) {
                return wp_insert_post( [
                    'post_type'    => self::CPT,
                    'post_status'  => 'draft', // import sempre como draft (revisar antes de ativar)
                    'post_title'   => wp_slash( $title ),
                    // Re-slash: wp_insert_post faz unslash antes de gravar; sem isto as
                    // barras invertidas do código seriam comidas num roundtrip export→import.
                    'post_content' => wp_slash( $code ),
                    'post_excerpt' => wp_slash( $description ),
                ], true );
            } );

            if ( is_wp_error( $post_id ) ) {
                $errors++;
                continue;
            }

            update_post_meta( $post_id, '_wpat_type', $type );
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
                __( '%1$d snippet(s) importado(s) (como inativos). %2$d ignorado(s).', 'unclutter-admin' ),
                $imported,
                $errors
            ),
            'imported' => $imported,
            'errors'   => $errors,
        ] );
    }
}
