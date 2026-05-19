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
    
    private function __construct() {
        $this->load_modules();
        $this->init_hooks();
    }
    
    private function load_modules() {
        $this->modules['admin_panel'] = new WPAT_Admin_Panel();
        $this->modules['menu_editor'] = new WPAT_Menu_Editor();
        $this->modules['utilities'] = new WPAT_Utilities();
        $this->modules['snippets'] = new WPAT_Snippets();
    }
    
    private function init_hooks() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_menu_groups_assets'], 99);
        add_action('wp_ajax_wpat_save_settings', [$this, 'ajax_save_settings']);
        add_action('wp_ajax_wpat_get_admin_bar_items', [$this, 'ajax_get_admin_bar_items']);
    }
    
    /**
     * Carrega assets dos grupos colapsáveis em todas as páginas admin
     */
    private function asset_version($relative_path) {
        return (defined('WP_DEBUG') && WP_DEBUG)
            ? filemtime(WPAT_PATH . $relative_path)
            : WPAT_VERSION;
    }

    public function enqueue_menu_groups_assets() {
        // Smart Rename vive em wpat_menu_editor_smart; modo padrão em wpat_menu_editor.
        $is_smart_enabled = get_option('wpat_smart_rename_enabled', false);
        $option_name      = $is_smart_enabled ? 'wpat_menu_editor_smart' : 'wpat_menu_editor';
        $menu_options     = get_option($option_name, []);

        if (empty($menu_options['enabled']) || empty($menu_options['groups'])) {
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
        
        wp_localize_script('wpat-menu-groups', 'wpatMenuGroups', [
            'groups' => $menu_options['groups'],
        ]);
    }
    
    public function add_admin_menu() {
        add_menu_page(
            __('WP Admin Toolkit', 'wp-admin-toolkit'),
            __('WP Admin Toolkit', 'wp-admin-toolkit'),
            'manage_options',
            'wp-admin-toolkit',
            [$this, 'render_admin_page'],
            'dashicons-admin-tools',
            80
        );
    }
    
    public function enqueue_admin_assets($hook) {
        if ($hook !== 'toplevel_page_wp-admin-toolkit') {
            return;
        }
        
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
                'saving' => __('Salvando...', 'wp-admin-toolkit'),
                'saved' => __('Salvo!', 'wp-admin-toolkit'),
                'error' => __('Erro ao salvar', 'wp-admin-toolkit'),
                'selectImage' => __('Selecionar Logo (PNG ou JPG)', 'wp-admin-toolkit'),
                'useImage' => __('Usar esta imagem', 'wp-admin-toolkit'),
                'confirmDelete' => __('Tem certeza?', 'wp-admin-toolkit'),
                'saveButton' => __('Salvar Alterações', 'wp-admin-toolkit'),
                'invalidFormat' => __('Por favor, selecione apenas arquivos PNG ou JPG.', 'wp-admin-toolkit'),
                'noItems' => __('Nenhum item encontrado.', 'wp-admin-toolkit'),
                'noItemsFound' => __('Nenhum item encontrado. Navegue pelo admin para capturar os itens.', 'wp-admin-toolkit'),
                'loadError' => __('Erro ao carregar itens.', 'wp-admin-toolkit'),
            ],
        ]);
    }
    
    public function render_admin_page() {
        $current_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'admin-panel';
        
        $tabs = [
            'admin-panel' => [
                'title' => __('Admin Panel', 'wp-admin-toolkit'),
                'icon' => 'dashicons-admin-appearance',
            ],
            'menu-editor' => [
                'title' => __('Menu Editor', 'wp-admin-toolkit'),
                'icon' => 'dashicons-menu',
            ],
            'utilities' => [
                'title' => __('Utilities', 'wp-admin-toolkit'),
                'icon' => 'dashicons-admin-tools',
            ],
            'snippets' => [
                'title' => __('Snippets', 'wp-admin-toolkit'),
                'icon' => 'dashicons-editor-code',
            ],
        ];
        
        $options = [
            'admin_panel' => get_option('wpat_admin_panel', []),
            'menu_editor' => get_option('wpat_menu_editor', []),
            'utilities' => get_option('wpat_utilities', []),
        ];
        
        $wp_roles = wp_roles();
        $roles = $wp_roles->get_names();
        
        include WPAT_PATH . 'templates/admin-page.php';
    }
    
    public function ajax_save_settings() {
        check_ajax_referer('wpat_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permissão negada', 'wp-admin-toolkit')]);
        }
        
        $module = isset($_POST['module']) ? sanitize_key($_POST['module']) : '';
        $settings = isset($_POST['settings']) ? $_POST['settings'] : [];
        
        if (empty($module)) {
            wp_send_json_error(['message' => __('Módulo não especificado', 'wp-admin-toolkit')]);
        }
        
        $sanitized = $this->sanitize_settings($module, $settings);
        update_option('wpat_' . $module, $sanitized);
        
        wp_send_json_success(['message' => __('Configurações salvas!', 'wp-admin-toolkit')]);
    }
    
    private function sanitize_settings($module, $settings) {
        $sanitized = [];
        
        switch ($module) {
            case 'admin_panel':
                $sanitized['custom_interface_enabled'] = !empty($settings['custom_interface_enabled']);
                $sanitized['admin_bar_logo'] = absint($settings['admin_bar_logo'] ?? 0);
                $sanitized['admin_bar_items'] = array_map('sanitize_text_field', (array)($settings['admin_bar_items'] ?? []));
                $sanitized['admin_bar_roles'] = array_map('sanitize_key', (array)($settings['admin_bar_roles'] ?? []));
                break;
                
            case 'utilities':
                $sanitized['svg_upload_enabled'] = !empty($settings['svg_upload_enabled']);
                $sanitized['webp_conversion_enabled'] = !empty($settings['webp_conversion_enabled']);
                $sanitized['webp_quality'] = min(100, max(1, absint($settings['webp_quality'] ?? 80)));
                $sanitized['webp_keep_original'] = !empty($settings['webp_keep_original']);
                $sanitized['webp_resize_enabled'] = !empty($settings['webp_resize_enabled']);
                $sanitized['webp_max_dimension'] = min(4096, max(100, absint($settings['webp_max_dimension'] ?? 2048)));
                $sanitized['hide_admin_nags'] = !empty($settings['hide_admin_nags']);
                $sanitized['hide_nags_roles'] = array_map('sanitize_key', (array)($settings['hide_nags_roles'] ?? []));
                break;
                
            case 'menu_editor':
                // Menu editor changes go through ajax_save_menu which has its own sanitization.
                // Generic save endpoint is not the correct path for menu_editor.
                wp_send_json_error(['message' => __('Use o endpoint dedicado para salvar o Menu Editor.', 'wp-admin-toolkit')]);
                return;

        }
        
        return $sanitized;
    }
    
    public function ajax_get_admin_bar_items() {
        check_ajax_referer('wpat_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permissão negada', 'wp-admin-toolkit')]);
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
