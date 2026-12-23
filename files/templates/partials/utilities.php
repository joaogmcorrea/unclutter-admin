<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template incluído dentro de um método (WPAT_Core::render_admin_page): as variáveis são locais, não globais.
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
    $saved_user_label = $saved_user
        ? sprintf('%s (#%d)', $saved_user->user_login, $restrict_access_user_id)
        /* translators: %d: user ID */
        : sprintf(__('User #%d (not found)', 'unclutter-admin'), $restrict_access_user_id);
} else {
    $saved_user_label = '';
}
?>

<form id="wpat-form" data-module="utilities">
    
    <!-- Seção: SVG Upload -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('SVG Upload', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Allows SVG files to be uploaded to the media library with automatic sanitization.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox" 
                           name="svg_upload_enabled" 
                           value="1" 
                           <?php checked(!empty($utilities_options['svg_upload_enabled'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Turn On SVG Upload', 'unclutter-admin'); ?></span>
                </label>
                
                <div class="wpat-field-note" style="margin-top:15px;">
                    <span class="dashicons dashicons-info"></span>
                    <span><?php esc_html_e('SVG files are sanitized automatically to remove potentially malicious code.', 'unclutter-admin'); ?></span>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Seção: WebP (movida para a aba Imagens) -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('WebP Conversion', 'unclutter-admin'); ?></h4>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-field-note">
                    <span class="dashicons dashicons-format-image"></span>
                    <span>
                        <?php esc_html_e('Image optimization (WebP/AVIF, in bulk, without changing the originals) now lives in the tab', 'unclutter-admin'); ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=unclutter-admin&tab=images')); ?>"><?php esc_html_e('Images', 'unclutter-admin'); ?></a>.
                    </span>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Seção: Hide Admin Nags -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Admin Notices', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Hides plugin and theme notices (nags) in the admin from specific user roles.', 'unclutter-admin'); ?></p>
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
                    <span class="wpat-toggle-label"><?php esc_html_e('Hide Admin Notices', 'unclutter-admin'); ?></span>
                </label>
                
                <!-- User Roles para Admin Nags -->
                <div class="wpat-nags-options wpat-suboptions" style="margin-top:20px;<?php echo empty($utilities_options['hide_admin_nags']) ? 'display:none;' : ''; ?>">
                    <div class="wpat-items-box">
                        <div class="wpat-items-box-header">
                            <h4><?php esc_html_e('User Roles', 'unclutter-admin'); ?></h4>
                            <p><?php esc_html_e('Select which roles admin notices will be hidden from.', 'unclutter-admin'); ?></p>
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
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('All', 'unclutter-admin'); ?></strong></span>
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
                            <?php esc_html_e('Save', 'unclutter-admin'); ?>
                        </button>
                        <span class="wpat-section-status"></span>
                    </div>
                </div>
                
                <div class="wpat-field-note warning" style="margin-top:15px;">
                    <span class="dashicons dashicons-warning"></span>
                    <span><?php esc_html_e('This hides all notices, including important security and update notices.', 'unclutter-admin'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: Desabilitar Comentários -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Disable Comments', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Turns off "Allow people to submit comments on new posts", turns on "Automatically close comments on old posts" and sets it to 1 day.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox"
                           name="disable_comments_enabled"
                           value="1"
                           <?php checked(!empty($utilities_options['disable_comments_enabled'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Disable WordPress Comments', 'unclutter-admin'); ?></span>
                </label>

                <div class="wpat-field-note" style="margin-top:15px;">
                    <span class="dashicons dashicons-info"></span>
                    <span><?php esc_html_e('The original settings under Settings → Discussion are not changed in the database. Just turn this off to go back to the previous behavior.', 'unclutter-admin'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: Visibilidade em Motores de Busca -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Search Engine Visibility', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Shortcut to "Discourage search engines from indexing this site" under Settings → Reading. When this is off, the site is hidden from Google, Bing and the like.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox"
                           name="search_engine_visible"
                           value="1"
                           <?php checked($search_engine_visible); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Site visible to search engines', 'unclutter-admin'); ?></span>
                </label>

                <?php if (!$search_engine_visible) : ?>
                    <div class="wpat-field-note warning" style="margin-top:15px;">
                        <span class="dashicons dashicons-warning"></span>
                        <span><?php esc_html_e('The site is currently HIDDEN from search engines. Remember to turn this back on before going live.', 'unclutter-admin'); ?></span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Seção: Custom Login URL -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Custom Login URL', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Replaces the default /wp-login.php address with a slug of your choice. Direct access to the old URL returns 404 and the admin area can only be reached through the new URL.', 'unclutter-admin'); ?></p>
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
                    <span class="wpat-toggle-label"><?php esc_html_e('Turn On Custom Login URL', 'unclutter-admin'); ?></span>
                </label>

                <div class="wpat-custom-login-options wpat-suboptions" style="margin-top:20px;<?php echo empty($utilities_options['custom_login_url_enabled']) ? 'display:none;' : ''; ?>">
                    <div class="wpat-field">
                        <label class="wpat-label" for="custom_login_slug"><?php esc_html_e('Login URL slug', 'unclutter-admin'); ?></label>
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
                            <?php esc_html_e('Allowed: lowercase letters, numbers, hyphens and underscores. Reserved terms (login, admin, wp-admin, dashboard, etc.) are replaced with "painel".', 'unclutter-admin'); ?>
                        </p>
                    </div>

                    <div class="wpat-field-note warning" style="margin-top:15px;">
                        <span class="dashicons dashicons-warning"></span>
                        <span>
                            <strong><?php esc_html_e('Warning:', 'unclutter-admin'); ?></strong>
                            <?php esc_html_e('save the new address before closing this window. Once this is on, /wp-login.php returns 404 and the only way into the admin is through the slug you set.', 'unclutter-admin'); ?>
                        </span>
                    </div>

                    <!-- Botão Salvar da seção -->
                    <div class="wpat-section-save" style="margin-top:20px;padding-top:15px;border-top:1px solid #eee;">
                        <button type="button" class="wpat-save-btn" data-section="custom-login">
                            <?php esc_html_e('Save', 'unclutter-admin'); ?>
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
                <h4><?php esc_html_e('Restrict Plugin Access', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Hides the "Unclutter Admin" item in the admin menu from specific user roles, or shows it only to the currently logged-in user.', 'unclutter-admin'); ?></p>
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
                    <span class="wpat-toggle-label"><?php esc_html_e('Turn on access restriction', 'unclutter-admin'); ?></span>
                </label>

                <div class="wpat-restrict-access-options wpat-suboptions" style="margin-top:20px;<?php echo !$restrict_access_enabled ? 'display:none;' : ''; ?>">

                    <!-- Roles a ocultar -->
                    <div class="wpat-items-box">
                        <div class="wpat-items-box-header">
                            <h4><?php esc_html_e('Hide from User Roles', 'unclutter-admin'); ?></h4>
                            <p><?php esc_html_e('Users with these roles will not see the plugin\'s menu item.', 'unclutter-admin'); ?></p>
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
                                <strong><?php esc_html_e('Show only to the currently logged-in user', 'unclutter-admin'); ?></strong>
                            </span>
                        </label>
                        <p style="color:#888;font-size:12px;margin:8px 0 0 26px;">
                            <?php
                            printf(
                                /* translators: %s: name of the logged-in user */
                                esc_html__('When this is on, the plugin is visible only to %s. The role checkboxes above are ignored.', 'unclutter-admin'),
                                '<strong>' . esc_html($current_user->user_login) . '</strong>'
                            );
                            ?>
                        </p>
                        <?php if ($restrict_access_only_me && $saved_user_label) : ?>
                            <p style="color:#666;font-size:12px;margin:6px 0 0 26px;">
                                <?php
                                printf(
                                    /* translators: %s: identifier of the user with access */
                                    esc_html__('Access currently granted only to: %s', 'unclutter-admin'),
                                    '<strong>' . esc_html($saved_user_label) . '</strong>'
                                );
                                ?>
                            </p>
                        <?php endif; ?>
                    </div>

                    <div class="wpat-field-note warning" style="margin-top:15px;">
                        <span class="dashicons dashicons-warning"></span>
                        <span>
                            <strong><?php esc_html_e('Warning:', 'unclutter-admin'); ?></strong>
                            <?php esc_html_e('if you turn on "only the current user" and lose access, you will need to disable the option directly in the database (wpat_utilities) or through WP-CLI to get it back.', 'unclutter-admin'); ?>
                        </span>
                    </div>

                    <!-- Botão Salvar da seção -->
                    <div class="wpat-section-save" style="margin-top:20px;padding-top:15px;border-top:1px solid #eee;">
                        <button type="button" class="wpat-save-btn" data-section="restrict-access">
                            <?php esc_html_e('Save', 'unclutter-admin'); ?>
                        </button>
                        <span class="wpat-section-status"></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

</form>
