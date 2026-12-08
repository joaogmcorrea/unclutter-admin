<?php
/**
 * Proteção contra cópias duplicadas do plugin.
 *
 * Um zip sem pasta raiz (ex.: o "Comprimir" do Finder) faz o WordPress instalar o
 * plugin numa pasta com o nome do zip (Archive-xxxx/). O zip oficial traz a pasta
 * wp-admin-toolkit/, então a primeira atualização desses sites instala uma SEGUNDA
 * cópia em vez de substituir. As configurações são as mesmas para todas as cópias
 * (options wpat_*, snippets, logs), mas o uninstall.php de qualquer cópia apaga tudo:
 * excluir a cópia velha apagava os ajustes da nova.
 *
 * Três defesas:
 * 1. uninstall.php não limpa nada se houver outra cópia instalada (find_other_copies).
 * 2. Com esta cópia ativa, a exclusão de OUTRA cópia tem o uninstall.php dela removido
 *    pouco antes de o WordPress incluí-lo (pre_uninstall_plugin) — a pasta é apagada
 *    logo em seguida. Protege a exclusão das cópias antigas, cujo uninstall.php não
 *    tem a defesa 1. Sem conseguir remover, interrompe a exclusão (fail closed).
 * 3. Aviso na tela de Plugins quando há outra cópia instalada.
 *
 * O arquivo não executa nada no escopo global: o uninstall.php o inclui.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPAT_Duplicate_Guard {

    const MAIN_FILE = 'wp-admin-toolkit.php';
    const NAME      = 'WP Admin Toolkit';
    // Nomes do mesmo código: a edição do diretório do WordPress.org se chama "Site Admin Toolkit".
    const NAMES     = ['WP Admin Toolkit', 'Site Admin Toolkit'];

    public static function init() {
        add_action('pre_uninstall_plugin', [__CLASS__, 'protect_other_copy_uninstall'], 1);
        // Só na tela de Plugins, antes da lista. Fora do admin_notices de propósito:
        // o "Ocultar Admin Notices" (Utilities) esvazia esse hook.
        add_action('pre_current_active_plugins', [__CLASS__, 'render_notice']);
    }

    /**
     * É uma cópia deste plugin? Arquivo principal wp-admin-toolkit.php numa pasta
     * própria + nome do header. O nome da pasta não importa (é o que varia).
     *
     * @param string     $basename ex.: "Archive-abc/wp-admin-toolkit.php"
     * @param array|null $data     header já lido (get_plugins); null = ler do disco
     */
    public static function is_copy($basename, $data = null) {
        $basename = str_replace('\\', '/', (string) $basename);
        if (basename($basename) !== self::MAIN_FILE || dirname($basename) === '.') {
            return false;
        }
        if ($data === null) {
            $file = WP_PLUGIN_DIR . '/' . $basename;
            if (!is_readable($file)) {
                return false;
            }
            if (!function_exists('get_plugin_data')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $data = get_plugin_data($file, false, false);
        }
        return isset($data['Name']) && in_array($data['Name'], self::NAMES, true);
    }

    /**
     * Outras cópias instaladas, exceto $exclude.
     *
     * @return array basename => versão
     */
    public static function find_other_copies($exclude) {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $copies = [];
        foreach (get_plugins() as $basename => $data) {
            if ($basename !== $exclude && self::is_copy($basename, $data)) {
                $copies[$basename] = isset($data['Version']) ? $data['Version'] : '';
            }
        }
        return $copies;
    }

    /**
     * pre_uninstall_plugin: a exclusão de OUTRA cópia não pode rodar o uninstall.php
     * dela — ele apagaria as configurações que esta cópia (ativa) está usando.
     * O WordPress só inclui o uninstall.php se o arquivo existir (checado depois
     * deste hook); a pasta inteira é apagada em seguida pelo próprio delete_plugins().
     */
    public static function protect_other_copy_uninstall($plugin) {
        $file = plugin_basename($plugin);
        if ($file === WPAT_BASENAME || !self::is_copy($file)) {
            return;
        }
        $uninstall = WP_PLUGIN_DIR . '/' . dirname($file) . '/uninstall.php';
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
            __('WP Admin Toolkit: a exclusão de %s foi interrompida para não apagar as configurações da cópia ativa. Apague essa pasta pelo gerenciador de arquivos da hospedagem.', 'wp-admin-toolkit'),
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

    /** Aviso na tela de Plugins quando há outra cópia deste plugin instalada. */
    public static function render_notice() {
        if (!current_user_can('delete_plugins') || !WPAT_Core::user_can_access_plugin()) {
            return;
        }
        $copies = self::find_other_copies(WPAT_BASENAME);
        if (!$copies) {
            return;
        }
        $items = [];
        foreach ($copies as $basename => $version) {
            $items[] = '<code>' . esc_html(dirname($basename) . '/') . '</code>'
                . ($version !== '' ? ' (' . esc_html(sprintf(
                    /* translators: %s: número da versão da outra cópia do plugin */
                    __('versão %s', 'wp-admin-toolkit'),
                    $version
                )) . ')' : '');
        }
        echo '<div class="notice notice-warning"><p><strong>WP Admin Toolkit:</strong> '
            . wp_kses(
                sprintf(
                    /* translators: %s: lista de pastas */
                    esc_html__('há outra cópia deste plugin instalada em %s — normalmente de um zip sem a pasta wp-admin-toolkit/. Pode excluí-la pelo link "Excluir": com esta cópia ativa, as configurações são mantidas.', 'wp-admin-toolkit'),
                    implode(', ', $items)
                ),
                ['code' => []]
            )
            . '</p></div>';
    }
}
