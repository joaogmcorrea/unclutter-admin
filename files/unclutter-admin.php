<?php
/**
 * Plugin Name: Unclutter Admin
 * Plugin URI: https://github.com/joaogmcorrea/unclutter-admin
 * Description: Ferramenta unificada para customização do painel administrativo do WordPress.
 * Version: 1.3.0
 * Author: João Correa
 * Author URI: https://joaocorrea.design
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: unclutter-admin
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('wpat_retire_other_copies')) {
    /**
     * Desativa as outras cópias ativas deste plugin — em especial o "WP Admin Toolkit",
     * nome antigo dele (pasta wp-admin-toolkit/). As options e tabelas (prefixo wpat_)
     * são as mesmas: nada se perde. Silencioso: o hook de desativação da cópia antiga
     * não roda (ele desligaria crons e o bloqueio do uploads que esta cópia usa).
     *
     * @param string $keep basename desta cópia
     * @return string[] basenames desativados
     */
    function wpat_retire_other_copies($keep) {
        $candidates = [];
        foreach ((array) get_option('active_plugins', []) as $plugin) {
            if (is_string($plugin) && $plugin !== $keep && in_array(basename($plugin), ['unclutter-admin.php', 'wp-admin-toolkit.php'], true)) {
                $candidates[] = $plugin;
            }
        }
        if (!$candidates) {
            return [];
        }
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $installed = get_plugins();
        $retire    = [];
        foreach ($candidates as $plugin) {
            if (isset($installed[$plugin]['Name']) && in_array($installed[$plugin]['Name'], ['Unclutter Admin', 'WP Admin Toolkit'], true)) {
                $retire[] = $plugin;
            }
        }
        if ($retire) {
            deactivate_plugins($retire, true);
        }
        return $retire;
    }
}

// Outra cópia (ex.: o WP Admin Toolkit antigo) já carregou o código neste request —
// acontece ao ativar esta com a antiga ainda ativa. Carregar de novo daria fatal error:
// esta cópia só desativa a outra (na própria ativação ou no próximo acesso ao admin)
// e assume a partir do request seguinte, com as mesmas configurações.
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

define('WPAT_VERSION', '1.3.0');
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

// Closure, não função global: a cópia antiga (WP Admin Toolkit) declara wpat_init().
add_action('plugins_loaded', function () {
    WPAT_Core::get_instance();
});

// Cópias duplicadas (o WP Admin Toolkit antigo ou um zip sem a pasta unclutter-admin/):
// desativa a outra cópia se as duas estiverem ativas, avisa na tela de Plugins e, na
// edição do GitHub, protege a exclusão dela. Ver includes/class-duplicate-guard.php.
if (is_admin()) {
    WPAT_Duplicate_Guard::init();
}
