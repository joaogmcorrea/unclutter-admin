<?php
/**
 * Uninstall WP Admin Toolkit
 * 
 * Limpa todas as opções e dados do plugin quando desinstalado.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Em contexto de uninstall o plugin NÃO está carregado, então o CPT/taxonomy
// não estão registrados. get_posts/get_terms exigem registro pra funcionar
// (WP_Query::parse_query chama post_type_exists). Registramos localmente
// só pra permitir a limpeza.
if (!post_type_exists('wpat_snippet')) {
    register_post_type('wpat_snippet', [
        'public' => false,
        'show_ui' => false,
    ]);
}
if (!taxonomy_exists('wpat_snippet_tag')) {
    register_taxonomy('wpat_snippet_tag', 'wpat_snippet', [
        'public' => false,
        'show_ui' => false,
    ]);
}

// Remover opções
delete_option('wpat_admin_panel');
delete_option('wpat_menu_editor');
delete_option('wpat_menu_editor_smart');
delete_option('wpat_utilities');
delete_option('wpat_smart_rename_enabled');

// Remover transients
delete_transient('wpat_admin_bar_nodes');
delete_transient('wpat_original_menu');

// Remover posts do tipo snippet
$snippets = get_posts([
    'post_type' => 'wpat_snippet',
    'posts_per_page' => -1,
    'post_status' => 'any',
    'fields' => 'ids',
]);

foreach ($snippets as $snippet_id) {
    wp_delete_post($snippet_id, true);
}

// Remover terms da taxonomy de snippets
$snippet_terms = get_terms([
    'taxonomy' => 'wpat_snippet_tag',
    'hide_empty' => false,
    'fields' => 'ids',
]);

if (!is_wp_error($snippet_terms)) {
    foreach ($snippet_terms as $term_id) {
        wp_delete_term($term_id, 'wpat_snippet_tag');
    }
}

// Transients do módulo Snippets
delete_transient('wpat_executing_snippet');
delete_transient('wpat_last_crash');

// Limpar cache
wp_cache_flush();
