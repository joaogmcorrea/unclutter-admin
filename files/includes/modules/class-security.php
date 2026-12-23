<?php
/**
 * Módulo Segurança — proteção do login, exposição de dados, arquivos, senhas e alertas.
 *
 * As ideias vieram da análise do Wordfence 9.0.2, mas tudo aqui foi escrito do zero
 * (nenhum trecho copiado — o Wordfence é GPLv3). Não há firewall: só o que o próprio
 * WordPress consegue fazer com segurança via hooks.
 *
 * Visão geral (o "porquê" das escolhas não óbvias fica nos comentários de cada bloco):
 * - Os hooks de login são registrados NO CONSTRUTOR e este módulo é criado ANTES do
 *   WPAT_Utilities em WPAT_Core::load_modules(), por garantia: a "URL de login
 *   customizada" (Utilities) carrega o wp-login.php no wp_loaded, depois de todos os
 *   módulos, mas o bloqueio não pode depender de quando o login é servido.
 * - O bloqueio por IP vale só para autenticação (login, XML-RPC, senhas de aplicativo,
 *   "esqueci a senha"). O site continua navegável para o IP bloqueado.
 * - Nada aqui pode derrubar o login do site: os callbacks rodam em try/catch(Throwable)
 *   e, na dúvida, devolvem o valor original do filtro (fail-open).
 * - API estática para o módulo 2FA: get_client_ip(), is_ip_locked(), send_alert() e a
 *   action wpat_2fa_failed (contada como senha errada).
 * - Este arquivo pode ser incluído sozinho (uninstall.php roda sem o plugin carregado):
 *   nada é executado no escopo do arquivo e a classe não depende de outras classes.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPAT_Security {

    const OPTION           = 'wpat_security';
    const LOCKOUTS_OPTION  = 'wpat_security_lockouts';
    const INTEGRITY_OPTION = 'wpat_security_integrity';
    const CRON_HOOK        = 'wpat_security_integrity_check';
    const NONCE_ACTION     = 'wpat_security';

    const LOGIN_IPS_META = '_wpat_security_login_ips';
    const BREACHED_META  = '_wpat_security_breached';

    const LOCK_ERROR_CODE = 'wpat_locked';

    const HTACCESS_BEGIN = '# BEGIN Unclutter Admin';
    const HTACCESS_END   = '# END Unclutter Admin';
    // Marcadores de quando o plugin se chamava WP Admin Toolkit: reconhecidos e trocados pelo atual.
    const HTACCESS_LEGACY_MARKERS = [['# BEGIN WP Admin Toolkit', '# END WP Admin Toolkit']];

    // Transients: todos com prefixo wpat_ (o uninstall.php já varre _transient_wpat_%).
    const T_FAIL           = 'wpat_sec_fail_';       // + md5(ip): contador de falhas da janela
    const T_HIBP_CHECKED   = 'wpat_sec_hibp_';       // + user_id + impressão da senha: checagem no login
    const T_HIBP_DOWN      = 'wpat_sec_hibp_down';   // registra "HIBP indisponível" no máx. 1x/h
    const T_ALERT_COUNT    = 'wpat_sec_alerts';      // teto global de e-mails de alerta por hora
    const T_LOCK_ALERTS    = 'wpat_sec_lock_alerts'; // teto de e-mails de bloqueio por hora
    const T_INTEGRITY_LOCK = 'wpat_sec_integrity_lock';
    const T_HTACCESS_SYNC  = 'wpat_sec_htaccess_sync';

    const MAX_LOCKOUTS             = 1000; // a option não pode crescer sem limite num ataque distribuído
    const MAX_LIST_LINES           = 500;
    const MAX_RECIPIENTS           = 20;
    const MAX_LOGIN_IPS            = 10;
    const INTEGRITY_LIST_CAP       = 200;
    // Chaves "já alertadas": acima do total de arquivos do núcleo (+ cap de PHP
    // desconhecido), para não truncar na prática — o que fica fora volta como "novo".
    const INTEGRITY_KEYS_CAP       = 5000;
    const MAX_ALERTS_PER_HOUR      = 50;
    const MAX_LOCK_ALERTS_PER_HOUR = 10;

    const HIBP_ENDPOINT = 'https://api.pwnedpasswords.com/range/';
    const HIBP_TIMEOUT  = 4;

    const IP_SOURCES      = ['remote_addr', 'cf_connecting_ip', 'x_forwarded_for', 'x_real_ip'];
    const STRONG_SCOPES   = ['publishers', 'all'];
    const BREACHED_SCOPES = ['admins', 'publishers', 'all'];

    // Códigos do core que contam como "usuário/senha errados" — e os ÚNICOS que a
    // máscara reescreve (mensagens do 2FA e o nosso próprio bloqueio passam intactos).
    const FAILURE_CODES = ['invalid_username', 'invalid_email', 'incorrect_password'];

    // Muita gente apaga estes arquivos de propósito (hardening). Ausência deles não é
    // problema de integridade; modificação continua sendo reportada.
    const IGNORE_MISSING = ['readme.html', 'license.txt', 'wp-config-sample.php', 'wp-admin/install.php', 'xmlrpc.php'];

    // Palavras óbvias (comparadas em minúsculas, também depois de desfazer o "leet":
    // p@ssw0rd → password). Só termos com 5+ letras ou muito óbvios, para não recusar
    // frases-senha legítimas por coincidência.
    const COMMON_WORDS = [
        'password', 'senha', 'wordpress', 'admin', 'qwerty', 'asdfgh', 'zxcvbn',
        '123456', '654321', '111111', '000000', 'abc123', 'letmein', 'welcome',
        'iloveyou', 'mudar', 'trocar', 'segredo', 'brasil', 'master', 'dragon',
        'monkey', 'sunshine', 'princesa', 'futebol', 'flamengo', 'corinthians', 'palmeiras',
    ];

    private static $settings_cache  = null;
    private static $client_ip_cache = null;
    private static $lockouts_cache  = null;
    private static $whitelist_cache = null;

    /** IP bloqueado detectado neste request pelo início da cadeia do authenticate. */
    private $blocked_ip = '';
    /** Profundidade dentro do filtro authenticate (evita contar 2x a falha de senha de aplicativo). */
    private $auth_depth = 0;
    /** Checagem HIBP pendente para o shutdown: ['user_id', 'sha1'] — só em memória. */
    private $pending_breach = null;

    // ============================================================
    // BOOT
    // ============================================================

    public function __construct() {
        $s = self::get_settings();

        // --- Login. Sempre no construtor (ver cabeçalho do arquivo).
        add_filter('authenticate', [$this, 'auth_guard_start'], 1, 3);
        add_filter('authenticate', [$this, 'auth_guard_end'], PHP_INT_MAX, 3);
        add_action('wp_login', [$this, 'on_wp_login'], 10, 2);
        if ($s['mask_login_errors']) {
            // "Esqueci a senha" com usuário inexistente: o core diria "não há conta".
            add_filter('lostpassword_errors', [$this, 'mask_lostpassword_unknown_user'], PHP_INT_MAX, 2);
            add_filter('wp_login_errors', [$this, 'mask_checkemail_message'], 10, 1);
        }

        if ($s['bf_enabled']) {
            add_action('wp_login_failed', [$this, 'on_login_failed'], 10, 2);
            add_action('lostpassword_post', [$this, 'on_lostpassword_post'], 10, 2);
            add_action('application_password_failed_authentication', [$this, 'on_app_password_failed'], 10, 1);
            add_filter('application_password_is_api_request', [$this, 'filter_app_password_api_request'], 99);
            add_action('wpat_2fa_failed', [$this, 'on_2fa_failed'], 10, 2);
        }

        // --- Exposição de dados.
        if ($s['block_user_enumeration']) {
            add_action('template_redirect', [$this, 'block_author_query'], 1);
            add_filter('rest_pre_dispatch', [$this, 'restrict_rest_users'], 10, 3);
            add_filter('oembed_response_data', [$this, 'strip_oembed_author'], 10, 1);
            add_filter('wp_sitemaps_add_provider', [$this, 'remove_users_sitemap'], 10, 2);
        }
        if ($s['disable_xmlrpc']) {
            // xmlrpc_enabled sozinho só desliga métodos autenticados; o pingback (usado
            // em ataques de amplificação) e o system.multicall continuariam ativos.
            add_filter('xmlrpc_enabled', '__return_false');
            add_filter('xmlrpc_methods', [$this, 'empty_xmlrpc_methods'], PHP_INT_MAX);
            add_filter('wp_headers', [$this, 'remove_pingback_header'], PHP_INT_MAX);
            add_action('template_redirect', [$this, 'remove_pingback_header_late'], PHP_INT_MAX);
            remove_action('wp_head', 'rsd_link');
        }
        if ($s['disable_app_passwords']) {
            add_filter('wp_is_application_passwords_available', '__return_false', PHP_INT_MAX);
            add_action('show_user_profile', [$this, 'render_app_passwords_note'], 20);
            add_action('edit_user_profile', [$this, 'render_app_passwords_note'], 20);
        }

        // --- Arquivos.
        add_action('init', [__CLASS__, 'maybe_schedule_integrity']);
        add_action(self::CRON_HOOK, [__CLASS__, 'cron_integrity_check']);
        add_action('admin_init', [__CLASS__, 'maybe_sync_uploads_htaccess']);

        // --- Senhas.
        if ($s['strong_passwords'] || $s['breached_passwords']) {
            add_action('user_profile_update_errors', [$this, 'validate_profile_password'], 20, 3);
            add_action('validate_password_reset', [$this, 'validate_reset_password'], 20, 2);
            add_action('woocommerce_save_account_details_errors', [$this, 'validate_woo_account_password'], 20, 2);
            add_filter('woocommerce_process_registration_errors', [$this, 'validate_woo_registration'], 20, 4);
            add_action('show_user_profile', [$this, 'render_password_rules_note'], 1);
            add_action('edit_user_profile', [$this, 'render_password_rules_note'], 1);
            add_action('user_new_form', [$this, 'render_password_rules_note'], 1);
            add_action('resetpass_form', [$this, 'render_reset_rules_note']);
        }
        if ($s['breached_passwords']) {
            // Prioridade 1000: o "Ocultar Admin Notices" (Utilities) faz remove_all_actions
            // ('admin_notices') no admin_init 999 — um aviso de senha vazada precisa sobreviver.
            add_action('admin_init', [$this, 'register_breach_notice'], 1000);
        }

        // --- Tela de configurações (aba Segurança).
        // Prioridade 20: depois do Core enfileirar o admin.css (o módulo é construído
        // antes de o Core registrar os próprios hooks).
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets'], 20);
        add_action('wp_ajax_wpat_security_save_settings', [$this, 'ajax_save_settings']);
        add_action('wp_ajax_wpat_security_unlock_ip', [$this, 'ajax_unlock_ip']);
        add_action('wp_ajax_wpat_security_clear_lockouts', [$this, 'ajax_clear_lockouts']);
        add_action('wp_ajax_wpat_security_run_integrity', [$this, 'ajax_run_integrity']);
        add_action('wp_ajax_wpat_security_test_alert', [$this, 'ajax_test_alert']);
    }

    // ============================================================
    // CONFIGURAÇÕES
    // ============================================================

    /**
     * Defaults definidos pelo owner: ligado = seguro para qualquer site; desligado =
     * pode afetar integrações num update (XML-RPC, senhas de aplicativo, .htaccess).
     */
    public static function get_defaults() {
        return [
            'bf_enabled'                    => true,
            'bf_max_failures'               => 10,
            'bf_window_minutes'             => 30,
            'bf_lockout_minutes'            => 60,
            'bf_forbidden_usernames'        => "admin\nadministrator\nroot",
            'bf_whitelist'                  => '',
            'ip_source'                     => 'remote_addr',
            'xff_trusted_hops'              => 1,
            'mask_login_errors'             => true,
            'block_user_enumeration'        => true,
            'disable_xmlrpc'                => false,
            'disable_app_passwords'         => false,
            'block_php_uploads'             => false,
            // Opt-in: consulta os checksums no WordPress.org (Guideline 7 do diretório).
            'integrity_enabled'             => false,
            'strong_passwords'              => true,
            'strong_passwords_scope'        => 'publishers',
            // Opt-in: envia o prefixo do hash da senha ao Have I Been Pwned.
            'breached_passwords'            => false,
            'breached_passwords_scope'      => 'admins',
            'alert_recipients'              => '',
            'alert_on_lockout'              => true,
            'alert_on_admin_login'          => false,
            'alert_admin_login_new_ip_only' => true,
            'alert_on_integrity'            => true,
        ];
    }

    private static function int_ranges() {
        return [
            'bf_max_failures'    => [3, 100],
            'bf_window_minutes'  => [1, 1440],
            'bf_lockout_minutes' => [1, 10080],
            'xff_trusted_hops'   => [1, 5],
        ];
    }

    /**
     * Sanitiza as configurações. Chave ausente no input mantém o valor atual (POST
     * parcial não zera o resto). $report devolve as linhas descartadas das listas.
     *
     * @param mixed      $input
     * @param array|null $current
     * @param array|null $report
     * @return array
     */
    public static function sanitize_settings($input, $current = null, &$report = null) {
        $defaults = self::get_defaults();
        $input    = is_array($input) ? $input : [];
        $report   = ['whitelist_invalid' => [], 'recipients_invalid' => []];

        // O "atual" também passa pelo sanitize (option editada à mão no banco).
        $base = $defaults;
        if (is_array($current)) {
            $discard = ['whitelist_invalid' => [], 'recipients_invalid' => []];
            foreach ($defaults as $key => $default) {
                if (array_key_exists($key, $current)) {
                    $base[$key] = self::sanitize_value($key, $current[$key], $default, $discard);
                }
            }
        }

        $out = [];
        foreach ($defaults as $key => $default) {
            $out[$key] = array_key_exists($key, $input)
                ? self::sanitize_value($key, $input[$key], $base[$key], $report)
                : $base[$key];
        }
        return $out;
    }

    private static function sanitize_value($key, $raw, $fallback, array &$report) {
        $defaults = self::get_defaults();
        $default  = $defaults[$key];
        $ranges   = self::int_ranges();

        if (is_bool($default)) {
            return self::to_bool($raw);
        }
        if (isset($ranges[$key])) {
            return self::clamp_int($raw, $ranges[$key][0], $ranges[$key][1], $fallback);
        }
        switch ($key) {
            case 'ip_source':
                return self::pick_enum($raw, self::IP_SOURCES, $fallback, $default);
            case 'strong_passwords_scope':
                return self::pick_enum($raw, self::STRONG_SCOPES, $fallback, $default);
            case 'breached_passwords_scope':
                return self::pick_enum($raw, self::BREACHED_SCOPES, $fallback, $default);
            case 'bf_forbidden_usernames':
                return self::sanitize_username_list($raw);
            case 'bf_whitelist':
                $parsed = self::parse_ip_list($raw);
                $report['whitelist_invalid'] = $parsed['invalid'];
                return implode("\n", $parsed['valid']);
            case 'alert_recipients':
                $parsed = self::parse_email_list($raw);
                $report['recipients_invalid'] = $parsed['invalid'];
                return implode("\n", $parsed['valid']);
        }
        return $fallback;
    }

    private static function to_bool($value) {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }
        return false;
    }

    private static function clamp_int($value, $min, $max, $fallback) {
        if (is_bool($value) || !is_numeric(is_string($value) ? trim($value) : $value)) {
            $value = $fallback;
        }
        $value = (int) round((float) $value);
        return max($min, min($max, $value));
    }

    private static function pick_enum($value, array $allowed, $fallback, $default) {
        if (is_string($value) && in_array($value, $allowed, true)) {
            return $value;
        }
        return in_array($fallback, $allowed, true) ? $fallback : $default;
    }

    /** Divide um textarea (ou array) em linhas não vazias, já sem espaços nas pontas. */
    private static function split_lines($raw) {
        if (is_array($raw)) {
            $raw = implode("\n", array_map('strval', array_filter($raw, 'is_scalar')));
        }
        if (!is_string($raw) && !is_numeric($raw)) {
            return [];
        }
        $lines = preg_split('/[\r\n]+/', (string) $raw);
        $out   = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $out[] = $line;
            }
        }
        return $out;
    }

    private static function sanitize_username_list($raw) {
        $out = [];
        foreach (self::split_lines($raw) as $line) {
            $name = function_exists('sanitize_user') ? sanitize_user($line, true) : $line;
            $name = strtolower(trim((string) $name));
            if ($name === '' || strlen($name) > 60) {
                continue;
            }
            $out[$name] = true;
            if (count($out) >= self::MAX_LIST_LINES) {
                break;
            }
        }
        return implode("\n", array_keys($out));
    }

    /**
     * Destinatários: um por linha (vírgula/ponto e vírgula também valem). Inválidos
     * voltam em 'invalid' para a UI mostrar o que foi descartado.
     */
    public static function parse_email_list($raw) {
        if (is_array($raw)) {
            $raw = implode("\n", array_map('strval', array_filter($raw, 'is_scalar')));
        }
        $parts   = preg_split('/[\s,;]+/', (string) $raw);
        $valid   = [];
        $invalid = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $ok = function_exists('is_email') ? is_email($part) : filter_var($part, FILTER_VALIDATE_EMAIL);
            if (!$ok) {
                $invalid[] = self::cut($part, 100);
                continue;
            }
            $email = function_exists('sanitize_email') ? sanitize_email($part) : $part;
            if (!isset($valid[strtolower($email)])) {
                $valid[strtolower($email)] = $email; // mantém a 1ª grafia
            }
            if (count($valid) >= self::MAX_RECIPIENTS) {
                break;
            }
        }
        return ['valid' => array_values($valid), 'invalid' => $invalid];
    }

    /**
     * Configurações efetivas (cacheadas por request).
     */
    public static function get_settings() {
        if (self::$settings_cache === null) {
            $stored = function_exists('get_option') ? get_option(self::OPTION, []) : [];
            self::$settings_cache = self::sanitize_settings([], is_array($stored) ? $stored : []);
        }
        return self::$settings_cache;
    }

    private static function save_settings(array $settings) {
        // autoload sim: o construtor lê esta option em todo request.
        update_option(self::OPTION, $settings, true);
        self::$settings_cache  = $settings;
        self::$client_ip_cache = null;
        self::$whitelist_cache = null;
    }

    // ============================================================
    // IP DO VISITANTE
    // ============================================================

    /**
     * IP do visitante segundo a fonte escolhida pelo admin. Cabeçalho só é usado se o
     * admin escolheu (qualquer cliente pode enviar X-Forwarded-For); sempre validado
     * com filter_var; sem valor válido, cai no REMOTE_ADDR.
     *
     * @return string IP normalizado ('' se nem o REMOTE_ADDR for válido, ex.: CLI)
     */
    public static function get_client_ip() {
        if (self::$client_ip_cache === null) {
            $s = self::get_settings();
            self::$client_ip_cache = self::resolve_ip_from_server(is_array($_SERVER) ? $_SERVER : [], $s['ip_source'], (int) $s['xff_trusted_hops']);
        }
        return self::$client_ip_cache;
    }

    /** Cabeçalho ($_SERVER) de cada fonte que não é o REMOTE_ADDR. */
    private static function source_headers() {
        return [
            'cf_connecting_ip' => 'HTTP_CF_CONNECTING_IP',
            'x_forwarded_for'  => 'HTTP_X_FORWARDED_FOR',
            'x_real_ip'        => 'HTTP_X_REAL_IP',
        ];
    }

    /**
     * Função pura (testável): resolve o IP a partir de um array no formato $_SERVER.
     */
    public static function resolve_ip_from_server(array $server, $source, $xff_hops = 1) {
        $remote  = self::normalize_ip(isset($server['REMOTE_ADDR']) ? $server['REMOTE_ADDR'] : '');
        $headers = self::source_headers();
        if (isset($headers[$source]) && isset($server[$headers[$source]])) {
            $raw = $server[$headers[$source]];
            $ip  = $source === 'x_forwarded_for' ? self::pick_forwarded_ip($raw, $xff_hops) : self::normalize_ip($raw);
            if ($ip !== '') {
                return $ip;
            }
        }
        return $remote;
    }

    /**
     * X-Forwarded-For: "cliente, proxy1, proxy2". Cada proxy ACRESCENTA à direita, então
     * só o fim da lista é confiável: o começo é o que o cliente mandou (forjável).
     * De trás para frente, pulando saltos internos (IP privado do balanceador/Nginx),
     * pega o N-ésimo IP público ($hops = quantos proxies públicos acrescentam IP: 1 no
     * caso comum; 2 em CDN → proxy da hospedagem, onde o último é o IP da borda da CDN).
     * Lista mais curta que $hops: o público mais à esquerda; sem nenhum público (rede
     * interna), o último IP válido.
     */
    public static function pick_forwarded_ip($header, $hops = 1) {
        if (!is_string($header)) {
            return '';
        }
        $hops = max(1, min(5, (int) $hops));
        // Corta pelo FIM: num cabeçalho gigante a parte confiável é a da direita.
        $parts = array_reverse(array_slice(explode(',', substr($header, -2048)), -20));
        $fallback = '';
        $public = '';
        $seen = 0;
        foreach ($parts as $part) {
            $ip = self::normalize_ip($part);
            if ($ip === '') {
                continue;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                $public = $ip;
                if (++$seen >= $hops) {
                    return $ip;
                }
                continue;
            }
            if ($fallback === '') {
                $fallback = $ip;
            }
        }
        return $public !== '' ? $public : $fallback;
    }

    /**
     * Valida e normaliza um IP: tira porta ("1.2.3.4:80", "[::1]:443"), zone id
     * ("fe80::1%eth0"), aspas; IPv6 em minúsculas e compactado; IPv4 mapeado em IPv6
     * (::ffff:1.2.3.4) vira IPv4 — o mesmo visitante tem que gerar a mesma chave de
     * contagem e casar com a lista de permissão escrita em IPv4.
     */
    public static function normalize_ip($value) {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }
        $ip = trim((string) $value, " \t\n\r\0\x0B\"'");
        if ($ip === '' || strlen($ip) > 100) {
            return '';
        }
        if ($ip[0] === '[') {
            $end = strpos($ip, ']');
            if ($end === false) {
                return '';
            }
            $ip = substr($ip, 1, $end - 1);
        } elseif (substr_count($ip, ':') === 1 && strpos($ip, '.') !== false) {
            $ip = substr($ip, 0, strpos($ip, ':'));
        }
        $pct = strpos($ip, '%');
        if ($pct !== false) {
            $ip = substr($ip, 0, $pct);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '';
        }
        if (strpos($ip, ':') === false) {
            return $ip;
        }
        if (function_exists('inet_pton') && function_exists('inet_ntop')) {
            $bin = @inet_pton($ip);
            if ($bin !== false && strlen($bin) === 16) {
                if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
                    $v4 = inet_ntop(substr($bin, 12));
                    return $v4 === false ? '' : $v4;
                }
                $text = inet_ntop($bin);
                if ($text !== false) {
                    return strtolower($text);
                }
            }
        }
        return strtolower($ip);
    }

    /**
     * Valores atuais de cada fonte (para o admin ver qual é a certa).
     *
     * @return array source => ['raw' => string, 'ip' => string, 'present' => bool]
     */
    public static function detect_ip_sources($server = null) {
        $server  = is_array($server) ? $server : (is_array($_SERVER) ? $_SERVER : []);
        $headers = self::source_headers();
        $out     = [];
        foreach (self::IP_SOURCES as $source) {
            $key = $source === 'remote_addr' ? 'REMOTE_ADDR' : $headers[$source];
            $raw = isset($server[$key]) && is_scalar($server[$key]) ? sanitize_text_field(wp_unslash((string) $server[$key])) : '';
            if ($source === 'remote_addr') {
                $ip = self::normalize_ip($raw);
            } else {
                $ip = $source === 'x_forwarded_for' ? self::pick_forwarded_ip($raw, (int) self::get_settings()['xff_trusted_hops']) : self::normalize_ip($raw);
            }
            $out[$source] = [
                'raw'     => self::cut($raw, 200),
                'ip'      => $ip,
                'present' => $raw !== '',
            ];
        }
        return $out;
    }

    public static function get_ip_source_labels() {
        return [
            'remote_addr'      => [
                __('Direct connection (REMOTE_ADDR)', 'unclutter-admin'),
                __('Default. It is the only value a visitor cannot forge.', 'unclutter-admin'),
            ],
            'cf_connecting_ip' => [
                __('Cloudflare (CF-Connecting-IP)', 'unclutter-admin'),
                __('Only if the domain goes through the Cloudflare proxy (orange cloud).', 'unclutter-admin'),
            ],
            'x_forwarded_for'  => [
                __('Proxy or load balancer (X-Forwarded-For)', 'unclutter-admin'),
                __('Uses the last public IP in the list (the one your proxy added); earlier ones may have been sent by the visitor. With Cloudflare, prefer CF-Connecting-IP.', 'unclutter-admin'),
            ],
            'x_real_ip'        => [
                __('Nginx reverse proxy (X-Real-IP)', 'unclutter-admin'),
                __('Common on hosts that run Nginx in front of PHP.', 'unclutter-admin'),
            ],
        ];
    }

    // ============================================================
    // LISTA DE PERMISSÃO (IP / CIDR)
    // ============================================================

    /**
     * Uma entrada por linha: IP (v4/v6) ou faixa CIDR. "#" inicia comentário.
     * Faixas largas demais (/0–/7 em IPv4, /0–/15 em IPv6) são recusadas: um
     * "0.0.0.0/0" por engano desligaria a proteção para o mundo inteiro.
     *
     * @return array ['valid' => string[], 'invalid' => string[]]
     */
    public static function parse_ip_list($raw) {
        $valid   = [];
        $invalid = [];
        foreach (self::split_lines($raw) as $line) {
            $hash  = strpos($line, '#');
            $entry = trim($hash === false ? $line : substr($line, 0, $hash));
            if ($entry === '') {
                continue;
            }
            $normalized = self::normalize_ip_entry($entry);
            if ($normalized === '') {
                $invalid[] = self::cut($line, 100);
                continue;
            }
            $valid[$normalized] = true;
            if (count($valid) >= self::MAX_LIST_LINES) {
                break;
            }
        }
        return ['valid' => array_keys($valid), 'invalid' => $invalid];
    }

    private static function normalize_ip_entry($entry) {
        $entry = preg_replace('/\s+/', '', (string) $entry);
        if (strpos($entry, '/') === false) {
            return self::normalize_ip($entry);
        }
        list($net, $bits) = explode('/', $entry, 2);
        if ($bits === '' || !ctype_digit($bits)) {
            return '';
        }
        if (filter_var($net, FILTER_VALIDATE_IP) === false) {
            return '';
        }
        $is_v6 = strpos($net, ':') !== false;
        if ($is_v6) {
            $bin = @inet_pton($net);
            // Rede em IPv4 mapeado (::ffff:a.b.c.d/N) é recusada: o IP do visitante é
            // normalizado para IPv4 e nunca casaria — escreva a faixa em IPv4.
            if ($bin === false || substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
                return '';
            }
            $net = strtolower((string) inet_ntop($bin));
        }
        $bits  = (int) $bits;
        $min   = $is_v6 ? 16 : 8;
        $max   = $is_v6 ? 128 : 32;
        if ($bits < $min || $bits > $max) {
            return '';
        }
        return $net . '/' . $bits;
    }

    /** IP (normalizado) dentro de uma entrada exata ou faixa CIDR. */
    public static function ip_matches($ip, $entry) {
        if (!function_exists('inet_pton')) {
            return $ip === $entry;
        }
        $ip_bin = @inet_pton((string) $ip);
        if ($ip_bin === false) {
            return false;
        }
        $entry = (string) $entry;
        if (strpos($entry, '/') === false) {
            $entry_bin = @inet_pton($entry);
            return $entry_bin !== false && $entry_bin === $ip_bin;
        }
        list($net, $bits) = explode('/', $entry, 2);
        $net_bin = @inet_pton($net);
        if ($net_bin === false || strlen($net_bin) !== strlen($ip_bin)) {
            return false;
        }
        $bits = (int) $bits;
        if ($bits < 0 || $bits > strlen($ip_bin) * 8) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        $rest  = $bits % 8;
        if ($bytes > 0 && substr($ip_bin, 0, $bytes) !== substr($net_bin, 0, $bytes)) {
            return false;
        }
        if ($rest > 0) {
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            return (ord($ip_bin[$bytes]) & $mask) === (ord($net_bin[$bytes]) & $mask);
        }
        return true;
    }

    public static function ip_in_list($ip, array $entries) {
        foreach ($entries as $entry) {
            if (self::ip_matches($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    public static function is_whitelisted($ip) {
        $ip = self::normalize_ip($ip);
        if ($ip === '') {
            return false;
        }
        if (self::$whitelist_cache === null) {
            $s = self::get_settings();
            self::$whitelist_cache = self::parse_ip_list($s['bf_whitelist'])['valid'];
        }
        return self::ip_in_list($ip, self::$whitelist_cache);
    }

    // ============================================================
    // FORÇA BRUTA — contagem e bloqueios
    // ============================================================

    /**
     * Bloqueios ativos (expirados são removidos aqui mesmo — limpeza oportunista,
     * sem cron).
     *
     * @return array ip => ['until', 'reason', 'username', 'created', 'failures', 'source']
     */
    public static function get_lockouts() {
        if (self::$lockouts_cache === null) {
            $raw = get_option(self::LOCKOUTS_OPTION, []);
            self::$lockouts_cache = is_array($raw) ? $raw : [];
        }
        $now     = time();
        $changed = false;
        foreach (self::$lockouts_cache as $ip => $entry) {
            if (!is_array($entry) || (int) ($entry['until'] ?? 0) <= $now) {
                unset(self::$lockouts_cache[$ip]);
                $changed = true;
            }
        }
        if ($changed) {
            self::save_lockouts(self::$lockouts_cache);
        }
        return self::$lockouts_cache;
    }

    private static function save_lockouts(array $list) {
        self::$lockouts_cache = $list;
        if (!$list) {
            delete_option(self::LOCKOUTS_OPTION);
            return;
        }
        // autoload "no": só é lida em requests de autenticação e na aba Segurança.
        if (get_option(self::LOCKOUTS_OPTION, null) === null) {
            add_option(self::LOCKOUTS_OPTION, $list, '', 'no');
        } else {
            update_option(self::LOCKOUTS_OPTION, $list, false);
        }
    }

    /**
     * Contrato com o 2FA. Falso com a proteção desligada (desligar tem que parar de
     * bloquear na hora) e para IPs da lista de permissão.
     */
    public static function is_ip_locked($ip) {
        try {
            $s = self::get_settings();
            if (!$s['bf_enabled']) {
                return false;
            }
            $ip = self::normalize_ip($ip);
            if ($ip === '' || self::is_whitelisted($ip)) {
                return false;
            }
            $list = self::get_lockouts();
            return isset($list[$ip]) && (int) $list[$ip]['until'] > time();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function lock_remaining($ip) {
        $list = self::get_lockouts();
        if (!isset($list[$ip])) {
            return 0;
        }
        return max(0, (int) $list[$ip]['until'] - time());
    }

    private static function fail_key($ip) {
        return self::T_FAIL . md5($ip);
    }

    /**
     * Registra uma falha de autenticação do IP. Janela FIXA a partir da primeira falha
     * (guardada no próprio transient — com cache de objetos o TTL nem sempre é exato).
     * Corrida entre requests simultâneos pode perder uma ou outra contagem: aceitável
     * (o objetivo é frear milhares de tentativas, não contar com precisão).
     *
     * @return bool true se este registro gerou um bloqueio
     */
    public static function register_failure($ip, $username, $source = 'login') {
        $s = self::get_settings();
        if (!$s['bf_enabled']) {
            return false;
        }
        $ip = self::normalize_ip($ip);
        if ($ip === '' || self::is_whitelisted($ip) || self::is_ip_locked($ip)) {
            return false;
        }
        $username = self::clean_text($username, 60);

        // Usuário proibido que NÃO existe no site → bloqueio imediato. Se existir, a
        // tentativa conta como qualquer outra (não dá para punir o dono legítimo).
        if ($username !== '' && self::is_forbidden_username($username, $s)) {
            self::lock_ip($ip, 'forbidden_username', $username, 1, $source);
            return true;
        }

        $now    = time();
        $window = (int) $s['bf_window_minutes'] * 60;
        $key    = self::fail_key($ip);
        $data   = get_transient($key);
        if (!is_array($data) || empty($data['first']) || ($now - (int) $data['first']) >= $window) {
            $data = ['count' => 0, 'first' => $now];
        }
        $data['count'] = (int) $data['count'] + 1;

        if ($data['count'] >= (int) $s['bf_max_failures']) {
            delete_transient($key);
            self::lock_ip($ip, 'too_many_failures', $username, $data['count'], $source);
            return true;
        }
        set_transient($key, $data, max(60, $window - ($now - (int) $data['first'])));
        return false;
    }

    private static function is_forbidden_username($username, array $s) {
        $name = strtolower(trim((string) $username));
        if ($name === '') {
            return false;
        }
        $list = self::split_lines($s['bf_forbidden_usernames']);
        if (!in_array($name, $list, true)) {
            return false;
        }
        if (function_exists('username_exists') && username_exists($name)) {
            return false;
        }
        if (function_exists('email_exists') && strpos($name, '@') !== false && email_exists($name)) {
            return false;
        }
        return true;
    }

    /** Nomes da lista de proibidos que existem no site (a regra não vale para eles). */
    public static function forbidden_usernames_existing($settings = null) {
        $settings = is_array($settings) ? $settings : self::get_settings();
        $out = [];
        if (!function_exists('username_exists')) {
            return $out;
        }
        foreach (self::split_lines($settings['bf_forbidden_usernames']) as $name) {
            if (username_exists($name)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    private static function lock_ip($ip, $reason, $username, $failures, $source) {
        $s   = self::get_settings();
        $now = time();
        $min = (int) $s['bf_lockout_minutes'];

        $list      = self::get_lockouts();
        $list[$ip] = [
            'until'    => $now + $min * 60,
            'reason'   => $reason,
            'username' => self::clean_text($username, 60),
            'created'  => $now,
            'failures' => (int) $failures,
            'source'   => self::cut(preg_replace('/[^a-z0-9_]/', '', (string) $source), 20),
        ];
        if (count($list) > self::MAX_LOCKOUTS) {
            // Mantém os que expiram por último (os mais recentes do ataque).
            uasort($list, function ($a, $b) {
                return (int) $b['until'] - (int) $a['until'];
            });
            $list = array_slice($list, 0, self::MAX_LOCKOUTS, true);
        }
        self::save_lockouts($list);

        $user_part = $username !== '' ? sprintf(/* translators: %s: username */ __(' (last username tried: "%s")', 'unclutter-admin'), self::clean_text($username, 60)) : '';
        if ($reason === 'forbidden_username') {
            $message = sprintf(/* translators: 1: IP address, 2: minutes, 3: optional detail in parentheses */ __('IP %1$s blocked for %2$d min: tried to log in with a forbidden username%3$s.', 'unclutter-admin'), $ip, $min, $user_part);
        } else {
            $message = sprintf(/* translators: 1: IP address, 2: minutes blocked, 3: number of failures, 4: time window in minutes, 5: optional detail in parentheses */ __('IP %1$s blocked for %2$d min: %3$d failed authentications in %4$d min%5$s.', 'unclutter-admin'), $ip, $min, (int) $failures, (int) $s['bf_window_minutes'], $user_part);
        }
        self::log_event('security_lockout', $message, [
            'ip'       => $ip,
            'username' => self::clean_text($username, 60),
            'reason'   => $reason,
            'failures' => (int) $failures,
            'source'   => $source,
            'until'    => gmdate('Y-m-d H:i:s', $now + $min * 60),
        ], 'warning', 'ip', 0);

        if ($s['alert_on_lockout']) {
            self::send_lockout_alert($ip, $reason, $username, (int) $failures, $now + $min * 60);
        }
    }

    public static function unlock_ip($ip) {
        $ip   = self::normalize_ip($ip);
        $list = self::get_lockouts();
        if ($ip === '' || !isset($list[$ip])) {
            return false;
        }
        unset($list[$ip]);
        self::save_lockouts($list);
        delete_transient(self::fail_key($ip));
        return true;
    }

    public static function clear_lockouts() {
        $list = self::get_lockouts();
        foreach (array_keys($list) as $ip) {
            delete_transient(self::fail_key((string) $ip));
        }
        self::save_lockouts([]);
        return count($list);
    }

    /**
     * Mensagem exibida na tela de login (HTML fixo + número — nada vindo do visitante).
     */
    public static function lockout_message($ip) {
        $minutes = max(1, (int) ceil(self::lock_remaining(self::normalize_ip($ip)) / 60));
        /* translators: %s: number of minutes */
        $wait    = sprintf(_n('%s minute', '%s minutes', $minutes, 'unclutter-admin'), number_format_i18n($minutes));
        if ($minutes >= 120) {
            /* translators: 1: "N minutes", 2: approximate hours */
            $wait = sprintf(__('%1$s (about %2$s hours)', 'unclutter-admin'), $wait, number_format_i18n((int) round($minutes / 60)));
        }
        return '<strong>' . esc_html__('Access blocked:', 'unclutter-admin') . '</strong> '
            . esc_html(sprintf(
                /* translators: %s: time left */
                __('too many failed login attempts from your IP address. Try again in %s.', 'unclutter-admin'),
                $wait
            ));
    }

    private static function lockout_error($ip) {
        return new WP_Error(self::LOCK_ERROR_CODE, self::lockout_message($ip));
    }

    // ============================================================
    // HOOKS DE AUTENTICAÇÃO
    // ============================================================

    /**
     * authenticate @1: IP bloqueado → erro ANTES dos handlers do core. Só quando há
     * credenciais: o wp-login.php chama wp_signon() vazio em todo GET (e o cookie de
     * quem já está logado é validado por esse caminho) — sem isto, abrir a página de
     * login geraria um "login_failed" nos Logs a cada visita do IP bloqueado.
     */
    public function auth_guard_start($user, $username = '', $password = '') {
        $this->auth_depth++;
        try {
            if ((string) $username === '' && (string) $password === '') {
                return $user;
            }
            $s = self::get_settings();
            if (!$s['bf_enabled']) {
                return $user;
            }
            $ip = self::get_client_ip();
            if ($ip === '' || !self::is_ip_locked($ip)) {
                return $user;
            }
            $this->blocked_ip = $ip;
            // Um WP_Error aqui NÃO basta: wp_authenticate_username_password (@20) ignora
            // o erro recebido quando há usuário e senha. Tirando os handlers do core, a
            // senha nem é verificada (economiza CPU num ataque em massa); o filtro final
            // (auth_guard_end) garante o erro mesmo que outro plugin devolva um WP_User.
            remove_filter('authenticate', 'wp_authenticate_username_password', 20);
            remove_filter('authenticate', 'wp_authenticate_email_password', 20);
            remove_filter('authenticate', 'wp_authenticate_application_password', 20);
            return self::lockout_error($ip);
        } catch (\Throwable $e) {
            return $user;
        }
    }

    /**
     * authenticate @PHP_INT_MAX: impõe o bloqueio, mascara as mensagens do core e
     * agenda a checagem de senha vazada no login.
     */
    public function auth_guard_end($user, $username = '', $password = '') {
        $this->auth_depth = max(0, $this->auth_depth - 1);
        try {
            if ($this->blocked_ip !== '') {
                $ip = $this->blocked_ip;
                $this->blocked_ip = '';
                return self::lockout_error($ip);
            }
            $s = self::get_settings();
            if ($user instanceof WP_Error) {
                if ($s['mask_login_errors']) {
                    $user = self::mask_auth_error($user);
                }
            } elseif ($user instanceof WP_User) {
                $this->maybe_queue_breach_check($user, $password);
            }
        } catch (\Throwable $e) {
            // Nunca derrubar o login por causa desta camada.
        }
        return $user;
    }

    /**
     * Troca a mensagem dos códigos de "usuário/senha errados" por uma genérica (não
     * revela se o usuário existe). O CÓDIGO é mantido: a contagem de falhas, os Logs e
     * o "shake" do formulário dependem dele. Outros códigos (2FA, bloqueio) intactos.
     */
    public static function mask_auth_error(WP_Error $error) {
        $codes = $error->get_error_codes();
        if (!array_intersect($codes, self::FAILURE_CODES)) {
            return $error;
        }
        $masked = new WP_Error();
        $done   = false;
        foreach ($codes as $code) {
            $data = $error->get_error_data($code);
            if (in_array($code, self::FAILURE_CODES, true)) {
                // Um único aviso, mesmo que venham dois desses códigos juntos.
                if (!$done) {
                    $masked->add($code, self::generic_login_error(), $data);
                    $done = true;
                }
                continue;
            }
            foreach ($error->get_error_messages($code) as $message) {
                $masked->add($code, $message, $data);
            }
        }
        return $masked;
    }

    private static function generic_login_error() {
        // wp_lostpassword_url() já passa pelo filtro da URL de login customizada.
        $url = function_exists('wp_lostpassword_url') ? wp_lostpassword_url() : '';
        $msg = '<strong>' . esc_html__('Error:', 'unclutter-admin') . '</strong> '
            . esc_html__('incorrect username, email or password.', 'unclutter-admin');
        if ($url) {
            $msg .= ' <a href="' . esc_url($url) . '">' . esc_html__('Lost your password?', 'unclutter-admin') . '</a>';
        }
        return $msg;
    }

    /**
     * wp_login_failed: conta só os códigos de senha/usuário errados (campos vazios o
     * próprio core já não reporta). O bloqueio do próprio request não conta de novo.
     */
    public function on_login_failed($username, $error = null) {
        try {
            if ($error instanceof WP_Error) {
                $codes = $error->get_error_codes();
                if (in_array(self::LOCK_ERROR_CODE, $codes, true) || !array_intersect($codes, self::FAILURE_CODES)) {
                    return;
                }
            }
            $ip = self::get_client_ip();
            if (self::register_failure($ip, (string) $username, 'login') && $error instanceof WP_Error) {
                // O mesmo objeto volta para a tela de login: quem acabou de ser bloqueado
                // já vê o aviso nesta tentativa.
                $error->add(self::LOCK_ERROR_CODE, self::lockout_message($ip));
            }
        } catch (\Throwable $e) {
            // Fail-open.
        }
    }

    /**
     * "Esqueci a senha": IP bloqueado não pede redefinição; pedido para usuário
     * inexistente conta como falha (é enumeração de usuários).
     */
    public function on_lostpassword_post($errors, $user_data = null) {
        try {
            if (!($errors instanceof WP_Error)) {
                return;
            }
            $ip = self::get_client_ip();
            if (self::is_ip_locked($ip)) {
                $errors->add(self::LOCK_ERROR_CODE, self::lockout_message($ip));
                return;
            }
            if ($user_data) {
                return;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- hook lostpassword_post do formulário do core (sem nonce).
            $login = (isset($_POST['user_login']) && is_string($_POST['user_login'])) ? sanitize_text_field(wp_unslash($_POST['user_login'])) : '';
            if ($login === '') {
                return;
            }
            if (self::register_failure($ip, $login, 'lostpassword')) {
                $errors->add(self::LOCK_ERROR_CODE, self::lockout_message($ip));
            }
        } catch (\Throwable $e) {
            // Fail-open.
        }
    }

    /**
     * Pedido de redefinição para conta inexistente responde igual ao de conta existente
     * (o mesmo redirecionamento do wp-login.php após enviar o e-mail), porque o
     * "invalidcombo" do core revela quais usuários existem. A falha já foi contada no
     * lostpassword_post; só age no wp-login.php e se não houver outro erro (bloqueio,
     * campo vazio, captcha de outro plugin...).
     */
    public function mask_lostpassword_unknown_user($errors, $user_data = null) {
        if ($user_data || !($errors instanceof WP_Error)) {
            return $errors;
        }
        // E-mail sem conta: o core já pôs "invalid_email" (= "não há conta") ANTES deste
        // filtro. Só ele é mascarado; qualquer outro erro (bloqueio, campo vazio, captcha)
        // continua aparecendo.
        if (array_diff($errors->get_error_codes(), ['invalid_email'])) {
            return $errors;
        }
        if (!did_action('login_form_lostpassword') && !did_action('login_form_retrievepassword')) {
            return $errors;
        }
        // Mesmo destino que o core usa no sucesso.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- igual ao wp-login.php; wp_sanitize_redirect() limpa a URL (o PHPCS não a reconhece) e wp_safe_redirect() só aceita host permitido.
        $redirect = (!empty($_REQUEST['redirect_to']) && is_string($_REQUEST['redirect_to'])) ? wp_sanitize_redirect(wp_unslash($_REQUEST['redirect_to'])) : 'wp-login.php?checkemail=confirm';
        wp_safe_redirect($redirect);
        exit;
    }

    /** A confirmação do "esqueci a senha" não pode afirmar que um e-mail foi enviado. */
    public function mask_checkemail_message($errors) {
        if (!($errors instanceof WP_Error) || !in_array('confirm', $errors->get_error_codes(), true)) {
            return $errors;
        }
        $errors->remove('confirm');
        $errors->add(
            'confirm',
            sprintf(
                /* translators: %s: login page URL */
                __('If the account exists, you will receive an email with the confirmation link. Then go back to the <a href="%s">login page</a>.', 'unclutter-admin'),
                esc_url(wp_login_url())
            ),
            'message'
        );
        return $errors;
    }

    /**
     * Senha de aplicativo errada na REST API (o core chama wp_authenticate_application_password
     * direto, fora do filtro authenticate, e não dispara wp_login_failed). Dentro do
     * authenticate (XML-RPC) quem conta é o wp_login_failed — sem esta guarda contaria 2x.
     */
    public function on_app_password_failed($error = null) {
        try {
            if ($this->auth_depth > 0) {
                return;
            }
            if ($error instanceof WP_Error && !array_intersect($error->get_error_codes(), self::FAILURE_CODES)) {
                return; // ex.: senhas de aplicativo desativadas — não é tentativa de senha
            }
            $user = (isset($_SERVER['PHP_AUTH_USER']) && is_string($_SERVER['PHP_AUTH_USER'])) ? sanitize_text_field(wp_unslash($_SERVER['PHP_AUTH_USER'])) : '';
            self::register_failure(self::get_client_ip(), $user, 'app_password');
        } catch (\Throwable $e) {
            // Fail-open.
        }
    }

    /**
     * IP bloqueado não autentica por senha de aplicativo na REST API: o core trata o
     * request como "não é de API" e segue como visitante (401 nas rotas protegidas).
     */
    public function filter_app_password_api_request($is_api_request) {
        try {
            if ($is_api_request && self::is_ip_locked(self::get_client_ip())) {
                return false;
            }
        } catch (\Throwable $e) {
            // Fail-open.
        }
        return $is_api_request;
    }

    /** Contrato com o 2FA: código errado conta igual a senha errada. */
    public function on_2fa_failed($user_login = '', $ip = '') {
        try {
            $ip = self::normalize_ip($ip);
            if ($ip === '') {
                $ip = self::get_client_ip();
            }
            self::register_failure($ip, (string) $user_login, '2fa');
        } catch (\Throwable $e) {
            // Fail-open.
        }
    }

    /**
     * Login concluído: guarda os últimos IPs de cada admin (sempre — assim ligar o
     * "só IP novo" depois não dispara alerta em todo login) e manda o alerta.
     */
    public function on_wp_login($user_login, $user = null) {
        try {
            if (!($user instanceof WP_User)) {
                $user = get_user_by('login', $user_login);
            }
            if (!$user || !user_can($user, 'manage_options')) {
                return;
            }
            $ip     = self::get_client_ip();
            $known  = self::get_login_ips($user->ID);
            $is_new = $ip !== '' && !in_array($ip, $known, true);
            $s      = self::get_settings();

            if ($s['alert_on_admin_login'] && (!$s['alert_admin_login_new_ip_only'] || $is_new)) {
                self::send_admin_login_alert($user, $ip, $is_new);
            }
            if ($ip !== '') {
                $list = array_values(array_unique(array_merge([$ip], $known)));
                update_user_meta($user->ID, self::LOGIN_IPS_META, array_slice($list, 0, self::MAX_LOGIN_IPS));
            }
        } catch (\Throwable $e) {
            // Fail-open.
        }
    }

    private static function get_login_ips($user_id) {
        $list = get_user_meta($user_id, self::LOGIN_IPS_META, true);
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $ip) {
            $ip = self::normalize_ip($ip);
            if ($ip !== '') {
                $out[] = $ip;
            }
        }
        return $out;
    }

    // ============================================================
    // EXPOSIÇÃO DE DADOS
    // ============================================================

    /**
     * /?author=N (e ?author[]=N) → 404 para quem não pode listar usuários. Antes do
     * redirect_canonical (@10), que transformaria o número em /author/<login>/.
     */
    public function block_author_query() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só detecta a consulta ?author=N para bloqueá-la (404); não altera estado.
        if (is_admin() || !isset($_GET['author']) || $_GET['author'] === '') {
            return;
        }
        if (current_user_can('list_users')) {
            return;
        }
        global $wp_query;
        if ($wp_query instanceof WP_Query) {
            $wp_query->set_404(); // zera is_author() → o redirect_canonical não age
        }
        status_header(404);
        nocache_headers();
    }

    /**
     * REST: lista de usuários e /users/<id> só para quem pode listar usuários, para o
     * próprio usuário e para quem edita conteúdo (o editor de blocos usa
     * /wp/v2/users?who=authors no seletor de autor e busca o autor do post por id —
     * Editor não tem list_users). Visitante → 401. Também cobre os _embed de autor,
     * que passam por dispatch interno.
     */
    public function restrict_rest_users($result, $server = null, $request = null) {
        try {
            if ($result !== null || !($request instanceof WP_REST_Request)) {
                return $result;
            }
            $method = strtoupper((string) $request->get_method());
            if ($method !== 'GET' && $method !== 'HEAD') {
                return $result;
            }
            $route = preg_replace('#/+#', '/', (string) $request->get_route());
            // "i": o roteador da REST API casa rotas sem diferenciar maiúsculas.
            if (!preg_match('#^/wp/v2/users(?:/(\d+))?/?$#i', $route, $m)) {
                return $result;
            }
            if (current_user_can('list_users')) {
                return $result;
            }
            $current = get_current_user_id();
            $target  = isset($m[1]) ? (int) $m[1] : 0;
            if ($current && ($target === $current || current_user_can('edit_posts'))) {
                return $result;
            }
            if (!$current) {
                return new WP_Error('rest_user_cannot_view', __('You must be logged in to view users.', 'unclutter-admin'), ['status' => 401]);
            }
            if ($target) {
                return new WP_Error('rest_user_invalid_id', __('Invalid user.', 'unclutter-admin'), ['status' => 404]);
            }
            return new WP_Error('rest_user_cannot_view', __('You are not allowed to list users.', 'unclutter-admin'), ['status' => 403]);
        } catch (\Throwable $e) {
            return $result;
        }
    }

    public function strip_oembed_author($data) {
        if (is_array($data)) {
            unset($data['author_name'], $data['author_url']);
        }
        return $data;
    }

    public function remove_users_sitemap($provider, $name = '') {
        return $name === 'users' ? false : $provider;
    }

    public function empty_xmlrpc_methods($methods) {
        return [];
    }

    public function remove_pingback_header($headers) {
        if (is_array($headers)) {
            unset($headers['X-Pingback']);
        }
        return $headers;
    }

    /** Rede de segurança: tema/plugin que manda o cabeçalho por header() direto. */
    public function remove_pingback_header_late() {
        if (!headers_sent() && function_exists('header_remove')) {
            header_remove('X-Pingback');
        }
    }

    public function render_app_passwords_note($user = null) {
        echo '<h2>' . esc_html__('Application passwords', 'unclutter-admin') . '</h2>';
        echo '<p class="description">' . esc_html__('Application passwords are disabled on this site by Unclutter Admin (Security tab).', 'unclutter-admin') . '</p>';
    }

    public static function is_jetpack_active() {
        return defined('JETPACK__VERSION') || class_exists('Jetpack', false);
    }

    // ============================================================
    // ARQUIVOS — .htaccess da pasta de uploads
    // ============================================================

    public static function detect_server() {
        global $is_nginx, $is_apache, $is_IIS, $is_iis7;
        $soft = isset($_SERVER['SERVER_SOFTWARE']) ? strtolower(sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE']))) : '';
        if (!empty($is_nginx) || strpos($soft, 'nginx') !== false || strpos($soft, 'openresty') !== false) {
            return 'nginx';
        }
        // Antes do Apache: o WP marca $is_apache também para LiteSpeed.
        if (strpos($soft, 'litespeed') !== false) {
            return 'litespeed';
        }
        if (!empty($is_apache) || strpos($soft, 'apache') !== false) {
            return 'apache';
        }
        if (!empty($is_IIS) || !empty($is_iis7) || strpos($soft, 'iis') !== false) {
            return 'iis';
        }
        return 'unknown';
    }

    /** Nginx e IIS não leem .htaccess — gravar daria uma falsa sensação de proteção. */
    private static function server_reads_htaccess($server) {
        return !in_array($server, ['nginx', 'iis'], true);
    }

    public static function htaccess_block() {
        return implode("\n", [
            self::HTACCESS_BEGIN,
            '# Blocks the execution of PHP scripts uploaded to the uploads folder.',
            '<FilesMatch "\.(?i:php[3-8]?|phtml|phar|pht|phps)$">',
            '    <IfModule mod_authz_core.c>',
            '        Require all denied',
            '    </IfModule>',
            '    <IfModule !mod_authz_core.c>',
            '        Order allow,deny',
            '        Deny from all',
            '    </IfModule>',
            '</FilesMatch>',
            self::HTACCESS_END,
        ]);
    }

    /** Pares [begin, end] reconhecidos: o atual primeiro, depois os do nome antigo. */
    private static function htaccess_markers() {
        return array_merge([[self::HTACCESS_BEGIN, self::HTACCESS_END]], self::HTACCESS_LEGACY_MARKERS);
    }

    public static function htaccess_has_block($content) {
        foreach (self::htaccess_markers() as $pair) {
            if (self::htaccess_has_marked($content, $pair[0], $pair[1])) {
                return true;
            }
        }
        return false;
    }

    private static function htaccess_has_marked($content, $begin_marker, $end_marker) {
        $begin = false;
        foreach (preg_split('/\r\n|\n|\r/', (string) $content) as $line) {
            $line = trim($line);
            if ($line === $begin_marker) {
                $begin = true;
            } elseif ($begin && $line === $end_marker) {
                return true;
            }
        }
        return false;
    }

    /**
     * Remove só o(s) nosso(s) bloco(s) — com o marcador atual ou o do nome antigo —,
     * preservando todo o resto e o fim de linha do arquivo. Bloco sem "# END" (editado
     * à mão) → devolve o conteúdo INTACTO: apagar "até o fim" poderia levar regras de
     * outra pessoa junto.
     */
    public static function htaccess_remove_block($content) {
        $original = (string) $content;
        $content  = $original;
        foreach (self::htaccess_markers() as $pair) {
            $content = self::htaccess_remove_marked($content, $pair[0], $pair[1]);
            if ($content === null) {
                return $original;
            }
        }
        return $content;
    }

    /** @return string|null null = bloco sem "# END" (não mexer). */
    private static function htaccess_remove_marked($content, $begin_marker, $end_marker) {
        if (!self::htaccess_has_marked($content, $begin_marker, $end_marker)) {
            return $content;
        }
        $eol    = strpos($content, "\r\n") !== false ? "\r\n" : "\n";
        $lines  = preg_split('/\r\n|\n|\r/', $content);
        $out    = [];
        $inside = false;
        foreach ($lines as $line) {
            $t = trim($line);
            if (!$inside && $t === $begin_marker) {
                $inside = true;
                // A linha em branco que o htaccess_add_block põe antes do bloco sai junto.
                if ($out && trim(end($out)) === '') {
                    array_pop($out);
                }
                continue;
            }
            if ($inside) {
                if ($t === $end_marker) {
                    $inside = false;
                }
                continue;
            }
            $out[] = $line;
        }
        if ($inside) {
            return null;
        }
        $text = rtrim(implode($eol, $out));
        return $text === '' ? '' : $text . $eol;
    }

    /** Idempotente: remove o bloco antigo (se houver) e acrescenta o atual no fim. */
    public static function htaccess_add_block($content) {
        $content = (string) $content;
        $eol     = strpos($content, "\r\n") !== false ? "\r\n" : "\n";
        $clean   = rtrim(self::htaccess_remove_block($content));
        $block   = str_replace("\n", $eol, self::htaccess_block());
        return ($clean === '' ? '' : $clean . $eol . $eol) . $block . $eol;
    }

    private static function uploads_paths() {
        if (!function_exists('wp_upload_dir')) {
            return ['', '', ''];
        }
        // create_dir = false: no uninstall/desativação não vamos criar pasta nenhuma.
        $up = wp_upload_dir(null, false);
        if (!is_array($up) || empty($up['basedir'])) {
            return ['', '', ''];
        }
        $dir = rtrim(str_replace('\\', '/', (string) $up['basedir']), '/');
        return [$dir, $dir . '/.htaccess', isset($up['baseurl']) ? (string) $up['baseurl'] : ''];
    }

    /**
     * @return array ['ok' => bool, 'message' => string]
     */
    public static function add_uploads_htaccess_block() {
        list($dir, $path) = self::uploads_paths();
        if ($dir === '' || !is_dir($dir)) {
            return ['ok' => false, 'message' => __('The uploads folder was not found.', 'unclutter-admin')];
        }
        $content = file_exists($path) ? @file_get_contents($path) : '';
        if ($content === false) {
            return ['ok' => false, 'message' => __('Could not read the .htaccess file in the uploads folder.', 'unclutter-admin')];
        }
        $new = self::htaccess_add_block($content);
        if ($new === $content) {
            return ['ok' => true, 'message' => ''];
        }
        if (@file_put_contents($path, $new, LOCK_EX) === false) {
            return ['ok' => false, 'message' => sprintf(
                /* translators: %s: file path */
                __('Could not write %s (write permission). The protection was NOT applied.', 'unclutter-admin'),
                $path
            )];
        }
        return ['ok' => true, 'message' => ''];
    }

    /**
     * Para desativação/uninstall e para o toggle desligado. Se o arquivo ficar vazio
     * (só tinha o nosso bloco), ele é apagado — um .htaccess vazio não tem função.
     *
     * @return bool
     */
    public static function remove_uploads_htaccess_block() {
        try {
            list(, $path) = self::uploads_paths();
            if ($path === '' || !file_exists($path)) {
                return true;
            }
            $content = @file_get_contents($path);
            if ($content === false) {
                return false;
            }
            if (!self::htaccess_has_block($content)) {
                return true;
            }
            $new = self::htaccess_remove_block($content);
            if (trim($new) === '') {
                wp_delete_file($path);
                clearstatcache(true, $path);
                return !file_exists($path) || @file_put_contents($path, '', LOCK_EX) !== false;
            }
            return @file_put_contents($path, $new, LOCK_EX) !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Liga/desliga a proteção conforme o toggle.
     *
     * @return array ['ok' => bool, 'message' => string]
     */
    private static function apply_uploads_htaccess($enable) {
        if (!$enable) {
            $ok = self::remove_uploads_htaccess_block();
            return [
                'ok'      => $ok,
                'message' => $ok ? '' : __('Could not remove the block from the .htaccess file in the uploads folder (write permission).', 'unclutter-admin'),
            ];
        }
        if (!self::server_reads_htaccess(self::detect_server())) {
            return ['ok' => true, 'message' => ''];
        }
        return self::add_uploads_htaccess_block();
    }

    public static function nginx_snippet() {
        list(, , $baseurl) = self::uploads_paths();
        $path = $baseurl !== '' ? (string) wp_parse_url($baseurl, PHP_URL_PATH) : '/wp-content/uploads';
        $path = '/' . trim($path, '/');
        return '# ' . __('Inside the server {} block, BEFORE the location that passes .php to PHP-FPM', 'unclutter-admin') . "\n"
            . 'location ~* ^' . preg_replace('/[.\\\\+*?\\[\\]^$(){}|]/', '\\\\$0', $path) . "/.*\\.(?:php[3-8]?|phtml|phar|pht|phps)$ {\n"
            . "    deny all;\n"
            . "}";
    }

    /**
     * Estado para a UI.
     *
     * @return array ['server', 'path', 'present', 'writable', 'level', 'text', 'nginx_snippet']
     */
    public static function uploads_htaccess_status($enabled = null) {
        $enabled = $enabled === null ? self::get_settings()['block_php_uploads'] : (bool) $enabled;
        $server  = self::detect_server();
        list($dir, $path) = self::uploads_paths();
        $exists   = $path !== '' && file_exists($path);
        $content  = $exists ? (string) @file_get_contents($path) : '';
        $present  = $content !== '' && self::htaccess_has_block($content);
        $writable = $dir !== '' && ($exists ? wp_is_writable($path) : (is_dir($dir) && wp_is_writable($dir)));
        $rel      = $path;
        if (defined('ABSPATH') && $path !== '' && strpos($path, rtrim(str_replace('\\', '/', ABSPATH), '/')) === 0) {
            $rel = substr($path, strlen(rtrim(str_replace('\\', '/', ABSPATH), '/')));
        }

        if ($server === 'nginx') {
            $level = $enabled ? 'warn' : 'info';
            $text  = __('Nginx server: it does not read .htaccess, so nothing was written. To block PHP in uploads, add the snippet below to the site configuration (or ask your host to do it).', 'unclutter-admin');
        } elseif ($server === 'iis') {
            $level = $enabled ? 'warn' : 'info';
            $text  = __('IIS server: it does not read .htaccess, so nothing was written. Create an equivalent rule in the web.config file of the uploads folder.', 'unclutter-admin');
        } elseif (!$enabled) {
            $level = $present ? 'warn' : 'info';
            $text  = $present
                /* translators: %s: path of the uploads folder .htaccess file, relative to the WordPress root */
                ? sprintf(__('Off, but the block is still in %s (it could not be removed).', 'unclutter-admin'), $rel)
                : __('Off.', 'unclutter-admin');
        } elseif ($present) {
            $level = 'ok';
            /* translators: %s: path of the uploads folder .htaccess file, relative to the WordPress root */
            $text  = sprintf(__('Protection active: rules written to %s.', 'unclutter-admin'), $rel);
            if ($server === 'unknown') {
                $level = 'warn';
                $text .= ' ' . __('Could not identify the web server. Check with your host that it reads .htaccess files.', 'unclutter-admin');
            }
        } else {
            $level = 'error';
            $text  = $writable
                /* translators: %s: path of the uploads folder .htaccess file, relative to the WordPress root */
                ? sprintf(__('The protection block is not in %s. Turn this off and on again to rewrite it.', 'unclutter-admin'), $rel)
                /* translators: %s: path of the uploads folder .htaccess file, relative to the WordPress root */
                : sprintf(__('No write permission on %s: the protection is not active.', 'unclutter-admin'), $rel);
        }

        return [
            'server'        => $server,
            'path'          => $rel,
            'present'       => $present,
            'writable'      => $writable,
            'level'         => $level,
            'text'          => $text,
            'nginx_snippet' => self::nginx_snippet(),
        ];
    }

    /**
     * Reaplica o bloco se a opção está ligada e ele sumiu (ex.: plugin desativado e
     * reativado — a desativação remove o bloco). No máximo a cada 12h, só para admins.
     */
    public static function maybe_sync_uploads_htaccess() {
        try {
            if ((function_exists('wp_doing_ajax') && wp_doing_ajax()) || !current_user_can('manage_options')) {
                return;
            }
            if (get_transient(self::T_HTACCESS_SYNC)) {
                return;
            }
            set_transient(self::T_HTACCESS_SYNC, 1, 12 * HOUR_IN_SECONDS);
            $s = self::get_settings();
            if ($s['block_php_uploads'] && self::server_reads_htaccess(self::detect_server())) {
                self::add_uploads_htaccess_block();
            }
        } catch (\Throwable $e) {
            // Best-effort.
        }
    }

    // ============================================================
    // ARQUIVOS — integridade do core
    // ============================================================

    public static function maybe_schedule_integrity() {
        try {
            if (function_exists('wp_installing') && wp_installing()) {
                return;
            }
            $s    = self::get_settings();
            $next = wp_next_scheduled(self::CRON_HOOK);
            if ($s['integrity_enabled'] && !$next) {
                // Horário aleatório nas próximas 1–6h: milhares de sites não batem na
                // API do WordPress.org no mesmo minuto.
                wp_schedule_event(time() + wp_rand(HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS), 'daily', self::CRON_HOOK);
            } elseif (!$s['integrity_enabled'] && $next) {
                wp_clear_scheduled_hook(self::CRON_HOOK);
            }
        } catch (\Throwable $e) {
            // Tenta de novo no próximo request.
        }
    }

    public static function cron_integrity_check() {
        $s = self::get_settings();
        if (!$s['integrity_enabled']) {
            return;
        }
        self::run_integrity_check('cron');
    }

    /**
     * Compara os arquivos do core com os checksums OFICIAIS do WordPress.org.
     * Locale: o do PACOTE instalado ($wp_local_package, definido no version.php das
     * versões traduzidas), e não o idioma do site — trocar o idioma nas configurações
     * não troca os arquivos, e o pacote pt_BR tem version.php/wp-config-sample.php
     * diferentes do en_US (falso positivo justamente no version.php).
     *
     * @param string $context 'cron' | 'manual'
     * @return array resultado gravado em wpat_security_integrity
     */
    public static function run_integrity_check($context = 'manual') {
        $started  = microtime(true);
        $budget   = $context === 'cron' ? 45 : 20;
        $max_exec = (int) ini_get('max_execution_time');
        if ($max_exec > 0) {
            $budget = min($budget, max(5, $max_exec - 5));
        }
        $deadline = $started + $budget;
        $previous = get_option(self::INTEGRITY_OPTION, []);
        $previous = is_array($previous) ? $previous : [];

        global $wp_version, $wp_local_package;
        $version = (string) $wp_version;
        $locale  = !empty($wp_local_package) && is_string($wp_local_package) ? $wp_local_package : 'en_US';

        if (!function_exists('get_core_checksums')) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }
        $checksums   = get_core_checksums($version, $locale);
        $locale_used = $locale;
        if ((!is_array($checksums) || !$checksums) && $locale !== 'en_US') {
            $checksums   = get_core_checksums($version, 'en_US');
            $locale_used = 'en_US';
        }

        if (!is_array($checksums) || !$checksums) {
            $result = [
                'time'       => time(),
                'status'     => 'error',
                'context'    => $context,
                'version'    => $version,
                'locale'     => $locale,
                'message'    => sprintf(
                    /* translators: %s: WordPress version */
                    __('Could not get the official checksums for WordPress %s from WordPress.org (no connection, API down or a development version). The last valid check was kept for comparison.', 'unclutter-admin'),
                    $version
                ),
                'checked'    => 0,
                'total'      => 0,
                'partial'    => false,
                'duration'   => round(microtime(true) - $started, 2),
                'modified'   => [],
                'missing'    => [],
                'unknown'    => [],
                'counts'     => ['modified' => 0, 'missing' => 0, 'unknown' => 0],
                // Sem isto, a próxima verificação válida trataria tudo como "novo" e
                // repetiria o alerta.
                'issue_keys' => isset($previous['issue_keys']) && is_array($previous['issue_keys']) ? $previous['issue_keys'] : [],
            ];
            self::store_integrity($result);
            self::log_event('security_integrity_error', sprintf(/* translators: %s: WordPress version */ __('Integrity check not run: checksums for WordPress %s unavailable.', 'unclutter-admin'), $version), ['version' => $version, 'locale' => $locale], 'notice', 'core', 0);
            return $result;
        }

        $root = rtrim(str_replace('\\', '/', ABSPATH), '/') . '/';
        $scan = self::scan_core_files($root, $checksums, $deadline);

        // Pacote traduzido com arquivo divergente: confere contra o en_US antes de
        // acusar (ex.: instalação feita em inglês e depois atualizada em pt_BR).
        $known = $checksums;
        if ($scan['modified'] && $locale_used !== 'en_US') {
            $en = get_core_checksums($version, 'en_US');
            if (is_array($en) && $en) {
                $known += $en;
                $still = [];
                foreach ($scan['modified'] as $file) {
                    $md5 = @md5_file($root . $file);
                    if (!isset($en[$file]) || !is_string($md5) || strtolower($md5) !== strtolower((string) $en[$file])) {
                        $still[] = $file;
                    }
                }
                $scan['modified'] = $still;
            }
        }

        $unknown = self::find_unknown_php($root, $known, ['wp-admin', 'wp-includes'], $deadline, self::INTEGRITY_LIST_CAP);

        $counts = [
            'modified' => count($scan['modified']),
            'missing'  => count($scan['missing']),
            'unknown'  => $unknown['count'],
        ];
        $issue_keys = [];
        foreach ($scan['modified'] as $f) {
            $issue_keys[] = 'm:' . $f;
        }
        foreach ($scan['missing'] as $f) {
            $issue_keys[] = 'x:' . $f;
        }
        foreach ($unknown['files'] as $f) {
            $issue_keys[] = 'u:' . $f;
        }

        $partial = $scan['partial'] || $unknown['partial'];
        // "Novo" sai da lista COMPLETA; truncar só o que é gravado.
        $old_keys = isset($previous['issue_keys']) && is_array($previous['issue_keys']) ? $previous['issue_keys'] : [];
        $new_keys = array_values(array_diff($issue_keys, $old_keys));
        // Parcial (tempo esgotado): o que não deu para conferir continua conhecido;
        // sem a união, a próxima verificação completa alertaria tudo de novo.
        $stored_keys = $partial ? array_values(array_unique(array_merge($issue_keys, $old_keys))) : $issue_keys;
        $result  = [
            'time'       => time(),
            'status'     => array_sum($counts) > 0 ? 'issues' : 'ok',
            'context'    => $context,
            'version'    => $version,
            'locale'     => $locale_used,
            'message'    => $partial ? __('The check hit the time limit before all files were verified. Run it again; the files already verified are listed below.', 'unclutter-admin') : '',
            'checked'    => $scan['checked'],
            'total'      => $scan['total'],
            'partial'    => $partial,
            'duration'   => round(microtime(true) - $started, 2),
            'modified'   => array_slice($scan['modified'], 0, self::INTEGRITY_LIST_CAP),
            'missing'    => array_slice($scan['missing'], 0, self::INTEGRITY_LIST_CAP),
            'unknown'    => $unknown['files'],
            'counts'     => $counts,
            'issue_keys' => array_slice($stored_keys, 0, self::INTEGRITY_KEYS_CAP),
        ];
        self::store_integrity($result);

        if ($new_keys) {
            self::log_event('security_integrity_issue', sprintf(
                /* translators: 1: modified files, 2: missing files, 3: unknown PHP files, 4: new problems */ __('Core integrity: %1$d modified, %2$d missing, %3$d unknown PHP file(s) in wp-admin/wp-includes (%4$d new since the last check).', 'unclutter-admin'),
                $counts['modified'],
                $counts['missing'],
                $counts['unknown'],
                count($new_keys)
            ), ['new' => array_slice($new_keys, 0, 50), 'counts' => $counts, 'version' => $version], 'warning', 'core', 0);
            if (self::get_settings()['alert_on_integrity']) {
                self::send_integrity_alert($result, $new_keys);
            }
        }
        return $result;
    }

    private static function store_integrity(array $result) {
        if (get_option(self::INTEGRITY_OPTION, null) === null) {
            add_option(self::INTEGRITY_OPTION, $result, '', 'no');
        } else {
            update_option(self::INTEGRITY_OPTION, $result, false);
        }
    }

    /**
     * Função pura (testável): confere md5 de cada arquivo listado (fora de wp-content/)
     * a partir de $root. md5_file lê em streaming — memória constante por arquivo.
     *
     * @return array ['modified', 'missing', 'checked', 'total', 'partial']
     */
    public static function scan_core_files($root, array $checksums, $deadline) {
        $root     = rtrim(str_replace('\\', '/', (string) $root), '/') . '/';
        $modified = [];
        $missing  = [];
        $checked  = 0;
        $total    = 0;
        $partial  = false;
        $i        = 0;

        foreach ($checksums as $file => $md5) {
            if (!is_string($file) || !is_string($md5)) {
                continue;
            }
            $file = ltrim(str_replace('\\', '/', $file), '/');
            if ($file === '' || strpos($file, 'wp-content/') === 0 || strpos('/' . $file . '/', '/../') !== false) {
                continue;
            }
            $total++;
            if ($partial) {
                continue; // só termina de contar o total
            }
            if ((++$i % 50) === 0 && microtime(true) > $deadline) {
                $partial = true;
                continue;
            }
            $path = $root . $file;
            if (!is_file($path)) {
                if (!in_array($file, self::IGNORE_MISSING, true)) {
                    $missing[] = $file;
                }
                continue;
            }
            $checked++;
            $actual = @md5_file($path);
            if (!is_string($actual) || strtolower($actual) !== strtolower($md5)) {
                $modified[] = $file;
            }
        }
        sort($modified);
        sort($missing);
        return [
            'modified' => $modified,
            'missing'  => $missing,
            'checked'  => $checked,
            'total'    => $total,
            'partial'  => $partial,
        ];
    }

    /**
     * Função pura (testável): .php (e variantes) dentro de wp-admin/ e wp-includes/
     * que não estão na lista oficial — lugar clássico de backdoor injetado. Não segue
     * links simbólicos de diretório.
     *
     * @return array ['files' => string[] (até $cap), 'count' => int, 'partial' => bool]
     */
    public static function find_unknown_php($root, array $known, array $dirs, $deadline, $cap = 200) {
        $root    = rtrim(str_replace('\\', '/', (string) $root), '/') . '/';
        $files   = [];
        $count   = 0;
        $partial = false;
        $i       = 0;
        foreach ($dirs as $dir) {
            $base = $root . trim($dir, '/');
            if (!is_dir($base)) {
                continue;
            }
            try {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS),
                    RecursiveIteratorIterator::LEAVES_ONLY,
                    RecursiveIteratorIterator::CATCH_GET_CHILD
                );
                foreach ($iterator as $info) {
                    if ((++$i % 200) === 0 && microtime(true) > $deadline) {
                        $partial = true;
                        break 2;
                    }
                    if (!$info->isFile() || !preg_match('/\.(?:php[0-9]?|phtml|phar|pht|phps)$/i', $info->getFilename())) {
                        continue;
                    }
                    $path = str_replace('\\', '/', $info->getPathname());
                    if (strpos($path, $root) !== 0) {
                        continue;
                    }
                    $rel = substr($path, strlen($root));
                    if (isset($known[$rel])) {
                        continue;
                    }
                    $count++;
                    if (count($files) < $cap) {
                        $files[] = $rel;
                    }
                }
            } catch (\Throwable $e) {
                $partial = true;
            }
        }
        sort($files);
        return ['files' => $files, 'count' => $count, 'partial' => $partial];
    }

    public static function get_integrity_result() {
        $r = get_option(self::INTEGRITY_OPTION, []);
        return is_array($r) ? $r : [];
    }

    // ============================================================
    // SENHAS — regras de senha forte
    // ============================================================

    /**
     * Função pura (testável): lista de regras que a senha descumpre ('' = ok).
     * Unicode-aware: "ç", "ã" contam como letras minúsculas.
     *
     * @return string[] códigos: length|username|common|repeat|sequence|classes
     */
    public static function password_rule_failures($password, $user_login = '', $user_email = '') {
        $password = (string) $password;
        $fails    = [];
        $length   = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
        if ($length < 12) {
            $fails[] = 'length';
        }

        $lower = self::lower($password);
        $login = self::lower(trim((string) $user_login));
        $local = '';
        $email = trim((string) $user_email);
        if ($email !== '' && strpos($email, '@') !== false) {
            $local = self::lower(substr($email, 0, strpos($email, '@')));
        }
        if (($login !== '' && $lower === $login) || ($local !== '' && $lower === $local)) {
            $fails[] = 'username';
        }

        if (self::contains_common_word($lower)) {
            $fails[] = 'common';
        }
        if (preg_match('/(.)\1\1/u', $password)) {
            $fails[] = 'repeat';
        }
        if (self::has_sequence($password)) {
            $fails[] = 'sequence';
        }

        $classes = 0;
        $classes += preg_match('/\p{Ll}/u', $password) ? 1 : 0;
        $classes += preg_match('/\p{Lu}/u', $password) ? 1 : 0;
        $classes += preg_match('/\p{Nd}/u', $password) ? 1 : 0;
        $classes += preg_match('/[^\p{L}\p{Nd}]/u', $password) ? 1 : 0;
        if ($classes < 3) {
            $fails[] = 'classes';
        }
        return $fails;
    }

    private static function lower($text) {
        return function_exists('mb_strtolower') ? mb_strtolower((string) $text, 'UTF-8') : strtolower((string) $text);
    }

    private static function contains_common_word($lower) {
        // Desfaz substituições "leet" comuns (p@ssw0rd, adm1n, s3nh@).
        $unleet = strtr($lower, ['@' => 'a', '4' => 'a', '3' => 'e', '1' => 'i', '!' => 'i', '0' => 'o', '$' => 's', '5' => 's', '7' => 't']);
        foreach (self::COMMON_WORDS as $word) {
            if (strpos($lower, $word) !== false || strpos($unleet, $word) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Sequência crescente/decrescente de 4+ letras (abcd, DCBA) ou 3+ dígitos (123, 987).
     * Letras sem diferenciar maiúsculas; outros caracteres quebram a sequência.
     */
    private static function has_sequence($password) {
        $chars = preg_split('//u', (string) $password, -1, PREG_SPLIT_NO_EMPTY);
        if (!$chars) {
            return false;
        }
        $prev_class = null;
        $prev_ord   = 0;
        $asc        = 1;
        $desc       = 1;
        foreach ($chars as $char) {
            $c = strtolower($char);
            if (strlen($c) === 1 && $c >= 'a' && $c <= 'z') {
                $class = 'a';
            } elseif (strlen($c) === 1 && $c >= '0' && $c <= '9') {
                $class = 'd';
            } else {
                $prev_class = null;
                $asc = $desc = 1;
                continue;
            }
            $ord = ord($c);
            if ($class === $prev_class) {
                $asc  = ($ord - $prev_ord === 1) ? $asc + 1 : 1;
                $desc = ($ord - $prev_ord === -1) ? $desc + 1 : 1;
            } else {
                $asc = $desc = 1;
            }
            $need = $class === 'a' ? 4 : 3;
            if ($asc >= $need || $desc >= $need) {
                return true;
            }
            $prev_class = $class;
            $prev_ord   = $ord;
        }
        return false;
    }

    public static function password_rule_labels() {
        return [
            'length'   => __('must have at least 12 characters', 'unclutter-admin'),
            'username' => __('cannot match the username or the beginning of the email address', 'unclutter-admin'),
            'common'   => __('cannot contain obvious words such as “password”, “admin”, “wordpress” or “123456”', 'unclutter-admin'),
            'repeat'   => __('cannot repeat the same character 3 times in a row (e.g. “aaa”)', 'unclutter-admin'),
            'sequence' => __('cannot have sequences such as “abcd”, “dcba” or “123”', 'unclutter-admin'),
            'classes'  => __('must combine at least 3 of these types: lowercase letters, uppercase letters, numbers and symbols', 'unclutter-admin'),
        ];
    }

    private static function password_rules_error($fails) {
        $labels = self::password_rule_labels();
        $parts  = [];
        foreach ($fails as $code) {
            if (isset($labels[$code])) {
                $parts[] = $labels[$code];
            }
        }
        return '<strong>' . esc_html__('Error:', 'unclutter-admin') . '</strong> '
            . esc_html(sprintf(
                /* translators: %s: list of rules not met */
                __('the password does not meet this site\'s security policy: %s.', 'unclutter-admin'),
                implode('; ', $parts)
            ));
    }

    // ============================================================
    // SENHAS — Have I Been Pwned (k-anonimato)
    // ============================================================

    /**
     * Quantas vezes a senha aparece em vazamentos. Só os 5 primeiros caracteres do
     * SHA-1 saem do servidor; a comparação do resto é feita aqui.
     *
     * @return int|null null = API indisponível (quem chama deve deixar passar — fail-open)
     */
    public static function hibp_count($password, $timeout = self::HIBP_TIMEOUT) {
        return self::hibp_lookup_sha1(strtoupper(sha1((string) $password)), $timeout);
    }

    private static function hibp_lookup_sha1($sha1, $timeout) {
        if (!function_exists('wp_remote_get') || strlen($sha1) !== 40) {
            return null;
        }
        $response = wp_remote_get(self::HIBP_ENDPOINT . substr($sha1, 0, 5), [
            'timeout'     => $timeout,
            'redirection' => 0,
            'user-agent'  => 'Unclutter-Admin',
            // Padding: a resposta sempre tem tamanho parecido — quem observa o tráfego
            // não deduz o prefixo pelo tamanho.
            'headers'     => ['Add-Padding' => 'true'],
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        return self::hibp_parse_count(wp_remote_retrieve_body($response), substr($sha1, 5));
    }

    /**
     * Função pura (testável). Linhas "SUFIXO:CONTAGEM"; as de padding têm contagem 0.
     * Corpo sem nenhuma linha válida (portal cativo, HTML de erro) → null.
     *
     * @return int|null
     */
    public static function hibp_parse_count($body, $suffix) {
        $suffix = strtoupper(trim((string) $suffix));
        $valid  = 0;
        foreach (preg_split('/\r\n|\n|\r/', (string) $body) as $line) {
            if (!preg_match('/^\s*([0-9A-Fa-f]{35})\s*:\s*(\d+)\s*$/', $line, $m)) {
                continue;
            }
            $valid++;
            if (strtoupper($m[1]) === $suffix) {
                return (int) $m[2];
            }
        }
        return $valid > 0 ? 0 : null;
    }

    private static function note_hibp_unavailable($where) {
        if (get_transient(self::T_HIBP_DOWN)) {
            return;
        }
        set_transient(self::T_HIBP_DOWN, 1, HOUR_IN_SECONDS);
        self::log_event('security_hibp_unavailable', __('Have I Been Pwned unavailable: the breached password check was skipped (fail-open).', 'unclutter-admin'), ['where' => $where], 'notice', 'security', 0);
    }

    /**
     * Impressão da senha ATUAL do usuário (HMAC do hash do banco). Muda quando a senha
     * muda — é assim que o aviso "senha vazada" some sozinho depois da troca.
     */
    private static function password_fingerprint($user_pass_hash) {
        $hash = (string) $user_pass_hash;
        $fp   = function_exists('wp_hash') ? wp_hash('wpat-sec|' . $hash) : md5($hash);
        return substr($fp, 0, 12);
    }

    private function maybe_queue_breach_check(WP_User $user, $password) {
        $s = self::get_settings();
        if (!$s['breached_passwords'] || $this->pending_breach !== null || !is_string($password) || $password === '') {
            return;
        }
        // Senha de aplicativo não é a senha da conta.
        if (did_action('application_password_did_authenticate')) {
            return;
        }
        if (!self::user_matches_scope($user, $s['breached_passwords_scope'])) {
            return;
        }
        // Dados frescos: o core pode ter acabado de re-hashear a senha (bcrypt no 6.8+).
        $fresh = get_userdata($user->ID);
        if (!$fresh || get_transient(self::T_HIBP_CHECKED . $fresh->ID . '_' . self::password_fingerprint($fresh->user_pass))) {
            return;
        }
        // Só o SHA-1 fica em memória até o shutdown — nunca em banco, cron ou log.
        $this->pending_breach = [
            'user_id' => (int) $fresh->ID,
            'sha1'    => strtoupper(sha1(wp_unslash($password))),
        ];
        add_action('shutdown', [$this, 'run_pending_breach_check'], PHP_INT_MAX);
    }

    /**
     * Roda no fim do request de login. Com PHP-FPM/LiteSpeed a resposta (redirect) é
     * entregue ANTES da chamada externa; sem isso o timeout cai para 2s para não
     * atrasar o login. O wp_ob_end_flush_all (shutdown @1) já esvaziou os buffers.
     */
    public function run_pending_breach_check() {
        $pending = $this->pending_breach;
        $this->pending_breach = null;
        if (!$pending) {
            return;
        }
        try {
            $detached = false;
            if (function_exists('fastcgi_finish_request')) {
                $detached = (bool) @fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                $detached = (bool) @litespeed_finish_request();
            }
            $count = self::hibp_lookup_sha1($pending['sha1'], $detached ? self::HIBP_TIMEOUT : 2);
            $user  = get_userdata($pending['user_id']);
            if (!$user) {
                return;
            }
            $fp  = self::password_fingerprint($user->user_pass);
            $key = self::T_HIBP_CHECKED . $user->ID . '_' . $fp;
            if ($count === null) {
                set_transient($key, 1, HOUR_IN_SECONDS); // tenta de novo em 1h, não a cada login
                self::note_hibp_unavailable('login');
                return;
            }
            set_transient($key, 1, DAY_IN_SECONDS);
            if ($count > 0) {
                update_user_meta($user->ID, self::BREACHED_META, $fp);
                self::log_event('security_breached_password', sprintf(/* translators: %s: username */ __('The password of %s appears in known data breaches (Have I Been Pwned). Notice shown until it is changed.', 'unclutter-admin'), $user->user_login), ['user_id' => (int) $user->ID], 'warning', 'user', (int) $user->ID);
            } else {
                delete_user_meta($user->ID, self::BREACHED_META);
            }
        } catch (\Throwable $e) {
            // Best-effort.
        }
    }

    public function register_breach_notice() {
        add_action('admin_notices', [$this, 'render_breach_notice']);
    }

    public function render_breach_notice() {
        try {
            $user = wp_get_current_user();
            if (!$user || !$user->ID) {
                return;
            }
            $stored = get_user_meta($user->ID, self::BREACHED_META, true);
            if (!$stored) {
                return;
            }
            if (!hash_equals((string) $stored, self::password_fingerprint($user->user_pass))) {
                delete_user_meta($user->ID, self::BREACHED_META); // senha já trocada
                return;
            }
            $url = get_edit_profile_url($user->ID) . '#password';
            echo '<div class="notice notice-error wpat-notice"><p><strong>'
                . esc_html__('Your password appears in known data breaches. Change it now.', 'unclutter-admin')
                . '</strong> '
                . esc_html__('It is listed in the public Have I Been Pwned database, and passwords like it are the first ones tried in attacks.', 'unclutter-admin')
                . ' <a href="' . esc_url($url) . '">' . esc_html__('Change my password', 'unclutter-admin') . '</a></p></div>';
        } catch (\Throwable $e) {
            // Aviso é best-effort.
        }
    }

    // ============================================================
    // SENHAS — escopo e validação nos formulários
    // ============================================================

    private static function scope_cap($scope) {
        return $scope === 'admins' ? 'manage_options' : 'publish_posts';
    }

    /**
     * Contexto: ['user_id', 'login', 'email', 'roles' (funções que o usuário VAI ter)].
     * Escopo vale se o usuário atual OU a função nova dá a capacidade — senão bastaria
     * promover alguém a Editor na mesma tela para escapar da regra.
     */
    private static function context_matches_scope(array $ctx, $scope) {
        if ($scope === 'all') {
            return true;
        }
        $cap = self::scope_cap($scope);
        if (!empty($ctx['user_id'])) {
            $user = get_userdata((int) $ctx['user_id']);
            if ($user && user_can($user, $cap)) {
                return true;
            }
        }
        foreach ((array) ($ctx['roles'] ?? []) as $role) {
            $role_obj = get_role((string) $role);
            if ($role_obj && $role_obj->has_cap($cap)) {
                return true;
            }
        }
        return false;
    }

    private static function user_matches_scope($user, $scope) {
        if ($scope === 'all') {
            return true;
        }
        return $user instanceof WP_User && user_can($user, self::scope_cap($scope));
    }

    /**
     * Regras fortes primeiro (sem rede); HIBP só se a senha passou nelas e o form não
     * tem outros erros (evita chamada à toa).
     */
    private static function validate_new_password(WP_Error $errors, $password, array $ctx) {
        $password = (string) $password;
        if ($password === '') {
            return;
        }
        $s = self::get_settings();
        if ($s['strong_passwords'] && self::context_matches_scope($ctx, $s['strong_passwords_scope'])) {
            $fails = self::password_rule_failures($password, $ctx['login'] ?? '', $ctx['email'] ?? '');
            if ($fails) {
                $errors->add('wpat_weak_password', self::password_rules_error($fails));
                return;
            }
        }
        if ($s['breached_passwords'] && !$errors->has_errors() && self::context_matches_scope($ctx, $s['breached_passwords_scope'])) {
            $count = self::hibp_count($password, self::HIBP_TIMEOUT);
            if ($count === null) {
                self::note_hibp_unavailable('password_change');
                return;
            }
            if ($count > 0) {
                $errors->add('wpat_breached_password', '<strong>' . esc_html__('Error:', 'unclutter-admin') . '</strong> '
                    . esc_html__('this password appears in known data breaches (Have I Been Pwned) and cannot be used. Choose another one.', 'unclutter-admin'));
            }
        }
    }

    /** user_profile_update_errors: perfil próprio, edição de outro usuário e "Adicionar novo". */
    public function validate_profile_password($errors, $update = false, $user = null) {
        try {
            // user_pass só existe no objeto quando uma senha nova foi digitada (pass1).
            if (!($errors instanceof WP_Error) || !is_object($user) || empty($user->user_pass) || !is_string($user->user_pass)) {
                return;
            }
            $roles = [];
            if (!empty($user->role) && is_string($user->role)) {
                $roles[] = $user->role;
            } elseif (!$update) {
                $roles[] = (string) get_option('default_role', 'subscriber');
            }
            $ctx = [
                'user_id' => $update && !empty($user->ID) ? (int) $user->ID : 0,
                'login'   => isset($user->user_login) ? wp_unslash((string) $user->user_login) : '',
                'email'   => isset($user->user_email) ? wp_unslash((string) $user->user_email) : '',
                'roles'   => $roles,
            ];
            if ($ctx['user_id'] && ($ctx['login'] === '' || $ctx['email'] === '')) {
                $existing = get_userdata($ctx['user_id']);
                if ($existing) {
                    $ctx['login'] = $ctx['login'] !== '' ? $ctx['login'] : $existing->user_login;
                    $ctx['email'] = $ctx['email'] !== '' ? $ctx['email'] : $existing->user_email;
                }
            }
            // O WP entrega o $_POST com barras (magic quotes); a regra vale para o que
            // a pessoa digitou.
            self::validate_new_password($errors, wp_unslash($user->user_pass), $ctx);
        } catch (\Throwable $e) {
            // Fail-open.
        }
    }

    /** validate_password_reset: wp-login.php?action=rp e o reset do WooCommerce (password_1). */
    public function validate_reset_password($errors, $user = null) {
        try {
            if (!($errors instanceof WP_Error) || !($user instanceof WP_User)) {
                return;
            }
            $password = '';
            foreach (['pass1', 'password_1'] as $field) {
                // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- hook validate_password_reset: o core (chave de redefinição) e o WooCommerce (nonce próprio) já validaram o pedido; é a nova senha, que não pode ser sanitizada.
                if (isset($_POST[$field]) && is_string($_POST[$field]) && $_POST[$field] !== '') {
                    $password = wp_unslash($_POST[$field]);
                    break;
                }
            }
            // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            if ($password === '') {
                return;
            }
            self::validate_new_password($errors, $password, [
                'user_id' => (int) $user->ID,
                'login'   => $user->user_login,
                'email'   => $user->user_email,
                'roles'   => [],
            ]);
        } catch (\Throwable $e) {
            // Fail-open.
        }
    }

    /** WooCommerce → Minha conta → Detalhes da conta. */
    public function validate_woo_account_password($errors, $user = null) {
        try {
            if (!($errors instanceof WP_Error) || !is_object($user) || empty($user->user_pass) || !is_string($user->user_pass) || empty($user->ID)) {
                return;
            }
            $existing = get_userdata((int) $user->ID);
            if (!$existing) {
                return;
            }
            self::validate_new_password($errors, wp_unslash($user->user_pass), [
                'user_id' => (int) $existing->ID,
                'login'   => $existing->user_login,
                'email'   => $existing->user_email,
                'roles'   => [],
            ]);
        } catch (\Throwable $e) {
            // Fail-open.
        }
    }

    /** Cadastro do WooCommerce (cliente não publica → só com escopo "todos"). */
    public function validate_woo_registration($validation_error, $username = '', $password = '', $email = '') {
        try {
            if ($validation_error instanceof WP_Error && is_string($password) && $password !== '') {
                self::validate_new_password($validation_error, wp_unslash($password), [
                    'user_id' => 0,
                    'login'   => (string) $username,
                    'email'   => (string) $email,
                    'roles'   => [(string) get_option('woocommerce_customer_role', 'customer') ?: 'customer'],
                ]);
            }
        } catch (\Throwable $e) {
            // Fail-open.
        }
        return $validation_error;
    }

    /**
     * Texto da nota de regras para um usuário (WP_User) ou para o "Adicionar novo"
     * (função ainda não escolhida → mostra o que estiver ligado). '' = nada se aplica.
     */
    private static function rules_note_text($user) {
        $s = self::get_settings();
        if ($user instanceof WP_User) {
            $strong   = $s['strong_passwords'] && self::user_matches_scope($user, $s['strong_passwords_scope']);
            $breached = $s['breached_passwords'] && self::user_matches_scope($user, $s['breached_passwords_scope']);
        } else {
            $strong   = $s['strong_passwords'];
            $breached = $s['breached_passwords'];
        }
        if ($strong) {
            $text = __('This site\'s password policy: at least 12 characters, combining 3 of these types: lowercase, uppercase, numbers and symbols. No obvious words (password, admin, 123456…), no character repeated 3 times (“aaa”), no sequences (“abcd”, “123”), and different from the username.', 'unclutter-admin');
            if ($breached) {
                $text .= ' ' . __('Passwords that appear in known breaches are refused too.', 'unclutter-admin');
            }
            return $text;
        }
        return $breached ? __('Passwords that appear in known data breaches are refused on this site.', 'unclutter-admin') : '';
    }

    /**
     * Nota com as regras perto do campo de senha (perfil, editar usuário, novo usuário).
     * Os hooks rodam no fim do formulário; um script mínimo move a nota para dentro da
     * linha da senha (sem JS ela fica no fim — continua legível).
     */
    public function render_password_rules_note($user = null) {
        // user_new_form passa 'add-new-user' ou 'add-existing-user' (multisite, sem senha).
        if (!($user instanceof WP_User) && $user !== 'add-new-user') {
            return;
        }
        $text = self::rules_note_text($user);
        if ($text === '') {
            return;
        }
        echo '<div id="wpat-sec-pw-rules" class="wpat-sec-pw-rules" style="margin:10px 0 0;padding:8px 12px;max-width:640px;background:#f6f7f7;border-left:3px solid #4a0ff9;font-size:12px;line-height:1.5;color:#50575e;">'
            . esc_html($text)
            . '</div>';
        $script = "(function(){var n=document.getElementById('wpat-sec-pw-rules');var t=document.querySelector('.user-pass1-wrap td');if(n&&t){t.appendChild(n);}})();";
        // O plugin exige WP 5.8+ e wp_print_inline_script_tag existe desde o 5.7.
        wp_print_inline_script_tag($script);
    }

    /** Formulário de redefinição (wp-login.php?action=rp) — já fica logo abaixo dos campos. */
    public function render_reset_rules_note($user = null) {
        if (!($user instanceof WP_User)) {
            return;
        }
        $text = self::rules_note_text($user);
        if ($text !== '') {
            echo '<p class="description" style="margin:0 0 16px;font-size:12px;">' . esc_html($text) . '</p>';
        }
    }

    // ============================================================
    // ALERTAS
    // ============================================================

    /** Destinatários configurados ou, na falta, o e-mail do admin do site. */
    public static function alert_recipients() {
        $s    = self::get_settings();
        $list = self::parse_email_list($s['alert_recipients'])['valid'];
        if (!$list) {
            $admin = (string) get_option('admin_email');
            if ($admin !== '' && is_email($admin)) {
                $list = [$admin];
            }
        }
        return $list;
    }

    /**
     * Contrato com o 2FA. E-mail de texto puro; o rodapé com o link da aba Segurança é
     * acrescentado aqui. Teto global de 50 alertas/hora: um ataque distribuído não
     * pode transformar o site num gerador de spam (o registro nos Logs continua).
     *
     * @return bool
     */
    public static function send_alert($subject, $message, $bypass_quota = false) {
        try {
            $to = self::alert_recipients();
            if (!$to) {
                return false;
            }
            if (!$bypass_quota) {
                $sent = (int) get_transient(self::T_ALERT_COUNT);
                if ($sent >= self::MAX_ALERTS_PER_HOUR) {
                    return false;
                }
                set_transient(self::T_ALERT_COUNT, $sent + 1, HOUR_IN_SECONDS);
            }
            $site    = self::site_name();
            $subject = sprintf('[%s] %s', $site, self::one_line($subject));
            $body    = rtrim(self::plain((string) $message)) . "\n\n"
                . __('Security panel:', 'unclutter-admin') . ' ' . admin_url('admin.php?page=unclutter-admin&tab=security') . "\n\n"
                . "-- \n"
                /* translators: %s: site URL */
                . sprintf(__('Sent by Unclutter Admin on %s', 'unclutter-admin'), home_url('/')) . "\n";
            return (bool) wp_mail($to, $subject, $body, ['Content-Type: text/plain; charset=UTF-8']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function site_name() {
        $name = function_exists('get_bloginfo') ? (string) get_bloginfo('name') : '';
        $name = function_exists('wp_specialchars_decode') ? wp_specialchars_decode($name, ENT_QUOTES) : $name;
        return self::one_line($name !== '' ? $name : (string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    }

    private static function one_line($text) {
        return trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $text));
    }

    /** Texto vindo de fora (usuário tentado, nome de arquivo) num e-mail de texto puro. */
    private static function plain($text) {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $text);
    }

    private static function format_time($timestamp) {
        $timestamp = (int) $timestamp;
        if ($timestamp <= 0) {
            return '';
        }
        /* translators: date and time format, see https://www.php.net/manual/datetime.format.php */
        $format = __('Y-m-d H:i', 'unclutter-admin');
        return function_exists('wp_date') ? wp_date($format, $timestamp) : gmdate($format, $timestamp);
    }

    private static function alert_header_lines() {
        /* translators: date and time format, see https://www.php.net/manual/datetime.format.php */
        $format = __('Y-m-d H:i:s', 'unclutter-admin');
        return [
            /* translators: 1: site name, 2: site URL */
            sprintf(__('Site: %1$s (%2$s)', 'unclutter-admin'), self::site_name(), home_url('/')),
            /* translators: %s: current date/time in the site timezone */
            sprintf(__('Date/time: %s (site time)', 'unclutter-admin'), function_exists('wp_date') ? wp_date($format) : gmdate($format)),
        ];
    }

    /** No máx. 10 por hora: num ataque distribuído cada IP geraria um e-mail. */
    private static function send_lockout_alert($ip, $reason, $username, $failures, $until) {
        $sent = (int) get_transient(self::T_LOCK_ALERTS);
        if ($sent >= self::MAX_LOCK_ALERTS_PER_HOUR) {
            return;
        }
        set_transient(self::T_LOCK_ALERTS, $sent + 1, HOUR_IN_SECONDS);

        $s     = self::get_settings();
        $lines = [__('An IP address was blocked from logging in to the site on suspicion of a brute-force attack.', 'unclutter-admin'), ''];
        $lines = array_merge($lines, self::alert_header_lines());
        /* translators: %s: IP address */
        $lines[] = sprintf(__('IP: %s', 'unclutter-admin'), $ip);
        /* translators: %s: username tried */
        $lines[] = sprintf(__('Username tried: %s', 'unclutter-admin'), $username !== '' ? self::one_line($username) : '—');
        $lines[] = $reason === 'forbidden_username'
            ? __('Reason: attempt with a forbidden username (which does not exist on the site).', 'unclutter-admin')
            /* translators: 1: number of failures, 2: window in minutes */
            : sprintf(__('Reason: %1$d failed authentications within %2$d minutes.', 'unclutter-admin'), $failures, (int) $s['bf_window_minutes']);
        /* translators: %s: date/time when the block ends */
        $lines[] = sprintf(__('Blocked until: %s', 'unclutter-admin'), self::format_time($until));
        $lines[] = '';
        $lines[] = __('The block only applies to login, "lost your password", XML-RPC and application passwords. The site itself stays accessible to this IP. You can unblock it in the Security tab.', 'unclutter-admin');

        /* translators: %s: blocked IP address */
        self::send_alert(sprintf(__('IP blocked at login: %s', 'unclutter-admin'), $ip), implode("\n", $lines));
    }

    private static function send_admin_login_alert(WP_User $user, $ip, $is_new) {
        $agent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? self::cut(self::one_line(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT']))), 200) : '';
        $lines = [__('A user with administrator permissions has just logged in to the dashboard.', 'unclutter-admin'), ''];
        $lines = array_merge($lines, self::alert_header_lines());
        /* translators: 1: username, 2: user email */
        $lines[] = sprintf(__('User: %1$s (%2$s)', 'unclutter-admin'), $user->user_login, $user->user_email);
        /* translators: %s: IP address */
        $lines[] = sprintf(__('IP: %s', 'unclutter-admin'), $ip !== '' ? $ip : '—');
        $lines[] = $is_new
            ? __('This IP is not among the last 10 used by this user.', 'unclutter-admin')
            : __('This IP has been used by this user before.', 'unclutter-admin');
        if ($agent !== '') {
            /* translators: %s: browser user agent */
            $lines[] = sprintf(__('Browser: %s', 'unclutter-admin'), $agent);
        }
        $lines[] = '';
        $lines[] = __('If this was not you or someone on your team, change this account\'s password immediately and review the administrator users.', 'unclutter-admin');

        /* translators: %s: administrator username */
        self::send_alert(sprintf(__('Administrator login: %s', 'unclutter-admin'), $user->user_login), implode("\n", $lines));
    }

    private static function send_integrity_alert(array $result, array $new_keys) {
        $labels = [
            'm' => __('Modified', 'unclutter-admin'),
            'x' => __('Missing', 'unclutter-admin'),
            'u' => __('Unknown PHP', 'unclutter-admin'),
        ];
        $lines = [__('The integrity check found WordPress files that differ from the official ones.', 'unclutter-admin'), ''];
        $lines = array_merge($lines, self::alert_header_lines());
        /* translators: 1: WordPress version, 2: locale */
        $lines[] = sprintf(__('WordPress %1$s (%2$s)', 'unclutter-admin'), $result['version'], $result['locale']);
        $lines[] = sprintf(
            /* translators: 1: modified files, 2: missing files, 3: unknown PHP files */
            __('Total: %1$d modified, %2$d missing, %3$d unknown PHP file(s) in wp-admin/ and wp-includes/.', 'unclutter-admin'),
            $result['counts']['modified'],
            $result['counts']['missing'],
            $result['counts']['unknown']
        );
        $lines[] = '';
        $lines[] = __('New since the last check:', 'unclutter-admin');
        foreach (array_slice($new_keys, 0, 30) as $key) {
            $type    = substr($key, 0, 1);
            $lines[] = sprintf('- %s: %s', $labels[$type] ?? '?', self::one_line(substr($key, 2)));
        }
        if (count($new_keys) > 30) {
            /* translators: %d: number of files not listed */
            $lines[] = sprintf(__('… and %d more.', 'unclutter-admin'), count($new_keys) - 30);
        }
        $lines[] = '';
        $lines[] = __('A changed core file or an unknown PHP file in wp-admin/wp-includes is a classic sign of a break-in. If nobody touched these files on purpose, reinstall WordPress (Dashboard → Updates → Re-install) and investigate.', 'unclutter-admin');

        self::send_alert(__('Integrity alert: WordPress files changed', 'unclutter-admin'), implode("\n", $lines));
    }

    // ============================================================
    // LOG (via módulo Logs, se existir)
    // ============================================================

    private static function log_event($action, $message, array $context = [], $level = 'notice', $object_type = 'security', $object_id = 0) {
        try {
            if (class_exists('WPAT_System_Logs') && method_exists('WPAT_System_Logs', 'log')) {
                WPAT_System_Logs::log('activity', $action, $message, $context, $level, $object_type, $object_id);
            }
        } catch (\Throwable $e) {
            // Sem módulo de Logs (ou falha nele): segue sem registrar.
        }
    }

    // ============================================================
    // UTILITÁRIOS
    // ============================================================

    private static function cut($text, $max) {
        $text = (string) $text;
        return function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
    }

    /** Texto vindo de fora (usuário de tentativa de login): UTF-8 válido, sem HTML nem controle. */
    private static function clean_text($text, $max) {
        $text = is_scalar($text) ? (string) $text : '';
        if (function_exists('wp_check_invalid_utf8')) {
            $text = wp_check_invalid_utf8($text, true);
        }
        $text = preg_replace('/[\x00-\x1F\x7F]/', '', sanitize_text_field((string) $text));
        return self::cut(trim((string) $text), $max);
    }

    // ============================================================
    // TELA (aba Segurança)
    // ============================================================

    public function enqueue_assets($hook) {
        if ($hook !== 'toplevel_page_unclutter-admin') {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- leitura da aba atual só para decidir se carrega os assets; não altera estado.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        if ($tab !== 'security') {
            return;
        }
        $css_deps = wp_style_is('wpat-admin', 'registered') ? ['wpat-admin'] : [];
        wp_enqueue_style('wpat-security', WPAT_URL . 'assets/css/security.css', $css_deps, self::asset_version('assets/css/security.css'));
        wp_enqueue_script('wpat-security', WPAT_URL . 'assets/js/security.js', ['jquery'], self::asset_version('assets/js/security.js'), true);
        wp_localize_script('wpat-security', 'wpatSecurity', self::js_config());
    }

    private static function asset_version($relative_path) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $full = WPAT_PATH . $relative_path;
            if (file_exists($full)) {
                return (string) filemtime($full);
            }
        }
        return defined('WPAT_VERSION') ? WPAT_VERSION : '1.0.0';
    }

    private static function js_config() {
        return [
            'ajaxUrl'   => admin_url('admin-ajax.php'),
            'nonce'     => wp_create_nonce(self::NONCE_ACTION),
            'clientIp'  => self::get_client_ip(),
            'lockouts'  => self::lockouts_for_js(),
            'integrity' => self::integrity_for_js(),
            'strings'   => [
                'saved'             => __('Saved!', 'unclutter-admin'),
                'saveError'         => __('Could not save.', 'unclutter-admin'),
                'requestError'      => __('Request failed. Try again.', 'unclutter-admin'),
                'unlock'            => __('Unblock', 'unclutter-admin'),
                /* translators: %s: IP address */
                'unlockConfirm'     => __('Unblock the IP %s?', 'unclutter-admin'),
                'unlocked'          => __('IP unblocked.', 'unclutter-admin'),
                /* translators: %s: number of active blocks */
                'clearConfirm'      => __('Remove all %s active blocks?', 'unclutter-admin'),
                'cleared'           => __('Blocks removed.', 'unclutter-admin'),
                /* translators: 1: date/time when the block ends, 2: minutes left */
                'untilLine'         => __('until %1$s (%2$s min left)', 'unclutter-admin'),
                /* translators: %s: number of blocked IPs */
                'lockoutsCount'     => __('%s IP(s) blocked right now.', 'unclutter-admin'),
                'noLockouts'        => __('No IPs blocked at the moment.', 'unclutter-admin'),
                'noUser'            => __('(empty)', 'unclutter-admin'),
                'addMyIp'           => __('Your IP was added to the list.', 'unclutter-admin'),
                'myIpAlready'       => __('Your IP is already in the list.', 'unclutter-admin'),
                'myIpUnknown'       => __('Could not identify your IP.', 'unclutter-admin'),
                /* translators: %s: list of discarded lines */
                'invalidLines'      => __('Lines discarded (invalid): %s', 'unclutter-admin'),
                /* translators: %s: list of discarded email addresses */
                'invalidRecipients' => __('Addresses discarded (invalid): %s', 'unclutter-admin'),
                /* translators: %s: list of usernames */
                'forbiddenExisting' => __('These names exist on this site, so they do NOT trigger an immediate block (they count as a regular failure): %s. Consider renaming these accounts.', 'unclutter-admin'),
                'integrityNever'    => __('No check has been run yet. Click “Check now” or turn on the daily check.', 'unclutter-admin'),
                'integrityRunning'  => __('Checking the WordPress files… this may take a few seconds.', 'unclutter-admin'),
                'integrityDone'     => __('Check finished.', 'unclutter-admin'),
                'statusOk'          => __('No problems', 'unclutter-admin'),
                'statusIssues'      => __('Attention', 'unclutter-admin'),
                'statusError'       => __('Not checked', 'unclutter-admin'),
                /* translators: 1: check date/time, 2: WordPress version, 3: locale */
                'integrityMeta'     => __('Last check: %1$s, WordPress %2$s (%3$s)', 'unclutter-admin'),
                /* translators: 1: files verified, 2: total files, 3: duration in seconds */
                'integrityChecked'  => __('%1$s of %2$s files verified in %3$s s.', 'unclutter-admin'),
                'integrityAllOk'    => __('All core files match the official checksums and there is no unknown PHP in wp-admin/ or wp-includes/.', 'unclutter-admin'),
                /* translators: %s: number of files */
                'listModified'      => __('Modified (%s)', 'unclutter-admin'),
                /* translators: %s: number of files */
                'listMissing'       => __('Missing (%s)', 'unclutter-admin'),
                /* translators: %s: number of files */
                'listUnknown'       => __('Unknown PHP in wp-admin/ or wp-includes/ (%s)', 'unclutter-admin'),
                /* translators: %s: number of files not listed */
                'andMore'           => __('… and %s more (list truncated).', 'unclutter-admin'),
                'contextCron'       => __('automatic', 'unclutter-admin'),
                'contextManual'     => __('manual', 'unclutter-admin'),
                'testSending'       => __('Sending…', 'unclutter-admin'),
                /* translators: %s: list of recipient emails */
                'testSent'          => __('Test email sent to: %s', 'unclutter-admin'),
                /* translators: %s: list of recipient emails */
                'testFailed'        => __('WordPress could not send the email (wp_mail failed) to: %s. Check the server\'s SMTP or install an SMTP plugin.', 'unclutter-admin'),
                /* translators: %s: detected IP address of the current user */
                'clientIpLabel'     => __('IP detected for you right now: %s', 'unclutter-admin'),
            ],
        ];
    }

    public static function reason_label(array $entry) {
        $reason = (string) ($entry['reason'] ?? '');
        if ($reason === 'forbidden_username') {
            return __('Forbidden username', 'unclutter-admin');
        }
        $sources = [
            'login'        => __('login', 'unclutter-admin'),
            'lostpassword' => __('“lost your password”', 'unclutter-admin'),
            'app_password' => __('application password', 'unclutter-admin'),
            '2fa'          => __('2FA code', 'unclutter-admin'),
        ];
        $source = (string) ($entry['source'] ?? 'login');
        return sprintf(
            /* translators: 1: number of failures, 2: where the last failure happened */
            __('%1$s failures (last: %2$s)', 'unclutter-admin'),
            number_format_i18n((int) ($entry['failures'] ?? 0)),
            $sources[$source] ?? $sources['login']
        );
    }

    /** Lista para o JS (o JS monta o DOM só com .text() — o usuário tentado vem do atacante). */
    public static function lockouts_for_js() {
        $now = time();
        $out = [];
        foreach (self::get_lockouts() as $ip => $entry) {
            $out[] = [
                'ip'        => (string) $ip,
                'username'  => (string) ($entry['username'] ?? ''),
                'reason'    => self::reason_label($entry),
                'created'   => self::format_time($entry['created'] ?? 0),
                'until'     => self::format_time($entry['until'] ?? 0),
                'remaining' => max(1, (int) ceil(((int) $entry['until'] - $now) / 60)),
                'ts'        => (int) ($entry['created'] ?? 0),
            ];
        }
        usort($out, function ($a, $b) {
            return $b['ts'] - $a['ts'];
        });
        return $out;
    }

    public static function integrity_for_js() {
        $r = self::get_integrity_result();
        if (empty($r['time'])) {
            return ['status' => 'never'];
        }
        $counts = isset($r['counts']) && is_array($r['counts']) ? $r['counts'] : [];
        return [
            'status'   => in_array($r['status'] ?? '', ['ok', 'issues', 'error'], true) ? $r['status'] : 'error',
            'time'     => self::format_time($r['time']),
            'context'  => ($r['context'] ?? '') === 'cron' ? 'cron' : 'manual',
            'version'  => (string) ($r['version'] ?? ''),
            'locale'   => (string) ($r['locale'] ?? ''),
            'message'  => (string) ($r['message'] ?? ''),
            'checked'  => (int) ($r['checked'] ?? 0),
            'total'    => (int) ($r['total'] ?? 0),
            'partial'  => !empty($r['partial']),
            'duration' => (float) ($r['duration'] ?? 0),
            'modified' => array_values(array_map('strval', (array) ($r['modified'] ?? []))),
            'missing'  => array_values(array_map('strval', (array) ($r['missing'] ?? []))),
            'unknown'  => array_values(array_map('strval', (array) ($r['unknown'] ?? []))),
            'counts'   => [
                'modified' => (int) ($counts['modified'] ?? 0),
                'missing'  => (int) ($counts['missing'] ?? 0),
                'unknown'  => (int) ($counts['unknown'] ?? 0),
            ],
        ];
    }

    // ============================================================
    // AJAX
    // ============================================================

    private static function user_can_access_plugin() {
        if (!class_exists('WPAT_Core') || !method_exists('WPAT_Core', 'user_can_access_plugin')) {
            return true;
        }
        return WPAT_Core::user_can_access_plugin();
    }

    /**
     * Nonce + manage_options + "Restringir Acesso ao Plugin". O nonce vale 12–24h: um
     * admin restringido com a aba aberta não pode continuar mexendo com ele.
     */
    private function verify_ajax() {
        $fail = '';
        if (!check_ajax_referer(self::NONCE_ACTION, 'nonce', false)) {
            $fail = __('Invalid nonce. Reload the page.', 'unclutter-admin');
        } elseif (!current_user_can('manage_options')) {
            $fail = __('You are not allowed to do this.', 'unclutter-admin');
        } elseif (!self::user_can_access_plugin()) {
            $fail = __('No access to the plugin.', 'unclutter-admin');
        }
        if ($fail !== '') {
            wp_send_json_error(['message' => $fail], 403);
        }
    }

    public function ajax_save_settings() {
        $this->verify_ajax();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verificado em verify_ajax() na linha anterior; o array passa por sanitize_settings() campo a campo.
        $input  = (isset($_POST['settings']) && is_array($_POST['settings'])) ? wp_unslash($_POST['settings']) : [];
        $old    = self::get_settings();
        $report = null;
        $new    = self::sanitize_settings($input, $old, $report);
        // Linhas descartadas voltam para a tela: sanitizadas como texto.
        foreach ((array) $report as $k => $list) {
            $report[$k] = array_values(array_map('sanitize_text_field', array_map('strval', (array) $list)));
        }
        $notice = '';

        // .htaccess: aplica quando muda e reconfere sempre que está ligado (idempotente,
        // só grava se o conteúdo mudar). Falha ao ligar → volta para desligado, para o
        // toggle refletir a proteção real.
        if ($new['block_php_uploads'] || $old['block_php_uploads']) {
            $applied = self::apply_uploads_htaccess($new['block_php_uploads']);
            if (!$applied['ok']) {
                $notice = $applied['message'];
                if ($new['block_php_uploads']) {
                    $new['block_php_uploads'] = false;
                }
            }
        }

        self::save_settings($new);
        self::maybe_schedule_integrity();

        wp_send_json_success([
            'settings'          => $new,
            'invalid'           => $report,
            'htaccess'          => self::uploads_htaccess_status($new['block_php_uploads']),
            'htaccessError'     => $notice,
            'clientIp'          => self::get_client_ip(),
            'forbiddenExisting' => self::forbidden_usernames_existing($new),
            'message'           => __('Settings saved!', 'unclutter-admin'),
        ]);
    }

    public function ajax_unlock_ip() {
        $this->verify_ajax();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verificado em verify_ajax() na linha anterior; o IP é validado e normalizado por normalize_ip().
        $ip = isset($_POST['ip']) && is_string($_POST['ip']) ? self::normalize_ip(wp_unslash($_POST['ip'])) : '';
        if ($ip === '') {
            wp_send_json_error(['message' => __('Invalid IP.', 'unclutter-admin')], 400);
        }
        if (self::unlock_ip($ip)) {
            self::log_event('security_unlock', sprintf(/* translators: %s: IP address */ __('IP %s unblocked manually.', 'unclutter-admin'), $ip), ['ip' => $ip], 'notice', 'ip', 0);
        }
        wp_send_json_success(['lockouts' => self::lockouts_for_js()]);
    }

    public function ajax_clear_lockouts() {
        $this->verify_ajax();
        $removed = self::clear_lockouts();
        if ($removed > 0) {
            self::log_event('security_unlock', sprintf(/* translators: %d: number of blocks */ __('All IP blocks were removed manually (%d).', 'unclutter-admin'), $removed), ['all' => true, 'count' => $removed], 'notice', 'ip', 0);
        }
        wp_send_json_success(['lockouts' => []]);
    }

    public function ajax_run_integrity() {
        $this->verify_ajax();
        // Trava contra dois cliques/abas: a verificação lê ~2.000 arquivos.
        if (get_transient(self::T_INTEGRITY_LOCK)) {
            wp_send_json_error(['message' => __('A check is already running. Wait a few seconds.', 'unclutter-admin')], 409);
        }
        set_transient(self::T_INTEGRITY_LOCK, 1, 120);
        // O get_core_checksums dispara trigger_error quando o HTTPS falha; com
        // display_errors ligado o aviso sairia no meio do JSON.
        ob_start();
        try {
            self::run_integrity_check('manual');
        } catch (\Throwable $e) {
            // Resultado anterior continua valendo.
        }
        ob_end_clean();
        delete_transient(self::T_INTEGRITY_LOCK);
        wp_send_json_success(['integrity' => self::integrity_for_js()]);
    }

    public function ajax_test_alert() {
        $this->verify_ajax();
        $to    = self::alert_recipients();
        $lines = array_merge(
            [__('This is a test email for the Unclutter Admin security alerts. If you received it, the alerts are getting through.', 'unclutter-admin'), ''],
            self::alert_header_lines(),
            /* translators: %s: username of whoever sent the test */
            [sprintf(__('Sent by: %s', 'unclutter-admin'), wp_get_current_user()->user_login)]
        );
        $sent = self::send_alert(__('Security alerts test email', 'unclutter-admin'), implode("\n", $lines), true);
        wp_send_json_success(['sent' => $sent, 'recipients' => $to]);
    }

    // ============================================================
    // CICLO DE VIDA (chamados pelo arquivo principal / uninstall.php)
    // ============================================================

    /** Desativação: para o cron e tira o bloco do .htaccess (volta sozinho ao reativar). */
    public static function deactivate() {
        try {
            if (function_exists('wp_clear_scheduled_hook')) {
                wp_clear_scheduled_hook(self::CRON_HOOK);
            }
            self::remove_uploads_htaccess_block();
            if (function_exists('delete_transient')) {
                delete_transient(self::T_HTACCESS_SYNC);
            }
        } catch (\Throwable $e) {
            // Desativar nunca pode falhar por causa deste módulo.
        }
    }

    /**
     * Limpeza completa. Seguro para o uninstall.php (plugin não carregado): basta
     * incluir este arquivo e chamar WPAT_Security::uninstall_cleanup().
     */
    public static function uninstall_cleanup() {
        self::deactivate();
        delete_option(self::OPTION);
        delete_option(self::LOCKOUTS_OPTION);
        delete_option(self::INTEGRITY_OPTION);
        if (function_exists('delete_metadata')) {
            delete_metadata('user', 0, self::LOGIN_IPS_META, '', true);
            delete_metadata('user', 0, self::BREACHED_META, '', true);
        }
        foreach ([self::T_HIBP_DOWN, self::T_ALERT_COUNT, self::T_LOCK_ALERTS, self::T_INTEGRITY_LOCK] as $transient) {
            delete_transient($transient);
        }
        // Os dinâmicos (wpat_sec_fail_*, wpat_sec_hibp_*) caem na varredura
        // _transient_wpat_% do uninstall.php; com cache de objetos, expiram sozinhos.
    }
}
