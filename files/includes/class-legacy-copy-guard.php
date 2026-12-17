<?php
/**
 * Exclusão segura das cópias antigas — só na edição do GitHub.
 *
 * Os sites que vêm do "WP Admin Toolkit" (nome antigo) ficam com a pasta antiga
 * instalada depois de migrar. O uninstall.php dela não reconhece o Unclutter Admin
 * como outra cópia e apagaria as configurações compartilhadas (options wpat_*,
 * snippets, logs). Com esta cópia ativa, a exclusão de OUTRA cópia tem o
 * uninstall.php dela removido pouco antes de o WordPress incluí-lo
 * (pre_uninstall_plugin) — a pasta é apagada logo em seguida pelo próprio
 * delete_plugins(). Sem conseguir remover, interrompe a exclusão (fail closed).
 *
 * A edição do diretório do WordPress.org (_docs/empacotar-wporg.sh) sai sem este
 * arquivo: lá não há instalações antigas, e o aviso da tela de Plugins orienta a
 * apagar a pasta pela hospedagem.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPAT_Legacy_Copy_Guard {

    public static function init() {
        add_action('admin_init', [__CLASS__, 'retire_other_active_copies']);
        add_action('pre_uninstall_plugin', [__CLASS__, 'protect_other_copy_uninstall'], 1);
    }

    /** admin_init: duas cópias ativas → desativa a outra (as configurações são as mesmas). */
    public static function retire_other_active_copies() {
        if (current_user_can('activate_plugins') && function_exists('wpat_retire_other_copies')) {
            wpat_retire_other_copies(WPAT_BASENAME);
        }
    }

    public static function protect_other_copy_uninstall($plugin) {
        $file = plugin_basename($plugin);
        if ($file === WPAT_BASENAME || !WPAT_Duplicate_Guard::is_copy($file)) {
            return;
        }
        $dir       = trailingslashit(dirname(WPAT_PATH)) . dirname($file);
        $uninstall = $dir . '/uninstall.php';
        if (!file_exists($uninstall)) {
            return;
        }

        // delete_plugins() já inicializou o WP_Filesystem antes de desinstalar.
        global $wp_filesystem;
        if (is_object($wp_filesystem) && method_exists($wp_filesystem, 'wp_plugins_dir')) {
            $wp_filesystem->delete(trailingslashit($wp_filesystem->wp_plugins_dir()) . dirname($file) . '/uninstall.php');
        }
        clearstatcache(true, $uninstall);
        if (file_exists($uninstall)) {
            wp_delete_file($uninstall);
            clearstatcache(true, $uninstall);
        }
        if (!file_exists($uninstall)) {
            return;
        }

        // Fail closed: sem conseguir neutralizar, para ANTES de o WordPress incluir o arquivo.
        $msg = sprintf(
            /* translators: %s: pasta da outra cópia */
            __('Unclutter Admin: a exclusão de %s foi interrompida para não apagar as configurações da cópia ativa. Apague essa pasta pelo gerenciador de arquivos da hospedagem.', 'unclutter-admin'),
            dirname($file) . '/'
        );
        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            wp_send_json_error([
                'delete'       => 'plugin',
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- roda dentro de pre_uninstall_plugin, depois que o wp_ajax_delete_plugin() do core já validou o nonce 'updates'; só ecoa o slug na resposta de erro.
                'slug'         => isset($_POST['slug']) ? sanitize_key(wp_unslash($_POST['slug'])) : '',
                'plugin'       => $file,
                'errorMessage' => $msg,
            ]);
        }
        wp_die(esc_html($msg), '', ['response' => 409, 'back_link' => true]);
    }
}
