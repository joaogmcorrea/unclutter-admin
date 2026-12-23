<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template incluído dentro de um método (WPAT_Core::render_admin_page): as variáveis são locais, não globais.
/**
 * Template parcial: Logs (atividades, e-mails, erros + configurações)
 *
 * Renderizado dentro de .wpat-wrap > .wpat-content > .wpat-main pelo admin-page.php.
 * NÃO abrir wrapper .wpat-wrap aqui.
 *
 * As listas são carregadas por AJAX (assets/js/logs.js). Este template só monta a
 * casca (sub-abas, filtros, tabelas vazias, modal) e o formulário de configurações.
 *
 * IMPORTANTE: nada aqui usa #wpat-form, .wpat-main-toggle, .wpat-suboption nem
 * .wpat-save-btn — o admin.js escuta essas classes globalmente e tentaria salvar
 * pelo endpoint genérico (wpat_save_settings), que não conhece este módulo.
 */

if (!defined('ABSPATH')) {
    exit;
}

$wpat_logs_settings = WPAT_System_Logs::get_settings();
$wpat_logs_stats    = WPAT_System_Logs::get_stats();
$wpat_logs_ready    = WPAT_System_Logs::is_ready();
$wpat_logs_types    = WPAT_System_Logs::get_type_labels();
$wpat_logs_levels   = WPAT_System_Logs::level_labels();

// Rótulo do select de ação muda por tipo (em e-mails a "ação" é o status do envio).
$wpat_logs_action_placeholder = [
    'activity' => __('All actions', 'unclutter-admin'),
    'email'    => __('All statuses', 'unclutter-admin'),
    'error'    => __('All types', 'unclutter-admin'),
];

$wpat_logs_groups = [
    'activity_auth' => [
        __('Login and password', 'unclutter-admin'),
        __('Logins, logouts, failed logins and password resets.', 'unclutter-admin'),
    ],
    'activity_content' => [
        __('Content and media', 'unclutter-admin'),
        __('Publishing, editing, trashing and deleting posts, pages, snippets and media.', 'unclutter-admin'),
    ],
    'activity_users_plugins_themes' => [
        __('Users, plugins and themes', 'unclutter-admin'),
        __('Users created/deleted, role and profile changes; activation, installation and updates of plugins, themes and WordPress.', 'unclutter-admin'),
    ],
    'activity_settings' => [
        __('Settings', 'unclutter-admin'),
        __('Main WordPress settings (old value → new) and this plugin\'s settings (only the changed fields).', 'unclutter-admin'),
    ],
];

/**
 * Linha de estatísticas (o JS refaz o mesmo texto depois de salvar/limpar).
 */
$wpat_logs_stats_text = function ($stats) {
    if (empty($stats['total'])) {
        return __('No entries yet.', 'unclutter-admin');
    }
    $text = sprintf(
        /* translators: 1: activities, 2: emails, 3: distinct errors, 4: error occurrences */
        __('Activity: %1$s · Emails: %2$s · Errors: %3$s (%4$s occurrences)', 'unclutter-admin'),
        number_format_i18n($stats['activity']),
        number_format_i18n($stats['email']),
        number_format_i18n($stats['error']),
        number_format_i18n($stats['error_occurrences'])
    );
    if (!empty($stats['oldest'])) {
        /* translators: %s: date of the oldest entry */
        $text .= ' · ' . sprintf(__('Oldest entry: %s', 'unclutter-admin'), $stats['oldest']);
    }
    return $text;
};
?>

<div class="wpat-logs" id="wpat-logs">

    <?php if (!$wpat_logs_ready) : ?>
        <div class="wpat-field-note warning wpat-logs-notice">
            <span class="dashicons dashicons-warning"></span>
            <span><?php esc_html_e('The logs table does not exist yet or could not be created. Reload the page; if this notice persists, check that the database user is allowed to run CREATE TABLE.', 'unclutter-admin'); ?></span>
        </div>
    <?php endif; ?>

    <!-- Sub-abas (troca feita no JS, sem recarregar) -->
    <div class="wpat-logs-tabs" role="tablist" aria-label="<?php esc_attr_e('Log types', 'unclutter-admin'); ?>">
        <?php foreach ($wpat_logs_types as $wpat_type => $wpat_label) : ?>
            <button type="button" class="wpat-logs-tab" role="tab" id="wpat-logs-tab-<?php echo esc_attr($wpat_type); ?>"
                    data-tab="<?php echo esc_attr($wpat_type); ?>" aria-controls="wpat-logs-panel-<?php echo esc_attr($wpat_type); ?>" aria-selected="false">
                <?php echo esc_html($wpat_label); ?>
            </button>
        <?php endforeach; ?>
        <button type="button" class="wpat-logs-tab" role="tab" id="wpat-logs-tab-settings"
                data-tab="settings" aria-controls="wpat-logs-panel-settings" aria-selected="false">
            <span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
            <?php esc_html_e('Settings', 'unclutter-admin'); ?>
        </button>
    </div>

    <?php foreach ($wpat_logs_types as $wpat_type => $wpat_label) : ?>
        <div class="wpat-logs-panel" id="wpat-logs-panel-<?php echo esc_attr($wpat_type); ?>" role="tabpanel"
             aria-labelledby="wpat-logs-tab-<?php echo esc_attr($wpat_type); ?>" data-panel="<?php echo esc_attr($wpat_type); ?>" hidden>

            <div class="wpat-logs-toolbar">
                <select class="wpat-logs-f-period" aria-label="<?php esc_attr_e('Period', 'unclutter-admin'); ?>">
                    <option value="all"><?php esc_html_e('All time', 'unclutter-admin'); ?></option>
                    <option value="today"><?php esc_html_e('Today', 'unclutter-admin'); ?></option>
                    <option value="7d"><?php esc_html_e('Last 7 days', 'unclutter-admin'); ?></option>
                    <option value="30d"><?php esc_html_e('Last 30 days', 'unclutter-admin'); ?></option>
                    <option value="custom"><?php esc_html_e('Custom', 'unclutter-admin'); ?></option>
                </select>

                <span class="wpat-logs-range" hidden>
                    <input type="date" class="wpat-logs-f-from" aria-label="<?php esc_attr_e('From', 'unclutter-admin'); ?>">
                    <span class="wpat-logs-range-sep">–</span>
                    <input type="date" class="wpat-logs-f-to" aria-label="<?php esc_attr_e('Until', 'unclutter-admin'); ?>">
                </span>

                <select class="wpat-logs-f-user" aria-label="<?php esc_attr_e('User', 'unclutter-admin'); ?>">
                    <option value=""><?php esc_html_e('All users', 'unclutter-admin'); ?></option>
                </select>

                <select class="wpat-logs-f-event" aria-label="<?php echo esc_attr($wpat_logs_action_placeholder[$wpat_type]); ?>">
                    <option value=""><?php echo esc_html($wpat_logs_action_placeholder[$wpat_type]); ?></option>
                </select>

                <?php if ($wpat_type !== 'email') : ?>
                    <select class="wpat-logs-f-level" aria-label="<?php esc_attr_e('Level', 'unclutter-admin'); ?>">
                        <option value=""><?php esc_html_e('All levels', 'unclutter-admin'); ?></option>
                        <?php foreach ($wpat_logs_levels as $wpat_level => $wpat_level_label) : ?>
                            <option value="<?php echo esc_attr($wpat_level); ?>"><?php echo esc_html($wpat_level_label); ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>

                <input type="search" class="wpat-logs-f-search" placeholder="<?php esc_attr_e('Search...', 'unclutter-admin'); ?>"
                       aria-label="<?php esc_attr_e('Search the entries', 'unclutter-admin'); ?>">

                <span class="wpat-logs-toolbar-actions">
                    <button type="button" class="wpat-logs-btn wpat-logs-export">
                        <span class="dashicons dashicons-download" aria-hidden="true"></span>
                        <?php esc_html_e('Export CSV', 'unclutter-admin'); ?>
                    </button>
                    <button type="button" class="wpat-logs-btn wpat-logs-btn-danger wpat-logs-clear" data-label="<?php echo esc_attr($wpat_label); ?>">
                        <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                        <?php esc_html_e('Clear', 'unclutter-admin'); ?>
                    </button>
                </span>
            </div>

            <div class="wpat-logs-summary" aria-live="polite"></div>

            <div class="wpat-logs-table-wrap">
                <table class="wpat-logs-table widefat">
                    <thead></thead>
                    <tbody></tbody>
                </table>
            </div>

            <div class="wpat-logs-empty" hidden>
                <span class="dashicons dashicons-list-view" aria-hidden="true"></span>
                <p class="wpat-logs-empty-text"></p>
            </div>

            <div class="wpat-logs-pagination"></div>
        </div>
    <?php endforeach; ?>

    <!-- Configurações -->
    <div class="wpat-logs-panel wpat-logs-settings" id="wpat-logs-panel-settings" role="tabpanel"
         aria-labelledby="wpat-logs-tab-settings" data-panel="settings" hidden>

        <div class="wpat-field-note wpat-logs-settings-intro">
            <span class="dashicons dashicons-info"></span>
            <span>
                <?php esc_html_e('Changes are saved automatically and take effect from the next page load.', 'unclutter-admin'); ?>
                <strong class="wpat-logs-stats"><?php echo esc_html($wpat_logs_stats_text($wpat_logs_stats)); ?></strong>
            </span>
        </div>

        <!-- Atividades -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Activity log', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Who did what, when and from which IP: logins, content, users, plugins, themes and settings.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-logs-setting="activity_enabled" value="1" <?php checked($wpat_logs_settings['activity_enabled']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Log activity', 'unclutter-admin'); ?></span>
                    </label>

                    <div class="wpat-logs-sub" data-wpat-logs-parent="activity_enabled">
                        <?php foreach ($wpat_logs_groups as $wpat_key => $wpat_group) : ?>
                            <div class="wpat-logs-sub-item">
                                <label class="wpat-checkbox">
                                    <input type="checkbox" data-wpat-logs-setting="<?php echo esc_attr($wpat_key); ?>" value="1" <?php checked($wpat_logs_settings[$wpat_key]); ?>>
                                    <span class="wpat-checkbox-mark"></span>
                                    <span class="wpat-checkbox-label"><strong><?php echo esc_html($wpat_group[0]); ?></strong></span>
                                </label>
                                <p class="wpat-logs-hint"><?php echo esc_html($wpat_group[1]); ?></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- E-mails -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Email log', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Every email the site sends through wp_mail(): recipient, subject, headers, attachments and the delivery result.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-logs-setting="email_enabled" value="1" <?php checked($wpat_logs_settings['email_enabled']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Log emails', 'unclutter-admin'); ?></span>
                    </label>

                    <div class="wpat-logs-sub" data-wpat-logs-parent="email_enabled">
                        <div class="wpat-logs-sub-item">
                            <label class="wpat-checkbox">
                                <input type="checkbox" data-wpat-logs-setting="email_store_body" value="1" <?php checked($wpat_logs_settings['email_store_body']); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('Store the email body', 'unclutter-admin'); ?></strong></span>
                            </label>
                            <p class="wpat-logs-hint"><?php esc_html_e('Up to 100 KB per email. HTML emails are shown in isolation (no scripts or external images).', 'unclutter-admin'); ?></p>
                        </div>
                        <div class="wpat-field-note warning">
                            <span class="dashicons dashicons-warning"></span>
                            <span>
                                <strong><?php esc_html_e('Warning:', 'unclutter-admin'); ?></strong>
                                <?php esc_html_e('password reset and confirmation emails contain valid access links. With this option on, those links are visible to anyone who can open this tab.', 'unclutter-admin'); ?>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Erros -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('PHP error log', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Warnings and fatal errors with file, line and the component they came from (plugin, theme or core). Repeats of the same error within 24h become a counter.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-logs-setting="error_enabled" value="1" <?php checked($wpat_logs_settings['error_enabled']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Log PHP errors', 'unclutter-admin'); ?></span>
                    </label>

                    <div class="wpat-logs-sub" data-wpat-logs-parent="error_enabled">
                        <div class="wpat-logs-sub-item">
                            <label class="wpat-checkbox">
                                <input type="checkbox" data-wpat-logs-setting="error_include_notices" value="1" <?php checked($wpat_logs_settings['error_include_notices']); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('Include notices and deprecated', 'unclutter-admin'); ?></strong></span>
                            </label>
                            <p class="wpat-logs-hint"><?php esc_html_e('There are usually a lot of them. What PHP reports also depends on WP_DEBUG (when it is off, WordPress already filters out notices).', 'unclutter-admin'); ?></p>
                        </div>
                        <div class="wpat-field-note">
                            <span class="dashicons dashicons-info"></span>
                            <span><?php esc_html_e('This log does not replace debug.log: the default handling by PHP and other tools (such as Query Monitor) keeps working as usual.', 'unclutter-admin'); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Retenção -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Retention', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Once a day, entries older than the period and anything above the total limit are deleted (oldest first).', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <div class="wpat-logs-number-row">
                        <label class="wpat-logs-number">
                            <span class="wpat-label"><?php esc_html_e('Keep for (days)', 'unclutter-admin'); ?></span>
                            <input type="number" data-wpat-logs-setting="retention_days" min="1" max="3650" step="1"
                                   value="<?php echo esc_attr($wpat_logs_settings['retention_days']); ?>">
                            <span class="wpat-logs-hint"><?php esc_html_e('1 to 3650', 'unclutter-admin'); ?></span>
                        </label>
                        <label class="wpat-logs-number">
                            <span class="wpat-label"><?php esc_html_e('Maximum entries', 'unclutter-admin'); ?></span>
                            <input type="number" data-wpat-logs-setting="max_rows" min="1000" max="1000000" step="1000"
                                   value="<?php echo esc_attr($wpat_logs_settings['max_rows']); ?>">
                            <span class="wpat-logs-hint"><?php esc_html_e('1,000 to 1,000,000 (the three types combined)', 'unclutter-admin'); ?></span>
                        </label>
                    </div>
                </div>
            </div>
        </div>

        <!-- Privacidade -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Privacy', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Reduces the precision of stored IPs (useful for privacy laws such as GDPR and LGPD). Applies to new entries only.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-logs-setting="anonymize_ip" value="1" <?php checked($wpat_logs_settings['anonymize_ip']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Anonymize IPs (IPv4 x.x.x.0, IPv6 /48)', 'unclutter-admin'); ?></span>
                    </label>
                    <div class="wpat-field-note" style="margin-top:15px;">
                        <span class="dashicons dashicons-info"></span>
                        <span><?php esc_html_e('The IP comes from REMOTE_ADDR. Behind a proxy/CDN (Cloudflare etc.) entries may show the proxy\'s IP. Headers such as X-Forwarded-For are ignored because any client can forge them.', 'unclutter-admin'); ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal de detalhes (conteúdo montado no JS só com textContent/atributos seguros) -->
    <div class="wpat-logs-modal" hidden>
        <div class="wpat-logs-modal-backdrop" data-wpat-logs-close></div>
        <div class="wpat-logs-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="wpat-logs-modal-title" tabindex="-1">
            <div class="wpat-logs-modal-header">
                <h3 id="wpat-logs-modal-title"><?php esc_html_e('Entry details', 'unclutter-admin'); ?></h3>
                <button type="button" class="wpat-logs-modal-close" data-wpat-logs-close aria-label="<?php esc_attr_e('Close', 'unclutter-admin'); ?>">
                    <span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
                </button>
            </div>
            <div class="wpat-logs-modal-body"></div>
        </div>
    </div>

    <!-- Alvo do form de export: o download acontece sem sair da página. -->
    <iframe name="wpat-logs-export-frame" class="wpat-logs-export-frame" title="export" hidden></iframe>
</div>
