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
        <span><?php esc_html_e('As alterações são salvas automaticamente. Os bloqueios por IP valem só para login e API — o site continua navegável para todos.', 'wp-admin-toolkit'); ?></span>
    </div>

    <!-- =========================================================
         PROTEÇÃO DO LOGIN
         ========================================================= -->
    <div class="wpat-sec-group">
        <h3 class="wpat-sec-group-title"><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e('Proteção do login', 'wp-admin-toolkit'); ?></h3>

        <!-- Força bruta -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Bloqueio por tentativas', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Bloqueia temporariamente o IP que erra a senha muitas vezes. Vale para o login, “esqueci a senha”, XML-RPC, senhas de aplicativo e códigos 2FA.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="bf_enabled" value="1" <?php checked($wpat_sec['bf_enabled']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Ativar proteção contra força bruta', 'wp-admin-toolkit'); ?></span>
                    </label>

                    <div class="wpat-sec-sub" data-wpat-sec-parent="bf_enabled">
                        <div class="wpat-sec-number-row">
                            <label class="wpat-sec-number">
                                <span class="wpat-label"><?php esc_html_e('Falhas permitidas', 'wp-admin-toolkit'); ?></span>
                                <input type="number" data-wpat-sec-setting="bf_max_failures" min="3" max="100" step="1" value="<?php echo esc_attr($wpat_sec['bf_max_failures']); ?>">
                                <span class="wpat-sec-hint"><?php esc_html_e('3 a 100', 'wp-admin-toolkit'); ?></span>
                            </label>
                            <label class="wpat-sec-number">
                                <span class="wpat-label"><?php esc_html_e('Dentro de (min)', 'wp-admin-toolkit'); ?></span>
                                <input type="number" data-wpat-sec-setting="bf_window_minutes" min="1" max="1440" step="1" value="<?php echo esc_attr($wpat_sec['bf_window_minutes']); ?>">
                                <span class="wpat-sec-hint"><?php esc_html_e('1 a 1440', 'wp-admin-toolkit'); ?></span>
                            </label>
                            <label class="wpat-sec-number">
                                <span class="wpat-label"><?php esc_html_e('Bloquear por (min)', 'wp-admin-toolkit'); ?></span>
                                <input type="number" data-wpat-sec-setting="bf_lockout_minutes" min="1" max="10080" step="1" value="<?php echo esc_attr($wpat_sec['bf_lockout_minutes']); ?>">
                                <span class="wpat-sec-hint"><?php esc_html_e('1 a 10080 (7 dias)', 'wp-admin-toolkit'); ?></span>
                            </label>
                        </div>

                        <div class="wpat-sec-field">
                            <label class="wpat-label" for="wpat-sec-forbidden"><?php esc_html_e('Nomes de usuário proibidos', 'wp-admin-toolkit'); ?></label>
                            <textarea id="wpat-sec-forbidden" class="wpat-sec-textarea" rows="4" spellcheck="false" data-wpat-sec-setting="bf_forbidden_usernames" placeholder="admin"><?php echo esc_textarea($wpat_sec['bf_forbidden_usernames']); ?></textarea>
                            <p class="wpat-sec-hint"><?php esc_html_e('Um por linha. Quem tenta entrar com um destes nomes é bloqueado na hora — só se o usuário NÃO existir no site (robôs testam “admin” primeiro).', 'wp-admin-toolkit'); ?></p>
                            <div class="wpat-field-note warning wpat-sec-forbidden-existing" <?php echo $wpat_sec_existing ? '' : 'hidden'; ?>>
                                <span class="dashicons dashicons-warning"></span>
                                <span class="wpat-sec-forbidden-existing-text"><?php
                                if ($wpat_sec_existing) {
                                    printf(
                                        /* translators: %s: lista de nomes de usuário */
                                        esc_html__('Estes nomes existem neste site e por isso NÃO bloqueiam na hora (contam como falha comum): %s. Considere renomear essas contas.', 'wp-admin-toolkit'),
                                        esc_html(implode(', ', $wpat_sec_existing))
                                    );
                                }
                                ?></span>
                            </div>
                        </div>

                        <div class="wpat-field-note">
                            <span class="dashicons dashicons-info"></span>
                            <span><?php esc_html_e('Bloqueou você mesmo? Espere o tempo do bloqueio, entre de outra rede ou apague a option wpat_security_lockouts (WP-CLI: wp option delete wpat_security_lockouts).', 'wp-admin-toolkit'); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Lista de permissão -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('IPs nunca bloqueados', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Endereços do escritório, da agência ou de monitoramento. Eles não contam falhas nem são bloqueados.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <textarea class="wpat-sec-textarea is-code" rows="4" spellcheck="false" data-wpat-sec-setting="bf_whitelist" aria-label="<?php esc_attr_e('IPs nunca bloqueados', 'wp-admin-toolkit'); ?>" placeholder="203.0.113.10&#10;198.51.100.0/24&#10;2001:db8::/48"><?php echo esc_textarea($wpat_sec['bf_whitelist']); ?></textarea>
                    <p class="wpat-sec-hint"><?php esc_html_e('Um por linha: IP (IPv4 ou IPv6) ou faixa CIDR. “#” inicia um comentário. Linhas inválidas são descartadas ao salvar.', 'wp-admin-toolkit'); ?></p>
                    <div class="wpat-sec-inline-actions">
                        <button type="button" class="wpat-sec-btn wpat-sec-add-my-ip" <?php disabled($wpat_sec_ip === ''); ?>>
                            <span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
                            <?php esc_html_e('Adicionar meu IP', 'wp-admin-toolkit'); ?>
                        </button>
                        <span class="wpat-sec-hint wpat-sec-client-ip"><?php
                            /* translators: %s: IP do usuário atual */
                            printf(esc_html__('IP detectado para você agora: %s', 'wp-admin-toolkit'), '<code>' . esc_html($wpat_sec_ip !== '' ? $wpat_sec_ip : '—') . '</code>');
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
                    <h4><?php esc_html_e('Como identificar o IP', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Atrás de CDN ou proxy, todos os visitantes chegam com o IP do proxy. Compare os valores detectados com o seu IP real (ex.: “qual é meu IP” no Google) e escolha a fonte que mostra o seu.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <div class="wpat-sec-sources" role="radiogroup" aria-label="<?php esc_attr_e('Fonte do IP do visitante', 'wp-admin-toolkit'); ?>">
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
                                            <span class="wpat-sec-muted"><?php esc_html_e('Ausente neste acesso', 'wp-admin-toolkit'); ?></span>
                                        <?php elseif ($wpat_det['ip'] === '') : ?>
                                            <code><?php echo esc_html($wpat_det['raw']); ?></code>
                                            <span class="wpat-sec-muted"><?php esc_html_e('(sem IP válido — usaria REMOTE_ADDR)', 'wp-admin-toolkit'); ?></span>
                                        <?php else : ?>
                                            <code><?php echo esc_html($wpat_det['ip']); ?></code>
                                            <?php if ($wpat_src !== 'remote_addr' && $wpat_det['raw'] !== $wpat_det['ip']) : ?>
                                                <span class="wpat-sec-muted"><?php
                                                    /* translators: %s: valor bruto do cabeçalho */
                                                    printf(esc_html__('(cabeçalho: %s)', 'wp-admin-toolkit'), esc_html($wpat_det['raw']));
                                                ?></span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <p class="wpat-sec-hops">
                        <label for="wpat_sec_xff_trusted_hops"><?php esc_html_e('Proxies públicos na frente do site (só para X-Forwarded-For):', 'wp-admin-toolkit'); ?></label>
                        <input type="number" id="wpat_sec_xff_trusted_hops" min="1" max="5" step="1" class="small-text" value="<?php echo esc_attr((int) $wpat_sec['xff_trusted_hops']); ?>" data-wpat-sec-setting="xff_trusted_hops">
                        <span class="wpat-sec-hint"><?php esc_html_e('1 na maioria dos casos. Use 2 quando há uma CDN na frente do proxy da hospedagem (o último IP da lista é o da CDN). Um número maior que o real deixa o visitante escolher o próprio IP.', 'wp-admin-toolkit'); ?></span>
                    </p>

                    <div class="wpat-field-note warning">
                        <span class="dashicons dashicons-warning"></span>
                        <span>
                            <strong><?php esc_html_e('Atenção:', 'wp-admin-toolkit'); ?></strong>
                            <?php esc_html_e('escolha um cabeçalho só se o site estiver realmente atrás desse proxy/CDN. Sem o proxy, qualquer visitante pode forjar o cabeçalho para escapar do bloqueio ou para bloquear o IP de outra pessoa.', 'wp-admin-toolkit'); ?>
                            <?php esc_html_e('Mesmo atrás do proxy, CF-Connecting-IP e X-Forwarded-For podem ser forjados se o servidor de origem também aceitar conexões diretas (sem passar pelo proxy): nesse caso, restrinja a origem aos IPs do proxy no firewall da hospedagem.', 'wp-admin-toolkit'); ?>
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Bloqueios ativos -->
        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('IPs bloqueados agora', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Bloqueios expiram sozinhos. Desbloqueie manualmente quem foi bloqueado por engano.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <div class="wpat-sec-lockouts">
                        <div class="wpat-sec-toolbar">
                            <span class="wpat-sec-lockouts-count wpat-sec-hint" aria-live="polite"></span>
                            <button type="button" class="wpat-sec-btn wpat-sec-btn-danger wpat-sec-clear-lockouts">
                                <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                                <?php esc_html_e('Limpar todos', 'wp-admin-toolkit'); ?>
                            </button>
                        </div>
                        <div class="wpat-sec-table-wrap">
                            <table class="wpat-sec-table widefat">
                                <thead>
                                    <tr>
                                        <th class="col-ip"><?php esc_html_e('IP / usuário tentado', 'wp-admin-toolkit'); ?></th>
                                        <th class="col-reason"><?php esc_html_e('Motivo / até', 'wp-admin-toolkit'); ?></th>
                                        <th class="col-actions"><span class="screen-reader-text"><?php esc_html_e('Ações', 'wp-admin-toolkit'); ?></span></th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                        <div class="wpat-sec-empty" hidden>
                            <span class="dashicons dashicons-shield" aria-hidden="true"></span>
                            <p><?php esc_html_e('Nenhum IP bloqueado no momento.', 'wp-admin-toolkit'); ?></p>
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
        <h3 class="wpat-sec-group-title"><span class="dashicons dashicons-visibility" aria-hidden="true"></span><?php esc_html_e('Exposição de dados', 'wp-admin-toolkit'); ?></h3>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Mensagens de erro do login', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('O WordPress diz se o usuário existe (“usuário não registrado” × “senha incorreta”). Isso confirma nomes de usuário para robôs.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="mask_login_errors" value="1" <?php checked($wpat_sec['mask_login_errors']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Mostrar uma mensagem genérica', 'wp-admin-toolkit'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('Usuário ou senha errados viram “usuário, e-mail ou senha incorretos”, com o link “Esqueceu a senha?”. Mensagens de bloqueio e do 2FA continuam aparecendo normalmente.', 'wp-admin-toolkit'); ?></p>
                </div>
            </div>
        </div>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Listagem de usuários', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Robôs descobrem os logins por /?author=1, pela REST API (/wp-json/wp/v2/users), pelo oEmbed e pelo sitemap de usuários.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="block_user_enumeration" value="1" <?php checked($wpat_sec['block_user_enumeration']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Bloquear enumeração de usuários', 'wp-admin-toolkit'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('?author=N responde 404, a lista de usuários da REST API exige login (o editor de blocos continua funcionando para quem edita conteúdo), o oEmbed deixa de citar o autor e o sitemap de usuários é removido.', 'wp-admin-toolkit'); ?></p>
                </div>
            </div>
        </div>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('XML-RPC', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Interface antiga (xmlrpc.php) muito usada em ataques: testa centenas de senhas por requisição e serve para ataques de pingback.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="disable_xmlrpc" value="1" <?php checked($wpat_sec['disable_xmlrpc']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Desativar XML-RPC', 'wp-admin-toolkit'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('Remove todos os métodos (inclusive pingback), o cabeçalho X-Pingback e o link RSD do <head>.', 'wp-admin-toolkit'); ?></p>
                    <?php if ($wpat_sec_jetpack) : ?>
                        <div class="wpat-field-note warning">
                            <span class="dashicons dashicons-warning"></span>
                            <span>
                                <strong><?php esc_html_e('O Jetpack está ativo neste site.', 'wp-admin-toolkit'); ?></strong>
                                <?php esc_html_e('Ele depende do XML-RPC para se comunicar com o WordPress.com — desativar quebra a conexão, as estatísticas, o Publicize e outros recursos.', 'wp-admin-toolkit'); ?>
                            </span>
                        </div>
                    <?php else : ?>
                        <div class="wpat-field-note">
                            <span class="dashicons dashicons-info"></span>
                            <span><?php esc_html_e('Efeito colateral: o Jetpack e alguns aplicativos antigos (publicação pelo celular, editores desktop) usam XML-RPC.', 'wp-admin-toolkit'); ?></span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Senhas de aplicativo', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Senhas extras que dão acesso à REST API e ao XML-RPC sem passar pela tela de login (nem pelo 2FA).', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="disable_app_passwords" value="1" <?php checked($wpat_sec['disable_app_passwords']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Desativar senhas de aplicativo', 'wp-admin-toolkit'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('As senhas já criadas param de funcionar e a seção some do perfil (fica um aviso no lugar).', 'wp-admin-toolkit'); ?></p>
                    <div class="wpat-field-note">
                        <span class="dashicons dashicons-info"></span>
                        <span><?php esc_html_e('Efeito colateral: integrações que usam senha de aplicativo param (aplicativo oficial do WordPress, Zapier/Make, automações e alguns plugins de backup ou deploy).', 'wp-admin-toolkit'); ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- =========================================================
         ARQUIVOS
         ========================================================= -->
    <div class="wpat-sec-group">
        <h3 class="wpat-sec-group-title"><span class="dashicons dashicons-media-code" aria-hidden="true"></span><?php esc_html_e('Arquivos', 'wp-admin-toolkit'); ?></h3>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('PHP na pasta de uploads', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('A pasta de uploads só deveria ter imagens e documentos. Um .php ali quase sempre é um backdoor enviado por um plugin vulnerável.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="block_php_uploads" value="1" <?php checked($wpat_sec['block_php_uploads']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Bloquear execução de PHP em uploads', 'wp-admin-toolkit'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('Grava um bloco marcado (“# BEGIN WP Admin Toolkit”) no .htaccess da pasta de uploads, sem mexer no resto do arquivo. Desligar remove só esse bloco.', 'wp-admin-toolkit'); ?></p>

                    <div class="wpat-sec-status wpat-sec-ht-status is-<?php echo esc_attr($wpat_sec_ht['level']); ?>" aria-live="polite">
                        <span class="dashicons <?php echo esc_attr($wpat_sec_level_icons[$wpat_sec_ht['level']] ?? 'dashicons-info'); ?>" aria-hidden="true"></span>
                        <span class="wpat-sec-status-text"><?php echo esc_html($wpat_sec_ht['text']); ?></span>
                    </div>

                    <?php if ($wpat_sec_ht['server'] === 'nginx') : ?>
                        <pre class="wpat-sec-code"><?php echo esc_html($wpat_sec_ht['nginx_snippet']); ?></pre>
                    <?php else : ?>
                        <details class="wpat-sec-details">
                            <summary><?php esc_html_e('O servidor é Nginx? Ver a regra equivalente', 'wp-admin-toolkit'); ?></summary>
                            <pre class="wpat-sec-code"><?php echo esc_html($wpat_sec_ht['nginx_snippet']); ?></pre>
                        </details>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Integridade do WordPress', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Compara os arquivos do core com os checksums oficiais do WordPress.org e procura arquivos PHP estranhos em wp-admin/ e wp-includes/ (onde invasores escondem backdoors).', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="integrity_enabled" value="1" <?php checked($wpat_sec['integrity_enabled']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Verificar uma vez por dia', 'wp-admin-toolkit'); ?></span>
                    </label>
                    <p class="wpat-sec-hint wpat-sec-after-toggle"><?php esc_html_e('Plugins, temas e uploads (wp-content/) não entram nesta verificação. Problemas novos geram registro nos Logs e alerta por e-mail.', 'wp-admin-toolkit'); ?></p>

                    <div class="wpat-sec-integrity">
                        <div class="wpat-sec-integrity-result" aria-live="polite"></div>
                        <div class="wpat-sec-inline-actions">
                            <button type="button" class="wpat-sec-btn wpat-sec-btn-primary wpat-sec-run-integrity">
                                <span class="dashicons dashicons-update" aria-hidden="true"></span>
                                <?php esc_html_e('Verificar agora', 'wp-admin-toolkit'); ?>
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
        <h3 class="wpat-sec-group-title"><span class="dashicons dashicons-admin-network" aria-hidden="true"></span><?php esc_html_e('Senhas', 'wp-admin-toolkit'); ?></h3>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Senhas fortes', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Recusa senhas fracas ao criar usuário, editar perfil e redefinir senha (inclusive no WooCommerce). Senhas atuais não são afetadas.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="strong_passwords" value="1" <?php checked($wpat_sec['strong_passwords']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Exigir senhas fortes', 'wp-admin-toolkit'); ?></span>
                    </label>
                    <div class="wpat-sec-sub" data-wpat-sec-parent="strong_passwords">
                        <label class="wpat-sec-select">
                            <span class="wpat-label"><?php esc_html_e('Para quem', 'wp-admin-toolkit'); ?></span>
                            <select data-wpat-sec-setting="strong_passwords_scope">
                                <option value="publishers" <?php selected($wpat_sec['strong_passwords_scope'], 'publishers'); ?>><?php esc_html_e('Autores, editores e administradores', 'wp-admin-toolkit'); ?></option>
                                <option value="all" <?php selected($wpat_sec['strong_passwords_scope'], 'all'); ?>><?php esc_html_e('Todos, até assinantes e clientes', 'wp-admin-toolkit'); ?></option>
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
                    <h4><?php esc_html_e('Senhas vazadas', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Recusa senhas que já apareceram em vazamentos de dados — são as primeiras que os robôs testam. No login, avisa quem ainda usa uma delas.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <label class="wpat-toggle">
                        <input type="checkbox" data-wpat-sec-setting="breached_passwords" value="1" <?php checked($wpat_sec['breached_passwords']); ?>>
                        <span class="wpat-toggle-slider"></span>
                        <span class="wpat-toggle-label"><?php esc_html_e('Bloquear senhas vazadas', 'wp-admin-toolkit'); ?></span>
                    </label>
                    <div class="wpat-sec-sub" data-wpat-sec-parent="breached_passwords">
                        <label class="wpat-sec-select">
                            <span class="wpat-label"><?php esc_html_e('Para quem', 'wp-admin-toolkit'); ?></span>
                            <select data-wpat-sec-setting="breached_passwords_scope">
                                <option value="admins" <?php selected($wpat_sec['breached_passwords_scope'], 'admins'); ?>><?php esc_html_e('Administradores', 'wp-admin-toolkit'); ?></option>
                                <option value="publishers" <?php selected($wpat_sec['breached_passwords_scope'], 'publishers'); ?>><?php esc_html_e('Autores, editores e administradores', 'wp-admin-toolkit'); ?></option>
                                <option value="all" <?php selected($wpat_sec['breached_passwords_scope'], 'all'); ?>><?php esc_html_e('Todos, até assinantes e clientes', 'wp-admin-toolkit'); ?></option>
                            </select>
                        </label>
                        <div class="wpat-field-note">
                            <span class="dashicons dashicons-privacy"></span>
                            <span><?php esc_html_e('Consulta a base pública Have I Been Pwned por k-anonimato: só os 5 primeiros caracteres do hash SHA-1 da senha saem do servidor; a comparação é feita aqui. A senha nunca é enviada, gravada nem registrada. Se o serviço estiver fora do ar, a senha é aceita (o login nunca trava por isso).', 'wp-admin-toolkit'); ?></span>
                        </div>
                        <p class="wpat-sec-hint"><?php esc_html_e('No login, a checagem roda no máximo 1 vez por dia por usuário, depois que a página já respondeu. Se a senha estiver vazada, o usuário vê um aviso no painel até trocá-la.', 'wp-admin-toolkit'); ?></p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- =========================================================
         ALERTAS
         ========================================================= -->
    <div class="wpat-sec-group">
        <h3 class="wpat-sec-group-title"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span><?php esc_html_e('Alertas', 'wp-admin-toolkit'); ?></h3>

        <div class="wpat-section">
            <div class="wpat-row">
                <div class="wpat-col-left">
                    <h4><?php esc_html_e('Destinatários', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Quem recebe os alertas por e-mail. Vazio = e-mail do administrador do site.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <textarea class="wpat-sec-textarea" rows="3" spellcheck="false" data-wpat-sec-setting="alert_recipients" aria-label="<?php esc_attr_e('Destinatários dos alertas', 'wp-admin-toolkit'); ?>" placeholder="<?php echo esc_attr($wpat_sec_admin); ?>"><?php echo esc_textarea($wpat_sec['alert_recipients']); ?></textarea>
                    <p class="wpat-sec-hint"><?php esc_html_e('Um e-mail por linha (até 20).', 'wp-admin-toolkit'); ?></p>
                    <div class="wpat-field-note warning wpat-sec-invalid" data-wpat-sec-invalid="recipients" hidden>
                        <span class="dashicons dashicons-warning"></span>
                        <span class="wpat-sec-invalid-text"></span>
                    </div>
                    <div class="wpat-sec-inline-actions">
                        <button type="button" class="wpat-sec-btn wpat-sec-test-alert">
                            <span class="dashicons dashicons-email" aria-hidden="true"></span>
                            <?php esc_html_e('Enviar e-mail de teste', 'wp-admin-toolkit'); ?>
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
                    <h4><?php esc_html_e('Quando avisar', 'wp-admin-toolkit'); ?></h4>
                    <p><?php esc_html_e('Os e-mails são de texto puro, com site, data/hora, IP, usuário e um link para esta aba.', 'wp-admin-toolkit'); ?></p>
                </div>
                <div class="wpat-col-right">
                    <div class="wpat-sec-checks">
                        <div class="wpat-sec-check">
                            <label class="wpat-checkbox">
                                <input type="checkbox" data-wpat-sec-setting="alert_on_lockout" value="1" <?php checked($wpat_sec['alert_on_lockout']); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('IP bloqueado no login', 'wp-admin-toolkit'); ?></strong></span>
                            </label>
                            <p class="wpat-sec-hint"><?php esc_html_e('Um e-mail por bloqueio, no máximo 10 por hora (num ataque distribuído o resto fica só nos Logs).', 'wp-admin-toolkit'); ?></p>
                        </div>
                        <div class="wpat-sec-check">
                            <label class="wpat-checkbox">
                                <input type="checkbox" data-wpat-sec-setting="alert_on_admin_login" value="1" <?php checked($wpat_sec['alert_on_admin_login']); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('Login de administrador', 'wp-admin-toolkit'); ?></strong></span>
                            </label>
                            <div class="wpat-sec-sub is-nested" data-wpat-sec-parent="alert_on_admin_login">
                                <label class="wpat-checkbox">
                                    <input type="checkbox" data-wpat-sec-setting="alert_admin_login_new_ip_only" value="1" <?php checked($wpat_sec['alert_admin_login_new_ip_only']); ?>>
                                    <span class="wpat-checkbox-mark"></span>
                                    <span class="wpat-checkbox-label"><?php esc_html_e('Só quando o IP for novo (fora dos últimos 10 usados pela pessoa)', 'wp-admin-toolkit'); ?></span>
                                </label>
                            </div>
                        </div>
                        <div class="wpat-sec-check">
                            <label class="wpat-checkbox">
                                <input type="checkbox" data-wpat-sec-setting="alert_on_integrity" value="1" <?php checked($wpat_sec['alert_on_integrity']); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php esc_html_e('Arquivos do WordPress alterados', 'wp-admin-toolkit'); ?></strong></span>
                            </label>
                            <p class="wpat-sec-hint"><?php esc_html_e('Só quando a verificação de integridade encontra um problema NOVO.', 'wp-admin-toolkit'); ?></p>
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
