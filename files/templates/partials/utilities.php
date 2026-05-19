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

// Search Engine Visibility — atalho da option nativa `blog_public` do WP.
// blog_public = 1 → visível ; blog_public = 0 → oculto.
$search_engine_visible = (int) get_option('blog_public', 1) === 1;

// Custom Login URL
$custom_login_slug = $utilities_options['custom_login_slug'] ?? 'painel';
$login_slug_preview = home_url('/' . $custom_login_slug);

// Restringir Acesso ao Plugin
$restrict_access_enabled = !empty($utilities_options['restrict_access_enabled']);
$restrict_access_roles   = (array) ($utilities_options['restrict_access_roles'] ?? []);
$restrict_access_only_me = !empty($utilities_options['restrict_access_only_current_user']);
$restrict_access_user_id = (int) ($utilities_options['restrict_access_user_id'] ?? 0);

$current_user = wp_get_current_user();
if ($restrict_access_user_id) {
    $saved_user = get_user_by('id', $restrict_access_user_id);
    $saved_user_label = $saved_user ? sprintf('%s (#%d)', $saved_user->user_login, $restrict_access_user_id) : sprintf('Usuário #%d (não encontrado)', $restrict_access_user_id);
} else {
    $saved_user_label = '';
}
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

    <!-- Seção: Desabilitar Comentários -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Desabilitar Comentários', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Desativa "Permitir que pessoas enviem comentários em novos posts", ativa "Encerrar automaticamente comentários em posts antigos" e define 1 dia em "Encerrar comentários após um determinado número de dias".', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox"
                           name="disable_comments_enabled"
                           value="1"
                           <?php checked(!empty($utilities_options['disable_comments_enabled'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Desabilitar Comentários do WordPress', 'wp-admin-toolkit'); ?></span>
                </label>

                <div class="wpat-field-note" style="margin-top:15px;">
                    <span class="dashicons dashicons-info"></span>
                    <span><?php esc_html_e('As configurações originais em Configurações → Discussão não são alteradas no banco — basta desativar este toggle para voltar ao comportamento anterior.', 'wp-admin-toolkit'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: Visibilidade em Motores de Busca -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Visibilidade em Motores de Busca', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Atalho do toggle "Pedir que os mecanismos de busca não indexem este site" em Configurações → Leitura. Quando desligado, o site fica oculto para Google, Bing e similares.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox"
                           name="search_engine_visible"
                           value="1"
                           <?php checked($search_engine_visible); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Site visível em motores de busca', 'wp-admin-toolkit'); ?></span>
                </label>

                <?php if (!$search_engine_visible) : ?>
                    <div class="wpat-field-note warning" style="margin-top:15px;">
                        <span class="dashicons dashicons-warning"></span>
                        <span><?php esc_html_e('O site está OCULTO para motores de busca no momento. Lembre-se de reativar antes de colocar o site no ar.', 'wp-admin-toolkit'); ?></span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Seção: Custom Login URL -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('URL de Login Customizada', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Substitui o endereço padrão /wp-login.php por um slug à sua escolha. O acesso direto à URL antiga retorna 404 e a área administrativa passa a ser acessada apenas pela URL nova.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox"
                           name="custom_login_url_enabled"
                           value="1"
                           id="custom_login_url_enabled"
                           class="wpat-main-toggle"
                           data-has-suboptions="true"
                           <?php checked(!empty($utilities_options['custom_login_url_enabled'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Ativar URL de Login Customizada', 'wp-admin-toolkit'); ?></span>
                </label>

                <div class="wpat-custom-login-options wpat-suboptions" style="margin-top:20px;<?php echo empty($utilities_options['custom_login_url_enabled']) ? 'display:none;' : ''; ?>">
                    <div class="wpat-field">
                        <label class="wpat-label" for="custom_login_slug"><?php esc_html_e('Slug da URL de login', 'wp-admin-toolkit'); ?></label>
                        <div style="display:flex;align-items:center;gap:8px;margin-top:8px;flex-wrap:wrap;">
                            <span style="color:#666;font-size:13px;"><?php echo esc_html(trailingslashit(home_url('/'))); ?></span>
                            <input type="text"
                                   name="custom_login_slug"
                                   id="custom_login_slug"
                                   class="wpat-suboption"
                                   value="<?php echo esc_attr($custom_login_slug); ?>"
                                   placeholder="painel"
                                   maxlength="50"
                                   style="flex:1;min-width:140px;padding:8px 12px;border:1px solid #ddd;border-radius:4px;">
                        </div>
                        <p style="color:#888;font-size:12px;margin-top:8px;">
                            <?php esc_html_e('Permitido: letras minúsculas, números, hífen e underline. Termos reservados (login, admin, wp-admin, dashboard, etc.) serão substituídos por "painel".', 'wp-admin-toolkit'); ?>
                        </p>
                    </div>

                    <div class="wpat-field-note warning" style="margin-top:15px;">
                        <span class="dashicons dashicons-warning"></span>
                        <span>
                            <strong><?php esc_html_e('Atenção:', 'wp-admin-toolkit'); ?></strong>
                            <?php esc_html_e('salve o novo endereço antes de fechar a janela. Após ativar, /wp-login.php retornará 404 e a única forma de acessar o admin será pelo slug configurado.', 'wp-admin-toolkit'); ?>
                        </span>
                    </div>

                    <!-- Botão Salvar da seção -->
                    <div class="wpat-section-save" style="margin-top:20px;padding-top:15px;border-top:1px solid #eee;">
                        <button type="button" class="wpat-save-btn" data-section="custom-login">
                            <?php esc_html_e('Salvar', 'wp-admin-toolkit'); ?>
                        </button>
                        <span class="wpat-section-status"></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: Restringir Acesso ao Plugin -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Restringir Acesso ao Plugin', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Oculta o item "WP Admin Toolkit" do menu admin para tipos de usuário específicos, ou só permite visualizar para o usuário logado neste momento.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox"
                           name="restrict_access_enabled"
                           value="1"
                           id="restrict_access_enabled"
                           class="wpat-main-toggle"
                           data-has-suboptions="true"
                           <?php checked($restrict_access_enabled); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Ativar restrição de acesso', 'wp-admin-toolkit'); ?></span>
                </label>

                <div class="wpat-restrict-access-options wpat-suboptions" style="margin-top:20px;<?php echo !$restrict_access_enabled ? 'display:none;' : ''; ?>">

                    <!-- Roles a ocultar -->
                    <div class="wpat-items-box">
                        <div class="wpat-items-box-header">
                            <h4><?php esc_html_e('Ocultar para User Roles', 'wp-admin-toolkit'); ?></h4>
                            <p><?php esc_html_e('Usuários com essas roles não verão o item de menu do plugin.', 'wp-admin-toolkit'); ?></p>
                        </div>
                        <div class="wpat-checkbox-grid">
                            <?php foreach ($roles as $role_key => $role_name) :
                                $is_checked = in_array($role_key, $restrict_access_roles, true);
                            ?>
                                <label class="wpat-checkbox">
                                    <input type="checkbox"
                                           name="restrict_access_roles[]"
                                           value="<?php echo esc_attr($role_key); ?>"
                                           class="wpat-suboption"
                                           <?php checked($is_checked); ?>>
                                    <span class="wpat-checkbox-mark"></span>
                                    <span class="wpat-checkbox-label"><?php echo esc_html(translate_user_role($role_name)); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Toggle: mostrar somente ao user logado atualmente -->
                    <div class="wpat-field" style="margin-top:20px;">
                        <label class="wpat-checkbox">
                            <input type="checkbox"
                                   name="restrict_access_only_current_user"
                                   id="restrict_access_only_current_user"
                                   value="1"
                                   class="wpat-suboption"
                                   <?php checked($restrict_access_only_me); ?>>
                            <span class="wpat-checkbox-mark"></span>
                            <span class="wpat-checkbox-label">
                                <strong><?php esc_html_e('Mostrar apenas para o usuário logado neste momento', 'wp-admin-toolkit'); ?></strong>
                            </span>
                        </label>
                        <p style="color:#888;font-size:12px;margin:8px 0 0 26px;">
                            <?php
                            printf(
                                /* translators: %s: nome do usuário logado */
                                esc_html__('Quando ativado, o plugin será visível apenas para %s. As checkboxes de roles acima são ignoradas.', 'wp-admin-toolkit'),
                                '<strong>' . esc_html($current_user->user_login) . '</strong>'
                            );
                            ?>
                        </p>
                        <?php if ($restrict_access_only_me && $saved_user_label) : ?>
                            <p style="color:#666;font-size:12px;margin:6px 0 0 26px;">
                                <?php
                                printf(
                                    /* translators: %s: identificador do usuário com acesso */
                                    esc_html__('Acesso atualmente concedido apenas para: %s', 'wp-admin-toolkit'),
                                    '<strong>' . esc_html($saved_user_label) . '</strong>'
                                );
                                ?>
                            </p>
                        <?php endif; ?>
                    </div>

                    <div class="wpat-field-note warning" style="margin-top:15px;">
                        <span class="dashicons dashicons-warning"></span>
                        <span>
                            <strong><?php esc_html_e('Atenção:', 'wp-admin-toolkit'); ?></strong>
                            <?php esc_html_e('se você ativar "apenas usuário atual" e perder o acesso, será necessário desabilitar a option diretamente no banco (wpat_utilities) ou via WP-CLI para recuperar.', 'wp-admin-toolkit'); ?>
                        </span>
                    </div>

                    <!-- Botão Salvar da seção -->
                    <div class="wpat-section-save" style="margin-top:20px;padding-top:15px;border-top:1px solid #eee;">
                        <button type="button" class="wpat-save-btn" data-section="restrict-access">
                            <?php esc_html_e('Salvar', 'wp-admin-toolkit'); ?>
                        </button>
                        <span class="wpat-section-status"></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

</form>
