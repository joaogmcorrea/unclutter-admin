<?php
/**
 * Template parcial: Snippets (lista)
 *
 * Renderizado dentro de .wpat-wrap > .wpat-content > .wpat-main pelo admin-page.php.
 * NÃO abrir wrapper .wpat-wrap aqui.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$snippets = get_posts( [
    'post_type'      => WPAT_Snippets::CPT,
    'post_status'    => [ 'publish', 'draft', WPAT_Snippets::STATUS_ERROR ],
    'posts_per_page' => -1,
    'orderby'        => 'title',
    'order'          => 'ASC',
] );

$all_tags = get_terms( [
    'taxonomy'   => WPAT_Snippets::TAXONOMY,
    'hide_empty' => false,
] );
if ( is_wp_error( $all_tags ) ) {
    $all_tags = [];
}

$add_new_url  = admin_url( 'post-new.php?post_type=' . WPAT_Snippets::CPT );
// Mesma regra do engine (constante, ?wpat_safe_mode=1 ou a flag de 15 min do usuário).
$snippets_module = WPAT_Core::get_instance()->get_module( 'snippets' );
$is_safe_mode    = $snippets_module ? $snippets_module->is_safe_mode() : WPAT_Snippets::is_safe_mode_constant();

$scope_labels = [
    'everywhere' => __( 'Em todo lugar', 'wp-admin-toolkit' ),
    'frontend'   => __( 'Frontend', 'wp-admin-toolkit' ),
    'admin'      => __( 'Admin', 'wp-admin-toolkit' ),
    'single-use' => __( 'Uso único', 'wp-admin-toolkit' ),
];

// Snippets v2: php | css | js (meta _wpat_type ausente = php).
$type_labels = WPAT_Snippets::get_type_labels();
?>

<div class="wpat-section wpat-snippets-list">

    <?php if ( $is_safe_mode ) : ?>
        <div class="wpat-banner wpat-banner-warning">
            <?php echo wp_kses_post( WPAT_Snippets::get_safe_mode_message() ); ?>
        </div>
    <?php endif; ?>

    <div class="wpat-snippets-header">
        <div>
            <p class="wpat-section-description">
                <?php esc_html_e( 'Adicione e gerencie snippets de PHP, CSS e JavaScript. Substitui edição manual do functions.php.', 'wp-admin-toolkit' ); ?>
            </p>
        </div>
        <a href="<?php echo esc_url( $add_new_url ); ?>" class="button button-primary wpat-snippets-add">
            <span class="dashicons dashicons-plus-alt2"></span>
            <?php esc_html_e( 'Adicionar Novo', 'wp-admin-toolkit' ); ?>
        </a>
    </div>

    <div class="wpat-snippets-toolbar">
        <input
            type="search"
            class="wpat-snippets-search"
            placeholder="<?php esc_attr_e( 'Buscar snippets...', 'wp-admin-toolkit' ); ?>"
        />
        <select class="wpat-snippets-filter-type">
            <option value=""><?php esc_html_e( 'Todos os tipos', 'wp-admin-toolkit' ); ?></option>
            <?php foreach ( $type_labels as $val => $label ) : ?>
                <option value="<?php echo esc_attr( $val ); ?>"><?php echo esc_html( $label ); ?></option>
            <?php endforeach; ?>
        </select>
        <select class="wpat-snippets-filter-scope">
            <option value=""><?php esc_html_e( 'Todos os escopos', 'wp-admin-toolkit' ); ?></option>
            <?php foreach ( $scope_labels as $val => $label ) : ?>
                <option value="<?php echo esc_attr( $val ); ?>"><?php echo esc_html( $label ); ?></option>
            <?php endforeach; ?>
        </select>
        <select class="wpat-snippets-filter-tag">
            <option value=""><?php esc_html_e( 'Todas as tags', 'wp-admin-toolkit' ); ?></option>
            <?php foreach ( $all_tags as $tag ) : ?>
                <option value="<?php echo esc_attr( $tag->slug ); ?>"><?php echo esc_html( $tag->name ); ?></option>
            <?php endforeach; ?>
        </select>
    </div>

    <?php if ( empty( $snippets ) ) : ?>

        <div class="wpat-empty-state">
            <span class="dashicons dashicons-editor-code"></span>
            <h4><?php esc_html_e( 'Nenhum snippet criado ainda', 'wp-admin-toolkit' ); ?></h4>
            <p><?php esc_html_e( 'Clique em "Adicionar Novo" para começar, ou importe um arquivo JSON abaixo.', 'wp-admin-toolkit' ); ?></p>
        </div>

    <?php else : ?>

        <table class="wpat-snippets-table widefat">
            <thead>
                <tr>
                    <th class="check-column"><input type="checkbox" class="wpat-snippets-select-all" /></th>
                    <th><?php esc_html_e( 'Nome', 'wp-admin-toolkit' ); ?></th>
                    <th><?php esc_html_e( 'Tipo', 'wp-admin-toolkit' ); ?></th>
                    <th><?php esc_html_e( 'Escopo', 'wp-admin-toolkit' ); ?></th>
                    <th><?php esc_html_e( 'Tags', 'wp-admin-toolkit' ); ?></th>
                    <th><?php esc_html_e( 'Ativo', 'wp-admin-toolkit' ); ?></th>
                    <th><?php esc_html_e( 'Ações', 'wp-admin-toolkit' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $snippets as $s ) :
                    $type      = WPAT_Snippets::get_snippet_type( $s->ID );
                    $scope     = get_post_meta( $s->ID, '_wpat_scope', true ) ?: 'everywhere';
                    // single-use só vale pra PHP; dado legado em CSS/JS roda como everywhere
                    // (mesma coerção do engine), então é isso que a lista mostra e filtra.
                    if ( $type !== WPAT_Snippets::TYPE_PHP && $scope === 'single-use' ) {
                        $scope = 'everywhere';
                    }
                    $last_err  = get_post_meta( $s->ID, '_wpat_last_error', true );
                    $tag_objs  = wp_get_post_terms( $s->ID, WPAT_Snippets::TAXONOMY );
                    $tag_names = is_wp_error( $tag_objs ) ? [] : wp_list_pluck( $tag_objs, 'name' );
                    $tag_slugs = is_wp_error( $tag_objs ) ? [] : wp_list_pluck( $tag_objs, 'slug' );
                    $edit_url  = get_edit_post_link( $s->ID );
                    $is_active = ( $s->post_status === 'publish' );
                    $is_error  = ( $s->post_status === WPAT_Snippets::STATUS_ERROR );
                    $scope_lbl = $scope_labels[ $scope ] ?? $scope;
                ?>
                <tr class="wpat-snippet-row <?php echo $is_error ? 'is-error' : ''; ?>"
                    data-id="<?php echo esc_attr( $s->ID ); ?>"
                    data-type="<?php echo esc_attr( $type ); ?>"
                    data-scope="<?php echo esc_attr( $scope ); ?>"
                    data-tags="<?php echo esc_attr( implode( ',', $tag_slugs ) ); ?>"
                    data-title="<?php echo esc_attr( function_exists( 'mb_strtolower' ) ? mb_strtolower( $s->post_title, 'UTF-8' ) : strtolower( $s->post_title ) ); ?>">
                    <td class="check-column">
                        <input type="checkbox" class="wpat-snippet-checkbox" value="<?php echo esc_attr( $s->ID ); ?>" />
                    </td>
                    <td class="wpat-snippet-name">
                        <a href="<?php echo esc_url( $edit_url ); ?>"><strong><?php echo esc_html( $s->post_title ); ?></strong></a>
                        <?php if ( $is_error ) : ?>
                            <span class="wpat-badge wpat-badge-error" title="<?php echo esc_attr( $last_err ); ?>">
                                <?php esc_html_e( 'Erro', 'wp-admin-toolkit' ); ?>
                            </span>
                        <?php endif; ?>
                        <?php if ( $s->post_excerpt ) : ?>
                            <p class="wpat-snippet-description"><?php echo esc_html( wp_trim_words( $s->post_excerpt, 18 ) ); ?></p>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="wpat-badge wpat-badge-type wpat-badge-type-<?php echo esc_attr( $type ); ?>">
                            <?php echo esc_html( $type_labels[ $type ] ?? $type ); ?>
                        </span>
                    </td>
                    <td>
                        <span class="wpat-badge wpat-badge-scope wpat-badge-<?php echo esc_attr( $scope ); ?>">
                            <?php echo esc_html( $scope_lbl ); ?>
                        </span>
                    </td>
                    <td>
                        <?php if ( empty( $tag_names ) ) : ?>
                            <span class="wpat-muted">—</span>
                        <?php else : ?>
                            <?php foreach ( $tag_names as $tn ) : ?>
                                <span class="wpat-tag-chip"><?php echo esc_html( $tn ); ?></span>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </td>
                    <td>
                        <label class="wpat-toggle">
                            <input type="checkbox" class="wpat-snippet-toggle" data-id="<?php echo esc_attr( $s->ID ); ?>" <?php checked( $is_active ); ?> />
                            <span class="wpat-toggle-slider"></span>
                        </label>
                    </td>
                    <td>
                        <a href="<?php echo esc_url( $edit_url ); ?>" class="wpat-icon-button" title="<?php esc_attr_e( 'Editar', 'wp-admin-toolkit' ); ?>">
                            <span class="dashicons dashicons-edit"></span>
                        </a>
                        <button type="button" class="wpat-icon-button wpat-snippet-delete" data-id="<?php echo esc_attr( $s->ID ); ?>" title="<?php esc_attr_e( 'Deletar', 'wp-admin-toolkit' ); ?>">
                            <span class="dashicons dashicons-trash"></span>
                        </button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="wpat-bulk-actions">
            <select class="wpat-bulk-action-select">
                <option value=""><?php esc_html_e( 'Ação em lote', 'wp-admin-toolkit' ); ?></option>
                <option value="activate"><?php esc_html_e( 'Ativar selecionados', 'wp-admin-toolkit' ); ?></option>
                <option value="deactivate"><?php esc_html_e( 'Desativar selecionados', 'wp-admin-toolkit' ); ?></option>
                <option value="export"><?php esc_html_e( 'Exportar selecionados', 'wp-admin-toolkit' ); ?></option>
                <option value="delete"><?php esc_html_e( 'Deletar selecionados', 'wp-admin-toolkit' ); ?></option>
            </select>
            <button type="button" class="button wpat-bulk-apply">
                <?php esc_html_e( 'Aplicar', 'wp-admin-toolkit' ); ?>
            </button>
        </div>

    <?php endif; ?>

    <div class="wpat-snippets-import">
        <h3><?php esc_html_e( 'Importar Snippets', 'wp-admin-toolkit' ); ?></h3>
        <p class="wpat-field-note">
            <?php esc_html_e( 'Snippets importados ficam inativos (draft) por padrão — ative-os manualmente após revisar.', 'wp-admin-toolkit' ); ?>
        </p>
        <form class="wpat-import-form" enctype="multipart/form-data">
            <input type="file" name="snippets_file" accept="application/json,.json" required />
            <button type="submit" class="button">
                <?php esc_html_e( 'Importar', 'wp-admin-toolkit' ); ?>
            </button>
        </form>
        <div class="wpat-import-result"></div>
    </div>

</div>
