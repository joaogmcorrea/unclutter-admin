<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template incluído dentro de um método (WPAT_Core::render_admin_page): as variáveis são locais, não globais.
/**
 * Template parcial: seção "Verificação em duas etapas (2FA)" da aba Segurança.
 *
 * Incluído no FIM de templates/partials/security.php (dentro de .wpat-wrap > .wpat-main).
 * NÃO abrir wrapper .wpat-wrap aqui.
 *
 * Salva pelo AJAX próprio (wpat_2fa_save_settings, assets/js/two-factor.js). Por isso
 * nada aqui usa #wpat-form, .wpat-main-toggle, .wpat-suboption nem .wpat-save-btn — o
 * admin.js escuta essas classes globalmente e tentaria salvar pelo endpoint genérico.
 */

if (!defined('ABSPATH')) {
    exit;
}

$wpat_2fa_settings  = WPAT_Two_Factor::get_settings();
$wpat_2fa_stats     = WPAT_Two_Factor::get_stats();
$wpat_2fa_roles     = wp_roles()->get_names();
$wpat_2fa_me        = wp_get_current_user();
$wpat_2fa_my_roles  = array_values((array) $wpat_2fa_me->roles);
$wpat_2fa_me_active = WPAT_Two_Factor::is_active($wpat_2fa_me->ID);
$wpat_2fa_emergency = WPAT_Two_Factor::is_emergency_disabled();
$wpat_2fa_crypto    = WPAT_Two_Factor::crypto_available();
$wpat_2fa_policies  = WPAT_Two_Factor::xmlrpc_policies();

$wpat_2fa_stats_text = sprintf(
    /* translators: 1: "N users" with 2FA, 2: pending */
    __('%1$s with 2FA on · %2$s pending in mandatory roles', 'unclutter-admin'),
    $wpat_2fa_stats['active'] === 1
        ? __('1 user', 'unclutter-admin')
        /* translators: %s: count */
        : sprintf(__('%s users', 'unclutter-admin'), number_format_i18n($wpat_2fa_stats['active'])),
    number_format_i18n($wpat_2fa_stats['pending'])
);
?>

<div class="wpat-2fa-settings" id="wpat-2fa-settings"
     data-wpat-2fa-own-roles="<?php echo esc_attr(wp_json_encode($wpat_2fa_my_roles)); ?>"
     data-wpat-2fa-self-active="<?php echo $wpat_2fa_me_active ? '1' : '0'; ?>">

    <h3 class="wpat-2fa-settings-title">
        <span class="dashicons dashicons-smartphone" aria-hidden="true"></span>
        <?php esc_html_e('Two-step verification (2FA)', 'unclutter-admin'); ?>
    </h3>

    <?php if ($wpat_2fa_emergency) : ?>
        <div class="wpat-field-note warning wpat-2fa-settings-note">
            <span class="dashicons dashicons-warning"></span>
            <span><?php esc_html_e('The WPAT_DISABLE_2FA constant is set in wp-config.php: nothing below is in effect and login does not ask for a code. Remove it once access is back to normal.', 'unclutter-admin'); ?></span>
        </div>
    <?php endif; ?>

    <?php if (!$wpat_2fa_crypto) : ?>
        <div class="wpat-field-note warning wpat-2fa-settings-note">
            <span class="dashicons dashicons-warning"></span>
            <span><?php esc_html_e('Unavailable on this server: PHP has neither libsodium nor OpenSSL with AES-256-GCM, which are needed to store the keys safely.', 'unclutter-admin'); ?></span>
        </div>
    <?php endif; ?>

    <div class="wpat-field-note wpat-2fa-settings-note">
        <span class="dashicons dashicons-info"></span>
        <span>
            <?php esc_html_e('Changes are saved automatically.', 'unclutter-admin'); ?>
            <strong class="wpat-2fa-stats" data-wpat-2fa-stats><?php echo esc_html($wpat_2fa_stats_text); ?></strong>
        </span>
    </div>

    <!-- Ligado/desligado -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Two-step verification', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('After the password, login asks for a 6-digit code from an authenticator app (TOTP). Each user turns it on in their own profile.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox" data-wpat-2fa-setting="enabled" value="1" <?php checked(!empty($wpat_2fa_settings['enabled'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Allow 2FA on this site', 'unclutter-admin'); ?></span>
                </label>
                <p class="wpat-2fa-hint"><?php esc_html_e('Off: the option disappears from profiles and login does not ask for a code. Keys already set up are kept and work again when you turn this back on.', 'unclutter-admin'); ?></p>
                <div class="wpat-field-note">
                    <span class="dashicons dashicons-sos"></span>
                    <span>
                        <strong><?php esc_html_e('Lost access?', 'unclutter-admin'); ?></strong>
                        <?php esc_html_e('Each user can log in with one of their recovery codes. An administrator can reset another account\'s 2FA in that account\'s profile. As a last resort, add this to wp-config.php:', 'unclutter-admin'); ?>
                        <code>define('WPAT_DISABLE_2FA', true);</code>
                        <?php esc_html_e('and the site stops asking for the code until the line is removed.', 'unclutter-admin'); ?>
                    </span>
                </div>
            </div>
        </div>
    </div>

    <!-- Funções obrigatórias -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Mandatory roles', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Users with these roles must set up 2FA. They cannot turn it off, only set it up again. "All" includes customers, subscribers and roles created later.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-checkbox-grid wpat-2fa-roles">
                    <label class="wpat-checkbox wpat-checkbox-all">
                        <input type="checkbox" data-wpat-2fa-setting="required_all" data-wpat-2fa-role-all value="1"
                            <?php checked(!empty($wpat_2fa_settings['required_all'])); ?>>
                        <span class="wpat-checkbox-mark"></span>
                        <span class="wpat-checkbox-label"><strong><?php esc_html_e('All', 'unclutter-admin'); ?></strong></span>
                    </label>
                    <?php foreach ($wpat_2fa_roles as $wpat_2fa_role_key => $wpat_2fa_role_name) : ?>
                        <label class="wpat-checkbox">
                            <input type="checkbox" data-wpat-2fa-role="<?php echo esc_attr($wpat_2fa_role_key); ?>" value="1"
                                <?php checked(!empty($wpat_2fa_settings['required_all']) || in_array($wpat_2fa_role_key, $wpat_2fa_settings['required_roles'], true)); ?>>
                            <span class="wpat-checkbox-mark"></span>
                            <span class="wpat-checkbox-label"><?php echo esc_html(translate_user_role($wpat_2fa_role_name)); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <div class="wpat-field-note warning" data-wpat-2fa-own-warning hidden>
                    <span class="dashicons dashicons-warning"></span>
                    <span><?php esc_html_e('This includes your own role and you have not set up 2FA yet: set it up in your profile before the deadline.', 'unclutter-admin'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Prazos -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Deadlines', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Grace period for users newly required to use 2FA, and how long a browser can skip the code.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-2fa-number-row">
                    <label class="wpat-2fa-number">
                        <span class="wpat-label"><?php esc_html_e('Grace period (days)', 'unclutter-admin'); ?></span>
                        <input type="number" data-wpat-2fa-setting="grace_days" min="0" max="90" step="1"
                               value="<?php echo esc_attr((string) $wpat_2fa_settings['grace_days']); ?>">
                        <span class="wpat-2fa-hint"><?php esc_html_e('0 to 90. Counts from each user\'s first visit after the requirement; during the period they see a notice in the dashboard. After that, login requires the setup. 0 = required on the next visit.', 'unclutter-admin'); ?></span>
                    </label>
                    <label class="wpat-2fa-number">
                        <span class="wpat-label"><?php esc_html_e('Remember device (days)', 'unclutter-admin'); ?></span>
                        <input type="number" data-wpat-2fa-setting="remember_device_days" min="0" max="90" step="1"
                               value="<?php echo esc_attr((string) $wpat_2fa_settings['remember_device_days']); ?>">
                        <span class="wpat-2fa-hint"><?php esc_html_e('0 to 90. Shows the "Remember this device" option on the code screen; 0 turns it off (and invalidates devices already remembered). The password is still required.', 'unclutter-admin'); ?></span>
                    </label>
                </div>
            </div>
        </div>
    </div>

    <!-- XML-RPC -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('XML-RPC', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('XML-RPC (older apps, Jetpack, external editors) has no way to ask for the code.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <?php foreach ($wpat_2fa_policies as $wpat_2fa_policy => $wpat_2fa_policy_label) : ?>
                    <label class="wpat-2fa-radio">
                        <input type="radio" name="wpat_2fa_xmlrpc_policy" data-wpat-2fa-setting="xmlrpc_policy" value="<?php echo esc_attr($wpat_2fa_policy); ?>"
                            <?php checked($wpat_2fa_settings['xmlrpc_policy'], $wpat_2fa_policy); ?>>
                        <span><?php echo esc_html($wpat_2fa_policy_label); ?></span>
                    </label>
                <?php endforeach; ?>
                <div class="wpat-field-note">
                    <span class="dashicons dashicons-info"></span>
                    <span><?php esc_html_e('Application passwords (Users → Profile → Application Passwords) keep working with XML-RPC and the REST API even with 2FA: they are random keys created for a specific app and can be revoked at any time.', 'unclutter-admin'); ?></span>
                </div>
            </div>
        </div>
    </div>
</div>
