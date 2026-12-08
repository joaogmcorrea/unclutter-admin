<?php
/**
 * Módulo Admin Panel
 * Gerencia: Custom Interface CSS, Admin Bar Logo, Admin Bar Items
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPAT_Admin_Panel {

    private $options;

    public function __construct() {
        $this->options = get_option('wpat_admin_panel', []);
        $this->init_hooks();
    }

    private function init_hooks() {
        // Custom Interface CSS
        if (!empty($this->options['custom_interface_enabled'])) {
            add_action('admin_enqueue_scripts', [$this, 'inject_custom_interface_css'], 999);
        }

        // Body class marca quando Custom UI está ON — usada por admin.css pra trocar
        // o accent color (WP blue padrão → violeta brand) só quando o toggle está ligado.
        add_filter('admin_body_class', [$this, 'add_custom_ui_body_class']);

        // Admin Bar Logo
        if (!empty($this->options['admin_bar_logo'])) {
            // Preso ao estilo 'admin-bar' do core: só sai quando a admin bar é exibida.
            add_action('admin_enqueue_scripts', [$this, 'inject_admin_bar_logo_css']);
            add_action('wp_enqueue_scripts', [$this, 'inject_admin_bar_logo_css']);
        }

        // Capturar itens da admin bar
        add_action('admin_bar_menu', [$this, 'capture_admin_bar_nodes'], 999);

        // Remover itens da admin bar
        add_action('admin_bar_menu', [$this, 'remove_admin_bar_items'], 9999);
    }

    /**
     * Filter callback: adiciona `wpat-custom-ui-active` ao body quando o toggle
     * Custom Interface está ON. O CSS da settings page consome essa classe pra
     * substituir o accent color padrão (WP blue) pela violeta `#4a0ff9` do design system.
     *
     * @param string $classes Classes existentes do body (string separada por espaços).
     * @return string
     */
    public function add_custom_ui_body_class($classes) {
        if (empty($this->options['custom_interface_enabled'])) {
            return $classes;
        }
        return trim($classes . ' wpat-custom-ui-active');
    }

    /**
     * Injeta o CSS de customização da interface (admin_enqueue_scripts, prioridade 999:
     * sai depois dos estilos do admin).
     */
    public function inject_custom_interface_css() {
        wp_register_style('wpat-custom-interface', false, [], WPAT_VERSION);
        wp_enqueue_style('wpat-custom-interface');
        wp_add_inline_style('wpat-custom-interface', $this->get_custom_interface_css());
    }

    /**
     * Retorna o CSS de customização da interface — ajustes de layout do sidebar
     * admin (largura, espaçamento, ocultar widgets do dashboard).
     */
    private function get_custom_interface_css() {
        return '
            body {background-color: #f0f0f1}
            #wpcontent, #wpfooter {margin-left: 250px;}
            #adminmenu, #adminmenu .wp-submenu, #adminmenuback, #adminmenuwrap {width:220px;background-color: #2d343c;}
            #adminmenu .wp-has-current-submenu .wp-submenu {background-color: #23282d}
            #adminmenu .wp-submenu {padding: 7px 0 8px}
            #adminmenu .wp-has-current-submenu ul > li > a, .folded #adminmenu li.menu-top .wp-submenu > li > a {padding: 8px 12px 8px 20px;}
            #adminmenu .wp-submenu-head, #adminmenu a.menu-top {padding-left: 10px;padding-right: 10px}
            #adminmenu div.wp-menu-name {padding-top: 11px;padding-bottom: 11px}
            #adminmenu .wp-submenu {left:220px}
            #wpadminbar {padding:10px}
            #adminmenumain, #wpbody {margin-top:20px}
            #welcome-panel,#dashboard_site_health {display: none}
            #section-name a {padding:0!important;margin-left:-15px !important; background:#283037}
            #section-name a:hover {color:#f0f0f1}
            #adminmenu .wp-submenu a {padding:8px 0}
            #adminmenu li.wp-menu-separator {height: 10px;margin-bottom: 15px !important;}
            .acf-field-group {padding:0 !important;height:0 !important;margin:0 !important}
        ';
    }

    /**
     * Injeta CSS para substituir o logo do WordPress na admin bar (inline no estilo
     * 'admin-bar' do core, no admin e no frontend).
     */
    public function inject_admin_bar_logo_css() {
        $logo_url = wp_get_attachment_image_url($this->options['admin_bar_logo'], 'full');
        if (!$logo_url) {
            return;
        }
        // url() entre aspas simples: esc_url já codifica aspas e parênteses da URL.
        $css = "body #wpadminbar #wp-admin-bar-wp-logo > .ab-item {background-image: url('" . esc_url($logo_url) . "');background-repeat: no-repeat;background-position: 50%;background-size: 80%;}"
            . ' body #wpadminbar #wp-admin-bar-wp-logo > .ab-item .ab-icon:before {content: " ";}'
            . ' #wpadminbar #wp-admin-bar-wp-logo .ab-sub-wrapper {display: none !important;}';
        wp_add_inline_style('admin-bar', $css);
    }

    /**
     * Captura os nós da admin bar para listar na interface
     */
    public function capture_admin_bar_nodes($wp_admin_bar) {
        // Só para quem administra o site: o primeiro usuário logado em qualquer página
        // (um assinante no front-end, por exemplo) gravava uma admin bar reduzida e a
        // lista da settings page ficava sem itens.
        if (wp_doing_ajax() || !current_user_can('manage_options')) {
            return;
        }

        // O snapshot só alimenta a lista da settings page. Escrever o transient a
        // cada pageview é write inútil no hot path — captura uma vez por contexto
        // (admin e front-end têm nós diferentes: customize, edit, search…) e funde
        // os dois na mesma lista, até o cache expirar.
        $context = is_admin() ? 'admin' : 'front';
        $seen = get_transient('wpat_admin_bar_nodes_seen');
        $seen = is_array($seen) ? $seen : [];
        $existing = get_transient('wpat_admin_bar_nodes');
        if ($existing !== false && !empty($seen[$context])) {
            return;
        }

        $nodes = $wp_admin_bar->get_nodes();

        if (empty($nodes)) {
            return;
        }

        $items = [];

        foreach ($nodes as $node) {
            // Ignorar nós filhos (submenus)
            if (!empty($node->parent)) {
                continue;
            }

            // Ignorar nós sem título
            if (empty($node->title)) {
                continue;
            }

            $items[$node->id] = [
                'id' => $node->id,
                'title' => wp_strip_all_tags($node->title),
                'parent' => $node->parent,
            ];
        }

        // Salvar em transient para uso na interface (fundindo com o outro contexto)
        if (is_array($existing) && !empty($seen)) {
            $items = $existing + $items;
        } else {
            $seen = [];
        }
        $seen[$context] = 1;
        set_transient('wpat_admin_bar_nodes', $items, HOUR_IN_SECONDS);
        set_transient('wpat_admin_bar_nodes_seen', $seen, HOUR_IN_SECONDS);
    }

    /**
     * Remove itens da admin bar baseado nas configurações
     */
    public function remove_admin_bar_items($wp_admin_bar) {
        $items_to_hide = $this->options['admin_bar_items'] ?? [];
        $roles_to_apply = $this->options['admin_bar_roles'] ?? [];
        // "Todos": vale para qualquer usuário (visitantes e roles criadas depois inclusive).
        $all_roles = !empty($this->options['admin_bar_roles_all']);

        if (empty($items_to_hide) || (!$all_roles && empty($roles_to_apply))) {
            return;
        }

        if (!$all_roles) {
            // Verificar se o usuário atual tem uma das roles selecionadas
            $user = wp_get_current_user();
            $user_roles = $user->roles;

            // Se nenhum role do usuário está na lista, não fazer nada
            if (empty(array_intersect($user_roles, $roles_to_apply))) {
                // Guest check
                if (!in_array('guest', $roles_to_apply) || is_user_logged_in()) {
                    return;
                }
            }
        }

        // Remover itens
        foreach ($items_to_hide as $item_id) {
            $wp_admin_bar->remove_node($item_id);
        }
    }

    public function get_options() {
        return $this->options;
    }
}
