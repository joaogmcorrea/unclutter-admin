<?php
/**
 * Plugin Name: WP Admin Toolkit
 * Plugin URI: https://joaocorrea.design
 * Description: Ferramenta unificada para customização do painel administrativo do WordPress.
 * Version: 0.9.4
 * Author: João Correa
 * Author URI: https://joaocorrea.design
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-admin-toolkit
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

define('WPAT_VERSION', '0.9.4');
define('WPAT_FILE', __FILE__);
define('WPAT_PATH', plugin_dir_path(__FILE__));
define('WPAT_URL', plugin_dir_url(__FILE__));
define('WPAT_BASENAME', plugin_basename(__FILE__));

spl_autoload_register(function ($class) {
    $prefix = 'WPAT_';
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $class_name = str_replace($prefix, '', $class);
    $class_name = strtolower(str_replace('_', '-', $class_name));

    $paths = [
        WPAT_PATH . 'includes/class-' . $class_name . '.php',
        WPAT_PATH . 'includes/modules/class-' . $class_name . '.php',
    ];

    foreach ($paths as $path) {
        if (file_exists($path)) {
            require_once $path;
            return;
        }
    }
});

function wpat_init() {
    return WPAT_Core::get_instance();
}

register_activation_hook(__FILE__, function() {
    $defaults = [
        'admin_panel' => [
            'custom_interface_enabled' => false,
            'admin_bar_logo' => 0,
            'admin_bar_items' => [],
            'admin_bar_roles' => [],
        ],
        'menu_editor' => [
            'enabled' => false,
            'menu_order' => [],
            'hidden_items' => [],
            'renamed_items' => [],
            'icon_changes' => [],
            'groups' => [],
            'custom_items' => [],
            'apply_to_roles' => [],
        ],
        'utilities' => [
            'svg_upload_enabled' => false,
            'hide_admin_nags' => false,
            'hide_nags_roles' => [],
            'disable_comments_enabled' => false,
            'custom_login_url_enabled' => false,
            'custom_login_slug' => 'painel',
            'restrict_access_enabled' => false,
            'restrict_access_roles' => [],
            'restrict_access_only_current_user' => false,
            'restrict_access_user_id' => 0,
        ],
        // Calculado aqui (antes do loop criar wpat_utilities): numa reativação de
        // instalação antiga, migra a "Conversão para WebP" do Utilities. Também
        // detecta suporte a AVIF para o default de formatos.
        'images' => WPAT_Image_Optimizer::build_initial_options(),
    ];

    foreach ($defaults as $key => $value) {
        if (get_option('wpat_' . $key) === false) {
            add_option('wpat_' . $key, $value);
        }
    }

    flush_rewrite_rules();
});

register_deactivation_hook(__FILE__, function() {
    flush_rewrite_rules();
    // Cron diário de retenção do módulo Logs — reagendado sozinho ao reativar.
    wp_clear_scheduled_hook('wpat_logs_purge');
    // Segurança: para o cron de integridade e tira o bloco do uploads/.htaccess
    // (volta sozinho ao reativar, se a opção estiver ligada).
    if (class_exists('WPAT_Security')) {
        WPAT_Security::deactivate();
    }
});

add_action('plugins_loaded', 'wpat_init');

// Cópias duplicadas (zip sem a pasta wp-admin-toolkit/): protege a exclusão da outra
// cópia e avisa na tela de Plugins. Ver includes/class-duplicate-guard.php.
if (is_admin()) {
    WPAT_Duplicate_Guard::init();
}
