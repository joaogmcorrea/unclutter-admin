<?php
/**
 * Plugin Name: Unclutter Admin
 * Plugin URI: https://github.com/joaogmcorrea/unclutter-admin
 * Update URI: https://github.com/joaogmcorrea/unclutter-admin
 * Description: Menu editor, image optimization, activity logs, login security and two-factor authentication for the WordPress admin, in one plugin.
 * Version: 1.4.0
 * Author: João Correa
 * Author URI: https://joaocorrea.design
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: unclutter-admin
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

// Outra cópia ativa (ex.: o WP Admin Toolkit, nome antigo deste plugin): carregar o
// código duas vezes daria erro, então só uma roda por request.
require_once __DIR__ . '/includes/active-copies.php';

if (file_exists(__DIR__ . '/includes/retire-other-copies.php')) {
    // Edição do GitHub: se a outra já carregou, esta só a desativa (na própria ativação
    // ou no próximo acesso ao admin) e assume no request seguinte.
    require_once __DIR__ . '/includes/retire-other-copies.php';
    if (defined('WPAT_VERSION')) {
        register_activation_hook(__FILE__, function () {
            wpat_retire_other_copies(plugin_basename(__FILE__));
        });
        add_action('admin_init', function () {
            if (current_user_can('activate_plugins')) {
                wpat_retire_other_copies(plugin_basename(__FILE__));
            }
        });
        return;
    }
} elseif (defined('WPAT_VERSION') || wpat_find_active_copies(plugin_basename(__FILE__), ['wp-admin-toolkit.php'])) {
    // Edição do WordPress.org: esta cópia fica em espera e quem desativa a outra é o
    // usuário. Cede a vez ao WP Admin Toolkit mesmo quando carrega antes dele (ordem
    // alfabética), porque ele não confere se o código já foi carregado.
    add_action('pre_current_active_plugins', function () {
        wpat_render_active_copy_notice(plugin_basename(__FILE__));
    });
    return;
}

define('WPAT_VERSION', '1.4.0');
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


register_activation_hook(__FILE__, function() {
    $defaults = [
        'admin_panel' => [
            'custom_interface_enabled' => false,
            'admin_bar_logo' => 0,
            'admin_bar_items' => [],
            'admin_bar_roles' => [],
            'admin_bar_roles_all' => false,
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

// Interface em inglês no código; o português (pt_BR) vem em languages/. No init, e não
// antes: carregar no plugins_loaded resolveria o usuário atual cedo demais.
add_action('init', function () {
    // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- traduções embutidas no plugin; o WordPress só carrega sozinho as do diretório.
    load_plugin_textdomain('unclutter-admin', false, dirname(plugin_basename(__FILE__)) . '/languages');
}, 0);

// Closure, não função global: a cópia antiga (WP Admin Toolkit) declara wpat_init().
add_action('plugins_loaded', function () {
    WPAT_Core::get_instance();
});

// Cópias duplicadas (o WP Admin Toolkit antigo ou um zip sem a pasta unclutter-admin/):
// avisa na tela de Plugins e, na edição do GitHub, desativa a outra cópia ativa e protege
// a exclusão dela. Ver includes/class-duplicate-guard.php.
if (is_admin()) {
    WPAT_Duplicate_Guard::init();
}
