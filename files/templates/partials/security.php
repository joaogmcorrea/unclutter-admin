<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template incluído dentro de um método (WPAT_Core::render_admin_page): as variáveis são locais, não globais.
/**
 * Template parcial: Segurança (proteção do login, exposição, arquivos, senhas, alertas)
 *
 * Renderizado dentro de .wpat-wrap > .wpat-content > .wpat-main pelo admin-page.php.
 * NÃO abrir wrapper .wpat-wrap aqui.
 *
 * Auto-save próprio (assets/js/security.js → wp_ajax_wpat_security_save_settings).
 * IMPORTANTE: nada aqui usa #wpat-form, .wpat-main-toggle, .wpat-suboption nem
 * .wpat-save-btn — o admin.js escuta essas classes globalmente e tentaria salvar pelo
 * endpoint genérico (wpat_save_settings), que não conhece este módulo. Os campos são
 * marcados com data-wpat-sec-setting.
 *
 * A lista de bloqueios e o resultado da integridade são montados no JS só com .text()
 * (usuário tentado e nomes de arquivo vêm de fora). Valores de cabeçalho exibidos aqui
 * passam por esc_html.
 */

if (!defined('ABSPATH')) {
    exit;
}

$wpat_sec          = WPAT_Security::get_settings();
$wpat_sec_sources  = WPAT_Security::get_ip_source_labels();
$wpat_sec_detected = WPAT_Security::detect_ip_sources();
$wpat_sec_ip       = WPAT_Security::get_client_ip();
$wpat_sec_ht       = WPAT_Security::uploads_htaccess_status();
$wpat_sec_existing = WPAT_Security::forbidden_usernames_existing($wpat_sec);
$wpat_sec_jetpack  = WPAT_Security::is_jetpack_active();
$wpat_sec_admin    = (string) get_option('admin_email');

// Ícone por nível de status (.htaccess).
$wpat_sec_level_icons = [
    'ok'    => 'dashicons-yes-alt',
    'warn'  => 'dashicons-warning',
    'error' => 'dashicons-dismiss',
    'info'  => 'dashicons-info',
];
?>

<div class="wpat-security" id="wpat-security">

    <div class="wpat-field-note wpat-sec-intro">
        <span class="dashicons dashicons-info"></span>
        <span><?php esc_html_e('Changes are saved automatically. IP blocks only apply to login and the API. The site stays browsable for everyone.', 'unclutter-admin'); ?></span>
    </div>

    <!-- =========================================================
         PROTEÇÃO DO LOGIN
         ========================================================= -->
    <div class="wpat-sec-group">
        <h3 class="wpat-sec-group-title"><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e('Login protection', 'unclutter-admin'); ?></h3>

        <!-- Força bruta -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Limit login attempts', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Temporarily blocks an IP that gets the password wrong too many times. Applies to login, “lost your password”, XML-RPC, application passwords and 2FA codes.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="bf_enabled" value="1" <?php checked($wpat_sec['bf_enabled']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Turn on brute-force protection', 'unclutter-admin'); ?></span>
                    </label>

                    <div class="wpat-sec-sub" data-wpat-sec-parent="bf_enabled">
                        <div class="wpat-sec-number-row">
                            <label class="wpat-sec-number">
                                <span class="wpat-label"><?php esc_html_e('Failures allowed', 'unclutter-admin'); ?></span>
                                <input type="number" data-wpat-sec-setting="bf_max_failures" min="3" max="100" step="1" value="<?php echo esc_attr($wpat_sec['bf_max_failures']); ?>">
                                <span class="wpat-sec-hint"><?php esc_html_e('3 to 100', 'unclutter-admin'); ?></span>
                            </label>
                            <label class="wpat-sec-number">
                                <span class="wpat-label"><?php esc_html_e('Within (min)', 'unclutter-admin'); ?></span>
                                <input type="number" data-wpat-sec-setting="bf_window_minutes" min="1" max="1440" step="1" value="<?php echo esc_attr($wpat_sec['bf_window_minutes']); ?>">
                                <span class="wpat-sec-hint"><?php esc_html_e('1 to 1440', 'unclutter-admin'); ?></span>
                            </label>
                            <label class="wpat-sec-number">
                                <span class="wpat-label"><?php esc_html_e('Block for (min)', 'unclutter-admin'); ?></span>
                                <input type="number" data-wpat-sec-setting="bf_lockout_minutes" min="1" max="10080" step="1" value="<?php echo esc_attr($wpat_sec['bf_lockout_minutes']); ?>">
                                <span class="wpat-sec-hint"><?php esc_html_e('1 to 10080 (7 days)', 'unclutter-admin'); ?></span>
                            </label>
                        </div>

                        <div class="wpat-sec-field">
                            <label class="wpat-label" for="wpat-sec-forbidden"><?php esc_html_e('Forbidden usernames', 'unclutter-admin'); ?></label>
                            <textarea id="wpat-sec-forbidden" class="wpat-sec-textarea" rows="4" spellcheck="false" data-wpat-sec-setting="bf_forbidden_usernames" placeholder="admin"><?php echo esc_textarea($wpat_sec['bf_forbidden_usernames']); ?></textarea>
                            <p class="wpat-sec-hint"><?php esc_html_e('One per line. Anyone trying to log in with one of these names is blocked immediately, but only if the user does NOT exist on the site (bots try “admin” first).', 'unclutter-admin'); ?></p>
                            <div class="wpat-field-note warning wpat-sec-forbidden-existing" <?php echo $wpat_sec_existing ? '' : 'hidden'; ?>>
                                <span class="dashicons dashicons-warning"></span>
                                <span class="wpat-sec-forbidden-existing-text"><?php
                                if ($wpat_sec_existing) {
                                    printf(
                                        /* translators: %s: list of usernames */
                                        esc_html__('These names exist on this site, so they do NOT trigger an immediate block (they count as a regular failure): %s. Consider renaming these accounts.', 'unclutter-admin'),
                                        esc_html(implode(', ', $wpat_sec_existing))
                                    );
                                }
                                ?></span>
                            </div>
                        </div>

                        <div class="wpat-field-note">
                            <span class="dashicons dashicons-info"></span>
                            <span><?php esc_html_e('Blocked yourself? Wait for the block to expire, log in from another network or delete the wpat_security_lockouts option (WP-CLI: wp option delete wpat_security_lockouts).', 'unclutter-admin'); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Lista de permissão -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('IPs that are never blocked', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Office, agency or monitoring addresses. They do not count failures and are never blocked.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <textarea class="wpat-sec-textarea is-code" rows="4" spellcheck="false" data-wpat-sec-setting="bf_whitelist" aria-label="<?php esc_attr_e('IPs that are never blocked', 'unclutter-admin'); ?>" placeholder="203.0.113.10&#10;198.51.100.0/24&#10;2001:db8::/48"><?php echo esc_textarea($wpat_sec['bf_whitelist']); ?></textarea>
                    <p class="wpat-sec-hint"><?php esc_html_e('One per line: IP (IPv4 or IPv6) or CIDR range. “#” starts a comment. Invalid lines are discarded on save.', 'unclutter-admin'); ?></p>
                    <div class="wpat-sec-inline-actions">
                        <button type="button" class="wpat-sec-btn wpat-sec-add-my-ip" <?php disabled($wpat_sec_ip === ''); ?>>
                            <span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
                            <?php esc_html_e('Add my IP', 'unclutter-admin'); ?>
                        </button>
                        <span class="wpat-sec-hint wpat-sec-client-ip"><?php
                            /* translators: %s: current user's IP */
                            printf(esc_html__('IP detected for you right now: %s', 'unclutter-admin'), '<code>' . esc_html($wpat_sec_ip !== '' ? $wpat_sec_ip : '—') . '</code>');
                        ?></span>
                    </div>
                    <div class="wpat-field-note warning wpat-sec-invalid" data-wpat-sec-invalid="whitelist" hidden>
                        <span class="dashicons dashicons-warning"></span>
                        <span class="wpat-sec-invalid-text"></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Fonte do IP -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('How to identify the IP', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Behind a CDN or proxy, every visitor arrives with the proxy\'s IP. Compare the detected values with your real IP (e.g. search “what is my IP” on Google) and choose the source that shows yours.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <div class="wpat-sec-sources" role="radiogroup" aria-label="<?php esc_attr_e('Visitor IP source', 'unclutter-admin'); ?>">
                        <?php foreach ($wpat_sec_sources as $wpat_src => $wpat_src_label) :
                            $wpat_det = $wpat_sec_detected[$wpat_src];
                            ?>
                            <label class="wpat-sec-source<?php echo $wpat_sec['ip_source'] === $wpat_src ? ' is-selected' : ''; ?>">
                                <input type="radio" name="wpat_sec_ip_source" value="<?php echo esc_attr($wpat_src); ?>" data-wpat-sec-setting="ip_source" <?php checked($wpat_sec['ip_source'], $wpat_src); ?>>
                                <span class="wpat-sec-source-body">
                                    <strong><?php echo esc_html($wpat_src_label[0]); ?></strong>
                                    <span class="wpat-sec-hint"><?php echo esc_html($wpat_src_label[1]); ?></span>
                                    <span class="wpat-sec-source-value">
                                        <?php if (!$wpat_det['present']) : ?>
                                            <span class="wpat-sec-muted"><?php esc_html_e('Not present in this request', 'unclutter-admin'); ?></span>
                                        <?php elseif ($wpat_det['ip'] === '') : ?>
                                            <code><?php echo esc_html($wpat_det['raw']); ?></code>
                                            <span class="wpat-sec-muted"><?php esc_html_e('(no valid IP, would use REMOTE_ADDR)', 'unclutter-admin'); ?></span>
                                        <?php else : ?>
                                            <code><?php echo esc_html($wpat_det['ip']); ?></code>
                                            <?php if ($wpat_src !== 'remote_addr' && $wpat_det['raw'] !== $wpat_det['ip']) : ?>
                                                <span class="wpat-sec-muted"><?php
                                                    /* translators: %s: raw header value */
                                                    printf(esc_html__('(header: %s)', 'unclutter-admin'), esc_html($wpat_det['raw']));
                                                ?></span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <p class="wpat-sec-hops">
                        <label for="wpat_sec_xff_trusted_hops"><?php esc_html_e('Public proxies in front of the site (X-Forwarded-For only):', 'unclutter-admin'); ?></label>
                        <input type="number" id="wpat_sec_xff_trusted_hops" min="1" max="5" step="1" class="small-text" value="<?php echo esc_attr((int) $wpat_sec['xff_trusted_hops']); ?>" data-wpat-sec-setting="xff_trusted_hops">
                        <span class="wpat-sec-hint"><?php esc_html_e('1 in most cases. Use 2 when there is a CDN in front of the hosting proxy (the last IP in the list is the CDN\'s). A number higher than the real one lets visitors choose their own IP.', 'unclutter-admin'); ?></span>
                    </p>

                    <div class="wpat-field-note warning">
                        <span class="dashicons dashicons-warning"></span>
                        <span>
                            <strong><?php esc_html_e('Warning:', 'unclutter-admin'); ?></strong>
                            <?php esc_html_e('only choose a header if the site really is behind that proxy/CDN. Without the proxy, any visitor can forge the header to escape a block or to block someone else\'s IP.', 'unclutter-admin'); ?>
                            <?php esc_html_e('Even behind the proxy, CF-Connecting-IP and X-Forwarded-For can be forged if the origin server also accepts direct connections (bypassing the proxy): in that case, restrict the origin to the proxy\'s IPs in the hosting firewall.', 'unclutter-admin'); ?>
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Bloqueios ativos -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('IPs blocked now', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Blocks expire on their own. Manually unblock anyone who was blocked by mistake.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <div class="wpat-sec-lockouts">
                        <div class="wpat-sec-toolbar">
                            <span class="wpat-sec-lockouts-count wpat-sec-hint" aria-live="polite"></span>
                            <button type="button" class="wpat-sec-btn wpat-sec-btn-danger wpat-sec-clear-lockouts">
                                <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                                <?php esc_html_e('Clear all', 'unclutter-admin'); ?>
                            </button>
                        </div>
                        <div class="wpat-sec-table-wrap">
                            <table class="wpat-sec-table widefat">
                                <thead>
                                    <tr>
                                        <th class="col-ip"><?php esc_html_e('IP / username tried', 'unclutter-admin'); ?></th>
                                        <th class="col-reason"><?php esc_html_e('Reason / until', 'unclutter-admin'); ?></th>
                                        <th class="col-actions"><span class="screen-reader-text"><?php esc_html_e('Actions', 'unclutter-admin'); ?></span></th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                        <div class="wpat-sec-empty" hidden>
                            <span class="dashicons dashicons-shield" aria-hidden="true"></span>
                            <p><?php esc_html_e('No IPs blocked at the moment.', 'unclutter-admin'); ?></p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- =========================================================
         EXPOSIÇÃO DE DADOS
         ========================================================= -->
    <div class="wpat-sec-group">
        <h3 class="wpat-sec-group-title"><span class="dashicons dashicons-visibility" aria-hidden="true"></span><?php esc_html_e('Data exposure', 'unclutter-admin'); ?></h3>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Login error messages', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('WordPress reveals whether the user exists (“username is not registered” vs. “incorrect password”). That confirms usernames to bots.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="mask_login_errors" value="1" <?php checked($wpat_sec['mask_login_errors']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Show a generic message', 'unclutter-admin'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('A wrong username or password becomes “incorrect username, email or password”, with the “Lost your password?” link. Block and 2FA messages still appear as usual.', 'unclutter-admin'); ?></p>
                </div>
            </div>
        </div>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('User listing', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Bots discover usernames through /?author=1, the REST API (/wp-json/wp/v2/users), oEmbed and the users sitemap.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="block_user_enumeration" value="1" <?php checked($wpat_sec['block_user_enumeration']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Block user enumeration', 'unclutter-admin'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('?author=N returns 404, the REST API user list requires login (the block editor keeps working for people who edit content), oEmbed stops naming the author and the users sitemap is removed.', 'unclutter-admin'); ?></p>
                </div>
            </div>
        </div>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('XML-RPC', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Old interface (xmlrpc.php) heavily used in attacks: it tests hundreds of passwords per request and is used for pingback attacks.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="disable_xmlrpc" value="1" <?php checked($wpat_sec['disable_xmlrpc']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Disable XML-RPC', 'unclutter-admin'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('Removes all methods (including pingback), the X-Pingback header and the RSD link in the <head>.', 'unclutter-admin'); ?></p>
                    <?php if ($wpat_sec_jetpack) : ?>
                        <div class="wpat-field-note warning">
                            <span class="dashicons dashicons-warning"></span>
                            <span>
                                <strong><?php esc_html_e('Jetpack is active on this site.', 'unclutter-admin'); ?></strong>
                                <?php esc_html_e('It relies on XML-RPC to talk to WordPress.com. Disabling it breaks the connection, stats, Publicize and other features.', 'unclutter-admin'); ?>
                            </span>
                        </div>
                    <?php else : ?>
                        <div class="wpat-field-note">
                            <span class="dashicons dashicons-info"></span>
                            <span><?php esc_html_e('Side effect: Jetpack and some older apps (mobile publishing, desktop editors) use XML-RPC.', 'unclutter-admin'); ?></span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Application passwords', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Extra passwords that give access to the REST API and XML-RPC without going through the login screen (or 2FA).', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="disable_app_passwords" value="1" <?php checked($wpat_sec['disable_app_passwords']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Disable application passwords', 'unclutter-admin'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('Existing application passwords stop working and the section disappears from the profile (a notice takes its place).', 'unclutter-admin'); ?></p>
                    <div class="wpat-field-note">
                        <span class="dashicons dashicons-info"></span>
                        <span><?php esc_html_e('Side effect: integrations that use application passwords stop working (the official WordPress app, Zapier/Make, automations and some backup or deploy plugins).', 'unclutter-admin'); ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- =========================================================
         ARQUIVOS
         ========================================================= -->
    <div class="wpat-sec-group">
        <h3 class="wpat-sec-group-title"><span class="dashicons dashicons-media-code" aria-hidden="true"></span><?php esc_html_e('Files', 'unclutter-admin'); ?></h3>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('PHP in the uploads folder', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('The uploads folder should only hold images and documents. A .php file there is almost always a backdoor sent through a vulnerable plugin.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="block_php_uploads" value="1" <?php checked($wpat_sec['block_php_uploads']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Block PHP execution in uploads', 'unclutter-admin'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('Writes a marked block (“# BEGIN Unclutter Admin”) to the .htaccess file in the uploads folder without touching the rest of the file. Turning this off removes only that block.', 'unclutter-admin'); ?></p>

                    <div class="wpat-sec-status wpat-sec-ht-status is-<?php echo esc_attr($wpat_sec_ht['level']); ?>" aria-live="polite">
                        <span class="dashicons <?php echo esc_attr($wpat_sec_level_icons[$wpat_sec_ht['level']] ?? 'dashicons-info'); ?>" aria-hidden="true"></span>
                        <span class="wpat-sec-status-text"><?php echo esc_html($wpat_sec_ht['text']); ?></span>
                    </div>

                    <?php if ($wpat_sec_ht['server'] === 'nginx') : ?>
                        <pre class="wpat-sec-code"><?php echo esc_html($wpat_sec_ht['nginx_snippet']); ?></pre>
                    <?php else : ?>
                        <details class="wpat-sec-details">
                            <summary><?php esc_html_e('Is the server Nginx? See the equivalent rule', 'unclutter-admin'); ?></summary>
                            <pre class="wpat-sec-code"><?php echo esc_html($wpat_sec_ht['nginx_snippet']); ?></pre>
                        </details>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('WordPress integrity', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Compares the core files with the official WordPress.org checksums and looks for unknown PHP files in wp-admin/ and wp-includes/ (where attackers hide backdoors).', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="integrity_enabled" value="1" <?php checked($wpat_sec['integrity_enabled']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Check once a day', 'unclutter-admin'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('Off by default. When you turn it on (or click “Check now”), the site queries the WordPress.org API: it sends the WordPress version and language and, as with every WordPress request, the site address.', 'unclutter-admin'); ?></p>
                    <p class="wpat-sec-hint"><?php esc_html_e('Plugins, themes and uploads (wp-content/) are not part of this check. New problems are recorded in the Logs and trigger an email alert.', 'unclutter-admin'); ?></p>

                    <div class="wpat-sec-integrity">
                        <div class="wpat-sec-integrity-result" aria-live="polite"></div>
                        <div class="wpat-sec-inline-actions">
                            <button type="button" class="wpat-sec-btn wpat-sec-btn-primary wpat-sec-run-integrity">
                                <span class="dashicons dashicons-update" aria-hidden="true"></span>
                                <?php esc_html_e('Check now', 'unclutter-admin'); ?>
                            </button>
                            <span class="wpat-sec-hint wpat-sec-integrity-progress" hidden></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- =========================================================
         SENHAS
         ========================================================= -->
    <div class="wpat-sec-group">
        <h3 class="wpat-sec-group-title"><span class="dashicons dashicons-admin-network" aria-hidden="true"></span><?php esc_html_e('Passwords', 'unclutter-admin'); ?></h3>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Strong passwords', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Refuses weak passwords when creating a user, editing a profile or resetting a password (including in WooCommerce). Current passwords are not affected.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="strong_passwords" value="1" <?php checked($wpat_sec['strong_passwords']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Require strong passwords', 'unclutter-admin'); ?></span>
                    </label>
                    <div class="wpat-sec-sub" data-wpat-sec-parent="strong_passwords">
                        <label class="wpat-sec-select">
                            <span class="wpat-label"><?php esc_html_e('Who it applies to', 'unclutter-admin'); ?></span>
                            <select data-wpat-sec-setting="strong_passwords_scope">
                                <option value="publishers" <?php selected($wpat_sec['strong_passwords_scope'], 'publishers'); ?>><?php esc_html_e('Authors, editors and administrators', 'unclutter-admin'); ?></option>
                                <option value="all" <?php selected($wpat_sec['strong_passwords_scope'], 'all'); ?>><?php esc_html_e('Everyone, including subscribers and customers', 'unclutter-admin'); ?></option>
                            </select>
                        </label>
                        <ul class="wpat-sec-rules">
                            <?php foreach (WPAT_Security::password_rule_labels() as $wpat_rule_label) : ?>
                                <li><?php echo esc_html(ucfirst($wpat_rule_label)); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            </div>
        </div>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Breached passwords', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Refuses passwords that have already appeared in data breaches, which are the first ones bots try. At login, it warns anyone still using one.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="breached_passwords" value="1" <?php checked($wpat_sec['breached_passwords']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Block breached passwords', 'unclutter-admin'); ?></span>
                    </label>
                    <p class="wpat-sec-hint"><?php esc_html_e('Off by default. When you turn it on, the site starts querying the external service Have I Been Pwned (only the prefix of the password hash is sent).', 'unclutter-admin'); ?></p>
                    <div class="wpat-sec-sub" data-wpat-sec-parent="breached_passwords">
                        <label class="wpat-sec-select">
                            <span class="wpat-label"><?php esc_html_e('Who it applies to', 'unclutter-admin'); ?></span>
                            <select data-wpat-sec-setting="breached_passwords_scope">
                                <option value="admins" <?php selected($wpat_sec['breached_passwords_scope'], 'admins'); ?>><?php esc_html_e('Administrators', 'unclutter-admin'); ?></option>
                                <option value="publishers" <?php selected($wpat_sec['breached_passwords_scope'], 'publishers'); ?>><?php esc_html_e('Authors, editors and administrators', 'unclutter-admin'); ?></option>
                                <option value="all" <?php selected($wpat_sec['breached_passwords_scope'], 'all'); ?>><?php esc_html_e('Everyone, including subscribers and customers', 'unclutter-admin'); ?></option>
                            </select>
                        </label>
                        <div class="wpat-field-note">
                            <span class="dashicons dashicons-privacy"></span>
                            <span><?php esc_html_e('Queries the public Have I Been Pwned database using k-anonymity: only the first 5 characters of the password\'s SHA-1 hash leave the server, and the comparison happens here. The password is never sent, stored or logged. If the service is down, the password is accepted (login never gets stuck because of this).', 'unclutter-admin'); ?></span>
                        </div>
                        <p class="wpat-sec-hint"><?php esc_html_e('At login, the check runs at most once a day per user, after the page has already responded. If the password has been breached, the user sees a notice in the dashboard until they change it.', 'unclutter-admin'); ?></p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- =========================================================
         ALERTAS
         ========================================================= -->
    <div class="wpat-sec-group">
        <h3 class="wpat-sec-group-title"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span><?php esc_html_e('Alerts', 'unclutter-admin'); ?></h3>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Recipients', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Who receives the email alerts. Empty = the site administrator\'s email.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <textarea class="wpat-sec-textarea" rows="3" spellcheck="false" data-wpat-sec-setting="alert_recipients" aria-label="<?php esc_attr_e('Alert recipients', 'unclutter-admin'); ?>" placeholder="<?php echo esc_attr($wpat_sec_admin); ?>"><?php echo esc_textarea($wpat_sec['alert_recipients']); ?></textarea>
                    <p class="wpat-sec-hint"><?php esc_html_e('One email per line (up to 20).', 'unclutter-admin'); ?></p>
                    <div class="wpat-field-note warning wpat-sec-invalid" data-wpat-sec-invalid="recipients" hidden>
                        <span class="dashicons dashicons-warning"></span>
                        <span class="wpat-sec-invalid-text"></span>
                    </div>
                    <div class="wpat-sec-inline-actions">
                        <button type="button" class="wpat-sec-btn wpat-sec-test-alert">
                            <span class="dashicons dashicons-email" aria-hidden="true"></span>
                            <?php esc_html_e('Send test email', 'unclutter-admin'); ?>
                        </button>
                    </div>
                    <div class="wpat-sec-status wpat-sec-test-result" aria-live="polite" hidden>
                        <span class="dashicons" aria-hidden="true"></span>
                        <span class="wpat-sec-status-text"></span>
                    </div>
                </div>
            </div>
        </div>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('When to alert', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('The emails are plain text, with site, date/time, IP, user and a link to this tab.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <div class="wpat-sec-checks">
                        <div class="wpat-sec-check">
                            <label class="wpat-checkbox">
                                <input type="checkbox" data-wpat-sec-setting="alert_on_lockout" value="1" <?php checked($wpat_sec['alert_on_lockout']); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('IP blocked at login', 'unclutter-admin'); ?></strong></span>
                            </label>
                            <p class="wpat-sec-hint"><?php esc_html_e('One email per block, at most 10 per hour (in a distributed attack the rest only goes to the Logs).', 'unclutter-admin'); ?></p>
                        </div>
                        <div class="wpat-sec-check">
                            <label class="wpat-checkbox">
                                <input type="checkbox" data-wpat-sec-setting="alert_on_admin_login" value="1" <?php checked($wpat_sec['alert_on_admin_login']); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('Administrator login', 'unclutter-admin'); ?></strong></span>
                            </label>
                            <div class="wpat-sec-sub is-nested" data-wpat-sec-parent="alert_on_admin_login">
                                <label class="wpat-checkbox">
                                    <input type="checkbox" data-wpat-sec-setting="alert_admin_login_new_ip_only" value="1" <?php checked($wpat_sec['alert_admin_login_new_ip_only']); ?>>
                                    <span class="wpat-checkbox-mark"></span>
                                    <span class="wpat-checkbox-label"><?php esc_html_e('Only when the IP is new (not among the last 10 the person used)', 'unclutter-admin'); ?></span>
                                </label>
                            </div>
                        </div>
                        <div class="wpat-sec-check">
                            <label class="wpat-checkbox">
                                <input type="checkbox" data-wpat-sec-setting="alert_on_integrity" value="1" <?php checked($wpat_sec['alert_on_integrity']); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('WordPress files changed', 'unclutter-admin'); ?></strong></span>
                            </label>
                            <p class="wpat-sec-hint"><?php esc_html_e('Only when the integrity check finds a NEW problem.', 'unclutter-admin'); ?></p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
// Autenticação em dois fatores (módulo próprio, outro arquivo). Fica fora do
// #wpat-security para os handlers deste JS não interferirem nos campos dele.
$wpat_2fa_partial = WPAT_PATH . 'templates/partials/security-2fa.php';
if (file_exists($wpat_2fa_partial)) {
    include $wpat_2fa_partial;
}
