<?php
/**
 * Uninstall WP Admin Toolkit
 * 
 * Limpa todas as opções e dados do plugin quando desinstalado.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// NOTA: em multisite esta limpeza roda só para o site que desinstala. Uma limpeza
// por-rede exigiria iterar get_sites() — o plugin é documentado como single-site.

// Em contexto de uninstall o plugin NÃO está carregado, então o CPT/taxonomy
// não estão registrados. get_terms exige registro pra funcionar. Registramos
// localmente só pra permitir a limpeza.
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

// Remover transients conhecidos
delete_transient('wpat_admin_bar_nodes');
delete_transient('wpat_original_menu');
delete_transient('wpat_executing_snippet');
delete_transient('wpat_last_crash');

// Remover posts do tipo snippet. Consulta os IDs direto no $wpdb por post_type —
// 'post_status' => 'any' NÃO alcança o status custom wpat-error (não registrado
// neste contexto) nem trash/auto-draft, deixando snippets travados órfãos. Buscar
// por post_type pega todos os status. wp_delete_post remove o postmeta junto.
$snippet_ids = $wpdb->get_col($wpdb->prepare(
    "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s",
    'wpat_snippet'
));
foreach ($snippet_ids as $snippet_id) {
    wp_delete_post((int) $snippet_id, true);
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

// Varre transients dinâmicos que persistem no options table: wpat_syntax_error_<id>
// (TTL 60s, mas linger até serem lidos) e qualquer transient wpat_* futuro.
$wpdb->query(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_wpat\_%' OR option_name LIKE '\_transient\_timeout\_wpat\_%'"
);

// Limpar cache
wp_cache_flush();
