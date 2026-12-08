<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template incluído dentro de um método (WPAT_Core::render_admin_page): as variáveis são locais, não globais.
/**
 * Template parcial: Admin Panel (estilo Branda)
 */

if (!defined('ABSPATH')) {
    exit;
}

$admin_panel_options = $options['admin_panel'] ?? [];
$selected_roles = $admin_panel_options['admin_bar_roles'] ?? [];
$has_saved_roles = !empty($selected_roles);
// "Todos" gravado = todas as roles, visitantes e roles criadas depois (admin_bar_roles_all).
$roles_all = !empty($admin_panel_options['admin_bar_roles_all']);
$has_hidden_items = !empty($admin_panel_options['admin_bar_items']);
?>

<form id="wpat-form" data-module="admin_panel">
    
    <!-- Seção: Custom Interface -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Custom Interface', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Aplica customizações de layout no painel administrativo do WordPress: sidebar com 220px de largura, ocultação do welcome panel e do site health, ajustes de espaçamento.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox"
                           name="custom_interface_enabled"
                           value="1"
                           <?php checked(!empty($admin_panel_options['custom_interface_enabled'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Custom UI On/Off', 'unclutter-admin'); ?></span>
                </label>
            </div>
        </div>
    </div>
    
    <!-- Seção: Logo -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Logo', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Substitui o logo padrão do WordPress na admin bar pelo seu próprio logo.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <?php 
                $logo_id = $admin_panel_options['admin_bar_logo'] ?? 0;
                $logo_url = $logo_id ? wp_get_attachment_image_url($logo_id, 'thumbnail') : '';
                $logo_filename = $logo_id ? basename(get_attached_file($logo_id)) : '';
                ?>
                <input type="hidden" name="admin_bar_logo" id="admin_bar_logo" value="<?php echo esc_attr($logo_id); ?>">
                
                <div class="wpat-image-upload">
                    <div class="wpat-image-preview <?php echo $logo_url ? 'has-image' : ''; ?>" id="admin_bar_logo_preview">
                        <?php if ($logo_url) : ?>
                            <img src="<?php echo esc_url($logo_url); ?>" alt="">
                        <?php else : ?>
                            <span class="dashicons dashicons-format-image"></span>
                        <?php endif; ?>
                    </div>

                    <!-- Caixa com nome do arquivo (estilo Branda) -->
                    <div class="wpat-file-box <?php echo !$logo_url ? 'hidden' : ''; ?>" id="admin_bar_logo_filebox">
                        <span class="wpat-file-name" id="admin_bar_logo_filename"><?php echo esc_html($logo_filename); ?></span>
                        <button type="button" class="wpat-file-remove" data-target="admin_bar_logo">
                            <span class="dashicons dashicons-no-alt"></span>
                        </button>
                    </div>

                    <button type="button" class="button wpat-upload-btn <?php echo $logo_url ? 'hidden' : ''; ?>" data-target="admin_bar_logo">
                        <?php esc_html_e('Selecionar Logo', 'unclutter-admin'); ?>
                    </button>
                </div>

                <p style="margin-top:10px;font-size:12px;color:#888;">
                    <?php esc_html_e('Formatos aceitos: PNG, JPG. Tamanho recomendado: 40x40 pixels.', 'unclutter-admin'); ?>
                </p>
            </div>
        </div>
    </div>
    
    <!-- Seção: Menu Items -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Menu Items', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Personalize o menu ocultando itens baseado em user roles, reordenando ou adicionando seus próprios itens.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                
                <!-- Visibility -->
                <div class="wpat-field">
                    <label class="wpat-label"><?php esc_html_e('Visibilidade', 'unclutter-admin'); ?></label>
                    <p style="font-size:12px;color:#888;margin:0 0 10px 0;">
                        <?php esc_html_e('Escolha se deseja mostrar todos os itens ou ocultar itens específicos de determinados user roles.', 'unclutter-admin'); ?>
                    </p>
                    <div class="wpat-button-group">
                        <button type="button" class="button wpat-visibility-btn <?php echo !$has_hidden_items ? 'active' : ''; ?>" data-visibility="show-all">
                            <?php esc_html_e('Mostrar Todos', 'unclutter-admin'); ?>
                        </button>
                        <button type="button" class="button wpat-visibility-btn <?php echo $has_hidden_items ? 'active' : ''; ?>" data-visibility="hide-specific">
                            <?php esc_html_e('Ocultar Específicos', 'unclutter-admin'); ?>
                        </button>
                    </div>
                </div>
                
                <!-- Items Box -->
                <div class="wpat-items-section" style="<?php echo !$has_hidden_items ? 'display:none;' : ''; ?>">
                    <div class="wpat-items-box">
                        
                        <!-- Menu Items -->
                        <div class="wpat-items-box-header">
                            <h4><?php esc_html_e('Menu Items', 'unclutter-admin'); ?></h4>
                            <p><?php esc_html_e('Selecione os itens que deseja ocultar.', 'unclutter-admin'); ?></p>
                        </div>
                        <?php // Vira 1 quando o admin.js monta a lista; com 0 o save mantém os itens já salvos. ?>
                        <input type="hidden" name="admin_bar_items_loaded" id="admin_bar_items_loaded" value="0">
                        <div class="wpat-checkbox-grid" id="admin-bar-items-list">
                            <p class="wpat-loading">
                                <span class="spinner is-active"></span>
                                <?php esc_html_e('Carregando itens...', 'unclutter-admin'); ?>
                            </p>
                        </div>
                        
                        <!-- User Roles -->
                        <div class="wpat-items-box-header" style="margin-top:25px;padding-top:20px;border-top:1px solid #e6e6e6;" id="admin-bar-roles-section">
                            <h4><?php esc_html_e('User Roles', 'unclutter-admin'); ?></h4>
                            <p><?php esc_html_e('Selecione para quais roles os itens serão ocultados. "Todos" inclui visitantes e roles criadas depois.', 'unclutter-admin'); ?></p>
                        </div>
                        <div class="wpat-checkbox-grid">
                            <!-- Select All -->
                            <?php 
                            $all_role_keys = array_keys($roles);
                            $all_role_keys[] = 'guest';
                            $all_selected = $roles_all || !$has_saved_roles || (count(array_intersect($all_role_keys, $selected_roles)) === count($all_role_keys));
                            ?>
                            <label class="wpat-checkbox">
                                <input type="checkbox" id="select_all_roles" name="select_all_roles" <?php checked($all_selected); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('Todos', 'unclutter-admin'); ?></strong></span>
                            </label>
                            
                            <?php foreach ($roles as $role_key => $role_name) : 
                                $is_checked = $roles_all || !$has_saved_roles || in_array($role_key, $selected_roles);
                            ?>
                                <label class="wpat-checkbox">
                                    <input type="checkbox" name="admin_bar_roles[]" value="<?php echo esc_attr($role_key); ?>" <?php checked($is_checked); ?>>
                                    <span class="wpat-checkbox-mark"></span>
                                    <span class="wpat-checkbox-label"><?php echo esc_html(translate_user_role($role_name)); ?></span>
                                </label>
                            <?php endforeach; ?>
                            
                            <label class="wpat-checkbox">
                                <input type="checkbox" name="admin_bar_roles[]" value="guest" <?php checked($roles_all || !$has_saved_roles || in_array('guest', $selected_roles)); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><?php esc_html_e('Guest', 'unclutter-admin'); ?></span>
                            </label>
                        </div>
                        
                    </div>
                </div>
                
            </div>
        </div>
    </div>
    
</form>

<?php
// Antes do admin.js (rodapé): itens da admin bar já selecionados.
wp_add_inline_script(
    'wpat-admin',
    'var wpatSelectedItems = ' . wp_json_encode(array_values((array) ($admin_panel_options['admin_bar_items'] ?? [])), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';',
    'before'
);
?>
