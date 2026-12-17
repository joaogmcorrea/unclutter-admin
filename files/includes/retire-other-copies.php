<?php
/**
 * Desativação automática das outras cópias — só na edição do GitHub.
 *
 * Nos sites que vêm do "WP Admin Toolkit", ativar o Unclutter Admin já desativa o
 * antigo. O diretório do WordPress.org não aceita um plugin desativar outro: a edição
 * de lá (_docs/empacotar-wporg.sh) sai sem este arquivo, e o arquivo principal mostra
 * um aviso com o botão "Desativar" (active-copies.php).
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('wpat_retire_other_copies')) {
    /**
     * As options e tabelas (prefixo wpat_) são as mesmas: nada se perde. Silencioso: o
     * hook de desativação da cópia antiga não roda (ele desligaria crons e o bloqueio do
     * uploads que esta cópia usa).
     *
     * @param string $keep basename desta cópia
     * @return string[] basenames desativados
     */
    function wpat_retire_other_copies($keep) {
        $retire = array_keys(wpat_find_active_copies($keep));
        if ($retire) {
            if (!function_exists('deactivate_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            deactivate_plugins($retire, true);
        }
        return $retire;
    }
}
