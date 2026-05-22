<?php
/**
 * Template parcial: Editar/Criar Snippet
 *
 * Renderizado por WPAT_Core::render_snippet_edit_page().
 * URL: admin.php?page=wp-admin-toolkit-snippet-edit&id=X (edit) ou ?action=new (novo)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : 'edit';
$id     = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;

$is_new  = ( $action === 'new' || $id === 0 );
$snippet = $is_new ? null : get_post( $id );

if ( ! $is_new && ( ! $snippet || $snippet->post_type !== WPAT_Snippets::CPT ) ) {
    wp_die( esc_html__( 'Snippet não encontrado.', 'wp-admin-toolkit' ), 404 );
}

$title       = $is_new ? '' : $snippet->post_title;
$code        = $is_new ? '' : $snippet->post_content;
$description = $is_new ? '' : $snippet->post_excerpt;
$scope       = $is_new
    ? WPAT_Snippets::SCOPE_ADMIN
    : ( get_post_meta( $snippet->ID, '_wpat_scope', true ) ?: WPAT_Snippets::SCOPE_EVERYWHERE );
$priority    = $is_new ? 10 : (int) ( get_post_meta( $snippet->ID, '_wpat_priority', true ) ?: 10 );
$last_error  = $is_new ? '' : get_post_meta( $snippet->ID, '_wpat_last_error', true );
$is_error    = ( ! $is_new && $snippet->post_status === WPAT_Snippets::STATUS_ERROR );
$is_active   = ( ! $is_new && $snippet->post_status === 'publish' );

$tag_objs = $is_new ? [] : wp_get_post_terms( $snippet->ID, WPAT_Snippets::TAXONOMY );
if ( is_wp_error( $tag_objs ) ) {
    $tag_objs = [];
}
$tag_names = wp_list_pluck( $tag_objs, 'name' );
$tags_str  = implode( ', ', $tag_names );

$list_url = admin_url( 'admin.php?page=wp-admin-toolkit&tab=snippets' );
?>

<div class="wrap wpat-wrap">
    <div class="wpat-snippet-edit">

        <div class="wpat-snippet-edit-header">
            <a href="<?php echo esc_url( $list_url ); ?>" class="wpat-snippet-edit-back">
                <span class="dashicons dashicons-arrow-left-alt"></span>
                <?php esc_html_e( 'Voltar para Snippets', 'wp-admin-toolkit' ); ?>
            </a>
            <h2>
                <?php echo $is_new
                    ? esc_html__( 'Novo Snippet', 'wp-admin-toolkit' )
                    : esc_html__( 'Editar Snippet', 'wp-admin-toolkit' ); ?>
            </h2>
        </div>

        <?php if ( $is_error && $last_error ) : ?>
            <div class="wpat-error-banner">
                <strong><?php esc_html_e( '⚠️ Este snippet foi desativado automaticamente por causar um fatal error:', 'wp-admin-toolkit' ); ?></strong>
                <code><?php echo esc_html( $last_error ); ?></code>
            </div>
        <?php endif; ?>

        <form id="wpat-snippet-form"
              data-id="<?php echo esc_attr( $is_new ? 0 : $snippet->ID ); ?>"
              data-is-new="<?php echo $is_new ? '1' : '0'; ?>">

            <div class="wpat-field">
                <label for="wpat-snippet-title"><?php esc_html_e( 'Nome', 'wp-admin-toolkit' ); ?></label>
                <input
                    type="text"
                    id="wpat-snippet-title"
                    name="title"
                    value="<?php echo esc_attr( $title ); ?>"
                    placeholder="<?php esc_attr_e( 'Ex: Desabilitar Gutenberg', 'wp-admin-toolkit' ); ?>"
                />
            </div>

            <div class="wpat-field">
                <label for="wpat-snippet-code"><?php esc_html_e( 'Código PHP', 'wp-admin-toolkit' ); ?></label>
                <div class="wpat-code-editor-wrap">
                    <textarea id="wpat-snippet-code" name="code" rows="20"><?php echo esc_textarea( $code ); ?></textarea>
                </div>
                <p class="wpat-field-help">
                    <?php esc_html_e( 'Não inclua a tag <?php — o código é executado dentro de eval. O snippet roda no momento configurado pelo escopo.', 'wp-admin-toolkit' ); ?>
                </p>
            </div>

            <div class="wpat-field">
                <label for="wpat-snippet-description"><?php esc_html_e( 'Descrição / Notas', 'wp-admin-toolkit' ); ?></label>
                <textarea
                    id="wpat-snippet-description"
                    name="description"
                    rows="3"
                    placeholder="<?php esc_attr_e( 'Documente o que o snippet faz e por quê.', 'wp-admin-toolkit' ); ?>"
                ><?php echo esc_textarea( $description ); ?></textarea>
                <p class="wpat-field-help">
                    <?php esc_html_e( 'Útil para entender o propósito do snippet meses depois.', 'wp-admin-toolkit' ); ?>
                </p>
            </div>

            <div class="wpat-field">
                <label><?php esc_html_e( 'Escopo de execução', 'wp-admin-toolkit' ); ?></label>
                <div class="wpat-scope-options">
                    <label>
                        <input type="radio" name="scope" value="everywhere" <?php checked( $scope, 'everywhere' ); ?> />
                        <?php esc_html_e( 'Em todo lugar (frontend + admin)', 'wp-admin-toolkit' ); ?>
                    </label>
                    <label>
                        <input type="radio" name="scope" value="frontend" <?php checked( $scope, 'frontend' ); ?> />
                        <?php esc_html_e( 'Apenas no frontend (não em AJAX/cron)', 'wp-admin-toolkit' ); ?>
                    </label>
                    <label>
                        <input type="radio" name="scope" value="admin" <?php checked( $scope, 'admin' ); ?> />
                        <?php esc_html_e( 'Apenas no admin', 'wp-admin-toolkit' ); ?>
                    </label>
                    <label>
                        <input type="radio" name="scope" value="single-use" <?php checked( $scope, 'single-use' ); ?> />
                        <?php esc_html_e( 'Executar uma única vez (single-use)', 'wp-admin-toolkit' ); ?>
                    </label>
                </div>
            </div>

            <div class="wpat-field">
                <label for="wpat-snippet-tags"><?php esc_html_e( 'Tags', 'wp-admin-toolkit' ); ?></label>
                <input
                    type="text"
                    id="wpat-snippet-tags"
                    name="tags"
                    value="<?php echo esc_attr( $tags_str ); ?>"
                    placeholder="<?php esc_attr_e( 'editor, gutenberg, ux', 'wp-admin-toolkit' ); ?>"
                />
                <p class="wpat-field-help">
                    <?php esc_html_e( 'Separe múltiplas tags por vírgula.', 'wp-admin-toolkit' ); ?>
                </p>
            </div>

            <div class="wpat-field">
                <label for="wpat-snippet-priority"><?php esc_html_e( 'Prioridade de execução', 'wp-admin-toolkit' ); ?></label>
                <input
                    type="number"
                    id="wpat-snippet-priority"
                    name="priority"
                    value="<?php echo esc_attr( $priority ); ?>"
                    min="0"
                    max="999"
                />
                <p class="wpat-field-help">
                    <?php esc_html_e( 'Default 10. Menor número roda primeiro (igual ao add_action do WP).', 'wp-admin-toolkit' ); ?>
                </p>
            </div>

            <div class="wpat-snippet-actions">
                <button type="button" class="wpat-button wpat-button-primary" id="wpat-snippet-save">
                    <?php esc_html_e( 'Salvar', 'wp-admin-toolkit' ); ?>
                </button>
                <button type="button" class="wpat-button" id="wpat-snippet-save-activate">
                    <?php echo $is_active
                        ? esc_html__( 'Salvar (ativo)', 'wp-admin-toolkit' )
                        : esc_html__( 'Salvar e Ativar', 'wp-admin-toolkit' ); ?>
                </button>
                <span class="wpat-save-status"></span>

                <?php if ( ! $is_new ) : ?>
                    <button type="button" class="wpat-button wpat-button-delete" id="wpat-snippet-delete">
                        <span class="dashicons dashicons-trash"></span>
                        <?php esc_html_e( 'Deletar', 'wp-admin-toolkit' ); ?>
                    </button>
                <?php endif; ?>
            </div>

        </form>
    </div>
</div>
