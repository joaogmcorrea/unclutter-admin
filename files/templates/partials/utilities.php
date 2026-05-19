<?php
/**
 * Template parcial: Utilities (estilo Branda)
 */

if (!defined('ABSPATH')) {
    exit;
}

$utilities_options = $options['utilities'] ?? [];
$selected_nags_roles = $utilities_options['hide_nags_roles'] ?? [];
$has_saved_nags_roles = !empty($selected_nags_roles);
?>

<form id="wpat-form" data-module="utilities">
    
    <!-- Seção: SVG Upload -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Upload de SVG', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Permite o upload de arquivos SVG na biblioteca de mídia com sanitização automática.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox" 
                           name="svg_upload_enabled" 
                           value="1" 
                           <?php checked(!empty($utilities_options['svg_upload_enabled'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Ativar Upload de SVG', 'wp-admin-toolkit'); ?></span>
                </label>
                
                <div class="wpat-field-note" style="margin-top:15px;">
                    <span class="dashicons dashicons-info"></span>
                    <span><?php esc_html_e('Os arquivos SVG são sanitizados automaticamente para remover código potencialmente malicioso.', 'wp-admin-toolkit'); ?></span>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Seção: WebP Conversion -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Conversão para WebP', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Converte automaticamente imagens JPEG, PNG e GIF para o formato WebP no momento do upload.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox" 
                           name="webp_conversion_enabled" 
                           value="1" 
                           id="webp_conversion_enabled"
                           class="wpat-main-toggle"
                           data-has-suboptions="true"
                           <?php checked(!empty($utilities_options['webp_conversion_enabled'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Ativar Conversão para WebP', 'wp-admin-toolkit'); ?></span>
                </label>
                
                <div class="wpat-webp-options wpat-suboptions" style="margin-top:20px;<?php echo empty($utilities_options['webp_conversion_enabled']) ? 'display:none;' : ''; ?>">
                    <div class="wpat-field">
                        <label class="wpat-label"><?php esc_html_e('Qualidade da Imagem', 'wp-admin-toolkit'); ?></label>
                        <div class="wpat-range-field">
                            <input type="range" 
                                   name="webp_quality" 
                                   id="webp_quality"
                                   class="wpat-suboption"
                                   min="1" 
                                   max="100" 
                                   value="<?php echo esc_attr($utilities_options['webp_quality'] ?? 80); ?>">
                            <span class="wpat-range-value" id="webp_quality_value"><?php echo esc_html($utilities_options['webp_quality'] ?? 80); ?>%</span>
                        </div>
                    </div>
                    
                    <div class="wpat-field" style="margin-top:15px;">
                        <label class="wpat-checkbox">
                            <input type="checkbox" 
                                   name="webp_keep_original" 
                                   value="1"
                                   class="wpat-suboption"
                                   <?php checked(!empty($utilities_options['webp_keep_original'])); ?>>
                            <span class="wpat-checkbox-mark"></span>
                            <span class="wpat-checkbox-label"><?php esc_html_e('Manter arquivo original', 'wp-admin-toolkit'); ?></span>
                        </label>
                    </div>
                    
                    <div class="wpat-field" style="margin-top:15px;">
                        <label class="wpat-checkbox">
                            <input type="checkbox" 
                                   name="webp_resize_enabled" 
                                   value="1"
                                   id="webp_resize_enabled"
                                   class="wpat-suboption"
                                   <?php checked(!empty($utilities_options['webp_resize_enabled'])); ?>>
                            <span class="wpat-checkbox-mark"></span>
                            <span class="wpat-checkbox-label"><?php esc_html_e('Redimensionar imagem', 'wp-admin-toolkit'); ?></span>
                        </label>
                    </div>
                    
                    <div class="wpat-resize-options" style="margin-top:15px;margin-left:28px;<?php echo empty($utilities_options['webp_resize_enabled']) ? 'display:none;' : ''; ?>">
                        <label class="wpat-label"><?php esc_html_e('Aresta longa máxima (px)', 'wp-admin-toolkit'); ?></label>
                        <div style="display:flex;align-items:center;gap:10px;margin-top:8px;">
                            <input type="number" 
                                   name="webp_max_dimension" 
                                   id="webp_max_dimension"
                                   class="wpat-suboption"
                                   min="100" 
                                   max="4096" 
                                   step="1"
                                   value="<?php echo esc_attr($utilities_options['webp_max_dimension'] ?? 2048); ?>"
                                   style="width:100px;padding:8px 12px;border:1px solid #ddd;border-radius:4px;">
                            <span style="color:#666;font-size:13px;">px</span>
                        </div>
                        <p style="color:#888;font-size:12px;margin-top:8px;"><?php esc_html_e('Imagens maiores serão redimensionadas mantendo a proporção.', 'wp-admin-toolkit'); ?></p>
                    </div>
                    
                    <!-- Botão Salvar da seção -->
                    <div class="wpat-section-save" style="margin-top:20px;padding-top:15px;border-top:1px solid #eee;">
                        <button type="button" class="wpat-save-btn" data-section="webp">
                            <?php esc_html_e('Salvar', 'wp-admin-toolkit'); ?>
                        </button>
                        <span class="wpat-section-status"></span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Seção: Hide Admin Nags -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Admin Notices', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Oculta as mensagens de aviso (nags) dos plugins e temas no painel administrativo para user roles específicos.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox" 
                           name="hide_admin_nags" 
                           value="1" 
                           id="hide_admin_nags"
                           class="wpat-main-toggle"
                           data-has-suboptions="true"
                           <?php checked(!empty($utilities_options['hide_admin_nags'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Ocultar Admin Notices', 'wp-admin-toolkit'); ?></span>
                </label>
                
                <!-- User Roles para Admin Nags -->
                <div class="wpat-nags-options wpat-suboptions" style="margin-top:20px;<?php echo empty($utilities_options['hide_admin_nags']) ? 'display:none;' : ''; ?>">
                    <div class="wpat-items-box">
                        <div class="wpat-items-box-header">
                            <h4><?php esc_html_e('User Roles', 'wp-admin-toolkit'); ?></h4>
                            <p><?php esc_html_e('Selecione para quais roles os admin notices serão ocultados.', 'wp-admin-toolkit'); ?></p>
                        </div>
                        <div class="wpat-checkbox-grid">
                            <!-- Select All -->
                            <?php 
                            $all_role_keys = array_keys($roles);
                            $all_selected = !$has_saved_nags_roles || (count(array_intersect($all_role_keys, $selected_nags_roles)) === count($all_role_keys));
                            ?>
                            <label class="wpat-checkbox">
                                <input type="checkbox" id="select_all_nags_roles" name="select_all_nags_roles" <?php checked($all_selected); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('Todos', 'wp-admin-toolkit'); ?></strong></span>
                            </label>
                            
                            <?php foreach ($roles as $role_key => $role_name) : 
                                $is_checked = !$has_saved_nags_roles || in_array($role_key, $selected_nags_roles);
                            ?>
                                <label class="wpat-checkbox">
                                    <input type="checkbox" name="hide_nags_roles[]" value="<?php echo esc_attr($role_key); ?>" class="wpat-suboption" <?php checked($is_checked); ?>>
                                    <span class="wpat-checkbox-mark"></span>
                                    <span class="wpat-checkbox-label"><?php echo esc_html(translate_user_role($role_name)); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    
                    <!-- Botão Salvar da seção -->
                    <div class="wpat-section-save" style="margin-top:20px;padding-top:15px;border-top:1px solid #eee;">
                        <button type="button" class="wpat-save-btn" data-section="nags">
                            <?php esc_html_e('Salvar', 'wp-admin-toolkit'); ?>
                        </button>
                        <span class="wpat-section-status"></span>
                    </div>
                </div>
                
                <div class="wpat-field-note warning" style="margin-top:15px;">
                    <span class="dashicons dashicons-warning"></span>
                    <span><?php esc_html_e('Isso irá ocultar todas as mensagens de aviso, incluindo avisos importantes de segurança e atualizações.', 'wp-admin-toolkit'); ?></span>
                </div>
            </div>
        </div>
    </div>
    
</form>
