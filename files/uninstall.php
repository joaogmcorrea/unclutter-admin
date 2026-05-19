<?php
/**
 * Uninstall WP Admin Toolkit
 * 
 * Limpa todas as opções e dados do plugin quando desinstalado.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Remover opções
delete_option('wpat_admin_panel');
delete_option('wpat_menu_editor');
delete_option('wpat_utilities');

// Remover transients
delete_transient('wpat_admin_bar_nodes');

// Remover posts do tipo snippet (Fase 4)
$snippets = get_posts([
    'post_type' => 'wpat_snippet',
    'posts_per_page' => -1,
    'post_status' => 'any',
    'fields' => 'ids',
]);

foreach ($snippets as $snippet_id) {
    wp_delete_post($snippet_id, true);
}

// Limpar cache
wp_cache_flush();
