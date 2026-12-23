<?php
/**
 * Cópias ATIVAS deste plugin: o "WP Admin Toolkit" (nome antigo, pasta wp-admin-toolkit/)
 * ou outra pasta com o mesmo código (zip sem a pasta unclutter-admin/).
 *
 * Funções, não classe: o arquivo principal as usa antes do autoloader, quando a outra
 * cópia pode já ter declarado as classes WPAT_*. O function_exists existe pelo mesmo
 * motivo — duas cópias incluem este arquivo no mesmo request.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('wpat_find_active_copies')) {
    /**
     * Outras cópias ativas, exceto $keep. Confere o arquivo principal e o nome do header.
     *
     * @param string $keep       basename desta cópia
     * @param array  $main_files nomes de arquivo principal aceitos
     * @return array basename => nome do plugin
     */
    function wpat_find_active_copies($keep, $main_files = ['unclutter-admin.php', 'wp-admin-toolkit.php']) {
        $plugins_dir = dirname(__DIR__, 2);
        $found       = [];
        foreach ((array) get_option('active_plugins', []) as $plugin) {
            if (!is_string($plugin) || $plugin === $keep || !in_array(basename($plugin), $main_files, true)) {
                continue;
            }
            $file = $plugins_dir . '/' . $plugin;
            if (!is_readable($file)) {
                continue;
            }
            $header = get_file_data($file, ['Name' => 'Plugin Name']);
            if (in_array($header['Name'], ['Unclutter Admin', 'WP Admin Toolkit'], true)) {
                $found[$plugin] = $header['Name'];
            }
        }
        return $found;
    }
}

if (!function_exists('wpat_render_active_copy_notice')) {
    /**
     * Aviso na tela de Plugins: esta cópia está em espera e assume quando o usuário
     * desativar a outra. O botão é o link "Desativar" do próprio WordPress.
     *
     * @param string $keep basename desta cópia
     */
    function wpat_render_active_copy_notice($keep) {
        foreach (wpat_find_active_copies($keep) as $plugin => $name) {
            if (!current_user_can('deactivate_plugin', $plugin)) {
                continue;
            }
            $url = wp_nonce_url(
                self_admin_url('plugins.php?action=deactivate&plugin=' . rawurlencode($plugin)),
                'deactivate-plugin_' . $plugin
            );
            echo '<div class="notice notice-warning"><p><strong>Unclutter Admin:</strong> ';
            printf(
                /* translators: 1: plugin name, 2: plugin folder */
                esc_html__('%1$s (folder %2$s) is another copy of this plugin and is also active. Unclutter Admin stays on standby until you deactivate it, then takes over with the same settings. Deactivate it, but do not delete it yet: first read the notice that appears next.', 'unclutter-admin'),
                esc_html($name),
                '<code>' . esc_html(dirname($plugin) . '/') . '</code>'
            );
            echo '</p><p><a class="button button-primary" href="' . esc_url($url) . '">';
            /* translators: %s: plugin name */
            printf(esc_html__('Deactivate %s', 'unclutter-admin'), esc_html($name));
            echo '</a></p></div>';
        }
    }
}
