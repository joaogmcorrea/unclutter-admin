<?php
/**
 * Classe principal do plugin
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPAT_Core {
    
    private static $instance = null;
    private $modules = [];
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Atalho estático da regra "Restringir Acesso ao Plugin" (Utilities) para os
     * módulos aplicarem nos próprios endpoints AJAX e telas (Menu Editor, Snippets).
     * Só chamar em tempo de request (handlers/hooks), nunca em construtores.
     *
     * @return bool
     */
    public static function user_can_access_plugin() {
        return self::get_instance()->current_user_can_access_plugin();
    }
    
    private function __construct() {
        // Antes dos módulos: o Menu Editor lê as options no construtor.
        self::maybe_migrate_old_slug();
        $this->load_modules();
        $this->init_hooks();
    }

    /** Marca que as options já usam o slug novo (unclutter-admin). */
    const SLUG_MIGRATED_OPTION = 'wpat_slug_migrated';

    /**
     * Uma vez por site: o plugin se chamava "WP Admin Toolkit" e a página dele era
     * admin.php?page=wp-admin-toolkit. O Menu Editor guarda o slug da página (ordem,
     * grupos, renomes, ícones, itens ocultos, submenus "pai::filho"); troca o slug
     * antigo pelo novo para os ajustes do próprio item continuarem valendo.
     */
    private static function maybe_migrate_old_slug() {
        if (get_option(self::SLUG_MIGRATED_OPTION)) {
            return;
        }
        foreach (['wpat_menu_editor', 'wpat_menu_editor_smart'] as $option) {
            $value = get_option($option, null);
            if (is_array($value)) {
                $migrated = self::replace_old_slug($value);
                if ($migrated !== $value) {
                    update_option($option, $migrated);
                }
            }
        }
        update_option(self::SLUG_MIGRATED_OPTION, 1, true);
    }

    /** Troca o token "wp-admin-toolkit" (inteiro, não parte de outro slug) em chaves e valores. */
    private static function replace_old_slug($value) {
        if (is_string($value)) {
            return preg_replace('/(?<![\w-])wp-admin-toolkit(?![\w-])/', 'unclutter-admin', $value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[is_string($key) ? self::replace_old_slug($key) : $key] = self::replace_old_slug($item);
        }
        return $out;
    }

    /** Link antigo (admin.php?page=wp-admin-toolkit, de e-mails e favoritos) → página nova. Roda no fim do admin_menu: logo depois o core recusa a página desconhecida (antes do admin_init). */
    public function redirect_old_page() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só lê o slug da página para redirecionar; nada é alterado.
        if (isset($_GET['page']) && sanitize_key(wp_unslash($_GET['page'])) === 'wp-admin-toolkit') {
            wp_safe_redirect(add_query_arg('page', 'unclutter-admin'));
            exit;
        }
    }
    
    private function load_modules() {
        // Logs primeiro: o handler de erros do PHP precisa entrar o mais cedo possível
        // para capturar avisos disparados pelos outros módulos.
        $this->modules['logs'] = new WPAT_System_Logs();
        // Segurança e 2FA ANTES do Utilities, por garantia: eles registram os hooks de
        // login no construtor. Hoje a URL de login customizada só carrega o
        // wp-login.php no wp_loaded (depois de todos os construtores e do init), mas
        // se ela voltasse a incluí-lo cedo, módulos criados depois do Utilities
        // perderiam os hooks de login — e o 2FA e a força bruta seriam pulados sem aviso.
        $this->modules['security'] = new WPAT_Security();
        $this->modules['two_factor'] = new WPAT_Two_Factor();
        $this->modules['admin_panel'] = new WPAT_Admin_Panel();
        $this->modules['menu_editor'] = new WPAT_Menu_Editor();
        $this->modules['utilities'] = new WPAT_Utilities();
        // Snippets é opcional: a edição do diretório do WordPress.org (_docs/empacotar-wporg.sh)
        // sai sem ele, porque o diretório não aceita plugins que executam código arbitrário.
        if (self::has_snippets()) {
            $this->modules['snippets'] = new WPAT_Snippets();
        }
        $this->modules['images'] = new WPAT_Image_Optimizer();
    }
    
    /**
     * O módulo Snippets está no pacote? (falso na edição do WordPress.org)
     */
    public static function has_snippets() {
        return file_exists(WPAT_PATH . 'includes/modules/class-snippets.php');
    }

    private function init_hooks() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_menu', [$this, 'redirect_old_page'], PHP_INT_MAX);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_menu_groups_assets'], 99);
        add_action('wp_ajax_wpat_save_settings', [$this, 'ajax_save_settings']);
        add_action('wp_ajax_wpat_get_admin_bar_items', [$this, 'ajax_get_admin_bar_items']);
    }
    
    /**
     * Carrega assets dos grupos colapsáveis em todas as páginas admin
     */
    private function asset_version($relative_path) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $full = WPAT_PATH . $relative_path;
            // Evita warning de filemtime se o arquivo sumir; cai pra versão do plugin.
            if (file_exists($full)) {
                return filemtime($full);
            }
        }
        return WPAT_VERSION;
    }

    public function enqueue_menu_groups_assets() {
        // Smart Rename vive em wpat_menu_editor_smart; modo padrão em wpat_menu_editor.
        $is_smart_enabled = get_option('wpat_smart_rename_enabled', false);
        $option_name      = $is_smart_enabled ? 'wpat_menu_editor_smart' : 'wpat_menu_editor';
        $menu_options     = get_option($option_name, []);

        if (empty($menu_options['enabled']) || empty($menu_options['groups'])) {
            return;
        }

        // Fora do "Aplicar Para" o usuário vê o menu padrão: sem grupos, nada a carregar.
        $menu_editor = $this->get_module('menu_editor');
        if ($menu_editor && method_exists($menu_editor, 'applies_to_current_user') && !$menu_editor->applies_to_current_user()) {
            return;
        }

        $css_version = $this->asset_version('assets/css/admin-menu-groups.css');
        $js_version  = $this->asset_version('assets/js/admin-menu-groups.js');

        wp_enqueue_style(
            'wpat-menu-groups',
            WPAT_URL . 'assets/css/admin-menu-groups.css',
            [],
            $css_version
        );

        wp_enqueue_script(
            'wpat-menu-groups',
            WPAT_URL . 'assets/js/admin-menu-groups.js',
            ['jquery'],
            $js_version,
            true
        );

        // O módulo acrescenta o grupo virtual "OUTROS" quando há itens sem grupo no sidebar.
        $groups = $menu_options['groups'];
        if ($menu_editor && method_exists($menu_editor, 'get_sidebar_groups')) {
            $groups = $menu_editor->get_sidebar_groups($groups);
        }

        wp_localize_script('wpat-menu-groups', 'wpatMenuGroups', [
            'groups' => $groups,
        ]);
    }
    
    public function add_admin_menu() {
        if (!$this->current_user_can_access_plugin()) {
            return;
        }

        add_menu_page(
            __('Unclutter Admin', 'unclutter-admin'),
            __('Unclutter Admin', 'unclutter-admin'),
            'manage_options',
            'unclutter-admin',
            [$this, 'render_admin_page'],
            'dashicons-admin-tools',
            80
        );

        // Snippets agora são editados via WP nativo (post.php?post_type=wpat_snippet).
        // Não precisa mais de subpágina hidden.
    }

    /**
     * Decide se o usuário atual pode acessar a settings page do plugin com base
     * nas regras de Restringir Acesso configuradas em Utilities.
     *
     * Hierarquia (mais restritivo primeiro):
     *   1. Se "apenas usuário atual" está ON → só passa quem tem o user_id salvo
     *   2. Se há roles em restrict_access_roles → bloqueia quem tem alguma dessas roles
     *   3. Senão → libera (e WP ainda exige manage_options via add_menu_page)
     *
     * @return bool
     */
    public function current_user_can_access_plugin() {
        $utilities = get_option('wpat_utilities', []);

        if (empty($utilities['restrict_access_enabled'])) {
            return true;
        }

        // Modo "apenas usuário atual" — mais restritivo, sobrescreve a lista de roles.
        if (!empty($utilities['restrict_access_only_current_user'])) {
            $allowed_user_id = (int) ($utilities['restrict_access_user_id'] ?? 0);
            // Fail-open quando o user_id não foi salvo (não bloqueamos por config corrompida)
            // ou quando o usuário foi excluído — senão ninguém mais entraria no plugin.
            if ($allowed_user_id <= 0 || !get_userdata($allowed_user_id)) {
                return true;
            }
            return get_current_user_id() === $allowed_user_id;
        }

        $hidden_roles = (array) ($utilities['restrict_access_roles'] ?? []);
        if (empty($hidden_roles)) {
            return true;
        }

        $user = wp_get_current_user();
        $intersect = array_intersect($user->roles, $hidden_roles);
        return empty($intersect);
    }
    
    public function enqueue_admin_assets($hook) {
        $is_settings_page = ($hook === 'toplevel_page_unclutter-admin');
        $is_snippet_edit  = self::has_snippets() && $this->is_snippet_edit_screen($hook);

        if (!$is_settings_page && !$is_snippet_edit) {
            return;
        }

        // CSS específico do módulo Snippets — carrega na settings page e no edit screen nativo.
        if (self::has_snippets()) {
            wp_enqueue_style(
                'wpat-snippets',
                WPAT_URL . 'assets/css/snippets.css',
                [],
                $this->asset_version('assets/css/snippets.css')
            );
        }

        // Na settings page principal, carrega assets gerais do plugin.
        if ($is_settings_page) {
            $css_version = $this->asset_version('assets/css/admin.css');
            $js_version  = $this->asset_version('assets/js/admin.js');

            wp_enqueue_style(
                'wpat-admin',
                WPAT_URL . 'assets/css/admin.css',
                [],
                $css_version
            );

            wp_enqueue_media();

            // jQuery UI Sortable para Menu Editor
            wp_enqueue_script('jquery-ui-sortable');

            // wp.template para templates JS
            wp_enqueue_script('wp-util');

            wp_enqueue_script(
                'wpat-admin',
                WPAT_URL . 'assets/js/admin.js',
                ['jquery', 'jquery-ui-sortable', 'wp-util'],
                $js_version,
                true
            );

            // Obter estado do Smart Rename
            $is_smart_enabled = get_option('wpat_smart_rename_enabled', false);

            wp_localize_script('wpat-admin', 'wpatAdmin', [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('wpat_nonce'),
                'isSmartRenameEnabled' => (bool) $is_smart_enabled,
                'strings' => [
                    'saving' => __('Saving...', 'unclutter-admin'),
                    'saved' => __('Saved!', 'unclutter-admin'),
                    'error' => __('Error saving', 'unclutter-admin'),
                    'selectImage' => __('Select Logo (PNG or JPG)', 'unclutter-admin'),
                    'useImage' => __('Use this image', 'unclutter-admin'),
                    'confirmDelete' => __('Are you sure?', 'unclutter-admin'),
                    'saveButton' => __('Save Changes', 'unclutter-admin'),
                    'invalidFormat' => __('Please select PNG or JPG files only.', 'unclutter-admin'),
                    'noItems' => __('No items found.', 'unclutter-admin'),
                    'noItemsFound' => __('No items found. Browse the admin to capture the items.', 'unclutter-admin'),
                    'loadError' => __('Could not load the items.', 'unclutter-admin'),
                    'activated' => __('Turned on!', 'unclutter-admin'),
                    'deactivated' => __('Turned off!', 'unclutter-admin'),
                    'save' => __('Save', 'unclutter-admin'),
                    // Menu Editor (os esc_attr__ entram em atributos do HTML montado no JS)
                    'cancelSort' => esc_attr__('Cancel A-Z sorting', 'unclutter-admin'),
                    'sort' => esc_attr__('Sort items A-Z', 'unclutter-admin'),
                    'confirmRemoveItem' => __('Remove this item?', 'unclutter-admin'),
                    'confirmRemoveGroup' => __('Remove this group? Its items will be moved to "Ungrouped Items".', 'unclutter-admin'),
                    'confirmReset' => __('Restore the default menu? All customizations will be lost.', 'unclutter-admin'),
                    'menuPending' => __('Waiting…', 'unclutter-admin'),
                    'menuSaving' => __('Saving…', 'unclutter-admin'),
                    'menuSaved' => __('Saved', 'unclutter-admin'),
                    'menuLoadError' => __('Could not load the menu.', 'unclutter-admin'),
                    'hideGroup' => esc_attr__('Hide group', 'unclutter-admin'),
                    'edit' => esc_attr__('Edit', 'unclutter-admin'),
                    'remove' => esc_attr__('Remove', 'unclutter-admin'),
                    'hide' => esc_attr__('Hide', 'unclutter-admin'),
                    'separatorAfter' => esc_attr__('Followed by a separator in the admin menu (it moves with the item)', 'unclutter-admin'),
                    'badge' => esc_attr__('Current counter of the item in the admin menu', 'unclutter-admin'),
                    'subitems' => esc_attr__('Submenu items', 'unclutter-admin'),
                    'subitemOne' => __('subitem', 'unclutter-admin'),
                    'subitemMany' => __('subitems', 'unclutter-admin'),
                    'emptyGroup' => esc_attr__('Drag items here', 'unclutter-admin'),
                    'needGroupName' => __('Enter a name for the group.', 'unclutter-admin'),
                    'needTitle' => __('Enter a title.', 'unclutter-admin'),
                    'needTarget' => __('Select a destination.', 'unclutter-admin'),
                    'needUrl' => __('Enter a custom URL.', 'unclutter-admin'),
                    'dashboard' => __('Dashboard', 'unclutter-admin'),
                    'posts' => __('Posts', 'unclutter-admin'),
                    'pages' => __('Pages', 'unclutter-admin'),
                    'media' => __('Media', 'unclutter-admin'),
                    'comments' => __('Comments', 'unclutter-admin'),
                    'appearance' => __('Appearance', 'unclutter-admin'),
                    'plugins' => __('Plugins', 'unclutter-admin'),
                    'users' => __('Users', 'unclutter-admin'),
                    'tools' => __('Tools', 'unclutter-admin'),
                    'settings' => __('Settings', 'unclutter-admin'),
                    'corePages' => __('Core Pages', 'unclutter-admin'),
                    'currentMenu' => __('From the Current Menu', 'unclutter-admin'),
                    'hideItemFrom' => __('Select the user roles that will NOT see this item:', 'unclutter-admin'),
                    'hideGroupFrom' => __('Select the user roles that will NOT see this whole GROUP:', 'unclutter-admin'),
                    'connectionError' => __('Connection error', 'unclutter-admin'),
                    'resetError' => __('Could not restore.', 'unclutter-admin'),
                    'smartRestored' => __('Smart Renaming turned back on with your groups.', 'unclutter-admin'),
                    'smartApplied' => __('Smart Renaming applied!', 'unclutter-admin'),
                    'smartError' => __('Could not apply it.', 'unclutter-admin'),
                    'smartOff' => __('Smart Renaming turned off', 'unclutter-admin'),
                ],
            ]);

            // JS da lista de snippets — só carrega no tab snippets.
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- leitura da aba atual só para decidir qual script carregar; não altera estado.
            $current_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'admin-panel';
            if ($current_tab === 'snippets' && self::has_snippets()) {
                wp_enqueue_script(
                    'wpat-snippets-list',
                    WPAT_URL . 'assets/js/snippets-list.js',
                    ['jquery', 'wpat-admin'],
                    $this->asset_version('assets/js/snippets-list.js'),
                    true
                );
                // Textos vêm do módulo: na edição do WordPress.org ele não existe e esta
                // linha nem roda (has_snippets() falso).
                wp_localize_script('wpat-snippets-list', 'wpatSnippetsList', [
                    'strings' => WPAT_Snippets::get_list_js_strings(),
                ]);
            }

            // Aba Imagens — CSS/JS próprios (lote, progresso, log) só nesta aba.
            if ($current_tab === 'images') {
                wp_enqueue_style(
                    'wpat-images',
                    WPAT_URL . 'assets/css/images.css',
                    ['wpat-admin'],
                    $this->asset_version('assets/css/images.css')
                );
                wp_enqueue_script(
                    'wpat-images',
                    WPAT_URL . 'assets/js/images.js',
                    ['jquery', 'wpat-admin'],
                    $this->asset_version('assets/js/images.js'),
                    true
                );
                wp_localize_script('wpat-images', 'wpatImages', WPAT_Image_Optimizer::get_js_config());
            }
        }

        // Edit screen nativo do CPT wpat_snippet — CodeMirror + seletor de tipo (php/css/js).
        if ($is_snippet_edit) {
            // Uma chamada de wp_enqueue_code_editor por tipo: além de devolver as
            // settings do tipo, cada chamada enfileira os linters que AQUELA versão
            // do WP usa pra ele (os handles mudaram entre o WP 5.8 e o 7.x), então
            // a troca de tipo ao vivo já encontra tudo carregado. PHP por último pra
            // wp.codeEditor.defaultSettings terminar igual ao de antes (PHP).
            $editor_mimes = [
                'css' => 'text/css',
                'js'  => 'text/javascript',
                'php' => 'application/x-httpd-php',
            ];
            $editor_settings = [];
            foreach ($editor_mimes as $snippet_type => $mime) {
                $settings = wp_enqueue_code_editor(['type' => $mime]);
                if ($settings === false) {
                    // Usuário desligou o syntax highlighting no perfil: textarea pura.
                    $editor_settings = [];
                    break;
                }
                $editor_settings[$snippet_type] = $settings;
            }

            // Handle sem src só pra carregar o script inline. Carrega mesmo sem
            // CodeMirror: o seletor de tipo ainda alterna ajuda/título/single-use.
            wp_register_script(
                'wpat-snippet-edit',
                false,
                $editor_settings ? ['jquery', 'code-editor'] : ['jquery'],
                WPAT_VERSION,
                true
            );
            wp_enqueue_script('wpat-snippet-edit');
            wp_add_inline_script(
                'wpat-snippet-edit',
                'window.wpatSnippetEditor = ' . wp_json_encode(['settings' => $editor_settings ?: null], JSON_HEX_TAG) . ";\n"
                    . WPAT_Snippets::get_edit_screen_script()
            );
        }
    }

    /**
     * True quando estamos no edit screen nativo do CPT wpat_snippet
     * (post.php?post=X&action=edit ou post-new.php?post_type=wpat_snippet).
     */
    private function is_snippet_edit_screen($hook) {
        if ($hook !== 'post.php' && $hook !== 'post-new.php') {
            return false;
        }

        if ($hook === 'post-new.php') {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só identifica a tela atual (comparação com valor fixo); não altera estado.
            return isset($_GET['post_type']) && $_GET['post_type'] === 'wpat_snippet';
        }

        // post.php — precisa do ID do post pra checar tipo.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só identifica a tela atual (ID convertido para int); não altera estado.
        $post_id = isset($_GET['post']) ? (int) $_GET['post'] : 0;
        if (!$post_id) {
            return false;
        }
        $post = get_post($post_id);
        return $post && $post->post_type === 'wpat_snippet';
    }
    
    public function render_admin_page() {
        // Defense-in-depth: se a restrição estiver configurada e o user não tem acesso,
        // bloqueia mesmo via URL direta (add_menu_page já evita o link aparecer no menu).
        if (!$this->current_user_can_access_plugin()) {
            wp_die(esc_html__('You are not allowed to access this page.', 'unclutter-admin'), 403);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- leitura da aba a exibir (navegação); não altera estado.
        $current_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'admin-panel';
        
        $tabs = [
            'admin-panel' => [
                'title' => __('Admin Panel', 'unclutter-admin'),
                'icon' => 'dashicons-admin-appearance',
            ],
            'menu-editor' => [
                'title' => __('Menu Editor', 'unclutter-admin'),
                'icon' => 'dashicons-menu',
            ],
            'utilities' => [
                'title' => __('Utilities', 'unclutter-admin'),
                'icon' => 'dashicons-admin-tools',
            ],
            'security' => [
                'title' => __('Security', 'unclutter-admin'),
                'icon' => 'dashicons-shield',
            ],
            'images' => [
                'title' => __('Images', 'unclutter-admin'),
                'icon' => 'dashicons-format-image',
            ],
            'snippets' => [
                'title' => __('Snippets', 'unclutter-admin'),
                'icon' => 'dashicons-editor-code',
            ],
            'logs' => [
                'title' => __('Logs', 'unclutter-admin'),
                'icon' => 'dashicons-list-view',
            ],
        ];
        
        if (!self::has_snippets()) {
            unset($tabs['snippets']);
        }

        // ?tab= desconhecido (ou snippets na edição sem o módulo) cai na aba padrão;
        // sem isto o template lia $tabs[$current_tab] inexistente (warning + página vazia).
        if (!isset($tabs[$current_tab])) {
            $current_tab = 'admin-panel';
        }

        // Menu Editor respeita a convenção do projeto: option depende do flag
        // wpat_smart_rename_enabled (smart vs flat).
        $is_smart = get_option('wpat_smart_rename_enabled', false);
        $options = [
            'admin_panel' => get_option('wpat_admin_panel', []),
            'menu_editor' => get_option($is_smart ? 'wpat_menu_editor_smart' : 'wpat_menu_editor', []),
            'utilities' => get_option('wpat_utilities', []),
            'images' => WPAT_Image_Optimizer::get_options(),
        ];
        
        $wp_roles = wp_roles();
        $roles = $wp_roles->get_names();
        
        include WPAT_PATH . 'templates/admin-page.php';
    }
    
    public function ajax_save_settings() {
        check_ajax_referer('wpat_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'unclutter-admin')]);
        }

        // Defesa: nonce de settings continua válido 12–24h. Um admin restringido que
        // tinha a página aberta antes da restrição não pode continuar salvando
        // (nem remover a própria restrição) via este endpoint.
        if (!$this->current_user_can_access_plugin()) {
            wp_send_json_error(['message' => __('No access to the plugin.', 'unclutter-admin')], 403);
        }

        $module = isset($_POST['module']) ? sanitize_key($_POST['module']) : '';
        // wp_unslash: o WP injeta magic-quotes em $_POST; sem isto, aspas em campos
        // de texto ficariam gravadas com barra invertida.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array de configurações sanitizado campo a campo em sanitize_settings() antes de gravar.
        $settings = isset($_POST['settings']) ? wp_unslash($_POST['settings']) : [];

        if (empty($module)) {
            wp_send_json_error(['message' => __('Module not specified', 'unclutter-admin')]);
        }

        // Whitelist explícita: este endpoint genérico só salva admin_panel, utilities e images.
        // Sem isto, um module desconhecido caía no switch sem case, $sanitized ficava []
        // e update_option('wpat_<module>', []) ZERAVA options existentes (ex.:
        // wpat_menu_editor_smart) ou criava options-lixo.
        $allowed_modules = ['admin_panel', 'utilities', 'images'];
        if (!in_array($module, $allowed_modules, true)) {
            if ($module === 'menu_editor') {
                wp_send_json_error(['message' => __('Use the dedicated endpoint to save the Menu Editor.', 'unclutter-admin')]);
            }
            wp_send_json_error(['message' => __('Invalid module.', 'unclutter-admin')]);
        }

        $sanitized = $this->sanitize_settings($module, $settings);
        update_option('wpat_' . $module, $sanitized);

        wp_send_json_success(['message' => __('Settings saved!', 'unclutter-admin')]);
    }
    
    private function sanitize_settings($module, $settings) {
        $sanitized = [];
        
        switch ($module) {
            case 'admin_panel':
                $sanitized['custom_interface_enabled'] = !empty($settings['custom_interface_enabled']);
                $sanitized['admin_bar_logo'] = absint($settings['admin_bar_logo'] ?? 0);
                // admin_bar_items só é regravado quando a lista de itens chegou a ser
                // carregada na tela (flag do admin.js). Um auto-save disparado antes do
                // AJAX da lista responder (ou com ele falhando) mandaria a lista vazia
                // e apagaria os itens ocultos salvos.
                if (!empty($settings['admin_bar_items_loaded'])) {
                    $sanitized['admin_bar_items'] = array_values(array_map('sanitize_text_field', (array)($settings['admin_bar_items'] ?? [])));
                } else {
                    $existing_admin_panel = get_option('wpat_admin_panel', []);
                    $sanitized['admin_bar_items'] = (array) ($existing_admin_panel['admin_bar_items'] ?? []);
                }
                $sanitized['admin_bar_roles'] = array_map('sanitize_key', (array)($settings['admin_bar_roles'] ?? []));
                // "Todos" marcado = vale para todas as roles, visitantes e roles criadas
                // depois. A lista continua gravada (com as roles de hoje) só como espelho.
                $sanitized['admin_bar_roles_all'] = !empty($settings['select_all_roles']);
                break;
                
            case 'utilities':
                $sanitized['svg_upload_enabled'] = !empty($settings['svg_upload_enabled']);
                // webp_* saíram: a conversão virou o módulo Imagens (wpat_images). As
                // chaves antigas somem da option no próximo save desta aba.
                $sanitized['hide_admin_nags'] = !empty($settings['hide_admin_nags']);
                $sanitized['hide_nags_roles'] = array_map('sanitize_key', (array)($settings['hide_nags_roles'] ?? []));
                // Lista vazia significa "todas as roles", inclusive as criadas depois
                // (contrato antigo, mantido). "Todos" marcado grava a lista vazia.
                // Desmarcar todas as roles SEM "Todos" com o recurso ligado gravaria o
                // OPOSTO do que a tela mostra — então é recusado.
                if (!empty($settings['select_all_nags_roles'])) {
                    $sanitized['hide_nags_roles'] = [];
                } elseif ($sanitized['hide_admin_nags'] && empty($sanitized['hide_nags_roles'])) {
                    wp_send_json_error(['message' => __('Admin Notices: select at least one role. To stop hiding notices, turn off "Hide Admin Notices".', 'unclutter-admin')]);
                }

                // Disable Comments — toggle simples; os filtros pre_option_* fazem o resto.
                $sanitized['disable_comments_enabled'] = !empty($settings['disable_comments_enabled']);

                // Custom Login URL
                $sanitized['custom_login_url_enabled'] = !empty($settings['custom_login_url_enabled']);
                $sanitized['custom_login_slug'] = WPAT_Utilities::sanitize_login_slug($settings['custom_login_slug'] ?? '');

                // Restringir Acesso ao Plugin
                $sanitized['restrict_access_enabled'] = !empty($settings['restrict_access_enabled']);
                $sanitized['restrict_access_roles']   = array_map('sanitize_key', (array)($settings['restrict_access_roles'] ?? []));
                $sanitized['restrict_access_only_current_user'] = !empty($settings['restrict_access_only_current_user']);

                // Captura o user_id no momento do save quando "apenas usuário atual" está ON.
                // Quando desligado, preserva o user_id antigo pra não perder a referência se
                // o user religar mais tarde (não força re-capturar).
                if ($sanitized['restrict_access_only_current_user']) {
                    $sanitized['restrict_access_user_id'] = get_current_user_id();
                } else {
                    $existing_utilities = get_option('wpat_utilities', []);
                    $sanitized['restrict_access_user_id'] = (int) ($existing_utilities['restrict_access_user_id'] ?? 0);
                }

                // Recusa a config que trancaria quem está salvando: depois dela o próprio
                // endpoint responderia 403 e não haveria como desfazer pela tela.
                if ($sanitized['restrict_access_enabled'] && !$sanitized['restrict_access_only_current_user']) {
                    $own_roles = array_intersect((array) wp_get_current_user()->roles, $sanitized['restrict_access_roles']);
                    if (!empty($own_roles)) {
                        $role_names = wp_roles()->get_names();
                        $labels = array_map(function ($role) use ($role_names) {
                            return isset($role_names[$role]) ? translate_user_role($role_names[$role]) : $role;
                        }, array_values($own_roles));
                        wp_send_json_error(['message' => sprintf(
                            /* translators: %s: role name(s) */
                            __('Restrict Access: you have the %s role and would lose access to the plugin. Uncheck it or use "Show only to the currently logged-in user".', 'unclutter-admin'),
                            implode(', ', $labels)
                        )]);
                    }
                }

                // Search Engine Visibility é um atalho para a option `blog_public` do WP —
                // não vai pra wpat_utilities, escreve direto no banco (1 = visível, 0 = oculto).
                if (array_key_exists('search_engine_visible', $settings)) {
                    update_option('blog_public', !empty($settings['search_engine_visible']) ? 1 : 0);
                }
                break;
                
            case 'images':
                // Sanitização vive no módulo (mesma regra usada na migração/defaults).
                $sanitized = WPAT_Image_Optimizer::sanitize_options($settings);
                break;

            case 'menu_editor':
                // Menu editor changes go through ajax_save_menu which has its own sanitization.
                // Generic save endpoint is not the correct path for menu_editor.
                wp_send_json_error(['message' => __('Use the dedicated endpoint to save the Menu Editor.', 'unclutter-admin')]);
                return;

        }
        
        return $sanitized;
    }
    
    public function ajax_get_admin_bar_items() {
        check_ajax_referer('wpat_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'unclutter-admin')]);
        }

        if (!$this->current_user_can_access_plugin()) {
            wp_send_json_error(['message' => __('No access to the plugin.', 'unclutter-admin')], 403);
        }

        $items = get_transient('wpat_admin_bar_nodes');
        
        if ($items === false) {
            $items = [];
        }
        
        wp_send_json_success(['items' => $items]);
    }
    
    public function get_module($name) {
        return $this->modules[$name] ?? null;
    }
}
