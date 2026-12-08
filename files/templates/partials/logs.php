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
    'activity' => __('Todas as ações', 'unclutter-admin'),
    'email'    => __('Todos os status', 'unclutter-admin'),
    'error'    => __('Todos os tipos', 'unclutter-admin'),
];

$wpat_logs_groups = [
    'activity_auth' => [
        __('Login e senha', 'unclutter-admin'),
        __('Logins, logouts, falhas de login e redefinições de senha.', 'unclutter-admin'),
    ],
    'activity_content' => [
        __('Conteúdo e mídia', 'unclutter-admin'),
        __('Publicação, edição, lixeira e exclusão de posts, páginas, snippets e mídia.', 'unclutter-admin'),
    ],
    'activity_users_plugins_themes' => [
        __('Usuários, plugins e temas', 'unclutter-admin'),
        __('Usuários criados/excluídos, mudança de função e perfil; ativação, instalação e atualização de plugins, temas e do WordPress.', 'unclutter-admin'),
    ],
    'activity_settings' => [
        __('Configurações', 'unclutter-admin'),
        __('Principais configurações do WordPress (valor antigo → novo) e configurações deste plugin (só os campos alterados).', 'unclutter-admin'),
    ],
];

/**
 * Linha de estatísticas (o JS refaz o mesmo texto depois de salvar/limpar).
 */
$wpat_logs_stats_text = function ($stats) {
    if (empty($stats['total'])) {
        return __('Nenhum registro ainda.', 'unclutter-admin');
    }
    $text = sprintf(
        /* translators: 1: atividades, 2: e-mails, 3: erros distintos, 4: ocorrências de erro */
        __('Atividades: %1$s · E-mails: %2$s · Erros: %3$s (%4$s ocorrências)', 'unclutter-admin'),
        number_format_i18n($stats['activity']),
        number_format_i18n($stats['email']),
        number_format_i18n($stats['error']),
        number_format_i18n($stats['error_occurrences'])
    );
    if (!empty($stats['oldest'])) {
        /* translators: %s: data do registro mais antigo */
        $text .= ' · ' . sprintf(__('Registro mais antigo: %s', 'unclutter-admin'), $stats['oldest']);
    }
    return $text;
};
?>

<div class="wpat-logs" id="wpat-logs">

    <?php if (!$wpat_logs_ready) : ?>
        <div class="wpat-field-note warning wpat-logs-notice">
            <span class="dashicons dashicons-warning"></span>
            <span><?php esc_html_e('A tabela de logs ainda não existe ou não pôde ser criada. Recarregue a página; se o aviso continuar, verifique se o usuário do banco tem permissão para CREATE TABLE.', 'unclutter-admin'); ?></span>
        </div>
    <?php endif; ?>

    <!-- Sub-abas (troca feita no JS, sem recarregar) -->
    <div class="wpat-logs-tabs" role="tablist" aria-label="<?php esc_attr_e('Tipos de log', 'unclutter-admin'); ?>">
        <?php foreach ($wpat_logs_types as $wpat_type => $wpat_label) : ?>
            <button type="button" class="wpat-logs-tab" role="tab" id="wpat-logs-tab-<?php echo esc_attr($wpat_type); ?>"
                    data-tab="<?php echo esc_attr($wpat_type); ?>" aria-controls="wpat-logs-panel-<?php echo esc_attr($wpat_type); ?>" aria-selected="false">
                <?php echo esc_html($wpat_label); ?>
            </button>
        <?php endforeach; ?>
        <button type="button" class="wpat-logs-tab" role="tab" id="wpat-logs-tab-settings"
                data-tab="settings" aria-controls="wpat-logs-panel-settings" aria-selected="false">
            <span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
            <?php esc_html_e('Configurações', 'unclutter-admin'); ?>
        </button>
    </div>

    <?php foreach ($wpat_logs_types as $wpat_type => $wpat_label) : ?>
        <div class="wpat-logs-panel" id="wpat-logs-panel-<?php echo esc_attr($wpat_type); ?>" role="tabpanel"
             aria-labelledby="wpat-logs-tab-<?php echo esc_attr($wpat_type); ?>" data-panel="<?php echo esc_attr($wpat_type); ?>" hidden>

            <div class="wpat-logs-toolbar">
                <select class="wpat-logs-f-period" aria-label="<?php esc_attr_e('Período', 'unclutter-admin'); ?>">
                    <option value="all"><?php esc_html_e('Todo o período', 'unclutter-admin'); ?></option>
                    <option value="today"><?php esc_html_e('Hoje', 'unclutter-admin'); ?></option>
                    <option value="7d"><?php esc_html_e('Últimos 7 dias', 'unclutter-admin'); ?></option>
                    <option value="30d"><?php esc_html_e('Últimos 30 dias', 'unclutter-admin'); ?></option>
                    <option value="custom"><?php esc_html_e('Personalizado', 'unclutter-admin'); ?></option>
                </select>

                <span class="wpat-logs-range" hidden>
                    <input type="date" class="wpat-logs-f-from" aria-label="<?php esc_attr_e('De', 'unclutter-admin'); ?>">
                    <span class="wpat-logs-range-sep">–</span>
                    <input type="date" class="wpat-logs-f-to" aria-label="<?php esc_attr_e('Até', 'unclutter-admin'); ?>">
                </span>

                <select class="wpat-logs-f-user" aria-label="<?php esc_attr_e('Usuário', 'unclutter-admin'); ?>">
                    <option value=""><?php esc_html_e('Todos os usuários', 'unclutter-admin'); ?></option>
                </select>

                <select class="wpat-logs-f-event" aria-label="<?php echo esc_attr($wpat_logs_action_placeholder[$wpat_type]); ?>">
                    <option value=""><?php echo esc_html($wpat_logs_action_placeholder[$wpat_type]); ?></option>
                </select>

                <?php if ($wpat_type !== 'email') : ?>
                    <select class="wpat-logs-f-level" aria-label="<?php esc_attr_e('Nível', 'unclutter-admin'); ?>">
                        <option value=""><?php esc_html_e('Todos os níveis', 'unclutter-admin'); ?></option>
                        <?php foreach ($wpat_logs_levels as $wpat_level => $wpat_level_label) : ?>
                            <option value="<?php echo esc_attr($wpat_level); ?>"><?php echo esc_html($wpat_level_label); ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>

                <input type="search" class="wpat-logs-f-search" placeholder="<?php esc_attr_e('Buscar...', 'unclutter-admin'); ?>"
                       aria-label="<?php esc_attr_e('Buscar nos registros', 'unclutter-admin'); ?>">

                <span class="wpat-logs-toolbar-actions">
                    <button type="button" class="wpat-logs-btn wpat-logs-export">
                        <span class="dashicons dashicons-download" aria-hidden="true"></span>
                        <?php esc_html_e('Exportar CSV', 'unclutter-admin'); ?>
                    </button>
                    <button type="button" class="wpat-logs-btn wpat-logs-btn-danger wpat-logs-clear" data-label="<?php echo esc_attr($wpat_label); ?>">
                        <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                        <?php esc_html_e('Limpar', 'unclutter-admin'); ?>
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
                <?php esc_html_e('As alterações são salvas automaticamente e valem a partir da próxima página carregada.', 'unclutter-admin'); ?>
                <strong class="wpat-logs-stats"><?php echo esc_html($wpat_logs_stats_text($wpat_logs_stats)); ?></strong>
            </span>
        </div>

        <!-- Atividades -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Registro de atividades', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Quem fez o quê, quando e de qual IP: logins, conteúdo, usuários, plugins, temas e configurações.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-logs-setting="activity_enabled" value="1" <?php checked($wpat_logs_settings['activity_enabled']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Registrar atividades', 'unclutter-admin'); ?></span>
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
                    <h4><?php esc_html_e('Registro de e-mails', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Todo e-mail enviado pelo site via wp_mail(): destinatário, assunto, cabeçalhos, anexos e o resultado do envio.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-logs-setting="email_enabled" value="1" <?php checked($wpat_logs_settings['email_enabled']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Registrar e-mails', 'unclutter-admin'); ?></span>
                    </label>

                    <div class="wpat-logs-sub" data-wpat-logs-parent="email_enabled">
                        <div class="wpat-logs-sub-item">
                            <label class="wpat-checkbox">
                                <input type="checkbox" data-wpat-logs-setting="email_store_body" value="1" <?php checked($wpat_logs_settings['email_store_body']); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('Guardar o corpo dos e-mails', 'unclutter-admin'); ?></strong></span>
                            </label>
                            <p class="wpat-logs-hint"><?php esc_html_e('Até 100 KB por e-mail. E-mails em HTML são exibidos isolados (sem scripts nem imagens externas).', 'unclutter-admin'); ?></p>
                        </div>
                        <div class="wpat-field-note warning">
                            <span class="dashicons dashicons-warning"></span>
                            <span>
                                <strong><?php esc_html_e('Atenção:', 'unclutter-admin'); ?></strong>
                                <?php esc_html_e('e-mails de redefinição de senha e de confirmação contêm links de acesso válidos. Com esta opção ligada, esses links ficam visíveis para qualquer pessoa que consiga abrir esta aba.', 'unclutter-admin'); ?>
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
                    <h4><?php esc_html_e('Registro de erros PHP', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Warnings e erros fatais com arquivo, linha e o componente de origem (plugin, tema ou core). Repetições do mesmo erro em 24h viram um contador.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-logs-setting="error_enabled" value="1" <?php checked($wpat_logs_settings['error_enabled']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Registrar erros PHP', 'unclutter-admin'); ?></span>
                    </label>

                    <div class="wpat-logs-sub" data-wpat-logs-parent="error_enabled">
                        <div class="wpat-logs-sub-item">
                            <label class="wpat-checkbox">
                                <input type="checkbox" data-wpat-logs-setting="error_include_notices" value="1" <?php checked($wpat_logs_settings['error_include_notices']); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('Incluir notices e deprecated', 'unclutter-admin'); ?></strong></span>
                            </label>
                            <p class="wpat-logs-hint"><?php esc_html_e('Costumam ser muito numerosos. O que o PHP reporta também depende do WP_DEBUG (com ele desligado, o WordPress já filtra notices).', 'unclutter-admin'); ?></p>
                        </div>
                        <div class="wpat-field-note">
                            <span class="dashicons dashicons-info"></span>
                            <span><?php esc_html_e('O registro não substitui o debug.log: o tratamento padrão do PHP e de outras ferramentas (como o Query Monitor) continua funcionando normalmente.', 'unclutter-admin'); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Retenção -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Retenção', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Uma vez por dia, registros mais antigos que o período e o excedente do limite total são apagados (os mais antigos primeiro).', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <div class="wpat-logs-number-row">
                        <label class="wpat-logs-number">
                            <span class="wpat-label"><?php esc_html_e('Guardar por (dias)', 'unclutter-admin'); ?></span>
                            <input type="number" data-wpat-logs-setting="retention_days" min="1" max="3650" step="1"
                                   value="<?php echo esc_attr($wpat_logs_settings['retention_days']); ?>">
                            <span class="wpat-logs-hint"><?php esc_html_e('1 a 3650', 'unclutter-admin'); ?></span>
                        </label>
                        <label class="wpat-logs-number">
                            <span class="wpat-label"><?php esc_html_e('Máximo de registros', 'unclutter-admin'); ?></span>
                            <input type="number" data-wpat-logs-setting="max_rows" min="1000" max="1000000" step="1000"
                                   value="<?php echo esc_attr($wpat_logs_settings['max_rows']); ?>">
                            <span class="wpat-logs-hint"><?php esc_html_e('1.000 a 1.000.000 (somando os três tipos)', 'unclutter-admin'); ?></span>
                        </label>
                    </div>
                </div>
            </div>
        </div>

        <!-- Privacidade -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Privacidade', 'unclutter-admin'); ?></h4>
                    <p><?php esc_html_e('Reduz a precisão dos IPs guardados (útil para LGPD). Vale só para registros novos.', 'unclutter-admin'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-logs-setting="anonymize_ip" value="1" <?php checked($wpat_logs_settings['anonymize_ip']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Anonimizar IPs (IPv4 x.x.x.0, IPv6 /48)', 'unclutter-admin'); ?></span>
                    </label>
                    <div class="wpat-field-note" style="margin-top:15px;">
                        <span class="dashicons dashicons-info"></span>
                        <span><?php esc_html_e('O IP vem do REMOTE_ADDR. Atrás de proxy/CDN (Cloudflare etc.) os registros podem mostrar o IP do proxy — cabeçalhos como X-Forwarded-For são ignorados porque qualquer cliente pode falsificá-los.', 'unclutter-admin'); ?></span>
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
                <h3 id="wpat-logs-modal-title"><?php esc_html_e('Detalhes do registro', 'unclutter-admin'); ?></h3>
                <button type="button" class="wpat-logs-modal-close" data-wpat-logs-close aria-label="<?php esc_attr_e('Fechar', 'unclutter-admin'); ?>">
                    <span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
                </button>
            </div>
            <div class="wpat-logs-modal-body"></div>
        </div>
    </div>

    <!-- Alvo do form de export: o download acontece sem sair da página. -->
    <iframe name="wpat-logs-export-frame" class="wpat-logs-export-frame" title="export" hidden></iframe>
</div>
