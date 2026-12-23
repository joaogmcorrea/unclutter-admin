<?php
/**
 * Proteção contra cópias duplicadas do plugin.
 *
 * Cópias possíveis: o "WP Admin Toolkit" (nome antigo deste plugin, pasta
 * wp-admin-toolkit/, arquivo wp-admin-toolkit.php) e zips sem pasta raiz (o
 * "Comprimir" do Finder), que o WordPress instala numa pasta com o nome do zip
 * (Archive-xxxx/). As configurações são as mesmas para todas as cópias (options
 * wpat_*, snippets, logs), mas o uninstall.php de qualquer cópia apaga tudo.
 *
 * Defesas:
 * 1. uninstall.php não limpa nada se houver outra cópia instalada (find_other_copies).
 * 2. Duas cópias ativas: só uma carrega (arquivo principal + active-copies.php). Na
 *    edição do WordPress.org, um aviso pede ao usuário para desativar a outra; na do
 *    GitHub, ela é desativada sozinha (retire-other-copies.php).
 * 3. Aviso na tela de Plugins quando há outra cópia instalada.
 * 4. Só na edição do GitHub: class-legacy-copy-guard.php protege a exclusão das
 *    cópias antigas, cujo uninstall.php não tem a defesa 1 para o nome novo.
 *
 * O arquivo não executa nada no escopo global: o uninstall.php o inclui.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPAT_Duplicate_Guard {

    // Arquivos principais e nomes do mesmo código, do atual para o antigo.
    const MAIN_FILES = ['unclutter-admin.php', 'wp-admin-toolkit.php'];
    const NAMES      = ['Unclutter Admin', 'WP Admin Toolkit'];

    public static function init() {
        // Só na tela de Plugins, antes da lista. Fora do admin_notices de propósito:
        // o "Ocultar Admin Notices" (Utilities) esvazia esse hook.
        add_action('pre_current_active_plugins', [__CLASS__, 'render_notice']);
        if (class_exists('WPAT_Legacy_Copy_Guard')) {
            WPAT_Legacy_Copy_Guard::init();
        }
    }

    /**
     * É uma cópia deste plugin? Arquivo principal conhecido numa pasta própria + nome
     * do header. O nome da pasta não importa (é o que varia).
     *
     * @param string     $basename ex.: "wp-admin-toolkit/wp-admin-toolkit.php"
     * @param array|null $data     header já lido (get_plugins); null = procurar em get_plugins()
     */
    public static function is_copy($basename, $data = null) {
        $basename = str_replace('\\', '/', (string) $basename);
        if (!in_array(basename($basename), self::MAIN_FILES, true) || dirname($basename) === '.') {
            return false;
        }
        if ($data === null) {
            if (!function_exists('get_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $plugins = get_plugins();
            $data    = isset($plugins[$basename]) ? $plugins[$basename] : [];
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
                    /* translators: %s: version number of the other copy of the plugin */
                    __('version %s', 'unclutter-admin'),
                    $version
                )) . ')' : '');
        }
        $how = class_exists('WPAT_Legacy_Copy_Guard')
            ? esc_html__('You can delete it with the "Delete" link: while this copy is active, the settings are kept.', 'unclutter-admin')
            : esc_html__('To avoid losing the settings, delete its folder with your hosting file manager instead of the "Delete" link (the other copy\'s uninstaller would erase the shared settings).', 'unclutter-admin');
        echo '<div class="notice notice-warning"><p><strong>Unclutter Admin:</strong> '
            . wp_kses(
                sprintf(
                    /* translators: %s: list of folders */
                    esc_html__('there is another copy of this plugin installed in %s: either WP Admin Toolkit (this plugin\'s former name) or a zip without the unclutter-admin/ folder.', 'unclutter-admin'),
                    implode(', ', $items)
                ),
                ['code' => []]
            )
            . ' ' . $how // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- já escapado com esc_html__ acima.
            . '</p></div>';
    }
}
