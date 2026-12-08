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
    /* translators: 1: "N usuários" com 2FA, 2: pendentes */
    __('%1$s com 2FA ativo · %2$s pendente(s) nas funções obrigatórias', 'unclutter-admin'),
    $wpat_2fa_stats['active'] === 1
        ? __('1 usuário', 'unclutter-admin')
        /* translators: %s: quantidade */
        : sprintf(__('%s usuários', 'unclutter-admin'), number_format_i18n($wpat_2fa_stats['active'])),
    number_format_i18n($wpat_2fa_stats['pending'])
);
?>

<div class="wpat-2fa-settings" id="wpat-2fa-settings"
     data-wpat-2fa-own-roles="<?php echo esc_attr(wp_json_encode($wpat_2fa_my_roles)); ?>"
     data-wpat-2fa-self-active="<?php echo $wpat_2fa_me_active ? '1' : '0'; ?>">

    <h3 class="wpat-2fa-settings-title">
        <span class="dashicons dashicons-smartphone" aria-hidden="true"></span>
        <?php esc_html_e('Verificação em duas etapas (2FA)', 'unclutter-admin'); ?>
    </h3>

    <?php if ($wpat_2fa_emergency) : ?>
        <div class="wpat-field-note warning wpat-2fa-settings-note">
            <span class="dashicons dashicons-warning"></span>
            <span><?php esc_html_e('A constante WPAT_DISABLE_2FA está ativa no wp-config.php: nada abaixo está valendo e o login não pede código. Remova-a quando o acesso estiver normalizado.', 'unclutter-admin'); ?></span>
        </div>
    <?php endif; ?>

    <?php if (!$wpat_2fa_crypto) : ?>
        <div class="wpat-field-note warning wpat-2fa-settings-note">
            <span class="dashicons dashicons-warning"></span>
            <span><?php esc_html_e('Indisponível neste servidor: o PHP não tem libsodium nem OpenSSL com AES-256-GCM, necessários para guardar as chaves com segurança.', 'unclutter-admin'); ?></span>
        </div>
    <?php endif; ?>

    <div class="wpat-field-note wpat-2fa-settings-note">
        <span class="dashicons dashicons-info"></span>
        <span>
            <?php esc_html_e('As alterações são salvas automaticamente.', 'unclutter-admin'); ?>
            <strong class="wpat-2fa-stats" data-wpat-2fa-stats><?php echo esc_html($wpat_2fa_stats_text); ?></strong>
        </span>
    </div>

    <!-- Ligado/desligado -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Verificação em duas etapas', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Depois da senha, o login pede um código de 6 dígitos de um app autenticador (TOTP). Cada usuário ativa no próprio perfil.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox" data-wpat-2fa-setting="enabled" value="1" <?php checked(!empty($wpat_2fa_settings['enabled'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Permitir 2FA neste site', 'unclutter-admin'); ?></span>
                </label>
                <p class="wpat-2fa-hint"><?php esc_html_e('Desligado: a opção some dos perfis e o login não pede código. As chaves já configuradas ficam guardadas e voltam a valer ao religar.', 'unclutter-admin'); ?></p>
                <div class="wpat-field-note">
                    <span class="dashicons dashicons-sos"></span>
                    <span>
                        <strong><?php esc_html_e('Perdeu o acesso?', 'unclutter-admin'); ?></strong>
                        <?php esc_html_e('Cada usuário pode entrar com um dos códigos de recuperação. Um administrador pode redefinir o 2FA de outra conta no perfil dela. Em último caso, adicione ao wp-config.php:', 'unclutter-admin'); ?>
                        <code>define('WPAT_DISABLE_2FA', true);</code>
                        <?php esc_html_e('— o site para de exigir o código até a linha ser removida.', 'unclutter-admin'); ?>
                    </span>
                </div>
            </div>
        </div>
    </div>

    <!-- Funções obrigatórias -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Funções obrigatórias', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Usuários destas funções precisam configurar o 2FA. Eles não podem desativá-lo, só reconfigurar. "Todos" inclui clientes, assinantes e funções criadas depois.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-checkbox-grid wpat-2fa-roles">
                    <label class="wpat-checkbox wpat-checkbox-all">
                        <input type="checkbox" data-wpat-2fa-setting="required_all" data-wpat-2fa-role-all value="1"
                            <?php checked(!empty($wpat_2fa_settings['required_all'])); ?>>
                        <span class="wpat-checkbox-mark"></span>
                        <span class="wpat-checkbox-label"><strong><?php esc_html_e('Todos', 'unclutter-admin'); ?></strong></span>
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
                    <span><?php esc_html_e('Inclui a sua própria função e você ainda não configurou o 2FA: configure no seu perfil antes do fim do prazo.', 'unclutter-admin'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Prazos -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Prazos', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Prazo de adaptação para quem passou a ser obrigado a usar 2FA, e por quanto tempo um navegador pode pular o código.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-2fa-number-row">
                    <label class="wpat-2fa-number">
                        <span class="wpat-label"><?php esc_html_e('Prazo de adaptação (dias)', 'unclutter-admin'); ?></span>
                        <input type="number" data-wpat-2fa-setting="grace_days" min="0" max="90" step="1"
                               value="<?php echo esc_attr((string) $wpat_2fa_settings['grace_days']); ?>">
                        <span class="wpat-2fa-hint"><?php esc_html_e('0 a 90. Conta a partir do primeiro acesso de cada usuário depois da exigência; durante o prazo ele vê um aviso no painel. Depois, o login exige a configuração. 0 = exigir já no próximo acesso.', 'unclutter-admin'); ?></span>
                    </label>
                    <label class="wpat-2fa-number">
                        <span class="wpat-label"><?php esc_html_e('Lembrar dispositivo (dias)', 'unclutter-admin'); ?></span>
                        <input type="number" data-wpat-2fa-setting="remember_device_days" min="0" max="90" step="1"
                               value="<?php echo esc_attr((string) $wpat_2fa_settings['remember_device_days']); ?>">
                        <span class="wpat-2fa-hint"><?php esc_html_e('0 a 90. Mostra a opção "Lembrar este dispositivo" na tela do código; 0 desliga (e invalida os dispositivos já lembrados). A senha continua sendo pedida.', 'unclutter-admin'); ?></span>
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
                <p><?php esc_html_e('O XML-RPC (apps antigos, Jetpack, editores externos) não tem como pedir o código.', 'unclutter-admin'); ?></p>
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
                    <span><?php esc_html_e('Senhas de aplicativo (Usuários → Perfil → Senhas de aplicativo) continuam funcionando no XML-RPC e na API REST mesmo com 2FA: são chaves aleatórias criadas para um app específico e podem ser revogadas a qualquer momento.', 'unclutter-admin'); ?></span>
                </div>
            </div>
        </div>
    </div>
</div>
