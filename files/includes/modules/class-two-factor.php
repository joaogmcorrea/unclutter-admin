<?php
/**
 * Módulo Two Factor — autenticação em dois fatores (TOTP + códigos de recuperação).
 *
 * Visão geral (o "porquê" das escolhas não óbvias fica nos comentários de cada bloco):
 * - TOTP do RFC 6238 (SHA-1, 6 dígitos, 30 s) — o formato que todo app autenticador
 *   entende. Aceita ±1 passo (relógio do celular adiantado/atrasado) e recusa reusar o
 *   último passo aceito (um código interceptado não serve uma segunda vez).
 * - O segredo fica CRIPTOGRAFADO no user meta com chave derivada do wp_salt('auth'):
 *   um vazamento só do banco não revela os segredos; banco + wp-config.php, sim.
 * - Login em duas etapas: o WordPress valida usuário+senha e dispara wp_login já com
 *   os cookies emitidos; aqui (prioridade bem baixa, antes de qualquer outro wp_login)
 *   os cookies são revogados e a página de código é exibida. Só depois do código certo
 *   o cookie é emitido de novo e o wp_login é re-disparado (com guarda) para os outros
 *   módulos (Logs, Segurança) registrarem o login de verdade.
 * - Fail CLOSED para quem tem 2FA ativo (qualquer erro = não entra), mas nunca derruba
 *   o login de quem não tem 2FA.
 * - Desligamento de emergência: define('WPAT_DISABLE_2FA', true); no wp-config.php.
 *
 * Wiring: os hooks de login são registrados no construtor e este módulo é instanciado
 * ANTES do WPAT_Utilities no WPAT_Core::load_modules(), por garantia. A "URL de login
 * customizada" carrega o wp-login.php no wp_loaded (depois de todos os módulos); se o
 * login voltasse a ser servido mais cedo, módulos criados depois do Utilities perderiam
 * os hooks nessa requisição — e o 2FA seria pulado.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPAT_Two_Factor {

    const OPTION       = 'wpat_2fa';
    const NONCE_ACTION = 'wpat_2fa';
    const LOGIN_ACTION = 'wpat_2fa'; // wp-login.php?action=wpat_2fa → hook login_form_wpat_2fa

    // User meta (prefixo _wpat_2fa_ → uninstall apaga por LIKE).
    const META_SECRET    = '_wpat_2fa_secret';      // segredo criptografado (s1:/o1: + base64)
    const META_ENABLED   = '_wpat_2fa_enabled';     // '1' quando ativo (ausente = inativo)
    const META_LAST_STEP = '_wpat_2fa_last_step';   // último passo TOTP aceito (anti-replay)
    const META_RECOVERY  = '_wpat_2fa_recovery';    // UMA LINHA POR CÓDIGO (hash) — ver consume_recovery_code()
    const META_ENROLLED  = '_wpat_2fa_enrolled_at'; // timestamp da ativação
    const META_GRACE     = '_wpat_2fa_grace_started'; // início do prazo de adaptação (funções obrigatórias)
    const META_DEVICES   = '_wpat_2fa_devices';     // dispositivos lembrados [{id, hash, created, expires, label}]

    const TOTP_DIGITS   = 6;
    const TOTP_PERIOD   = 30;
    const TOTP_WINDOW   = 1;
    const SECRET_BYTES  = 20; // 160 bits (tamanho do bloco do SHA-1, recomendado pelo RFC 4226)

    const RECOVERY_COUNT = 10;
    // Sem 0/o, 1/l/i: nada que se confunda ao copiar de um papel.
    const RECOVERY_ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';
    const RECOVERY_LENGTH   = 10; // exibido como xxxx-xxxx-xx (~49 bits)

    const LOGIN_TTL         = 300;  // etapa do código: 5 min
    const ENROLL_TTL        = 900;  // configuração forçada no login: 15 min (dá tempo de instalar o app)
    const PENDING_TTL       = 900;  // configuração pelo perfil
    const MAX_TRIES         = 5;    // por token de login / configuração pendente
    const VERIFY_FAIL_LIMIT = 5;    // desativar/reconfigurar pelo perfil: tentativas por janela
    const VERIFY_FAIL_TTL   = 900;
    // Etapa do código no login: o limite por token zera a cada novo login com a senha,
    // então quem tem a senha poderia testar 5 códigos por login para sempre.
    const LOGIN_FAIL_LIMIT  = 10;   // falhas por usuário somando todos os logins
    const LOGIN_FAIL_TTL    = 900;  // trava de 15 min (renovada a cada falha)
    const MAX_DEVICES       = 20;
    const LOCK_PREFIX       = 'wpat_2fa_lock_'; // trava atômica no wp_options (uninstall apaga por LIKE)
    const LOCK_TTL          = 30;
    const DAY               = 86400; // literal: DAY_IN_SECONDS não existe no harness

    // A URI otpauth precisa caber no QR versão 10-M (213 bytes). Com 40 + 40 bytes
    // codificados o pior caso fica em 203.
    const ISSUER_MAX_BYTES  = 40;
    const ACCOUNT_MAX_BYTES = 40;

    // Antes de qualquer outro callback de wp_login (Logs, Segurança, plugins de terceiros):
    // na primeira etapa o login ainda NÃO aconteceu.
    const LOGIN_HOOK_PRIORITY = -100000;

    const FIELD_TOKEN    = 'wpat_2fa_token';
    const FIELD_CODE     = 'wpat_2fa_code';
    const FIELD_STEP     = 'wpat_2fa_step';
    const FIELD_REMEMBER = 'wpat_2fa_remember_device';

    private static $settings_cache = null;
    /** Guarda: wp_login re-disparado por nós depois do código certo não volta a pedir código. */
    private static $completing = false;
    /** Autenticação desta requisição veio de senha de aplicativo (liberada no XML-RPC). */
    private static $app_password_auth = false;
    /** Token de sessão criado pelo wp_signon (destruído junto com o cookie na 1ª etapa). */
    private static $session_token = '';
    private static $gcm_available = null;

    // ============================================================
    // BOOT
    // ============================================================

    public function __construct() {
        // Configurações + perfil + coluna: sempre (mostram "desligado" quando for o caso).
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets'], 20);
        add_action('show_user_profile', [$this, 'render_profile_section']);
        add_action('edit_user_profile', [$this, 'render_profile_section']);
        add_filter('manage_users_columns', [$this, 'users_column']);
        add_filter('manage_users_custom_column', [$this, 'users_column_value'], 10, 3);

        add_action('wp_ajax_wpat_2fa_save_settings',    [$this, 'ajax_save_settings']);
        add_action('wp_ajax_wpat_2fa_begin_enroll',     [$this, 'ajax_begin_enroll']);
        add_action('wp_ajax_wpat_2fa_confirm_enroll',   [$this, 'ajax_confirm_enroll']);
        add_action('wp_ajax_wpat_2fa_disable',          [$this, 'ajax_disable']);
        add_action('wp_ajax_wpat_2fa_regenerate_codes', [$this, 'ajax_regenerate_codes']);
        add_action('wp_ajax_wpat_2fa_forget_devices',   [$this, 'ajax_forget_devices']);
        add_action('wp_ajax_wpat_2fa_admin_reset',      [$this, 'ajax_admin_reset']);

        // Registrado sempre: um formulário de código antigo, postado depois de o módulo ser
        // desligado, cai aqui e volta para o login (em vez de virar a tela de login com
        // action desconhecida).
        add_action('login_form_' . self::LOGIN_ACTION, [$this, 'handle_login_step']);

        // Trocar a senha (perfil ou "esqueci a senha") esquece os dispositivos lembrados.
        add_action('profile_update', [$this, 'on_profile_update'], 10, 2);
        add_action('after_password_reset', [$this, 'on_password_reset'], 10, 1);

        if (!self::is_enforcing()) {
            return;
        }

        add_action('wp_login', [$this, 'on_wp_login'], self::LOGIN_HOOK_PRIORITY, 2);
        add_action('set_logged_in_cookie', [$this, 'capture_session_token'], 10, 6);
        add_filter('authenticate', [$this, 'xmlrpc_guard'], 100, 3);
        add_action('application_password_did_authenticate', [$this, 'flag_app_password'], 10, 0);
        add_filter('shake_error_codes', [$this, 'shake_error_codes']);

        // Aviso do prazo: registrado no admin_init DEPOIS da prioridade 999, porque o
        // "Ocultar Admin Notices" (Utilities) faz remove_all_actions('admin_notices') ali.
        add_action('admin_init', [$this, 'register_admin_notice'], PHP_INT_MAX);
        add_action('admin_init', [$this, 'maybe_force_enrollment_redirect'], 1);
    }

    // ============================================================
    // CONFIGURAÇÕES
    // ============================================================

    public static function get_defaults() {
        return [
            'enabled'              => true,
            'required_roles'       => [],
            // "Todos": 2FA obrigatório para qualquer usuário, inclusive de funções criadas
            // depois. required_roles continua com as funções de hoje (espelho/fallback).
            'required_all'         => false,
            'grace_days'           => 7,
            'remember_device_days' => 30,
            'xmlrpc_policy'        => 'block_password',
            // Interno (não editável): quando cada função passou a ser obrigatória. Serve
            // para reiniciar o prazo de quem já tinha um prazo antigo, de uma vez anterior
            // em que a função foi obrigatória e deixou de ser.
            'required_since'       => [],
            // Interno: quando "Todos" foi ligado (prazo de quem não tinha função obrigatória).
            'required_all_since'   => 0,
        ];
    }

    public static function xmlrpc_policies() {
        return [
            'block_password' => __('Recusar login por senha para quem tem 2FA (recomendado)', 'unclutter-admin'),
            'allow'          => __('Permitir login por senha (o XML-RPC ignora o 2FA)', 'unclutter-admin'),
        ];
    }

    /**
     * @param mixed      $input
     * @param array|null $current        configurações atuais (chave ausente no input mantém o valor)
     * @param bool       $validate_roles confere se as funções existem — só no save: no
     *                                   caminho de leitura (construtor, plugins_loaded) o
     *                                   wp_roles() instanciaria o WP_Roles antes do core.
     * @return array
     */
    public static function sanitize_settings($input, $current = null, $validate_roles = false) {
        $defaults = self::get_defaults();
        $input    = is_array($input) ? $input : [];
        $base     = is_array($current) ? array_merge($defaults, $current) : $defaults;

        $out = [];
        $out['enabled'] = array_key_exists('enabled', $input) ? self::to_bool($input['enabled']) : self::to_bool($base['enabled']);

        $roles = array_key_exists('required_roles', $input) ? $input['required_roles'] : $base['required_roles'];
        if (is_string($roles)) {
            // O JS manda "a,b,c": array vazio não sobrevive à serialização do POST.
            $roles = $roles === '' ? [] : explode(',', $roles);
        }
        $valid_roles = $validate_roles ? self::valid_role_keys() : null;
        $clean = [];
        foreach ((array) $roles as $role) {
            $role = function_exists('sanitize_key') ? sanitize_key((string) $role) : strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $role));
            if ($role !== '' && ($valid_roles === null || in_array($role, $valid_roles, true)) && !in_array($role, $clean, true)) {
                $clean[] = $role;
            }
        }
        $out['required_roles'] = $clean;

        $out['required_all'] = array_key_exists('required_all', $input) ? self::to_bool($input['required_all']) : self::to_bool($base['required_all']);

        $out['grace_days'] = self::clamp_int(array_key_exists('grace_days', $input) ? $input['grace_days'] : $base['grace_days'], 0, 90, 7);
        $out['remember_device_days'] = self::clamp_int(array_key_exists('remember_device_days', $input) ? $input['remember_device_days'] : $base['remember_device_days'], 0, 90, 30);

        $policy = array_key_exists('xmlrpc_policy', $input) ? (string) $input['xmlrpc_policy'] : (string) $base['xmlrpc_policy'];
        // Só as chaves — sem __(): get_settings() roda no construtor (plugins_loaded),
        // antes do init, e traduzir ali dispara o aviso "translation loading too early".
        $out['xmlrpc_policy'] = in_array($policy, ['block_password', 'allow'], true) ? $policy : 'block_password';

        // required_since: mantém a data das funções que continuam obrigatórias, data
        // "agora" para as novas e descarta as removidas (se voltarem, o prazo recomeça).
        $since_old = is_array($base['required_since']) ? $base['required_since'] : [];
        $since = [];
        foreach ($clean as $role) {
            $since[$role] = isset($since_old[$role]) ? max(0, (int) $since_old[$role]) : time();
        }
        $out['required_since'] = $since;

        // required_all_since: mantém enquanto "Todos" continua ligado; "agora" ao ligar.
        $all_since_old = max(0, (int) $base['required_all_since']);
        $out['required_all_since'] = $out['required_all'] ? (($base['required_all'] && $all_since_old > 0) ? $all_since_old : time()) : 0;

        return $out;
    }

    /** null = não dá para validar (harness/sem WP); senão, as chaves das funções existentes. */
    private static function valid_role_keys() {
        if (!function_exists('wp_roles')) {
            return null;
        }
        return array_keys(wp_roles()->get_names());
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
        return max($min, min($max, (int) round((float) $value)));
    }

    public static function get_settings() {
        if (self::$settings_cache === null) {
            $stored = function_exists('get_option') ? get_option(self::OPTION, []) : [];
            $stored = is_array($stored) ? $stored : [];
            // Option ainda não gravada = defaults. Gravada: passa pelo sanitize (pode ter
            // sido editada à mão), mas sem recalcular datas de required_since.
            $settings = self::sanitize_settings([], $stored);
            if (isset($stored['required_since']) && is_array($stored['required_since'])) {
                foreach ($settings['required_roles'] as $role) {
                    $settings['required_since'][$role] = isset($stored['required_since'][$role]) ? (int) $stored['required_since'][$role] : 0;
                }
            } else {
                $settings['required_since'] = array_fill_keys($settings['required_roles'], 0);
            }
            // Mesma regra: na leitura, a data gravada (sem inventar "agora").
            $settings['required_all_since'] = $settings['required_all'] ? max(0, (int) ($stored['required_all_since'] ?? 0)) : 0;
            self::$settings_cache = $settings;
        }
        return self::$settings_cache;
    }

    /** Settings sem o campo interno (o que vai para o JS). */
    public static function public_settings(?array $settings = null) {
        $settings = $settings ?: self::get_settings();
        unset($settings['required_since'], $settings['required_all_since']);
        return $settings;
    }

    public static function is_emergency_disabled() {
        return defined('WPAT_DISABLE_2FA') && WPAT_DISABLE_2FA;
    }

    /** O módulo está valendo? (ligado, sem constante de emergência e com criptografia disponível) */
    public static function is_enforcing() {
        if (self::is_emergency_disabled() || !self::crypto_available()) {
            return false;
        }
        $settings = self::get_settings();
        return !empty($settings['enabled']);
    }

    // ============================================================
    // TOTP (RFC 6238) / HOTP (RFC 4226) / Base32 (RFC 4648)
    // ============================================================

    public static function generate_secret() {
        return random_bytes(self::SECRET_BYTES);
    }

    /** Base32 sem padding (apps autenticadores aceitam e a URI fica menor). */
    public static function base32_encode($binary) {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $binary = (string) $binary;
        $out = '';
        $buffer = 0;
        $bits = 0;
        $len = strlen($binary);
        for ($i = 0; $i < $len; $i++) {
            $buffer = (($buffer << 8) | ord($binary[$i])) & 0xFFFF;
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out .= $alphabet[($buffer >> $bits) & 0x1F];
            }
        }
        if ($bits > 0) {
            $out .= $alphabet[($buffer << (5 - $bits)) & 0x1F];
        }
        return $out;
    }

    /** @return string|false binário, ou false se tiver caractere inválido */
    public static function base32_decode($text) {
        $text = strtoupper(preg_replace('/[\s=\-]+/', '', (string) $text));
        if ($text === '' || !preg_match('/^[A-Z2-7]+$/', $text)) {
            return false;
        }
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $out = '';
        $buffer = 0;
        $bits = 0;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $buffer = (($buffer << 5) | strpos($alphabet, $text[$i])) & 0xFFFF;
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buffer >> $bits) & 0xFF);
            }
        }
        return $out;
    }

    /** "ABCD EFGH ..." — mais fácil de digitar no app. */
    public static function format_secret_for_display($base32) {
        return trim(chunk_split((string) $base32, 4, ' '));
    }

    /**
     * HOTP (RFC 4226). Contador de 64 bits big-endian; em PHP 32 bits a metade alta
     * é 0 (só passa a importar depois do ano 10^11).
     */
    public static function hotp($secret, $counter, $digits = self::TOTP_DIGITS) {
        $counter = (int) $counter;
        $high = PHP_INT_SIZE >= 8 ? (($counter >> 32) & 0xFFFFFFFF) : 0;
        $low  = $counter & 0xFFFFFFFF;
        $hash = hash_hmac('sha1', pack('N2', $high, $low), (string) $secret, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);
        $mod = (int) pow(10, $digits);
        return str_pad((string) ($value % $mod), $digits, '0', STR_PAD_LEFT);
    }

    public static function time_step($timestamp = null) {
        $timestamp = $timestamp === null ? time() : (int) $timestamp;
        return intdiv($timestamp, self::TOTP_PERIOD);
    }

    public static function totp_at($secret, $timestamp, $digits = self::TOTP_DIGITS) {
        return self::hotp($secret, self::time_step($timestamp), $digits);
    }

    /**
     * Confere um código TOTP na janela ±1 e só aceita passo MAIOR que o último aceito.
     * Calcula os 3 candidatos sempre (sem sair cedo) e compara com hash_equals.
     *
     * @return int|false passo aceito
     */
    public static function verify_totp($secret, $code, $last_step = 0, $timestamp = null) {
        $code = (string) $code;
        if (!is_string($secret) || $secret === '' || !preg_match('/^\d{' . self::TOTP_DIGITS . '}$/', $code)) {
            return false;
        }
        $current = self::time_step($timestamp);
        $match = false;
        for ($offset = -self::TOTP_WINDOW; $offset <= self::TOTP_WINDOW; $offset++) {
            $step = $current + $offset;
            $expected = self::hotp($secret, $step);
            if (hash_equals($expected, $code) && $step > (int) $last_step) {
                $match = $step;
            }
        }
        return $match;
    }

    // ============================================================
    // CÓDIGOS DE RECUPERAÇÃO
    // ============================================================

    /**
     * 'totp' (6 dígitos), 'recovery' (10 caracteres do alfabeto, hífens/espaços
     * ignorados) ou '' — o campo do login aceita os dois.
     */
    public static function classify_code($input) {
        $compact = self::compact_code($input);
        if (preg_match('/^\d{' . self::TOTP_DIGITS . '}$/', $compact)) {
            return 'totp';
        }
        if (strlen($compact) === self::RECOVERY_LENGTH && strspn($compact, self::RECOVERY_ALPHABET) === self::RECOVERY_LENGTH) {
            return 'recovery';
        }
        return '';
    }

    /** Remove espaços/hífens e põe em minúsculas ("123 456", "abcd-efgh-jk"). */
    public static function compact_code($input) {
        return strtolower(preg_replace('/[\s\-]+/', '', (string) $input));
    }

    public static function normalize_recovery_code($input) {
        $compact = self::compact_code($input);
        return self::classify_code($compact) === 'recovery' ? $compact : '';
    }

    public static function format_recovery_code($compact) {
        return substr($compact, 0, 4) . '-' . substr($compact, 4, 4) . '-' . substr($compact, 8);
    }

    /** @return string[] códigos compactos (sem hífen), únicos */
    public static function generate_recovery_codes($count = self::RECOVERY_COUNT) {
        $alphabet = self::RECOVERY_ALPHABET;
        $max = strlen($alphabet) - 1;
        $codes = [];
        while (count($codes) < $count) {
            $code = '';
            for ($i = 0; $i < self::RECOVERY_LENGTH; $i++) {
                $code .= $alphabet[random_int(0, $max)];
            }
            $codes[$code] = true;
        }
        return array_keys($codes);
    }

    /**
     * Gera 10 códigos novos (invalida os antigos) e devolve os códigos formatados — a
     * ÚNICA vez em que existem em texto puro.
     *
     * Por que wp_hash_password (e não HMAC com salt): os códigos são a rota de resgate
     * quando o segredo TOTP fica ilegível — o que acontece se as chaves do wp-config.php
     * forem trocadas (procedimento comum depois de uma invasão). Um HMAC chaveado com o
     * wp_salt morreria junto com o segredo e trancaria todo mundo; o hash de senha do
     * WordPress não depende do salt e ainda é lento contra força bruta se o banco vazar.
     * O custo (≈10 verificações lentas) só é pago quando o texto TEM formato de código
     * de recuperação, e a tela do código já limita as tentativas.
     */
    public static function replace_recovery_codes($user_id) {
        $user_id = (int) $user_id;
        delete_user_meta($user_id, self::META_RECOVERY);
        $formatted = [];
        foreach (self::generate_recovery_codes() as $code) {
            add_user_meta($user_id, self::META_RECOVERY, wp_hash_password($code));
            $formatted[] = self::format_recovery_code($code);
        }
        return $formatted;
    }

    public static function count_recovery_codes($user_id) {
        $rows = get_user_meta((int) $user_id, self::META_RECOVERY, false);
        return is_array($rows) ? count($rows) : 0;
    }

    /**
     * Uso único ATÔMICO: cada hash é uma linha própria do usermeta, e o
     * delete_user_meta(…, $hash) só devolve true para quem de fato apagou a linha
     * (o DELETE de dois requests simultâneos afeta 1 linha num e 0 no outro).
     */
    public static function consume_recovery_code($user_id, $input) {
        $code = self::normalize_recovery_code($input);
        if ($code === '') {
            return false;
        }
        $hashes = get_user_meta((int) $user_id, self::META_RECOVERY, false);
        foreach ((array) $hashes as $hash) {
            // user_id vazio: o wp_check_password não tenta "re-hash" nem grava nada.
            if (is_string($hash) && $hash !== '' && wp_check_password($code, $hash, '')) {
                return (bool) delete_user_meta((int) $user_id, self::META_RECOVERY, $hash);
            }
        }
        return false;
    }

    // ============================================================
    // CRIPTOGRAFIA DO SEGREDO
    // ============================================================

    public static function crypto_available() {
        return function_exists('sodium_crypto_secretbox') || self::gcm_available();
    }

    private static function gcm_available() {
        if (self::$gcm_available === null) {
            self::$gcm_available = function_exists('openssl_encrypt') && function_exists('openssl_get_cipher_methods')
                && in_array('aes-256-gcm', array_map('strtolower', (array) openssl_get_cipher_methods()), true);
        }
        return self::$gcm_available;
    }

    /**
     * Chave de 32 bytes derivada do wp_salt('auth') (AUTH_KEY + AUTH_SALT do wp-config).
     * Consequências documentadas na UI: vazamento só do banco não revela os segredos;
     * banco + wp-config, sim; trocar as chaves do wp-config torna os segredos ilegíveis
     * (o usuário entra com um código de recuperação e reconfigura).
     */
    private static function crypto_key() {
        return hash_hmac('sha256', 'wpat-2fa', wp_salt('auth'), true);
    }

    /**
     * Formato: "s1:" + base64(nonce 24 + caixa) [libsodium secretbox] ou
     *          "o1:" + base64(iv 12 + tag 16 + cifrado) [AES-256-GCM].
     * O prefixo deixa decifrar qualquer um dos dois, mesmo que o servidor mude.
     *
     * @param string $prefer '' (automático), 'sodium' ou 'openssl' (testes)
     */
    public static function encrypt($plain, $prefer = '') {
        $key = self::crypto_key();
        $use_sodium = function_exists('sodium_crypto_secretbox') && $prefer !== 'openssl';
        if ($use_sodium) {
            $nonce = random_bytes(24); // SODIUM_CRYPTO_SECRETBOX_NONCEBYTES (literal: o polyfill pode não definir a constante)
            return 's1:' . base64_encode($nonce . sodium_crypto_secretbox((string) $plain, $nonce, $key));
        }
        if (self::gcm_available()) {
            $iv  = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt((string) $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'wpat-2fa', 16);
            if ($cipher === false || strlen($tag) !== 16) {
                throw new RuntimeException('Falha ao criptografar o segredo 2FA.');
            }
            return 'o1:' . base64_encode($iv . $tag . $cipher);
        }
        throw new RuntimeException('Nenhuma criptografia disponível (libsodium ou OpenSSL AES-256-GCM).');
    }

    /** @return string|false */
    public static function decrypt($payload) {
        if (!is_string($payload) || strlen($payload) < 8) {
            return false;
        }
        $scheme = substr($payload, 0, 3);
        $raw = base64_decode(substr($payload, 3), true);
        if ($raw === false) {
            return false;
        }
        try {
            $key = self::crypto_key();
            if ($scheme === 's1:') {
                if (!function_exists('sodium_crypto_secretbox_open') || strlen($raw) < 24 + 16) {
                    return false;
                }
                $plain = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), $key);
                return is_string($plain) ? $plain : false;
            }
            if ($scheme === 'o1:') {
                if (!self::gcm_available() || strlen($raw) < 12 + 16 + 1) {
                    return false;
                }
                $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'wpat-2fa');
                return is_string($plain) ? $plain : false;
            }
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    // ============================================================
    // ESTADO POR USUÁRIO
    // ============================================================

    public static function is_active($user_id) {
        // Só a flag: se o segredo sumir ou ficar ilegível, continua "ativo" (fail closed —
        // entra só com código de recuperação, ou com reset feito por um admin).
        return (string) get_user_meta((int) $user_id, self::META_ENABLED, true) === '1';
    }

    /** @return string|null segredo binário (20 bytes) ou null se ausente/ilegível */
    public static function get_secret($user_id) {
        $payload = get_user_meta((int) $user_id, self::META_SECRET, true);
        if (!is_string($payload) || $payload === '') {
            return null;
        }
        $plain = self::decrypt($payload);
        return (is_string($plain) && strlen($plain) === self::SECRET_BYTES) ? $plain : null;
    }

    /**
     * Confere o código TOTP e avança o "último passo" com compare-and-swap: o
     * update_user_meta com prev_value vira UPDATE … WHERE meta_value = <anterior> e só
     * um de dois requests simultâneos com o mesmo código consegue gravar.
     */
    public static function consume_totp($user_id, $code) {
        $user_id = (int) $user_id;
        $secret = self::get_secret($user_id);
        if ($secret === null) {
            return false;
        }
        $last_raw = get_user_meta($user_id, self::META_LAST_STEP, true);
        $last = (int) $last_raw;
        $step = self::verify_totp($secret, $code, $last);
        if ($step === false) {
            return false;
        }
        if ($last > 0) {
            return (bool) update_user_meta($user_id, self::META_LAST_STEP, (string) $step, (string) $last_raw);
        }
        return (bool) update_user_meta($user_id, self::META_LAST_STEP, (string) $step);
    }

    /**
     * Ativa (ou reconfigura) com um segredo já confirmado pelo usuário. Ordem: segredo
     * primeiro, flag por último — uma falha no meio deixa o usuário inativo, não
     * "ativo sem segredo".
     *
     * @return string[] códigos de recuperação formatados (mostrar UMA vez)
     */
    public static function activate($user_id, $secret, $confirmed_step) {
        $user_id = (int) $user_id;
        update_user_meta($user_id, self::META_SECRET, self::encrypt($secret));
        // O código usado na confirmação não pode ser reaproveitado no próximo login.
        update_user_meta($user_id, self::META_LAST_STEP, (string) max(1, (int) $confirmed_step));
        update_user_meta($user_id, self::META_ENROLLED, time());
        delete_user_meta($user_id, self::META_DEVICES);
        $codes = self::replace_recovery_codes($user_id);
        update_user_meta($user_id, self::META_ENABLED, '1');
        return $codes;
    }

    /** Desativa e apaga tudo do usuário, menos o início do prazo (reset ≠ prazo novo). */
    public static function wipe_user($user_id) {
        $user_id = (int) $user_id;
        foreach ([self::META_ENABLED, self::META_SECRET, self::META_LAST_STEP, self::META_RECOVERY, self::META_ENROLLED, self::META_DEVICES] as $key) {
            delete_user_meta($user_id, $key);
        }
        if (function_exists('delete_transient')) {
            delete_transient(self::pending_key($user_id));
        }
    }

    public static function is_required_for($user) {
        if (!($user instanceof WP_User) || !$user->ID) {
            return false;
        }
        $settings = self::get_settings();
        if (!empty($settings['required_all'])) {
            return true;
        }
        if (empty($settings['required_roles'])) {
            return false;
        }
        return (bool) array_intersect((array) $user->roles, $settings['required_roles']);
    }

    /** Desde quando ALGUMA função obrigatória do usuário é obrigatória (a mais antiga). */
    private static function requirement_since(WP_User $user) {
        $settings = self::get_settings();
        $since = null;
        foreach (array_intersect((array) $user->roles, $settings['required_roles']) as $role) {
            $ts = isset($settings['required_since'][$role]) ? (int) $settings['required_since'][$role] : 0;
            $since = $since === null ? $ts : min($since, $ts);
        }
        if (!empty($settings['required_all'])) {
            $ts = (int) $settings['required_all_since'];
            $since = $since === null ? $ts : min($since, $ts);
        }
        return (int) $since;
    }

    /**
     * Estado do prazo de adaptação. O prazo começa no primeiro login (ou primeira tela
     * do painel — sessões longas com "Lembrar-me" nunca passariam pelo login) depois que
     * a função ficou obrigatória.
     *
     * @param bool $start true = começa a contar agora se ainda não começou
     */
    public static function grace_state(WP_User $user, $start = false) {
        $settings = self::get_settings();
        $state = ['required' => false, 'started' => 0, 'deadline' => 0, 'expired' => false, 'days_left' => (int) $settings['grace_days']];
        if (!self::is_required_for($user)) {
            return $state;
        }
        $state['required'] = true;
        $started = (int) get_user_meta($user->ID, self::META_GRACE, true);
        if ($started <= 0 || $started < self::requirement_since($user)) {
            if (!$start) {
                return $state;
            }
            $started = time();
            update_user_meta($user->ID, self::META_GRACE, $started);
        }
        $deadline = $started + (int) $settings['grace_days'] * self::DAY;
        $state['started']   = $started;
        $state['deadline']  = $deadline;
        $state['expired']   = time() >= $deadline;
        $state['days_left'] = max(0, (int) ceil(($deadline - time()) / self::DAY));
        return $state;
    }

    /** 'verify' (pedir código), 'enroll' (configurar à força) ou 'none'. */
    private static function login_requirement(WP_User $user) {
        if (self::is_active($user->ID)) {
            return 'verify';
        }
        if (!self::is_required_for($user)) {
            return 'none';
        }
        $grace = self::grace_state($user, true);
        return $grace['expired'] ? 'enroll' : 'none';
    }

    // ============================================================
    // IP / SEGURANÇA / LOG (contratos com os outros módulos)
    // ============================================================

    public static function client_ip() {
        if (class_exists('WPAT_Security') && method_exists('WPAT_Security', 'get_client_ip')) {
            try {
                $ip = (string) WPAT_Security::get_client_ip();
                if ($ip !== '') {
                    return $ip;
                }
            } catch (\Throwable $e) {
                // cai no REMOTE_ADDR
            }
        }
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
    }

    private static function ip_locked($ip) {
        if ($ip === '' || !class_exists('WPAT_Security') || !method_exists('WPAT_Security', 'is_ip_locked')) {
            return false;
        }
        try {
            return (bool) WPAT_Security::is_ip_locked($ip);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function log($action, $message, array $context = [], $level = 'info', $user_id = 0) {
        if (!class_exists('WPAT_System_Logs')) {
            return;
        }
        try {
            WPAT_System_Logs::log('activity', $action, $message, $context, $level, 'user', (int) $user_id);
        } catch (\Throwable $e) {
            // log nunca derruba o fluxo de login
        }
    }

    /**
     * Código errado ao PROVAR um 2FA existente (login, desativar, reconfigurar). Erro de
     * digitação ao confirmar um segredo NOVO não conta — não é sinal de ataque.
     */
    private static function report_failure(WP_User $user, $ip, $kind, $where) {
        do_action('wpat_2fa_failed', $user->user_login, $ip);
        $labels = ['login' => 'no login', 'disable' => 'ao desativar', 'reconfigure' => 'ao reconfigurar', 'regenerate' => 'ao gerar novos códigos'];
        self::log(
            '2fa_failed',
            sprintf('Código de verificação inválido para %s (%s)', $user->user_login, $labels[$where] ?? $where),
            ['kind' => $kind ?: 'invalido', 'where' => $where, 'ip' => $ip],
            'warning',
            $user->ID
        );
    }

    // ============================================================
    // LOGIN — 1ª ETAPA (wp_login)
    // ============================================================

    public function capture_session_token($cookie, $expire = 0, $expiration = 0, $user_id = 0, $scheme = '', $token = '') {
        self::$session_token = is_string($token) ? $token : '';
    }

    /** Contextos em que não há tela para mostrar e o 2FA não se aplica por definição. */
    private static function is_trusted_context() {
        return (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) // coberto pelo filtro authenticate
            || (defined('WP_CLI') && WP_CLI)
            || (function_exists('wp_doing_cron') && wp_doing_cron());
    }

    /** Requisições que não podem receber uma página HTML de código. */
    private static function is_non_html_request() {
        return (function_exists('wp_doing_ajax') && wp_doing_ajax())
            || (defined('REST_REQUEST') && REST_REQUEST)
            || (function_exists('wp_is_json_request') && wp_is_json_request());
    }

    /** Revoga o login que o wp_signon acabou de fazer (cookie + sessão no banco). */
    private static function abort_login(WP_User $user) {
        wp_clear_auth_cookie();
        if (self::$session_token !== '' && class_exists('WP_Session_Tokens')) {
            WP_Session_Tokens::get_instance($user->ID)->destroy(self::$session_token);
        }
        self::$session_token = '';
        wp_set_current_user(0);
    }

    public function on_wp_login($user_login, $user = null) {
        if (self::$completing || !self::is_enforcing() || self::is_trusted_context()) {
            return;
        }
        if (!($user instanceof WP_User)) {
            $user = get_user_by('login', (string) $user_login);
            if (!$user) {
                return;
            }
        }

        $has_2fa = false;
        $aborted = false;
        try {
            $has_2fa = self::is_active($user->ID);
            $need = self::login_requirement($user);
            if ($need === 'none') {
                return;
            }
            if ($need === 'verify' && self::device_is_remembered($user)) {
                return;
            }

            $ip = self::client_ip();
            if (self::is_non_html_request()) {
                self::abort_login($user);
                $aborted = true;
                wp_die(
                    esc_html__('Esta conta usa autenticação em dois fatores. Entre pela página de login do site.', 'unclutter-admin'),
                    esc_html__('Verificação em duas etapas', 'unclutter-admin'),
                    ['response' => 403]
                );
            }

            $context = self::capture_login_context();

            if ($need === 'enroll') {
                // Tudo preparado ANTES de revogar o cookie: se algo falhar aqui, o usuário
                // (que ainda não tem 2FA) entra normalmente em vez de ficar trancado.
                $secret = self::generate_secret();
                $token = self::create_login_token($user, $ip, 'enroll', $context, self::encrypt($secret));
                self::abort_login($user);
                $aborted = true;
                if (self::ip_locked($ip)) {
                    self::render_message_page(self::locked_error(), $context, 403);
                }
                self::log('2fa_enrollment_forced', sprintf('Configuração de 2FA exigida no login de %s (prazo esgotado)', $user->user_login), [], 'notice', $user->ID);
                self::render_enroll_page($user, $token, $secret, $context, null);
            }

            self::abort_login($user);
            $aborted = true;
            if (self::ip_locked($ip)) {
                self::render_message_page(self::locked_error(), $context, 403);
            }
            $token = self::create_login_token($user, $ip, 'verify', $context);
            self::render_verify_page($user, $token, $context, null);
        } catch (\Throwable $e) {
            if ($has_2fa || $aborted) {
                // Fail closed: quem tem 2FA não entra sem o código, aconteça o que acontecer.
                if (!$aborted) {
                    self::abort_login($user);
                }
                wp_die(
                    esc_html__('Não foi possível concluir a verificação em duas etapas. Tente entrar novamente.', 'unclutter-admin'),
                    esc_html__('Verificação em duas etapas', 'unclutter-admin'),
                    ['response' => 500, 'back_link' => true]
                );
            }
            // Sem 2FA ativo: o login segue (nunca derruba quem não usa 2FA).
            self::log('2fa_error', 'Erro no 2FA durante o login (login liberado): ' . $e->getMessage(), [], 'error', $user->ID);
        }
    }

    /** Dados do formulário de login que precisam sobreviver à etapa do código. */
    private static function capture_login_context() {
        $redirect = '';
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- roda durante a autenticação do formulário de login do core (que não usa nonce); redirect_to só é seguido via wp_safe_redirect() ao concluir o login.
        if (isset($_REQUEST['redirect_to']) && is_string($_REQUEST['redirect_to'])) {
            $redirect = wp_unslash($_REQUEST['redirect_to']);
        } elseif (isset($_REQUEST['redirect']) && is_string($_REQUEST['redirect'])) {
            // Formulários de login do front (ex.: WooCommerce) usam "redirect".
            $redirect = wp_unslash($_REQUEST['redirect']);
        }
        return [
            // wp_sanitize_redirect: limpa a URL e mantém caminhos relativos (/minha-conta/).
            'redirect_to' => wp_sanitize_redirect(substr(trim((string) $redirect), 0, 2048)),
            'remember'    => !empty($_POST['rememberme']),
            'interim'     => isset($_REQUEST['interim-login']),
        ];
        // phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    }

    /**
     * Token aleatório de 256 bits que vai num campo oculto (não em cookie). No servidor
     * fica só o hash dele como chave do transient, preso ao usuário e ao IP.
     * redirect_to/rememberme ficam no transient — o POST da etapa do código não pode
     * trocá-los.
     */
    private static function create_login_token(WP_User $user, $ip, $mode, array $context, $pending = '') {
        $token = bin2hex(random_bytes(32));
        $ttl = $mode === 'verify' ? self::LOGIN_TTL : self::ENROLL_TTL;
        $data = [
            'uid'         => (int) $user->ID,
            'ip'          => hash('sha256', (string) $ip),
            'mode'        => $mode,
            'tries'       => 0,
            'expires'     => time() + $ttl,
            'redirect_to' => $context['redirect_to'],
            'remember'    => (bool) $context['remember'],
            'interim'     => (bool) $context['interim'],
            'pending'     => (string) $pending,
        ];
        set_transient(self::token_key($token), $data, $ttl);
        return $token;
    }

    private static function token_key($token) {
        return 'wpat_2fa_lt_' . substr(hash('sha256', (string) $token), 0, 40);
    }

    /** Regrava mantendo o vencimento ORIGINAL (o set_transient reiniciaria o relógio). */
    private static function save_token($token, array $data) {
        $ttl = (int) $data['expires'] - time();
        if ($ttl <= 0) {
            delete_transient(self::token_key($token));
            return false;
        }
        set_transient(self::token_key($token), $data, $ttl);
        return true;
    }

    /**
     * Trava atômica por chave (INSERT IGNORE no wp_options — mesmo padrão do single-use
     * dos Snippets e do WP_Upgrader::create_lock). Sem ela, N POSTs simultâneos com o
     * mesmo token liam "tries = 0" ao mesmo tempo e o limite de 5 tentativas virava N.
     * Espera até ~3 s pela trava (duplo clique) e libera no shutdown (render_* dá exit).
     * Precisa ser pega ANTES de ler o transient: o get_option guarda cache por request.
     */
    private static function acquire_lock($key) {
        global $wpdb;
        $name = self::LOCK_PREFIX . substr(hash('sha256', (string) $key), 0, 32);
        for ($attempt = 0; $attempt < 15; $attempt++) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- trava atômica via INSERT IGNORE (mesmo padrão do WP_Upgrader::create_lock); não há API do WP equivalente.
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $name,
                (string) time()
            ));
            if ($inserted) {
                register_shutdown_function(function () use ($name) {
                    global $wpdb;
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- libera a trava atômica; precisa ir direto ao banco.
                    $wpdb->delete($wpdb->options, ['option_name' => $name]);
                });
                return true;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lê a trava direto no banco de propósito: o cache de options devolveria valor velho.
            $locked_at = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name));
            if ($locked_at !== null && (time() - (int) $locked_at) >= self::LOCK_TTL) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- remove trava órfã; precisa ir direto ao banco (cache de options atrapalharia a trava).
                $wpdb->delete($wpdb->options, ['option_name' => $name]); // órfã (fatal no meio)
                continue;
            }
            usleep(200000);
        }
        return false;
    }

    // ============================================================
    // LOGIN — 2ª ETAPA (wp-login.php?action=wpat_2fa)
    // ============================================================

    public function handle_login_step() {
        nocache_headers();
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if ($method !== 'POST' || !self::is_enforcing()) {
            wp_safe_redirect(wp_login_url());
            exit;
        }

        // is_string: campo enviado como array ("token[]=") geraria "Array to string conversion".
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- este token É a proteção da etapa (256 bits, hash no transient, preso ao usuário e ao IP); formato validado pela regex ^[a-f0-9]{64}$ logo abaixo.
        $token = isset($_POST[self::FIELD_TOKEN]) && is_string($_POST[self::FIELD_TOKEN]) ? strtolower(sanitize_text_field(wp_unslash($_POST[self::FIELD_TOKEN]))) : '';
        $valid_format = preg_match('/^[a-f0-9]{64}$/', $token) === 1;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só detecta o modo interim-login do core (booleano); o token de uso único é a proteção desta etapa.
        $empty_context = ['redirect_to' => '', 'remember' => false, 'interim' => isset($_REQUEST['interim-login'])];
        if ($valid_format && !self::acquire_lock('lt|' . $token)) {
            self::render_message_page(new WP_Error('wpat_2fa_busy', __('Outra verificação desta sessão está em andamento. Aguarde alguns segundos e faça login novamente.', 'unclutter-admin')), $empty_context, 429);
        }
        $data = $valid_format ? get_transient(self::token_key($token)) : false;

        if (!is_array($data) || empty($data['uid']) || (int) $data['expires'] < time()) {
            if ($token !== '') {
                delete_transient(self::token_key($token));
            }
            self::render_message_page(new WP_Error('wpat_2fa_expired', __('A verificação expirou. Faça login novamente.', 'unclutter-admin')), $empty_context);
        }
        $context = [
            'redirect_to' => (string) $data['redirect_to'],
            'remember'    => !empty($data['remember']),
            'interim'     => !empty($data['interim']),
        ];

        $user = get_userdata((int) $data['uid']);
        $ip = self::client_ip();
        if (!$user || !hash_equals((string) $data['ip'], hash('sha256', (string) $ip))) {
            delete_transient(self::token_key($token));
            self::render_message_page(new WP_Error('wpat_2fa_expired', __('A verificação expirou ou a sua conexão mudou de endereço. Faça login novamente.', 'unclutter-admin')), $context);
        }
        if (self::ip_locked($ip)) {
            self::render_message_page(self::locked_error(), $context, 403);
        }

        try {
            switch ($data['mode']) {
                case 'verify':
                    $this->process_verify($user, $token, $data, $context, $ip);
                    break;
                case 'enroll':
                    $this->process_enroll($user, $token, $data, $context);
                    break;
                case 'finish':
                    // Configuração concluída e códigos já exibidos: agora sim, entra.
                    delete_transient(self::token_key($token));
                    $this->complete_login($user, $context, false);
                    break;
            }
        } catch (\Throwable $e) {
            // Fail closed também aqui: qualquer exceção = sem cookie.
            if (function_exists('headers_sent') && !headers_sent()) {
                wp_clear_auth_cookie();
            }
            self::log('2fa_error', 'Erro no 2FA na etapa do código: ' . $e->getMessage(), [], 'error', $user->ID);
            wp_die(
                esc_html__('Não foi possível concluir a verificação em duas etapas. Tente entrar novamente.', 'unclutter-admin'),
                esc_html__('Verificação em duas etapas', 'unclutter-admin'),
                ['response' => 500, 'back_link' => true]
            );
        }
        // Modo desconhecido (transient adulterado).
        delete_transient(self::token_key($token));
        wp_safe_redirect(wp_login_url());
        exit;
    }

    private function process_verify(WP_User $user, $token, array $data, array $context, $ip) {
        if (!self::is_active($user->ID)) {
            // 2FA desativado/redefinido entre as etapas: recomeça do zero.
            delete_transient(self::token_key($token));
            self::render_message_page(new WP_Error('wpat_2fa_expired', __('A verificação expirou. Faça login novamente.', 'unclutter-admin')), $context);
        }

        // Trava por usuário, antes de testar o código: vale para qualquer token/IP. O lock
        // serializa logins paralelos da mesma conta — sem ele, K requisições simultâneas
        // leriam o mesmo contador e passariam do limite (liberado no shutdown).
        if (!self::acquire_lock('lf|' . (int) $user->ID)) {
            self::render_message_page(new WP_Error('wpat_2fa_busy', __('Outra verificação desta conta está em andamento. Tente de novo em alguns segundos.', 'unclutter-admin')), $context, 429);
        }
        $fail_key = self::login_fail_key($user->ID);
        $fails = (int) get_transient($fail_key);
        if ($fails >= self::LOGIN_FAIL_LIMIT) {
            delete_transient(self::token_key($token));
            self::render_message_page(new WP_Error('wpat_2fa_user_locked', __('Muitas tentativas com código inválido nesta conta. Aguarde 15 minutos e faça login novamente.', 'unclutter-admin')), $context, 429);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nesta etapa o token de uso único do campo oculto (256 bits, preso ao usuário e ao IP, validado em handle_login_step) faz o papel de nonce; o código (TOTP ou de recuperação) é validado por classify_code() e comparado em tempo constante.
        $input = isset($_POST[self::FIELD_CODE]) && is_string($_POST[self::FIELD_CODE]) ? trim((string) wp_unslash($_POST[self::FIELD_CODE])) : '';
        if ($input === '') {
            self::render_verify_page($user, $token, $context, new WP_Error('wpat_2fa_empty', __('Informe o código do app autenticador.', 'unclutter-admin')));
        }

        $kind = self::classify_code($input);
        $ok = false;
        if ($kind === 'totp') {
            $ok = self::consume_totp($user->ID, self::compact_code($input));
        } elseif ($kind === 'recovery') {
            $ok = self::consume_recovery_code($user->ID, $input);
        }

        if (!$ok) {
            $data['tries'] = (int) $data['tries'] + 1;
            self::report_failure($user, $ip, $kind, 'login');
            $fails++;
            set_transient($fail_key, $fails, self::LOGIN_FAIL_TTL);
            if ($fails >= self::LOGIN_FAIL_LIMIT) {
                delete_transient(self::token_key($token));
                self::on_login_fail_limit($user, $ip, $fails);
                self::render_message_page(new WP_Error('wpat_2fa_user_locked', __('Muitas tentativas com código inválido nesta conta. Aguarde 15 minutos e faça login novamente.', 'unclutter-admin')), $context, 429);
            }
            if ($data['tries'] >= self::MAX_TRIES || !self::save_token($token, $data)) {
                delete_transient(self::token_key($token));
                self::render_message_page(new WP_Error('wpat_2fa_too_many', __('Muitas tentativas com código inválido. Faça login novamente.', 'unclutter-admin')), $context, 403);
            }
            $left = self::MAX_TRIES - $data['tries'];
            $message = $kind === 'recovery'
                ? __('Código de recuperação inválido ou já usado.', 'unclutter-admin')
                : __('Código inválido. Confira se o relógio do celular está certo e use o código atual.', 'unclutter-admin');
            /* translators: %d: tentativas restantes */
            $message .= ' ' . sprintf(_n('Resta %d tentativa.', 'Restam %d tentativas.', $left, 'unclutter-admin'), $left);
            self::render_verify_page($user, $token, $context, new WP_Error('wpat_2fa_invalid', $message));
        }

        delete_transient(self::token_key($token));
        delete_transient($fail_key);
        if ($kind === 'recovery') {
            $left = self::count_recovery_codes($user->ID);
            self::log('2fa_recovery_used', sprintf('Código de recuperação usado no login de %s (restam %d)', $user->user_login, $left), ['remaining' => $left, 'ip' => $ip], 'notice', $user->ID);
        }
        $settings = self::get_settings();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nesta etapa o token de uso único do campo oculto (256 bits, preso ao usuário e ao IP, validado em handle_login_step) faz o papel de nonce; só lê se a caixa "lembrar dispositivo" foi marcada.
        $remember_device = !empty($_POST[self::FIELD_REMEMBER]) && (int) $settings['remember_device_days'] > 0;
        $this->complete_login($user, $context, $remember_device);
    }

    private static function login_fail_key($user_id) {
        return 'wpat_2fa_lf_' . (int) $user_id;
    }

    /**
     * Limite por usuário atingido: quem passou da senha errou o código muitas vezes —
     * forte sinal de senha vazada. Log + alerta para o admin trocar a senha da conta.
     */
    private static function on_login_fail_limit(WP_User $user, $ip, $fails) {
        self::log(
            '2fa_user_locked',
            sprintf('Etapa do código travada por 15 min para %s após %d códigos inválidos', $user->user_login, $fails),
            ['ip' => $ip, 'failures' => $fails],
            'warning',
            $user->ID
        );
        if (class_exists('WPAT_Security') && method_exists('WPAT_Security', 'send_alert')) {
            try {
                WPAT_Security::send_alert(
                    /* translators: %s: nome de usuário */
                    sprintf(__('2FA: muitos códigos inválidos para %s', 'unclutter-admin'), $user->user_login),
                    sprintf(
                        /* translators: 1: nome de usuário, 2: quantidade de falhas, 3: endereço do site, 4: IP */
                        __("A conta %1\$s errou o código da verificação em duas etapas %2\$d vezes em %3\$s, depois de acertar a senha. A etapa do código ficou travada por 15 minutos.\nSe não foi o próprio usuário, a senha dele provavelmente vazou: troque-a.\nÚltimo IP: %4\$s", 'unclutter-admin'),
                        $user->user_login,
                        (int) $fails,
                        home_url('/'),
                        $ip
                    )
                );
            } catch (\Throwable $e) {
                // alerta é opcional
            }
        }
    }

    private function process_enroll(WP_User $user, $token, array $data, array $context) {
        $secret = self::decrypt((string) $data['pending']);
        if (!is_string($secret) || strlen($secret) !== self::SECRET_BYTES) {
            delete_transient(self::token_key($token));
            self::render_message_page(new WP_Error('wpat_2fa_expired', __('A configuração expirou. Faça login novamente.', 'unclutter-admin')), $context);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nesta etapa o token de uso único do campo oculto (256 bits, preso ao usuário e ao IP, validado em handle_login_step) faz o papel de nonce; o código é normalizado por compact_code() e validado por classify_code().
        $code = isset($_POST[self::FIELD_CODE]) && is_string($_POST[self::FIELD_CODE]) ? self::compact_code(wp_unslash($_POST[self::FIELD_CODE])) : '';
        $step = self::classify_code($code) === 'totp' ? self::verify_totp($secret, $code, 0) : false;
        if ($step === false) {
            $data['tries'] = (int) $data['tries'] + 1;
            if ($data['tries'] >= self::MAX_TRIES || !self::save_token($token, $data)) {
                delete_transient(self::token_key($token));
                self::render_message_page(new WP_Error('wpat_2fa_too_many', __('Muitas tentativas com código inválido. Faça login novamente para recomeçar a configuração.', 'unclutter-admin')), $context, 403);
            }
            self::render_enroll_page($user, $token, $secret, $context, new WP_Error('wpat_2fa_invalid', __('Código incorreto. Confira se escaneou o QR code deste site e se o relógio do celular está certo.', 'unclutter-admin')));
        }

        $codes = self::activate($user->ID, $secret, $step);
        self::log('2fa_enabled', sprintf('2FA ativado por %s (configuração exigida no login)', $user->user_login), ['source' => 'login'], 'info', $user->ID);

        // Próximo POST deste token só conclui o login (o 2FA já está ativo e provado).
        $data['mode'] = 'finish';
        $data['pending'] = '';
        $data['tries'] = 0;
        if (!self::save_token($token, $data)) {
            self::render_message_page(new WP_Error('wpat_2fa_expired', __('2FA ativado, mas a verificação expirou. Faça login novamente usando o app autenticador.', 'unclutter-admin')), $context);
        }
        self::render_codes_page($user, $token, $codes, $context);
    }

    /** Emite o login de verdade, re-dispara o wp_login (com guarda) e redireciona. */
    private function complete_login(WP_User $user, array $context, $remember_device) {
        wp_set_auth_cookie($user->ID, !empty($context['remember']));
        wp_set_current_user($user->ID);
        if ($remember_device) {
            self::remember_device($user);
        }

        // Outros módulos (Logs: "login realizado"; Segurança: zera contadores) só ouvem o
        // login agora que ele aconteceu. A guarda impede este módulo de pedir código de novo.
        self::$completing = true;
        try {
            do_action('wp_login', $user->user_login, $user); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- ação do núcleo: o login termina aqui depois da segunda etapa, como no wp_signon().
        } finally {
            self::$completing = false;
        }

        if (!empty($context['interim'])) {
            self::render_interim_success();
        }

        wp_safe_redirect(self::resolve_redirect($user, (string) $context['redirect_to']));
        exit;
    }

    /** Mesma regra do wp-login.php (inclui o filtro login_redirect). */
    private static function resolve_redirect(WP_User $user, $requested) {
        $redirect_to = $requested !== '' ? $requested : admin_url();
        $redirect_to = apply_filters('login_redirect', $redirect_to, $requested, $user); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro do núcleo, aplicado como no wp-login.php.
        if (empty($redirect_to) || $redirect_to === 'wp-admin/' || $redirect_to === admin_url()) {
            if (is_multisite() && !get_active_blog_for_user($user->ID) && !is_super_admin($user->ID)) {
                $redirect_to = user_admin_url();
            } elseif (is_multisite() && !$user->has_cap('read')) {
                $redirect_to = get_dashboard_url($user->ID);
            } elseif (!$user->has_cap('edit_posts')) {
                $redirect_to = $user->has_cap('read') ? admin_url('profile.php') : home_url();
            }
        }
        return $redirect_to;
    }

    private static function locked_error() {
        return new WP_Error('wpat_2fa_locked', __('Muitas tentativas de acesso a partir deste endereço IP. Aguarde alguns minutos e tente novamente.', 'unclutter-admin'));
    }

    public function shake_error_codes($codes) {
        $codes = (array) $codes;
        $codes[] = 'wpat_2fa_invalid';
        $codes[] = 'wpat_2fa_empty';
        return $codes;
    }

    // ============================================================
    // DISPOSITIVOS LEMBRADOS
    // ============================================================

    private static function device_key() {
        return hash_hmac('sha256', 'wpat-2fa-device', wp_salt('auth'), true);
    }

    /** Nome por usuário (sem expor o id) — dois logins no mesmo navegador não se atropelam. */
    private static function device_cookie_name($user_id) {
        return 'wpat_2fa_rd_' . substr(hash_hmac('sha256', 'rd|' . (int) $user_id, self::device_key()), 0, 16);
    }

    private static function device_cookie_paths() {
        $paths = [defined('COOKIEPATH') ? COOKIEPATH : '/'];
        // wp-login.php fica no SITECOOKIEPATH; a URL de login customizada, no COOKIEPATH (home).
        if (defined('SITECOOKIEPATH') && SITECOOKIEPATH !== $paths[0]) {
            $paths[] = SITECOOKIEPATH;
        }
        return $paths;
    }

    private static function set_device_cookie($name, $value, $expires) {
        if (headers_sent()) {
            return;
        }
        foreach (self::device_cookie_paths() as $path) {
            setcookie($name, $value, [
                'expires'  => (int) $expires,
                'path'     => $path,
                'domain'   => defined('COOKIE_DOMAIN') ? (string) COOKIE_DOMAIN : '',
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    /**
     * Cookie "seletor.validador.vencimento.assinatura": a assinatura HMAC barra cookie
     * forjado sem consultar o banco; o hash do validador no user meta permite revogar
     * (esquecer dispositivos, desativar, reset do admin, troca de senha).
     */
    private static function remember_device(WP_User $user) {
        $settings = self::get_settings();
        $days = (int) $settings['remember_device_days'];
        if ($days <= 0) {
            return;
        }
        $selector  = bin2hex(random_bytes(8));
        $validator = bin2hex(random_bytes(32));
        $expires   = time() + $days * self::DAY;
        $key       = self::device_key();
        $signature = hash_hmac('sha256', $user->ID . '|' . $selector . '|' . $validator . '|' . $expires, $key);

        $devices = self::get_devices($user->ID, true);
        $ua = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
        $devices[] = [
            'id'      => $selector,
            'hash'    => hash_hmac('sha256', $validator, $key),
            'created' => time(),
            'expires' => $expires,
            'label'   => self::device_label($ua),
        ];
        if (count($devices) > self::MAX_DEVICES) {
            $devices = array_slice($devices, -self::MAX_DEVICES);
        }
        update_user_meta($user->ID, self::META_DEVICES, $devices);
        self::set_device_cookie(self::device_cookie_name($user->ID), $selector . '.' . $validator . '.' . $expires . '.' . $signature, $expires);
    }

    /** "Chrome · macOS" — só para a lista no perfil; nunca usado para decidir nada. */
    private static function device_label($ua) {
        $browser = __('Navegador', 'unclutter-admin');
        foreach (['Edg/' => 'Edge', 'OPR/' => 'Opera', 'Firefox/' => 'Firefox', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari'] as $needle => $name) {
            if (strpos($ua, $needle) !== false) {
                $browser = $name;
                break;
            }
        }
        $os = '';
        foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'macOS', 'Linux' => 'Linux'] as $needle => $name) {
            if (strpos($ua, $needle) !== false) {
                $os = $name;
                break;
            }
        }
        return $os !== '' ? $browser . ' · ' . $os : $browser;
    }

    /** @return array lista de dispositivos (opcionalmente sem os vencidos) */
    public static function get_devices($user_id, $prune = false) {
        $devices = get_user_meta((int) $user_id, self::META_DEVICES, true);
        $devices = is_array($devices) ? array_values(array_filter($devices, 'is_array')) : [];
        if ($prune) {
            $now = time();
            $devices = array_values(array_filter($devices, function ($d) use ($now) {
                return isset($d['expires']) && (int) $d['expires'] > $now;
            }));
        }
        return $devices;
    }

    private static function device_is_remembered(WP_User $user) {
        $settings = self::get_settings();
        $days = (int) $settings['remember_device_days'];
        if ($days <= 0) {
            return false; // desligar a opção invalida todos os dispositivos já lembrados
        }
        $name = self::device_cookie_name($user->ID);
        // is_string: cookie "nome[]=x" chega como array e o cast geraria warning antes do login.
        // Depois de sanitizado, ainda passa pela regex estrita abaixo e pela assinatura HMAC.
        $raw = isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? sanitize_text_field(wp_unslash($_COOKIE[$name])) : '';
        if (!preg_match('/^([a-f0-9]{16})\.([a-f0-9]{64})\.(\d{1,12})\.([a-f0-9]{64})$/', $raw, $m)) {
            return false;
        }
        list(, $selector, $validator, $expires, $signature) = $m;
        $now = time();
        $key = self::device_key();
        if ((int) $expires <= $now) {
            return false;
        }
        $expected = hash_hmac('sha256', $user->ID . '|' . $selector . '|' . $validator . '|' . $expires, $key);
        if (!hash_equals($expected, $signature)) {
            return false;
        }
        $validator_hash = hash_hmac('sha256', $validator, $key);
        foreach (self::get_devices($user->ID) as $device) {
            if (!isset($device['id'], $device['hash'], $device['expires'], $device['created'])) {
                continue;
            }
            if (hash_equals((string) $device['id'], $selector) && hash_equals((string) $device['hash'], $validator_hash)) {
                // Reduzir o prazo nas configurações vale também para os já lembrados.
                return (int) $device['expires'] > $now && ((int) $device['created'] + $days * self::DAY) > $now;
            }
        }
        return false;
    }

    private static function forget_devices($user_id, $clear_cookie = false) {
        delete_user_meta((int) $user_id, self::META_DEVICES);
        if ($clear_cookie) {
            self::set_device_cookie(self::device_cookie_name($user_id), '', time() - 3600);
        }
    }

    public function on_profile_update($user_id, $old_user_data = null) {
        try {
            $user = get_userdata((int) $user_id);
            if ($user && $old_user_data instanceof WP_User && $old_user_data->user_pass !== $user->user_pass) {
                self::forget_devices($user_id);
            }
        } catch (\Throwable $e) {
            // nunca atrapalha o save do perfil
        }
    }

    public function on_password_reset($user) {
        if ($user instanceof WP_User) {
            self::forget_devices($user->ID);
        }
    }

    // ============================================================
    // XML-RPC
    // ============================================================

    public function flag_app_password() {
        self::$app_password_auth = true;
    }

    /**
     * XML-RPC não tem como pedir o código: com a política padrão, login por SENHA DA
     * CONTA é recusado para quem tem 2FA. Senhas de aplicativo continuam valendo — são
     * tokens aleatórios por app, revogáveis no perfil (o
     * application_password_did_authenticate dispara antes desta prioridade 100).
     */
    public function xmlrpc_guard($user, $username = '', $password = '') {
        if (!(defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) || !($user instanceof WP_User) || self::$app_password_auth) {
            return $user;
        }
        $settings = self::get_settings();
        if ($settings['xmlrpc_policy'] !== 'block_password') {
            return $user;
        }
        // Mesma decisão do login pelo site: 'enroll' (função obrigatória, prazo esgotado)
        // também barra, senão o XML-RPC seria a porta para quem não configurou o 2FA.
        // O XML-RPC inicia o prazo de carência (senão uma conta só de app nunca seria
        // cobrada), mas só bloqueia com o prazo vencido: login_requirement bloquearia na
        // hora quem ainda nem viu o aviso.
        if (self::is_active($user->ID)) {
            $need = 'verify';
        } else {
            $grace = self::grace_state($user, true);
            $need = ($grace['required'] && $grace['expired']) ? 'enroll' : 'none';
        }
        if ($need === 'none') {
            return $user;
        }
        if ($need === 'enroll') {
            self::log('2fa_xmlrpc_blocked', sprintf('Login XML-RPC por senha recusado para %s (2FA obrigatório e não configurado)', $user->user_login), ['ip' => self::client_ip()], 'warning', $user->ID);
            return new WP_Error('wpat_2fa_xmlrpc', __('A sua função exige autenticação em dois fatores e o prazo para configurar acabou. Entre pela página de login do site para configurar e depois use uma senha de aplicativo para acessar via XML-RPC.', 'unclutter-admin'));
        }
        self::log('2fa_xmlrpc_blocked', sprintf('Login XML-RPC por senha recusado para %s (2FA ativo)', $user->user_login), ['ip' => self::client_ip()], 'warning', $user->ID);
        return new WP_Error('wpat_2fa_xmlrpc', __('Esta conta usa autenticação em dois fatores. Use uma senha de aplicativo para acessar via XML-RPC.', 'unclutter-admin'));
    }

    // ============================================================
    // PÁGINAS DO LOGIN (mesmo visual do wp-login.php)
    // ============================================================

    public static function issuer_name() {
        $name = function_exists('get_bloginfo') ? wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES) : '';
        $name = trim(str_replace(':', '', $name));
        if ($name === '' && function_exists('home_url')) {
            $name = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        }
        $name = apply_filters('wpat_2fa_issuer', $name);
        return $name !== '' ? $name : 'WordPress';
    }

    /** Corta pelo tamanho JÁ codificado (acentos viram %XX e triplicam de tamanho). */
    private static function encode_limited($text, $max_bytes) {
        $text = trim(str_replace(':', '', (string) $text)); // ":" separa emissor e conta no rótulo
        $encoded = rawurlencode($text);
        while ($text !== '' && strlen($encoded) > $max_bytes) {
            $text = function_exists('mb_substr') ? mb_substr($text, 0, -1, 'UTF-8') : substr($text, 0, -1);
            $encoded = rawurlencode($text);
        }
        return $encoded;
    }

    public static function otpauth_uri(WP_User $user, $secret_base32) {
        $issuer = self::encode_limited(self::issuer_name(), self::ISSUER_MAX_BYTES);
        $account = self::encode_limited($user->user_login, self::ACCOUNT_MAX_BYTES);
        if ($account === '') {
            $account = 'user' . (int) $user->ID;
        }
        return 'otpauth://totp/' . $issuer . ':' . $account
            . '?secret=' . $secret_base32
            . '&issuer=' . $issuer
            . '&digits=' . self::TOTP_DIGITS
            . '&period=' . self::TOTP_PERIOD;
    }

    /** Ação do formulário: sempre via site_url(...,'login_post') — respeita a URL de login customizada. */
    private static function login_post_url() {
        return site_url('wp-login.php?action=' . self::LOGIN_ACTION, 'login_post');
    }

    private static function asset_version($relative_path) {
        if (defined('WP_DEBUG') && WP_DEBUG && defined('WPAT_PATH')) {
            $full = WPAT_PATH . $relative_path;
            if (file_exists($full)) {
                return (string) filemtime($full);
            }
        }
        return defined('WPAT_VERSION') ? WPAT_VERSION : '1';
    }

    private static function login_assets($with_qr) {
        $deps = [];
        if ($with_qr) {
            wp_enqueue_script('wpat-qrcode', WPAT_URL . 'assets/js/wpat-qrcode.js', [], self::asset_version('assets/js/wpat-qrcode.js'), true);
            $deps[] = 'wpat-qrcode';
        }
        wp_enqueue_style('wpat-two-factor', WPAT_URL . 'assets/css/two-factor.css', ['login'], self::asset_version('assets/css/two-factor.css'));
        wp_enqueue_script('wpat-two-factor', WPAT_URL . 'assets/js/two-factor.js', $deps, self::asset_version('assets/js/two-factor.js'), true);
        wp_localize_script('wpat-two-factor', 'wpat2FA', self::js_config('login'));
    }

    /**
     * Abre a página. Dentro do wp-login.php usa login_header() (mesmo visual, logo e
     * hooks de personalização do login). Fora dele (wp_signon chamado por formulário de
     * login do front, ex.: WooCommerce) monta um esqueleto equivalente.
     * Os assets entram no login_enqueue_scripts, disparado pelo próprio wp-login.php
     * (sempre depois do init): enfileirar antes do init gera _doing_it_wrong.
     */
    private static function page_open($title, $errors, $with_qr = false, $status = 200) {
        if (!headers_sent()) {
            status_header($status);
            nocache_headers();
            header('X-Frame-Options: SAMEORIGIN');
            header('Referrer-Policy: no-referrer');
        }
        if (function_exists('login_header')) {
            add_action('login_enqueue_scripts', function () use ($with_qr) {
                self::login_assets($with_qr);
            });
            login_header($title, '', $errors instanceof WP_Error ? $errors : null);
            return 'wp-login';
        }

        self::login_assets($with_qr);
        ?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta http-equiv="Content-Type" content="<?php bloginfo('html_type'); ?>; charset=<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html($title . ' ‹ ' . get_bloginfo('name')); ?></title>
<?php wp_print_styles(['login', 'wpat-two-factor']); ?>
</head>
<body class="login no-js wp-core-ui wpat-2fa-standalone">
<?php wp_print_inline_script_tag("document.body.className = document.body.className.replace('no-js', 'js');"); ?>
<div id="login">
<h1><a href="<?php echo esc_url(home_url('/')); ?>"><?php bloginfo('name'); ?></a></h1>
<?php
        if ($errors instanceof WP_Error && $errors->has_errors()) {
            $lines = [];
            foreach ($errors->get_error_codes() as $code) {
                foreach ($errors->get_error_messages($code) as $msg) {
                    $lines[] = $msg;
                }
            }
            echo '<div id="login_error" class="notice notice-error"><p>' . implode('<br>', array_map('esc_html', $lines)) . '</p></div>';
        }
        return 'standalone';
    }

    private static function page_close($kind, $focus_id = '') {
        if ($kind === 'wp-login') {
            login_footer($focus_id);
            exit;
        }
        echo "</div>\n";
        wp_print_scripts(['wpat-two-factor']);
        echo "</body></html>\n";
        exit;
    }

    private static function hidden_fields($token, $step, array $context) {
        echo '<input type="hidden" name="' . esc_attr(self::FIELD_TOKEN) . '" value="' . esc_attr($token) . '">' . "\n";
        echo '<input type="hidden" name="' . esc_attr(self::FIELD_STEP) . '" value="' . esc_attr($step) . '">' . "\n";
        if (!empty($context['interim'])) {
            // wp-login.php lê interim-login do request para montar a tela do modal de sessão expirada.
            echo '<input type="hidden" name="interim-login" value="1">' . "\n";
        }
    }

    private static function back_to_login_link(array $context) {
        if (!empty($context['interim'])) {
            return;
        }
        $url = wp_login_url($context['redirect_to'] !== '' ? $context['redirect_to'] : '');
        echo '<p id="nav"><a href="' . esc_url($url) . '">' . esc_html__('← Voltar para o login', 'unclutter-admin') . '</a></p>';
    }

    private static function render_verify_page(WP_User $user, $token, array $context, $errors) {
        $settings = self::get_settings();
        $days = (int) $settings['remember_device_days'];
        $kind = self::page_open(__('Verificação em duas etapas', 'unclutter-admin'), $errors);
        ?>
        <form name="wpat2faform" id="loginform" class="wpat-2fa-login" data-wpat-2fa-login="verify" action="<?php echo esc_url(self::login_post_url()); ?>" method="post" autocomplete="off">
            <p class="wpat-2fa-intro">
                <?php
                /* translators: %s: login do usuário */
                printf(esc_html__('Abra o app autenticador e informe o código de 6 dígitos da conta %s.', 'unclutter-admin'), '<strong>' . esc_html($user->user_login) . '</strong>');
                ?>
            </p>
            <p>
                <label for="<?php echo esc_attr(self::FIELD_CODE); ?>"><?php esc_html_e('Código de autenticação', 'unclutter-admin'); ?></label>
                <input type="text" name="<?php echo esc_attr(self::FIELD_CODE); ?>" id="<?php echo esc_attr(self::FIELD_CODE); ?>" class="input wpat-2fa-code-input" value="" size="20" maxlength="20"
                       autocomplete="one-time-code" autocapitalize="off" autocorrect="off" spellcheck="false" required data-wpat-2fa-code-input>
            </p>
            <p class="wpat-2fa-hint">
                <?php esc_html_e('Sem acesso ao app? Digite um dos seus códigos de recuperação (formato xxxx-xxxx-xx) no mesmo campo.', 'unclutter-admin'); ?>
            </p>
            <?php if ($days > 0) : ?>
                <p class="forgetmenot">
                    <input name="<?php echo esc_attr(self::FIELD_REMEMBER); ?>" type="checkbox" id="<?php echo esc_attr(self::FIELD_REMEMBER); ?>" value="1">
                    <label for="<?php echo esc_attr(self::FIELD_REMEMBER); ?>">
                        <?php
                        /* translators: %d: dias */
                        echo esc_html(sprintf(_n('Lembrar este dispositivo por %d dia', 'Lembrar este dispositivo por %d dias', $days, 'unclutter-admin'), $days));
                        ?>
                    </label>
                </p>
            <?php endif; ?>
            <?php self::hidden_fields($token, 'verify', $context); ?>
            <p class="submit">
                <input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="<?php esc_attr_e('Verificar', 'unclutter-admin'); ?>">
            </p>
        </form>
        <?php
        self::back_to_login_link($context);
        self::page_close($kind, self::FIELD_CODE);
    }

    private static function render_enroll_page(WP_User $user, $token, $secret, array $context, $errors) {
        $base32 = self::base32_encode($secret);
        $uri = self::otpauth_uri($user, $base32);
        $kind = self::page_open(__('Configurar verificação em duas etapas', 'unclutter-admin'), $errors, true);
        ?>
        <form name="wpat2faform" id="loginform" class="wpat-2fa-login wpat-2fa-enroll" data-wpat-2fa-login="enroll" action="<?php echo esc_url(self::login_post_url()); ?>" method="post" autocomplete="off">
            <p class="wpat-2fa-intro">
                <strong><?php esc_html_e('A sua função exige a verificação em duas etapas.', 'unclutter-admin'); ?></strong>
                <?php esc_html_e('Configure agora para concluir o login.', 'unclutter-admin'); ?>
            </p>
            <ol class="wpat-2fa-steps">
                <li><?php esc_html_e('Instale um app autenticador (Google Authenticator, Microsoft Authenticator, 1Password, Authy…).', 'unclutter-admin'); ?></li>
                <li><?php esc_html_e('No app, escaneie o QR code abaixo (ou digite a chave manualmente).', 'unclutter-admin'); ?></li>
                <li><?php esc_html_e('Informe o código de 6 dígitos que o app mostrar.', 'unclutter-admin'); ?></li>
            </ol>
            <div class="wpat-2fa-qr" data-wpat-2fa-qr="<?php echo esc_attr($uri); ?>" aria-label="<?php esc_attr_e('QR code para o app autenticador', 'unclutter-admin'); ?>">
                <noscript><?php esc_html_e('Ative o JavaScript para ver o QR code, ou use a chave abaixo.', 'unclutter-admin'); ?></noscript>
            </div>
            <p class="wpat-2fa-key-label"><?php esc_html_e('Chave para digitar manualmente:', 'unclutter-admin'); ?></p>
            <p class="wpat-2fa-key"><code><?php echo esc_html(self::format_secret_for_display($base32)); ?></code></p>
            <p>
                <label for="<?php echo esc_attr(self::FIELD_CODE); ?>"><?php esc_html_e('Código gerado pelo app', 'unclutter-admin'); ?></label>
                <input type="text" name="<?php echo esc_attr(self::FIELD_CODE); ?>" id="<?php echo esc_attr(self::FIELD_CODE); ?>" class="input wpat-2fa-code-input" value="" size="20" maxlength="8"
                       inputmode="numeric" pattern="[0-9 ]*" autocomplete="one-time-code" required>
            </p>
            <?php self::hidden_fields($token, 'enroll', $context); ?>
            <p class="submit">
                <input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="<?php esc_attr_e('Ativar e continuar', 'unclutter-admin'); ?>">
            </p>
        </form>
        <?php
        self::back_to_login_link($context);
        self::page_close($kind, self::FIELD_CODE);
    }

    private static function render_codes_page(WP_User $user, $token, array $codes, array $context) {
        $kind = self::page_open(__('Códigos de recuperação', 'unclutter-admin'), null);
        ?>
        <form name="wpat2faform" id="loginform" class="wpat-2fa-login wpat-2fa-codes-form" data-wpat-2fa-login="codes" action="<?php echo esc_url(self::login_post_url()); ?>" method="post">
            <p class="wpat-2fa-intro">
                <strong><?php esc_html_e('Verificação em duas etapas ativada.', 'unclutter-admin'); ?></strong>
                <?php esc_html_e('Guarde estes códigos de recuperação em local seguro: eles só aparecem agora. Cada um funciona uma única vez, caso você perca o celular.', 'unclutter-admin'); ?>
            </p>
            <?php self::codes_list_markup($user, $codes); ?>
            <?php self::hidden_fields($token, 'finish', $context); ?>
            <p class="submit">
                <input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="<?php esc_attr_e('Guardei os códigos — continuar', 'unclutter-admin'); ?>">
            </p>
        </form>
        <?php
        self::page_close($kind);
    }

    /** Lista + Copiar/Baixar (usada no login e montada igual pelo JS do perfil). */
    private static function codes_list_markup(WP_User $user, array $codes) {
        ?>
        <div class="wpat-2fa-codes" data-wpat-2fa-codes data-site="<?php echo esc_attr(self::issuer_name()); ?>" data-user="<?php echo esc_attr($user->user_login); ?>">
            <ol class="wpat-2fa-codes-list">
                <?php foreach ($codes as $code) : ?>
                    <li><code><?php echo esc_html($code); ?></code></li>
                <?php endforeach; ?>
            </ol>
            <p class="wpat-2fa-codes-actions">
                <button type="button" class="button" data-wpat-2fa-copy><?php esc_html_e('Copiar', 'unclutter-admin'); ?></button>
                <button type="button" class="button" data-wpat-2fa-download><?php esc_html_e('Baixar .txt', 'unclutter-admin'); ?></button>
                <span class="wpat-2fa-codes-feedback" aria-live="polite"></span>
            </p>
        </div>
        <?php
    }

    private static function render_message_page(WP_Error $error, array $context, $status = 200) {
        $kind = self::page_open(__('Verificação em duas etapas', 'unclutter-admin'), $error, false, $status);
        if (!empty($context['interim'])) {
            echo '<p class="wpat-2fa-intro">' . esc_html__('Feche esta janela e entre novamente.', 'unclutter-admin') . '</p>';
        }
        self::back_to_login_link($context);
        self::page_close($kind);
    }

    /** Igual ao wp-login.php: o modal de "sessão expirada" fecha ao ver body.interim-login-success. */
    private static function render_interim_success() {
        if (!function_exists('login_header')) {
            wp_safe_redirect(admin_url());
            exit;
        }
        $GLOBALS['interim_login'] = 'success';
        login_header('', '<p class="message">' . esc_html__('Login realizado com sucesso.', 'unclutter-admin') . '</p>');
        echo '</div>';
        do_action('login_footer'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- ação do núcleo: a tela da segunda etapa imita o rodapé do wp-login.php.
        echo '</body></html>';
        exit;
    }

    // ============================================================
    // AVISOS NO PAINEL + BLOQUEIO APÓS O PRAZO
    // ============================================================

    public function register_admin_notice() {
        add_action('admin_notices', [$this, 'admin_notices']);
    }

    public function admin_notices() {
        if (!is_user_logged_in()) {
            return;
        }
        $user = wp_get_current_user();
        $profile_url = self_admin_url('profile.php') . '#wpat-2fa';

        if (self::is_active($user->ID)) {
            if (self::get_secret($user->ID) === null) {
                $this->print_notice('error', __('A chave da sua verificação em duas etapas não pode mais ser lida (as chaves de segurança do wp-config.php foram trocadas). Reconfigure o 2FA no seu perfil — até lá, só os códigos de recuperação funcionam.', 'unclutter-admin'), $profile_url, __('Reconfigurar agora', 'unclutter-admin'));
                return;
            }
            $left = self::count_recovery_codes($user->ID);
            if ($left <= 2) {
                /* translators: %d: códigos restantes */
                $msg = sprintf(_n('Resta só %d código de recuperação da verificação em duas etapas.', 'Restam só %d códigos de recuperação da verificação em duas etapas.', $left, 'unclutter-admin'), $left);
                $this->print_notice('warning', $msg . ' ' . __('Gere novos códigos no seu perfil.', 'unclutter-admin'), $profile_url, __('Gerar novos códigos', 'unclutter-admin'));
            }
            return;
        }

        if (!self::is_required_for($user)) {
            return;
        }
        $grace = self::grace_state($user, true);
        if ($grace['expired']) {
            $msg = __('A verificação em duas etapas é obrigatória para a sua função e o prazo terminou. Configure agora para continuar usando o painel.', 'unclutter-admin');
            $this->print_notice('error', $msg, $profile_url, __('Configurar agora', 'unclutter-admin'));
            return;
        }
        $msg = sprintf(
            /* translators: 1: dias restantes, 2: data limite */
            _n(
                'A verificação em duas etapas é obrigatória para a sua função. Configure em até %1$d dia (até %2$s) — depois disso o login vai exigir a configuração.',
                'A verificação em duas etapas é obrigatória para a sua função. Configure em até %1$d dias (até %2$s) — depois disso o login vai exigir a configuração.',
                $grace['days_left'],
                'unclutter-admin'
            ),
            $grace['days_left'],
            wp_date(get_option('date_format'), $grace['deadline'])
        );
        $this->print_notice('warning', $msg, $profile_url, __('Configurar agora', 'unclutter-admin'));
    }

    /** Sem is-dismissible (não dá para dispensar) e com .wpat-notice (o "Ocultar Admin Notices" poupa essa classe). */
    private function print_notice($type, $message, $url, $link_text) {
        printf(
            '<div class="notice notice-%1$s wpat-notice wpat-2fa-notice"><p><strong>%2$s</strong> %3$s <a href="%4$s">%5$s</a></p></div>',
            esc_attr($type),
            esc_html__('Verificação em duas etapas:', 'unclutter-admin'),
            esc_html($message),
            esc_url($url),
            esc_html($link_text)
        );
    }

    /**
     * Prazo esgotado com sessão ainda aberta (login antes do prazo, "Lembrar-me" por
     * 14 dias): o painel fica restrito ao perfil até configurar. Só GET de tela — POSTs,
     * AJAX e uploads em andamento não são interrompidos.
     */
    public function maybe_force_enrollment_redirect() {
        if (!is_user_logged_in() || (function_exists('wp_doing_ajax') && wp_doing_ajax())) {
            return;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if ($method !== 'GET') {
            return;
        }
        global $pagenow;
        if (in_array($pagenow, ['profile.php', 'admin-ajax.php', 'admin-post.php', 'async-upload.php'], true)) {
            return;
        }
        try {
            $user = wp_get_current_user();
            if (self::is_active($user->ID) || !self::is_required_for($user)) {
                return;
            }
            $grace = self::grace_state($user, true);
            if (!$grace['expired']) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }
        wp_safe_redirect(self_admin_url('profile.php?wpat_2fa_required=1') . '#wpat-2fa');
        exit;
    }

    // ============================================================
    // PERFIL
    // ============================================================

    private static function pending_key($user_id) {
        return 'wpat_2fa_pending_' . (int) $user_id;
    }

    public static function can_admin_reset($target_id) {
        return current_user_can('manage_options')
            && self::user_can_access_plugin()
            && current_user_can('edit_user', (int) $target_id)
            && (int) $target_id !== get_current_user_id();
    }

    private static function user_can_access_plugin() {
        return !class_exists('WPAT_Core') || !method_exists('WPAT_Core', 'user_can_access_plugin') || WPAT_Core::user_can_access_plugin();
    }

    /** Rótulo do status para a coluna da lista e o perfil de outro usuário. */
    public static function status_label(WP_User $user) {
        if (self::is_active($user->ID)) {
            return ['key' => 'active', 'label' => __('Ativo', 'unclutter-admin')];
        }
        if (self::is_required_for($user)) {
            return ['key' => 'pending', 'label' => __('Pendente (obrigatório)', 'unclutter-admin')];
        }
        return ['key' => 'none', 'label' => '—'];
    }

    public function render_profile_section($profile_user) {
        if (!($profile_user instanceof WP_User)) {
            return;
        }
        try {
            $is_self = (int) $profile_user->ID === get_current_user_id();
            if ($is_self) {
                $this->render_self_profile($profile_user);
            } elseif (current_user_can('edit_user', $profile_user->ID)) {
                $this->render_other_profile($profile_user);
            }
        } catch (\Throwable $e) {
            // Perfil nunca quebra por causa do 2FA.
        }
    }

    private function render_self_profile(WP_User $user) {
        $settings = self::get_settings();
        $active = self::is_active($user->ID);
        $required = self::is_required_for($user);
        ?>
        <div id="wpat-2fa" class="wpat-2fa-profile" data-wpat-2fa-profile="self">
            <h2><?php esc_html_e('Autenticação em dois fatores', 'unclutter-admin'); ?></h2>
            <table class="form-table" role="presentation">
                <tbody>
                <tr>
                    <th scope="row"><?php esc_html_e('Status', 'unclutter-admin'); ?></th>
                    <td>
                        <?php
                        if (self::is_emergency_disabled()) {
                            echo '<p class="wpat-2fa-muted">' . esc_html__('Desligada temporariamente pela constante WPAT_DISABLE_2FA no wp-config.php. O login não pede código enquanto ela existir.', 'unclutter-admin') . '</p>';
                            echo '</td></tr></tbody></table></div>';
                            return;
                        }
                        if (!self::crypto_available()) {
                            echo '<p class="wpat-2fa-muted">' . esc_html__('Indisponível neste servidor: o PHP não tem libsodium nem OpenSSL com AES-256-GCM.', 'unclutter-admin') . '</p>';
                            echo '</td></tr></tbody></table></div>';
                            return;
                        }
                        if (empty($settings['enabled'])) {
                            echo '<p class="wpat-2fa-muted">' . esc_html__('A verificação em duas etapas está desligada neste site.', 'unclutter-admin') . '</p>';
                            echo '</td></tr></tbody></table></div>';
                            return;
                        }

                        if ($active) {
                            $enrolled = (int) get_user_meta($user->ID, self::META_ENROLLED, true);
                            $left = self::count_recovery_codes($user->ID);
                            $devices = self::get_devices($user->ID, true);
                            echo '<p><span class="wpat-2fa-badge is-active">' . esc_html__('Ativo', 'unclutter-admin') . '</span> ';
                            if ($enrolled) {
                                /* translators: %s: data */
                                echo esc_html(sprintf(__('desde %s', 'unclutter-admin'), wp_date(get_option('date_format'), $enrolled)));
                            }
                            echo '</p>';
                            echo '<p class="description">';
                            /* translators: %d: quantidade */
                            echo esc_html(sprintf(_n('%d código de recuperação disponível.', '%d códigos de recuperação disponíveis.', $left, 'unclutter-admin'), $left));
                            if ((int) $settings['remember_device_days'] > 0) {
                                echo ' ';
                                /* translators: %d: quantidade */
                                echo esc_html(sprintf(_n('%d dispositivo lembrado.', '%d dispositivos lembrados.', count($devices), 'unclutter-admin'), count($devices)));
                            }
                            echo '</p>';
                            if (self::get_secret($user->ID) === null) {
                                echo '<p class="wpat-2fa-alert">' . esc_html__('A chave atual não pode ser lida (as chaves de segurança do wp-config.php mudaram). Use "Reconfigurar" — a confirmação pode ser feita com a sua senha.', 'unclutter-admin') . '</p>';
                            }
                        } else {
                            echo '<p><span class="wpat-2fa-badge">' . esc_html__('Inativo', 'unclutter-admin') . '</span></p>';
                            echo '<p class="description">' . esc_html__('Depois da senha, o login vai pedir um código de 6 dígitos gerado por um app autenticador no seu celular (Google Authenticator, Microsoft Authenticator, 1Password, Authy…).', 'unclutter-admin') . '</p>';
                            if ($required) {
                                $grace = self::grace_state($user, true);
                                $msg = $grace['expired']
                                    ? __('Obrigatório para a sua função — o prazo terminou. Configure agora.', 'unclutter-admin')
                                    /* translators: %s: data limite */
                                    : sprintf(__('Obrigatório para a sua função. Configure até %s.', 'unclutter-admin'), wp_date(get_option('date_format'), $grace['deadline']));
                                echo '<p class="wpat-2fa-alert">' . esc_html($msg) . '</p>';
                            }
                        }
                        ?>

                        <div class="wpat-2fa-actions" data-wpat-2fa-actions>
                            <?php if ($active) : ?>
                                <button type="button" class="button" data-wpat-2fa-action="regenerate"><?php esc_html_e('Gerar novos códigos de recuperação', 'unclutter-admin'); ?></button>
                                <button type="button" class="button" data-wpat-2fa-action="reconfigure"><?php esc_html_e('Reconfigurar (trocar de aparelho)', 'unclutter-admin'); ?></button>
                                <?php if ((int) $settings['remember_device_days'] > 0) : ?>
                                    <button type="button" class="button" data-wpat-2fa-action="forget-devices"><?php esc_html_e('Esquecer dispositivos lembrados', 'unclutter-admin'); ?></button>
                                <?php endif; ?>
                                <?php if (!$required) : ?>
                                    <button type="button" class="button wpat-2fa-danger" data-wpat-2fa-action="disable"><?php esc_html_e('Desativar', 'unclutter-admin'); ?></button>
                                <?php endif; ?>
                            <?php else : ?>
                                <button type="button" class="button button-primary" data-wpat-2fa-action="enable"><?php esc_html_e('Ativar autenticação em dois fatores', 'unclutter-admin'); ?></button>
                            <?php endif; ?>
                        </div>
                        <?php if ($active && $required) : ?>
                            <p class="description"><?php esc_html_e('A sua função exige o 2FA, então ele não pode ser desativado — só reconfigurado.', 'unclutter-admin'); ?></p>
                        <?php endif; ?>

                        <!-- Confirmação com código atual ou senha (desativar / reconfigurar) -->
                        <div class="wpat-2fa-panel" data-wpat-2fa-panel="verify" hidden>
                            <p class="wpat-2fa-panel-text" data-wpat-2fa-verify-text></p>
                            <p>
                                <label for="wpat-2fa-verify-input" class="screen-reader-text"><?php esc_html_e('Código atual ou senha', 'unclutter-admin'); ?></label>
                                <input type="password" id="wpat-2fa-verify-input" class="regular-text" autocomplete="current-password" data-wpat-2fa-verify-input
                                       placeholder="<?php esc_attr_e('Código do app ou sua senha', 'unclutter-admin'); ?>">
                            </p>
                            <p>
                                <button type="button" class="button button-primary" data-wpat-2fa-action="confirm-verify"><?php esc_html_e('Confirmar', 'unclutter-admin'); ?></button>
                                <button type="button" class="button-link" data-wpat-2fa-action="cancel"><?php esc_html_e('Cancelar', 'unclutter-admin'); ?></button>
                            </p>
                        </div>

                        <!-- Configuração: QR + chave + código -->
                        <div class="wpat-2fa-panel wpat-2fa-enroll-panel" data-wpat-2fa-panel="enroll" hidden>
                            <ol class="wpat-2fa-steps">
                                <li><?php esc_html_e('Instale um app autenticador no celular.', 'unclutter-admin'); ?></li>
                                <li><?php esc_html_e('Escaneie o QR code (ou digite a chave manualmente).', 'unclutter-admin'); ?></li>
                                <li><?php esc_html_e('Informe o código de 6 dígitos que o app mostrar.', 'unclutter-admin'); ?></li>
                            </ol>
                            <div class="wpat-2fa-enroll-grid">
                                <div class="wpat-2fa-qr" data-wpat-2fa-qr-target role="img" aria-label="<?php esc_attr_e('QR code para o app autenticador', 'unclutter-admin'); ?>"></div>
                                <div class="wpat-2fa-enroll-side">
                                    <p class="wpat-2fa-key-label"><?php esc_html_e('Chave para digitar manualmente:', 'unclutter-admin'); ?></p>
                                    <p class="wpat-2fa-key"><code data-wpat-2fa-key></code></p>
                                    <p class="description" data-wpat-2fa-account></p>
                                    <p>
                                        <label for="wpat-2fa-enroll-code"><?php esc_html_e('Código do app', 'unclutter-admin'); ?></label><br>
                                        <input type="text" id="wpat-2fa-enroll-code" class="regular-text wpat-2fa-code-input" inputmode="numeric" maxlength="8" autocomplete="one-time-code" data-wpat-2fa-enroll-input>
                                    </p>
                                    <p>
                                        <button type="button" class="button button-primary" data-wpat-2fa-action="confirm-enroll"><?php esc_html_e('Ativar', 'unclutter-admin'); ?></button>
                                        <button type="button" class="button-link" data-wpat-2fa-action="cancel"><?php esc_html_e('Cancelar', 'unclutter-admin'); ?></button>
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- Códigos de recuperação (exibidos uma única vez) -->
                        <div class="wpat-2fa-panel" data-wpat-2fa-panel="codes" hidden>
                            <p class="wpat-2fa-panel-text"><strong><?php esc_html_e('Guarde estes códigos de recuperação em local seguro: eles só aparecem agora.', 'unclutter-admin'); ?></strong>
                                <?php esc_html_e('Cada um funciona uma única vez, se você perder o celular. Os códigos anteriores deixaram de valer.', 'unclutter-admin'); ?></p>
                            <div class="wpat-2fa-codes" data-wpat-2fa-codes data-site="<?php echo esc_attr(self::issuer_name()); ?>" data-user="<?php echo esc_attr($user->user_login); ?>">
                                <ol class="wpat-2fa-codes-list"></ol>
                                <p class="wpat-2fa-codes-actions">
                                    <button type="button" class="button" data-wpat-2fa-copy><?php esc_html_e('Copiar', 'unclutter-admin'); ?></button>
                                    <button type="button" class="button" data-wpat-2fa-download><?php esc_html_e('Baixar .txt', 'unclutter-admin'); ?></button>
                                    <span class="wpat-2fa-codes-feedback" aria-live="polite"></span>
                                </p>
                            </div>
                            <p><button type="button" class="button button-primary" data-wpat-2fa-action="done"><?php esc_html_e('Guardei os códigos', 'unclutter-admin'); ?></button></p>
                        </div>

                        <p class="wpat-2fa-feedback" data-wpat-2fa-feedback role="status" aria-live="polite"></p>
                    </td>
                </tr>
                </tbody>
            </table>
        </div>
        <?php
    }

    private function render_other_profile(WP_User $user) {
        $status = self::status_label($user);
        ?>
        <div id="wpat-2fa" class="wpat-2fa-profile" data-wpat-2fa-profile="admin" data-user-id="<?php echo esc_attr((string) $user->ID); ?>">
            <h2><?php esc_html_e('Autenticação em dois fatores', 'unclutter-admin'); ?></h2>
            <table class="form-table" role="presentation">
                <tbody>
                <tr>
                    <th scope="row"><?php esc_html_e('Status', 'unclutter-admin'); ?></th>
                    <td>
                        <p>
                            <span class="wpat-2fa-badge <?php echo $status['key'] === 'active' ? 'is-active' : ($status['key'] === 'pending' ? 'is-pending' : ''); ?>" data-wpat-2fa-status>
                                <?php echo esc_html($status['key'] === 'none' ? __('Inativo', 'unclutter-admin') : $status['label']); ?>
                            </span>
                            <?php
                            if ($status['key'] === 'active') {
                                $enrolled = (int) get_user_meta($user->ID, self::META_ENROLLED, true);
                                if ($enrolled) {
                                    /* translators: %s: data */
                                    echo esc_html(sprintf(__('desde %s', 'unclutter-admin'), wp_date(get_option('date_format'), $enrolled)));
                                }
                                echo ' · ';
                                $left = self::count_recovery_codes($user->ID);
                                /* translators: %d: quantidade */
                                echo esc_html(sprintf(_n('%d código de recuperação restante', '%d códigos de recuperação restantes', $left, 'unclutter-admin'), $left));
                            } elseif ($status['key'] === 'pending') {
                                $grace = self::grace_state($user, false);
                                if (!$grace['started']) {
                                    echo esc_html__('prazo começa no próximo login', 'unclutter-admin');
                                } elseif ($grace['expired']) {
                                    echo esc_html__('prazo esgotado — o próximo login vai exigir a configuração', 'unclutter-admin');
                                } else {
                                    /* translators: %s: data */
                                    echo esc_html(sprintf(__('prazo até %s', 'unclutter-admin'), wp_date(get_option('date_format'), $grace['deadline'])));
                                }
                            }
                            ?>
                        </p>
                        <?php if (self::can_admin_reset($user->ID) && ($status['key'] === 'active' || get_user_meta($user->ID, self::META_SECRET, true) !== '')) : ?>
                            <p>
                                <button type="button" class="button wpat-2fa-danger" data-wpat-2fa-action="admin-reset"><?php esc_html_e('Redefinir 2FA', 'unclutter-admin'); ?></button>
                            </p>
                            <p class="description"><?php esc_html_e('Para quem perdeu o celular e os códigos de recuperação: desativa o 2FA desta conta e apaga a chave, os códigos e os dispositivos lembrados. Se a função exigir 2FA, o próximo login pedirá uma nova configuração.', 'unclutter-admin'); ?></p>
                        <?php endif; ?>
                        <p class="wpat-2fa-feedback" data-wpat-2fa-feedback role="status" aria-live="polite"></p>
                    </td>
                </tr>
                </tbody>
            </table>
        </div>
        <?php
    }

    // ============================================================
    // COLUNA NA LISTA DE USUÁRIOS
    // ============================================================

    public function users_column($columns) {
        $columns['wpat_2fa'] = __('2FA', 'unclutter-admin');
        return $columns;
    }

    public function users_column_value($output, $column_name, $user_id) {
        if ($column_name !== 'wpat_2fa') {
            return $output;
        }
        try {
            $user = get_userdata((int) $user_id);
            if (!$user) {
                return $output;
            }
            $status = self::status_label($user);
            if ($status['key'] === 'none') {
                return '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__('Inativo', 'unclutter-admin') . '</span>';
            }
            $class = $status['key'] === 'active' ? 'is-active' : 'is-pending';
            return '<span class="wpat-2fa-badge ' . esc_attr($class) . '">' . esc_html($status['label']) . '</span>';
        } catch (\Throwable $e) {
            return $output;
        }
    }

    // ============================================================
    // ASSETS (admin)
    // ============================================================

    public function enqueue_admin_assets($hook) {
        $is_profile = in_array($hook, ['profile.php', 'user-edit.php'], true);
        $is_users = $hook === 'users.php';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- leitura da aba atual só para decidir se carrega os assets; não altera estado.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $is_settings = $hook === 'toplevel_page_unclutter-admin' && $tab === 'security';
        if (!$is_profile && !$is_users && !$is_settings) {
            return;
        }

        // Na página do plugin depende do admin.css (variáveis de accent); fora dela, não
        // (dependência não registrada faria o WP descartar o CSS).
        $style_deps = ($is_settings && wp_style_is('wpat-admin', 'registered')) ? ['wpat-admin'] : [];
        wp_enqueue_style('wpat-two-factor', WPAT_URL . 'assets/css/two-factor.css', $style_deps, self::asset_version('assets/css/two-factor.css'));
        if ($is_users) {
            return;
        }

        $deps = [];
        if ($is_profile) {
            wp_enqueue_script('wpat-qrcode', WPAT_URL . 'assets/js/wpat-qrcode.js', [], self::asset_version('assets/js/wpat-qrcode.js'), true);
            $deps[] = 'wpat-qrcode';
        }
        wp_enqueue_script('wpat-two-factor', WPAT_URL . 'assets/js/two-factor.js', $deps, self::asset_version('assets/js/two-factor.js'), true);
        wp_localize_script('wpat-two-factor', 'wpat2FA', self::js_config($is_settings ? 'settings' : 'profile'));
    }

    private static function js_config($context) {
        $config = [
            'context' => $context,
            'strings' => [
                'copied'          => __('Copiado!', 'unclutter-admin'),
                'copyFailed'      => __('Não deu para copiar — selecione e copie manualmente.', 'unclutter-admin'),
                'downloaded'      => __('Arquivo gerado.', 'unclutter-admin'),
                'fileTitle'       => __('Códigos de recuperação — verificação em duas etapas', 'unclutter-admin'),
                'fileSite'        => __('Site', 'unclutter-admin'),
                'fileUser'        => __('Usuário', 'unclutter-admin'),
                'fileDate'        => __('Gerados em', 'unclutter-admin'),
                'fileFooter'      => __('Cada código funciona uma única vez. Guarde este arquivo em local seguro.', 'unclutter-admin'),
                'qrError'         => __('Não foi possível desenhar o QR code — use a chave manual.', 'unclutter-admin'),
                'useRecovery'     => __('Usar um código de recuperação', 'unclutter-admin'),
                'useApp'          => __('Usar o código do app', 'unclutter-admin'),
            ],
        ];
        if ($context === 'login') {
            return $config;
        }
        $config['ajaxUrl'] = admin_url('admin-ajax.php');
        $config['nonce'] = wp_create_nonce(self::NONCE_ACTION);
        $config['strings'] += [
            'working'         => __('Aguarde…', 'unclutter-admin'),
            'networkError'    => __('Falha de comunicação com o servidor. Tente novamente.', 'unclutter-admin'),
            'enterCode'       => __('Informe o código de 6 dígitos do app.', 'unclutter-admin'),
            'enterVerify'     => __('Informe o código atual do app ou a sua senha.', 'unclutter-admin'),
            'verifyDisable'   => __('Para desativar, confirme com o código atual do app (ou um código de recuperação) ou com a sua senha.', 'unclutter-admin'),
            'verifyReconfig'  => __('Para trocar de aparelho, confirme com o código atual do app (ou um código de recuperação) ou com a sua senha.', 'unclutter-admin'),
            /* translators: %s: emissor e conta exibidos no app autenticador, ex.: "Meu Site (admin)" */
            'account'         => __('Conta no app: %s', 'unclutter-admin'),
            'verifyRegen'     => __('Para gerar novos códigos de recuperação, confirme com o código atual do app (ou um código de recuperação) ou com a sua senha. Os códigos atuais deixam de funcionar imediatamente.', 'unclutter-admin'),
            'confirmReset'    => __('Redefinir o 2FA deste usuário? A chave, os códigos de recuperação e os dispositivos lembrados serão apagados.', 'unclutter-admin'),
            'confirmForget'   => __('Esquecer todos os dispositivos lembrados? O próximo login em cada um deles vai pedir o código.', 'unclutter-admin'),
            'enabled'         => __('Verificação em duas etapas ativada.', 'unclutter-admin'),
            'saved'           => __('Configurações salvas!', 'unclutter-admin'),
            'saveError'       => __('Erro ao salvar', 'unclutter-admin'),
            /* translators: 1: texto com a quantidade de usuários com 2FA ativo (ex.: "3 usuários"), 2: quantidade de usuários pendentes */
            'statsLine'       => __('%1$s com 2FA ativo · %2$s pendente(s) nas funções obrigatórias', 'unclutter-admin'),
            'statsUsersOne'   => __('1 usuário', 'unclutter-admin'),
            /* translators: %s: quantidade de usuários (número formatado) */
            'statsUsersMany'  => __('%s usuários', 'unclutter-admin'),
        ];
        return $config;
    }

    // ============================================================
    // AJAX — guardas
    // ============================================================

    private static function json_error($message, $status = 400, array $extra = []) {
        wp_send_json_error(array_merge(['message' => $message], $extra), $status);
    }

    /** Ações sobre a PRÓPRIA conta: logado + nonce. O alvo é sempre o usuário atual. */
    private static function guard_self() {
        if (!check_ajax_referer(self::NONCE_ACTION, 'nonce', false)) {
            self::json_error(__('Sessão expirada. Recarregue a página.', 'unclutter-admin'), 403);
        }
        if (!is_user_logged_in()) {
            self::json_error(__('Faça login novamente.', 'unclutter-admin'), 403);
        }
        if (!self::is_enforcing()) {
            self::json_error(__('A verificação em duas etapas está desligada neste site.', 'unclutter-admin'), 400);
        }
        return wp_get_current_user();
    }

    private static function guard_admin() {
        if (!check_ajax_referer(self::NONCE_ACTION, 'nonce', false)) {
            self::json_error(__('Sessão expirada. Recarregue a página.', 'unclutter-admin'), 403);
        }
        if (!current_user_can('manage_options')) {
            self::json_error(__('Sem permissão.', 'unclutter-admin'), 403);
        }
        if (!self::user_can_access_plugin()) {
            self::json_error(__('Sem acesso ao plugin.', 'unclutter-admin'), 403);
        }
    }

    private static function posted($key) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- só é chamado depois de guard_self() (check_ajax_referer); os valores são códigos TOTP/recuperação ou a senha do usuário, validados por classify_code()/wp_check_password — sanitizar alteraria a senha.
        return isset($_POST[$key]) && is_string($_POST[$key]) ? trim((string) wp_unslash($_POST[$key])) : '';
    }

    /**
     * Confirma posse da conta para ações sensíveis do perfil: código do app, código de
     * recuperação ou senha. Limite por usuário: quem roubou a sessão não pode testar
     * códigos à vontade.
     */
    private static function verify_owner(WP_User $user, $input, $where) {
        if (!self::acquire_lock('vf|' . (int) $user->ID)) {
            self::json_error(__('Outra verificação está em andamento. Tente de novo em alguns segundos.', 'unclutter-admin'), 429);
        }
        $key = 'wpat_2fa_vf_' . (int) $user->ID;
        $fails = (int) get_transient($key);
        if ($fails >= self::VERIFY_FAIL_LIMIT) {
            self::json_error(__('Muitas tentativas. Aguarde 15 minutos e tente novamente.', 'unclutter-admin'), 429);
        }
        if ($input === '') {
            self::json_error(__('Informe o código atual do app ou a sua senha.', 'unclutter-admin'));
        }

        $kind = self::classify_code($input);
        $ok = false;
        if ($kind === 'totp') {
            $ok = self::consume_totp($user->ID, self::compact_code($input));
        } elseif ($kind === 'recovery') {
            $ok = self::consume_recovery_code($user->ID, $input);
            if ($ok) {
                self::log('2fa_recovery_used', sprintf('Código de recuperação usado por %s no perfil', $user->user_login), ['remaining' => self::count_recovery_codes($user->ID)], 'notice', $user->ID);
            }
        }
        // Senha numérica de 6 dígitos também é aceita: o TOTP é tentado primeiro.
        if (!$ok) {
            $ok = wp_check_password($input, $user->user_pass, $user->ID);
        }
        // O core faz o hash da senha COM as barras do wp_magic_quotes; posted() tira as barras,
        // então senha com ' " ou \ só confere na forma com barra.
        if (!$ok && wp_slash($input) !== $input) {
            $ok = wp_check_password(wp_slash($input), $user->user_pass, $user->ID);
        }
        if (!$ok) {
            set_transient($key, $fails + 1, self::VERIFY_FAIL_TTL);
            self::report_failure($user, self::client_ip(), $kind ?: 'senha', $where);
            self::json_error(__('Código ou senha incorretos.', 'unclutter-admin'), 403);
        }
        delete_transient($key);
    }

    // ============================================================
    // AJAX — perfil (própria conta)
    // ============================================================

    public function ajax_begin_enroll() {
        $user = self::guard_self();
        $reconfigure = self::is_active($user->ID);
        if ($reconfigure) {
            self::verify_owner($user, self::posted('verify'), 'reconfigure');
        }

        $secret = self::generate_secret();
        set_transient(self::pending_key($user->ID), [
            'secret'      => self::encrypt($secret),
            'tries'       => 0,
            'expires'     => time() + self::PENDING_TTL,
            'reconfigure' => $reconfigure,
        ], self::PENDING_TTL);

        $base32 = self::base32_encode($secret);
        wp_send_json_success([
            'secret'  => $base32,
            'display' => self::format_secret_for_display($base32),
            'uri'     => self::otpauth_uri($user, $base32),
            'issuer'  => self::issuer_name(),
            'account' => $user->user_login,
        ]);
    }

    public function ajax_confirm_enroll() {
        $user = self::guard_self();
        $pending = get_transient(self::pending_key($user->ID));
        $secret = is_array($pending) && (int) $pending['expires'] >= time() ? self::decrypt((string) $pending['secret']) : false;
        if (!is_string($secret) || strlen($secret) !== self::SECRET_BYTES) {
            delete_transient(self::pending_key($user->ID));
            self::json_error(__('A configuração expirou. Comece de novo.', 'unclutter-admin'), 410, ['restart' => true]);
        }

        $code = self::compact_code(self::posted('code'));
        $step = self::classify_code($code) === 'totp' ? self::verify_totp($secret, $code, 0) : false;
        if ($step === false) {
            $pending['tries'] = (int) $pending['tries'] + 1;
            if ($pending['tries'] >= self::MAX_TRIES) {
                delete_transient(self::pending_key($user->ID));
                self::json_error(__('Muitas tentativas com código incorreto. Comece a configuração de novo (um novo QR code será gerado).', 'unclutter-admin'), 429, ['restart' => true]);
            }
            set_transient(self::pending_key($user->ID), $pending, max(1, (int) $pending['expires'] - time()));
            self::json_error(__('Código incorreto. Confira se escaneou o QR code deste site e se o relógio do celular está certo.', 'unclutter-admin'));
        }

        $codes = self::activate($user->ID, $secret, $step);
        delete_transient(self::pending_key($user->ID));
        self::forget_devices($user->ID, true);
        $reconfigured = !empty($pending['reconfigure']);
        self::log(
            '2fa_enabled',
            $reconfigured ? sprintf('2FA reconfigurado por %s (novo aparelho)', $user->user_login) : sprintf('2FA ativado por %s', $user->user_login),
            ['source' => 'profile', 'reconfigured' => $reconfigured],
            'info',
            $user->ID
        );
        wp_send_json_success(['codes' => $codes]);
    }

    public function ajax_disable() {
        $user = self::guard_self();
        if (!self::is_active($user->ID)) {
            self::json_error(__('A verificação em duas etapas já está desativada.', 'unclutter-admin'));
        }
        if (self::is_required_for($user)) {
            self::json_error(__('A sua função exige a verificação em duas etapas. Use "Reconfigurar" para trocar de aparelho.', 'unclutter-admin'), 403);
        }
        self::verify_owner($user, self::posted('verify'), 'disable');
        self::wipe_user($user->ID);
        self::forget_devices($user->ID, true);
        self::log('2fa_disabled', sprintf('2FA desativado por %s', $user->user_login), [], 'warning', $user->ID);
        wp_send_json_success(['message' => __('Verificação em duas etapas desativada.', 'unclutter-admin')]);
    }

    public function ajax_regenerate_codes() {
        $user = self::guard_self();
        if (!self::is_active($user->ID)) {
            self::json_error(__('Ative a verificação em duas etapas primeiro.', 'unclutter-admin'));
        }
        // Códigos novos passam no verify_owner de Reconfigurar/Desativar: quem roubou a sessão
        // não pode gerá-los sem provar posse.
        self::verify_owner($user, self::posted('verify'), 'regenerate');
        $codes = self::replace_recovery_codes($user->ID);
        self::log('2fa_codes_regenerated', sprintf('Novos códigos de recuperação gerados por %s', $user->user_login), [], 'info', $user->ID);
        wp_send_json_success(['codes' => $codes]);
    }

    public function ajax_forget_devices() {
        $user = self::guard_self();
        self::forget_devices($user->ID, true);
        self::log('2fa_devices_forgotten', sprintf('Dispositivos lembrados esquecidos por %s', $user->user_login), [], 'info', $user->ID);
        wp_send_json_success(['message' => __('Dispositivos esquecidos. O próximo login em cada um vai pedir o código.', 'unclutter-admin')]);
    }

    // ============================================================
    // AJAX — administração
    // ============================================================

    public function ajax_admin_reset() {
        self::guard_admin();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado em guard_admin() na linha anterior.
        $target_id = isset($_POST['user_id']) ? absint($_POST['user_id']) : 0;
        $target = $target_id ? get_userdata($target_id) : false;
        if (!$target) {
            self::json_error(__('Usuário não encontrado.', 'unclutter-admin'), 404);
        }
        if ($target_id === get_current_user_id()) {
            // Na própria conta, o caminho é "Desativar"/"Reconfigurar" (que exigem o código ou a senha).
            self::json_error(__('Para a sua própria conta, use as opções da seção no seu perfil.', 'unclutter-admin'), 403);
        }
        if (!current_user_can('edit_user', $target_id)) {
            self::json_error(__('Sem permissão para editar este usuário.', 'unclutter-admin'), 403);
        }

        self::wipe_user($target_id);
        $admin = wp_get_current_user();
        self::log(
            '2fa_reset_by_admin',
            sprintf('2FA de %s redefinido por %s', $target->user_login, $admin->user_login),
            ['target' => $target->user_login, 'admin' => $admin->user_login],
            'warning',
            $target_id
        );
        if (class_exists('WPAT_Security') && method_exists('WPAT_Security', 'send_alert')) {
            try {
                WPAT_Security::send_alert(
                    /* translators: %s: nome de usuário da conta redefinida */
                    sprintf(__('2FA redefinido: %s', 'unclutter-admin'), $target->user_login),
                    sprintf(
                        /* translators: 1: administrador, 2: conta redefinida, 3: endereço do site, 4: IP */
                        __("O administrador %1\$s redefiniu a verificação em duas etapas da conta %2\$s em %3\$s.\nIP: %4\$s", 'unclutter-admin'),
                        $admin->user_login,
                        $target->user_login,
                        home_url('/'),
                        self::client_ip()
                    )
                );
            } catch (\Throwable $e) {
                // alerta é opcional
            }
        }
        $status = self::status_label($target);
        wp_send_json_success([
            'message' => __('2FA redefinido.', 'unclutter-admin'),
            'status'  => $status['key'] === 'none' ? __('Inativo', 'unclutter-admin') : $status['label'],
            'key'     => $status['key'],
        ]);
    }

    public function ajax_save_settings() {
        self::guard_admin();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verificado em guard_admin(); o array passa por sanitize_settings() campo a campo.
        $input = (isset($_POST['settings']) && is_array($_POST['settings'])) ? wp_unslash($_POST['settings']) : [];
        $settings = self::sanitize_settings($input, self::get_settings(), true);
        update_option(self::OPTION, $settings, true);
        self::$settings_cache = $settings;
        wp_send_json_success([
            'settings' => self::public_settings($settings),
            'stats'    => self::get_stats(),
            'message'  => __('Configurações salvas!', 'unclutter-admin'),
        ]);
    }

    /** Para a linha de estatísticas da aba Segurança. */
    public static function get_stats() {
        $settings = self::get_settings();
        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- só contagem (number=1) para a linha de estatísticas da aba Segurança, no admin.
        $active = new WP_User_Query([
            'meta_key'    => self::META_ENABLED,
            'meta_value'  => '1',
            'fields'      => 'ID',
            'number'      => 1,
            'count_total' => true,
        ]);
        $pending = 0;
        if (!empty($settings['required_all']) || !empty($settings['required_roles'])) {
            $pending_args = [
                'meta_query'  => [['key' => self::META_ENABLED, 'compare' => 'NOT EXISTS']],
                'fields'      => 'ID',
                'number'      => 1,
                'count_total' => true,
            ];
            if (empty($settings['required_all'])) {
                $pending_args['role__in'] = $settings['required_roles'];
            }
            $query = new WP_User_Query($pending_args);
            // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query
            $pending = (int) $query->get_total();
        }
        return ['active' => (int) $active->get_total(), 'pending' => $pending];
    }
}
