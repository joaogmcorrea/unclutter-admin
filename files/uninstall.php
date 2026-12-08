<?php
/**
 * Uninstall Unclutter Admin
 * 
 * Limpa todas as opções e dados do plugin quando desinstalado.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Outra cópia deste plugin instalada (o WP Admin Toolkit, nome antigo, ou uma cópia em
// Archive-xxxx/, de um zip sem a pasta unclutter-admin/)? Options, snippets e logs são os mesmos para todas as
// cópias: limpar aqui apagaria as configurações da que fica. Sai sem tocar em nada.
// (return, não exit: o WordPress ainda precisa apagar a pasta depois deste arquivo.)
if (!class_exists('WPAT_Duplicate_Guard')) {
    require_once __DIR__ . '/includes/class-duplicate-guard.php';
}
if (WPAT_Duplicate_Guard::find_other_copies(WP_UNINSTALL_PLUGIN)) {
    return;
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

// Módulo Imagens: apagar os sidecars (.webp/.avif) ANTES do meta que os lista.
// Os caminhos vêm do próprio meta (relativos ao uploads) e só é apagado o que for
// exatamente "<arquivo do anexo>.webp|.avif" dentro da pasta de uploads — nunca o
// original nem arquivo de outra origem. Lido em blocos por meta_id para não
// carregar a biblioteca inteira na memória.
$wpat_uploads = wp_get_upload_dir();
$wpat_basedir = (!empty($wpat_uploads['basedir']) && empty($wpat_uploads['error'])) ? realpath($wpat_uploads['basedir']) : false;
if ($wpat_basedir) {
    $wpat_last_meta_id = 0;
    do {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- limpeza no uninstall: varredura em blocos por meta_id, sem API do WP equivalente.
        $wpat_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id ASC LIMIT 500",
            '_wpat_img_optimized',
            $wpat_last_meta_id
        ));
        foreach ($wpat_rows as $wpat_row) {
            $wpat_last_meta_id = (int) $wpat_row->meta_id;
            $wpat_meta = maybe_unserialize($wpat_row->meta_value);
            if (!is_array($wpat_meta) || empty($wpat_meta['files']) || !is_array($wpat_meta['files'])) {
                continue;
            }
            foreach ($wpat_meta['files'] as $wpat_rel => $wpat_entry) {
                $wpat_rel = str_replace('\\', '/', (string) $wpat_rel);
                if ($wpat_rel === '' || $wpat_rel[0] === '/' || strpos('/' . $wpat_rel . '/', '/../') !== false || !is_array($wpat_entry)) {
                    continue;
                }
                foreach (['webp', 'avif'] as $wpat_ext) {
                    if (empty($wpat_entry[$wpat_ext])) {
                        continue; // 0 = nunca gravado (sem ganho, ignorado ou arquivo alheio)
                    }
                    $wpat_path = $wpat_basedir . '/' . $wpat_rel . '.' . $wpat_ext;
                    $wpat_real = realpath($wpat_path);
                    // Confere que continua dentro do uploads (symlinks) e que o nome é o do sidecar.
                    if ($wpat_real && strpos($wpat_real, $wpat_basedir . DIRECTORY_SEPARATOR) === 0
                        && basename($wpat_real) === basename($wpat_rel) . '.' . $wpat_ext) {
                        wp_delete_file($wpat_real);
                    }
                }
            }
        }
    } while (count($wpat_rows) === 500);
}
delete_post_meta_by_key('_wpat_img_optimized');
delete_post_meta_by_key('_wpat_img_exclude');

// Remover opções
delete_option('wpat_admin_panel');
delete_option('wpat_menu_editor');
delete_option('wpat_menu_editor_smart');
delete_option('wpat_utilities');
delete_option('wpat_smart_rename_enabled');
delete_option('wpat_slug_migrated');
delete_option('wpat_images');
delete_option('wpat_images_log');
delete_option('wpat_images_stats');
delete_option('wpat_images_force_since');

// Módulo Logs: tabela própria + options + cron de retenção (espelha
// WPAT_System_Logs::uninstall_cleanup(), já que o plugin não está carregado aqui).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- limpeza no uninstall: remove a tabela própria de logs do plugin.
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}wpat_logs");
delete_option('wpat_logs');
delete_option('wpat_logs_db_version');
wp_clear_scheduled_hook('wpat_logs_purge');

// Módulo Segurança: cron, bloco do uploads/.htaccess, options e user metas.
// O arquivo da classe não executa nada no escopo global — seguro incluir aqui.
if (!class_exists('WPAT_Security')) {
    require_once __DIR__ . '/includes/modules/class-security.php';
}
WPAT_Security::uninstall_cleanup();

// Módulo 2FA: option + user metas (segredos cifrados, códigos de recuperação,
// dispositivos lembrados) + travas. ATENÇÃO multisite: usermeta é da rede inteira.
delete_option('wpat_2fa');
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- limpeza no uninstall: remoção em massa por prefixo, sem API do WP equivalente.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like('_wpat_2fa_') . '%'));
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'wpat\_2fa\_lock\_%'");
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

// Remover transients conhecidos
delete_transient('wpat_admin_bar_nodes');
delete_transient('wpat_admin_bar_nodes_seen');
delete_transient('wpat_original_menu');
delete_transient('wpat_executing_snippet');
delete_transient('wpat_last_crash');

// Remover posts do tipo snippet. Consulta os IDs direto no $wpdb por post_type —
// 'post_status' => 'any' NÃO alcança o status custom wpat-error (não registrado
// neste contexto) nem trash/auto-draft, deixando snippets travados órfãos. Buscar
// por post_type pega todos os status. wp_delete_post remove o postmeta junto.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- limpeza no uninstall: busca por post_type para alcançar todos os status.
$wpat_snippet_ids = $wpdb->get_col($wpdb->prepare(
    "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s",
    'wpat_snippet'
));
foreach ($wpat_snippet_ids as $wpat_snippet_id) {
    wp_delete_post((int) $wpat_snippet_id, true);
}

// Remover terms da taxonomy de snippets
$wpat_snippet_terms = get_terms([
    'taxonomy' => 'wpat_snippet_tag',
    'hide_empty' => false,
    'fields' => 'ids',
]);

if (!is_wp_error($wpat_snippet_terms)) {
    foreach ($wpat_snippet_terms as $wpat_term_id) {
        wp_delete_term($wpat_term_id, 'wpat_snippet_tag');
    }
}

// Varre transients dinâmicos que persistem no options table: wpat_syntax_error_<id>
// (TTL 60s, mas linger até serem lidos) e qualquer transient wpat_* futuro.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- limpeza no uninstall: remoção em massa de transients por prefixo.
$wpdb->query(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_wpat\_%' OR option_name LIKE '\_transient\_timeout\_wpat\_%'"
);

// Travas de execução dos snippets single-use (wpat_su_lock_<id>). Normalmente são
// apagadas logo após a execução, mas um fatal no meio do eval pode deixar uma órfã.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- limpeza no uninstall: remoção em massa de travas por prefixo.
$wpdb->query(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'wpat\_su\_lock\_%'"
);

// Limpar cache
wp_cache_flush();
