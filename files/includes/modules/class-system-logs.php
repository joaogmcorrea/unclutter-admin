<?php
/**
 * Módulo System Logs — registro de atividades, e-mails e erros PHP.
 *
 * Visão geral (o "porquê" das escolhas não óbvias fica nos comentários de cada bloco):
 * - Tabela própria {prefix}wpat_logs: options não servem para milhares de linhas
 *   com filtro, paginação e expurgo.
 * - Hooks registrados SÓ para o que está ligado nas configurações: com um grupo
 *   desligado o custo dele é zero (nem o callback é chamado).
 * - Erros PHP vão para um buffer em memória e só são gravados no shutdown. O handler
 *   pode disparar no meio de uma query do próprio $wpdb (warning do mysqli, por
 *   exemplo); gravar ali mesmo reentraria no $wpdb e corromperia o resultado da
 *   query que estava em andamento.
 * - Nada aqui pode quebrar o site: todo callback roda dentro de try/catch(Throwable)
 *   e falhas de banco são silenciosas (suppress_errors).
 * - API estática para outros módulos: WPAT_System_Logs::log().
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPAT_System_Logs {

    const DB_VERSION        = '1.0.0';
    const DB_VERSION_OPTION = 'wpat_logs_db_version';
    const OPTION            = 'wpat_logs';
    const TABLE             = 'wpat_logs';
    const CRON_HOOK         = 'wpat_logs_purge';
    const NONCE_ACTION      = 'wpat_logs';
    // Backoff quando o dbDelta falha: sem isto, um banco que recusa o CREATE TABLE
    // faria o dbDelta rodar em TODO request.
    const INSTALL_BACKOFF   = 'wpat_logs_install_failed';
    // Expurgo oportunista (além do cron diário, que depende de visitas): no máximo 1×/hora.
    const PURGE_THROTTLE    = 'wpat_logs_purge_throttle';

    const PER_PAGE     = 50;
    const EXPORT_CAP   = 50000;
    const EXPORT_CHUNK = 1000;

    const MAX_MESSAGE_CHARS      = 4000;
    const MAX_BODY_BYTES         = 102400;  // 100 KB de corpo de e-mail por registro
    const MAX_CONTEXT_BYTES      = 262144;  // 256 KB de JSON por registro
    const MAX_ERRORS_PER_REQUEST = 50;      // erros DISTINTOS por request (o resto é descartado)
    const DEDUPE_WINDOW          = 86400;   // 24h — literal porque DAY_IN_SECONDS pode não existir no harness
    const LOGIN_FAIL_WINDOW      = 3600;    // falhas de login do mesmo usuário + IP em 1h viram uma linha com contagem
    const PURGE_CHUNK            = 5000;    // ids por DELETE no corte por max_rows
    const PURGE_BUDGET           = 10;      // segundos de corte por execução (o resto fica para a próxima)

    const TYPES  = ['activity', 'email', 'error'];
    const LEVELS = ['info', 'notice', 'warning', 'error', 'critical'];

    // Tipos de erro que encerram o script. Valores literais: a constante E_STRICT é
    // deprecated no PHP 8.4+ e só referenciá-la já gera aviso. E_USER_ERROR e
    // E_RECOVERABLE_ERROR passam antes pelo set_error_handler, mas viram fatal quando
    // o handler devolve false — por isso entram aqui também.
    const FATAL_ERRNOS = [1, 4, 16, 64, 256, 4096]; // E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR

    private static $settings_cache = null;
    private static $table_ready = null;
    private static $writing = false;          // guarda de recursão do write()
    private static $flushing = false;         // guarda de recursão do flush de erros
    private static $previous_error_handler = null;
    private static $error_handlers_installed = false;
    private static $error_buffer = [];        // hash => dados do erro (gravados no shutdown)
    private static $fatal_captured = false;
    private static $seen = [];                // dedupe por request: "acao:objeto" => true
    private static $watched_options = null;   // option => 'core'|'wpat' (lookup O(1))
    private static $post_type_skip_cache = [];
    private static $purge_checked = false;    // expurgo oportunista já avaliado neste request

    /** Pilha de e-mails em andamento (wp_mail pode ser chamado dentro de wp_mail). */
    private $mail_stack = [];
    /** Snapshots tirados antes de exclusões/atualizações (o objeto some depois). */
    private $deleted_posts  = [];
    private $deleted_users  = [];
    private $plugin_names   = [];
    private $theme_names    = [];
    private $old_versions   = [];
    private $boot_wp_version = '';

    // ============================================================
    // BOOT
    // ============================================================

    public function __construct() {
        $this->boot_wp_version = isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '';

        $settings = self::get_settings();

        // Checagem barata (option autoload); dbDelta só roda quando a versão muda.
        self::maybe_install();

        // O mais cedo possível: este construtor roda no plugins_loaded (Core).
        if ($settings['error_enabled']) {
            self::install_error_handlers();
        }
        if ($settings['activity_enabled']) {
            $this->register_activity_hooks($settings);
        }
        if ($settings['email_enabled']) {
            $this->register_email_hooks();
        }

        add_action('init', [__CLASS__, 'maybe_schedule_purge']);
        add_action(self::CRON_HOOK, [__CLASS__, 'purge']);

        // Prioridade 20: depois do Core enfileirar o admin.css (mesma prioridade 10
        // rodaria ANTES dele, já que este módulo é construído antes do Core registrar
        // os próprios hooks).
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets'], 20);

        add_action('wp_ajax_wpat_logs_query',         [$this, 'ajax_query']);
        add_action('wp_ajax_wpat_logs_get_entry',     [$this, 'ajax_get_entry']);
        add_action('wp_ajax_wpat_logs_export',        [$this, 'ajax_export']);
        add_action('wp_ajax_wpat_logs_clear',         [$this, 'ajax_clear']);
        add_action('wp_ajax_wpat_logs_save_settings', [$this, 'ajax_save_settings']);
    }

    // ============================================================
    // CONFIGURAÇÕES
    // ============================================================

    public static function get_defaults() {
        return [
            'activity_enabled'              => true,
            'activity_auth'                 => true,
            'activity_content'              => true,
            'activity_users_plugins_themes' => true,
            'activity_settings'             => true,
            'email_enabled'                 => true,
            // Default ON por decisão explícita do owner (ver aviso na UI: e-mails de
            // redefinição de senha carregam links de acesso).
            'email_store_body'              => true,
            'error_enabled'                 => true,
            // Notices/deprecated são barulhentos demais para ficarem ligados por padrão.
            'error_include_notices'         => false,
            'retention_days'                => 90,
            'max_rows'                      => 50000,
            'anonymize_ip'                  => false,
        ];
    }

    private static function int_ranges() {
        return [
            'retention_days' => [1, 3650],
            'max_rows'       => [1000, 1000000],
        ];
    }

    /**
     * Sanitiza as configurações. Chave ausente no input mantém o valor atual — o JS
     * sempre manda tudo, mas um POST parcial não pode zerar o resto.
     *
     * @param mixed      $input
     * @param array|null $current
     * @return array
     */
    public static function sanitize_settings($input, $current = null) {
        $defaults = self::get_defaults();
        $ranges   = self::int_ranges();
        $input    = is_array($input) ? $input : [];

        if (is_array($current)) {
            // O "atual" também passa pelo sanitize (option editada à mão no banco).
            $base = [];
            foreach ($defaults as $key => $default) {
                $raw = array_key_exists($key, $current) ? $current[$key] : $default;
                if (is_bool($default)) {
                    $base[$key] = self::to_bool($raw);
                } else {
                    $base[$key] = self::clamp_int($raw, $ranges[$key][0], $ranges[$key][1], $default);
                }
            }
        } else {
            $base = $defaults;
        }

        $out = [];
        foreach ($defaults as $key => $default) {
            if (!array_key_exists($key, $input)) {
                $out[$key] = $base[$key];
                continue;
            }
            if (is_bool($default)) {
                $out[$key] = self::to_bool($input[$key]);
            } else {
                $out[$key] = self::clamp_int($input[$key], $ranges[$key][0], $ranges[$key][1], $base[$key]);
            }
        }
        return $out;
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

    // ============================================================
    // TABELA (dbDelta) + EXPURGO
    // ============================================================

    public static function table_name() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    private static function table_ready() {
        if (self::$table_ready === null) {
            self::$table_ready = function_exists('get_option')
                && get_option(self::DB_VERSION_OPTION) === self::DB_VERSION;
        }
        return self::$table_ready;
    }

    /** Para o template: a tabela existe e está na versão atual? */
    public static function is_ready() {
        return self::table_ready();
    }

    public static function maybe_install() {
        try {
            if (get_option(self::DB_VERSION_OPTION) === self::DB_VERSION) {
                self::$table_ready = true;
                return;
            }
            if (get_transient(self::INSTALL_BACKOFF)) {
                self::$table_ready = false;
                return;
            }
            self::install();
        } catch (\Throwable $e) {
            self::$table_ready = false;
        }
    }

    /**
     * Cria/atualiza a tabela. Sintaxe "à moda dbDelta" (dois espaços depois de
     * PRIMARY KEY, uma definição por linha, linhas KEY) e nada específico de engine,
     * para funcionar também no driver SQLite do WordPress Playground.
     */
    public static function install() {
        global $wpdb;
        $table           = self::table_name();
        $charset_collate = $wpdb->get_charset_collate();

        // created_at sem DEFAULT: '0000-00-00' quebra em MySQL com NO_ZERO_DATE e
        // o insert sempre informa o valor.
        $sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  type varchar(20) NOT NULL DEFAULT '',
  level varchar(10) NOT NULL DEFAULT 'info',
  action varchar(64) NOT NULL DEFAULT '',
  object_type varchar(32) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_login varchar(60) NOT NULL DEFAULT '',
  user_role varchar(64) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  message text NOT NULL,
  context longtext NULL,
  hash char(32) NULL DEFAULT NULL,
  count int(10) unsigned NOT NULL DEFAULT 1,
  last_seen datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY type_created (type,created_at),
  KEY user_id (user_id),
  KEY hash (hash)
) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $suppress = $wpdb->suppress_errors(true);
        dbDelta($sql);
        // Confere com um SELECT em vez de SHOW TABLES LIKE: o esc_like gera
        // "wp\_wpat\_logs" e um tradutor que não respeite o escape (SQLite) daria
        // "não existe" — e o backoff desligaria o módulo por 1h a cada tentativa.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- confere se a tabela própria de logs existe logo após o dbDelta; o nome vem de $wpdb->prefix + constante.
        $exists = $wpdb->query("SELECT 1 FROM {$table} LIMIT 1") !== false;
        $wpdb->suppress_errors($suppress);

        if ($exists) {
            update_option(self::DB_VERSION_OPTION, self::DB_VERSION, true);
            delete_transient(self::INSTALL_BACKOFF);
            self::$table_ready = true;
        } else {
            set_transient(self::INSTALL_BACKOFF, 1, HOUR_IN_SECONDS);
            self::$table_ready = false;
        }
    }

    public static function maybe_schedule_purge() {
        try {
            if (function_exists('wp_installing') && wp_installing()) {
                return;
            }
            if (!wp_next_scheduled(self::CRON_HOOK)) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
            }
        } catch (\Throwable $e) {
            // Agendamento falhou: tenta de novo no próximo request.
        }
    }

    /**
     * Aplica retenção (dias) e limite total de linhas. Roda no cron diário e logo
     * depois de salvar as configurações.
     *
     * Limite por id em vez de DELETE ... ORDER BY ... LIMIT: o SQLite do Playground
     * não aceita LIMIT em DELETE.
     */
    public static function purge() {
        try {
            if (!self::table_ready()) {
                return;
            }
            global $wpdb;
            $t        = self::table_name();
            $settings = self::get_settings();
            $cutoff   = gmdate('Y-m-d H:i:s', time() - ((int) $settings['retention_days'] * 86400));

            $state = self::db_state_save();
            // Erros usam a última ocorrência: um erro que ainda acontece não pode sumir
            // só porque apareceu pela primeira vez há muito tempo.
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- expurgo da tabela própria de logs do plugin, sem API do WP; o nome da tabela vem de $wpdb->prefix + constante (o placeholder %i exige WP 6.2+).
            // Falhas de login agrupadas também têm last_seen (as demais atividades e
            // e-mails têm NULL e caem no created_at).
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$t} WHERE (type <> 'error' AND COALESCE(last_seen, created_at) < %s) OR (type = 'error' AND COALESCE(last_seen, created_at) < %s)",
                $cutoff,
                $cutoff
            ));
            $threshold = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$t} ORDER BY id DESC LIMIT 1 OFFSET %d",
                (int) $settings['max_rows']
            ));
            if ($threshold > 0) {
                // Em faixas de id: baixar o limite de 1 milhão para mil apagaria tudo
                // num DELETE só (lock longo, timeout). Sem LIMIT no DELETE por causa do SQLite.
                $low      = (int) $wpdb->get_var("SELECT MIN(id) FROM {$t}");
                $deadline = microtime(true) + self::PURGE_BUDGET;
                while ($low > 0 && $low <= $threshold && microtime(true) < $deadline) {
                    $high = min($threshold, $low + self::PURGE_CHUNK - 1);
                    if ($wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE id >= %d AND id <= %d", $low, $high)) === false) {
                        break;
                    }
                    $low = $high + 1;
                }
            }
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            self::db_state_restore($state);
        } catch (\Throwable $e) {
            // Expurgo é best-effort.
        }
    }

    /**
     * Limpeza completa (espelhar em uninstall.php — lá o plugin não está carregado).
     */
    public static function uninstall_cleanup() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- limpeza no uninstall: remove a tabela própria de logs; o nome vem de $wpdb->prefix + constante.
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . self::TABLE);
        delete_option(self::OPTION);
        delete_option(self::DB_VERSION_OPTION);
        delete_transient(self::INSTALL_BACKOFF);
        delete_transient(self::PURGE_THROTTLE);
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    // ============================================================
    // API PÚBLICA
    // ============================================================

    /**
     * Grava um registro. Nunca lança exceção; devolve o id ou 0.
     *
     * @param string $type        activity|email|error
     * @param string $action      chave curta (ex.: 'snippet_imported')
     * @param string $message     texto legível (fica salvo como está, sem tradução)
     * @param array  $context     dados extras (salvos como JSON)
     * @param string $level       info|notice|warning|error|critical
     * @param string $object_type ex.: 'post', 'user', 'plugin'
     * @param int    $object_id
     * @return int
     */
    public static function log($type, $action, $message, array $context = [], $level = 'info', $object_type = '', $object_id = 0) {
        try {
            $type = (string) $type;
            if (!in_array($type, self::TYPES, true)) {
                return 0;
            }
            $settings = self::get_settings();
            if (empty($settings[$type . '_enabled'])) {
                return 0;
            }
            return self::write($type, $action, $message, $context, $level, $object_type, $object_id);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ============================================================
    // GRAVAÇÃO
    // ============================================================

    /**
     * @param WP_User|false|null $actor null = usuário atual; WP_User = esse usuário;
     *                                   false = ninguém (id 0).
     * @param array              $extra  colunas extras (hash, count, last_seen, created_at).
     */
    private static function write($type, $action, $message, array $context = [], $level = 'info', $object_type = '', $object_id = 0, $actor = null, array $extra = []) {
        if (self::$writing || !self::table_ready()) {
            return 0;
        }
        self::$writing = true;
        try {
            $snap = self::actor_snapshot($actor);
            if ($snap['id'] === 0 && !isset($context['_actor'])) {
                $context['_actor'] = self::is_system_request() ? 'system' : 'guest';
            }
            $now = gmdate('Y-m-d H:i:s');
            $row = [
                'created_at'  => $now,
                'type'        => $type,
                'level'       => in_array($level, self::LEVELS, true) ? $level : 'info',
                'action'      => self::cut(preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) $action), 64),
                'object_type' => self::cut(preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) $object_type), 32),
                'object_id'   => max(0, (int) $object_id),
                'user_id'     => $snap['id'],
                'user_login'  => self::cut($snap['login'], 60),
                'user_role'   => self::cut($snap['role'], 64),
                'ip'          => self::current_ip(),
                'message'     => self::clean_text($message, self::MAX_MESSAGE_CHARS),
                'context'     => self::encode_context($context),
                'hash'        => null,
                'count'       => 1,
                // Erros são ordenados/filtrados pela última ocorrência: nasce igual à criação.
                'last_seen'   => $type === 'error' ? $now : null,
            ];
            foreach ($extra as $key => $value) {
                if (array_key_exists($key, $row)) {
                    $row[$key] = $value;
                }
            }
            $id = self::insert_row($row);
            if ($id) {
                self::maybe_opportunistic_purge();
            }
            return $id;
        } catch (\Throwable $e) {
            return 0;
        } finally {
            self::$writing = false;
        }
    }

    /**
     * O cron diário só roda com visitas e um ataque de força bruta grava milhares de
     * linhas por hora: quem grava também agenda um expurgo avulso pelo WP-Cron, no
     * máximo 1×/hora (roda num request próprio, não atrasa o do visitante).
     */
    private static function maybe_opportunistic_purge() {
        if (self::$purge_checked || !function_exists('get_transient')) {
            return;
        }
        self::$purge_checked = true;
        if (get_transient(self::PURGE_THROTTLE)) {
            return;
        }
        set_transient(self::PURGE_THROTTLE, 1, 3600);
        // Pelo WP-Cron (request próprio), não no shutdown deste: o DELETE em lotes
        // pode levar segundos e atrasaria a resposta de um visitante.
        if (function_exists('wp_schedule_single_event')) {
            wp_schedule_single_event(time(), self::CRON_HOOK);
        }
    }

    private static function insert_row(array $row) {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) {
            return 0;
        }
        $formats = [];
        foreach ($row as $key => $value) {
            $formats[] = in_array($key, ['object_id', 'user_id', 'count'], true) ? '%d' : '%s';
        }
        $state = self::db_state_save();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- insert na tabela própria de logs do plugin, sem API do WP.
        $ok    = $wpdb->insert(self::table_name(), $row, $formats);
        $id    = $ok ? (int) $wpdb->insert_id : 0;
        self::db_state_restore($state);
        return $id;
    }

    private static function update_row($id, array $data) {
        global $wpdb;
        $id = (int) $id;
        if ($id <= 0 || !self::table_ready()) {
            return;
        }
        $formats = [];
        foreach ($data as $key => $value) {
            $formats[] = in_array($key, ['object_id', 'user_id', 'count'], true) ? '%d' : '%s';
        }
        $state = self::db_state_save();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabela própria de logs do plugin, sem API do WP; o nome da tabela vem de $wpdb->prefix + constante (o placeholder %i exige WP 6.2+).
        $wpdb->update(self::table_name(), $data, ['id' => $id], $formats, ['%d']);
        self::db_state_restore($state);
    }

    /**
     * Os hooks que gravam logs disparam no meio do fluxo de outros códigos que ainda
     * vão ler $wpdb->insert_id / rows_affected / last_error. Uma query nossa ali no
     * meio sobrescreveria esses valores — então salvamos e devolvemos o estado.
     * suppress_errors evita que uma falha nossa imprima HTML no meio de um JSON.
     */
    private static function db_state_save() {
        global $wpdb;
        return [
            'insert_id'     => $wpdb->insert_id,
            'rows_affected' => $wpdb->rows_affected,
            'num_rows'      => $wpdb->num_rows,
            'last_error'    => $wpdb->last_error,
            'last_query'    => $wpdb->last_query,
            'last_result'   => $wpdb->last_result,
            'suppress'      => $wpdb->suppress_errors(true),
        ];
    }

    private static function db_state_restore(array $state) {
        global $wpdb;
        $wpdb->insert_id     = $state['insert_id'];
        $wpdb->rows_affected = $state['rows_affected'];
        $wpdb->num_rows      = $state['num_rows'];
        $wpdb->last_error    = $state['last_error'];
        $wpdb->last_query    = $state['last_query'];
        $wpdb->last_result   = $state['last_result'];
        $wpdb->suppress_errors($state['suppress']);
    }

    // ============================================================
    // QUEM / DE ONDE
    // ============================================================

    private static function actor_snapshot($actor = null) {
        $snap = ['id' => 0, 'login' => '', 'role' => ''];
        if ($actor === false) {
            return $snap;
        }
        $user = ($actor instanceof WP_User) ? $actor : self::resolve_current_user();
        if ($user instanceof WP_User && $user->ID) {
            $roles         = array_values((array) $user->roles);
            $snap['id']    = (int) $user->ID;
            $snap['login'] = (string) $user->user_login;
            $snap['role']  = $roles ? (string) $roles[0] : '';
        }
        return $snap;
    }

    /**
     * Não força a descoberta do usuário antes do init: wp_get_current_user() cedo
     * demais fixa o usuário no global antes de plugins de autenticação (JWT,
     * application passwords etc.) registrarem seus filtros determine_current_user —
     * o request inteiro ficaria com o usuário errado por causa de um log.
     */
    private static function resolve_current_user() {
        if (isset($GLOBALS['current_user']) && $GLOBALS['current_user'] instanceof WP_User) {
            return $GLOBALS['current_user'];
        }
        if (function_exists('did_action') && did_action('init') && function_exists('wp_get_current_user')) {
            return wp_get_current_user();
        }
        return null;
    }

    private static function is_system_request() {
        return (function_exists('wp_doing_cron') && wp_doing_cron())
            || (defined('WP_CLI') && WP_CLI);
    }

    /**
     * Só REMOTE_ADDR: X-Forwarded-For e afins são cabeçalhos que qualquer cliente
     * pode forjar — num log de auditoria, um IP falso é pior que nenhum.
     */
    private static function current_ip() {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '';
        }
        $settings = self::get_settings();
        if (!empty($settings['anonymize_ip'])) {
            $ip = self::anonymize_ip($ip);
        }
        return substr($ip, 0, 45);
    }

    /**
     * IPv4 → x.x.x.0; IPv6 → primeiros 48 bits (/48). IPv4 mapeado em IPv6
     * (::ffff:a.b.c.d) é tratado como IPv4 — truncar em /48 zeraria tudo.
     */
    public static function anonymize_ip($ip) {
        $ip = trim((string) $ip);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts    = explode('.', $ip);
            $parts[3] = '0';
            return implode('.', $parts);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $m)) {
                return '::ffff:' . self::anonymize_ip($m[1]);
            }
            if (!function_exists('inet_pton') || !function_exists('inet_ntop')) {
                return '';
            }
            $bin = inet_pton($ip);
            if ($bin === false || strlen($bin) !== 16) {
                return '';
            }
            $out = inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10));
            return $out === false ? '' : $out;
        }
        return '';
    }

    // ============================================================
    // UTILITÁRIOS DE TEXTO
    // ============================================================

    private static function cut($text, $max) {
        $text = (string) $text;
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $max, 'UTF-8');
        }
        return substr($text, 0, $max);
    }

    /**
     * UTF-8 inválido faz o $wpdb recusar o INSERT inteiro (strip_invalid_text) —
     * nomes de usuário de tentativas de login e mensagens de erro vêm de fora.
     */
    private static function clean_text($text, $max) {
        $text = (string) $text;
        if (function_exists('wp_check_invalid_utf8')) {
            $text = wp_check_invalid_utf8($text, true);
        }
        // Remove caracteres de controle (mantém \t \n \r).
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        return self::cut((string) $text, $max);
    }

    private static function encode_context(array $context) {
        if (!$context) {
            return null;
        }
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        $json  = function_exists('wp_json_encode') ? wp_json_encode($context, $flags) : json_encode($context, $flags);
        if (is_string($json) && strlen($json) <= self::MAX_CONTEXT_BYTES) {
            return $json;
        }
        // Grande demais: o corpo do e-mail é quem costuma estourar — sai primeiro.
        // unset (e não '') para a recursão terminar: sem 'body', cai no marcador abaixo.
        if (array_key_exists('body', $context)) {
            unset($context['body']);
            $context['body_stored']  = false;
            $context['body_dropped'] = true;
            return self::encode_context($context);
        }
        return '{"_truncated":true}';
    }

    private static function value_to_text($value, $max = 200) {
        if (is_bool($value)) {
            $text = $value ? 'true' : 'false';
        } elseif ($value === null) {
            $text = '';
        } elseif (is_scalar($value)) {
            $text = (string) $value;
        } else {
            $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
            $text  = (string) (function_exists('wp_json_encode') ? wp_json_encode($value, $flags) : json_encode($value, $flags));
        }
        $text = self::clean_text($text, $max + 1);
        if ($text === '') {
            return '(vazio)';
        }
        if ((function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text)) > $max) {
            $text = self::cut($text, $max) . '…';
        }
        return $text;
    }

    /** Dedupe dentro do mesmo request (hooks que disparam duas vezes pro mesmo objeto). */
    private static function once($key) {
        if (isset(self::$seen[$key])) {
            return false;
        }
        self::$seen[$key] = true;
        return true;
    }

    private function guard(callable $fn) {
        try {
            $fn();
        } catch (\Throwable $e) {
            // Log nunca pode derrubar o request que está sendo registrado.
        }
    }

    // ============================================================
    // ERROS PHP
    // ============================================================

    /**
     * Instala o handler (encadeado) e o shutdown de fatais. Idempotente — pode ser
     * chamado mais cedo pelo arquivo principal do plugin, se desejado.
     */
    public static function install_error_handlers() {
        if (self::$error_handlers_installed) {
            return;
        }
        self::$error_handlers_installed = true;
        // Encadeia o handler anterior (Query Monitor, outro logger...). Ele continua
        // recebendo tudo, e o retorno dele decide se o tratamento padrão do PHP roda.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- o módulo Logs registra erros PHP por definição (opcional, ligado pelo admin); encadeia e devolve ao handler anterior.
        self::$previous_error_handler = set_error_handler([__CLASS__, 'handle_php_error']);
        register_shutdown_function([__CLASS__, 'on_shutdown']);
        // O handler de fatal do WP também é um shutdown function, registrado ANTES
        // do nosso. Se algum dia ele encerrar o script (drop-in php-error.php faz
        // die()), o nosso não roda — este filtro dispara dentro dele, antes da tela.
        add_filter('wp_php_error_args', [__CLASS__, 'on_wp_php_error'], 1, 2);
    }

    /**
     * set_error_handler. Repassa TODOS os argumentos recebidos ao handler anterior
     * (no PHP 7 vem um 5º, $errcontext) e devolve o resultado dele; sem anterior,
     * devolve false para o PHP seguir com o tratamento padrão (debug.log, display).
     */
    public static function handle_php_error($errno, $errstr = '', $errfile = '', $errline = 0) {
        $args = func_get_args();
        try {
            self::capture_php_error((int) $errno, (string) $errstr, (string) $errfile, (int) $errline, false);
        } catch (\Throwable $e) {
            // Nunca interferir no fluxo de erro de quem chamou.
        }
        if (self::$previous_error_handler && is_callable(self::$previous_error_handler)) {
            // Exceções do handler anterior (ex.: frameworks que convertem warning em
            // ErrorException) propagam de propósito — é o comportamento dele.
            return call_user_func_array(self::$previous_error_handler, $args);
        }
        return false;
    }

    private static function capture_php_error($errno, $errstr, $errfile, $errline, $is_fatal) {
        // Erros gerados enquanto gravamos (ou pelo próprio módulo) não entram: evita loop.
        if (self::$writing || self::$flushing || $errfile === __FILE__) {
            return;
        }
        // Respeita error_reporting(): pula o que foi silenciado com @ (no PHP 8 o @
        // não zera o nível, só tira os não-fatais — a máscara cobre os dois casos).
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall -- só LÊ a máscara atual para respeitar erros silenciados com @; não altera error_reporting.
        if (!$is_fatal && !(error_reporting() & $errno)) {
            return;
        }
        $settings = self::get_settings();
        if (empty($settings['error_enabled'])) {
            return;
        }
        $level = $is_fatal ? 'critical' : self::level_for_errno($errno);
        if ($level === 'notice' && empty($settings['error_include_notices'])) {
            return;
        }

        $rel  = self::relative_path($errfile);
        $hash = self::error_hash($errno, $rel, $errline, $errstr);

        if (isset(self::$error_buffer[$hash])) {
            self::$error_buffer[$hash]['count']++;
            if ($is_fatal) {
                self::$error_buffer[$hash]['level'] = 'critical';
            }
            return;
        }
        // Teto de erros DISTINTOS por request: um loop que gera mensagens diferentes
        // (ex.: com ids) não pode encher a memória nem a tabela.
        if (count(self::$error_buffer) >= self::MAX_ERRORS_PER_REQUEST) {
            return;
        }
        self::$error_buffer[$hash] = [
            'errno'   => $errno,
            'message' => $errstr,
            'file'    => $errfile,
            'rel'     => $rel,
            'line'    => $errline,
            'level'   => $level,
            'count'   => 1,
            'written' => 0,
            'id'      => 0,
            'time'    => gmdate('Y-m-d H:i:s'),
        ];
    }

    public static function on_shutdown() {
        try {
            self::capture_fatal(error_get_last());
            self::flush_errors();
            // Shutdown functions registradas DURANTE o shutdown vão pro fim da fila:
            // um segundo flush pega warnings gerados por shutdown functions de outros
            // plugins que rodam depois desta.
            register_shutdown_function([__CLASS__, 'flush_errors']);
        } catch (\Throwable $e) {
            // Nada a fazer no fim do request.
        }
    }

    /** Filtro wp_php_error_args (tela "erro crítico" do WP). Devolve $args intacto. */
    public static function on_wp_php_error($args, $error = null) {
        try {
            self::capture_fatal($error);
            self::flush_errors();
        } catch (\Throwable $e) {
            // Não atrapalhar a tela de erro do WP.
        }
        return $args;
    }

    private static function capture_fatal($error) {
        if (self::$fatal_captured || !is_array($error) || !isset($error['type'])) {
            return;
        }
        if (!in_array((int) $error['type'], self::FATAL_ERRNOS, true)) {
            return;
        }
        self::$fatal_captured = true;
        self::capture_php_error(
            (int) $error['type'],
            (string) ($error['message'] ?? ''),
            (string) ($error['file'] ?? ''),
            (int) ($error['line'] ?? 0),
            true
        );
    }

    /**
     * Grava o buffer de erros. Dedupe: mesmo hash nas últimas 24h → soma count e
     * atualiza last_seen em vez de inserir outra linha.
     */
    public static function flush_errors() {
        if (self::$flushing || !self::$error_buffer || !self::table_ready()) {
            return;
        }
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) {
            return;
        }
        self::$flushing = true;
        $state = null;
        try {
            $t     = self::table_name();
            $now   = gmdate('Y-m-d H:i:s');
            $state = self::db_state_save();

            foreach (self::$error_buffer as $hash => $err) {
                $delta = $err['count'] - $err['written'];
                if ($delta <= 0) {
                    continue;
                }
                $id = (int) $err['id'];
                if (!$id) {
                    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela própria de logs do plugin, sem API do WP; o nome da tabela vem de $wpdb->prefix + constante (o placeholder %i exige WP 6.2+).
                    $id = (int) $wpdb->get_var($wpdb->prepare(
                        "SELECT id FROM {$t} WHERE hash = %s AND type = 'error' AND COALESCE(last_seen, created_at) >= %s ORDER BY id DESC LIMIT 1",
                        $hash,
                        gmdate('Y-m-d H:i:s', time() - self::DEDUPE_WINDOW)
                    ));
                }
                if ($id) {
                    if ($err['level'] === 'critical') {
                        $wpdb->query($wpdb->prepare(
                            "UPDATE {$t} SET `count` = `count` + %d, last_seen = %s, level = 'critical' WHERE id = %d",
                            $delta,
                            $now,
                            $id
                        ));
                    } else {
                        $wpdb->query($wpdb->prepare(
                            "UPDATE {$t} SET `count` = `count` + %d, last_seen = %s WHERE id = %d",
                            $delta,
                            $now,
                            $id
                        ));
                    }
                    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                } else {
                    $component = self::component_from_path($err['file']);
                    $context   = [
                        'errno'     => self::errno_name($err['errno']),
                        'file'      => self::clean_text($err['rel'], 500),
                        'line'      => (int) $err['line'],
                        'component' => $component,
                        'url'       => self::request_path(),
                        'method'    => isset($_SERVER['REQUEST_METHOD']) ? self::cut(preg_replace('/[^A-Z]/', '', strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])))), 10) : '',
                        'via'       => self::request_context(),
                        'php'       => PHP_VERSION,
                    ];
                    // write() tem guarda própria ($writing); $flushing só barra a recursão aqui.
                    $id = self::write('error', self::errno_name($err['errno']), $err['message'], $context, $err['level'], 'php', 0, null, [
                        'hash'       => $hash,
                        'count'      => (int) $err['count'],
                        'created_at' => $err['time'],
                        'last_seen'  => $now,
                    ]);
                }
                self::$error_buffer[$hash]['id']      = $id;
                self::$error_buffer[$hash]['written'] = $err['count'];
            }
        } catch (\Throwable $e) {
            // Best-effort.
        } finally {
            if ($state) {
                self::db_state_restore($state);
            }
            self::$flushing = false;
        }
    }

    public static function level_for_errno($errno) {
        switch ((int) $errno) {
            case 1:     // E_ERROR
            case 4:     // E_PARSE
            case 16:    // E_CORE_ERROR
            case 64:    // E_COMPILE_ERROR
                return 'critical';
            case 256:   // E_USER_ERROR
            case 4096:  // E_RECOVERABLE_ERROR
                return 'error';
            case 8:     // E_NOTICE
            case 1024:  // E_USER_NOTICE
            case 2048:  // E_STRICT
            case 8192:  // E_DEPRECATED
            case 16384: // E_USER_DEPRECATED
                return 'notice';
            default:    // E_WARNING, E_CORE_WARNING, E_COMPILE_WARNING, E_USER_WARNING
                return 'warning';
        }
    }

    public static function errno_name($errno) {
        $map = [
            1     => 'E_ERROR',
            2     => 'E_WARNING',
            4     => 'E_PARSE',
            8     => 'E_NOTICE',
            16    => 'E_CORE_ERROR',
            32    => 'E_CORE_WARNING',
            64    => 'E_COMPILE_ERROR',
            128   => 'E_COMPILE_WARNING',
            256   => 'E_USER_ERROR',
            512   => 'E_USER_WARNING',
            1024  => 'E_USER_NOTICE',
            2048  => 'E_STRICT',
            4096  => 'E_RECOVERABLE_ERROR',
            8192  => 'E_DEPRECATED',
            16384 => 'E_USER_DEPRECATED',
        ];
        return $map[(int) $errno] ?? 'E_UNKNOWN';
    }

    public static function error_hash($errno, $relative_file, $line, $message) {
        return md5('error|' . (int) $errno . '|' . $relative_file . '|' . (int) $line . '|' . $message);
    }

    private static function normalize_path($path) {
        $path = str_replace('\\', '/', (string) $path);
        return (string) preg_replace('#/+#', '/', $path);
    }

    private static function default_dirs() {
        $content = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : (defined('ABSPATH') ? ABSPATH . 'wp-content' : '');
        return [
            'abspath' => defined('ABSPATH') ? ABSPATH : '',
            'content' => $content,
            'plugins' => defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : $content . '/plugins',
            'mu'      => defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : $content . '/mu-plugins',
            'themes'  => $content . '/themes',
        ];
    }

    /**
     * Caminho relativo ao ABSPATH (o sufixo "(N) : eval()'d code" é mantido —
     * ele diz em qual linha do arquivo o eval aconteceu).
     */
    public static function relative_path($file, $dirs = null) {
        $dirs = is_array($dirs) ? $dirs : self::default_dirs();
        $file = self::normalize_path($file);
        $abs  = rtrim(self::normalize_path($dirs['abspath']), '/') . '/';
        if ($abs !== '/' && strpos($file, $abs) === 0) {
            return substr($file, strlen($abs));
        }
        // wp-content fora do ABSPATH (Bedrock e afins).
        $content = rtrim(self::normalize_path($dirs['content']), '/') . '/';
        if ($content !== '/' && strpos($file, $content) === 0) {
            return 'wp-content/' . substr($file, strlen($content));
        }
        return $file;
    }

    /**
     * Componente de origem a partir do caminho: plugin:<slug>, mu-plugin:<slug>,
     * theme:<slug>, drop-in:<arquivo>, core, snippet, wp-content ou outro.
     */
    public static function component_from_path($file, $dirs = null) {
        $dirs = is_array($dirs) ? $dirs : self::default_dirs();
        $file = self::normalize_path($file);

        // Código executado via eval(): o caminho é "arquivo.php(123) : eval()'d code".
        if (preg_match('/^(.*)\(\d+\) : eval\(\)\'d code$/', $file, $m)) {
            $file = $m[1];
            // Snippets do próprio plugin rodam via eval() dentro de class-snippets.php.
            $snippets_file = '/includes/modules/class-snippets.php';
            if (substr($file, -strlen($snippets_file)) === $snippets_file) {
                return 'snippet';
            }
        }

        $checks = [
            'mu-plugin' => $dirs['mu'],
            'plugin'    => $dirs['plugins'],
            'theme'     => $dirs['themes'],
        ];
        foreach ($checks as $kind => $dir) {
            $dir = rtrim(self::normalize_path($dir), '/') . '/';
            if ($dir !== '/' && strpos($file, $dir) === 0) {
                $rest = substr($file, strlen($dir));
                $seg  = explode('/', $rest)[0];
                if ($seg === '') {
                    return 'outro';
                }
                if (strpos($rest, '/') === false) {
                    $seg = preg_replace('/\.php$/i', '', $seg); // plugin de arquivo único
                }
                return $kind . ':' . $seg;
            }
        }

        $content = rtrim(self::normalize_path($dirs['content']), '/') . '/';
        if ($content !== '/' && strpos($file, $content) === 0) {
            $rest = substr($file, strlen($content));
            return strpos($rest, '/') === false ? 'drop-in:' . $rest : 'wp-content';
        }

        $abs = rtrim(self::normalize_path($dirs['abspath']), '/') . '/';
        if ($abs !== '/' && strpos($file, $abs) === 0) {
            $rest = substr($file, strlen($abs));
            if (strpos($rest, 'wp-includes/') === 0 || strpos($rest, 'wp-admin/') === 0 || strpos($rest, '/') === false) {
                return 'core';
            }
        }
        return 'outro';
    }

    public static function component_label($component) {
        $component = (string) $component;
        if ($component === '') {
            return '';
        }
        // Rótulo calculado na exibição (o valor gravado é a chave): pode traduzir.
        // function_exists: função pública que o harness de teste chama sem WordPress.
        $fixed = [
            'core'       => function_exists('__') ? __('WordPress (core)', 'unclutter-admin') : 'WordPress (core)',
            'snippet'    => function_exists('__') ? __('Snippet (Unclutter Admin)', 'unclutter-admin') : 'Snippet (Unclutter Admin)',
            'wp-content' => 'wp-content',
            'outro'      => function_exists('__') ? __('Other', 'unclutter-admin') : 'Other',
        ];
        if (isset($fixed[$component])) {
            return $fixed[$component];
        }
        $parts = explode(':', $component, 2);
        $kinds = [
            'plugin'    => function_exists('__') ? __('Plugin', 'unclutter-admin') : 'Plugin',
            'mu-plugin' => function_exists('__') ? __('MU-plugin', 'unclutter-admin') : 'MU-plugin',
            'theme'     => function_exists('__') ? __('Theme', 'unclutter-admin') : 'Theme',
            'drop-in'   => function_exists('__') ? __('Drop-in', 'unclutter-admin') : 'Drop-in',
        ];
        if (count($parts) === 2 && isset($kinds[$parts[0]])) {
            return $kinds[$parts[0]] . ': ' . $parts[1];
        }
        return $component;
    }

    /** Caminho da URL sem query string (pode carregar tokens, ex.: ?key= do reset de senha). */
    private static function request_path() {
        if (empty($_SERVER['REQUEST_URI'])) {
            return '';
        }
        // esc_url_raw mantém os %xx do caminho (sanitize_text_field os removeria).
        $uri = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI']));
        $pos = strpos($uri, '?');
        if ($pos !== false) {
            $uri = substr($uri, 0, $pos);
        }
        return self::clean_text($uri, 300);
    }

    private static function request_context() {
        if (defined('WP_CLI') && WP_CLI) {
            return 'cli';
        }
        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            return 'cron';
        }
        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            return 'ajax';
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return 'rest';
        }
        if (function_exists('is_admin') && is_admin()) {
            return 'admin';
        }
        return 'frontend';
    }

    // ============================================================
    // ATIVIDADES — REGISTRO DOS HOOKS
    // ============================================================

    private function register_activity_hooks(array $s) {
        if ($s['activity_auth']) {
            add_action('wp_login',         [$this, 'on_login'], 10, 2);
            add_action('wp_logout',        [$this, 'on_logout'], 10, 1);
            add_action('wp_login_failed',  [$this, 'on_login_failed'], 10, 2);
            add_action('retrieve_password', [$this, 'on_retrieve_password'], 10, 1);
            // accepted_args = 1: o 2º argumento é a senha nova em texto puro — nem chega aqui.
            add_action('after_password_reset', [$this, 'on_password_reset'], 10, 1);
        }
        if ($s['activity_content']) {
            add_action('transition_post_status', [$this, 'on_transition_post_status'], 10, 3);
            add_action('post_updated',           [$this, 'on_post_updated'], 10, 3);
            add_action('untrashed_post',         [$this, 'on_untrashed_post'], 10, 1);
            add_action('before_delete_post',     [$this, 'on_before_delete_post'], 10, 1);
            add_action('deleted_post',           [$this, 'on_deleted_post'], 10, 1);
            add_action('add_attachment',         [$this, 'on_add_attachment'], 10, 1);
            add_action('edit_attachment',        [$this, 'on_edit_attachment'], 10, 1);
            add_action('delete_attachment',      [$this, 'on_delete_attachment'], 10, 1);
        }
        if ($s['activity_users_plugins_themes']) {
            add_action('user_register',             [$this, 'on_user_register'], 10, 1);
            add_action('delete_user',               [$this, 'on_delete_user'], 10, 1);
            add_action('deleted_user',              [$this, 'on_deleted_user'], 10, 2);
            add_action('set_user_role',             [$this, 'on_set_user_role'], 10, 3);
            add_action('profile_update',            [$this, 'on_profile_update'], 10, 2);
            add_action('activated_plugin',          [$this, 'on_activated_plugin'], 10, 2);
            add_action('deactivated_plugin',        [$this, 'on_deactivated_plugin'], 10, 2);
            add_action('delete_plugin',             [$this, 'on_delete_plugin'], 10, 1);
            add_action('deleted_plugin',            [$this, 'on_deleted_plugin'], 10, 2);
            add_filter('upgrader_pre_install',      [$this, 'on_upgrader_pre_install'], 10, 2);
            add_action('upgrader_process_complete', [$this, 'on_upgrader_process_complete'], 10, 2);
            add_action('switch_theme',              [$this, 'on_switch_theme'], 10, 3);
            add_action('delete_theme',              [$this, 'on_delete_theme'], 10, 1);
            add_action('deleted_theme',             [$this, 'on_deleted_theme'], 10, 2);
            add_action('_core_updated_successfully', [$this, 'on_core_updated'], 10, 1);
        }
        if ($s['activity_settings']) {
            add_action('updated_option', [$this, 'on_updated_option'], 10, 3);
            add_action('added_option',   [$this, 'on_added_option'], 10, 2);
        }
    }

    // ------------------------------------------------------------
    // Autenticação
    // ------------------------------------------------------------

    public function on_login($user_login, $user = null) {
        $this->guard(function () use ($user_login, $user) {
            if (!($user instanceof WP_User)) {
                $user = get_user_by('login', $user_login);
            }
            if (!$user) {
                return;
            }
            // No wp_login o usuário atual ainda NÃO é quem acabou de logar
            // (wp_signon só grava o cookie) — o ator vem do parâmetro.
            self::write('activity', 'login', sprintf(/* translators: %s: username */ __('Logged in: %s', 'unclutter-admin'), $user->user_login), [], 'info', 'user', $user->ID, $user);
        });
    }

    public function on_logout($user_id = 0) {
        $this->guard(function () use ($user_id) {
            // Desde o WP 5.5 o hook recebe o id; no momento dele o usuário atual já foi zerado.
            $user = $user_id ? get_userdata((int) $user_id) : null;
            if (!$user) {
                return;
            }
            self::write('activity', 'logout', sprintf(/* translators: %s: username */ __('Logged out: %s', 'unclutter-admin'), $user->user_login), [], 'info', 'user', $user->ID, $user);
        });
    }

    public function on_login_failed($username, $error = null) {
        $this->guard(function () use ($username, $error) {
            $username = self::clean_text(sanitize_text_field(wp_check_invalid_utf8((string) $username, true)), 100);
            $code     = (is_object($error) && method_exists($error, 'get_error_code')) ? (string) $error->get_error_code() : '';
            $target   = false;
            if ($username !== '') {
                $target = get_user_by('login', $username);
                if (!$target && function_exists('is_email') && is_email($username)) {
                    $target = get_user_by('email', $username);
                }
            }
            // Força bruta: cada tentativa virava uma linha. Mesmo usuário + IP dentro
            // da janela soma 'count' e atualiza last_seen, como os erros PHP.
            $hash = md5('login_failed|' . strtolower($username) . '|' . self::current_ip());
            if (self::bump_login_failed($hash, $username)) {
                return;
            }
            $now = gmdate('Y-m-d H:i:s');
            self::write(
                'activity',
                'login_failed',
                sprintf(/* translators: %s: username */ __('Failed login for "%s"', 'unclutter-admin'), $username),
                [
                    'username'    => $username,
                    'error_code'  => self::cut($code, 64),
                    'user_exists' => (bool) $target,
                ],
                'warning',
                'user',
                $target ? $target->ID : 0,
                null,
                ['hash' => $hash, 'count' => 1, 'last_seen' => $now]
            );
        });
    }

    /** Soma uma tentativa à linha recente do mesmo usuário + IP. false = não havia (grava nova). */
    private static function bump_login_failed($hash, $username) {
        if (self::$writing || !self::table_ready()) {
            return false;
        }
        global $wpdb;
        $t     = self::table_name();
        $state = self::db_state_save();
        try {
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela própria de logs do plugin, sem API do WP; o nome da tabela vem de $wpdb->prefix + constante (o placeholder %i exige WP 6.2+).
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT id, `count` FROM {$t} WHERE hash = %s AND type = 'activity' AND action = 'login_failed' AND created_at >= %s ORDER BY id DESC LIMIT 1",
                $hash,
                gmdate('Y-m-d H:i:s', time() - self::LOGIN_FAIL_WINDOW)
            ));
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        } finally {
            self::db_state_restore($state);
        }
        if (!$row) {
            return false;
        }
        // Soma no próprio UPDATE (tentativas simultâneas não perdem incremento) e lê o
        // valor de volta para o texto.
        $state = self::db_state_save();
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela própria de logs do plugin; nome da tabela = $wpdb->prefix + constante.
            $wpdb->query($wpdb->prepare("UPDATE {$t} SET `count` = `count` + 1, last_seen = %s WHERE id = %d", gmdate('Y-m-d H:i:s'), (int) $row->id));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- idem.
            $count = (int) $wpdb->get_var($wpdb->prepare("SELECT `count` FROM {$t} WHERE id = %d", (int) $row->id));
        } finally {
            self::db_state_restore($state);
        }
        self::update_row((int) $row->id, [
            // Gravado no idioma de quem gerou o evento, como as demais mensagens do log.
            'message' => self::clean_text(sprintf(/* translators: 1: username, 2: number of attempts */ __('Failed login for "%1$s" (%2$d attempts)', 'unclutter-admin'), $username, max(2, $count)), self::MAX_MESSAGE_CHARS),
        ]);
        return true;
    }

    public function on_retrieve_password($user_login) {
        $this->guard(function () use ($user_login) {
            $login = self::clean_text(sanitize_text_field(wp_check_invalid_utf8((string) $user_login, true)), 100);
            $user  = get_user_by('login', $login);
            self::write('activity', 'password_reset_requested', sprintf(/* translators: %s: username */ __('Password reset requested for %s', 'unclutter-admin'), $login), ['username' => $login], 'notice', 'user', $user ? $user->ID : 0);
        });
    }

    public function on_password_reset($user) {
        $this->guard(function () use ($user) {
            if (!($user instanceof WP_User)) {
                return;
            }
            // Pelo link de redefinição ninguém está logado: o ator é o próprio usuário.
            $current = self::resolve_current_user();
            $actor   = ($current instanceof WP_User && $current->ID) ? null : $user;
            self::write('activity', 'password_reset', sprintf(/* translators: %s: username */ __('Password was reset: %s', 'unclutter-admin'), $user->user_login), [], 'notice', 'user', $user->ID, $actor);
        });
    }

    // ------------------------------------------------------------
    // Conteúdo e mídia
    // ------------------------------------------------------------

    /**
     * Post types que não são "conteúdo" e só gerariam ruído. Além da lista fixa,
     * pula tipos registrados com show_ui = false (o plugin dono os marcou como
     * internos — ex.: acf-field gera um post por campo), exceto os da allowlist.
     * Snippets SEMPRE entram: rodam código, é o que mais importa auditar.
     */
    private static function skip_post_type($post_type) {
        $post_type = (string) $post_type;
        if (isset(self::$post_type_skip_cache[$post_type])) {
            return self::$post_type_skip_cache[$post_type];
        }
        $always_log = ['wpat_snippet', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_block', 'custom_css'];
        $ignored    = [
            'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'wp_global_styles',
            'user_request', 'wp_font_face', 'wp_font_family', 'scheduled-action',
            // Pedidos (armazenamento legado do WooCommerce) são criados por clientes e
            // gateways, não por quem administra — e o Woo já tem notas de pedido.
            'shop_order', 'shop_order_refund', 'shop_order_placehold',
        ];
        if (in_array($post_type, $always_log, true)) {
            $skip = false;
        } elseif (in_array($post_type, $ignored, true)) {
            $skip = true;
        } else {
            $obj  = function_exists('get_post_type_object') ? get_post_type_object($post_type) : null;
            $skip = ($obj && empty($obj->show_ui));
        }
        /**
         * Permite incluir/excluir post types do registro de atividades.
         *
         * @param bool   $skip
         * @param string $post_type
         */
        $skip = (bool) apply_filters('wpat_logs_skip_post_type', $skip, $post_type);
        self::$post_type_skip_cache[$post_type] = $skip;
        return $skip;
    }

    private static function skip_post($post) {
        if (!($post instanceof WP_Post)) {
            return true;
        }
        if (defined('WP_IMPORTING') && WP_IMPORTING) {
            return true; // import em massa geraria uma linha por post
        }
        if ($post->post_type === 'attachment') {
            return true; // mídia tem hooks próprios
        }
        if (wp_is_post_revision($post) || wp_is_post_autosave($post)) {
            return true;
        }
        return self::skip_post_type($post->post_type);
    }

    private static function post_type_label($post_type) {
        $obj = function_exists('get_post_type_object') ? get_post_type_object($post_type) : null;
        if ($obj && !empty($obj->labels->singular_name)) {
            return (string) $obj->labels->singular_name;
        }
        return (string) $post_type;
    }

    private static function post_title($post) {
        $title = isset($post->post_title) ? trim(wp_strip_all_tags((string) $post->post_title)) : '';
        return $title === '' ? __('(no title)', 'unclutter-admin') : self::cut($title, 200);
    }

    /**
     * Mapeia uma transição de status para UMA ação significativa.
     * Devolve [ação, verbo, nível] ou null.
     */
    public static function transition_action($new_status, $old_status, $post_type) {
        $fresh = in_array($old_status, ['new', 'auto-draft'], true);

        if ($new_status === 'trash') {
            return ['post_trashed', __('moved to the trash', 'unclutter-admin'), 'notice'];
        }
        if ($post_type === 'wpat_snippet') {
            // Para snippets, "publicado" = ativo (o engine só executa publish).
            if ($new_status === 'publish') {
                return ['snippet_activated', __('activated', 'unclutter-admin'), 'notice'];
            }
            if ($new_status === 'wpat-error') {
                return ['snippet_error', __('deactivated by an error', 'unclutter-admin'), 'warning'];
            }
            if ($old_status === 'publish') {
                return ['snippet_deactivated', __('deactivated', 'unclutter-admin'), 'notice'];
            }
            if ($fresh) {
                return ['post_created', __('created (inactive)', 'unclutter-admin'), 'info'];
            }
            return ['post_status_changed', sprintf(/* translators: 1: old status, 2: new status */ __('status changed from %1$s to %2$s', 'unclutter-admin'), $old_status, $new_status), 'info'];
        }
        if ($new_status === 'publish') {
            return ['post_published', __('published', 'unclutter-admin'), 'info'];
        }
        if ($new_status === 'future') {
            return ['post_scheduled', __('scheduled', 'unclutter-admin'), 'info'];
        }
        if ($new_status === 'private') {
            return ['post_private', __('published as private', 'unclutter-admin'), 'info'];
        }
        if (in_array($old_status, ['publish', 'private'], true)) {
            return ['post_unpublished', sprintf(/* translators: %s: new status */ __('unpublished (now: %s)', 'unclutter-admin'), $new_status), 'notice'];
        }
        if ($new_status === 'pending') {
            return ['post_pending', __('submitted for review', 'unclutter-admin'), 'info'];
        }
        if ($new_status === 'draft' && $fresh) {
            return ['post_created', __('created as a draft', 'unclutter-admin'), 'info'];
        }
        return ['post_status_changed', sprintf(/* translators: 1: old status, 2: new status */ __('status changed from %1$s to %2$s', 'unclutter-admin'), $old_status, $new_status), 'info'];
    }

    public function on_transition_post_status($new_status, $old_status, $post) {
        // Sai antes do guard: este hook dispara em TODO save (inclusive sem mudança).
        if ($new_status === $old_status || $new_status === 'auto-draft' || $new_status === 'inherit') {
            return;
        }
        $this->guard(function () use ($new_status, $old_status, $post) {
            // Saindo da lixeira: o untrashed_post registra (evita linha duplicada).
            if ($old_status === 'trash' || self::skip_post($post)) {
                return;
            }
            $map = self::transition_action($new_status, $old_status, $post->post_type);
            if (!$map || !self::once($map[0] . ':' . $post->ID)) {
                return;
            }
            $title = self::post_title($post);
            self::write(
                'activity',
                $map[0],
                sprintf('%s "%s" %s', self::post_type_label($post->post_type), $title, $map[1]),
                [
                    'post_type' => $post->post_type,
                    'title'     => $title,
                    'from'      => (string) $old_status,
                    'to'        => (string) $new_status,
                ],
                $map[2],
                $post->post_type,
                $post->ID
            );
        });
    }

    /**
     * Campos alterados entre duas versões de um post (sim/não — sem os valores).
     */
    public static function post_changes($before, $after) {
        $fields = [
            'title'   => 'post_title',
            'content' => 'post_content',
            'excerpt' => 'post_excerpt',
            'status'  => 'post_status',
            'slug'    => 'post_name',
            'author'  => 'post_author',
            'date'    => 'post_date',
            'parent'  => 'post_parent',
        ];
        $changes = [];
        foreach ($fields as $key => $prop) {
            $a = isset($before->$prop) ? (string) $before->$prop : '';
            $b = isset($after->$prop) ? (string) $after->$prop : '';
            $changes[$key] = ($a !== $b);
        }
        return $changes;
    }

    public function on_post_updated($post_id, $after, $before) {
        $this->guard(function () use ($post_id, $after, $before) {
            if (!($after instanceof WP_Post) || !($before instanceof WP_Post) || self::skip_post($after)) {
                return;
            }
            // Só edição de conteúdo JÁ publicado; mudanças de status são do
            // transition_post_status (assim cada save gera uma linha só).
            if ($before->post_status !== $after->post_status || !in_array($after->post_status, ['publish', 'private'], true)) {
                return;
            }
            $changes = self::post_changes($before, $after);
            // Nada relevante mudou (ex.: o 2º save do meta-box-loader do Gutenberg).
            if (!array_filter($changes)) {
                return;
            }
            if (!self::once('post_updated:' . $post_id)) {
                return;
            }
            $is_snippet = $after->post_type === 'wpat_snippet';
            $labels     = [
                'title'   => __('title', 'unclutter-admin'),
                'content' => $is_snippet ? __('code', 'unclutter-admin') : __('content', 'unclutter-admin'),
                'excerpt' => $is_snippet ? __('description', 'unclutter-admin') : __('excerpt', 'unclutter-admin'),
                'status'  => 'status',
                'slug'    => 'slug',
                'author'  => __('author', 'unclutter-admin'),
                'date'    => __('date', 'unclutter-admin'),
                'parent'  => __('parent', 'unclutter-admin'),
            ];
            $changed = [];
            foreach ($changes as $key => $did) {
                if ($did) {
                    $changed[] = $labels[$key];
                }
            }
            $title   = self::post_title($after);
            $context = [
                'post_type' => $after->post_type,
                'title'     => $title,
                'changed'   => $changes,
            ];
            if ($changes['title']) {
                $context['title_before'] = self::post_title($before);
            }
            self::write(
                'activity',
                'post_updated',
                sprintf(/* translators: 1: content type, 2: title, 3: changed fields */ __('%1$s "%2$s" edited (changed: %3$s)', 'unclutter-admin'), self::post_type_label($after->post_type), $title, implode(', ', $changed)),
                $context,
                $is_snippet && $changes['content'] ? 'notice' : 'info',
                $after->post_type,
                $after->ID
            );
        });
    }

    public function on_untrashed_post($post_id) {
        $this->guard(function () use ($post_id) {
            $post = get_post($post_id);
            if (!$post || self::skip_post($post) || !self::once('post_untrashed:' . $post_id)) {
                return;
            }
            $title = self::post_title($post);
            self::write(
                'activity',
                'post_untrashed',
                sprintf(/* translators: 1: content type, 2: title */ __('%1$s "%2$s" restored from the trash', 'unclutter-admin'), self::post_type_label($post->post_type), $title),
                ['post_type' => $post->post_type, 'title' => $title, 'to' => $post->post_status],
                'info',
                $post->post_type,
                $post->ID
            );
        });
    }

    public function on_before_delete_post($post_id) {
        $this->guard(function () use ($post_id) {
            $post = get_post($post_id);
            if (!$post || self::skip_post($post)) {
                return;
            }
            // Snapshot: no deleted_post o post já não existe mais.
            $this->deleted_posts[(int) $post_id] = [
                'post_type' => $post->post_type,
                'title'     => self::post_title($post),
                'status'    => $post->post_status,
            ];
        });
    }

    public function on_deleted_post($post_id) {
        $this->guard(function () use ($post_id) {
            $post_id = (int) $post_id;
            if (!isset($this->deleted_posts[$post_id])) {
                return;
            }
            $snap = $this->deleted_posts[$post_id];
            unset($this->deleted_posts[$post_id]);
            self::write(
                'activity',
                'post_deleted',
                sprintf(/* translators: 1: content type, 2: title */ __('%1$s "%2$s" permanently deleted', 'unclutter-admin'), self::post_type_label($snap['post_type']), $snap['title']),
                $snap,
                'warning',
                $snap['post_type'],
                $post_id
            );
        });
    }

    private static function attachment_context($post) {
        $file = function_exists('get_attached_file') ? get_attached_file($post->ID) : '';
        return [
            'title' => self::post_title($post),
            'file'  => $file ? self::cut(wp_basename($file), 200) : '',
            'mime'  => self::cut((string) $post->post_mime_type, 100),
        ];
    }

    public function on_add_attachment($post_id) {
        $this->guard(function () use ($post_id) {
            $post = get_post($post_id);
            if (!$post || (defined('WP_IMPORTING') && WP_IMPORTING) || !self::once('media_uploaded:' . $post_id)) {
                return;
            }
            $ctx = self::attachment_context($post);
            self::write('activity', 'media_uploaded', sprintf(/* translators: %s: file name */ __('Media uploaded: %s', 'unclutter-admin'), $ctx['file'] ?: $ctx['title']), $ctx, 'info', 'attachment', $post->ID);
        });
    }

    public function on_edit_attachment($post_id) {
        $this->guard(function () use ($post_id) {
            // Upload + ajuste no mesmo request = "enviada", não "editada".
            if (isset(self::$seen['media_uploaded:' . $post_id]) || !self::once('media_edited:' . $post_id)) {
                return;
            }
            $post = get_post($post_id);
            if (!$post) {
                return;
            }
            $ctx = self::attachment_context($post);
            self::write('activity', 'media_edited', sprintf(/* translators: %s: media title */ __('Media edited: %s', 'unclutter-admin'), $ctx['title']), $ctx, 'info', 'attachment', $post->ID);
        });
    }

    public function on_delete_attachment($post_id) {
        $this->guard(function () use ($post_id) {
            $post = get_post($post_id);
            if (!$post || !self::once('media_deleted:' . $post_id)) {
                return;
            }
            $ctx = self::attachment_context($post);
            self::write('activity', 'media_deleted', sprintf(/* translators: %s: file name */ __('Media deleted: %s', 'unclutter-admin'), $ctx['file'] ?: $ctx['title']), $ctx, 'warning', 'attachment', $post->ID);
        });
    }

    // ------------------------------------------------------------
    // Usuários
    // ------------------------------------------------------------

    private static function role_name($role) {
        $role = (string) $role;
        if ($role === '') {
            return '';
        }
        $roles = function_exists('wp_roles') ? wp_roles() : null;
        if ($roles && isset($roles->role_names[$role])) {
            return function_exists('translate_user_role') ? translate_user_role($roles->role_names[$role]) : $roles->role_names[$role];
        }
        return $role;
    }

    private static function first_role($user) {
        $roles = ($user instanceof WP_User) ? array_values((array) $user->roles) : [];
        return $roles ? (string) $roles[0] : '';
    }

    public function on_user_register($user_id) {
        $this->guard(function () use ($user_id) {
            $user = get_userdata((int) $user_id);
            if (!$user) {
                return;
            }
            $role = self::first_role($user);
            self::write(
                'activity',
                'user_created',
                sprintf(/* translators: 1: username, 2: role */ __('User created: %1$s (%2$s)', 'unclutter-admin'), $user->user_login, self::role_name($role) ?: __('no role', 'unclutter-admin')),
                ['login' => $user->user_login, 'email' => $user->user_email, 'role' => $role],
                'notice',
                'user',
                $user->ID
            );
        });
    }

    public function on_delete_user($user_id) {
        $this->guard(function () use ($user_id) {
            $user = get_userdata((int) $user_id);
            if ($user) {
                $this->deleted_users[(int) $user_id] = [
                    'login' => $user->user_login,
                    'email' => $user->user_email,
                    'role'  => self::first_role($user),
                ];
            }
        });
    }

    public function on_deleted_user($user_id, $reassign = null) {
        $this->guard(function () use ($user_id, $reassign) {
            $user_id = (int) $user_id;
            $snap    = $this->deleted_users[$user_id] ?? ['login' => '#' . $user_id, 'email' => '', 'role' => ''];
            unset($this->deleted_users[$user_id]);
            $message = sprintf(/* translators: %s: username */ __('User deleted: %s', 'unclutter-admin'), $snap['login']);
            if ($reassign) {
                $to                 = get_userdata((int) $reassign);
                $snap['reassign_to'] = $to ? $to->user_login : '#' . (int) $reassign;
                $message           .= sprintf(/* translators: %s: username */ __(' (content transferred to %s)', 'unclutter-admin'), $snap['reassign_to']);
            }
            self::write('activity', 'user_deleted', $message, $snap, 'warning', 'user', $user_id);
        });
    }

    public function on_set_user_role($user_id, $role, $old_roles = []) {
        $this->guard(function () use ($user_id, $role, $old_roles) {
            $old_roles = array_values((array) $old_roles);
            // Sem função anterior = criação do usuário (o user_register já registra a função).
            if (!$old_roles || ($old_roles === [(string) $role])) {
                return;
            }
            $user = get_userdata((int) $user_id);
            if (!$user || !self::once('user_role_changed:' . $user_id)) {
                return;
            }
            $from = implode(', ', array_map([__CLASS__, 'role_name'], $old_roles));
            self::write(
                'activity',
                'user_role_changed',
                sprintf(/* translators: 1: username, 2: old role, 3: new role */ __('Role of %1$s changed: %2$s → %3$s', 'unclutter-admin'), $user->user_login, $from, self::role_name($role) ?: __('none', 'unclutter-admin')),
                ['from' => $old_roles, 'to' => (string) $role],
                'notice',
                'user',
                $user->ID
            );
        });
    }

    public function on_profile_update($user_id, $old_user_data = null) {
        $this->guard(function () use ($user_id, $old_user_data) {
            $new = get_userdata((int) $user_id);
            if (!$new || !($old_user_data instanceof WP_User)) {
                return;
            }
            $fields = [
                'user_email'    => __('email', 'unclutter-admin'),
                'display_name'  => __('display name', 'unclutter-admin'),
                'user_url'      => 'site',
                'user_nicename' => 'slug',
            ];
            $changed = [];
            $context = [];
            $password_changed = false;
            foreach ($fields as $field => $label) {
                if ((string) $old_user_data->$field !== (string) $new->$field) {
                    $changed[] = $label;
                }
            }
            if ((string) $old_user_data->user_email !== (string) $new->user_email) {
                // Troca de e-mail é o passo clássico de sequestro de conta: vale guardar de/para.
                $context['email_from'] = (string) $old_user_data->user_email;
                $context['email_to']   = (string) $new->user_email;
            }
            // Só o FATO de a senha ter mudado (comparação de hash) — nunca valores.
            if ((string) $old_user_data->user_pass !== (string) $new->user_pass) {
                $password_changed = true;
                $changed[]        = __('password', 'unclutter-admin');
            }
            // Fora das telas de perfil, wp_update_user sem mudança visível (plugins
            // sincronizando dados) seria ruído. Nas telas, metas (nome, bio...) também contam.
            $on_profile_screen = isset($GLOBALS['pagenow']) && in_array($GLOBALS['pagenow'], ['profile.php', 'user-edit.php'], true);
            if (!$changed && !$on_profile_screen) {
                return;
            }
            // Save que só trocou a função: o set_user_role já gerou a linha.
            if (!$changed && isset(self::$seen['user_role_changed:' . $user_id])) {
                return;
            }
            if (!self::once('user_updated:' . $user_id)) {
                return;
            }
            $context['changed'] = $changed;
            self::write(
                'activity',
                'user_updated',
                $changed
                    /* translators: 1: username, 2: changed fields */
                    ? sprintf(__('Profile of %1$s updated (changed: %2$s)', 'unclutter-admin'), $new->user_login, implode(', ', $changed))
                    /* translators: %s: username */
                    : sprintf(__('Profile of %s updated', 'unclutter-admin'), $new->user_login),
                $context,
                $password_changed || isset($context['email_to']) ? 'notice' : 'info',
                'user',
                $new->ID
            );
        });
    }

    // ------------------------------------------------------------
    // Plugins, temas e core
    // ------------------------------------------------------------

    private static function plugin_data($plugin_file) {
        $plugin_file = (string) $plugin_file;
        $path        = (defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : '') . '/' . $plugin_file;
        if (!function_exists('get_plugin_data') && defined('ABSPATH') && file_exists(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ($plugin_file !== '' && function_exists('get_plugin_data') && is_readable($path) && is_file($path)) {
            // $translate = false: não carregar textdomain de terceiros só pra logar.
            $data = get_plugin_data($path, false, false);
            return [
                'name'    => !empty($data['Name']) ? (string) $data['Name'] : $plugin_file,
                'version' => !empty($data['Version']) ? (string) $data['Version'] : '',
            ];
        }
        return ['name' => $plugin_file, 'version' => ''];
    }

    public function on_activated_plugin($plugin, $network_wide = false) {
        $this->guard(function () use ($plugin, $network_wide) {
            $data = self::plugin_data($plugin);
            self::write('activity', 'plugin_activated', sprintf(/* translators: %s: plugin name */ __('Plugin activated: %s', 'unclutter-admin'), $data['name']), ['plugin' => (string) $plugin, 'name' => $data['name'], 'version' => $data['version'], 'network' => (bool) $network_wide], 'notice', 'plugin', 0);
        });
    }

    public function on_deactivated_plugin($plugin, $network_wide = false) {
        $this->guard(function () use ($plugin, $network_wide) {
            $data = self::plugin_data($plugin);
            self::write('activity', 'plugin_deactivated', sprintf(/* translators: %s: plugin name */ __('Plugin deactivated: %s', 'unclutter-admin'), $data['name']), ['plugin' => (string) $plugin, 'name' => $data['name'], 'version' => $data['version'], 'network' => (bool) $network_wide], 'notice', 'plugin', 0);
        });
    }

    public function on_delete_plugin($plugin_file) {
        $this->guard(function () use ($plugin_file) {
            // Snapshot do nome: depois do deleted_plugin os arquivos não existem mais.
            $this->plugin_names[(string) $plugin_file] = self::plugin_data($plugin_file);
        });
    }

    public function on_deleted_plugin($plugin_file, $deleted = true) {
        $this->guard(function () use ($plugin_file, $deleted) {
            $data = $this->plugin_names[(string) $plugin_file] ?? ['name' => (string) $plugin_file, 'version' => ''];
            if ($deleted) {
                self::write('activity', 'plugin_deleted', sprintf(/* translators: %s: plugin name */ __('Plugin deleted: %s', 'unclutter-admin'), $data['name']), ['plugin' => (string) $plugin_file, 'name' => $data['name'], 'version' => $data['version']], 'warning', 'plugin', 0);
            } else {
                self::write('activity', 'plugin_deleted', sprintf(/* translators: %s: plugin name */ __('Could not delete the plugin %s', 'unclutter-admin'), $data['name']), ['plugin' => (string) $plugin_file, 'name' => $data['name'], 'failed' => true], 'error', 'plugin', 0);
            }
        });
    }

    /**
     * Filtro: guarda a versão ANTIGA antes da instalação sobrescrever os arquivos
     * (no upgrader_process_complete só existe a nova). Devolve $response intacto.
     */
    public function on_upgrader_pre_install($response, $hook_extra = []) {
        $this->guard(function () use ($hook_extra) {
            if (!is_array($hook_extra)) {
                return;
            }
            if (!empty($hook_extra['plugin'])) {
                $data = self::plugin_data($hook_extra['plugin']);
                $this->old_versions['plugin:' . $hook_extra['plugin']] = $data['version'];
            }
            if (!empty($hook_extra['theme']) && function_exists('wp_get_theme')) {
                $theme = wp_get_theme((string) $hook_extra['theme']);
                $this->old_versions['theme:' . $hook_extra['theme']] = $theme->exists() ? (string) $theme->get('Version') : '';
            }
        });
        return $response;
    }

    public function on_upgrader_process_complete($upgrader, $hook_extra = []) {
        $this->guard(function () use ($upgrader, $hook_extra) {
            if (!is_array($hook_extra)) {
                return;
            }
            $type   = $hook_extra['type'] ?? '';
            $action = $hook_extra['action'] ?? '';
            // Core: _core_updated_successfully (só dispara em sucesso, com a versão).
            // Traduções: atualizam sozinhas o tempo todo — ruído.
            if (!in_array($type, ['plugin', 'theme'], true) || !in_array($action, ['install', 'update'], true)) {
                return;
            }
            $result = is_object($upgrader) && property_exists($upgrader, 'result') ? $upgrader->result : null;
            $failed = function_exists('is_wp_error') && is_wp_error($result);
            $items  = [];

            if ($action === 'install') {
                if ($type === 'plugin') {
                    $file = (is_object($upgrader) && method_exists($upgrader, 'plugin_info')) ? $upgrader->plugin_info() : '';
                    if ($file) {
                        $data    = self::plugin_data($file);
                        $items[] = ['slug' => (string) $file, 'name' => $data['name'], 'from' => '', 'to' => $data['version']];
                    }
                } else {
                    $theme = (is_object($upgrader) && method_exists($upgrader, 'theme_info')) ? $upgrader->theme_info() : false;
                    if ($theme instanceof WP_Theme) {
                        $items[] = ['slug' => $theme->get_stylesheet(), 'name' => (string) $theme->get('Name'), 'from' => '', 'to' => (string) $theme->get('Version')];
                    }
                }
                if (!$items && is_array($result) && !empty($result['destination_name'])) {
                    $items[] = ['slug' => (string) $result['destination_name'], 'name' => (string) $result['destination_name'], 'from' => '', 'to' => ''];
                }
            } else {
                $key  = $type === 'plugin' ? 'plugins' : 'themes';
                $one  = $type === 'plugin' ? 'plugin' : 'theme';
                $list = !empty($hook_extra[$key]) ? (array) $hook_extra[$key] : (!empty($hook_extra[$one]) ? [$hook_extra[$one]] : []);
                foreach ($list as $slug) {
                    $slug = (string) $slug;
                    if ($type === 'plugin') {
                        $data = self::plugin_data($slug);
                        $name = $data['name'];
                        $to   = $data['version'];
                    } else {
                        $theme = function_exists('wp_get_theme') ? wp_get_theme($slug) : null;
                        $name  = ($theme && $theme->exists()) ? (string) $theme->get('Name') : $slug;
                        $to    = ($theme && $theme->exists()) ? (string) $theme->get('Version') : '';
                    }
                    $items[] = ['slug' => $slug, 'name' => $name, 'from' => (string) ($this->old_versions[$type . ':' . $slug] ?? ''), 'to' => $to];
                }
            }
            if (!$items && !$failed) {
                return;
            }

            $parts = [];
            foreach ($items as $item) {
                $ver = '';
                if ($item['from'] !== '' && $item['to'] !== '' && $item['from'] !== $item['to']) {
                    $ver = sprintf(' (%s → %s)', $item['from'], $item['to']);
                } elseif ($item['to'] !== '') {
                    $ver = ' ' . $item['to'];
                }
                $parts[] = $item['name'] . $ver;
            }
            $what = [
                'plugin:install' => count($items) > 1 ? __('Plugins installed', 'unclutter-admin') : __('Plugin installed', 'unclutter-admin'),
                'plugin:update'  => count($items) > 1 ? __('Plugins updated', 'unclutter-admin') : __('Plugin updated', 'unclutter-admin'),
                'theme:install'  => count($items) > 1 ? __('Themes installed', 'unclutter-admin') : __('Theme installed', 'unclutter-admin'),
                'theme:update'   => count($items) > 1 ? __('Themes updated', 'unclutter-admin') : __('Theme updated', 'unclutter-admin'),
            ][$type . ':' . $action];
            $message = $what . ': ' . ($parts ? implode(', ', $parts) : '—');
            $context = ['items' => $items];
            if ($failed) {
                $message          = __('Possible failure: ', 'unclutter-admin') . $message;
                $context['error'] = self::clean_text($result->get_error_message(), 500);
            }
            self::write('activity', $type . '_' . ($action === 'install' ? 'installed' : 'updated'), $message, $context, $failed ? 'error' : 'notice', $type, 0);
        });
    }

    public function on_switch_theme($new_name, $new_theme = null, $old_theme = null) {
        $this->guard(function () use ($new_name, $new_theme, $old_theme) {
            $old = ($old_theme instanceof WP_Theme) ? (string) $old_theme->get('Name') : '';
            self::write(
                'activity',
                'theme_switched',
                $old !== '' ? sprintf(/* translators: 1: old theme, 2: new theme */ __('Theme changed: %1$s → %2$s', 'unclutter-admin'), $old, $new_name) : sprintf(/* translators: %s: theme name */ __('Theme activated: %s', 'unclutter-admin'), $new_name),
                [
                    'from' => ($old_theme instanceof WP_Theme) ? $old_theme->get_stylesheet() : '',
                    'to'   => ($new_theme instanceof WP_Theme) ? $new_theme->get_stylesheet() : (string) $new_name,
                ],
                'notice',
                'theme',
                0
            );
        });
    }

    public function on_delete_theme($stylesheet) {
        $this->guard(function () use ($stylesheet) {
            $theme = function_exists('wp_get_theme') ? wp_get_theme((string) $stylesheet) : null;
            $this->theme_names[(string) $stylesheet] = ($theme && $theme->exists()) ? (string) $theme->get('Name') : (string) $stylesheet;
        });
    }

    public function on_deleted_theme($stylesheet, $deleted = true) {
        $this->guard(function () use ($stylesheet, $deleted) {
            $name = $this->theme_names[(string) $stylesheet] ?? (string) $stylesheet;
            self::write(
                'activity',
                'theme_deleted',
                $deleted ? sprintf(/* translators: %s: theme name */ __('Theme deleted: %s', 'unclutter-admin'), $name) : sprintf(/* translators: %s: theme name */ __('Could not delete the theme %s', 'unclutter-admin'), $name),
                ['theme' => (string) $stylesheet, 'name' => $name, 'failed' => !$deleted],
                $deleted ? 'warning' : 'error',
                'theme',
                0
            );
        });
    }

    public function on_core_updated($new_version) {
        $this->guard(function () use ($new_version) {
            $from = $this->boot_wp_version;
            self::write(
                'activity',
                'core_updated',
                $from !== '' && $from !== (string) $new_version
                    ? sprintf(/* translators: 1: old version, 2: new version */ __('WordPress updated: %1$s → %2$s', 'unclutter-admin'), $from, $new_version)
                    : sprintf(/* translators: %s: version */ __('WordPress updated to %s', 'unclutter-admin'), $new_version),
                ['from' => $from, 'to' => (string) $new_version],
                'notice',
                'core',
                0
            );
        });
    }

    // ------------------------------------------------------------
    // Configurações
    // ------------------------------------------------------------

    /**
     * Options do core vigiadas. Só os nomes: o on_updated_option consulta a lista em TODA
     * gravação de option, às vezes antes de o WordPress carregar as traduções. Nome novo
     * entra aqui e em core_setting_labels().
     */
    private static function core_setting_names() {
        return [
            'blogname', 'blogdescription', 'siteurl', 'home', 'admin_email', 'new_admin_email',
            'users_can_register', 'default_role', 'timezone_string', 'gmt_offset', 'date_format',
            'time_format', 'start_of_week', 'WPLANG', 'posts_per_page', 'posts_per_rss', 'show_on_front',
            'page_on_front', 'page_for_posts', 'blog_public', 'default_comment_status',
            'comment_registration', 'comment_moderation', 'permalink_structure', 'category_base', 'tag_base',
            'thumbnail_size_w', 'thumbnail_size_h', 'thumbnail_crop', 'medium_size_w', 'medium_size_h',
            'large_size_w', 'large_size_h', 'uploads_use_yearmonth_folders',
        ];
    }

    /** Configurações do core vigiadas (rótulos = nomes das telas de Configurações). */
    public static function core_setting_labels() {
        return [
            'blogname'                      => __('Site title', 'unclutter-admin'),
            'blogdescription'               => __('Tagline', 'unclutter-admin'),
            'siteurl'                       => __('WordPress Address (URL)', 'unclutter-admin'),
            'home'                          => __('Site Address (URL)', 'unclutter-admin'),
            'admin_email'                   => __('Administration email address', 'unclutter-admin'),
            'new_admin_email'               => __('New administration email address (pending)', 'unclutter-admin'),
            'users_can_register'            => __('Anyone can register', 'unclutter-admin'),
            'default_role'                  => __('New user default role', 'unclutter-admin'),
            'timezone_string'               => __('Timezone', 'unclutter-admin'),
            'gmt_offset'                    => __('Timezone (UTC±)', 'unclutter-admin'),
            'date_format'                   => __('Date format', 'unclutter-admin'),
            'time_format'                   => __('Time format', 'unclutter-admin'),
            'start_of_week'                 => __('Week starts on', 'unclutter-admin'),
            'WPLANG'                        => __('Site language', 'unclutter-admin'),
            'posts_per_page'                => __('Blog pages show at most', 'unclutter-admin'),
            'posts_per_rss'                 => __('Syndication feeds show the most recent', 'unclutter-admin'),
            'show_on_front'                 => __('Your homepage displays', 'unclutter-admin'),
            'page_on_front'                 => __('Homepage', 'unclutter-admin'),
            'page_for_posts'                => __('Posts page', 'unclutter-admin'),
            'blog_public'                   => __('Search engine visibility', 'unclutter-admin'),
            'default_comment_status'        => __('Allow comments on new posts', 'unclutter-admin'),
            'comment_registration'          => __('Users must be logged in to comment', 'unclutter-admin'),
            'comment_moderation'            => __('Comments must be manually approved', 'unclutter-admin'),
            'permalink_structure'           => __('Permalink structure', 'unclutter-admin'),
            'category_base'                 => __('Category base', 'unclutter-admin'),
            'tag_base'                      => __('Tag base', 'unclutter-admin'),
            'thumbnail_size_w'              => __('Thumbnail width', 'unclutter-admin'),
            'thumbnail_size_h'              => __('Thumbnail height', 'unclutter-admin'),
            'thumbnail_crop'                => __('Thumbnail crop', 'unclutter-admin'),
            'medium_size_w'                 => __('Medium size width', 'unclutter-admin'),
            'medium_size_h'                 => __('Medium size height', 'unclutter-admin'),
            'large_size_w'                  => __('Large size width', 'unclutter-admin'),
            'large_size_h'                  => __('Large size height', 'unclutter-admin'),
            'uploads_use_yearmonth_folders' => __('Organize uploads into month- and year-based folders', 'unclutter-admin'),
        ];
    }

    public static function wpat_option_names() {
        return [
            'wpat_admin_panel',
            'wpat_utilities',
            'wpat_menu_editor',
            'wpat_menu_editor_smart',
            'wpat_smart_rename_enabled',
            'wpat_images',
            'wpat_logs',
            'wpat_security',
            'wpat_2fa',
        ];
    }

    private static function watched_options() {
        if (self::$watched_options === null) {
            self::$watched_options = [];
            foreach (self::core_setting_names() as $name) {
                self::$watched_options[$name] = 'core';
            }
            foreach (self::wpat_option_names() as $name) {
                self::$watched_options[$name] = 'wpat';
            }
        }
        return self::$watched_options;
    }

    /** Normaliza tipos (true/1/"1") para a comparação não acusar mudança fantasma. */
    private static function normalize_for_compare($value) {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::normalize_for_compare($v);
            }
            return $out;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($value === null) {
            return '';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        return serialize($value);
    }

    /**
     * Chaves de 1º nível que mudaram entre dois arrays de option.
     */
    public static function diff_option_keys($old, $new) {
        $old  = is_array($old) ? $old : [];
        $new  = is_array($new) ? $new : [];
        $keys = array_unique(array_merge(array_keys($old), array_keys($new)));
        $out  = [];
        foreach ($keys as $key) {
            $in_old = array_key_exists($key, $old);
            $in_new = array_key_exists($key, $new);
            if (!$in_old || !$in_new || self::normalize_for_compare($old[$key]) !== self::normalize_for_compare($new[$key])) {
                $out[] = (string) $key;
            }
        }
        return $out;
    }

    public function on_updated_option($option, $old_value, $value) {
        // Dispara para TODA option (inclusive transients): o lookup precisa ser O(1)
        // e acontecer antes de qualquer outra coisa.
        $watched = self::watched_options();
        if (!isset($watched[$option])) {
            return;
        }
        $this->guard(function () use ($option, $old_value, $value, $watched) {
            $this->log_option_change($option, $old_value, $value, $watched[$option], true);
        });
    }

    public function on_added_option($option, $value) {
        $watched = self::watched_options();
        if (!isset($watched[$option])) {
            return;
        }
        // added_option: primeira gravação (ex.: WPLANG, new_admin_email, wpat_logs).
        $this->guard(function () use ($option, $value, $watched) {
            $this->log_option_change($option, null, $value, $watched[$option], false);
        });
    }

    private function log_option_change($option, $old_value, $value, $kind, $existed) {
        if ($kind === 'wpat') {
            if (is_array($old_value) || is_array($value)) {
                $keys = self::diff_option_keys($old_value, $value);
                if (!$keys) {
                    return;
                }
                // Só as chaves: valores do plugin podem ser grandes (menu inteiro) e
                // não precisam ficar duplicados no log.
                $message = sprintf(/* translators: 1: option name, 2: changed fields */ __('Unclutter Admin setting changed (%1$s): %2$s', 'unclutter-admin'), $option, implode(', ', $keys));
                $context = ['option' => $option, 'changed_keys' => $keys];
            } else {
                // Options escalares do plugin (wpat_smart_rename_enabled) são flags.
                $from = self::to_bool($old_value) ? __('on', 'unclutter-admin') : __('off', 'unclutter-admin');
                $to   = self::to_bool($value) ? __('on', 'unclutter-admin') : __('off', 'unclutter-admin');
                if ($existed && $from === $to) {
                    return;
                }
                $message = sprintf(/* translators: 1: option name, 2: old value, 3: new value */ __('Unclutter Admin setting changed (%1$s): %2$s → %3$s', 'unclutter-admin'), $option, $from, $to);
                $context = ['option' => $option, 'from' => $from, 'to' => $to];
            }
            self::write('activity', 'wpat_settings_updated', $message, $context, 'notice', 'option', 0);
            return;
        }

        if ($existed && self::normalize_for_compare($old_value) === self::normalize_for_compare($value)) {
            return;
        }
        $labels  = self::core_setting_labels();
        $from    = $existed ? self::value_to_text($old_value) : __('(not set)', 'unclutter-admin');
        $to      = self::value_to_text($value);
        $message = sprintf(/* translators: 1: setting name, 2: old value, 3: new value */ __('Setting "%1$s" changed: %2$s → %3$s', 'unclutter-admin'), $labels[$option] ?? $option, $from, $to);
        self::write('activity', 'setting_updated', $message, ['option' => $option, 'from' => $from, 'to' => $to], 'notice', 'option', 0);
    }

    // ============================================================
    // E-MAILS
    // ============================================================

    private function register_email_hooks() {
        // Prioridade máxima: queremos os argumentos FINAIS, depois de todo plugin mexer.
        add_filter('wp_mail',          [$this, 'filter_wp_mail'], PHP_INT_MAX, 1);
        add_filter('pre_wp_mail',      [$this, 'filter_pre_wp_mail'], PHP_INT_MAX, 2);
        add_action('phpmailer_init',   [$this, 'on_phpmailer_init'], PHP_INT_MAX, 1);
        add_action('wp_mail_succeeded', [$this, 'on_mail_succeeded'], 10, 1);
        add_action('wp_mail_failed',   [$this, 'on_mail_failed'], 10, 1);
    }

    private static function normalize_list($value) {
        if (is_string($value)) {
            $value = $value === '' ? [] : explode(',', $value);
        }
        $out = [];
        foreach ((array) $value as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $item = trim(self::clean_text($item, 320));
            if ($item !== '') {
                $out[] = $item;
            }
        }
        return array_slice($out, 0, 100);
    }

    private static function normalize_headers($headers) {
        if (is_string($headers)) {
            $headers = preg_split('/\r\n|\r|\n/', $headers);
        }
        $out = [];
        foreach ((array) $headers as $key => $header) {
            if (!is_scalar($header)) {
                continue;
            }
            // Aceita também o formato associativo ['Content-Type' => 'text/html'].
            $line = is_string($key) ? $key . ': ' . $header : (string) $header;
            $line = trim(self::clean_text($line, 1000));
            if ($line !== '') {
                $out[] = $line;
            }
        }
        return array_slice($out, 0, 100);
    }

    private static function normalize_attachments($attachments) {
        if (is_string($attachments)) {
            $attachments = preg_split('/\r\n|\r|\n/', $attachments);
        }
        $out = [];
        foreach ((array) $attachments as $file) {
            if (!is_scalar($file) || trim((string) $file) === '') {
                continue;
            }
            // Só o nome do arquivo: o caminho no servidor não interessa a quem lê o log.
            $out[] = self::cut(wp_basename((string) $file), 200);
        }
        return array_slice($out, 0, 50);
    }

    private static function headers_say_html(array $headers) {
        foreach ($headers as $line) {
            if (stripos($line, 'content-type:') === 0 && stripos($line, 'text/html') !== false) {
                return true;
            }
        }
        return false;
    }

    public function filter_wp_mail($atts) {
        try {
            if (!is_array($atts)) {
                return $atts;
            }
            $headers = self::normalize_headers($atts['headers'] ?? []);
            $body    = is_scalar($atts['message'] ?? '') ? (string) ($atts['message'] ?? '') : '';
            $subject = self::clean_text(is_scalar($atts['subject'] ?? '') ? (string) ($atts['subject'] ?? '') : '', 500);
            $context = [
                'status'      => 'pending',
                'to'          => self::normalize_list($atts['to'] ?? []),
                'headers'     => $headers,
                'attachments' => self::normalize_attachments($atts['attachments'] ?? []),
                'is_html'     => self::headers_say_html($headers) || stripos($body, '<html') !== false,
                'body_stored' => false,
            ];
            $settings = self::get_settings();
            if (!empty($settings['email_store_body'])) {
                $context['body_stored'] = true;
                if (strlen($body) > self::MAX_BODY_BYTES) {
                    $body                      = substr($body, 0, self::MAX_BODY_BYTES);
                    $context['body_truncated'] = true;
                }
                $context['body'] = self::clean_text($body, self::MAX_BODY_BYTES);
            }
            $id = self::write('email', 'email_pending', $subject !== '' ? $subject : __('(no subject)', 'unclutter-admin'), $context, 'info', 'email', 0);
            // Empilha mesmo com id 0 para manter a pilha alinhada com os hooks de resultado.
            $this->mail_stack[] = ['id' => $id, 'context' => $context];
        } catch (\Throwable $e) {
            // Nunca atrapalhar o envio.
        }
        return $atts;
    }

    /**
     * pre_wp_mail (WP 5.7+): plugins de SMTP/API que fazem o envio sozinhos devolvem
     * algo não-nulo e o wp_mail para aqui — nenhum hook de resultado dispara depois.
     */
    public function filter_pre_wp_mail($return, $atts = null) {
        if ($return === null) {
            return $return;
        }
        try {
            $entry = array_pop($this->mail_stack);
            if ($entry) {
                $entry['context']['status'] = $return ? 'external' : 'blocked';
                self::update_mail_row($entry, $return ? 'email_external' : 'email_blocked', $return ? 'info' : 'warning');
            }
        } catch (\Throwable $e) {
            // Nunca atrapalhar o envio.
        }
        return $return;
    }

    /** Lê (sem alterar) o tipo de conteúdo final e o remetente efetivo. */
    public function on_phpmailer_init($phpmailer) {
        try {
            $last = count($this->mail_stack) - 1;
            if ($last < 0 || !is_object($phpmailer)) {
                return;
            }
            $ctx = &$this->mail_stack[$last]['context'];
            if (isset($phpmailer->ContentType)) {
                $ctx['content_type'] = self::cut((string) $phpmailer->ContentType, 100);
                if (stripos($ctx['content_type'], 'text/html') !== false) {
                    $ctx['is_html'] = true;
                }
            }
            if (!empty($phpmailer->From)) {
                $ctx['from'] = self::clean_text(trim(($phpmailer->FromName ?? '') . ' <' . $phpmailer->From . '>'), 320);
            }
            unset($ctx);
        } catch (\Throwable $e) {
            // Nunca atrapalhar o envio.
        }
    }

    public function on_mail_succeeded($mail_data = []) {
        try {
            $entry = array_pop($this->mail_stack);
            if ($entry) {
                $entry['context']['status'] = 'sent';
                self::update_mail_row($entry, 'email_sent', 'info');
            }
        } catch (\Throwable $e) {
            // Nunca atrapalhar o envio.
        }
    }

    public function on_mail_failed($error) {
        try {
            $message = (is_object($error) && method_exists($error, 'get_error_message')) ? (string) $error->get_error_message() : '';
            $entry   = array_pop($this->mail_stack);
            if ($entry) {
                $entry['context']['status'] = 'failed';
                $entry['context']['error']  = self::clean_text($message, 1000);
                self::update_mail_row($entry, 'email_failed', 'error');
                return;
            }
            // Sem linha pendente: um plugin que substitui o wp_mail() disparou o hook
            // sem passar pelo filtro — registra com o que vier nos dados do erro.
            $data = (is_object($error) && method_exists($error, 'get_error_data')) ? $error->get_error_data() : [];
            $data = is_array($data) ? $data : [];
            self::write(
                'email',
                'email_failed',
                self::clean_text(is_scalar($data['subject'] ?? '') ? (string) ($data['subject'] ?? '') : '', 500) ?: __('(no subject)', 'unclutter-admin'),
                [
                    'status'      => 'failed',
                    'to'          => self::normalize_list($data['to'] ?? []),
                    'headers'     => self::normalize_headers($data['headers'] ?? []),
                    'attachments' => self::normalize_attachments($data['attachments'] ?? []),
                    'error'       => self::clean_text($message, 1000),
                    'body_stored' => false,
                ],
                'error',
                'email',
                0
            );
        } catch (\Throwable $e) {
            // Nunca atrapalhar o envio.
        }
    }

    private static function update_mail_row(array $entry, $action, $level) {
        if (empty($entry['id'])) {
            return;
        }
        self::update_row((int) $entry['id'], [
            'action'  => $action,
            'level'   => $level,
            'context' => self::encode_context($entry['context']),
        ]);
    }

    // ============================================================
    // ASSETS
    // ============================================================

    private static function asset_version($relative_path) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $full = WPAT_PATH . $relative_path;
            if (file_exists($full)) {
                return (string) filemtime($full);
            }
        }
        return defined('WPAT_VERSION') ? WPAT_VERSION : self::DB_VERSION;
    }

    public function enqueue_assets($hook) {
        if ($hook !== 'toplevel_page_unclutter-admin') {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- leitura da aba atual só para decidir se carrega os assets; não altera estado.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        if ($tab !== 'logs') {
            return;
        }

        wp_enqueue_style('wpat-logs', WPAT_URL . 'assets/css/logs.css', [], self::asset_version('assets/css/logs.css'));
        wp_enqueue_script('wpat-logs', WPAT_URL . 'assets/js/logs.js', ['jquery'], self::asset_version('assets/js/logs.js'), true);
        wp_localize_script('wpat-logs', 'wpatLogs', self::js_config());
    }

    public static function get_type_labels() {
        return [
            'activity' => __('Activity', 'unclutter-admin'),
            'email'    => __('Emails', 'unclutter-admin'),
            'error'    => __('Errors', 'unclutter-admin'),
        ];
    }

    public static function level_labels() {
        return [
            'info'     => __('Info', 'unclutter-admin'),
            'notice'   => __('Notice', 'unclutter-admin'),
            'warning'  => __('Warning', 'unclutter-admin'),
            'error'    => __('Error', 'unclutter-admin'),
            'critical' => __('Critical', 'unclutter-admin'),
        ];
    }

    public static function action_labels() {
        return [
            'activity' => [
                'login'                    => __('Login', 'unclutter-admin'),
                'logout'                   => __('Logout', 'unclutter-admin'),
                'login_failed'             => __('Failed login', 'unclutter-admin'),
                'security_lockout'         => __('IP blocked (brute force)', 'unclutter-admin'),
                'security_unlock'          => __('IP unblocked', 'unclutter-admin'),
                'security_integrity_issue' => __('Core file changed', 'unclutter-admin'),
                'security_integrity_error' => __('Integrity check failed', 'unclutter-admin'),
                'security_breached_password' => __('Breached password detected', 'unclutter-admin'),
                'security_hibp_unavailable' => __('Breached password service unavailable', 'unclutter-admin'),
                '2fa_enabled'              => __('2FA turned on', 'unclutter-admin'),
                '2fa_disabled'             => __('2FA turned off', 'unclutter-admin'),
                '2fa_reset_by_admin'       => __('2FA reset by admin', 'unclutter-admin'),
                '2fa_failed'               => __('Wrong 2FA code', 'unclutter-admin'),
                '2fa_recovery_used'        => __('Recovery code used', 'unclutter-admin'),
                '2fa_enrollment_forced'    => __('2FA setup required', 'unclutter-admin'),
                '2fa_codes_regenerated'    => __('Recovery codes generated', 'unclutter-admin'),
                '2fa_devices_forgotten'    => __('Remembered devices forgotten', 'unclutter-admin'),
                '2fa_xmlrpc_blocked'       => __('XML-RPC blocked (2FA)', 'unclutter-admin'),
                '2fa_error'                => __('2FA error', 'unclutter-admin'),
                'password_reset_requested' => __('Password reset requested', 'unclutter-admin'),
                'password_reset'           => __('Password reset', 'unclutter-admin'),
                'post_created'             => __('Content created', 'unclutter-admin'),
                'post_published'           => __('Published', 'unclutter-admin'),
                'post_scheduled'           => __('Scheduled', 'unclutter-admin'),
                'post_private'             => __('Published as private', 'unclutter-admin'),
                'post_pending'             => __('Submitted for review', 'unclutter-admin'),
                'post_unpublished'         => __('Unpublished', 'unclutter-admin'),
                'post_status_changed'      => __('Status changed', 'unclutter-admin'),
                'post_updated'             => __('Content edited', 'unclutter-admin'),
                'post_trashed'             => __('Moved to trash', 'unclutter-admin'),
                'post_untrashed'           => __('Restored from trash', 'unclutter-admin'),
                'post_deleted'             => __('Permanently deleted', 'unclutter-admin'),
                'snippet_activated'        => __('Snippet activated', 'unclutter-admin'),
                'snippet_deactivated'      => __('Snippet deactivated', 'unclutter-admin'),
                'snippet_error'            => __('Snippet deactivated by an error', 'unclutter-admin'),
                'media_uploaded'           => __('Media uploaded', 'unclutter-admin'),
                'media_edited'             => __('Media edited', 'unclutter-admin'),
                'media_deleted'            => __('Media deleted', 'unclutter-admin'),
                'user_created'             => __('User created', 'unclutter-admin'),
                'user_deleted'             => __('User deleted', 'unclutter-admin'),
                'user_role_changed'        => __('Role changed', 'unclutter-admin'),
                'user_updated'             => __('Profile updated', 'unclutter-admin'),
                'plugin_activated'         => __('Plugin activated', 'unclutter-admin'),
                'plugin_deactivated'       => __('Plugin deactivated', 'unclutter-admin'),
                'plugin_installed'         => __('Plugin installed', 'unclutter-admin'),
                'plugin_updated'           => __('Plugin updated', 'unclutter-admin'),
                'plugin_deleted'           => __('Plugin deleted', 'unclutter-admin'),
                'theme_switched'           => __('Theme changed', 'unclutter-admin'),
                'theme_installed'          => __('Theme installed', 'unclutter-admin'),
                'theme_updated'            => __('Theme updated', 'unclutter-admin'),
                'theme_deleted'            => __('Theme deleted', 'unclutter-admin'),
                'core_updated'             => __('WordPress updated', 'unclutter-admin'),
                'setting_updated'          => __('Setting changed', 'unclutter-admin'),
                'wpat_settings_updated'    => __('Unclutter Admin setting', 'unclutter-admin'),
                'logs_cleared'             => __('Logs cleared', 'unclutter-admin'),
            ],
            'email' => [
                'email_pending'  => __('Pending', 'unclutter-admin'),
                'email_sent'     => __('Sent', 'unclutter-admin'),
                'email_failed'   => __('Failed', 'unclutter-admin'),
                'email_external' => __('Sent through another plugin', 'unclutter-admin'),
                'email_blocked'  => __('Blocked by another plugin', 'unclutter-admin'),
            ],
            'error' => [
                'E_ERROR'             => __('Fatal error (E_ERROR)', 'unclutter-admin'),
                'E_PARSE'             => __('Syntax error (E_PARSE)', 'unclutter-admin'),
                'E_CORE_ERROR'        => __('PHP fatal error (E_CORE_ERROR)', 'unclutter-admin'),
                'E_COMPILE_ERROR'     => __('Compile error (E_COMPILE_ERROR)', 'unclutter-admin'),
                'E_USER_ERROR'        => __('Error (E_USER_ERROR)', 'unclutter-admin'),
                'E_RECOVERABLE_ERROR' => __('Recoverable error (E_RECOVERABLE_ERROR)', 'unclutter-admin'),
                'E_WARNING'           => __('Warning (E_WARNING)', 'unclutter-admin'),
                'E_CORE_WARNING'      => __('Warning (E_CORE_WARNING)', 'unclutter-admin'),
                'E_COMPILE_WARNING'   => __('Warning (E_COMPILE_WARNING)', 'unclutter-admin'),
                'E_USER_WARNING'      => __('Warning (E_USER_WARNING)', 'unclutter-admin'),
                'E_NOTICE'            => __('Notice (E_NOTICE)', 'unclutter-admin'),
                'E_USER_NOTICE'       => __('Notice (E_USER_NOTICE)', 'unclutter-admin'),
                'E_STRICT'            => __('Strict (E_STRICT)', 'unclutter-admin'),
                'E_DEPRECATED'        => __('Deprecated (E_DEPRECATED)', 'unclutter-admin'),
                'E_USER_DEPRECATED'   => __('Deprecated (E_USER_DEPRECATED)', 'unclutter-admin'),
            ],
        ];
    }

    private static function action_label($type, $action) {
        $labels = self::action_labels();
        return $labels[$type][$action] ?? (string) $action;
    }

    private static function js_config() {
        return [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce(self::NONCE_ACTION),
            'perPage' => self::PER_PAGE,
            'types'   => self::get_type_labels(),
            'levels'  => self::level_labels(),
            'actions' => self::action_labels(),
            'strings' => [
                'colDate'        => __('Date', 'unclutter-admin'),
                'colUser'        => __('User', 'unclutter-admin'),
                'colIp'          => __('IP', 'unclutter-admin'),
                'colAction'      => __('Action', 'unclutter-admin'),
                'colObject'      => __('Object', 'unclutter-admin'),
                'colMessage'     => __('Message', 'unclutter-admin'),
                'colTo'          => __('Recipient', 'unclutter-admin'),
                'colSubject'     => __('Subject', 'unclutter-admin'),
                'colStatus'      => __('Status', 'unclutter-admin'),
                'colLastSeen'    => __('Last occurrence', 'unclutter-admin'),
                'colLevel'       => __('Level', 'unclutter-admin'),
                'colFile'        => __('File:line', 'unclutter-admin'),
                'colComponent'   => __('Component', 'unclutter-admin'),
                'colCount'       => __('Count', 'unclutter-admin'),
                'view'           => __('View', 'unclutter-admin'),
                'system'         => __('System', 'unclutter-admin'),
                'guest'          => __('Visitor', 'unclutter-admin'),
                'systemOrGuest'  => __('System / visitor', 'unclutter-admin'),
                'loading'        => __('Loading...', 'unclutter-admin'),
                'empty'          => __('No entries found for the current filters.', 'unclutter-admin'),
                'loadError'      => __('Could not load the entries.', 'unclutter-admin'),
                /* translators: %s: number of entries */
                'records'        => __('Entries: %s', 'unclutter-admin'),
                /* translators: 1: current page, 2: total pages */
                'pageOf'         => __('Page %1$s of %2$s', 'unclutter-admin'),
                'first'          => __('First page', 'unclutter-admin'),
                'prev'           => __('Previous page', 'unclutter-admin'),
                'next'           => __('Next page', 'unclutter-admin'),
                'last'           => __('Last page', 'unclutter-admin'),
                /* translators: %s: log type name (e.g. Activity, Emails, Errors) */
                'confirmClear'   => __('Delete ALL entries in "%s"? This cannot be undone.', 'unclutter-admin'),
                'cleared'        => __('Entries deleted.', 'unclutter-admin'),
                'exportStarted'  => __('Export started. The download will begin shortly.', 'unclutter-admin'),
                'exportEmpty'    => __('Nothing to export with the current filters.', 'unclutter-admin'),
                'saving'         => __('Saving...', 'unclutter-admin'),
                'saved'          => __('Saved!', 'unclutter-admin'),
                'saveError'      => __('Error saving', 'unclutter-admin'),
                'error'          => __('Error', 'unclutter-admin'),
                'close'          => __('Close', 'unclutter-admin'),
                'details'        => __('Entry details', 'unclutter-admin'),
                'fieldDate'      => __('Date', 'unclutter-admin'),
                'fieldFirstSeen' => __('First occurrence', 'unclutter-admin'),
                'fieldLastSeen'  => __('Last occurrence', 'unclutter-admin'),
                'fieldCount'     => __('Occurrences', 'unclutter-admin'),
                'fieldUser'      => __('User', 'unclutter-admin'),
                'fieldIp'        => __('IP', 'unclutter-admin'),
                'fieldLevel'     => __('Level', 'unclutter-admin'),
                'fieldAction'    => __('Action', 'unclutter-admin'),
                'fieldObject'    => __('Object', 'unclutter-admin'),
                'fieldMessage'   => __('Message', 'unclutter-admin'),
                'fieldFile'      => __('File', 'unclutter-admin'),
                'fieldComponent' => __('Component', 'unclutter-admin'),
                'fieldUrl'       => __('URL', 'unclutter-admin'),
                'fieldContext'   => __('Context', 'unclutter-admin'),
                'fieldFrom'      => __('Sender', 'unclutter-admin'),
                'fieldTo'        => __('To', 'unclutter-admin'),
                'fieldSubject'   => __('Subject', 'unclutter-admin'),
                'fieldStatus'    => __('Status', 'unclutter-admin'),
                'fieldError'     => __('Error', 'unclutter-admin'),
                'fieldHeaders'   => __('Headers', 'unclutter-admin'),
                'fieldAttach'    => __('Attachments', 'unclutter-admin'),
                'fieldBody'      => __('Body', 'unclutter-admin'),
                'bodyNotStored'  => __('The body of this email was not stored (the option was off when it was sent).', 'unclutter-admin'),
                'bodyTruncated'  => __('Body truncated: only the first 100 KB were stored.', 'unclutter-admin'),
                'remoteBlocked'  => __('Images and external resources are blocked in this preview.', 'unclutter-admin'),
                'remoteShow'     => __('Load external images', 'unclutter-admin'),
                /* translators: 1: number of activities, 2: number of emails, 3: number of errors, 4: total error occurrences */
                'statsLine'      => __('Activity: %1$s · Emails: %2$s · Errors: %3$s (%4$s occurrences)', 'unclutter-admin'),
                /* translators: %s: date of the oldest entry */
                'statsOldest'    => __('Oldest entry: %s', 'unclutter-admin'),
                'statsEmpty'     => __('No entries yet.', 'unclutter-admin'),
            ],
        ];
    }

    // ============================================================
    // AJAX — COMUM
    // ============================================================

    private static function user_can_access_plugin() {
        if (!class_exists('WPAT_Core') || !method_exists('WPAT_Core', 'user_can_access_plugin')) {
            return true;
        }
        return WPAT_Core::user_can_access_plugin();
    }

    /**
     * Nonce + manage_options + "Restringir Acesso ao Plugin". O nonce vale 12–24h:
     * um admin restringido com a aba aberta não pode continuar lendo logs com ele.
     *
     * @param bool $json false = resposta via wp_die (export é download, não JSON).
     */
    private function verify_ajax($json = true) {
        $fail = '';
        if (!check_ajax_referer(self::NONCE_ACTION, 'nonce', false)) {
            $fail = __('Invalid nonce.', 'unclutter-admin');
        } elseif (!current_user_can('manage_options')) {
            $fail = __('You are not allowed to do this.', 'unclutter-admin');
        } elseif (!self::user_can_access_plugin()) {
            $fail = __('No access to the plugin.', 'unclutter-admin');
        }
        if ($fail === '') {
            return;
        }
        if ($json) {
            wp_send_json_error(['message' => $fail], 403);
        }
        wp_die(esc_html($fail), '', ['response' => 403]);
    }

    private static function request_type($src) {
        $type = isset($src['type']) ? sanitize_key((string) $src['type']) : '';
        return in_array($type, self::TYPES, true) ? $type : '';
    }

    private static function valid_ymd($value) {
        $value = (string) $value;
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return '';
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : '';
    }

    /**
     * Filtros vindos do JS (já com wp_unslash). O parâmetro do filtro de ação chama
     * "event" porque "action" é o nome da ação do admin-ajax.
     */
    private static function parse_filters($src) {
        $src    = is_array($src) ? $src : [];
        $period = isset($src['period']) ? sanitize_key((string) $src['period']) : 'all';
        if (!in_array($period, ['all', 'today', '7d', '30d', 'custom'], true)) {
            $period = 'all';
        }
        $user  = isset($src['user']) ? trim((string) $src['user']) : '';
        $level = isset($src['level']) ? sanitize_key((string) $src['level']) : '';
        $order = isset($src['order']) && strtolower((string) $src['order']) === 'asc' ? 'ASC' : 'DESC';
        return [
            'period'  => $period,
            'from'    => self::valid_ymd($src['from'] ?? ''),
            'to'      => self::valid_ymd($src['to'] ?? ''),
            'user'    => preg_match('/^\d+$/', $user) ? (int) $user : null,
            'event'   => isset($src['event']) ? self::cut(preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) $src['event']), 64) : '',
            'level'   => in_array($level, self::LEVELS, true) ? $level : '',
            'search'  => isset($src['search']) ? self::cut(trim(wp_strip_all_tags((string) $src['search'])), 200) : '',
            'orderby' => isset($src['orderby']) ? sanitize_key((string) $src['orderby']) : 'date',
            'order'   => $order,
            'page'    => isset($src['page']) ? max(1, (int) $src['page']) : 1,
        ];
    }

    /** Limites do período em UTC (o usuário escolhe em datas do fuso do site). */
    private static function period_bounds(array $f) {
        $now = time();
        switch ($f['period']) {
            case 'today':
                return [get_gmt_from_date(wp_date('Y-m-d') . ' 00:00:00'), ''];
            case '7d':
                return [gmdate('Y-m-d H:i:s', $now - 7 * 86400), ''];
            case '30d':
                return [gmdate('Y-m-d H:i:s', $now - 30 * 86400), ''];
            case 'custom':
                return [
                    $f['from'] !== '' ? get_gmt_from_date($f['from'] . ' 00:00:00') : '',
                    $f['to'] !== '' ? get_gmt_from_date($f['to'] . ' 23:59:59') : '',
                ];
        }
        return ['', ''];
    }

    /**
     * WHERE preparado. Erros filtram pela ÚLTIMA ocorrência (é o que a lista mostra).
     *
     * @return array [sql, params]
     */
    private static function build_where($type, array $f) {
        global $wpdb;
        $date_col = $type === 'error' ? 'COALESCE(last_seen, created_at)' : 'created_at';
        $where    = ['type = %s'];
        $params   = [$type];

        list($from, $to) = self::period_bounds($f);
        if ($from !== '') {
            $where[]  = "{$date_col} >= %s";
            $params[] = $from;
        }
        if ($to !== '') {
            $where[]  = "{$date_col} <= %s";
            $params[] = $to;
        }
        if ($f['user'] !== null) {
            $where[]  = 'user_id = %d';
            $params[] = $f['user'];
        }
        if ($f['event'] !== '') {
            $where[]  = 'action = %s';
            $params[] = $f['event'];
        }
        if ($f['level'] !== '') {
            $where[]  = 'level = %s';
            $params[] = $f['level'];
        }
        if ($f['search'] !== '') {
            $like     = '%' . $wpdb->esc_like($f['search']) . '%';
            $where[]  = '(message LIKE %s OR user_login LIKE %s OR ip LIKE %s OR context LIKE %s)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        return [implode(' AND ', $where), $params];
    }

    /** ORDER BY por whitelist — nunca interpolar o que vem do request. */
    private static function build_order($type, array $f) {
        $date_col = $type === 'error' ? 'COALESCE(last_seen, created_at)' : 'created_at';
        $map      = [
            'date'   => $date_col,
            // Ordem de severidade (alfabética não faz sentido); CASE funciona no MySQL e no SQLite.
            'level'  => "CASE level WHEN 'critical' THEN 5 WHEN 'error' THEN 4 WHEN 'warning' THEN 3 WHEN 'notice' THEN 2 ELSE 1 END",
            'action' => 'action',
            'user'   => 'user_login',
            'ip'     => 'ip',
            'count'  => '`count`',
        ];
        $col = $map[$f['orderby']] ?? $date_col;
        return "{$col} {$f['order']}, id {$f['order']}";
    }

    private static function format_date($utc) {
        $utc = (string) $utc;
        if ($utc === '' || strpos($utc, '0000-00-00') === 0) {
            return '';
        }
        $ts = strtotime($utc . ' UTC');
        if (!$ts) {
            return '';
        }
        /* translators: date and time format, see https://www.php.net/manual/datetime.format.php */
        $format = __('Y-m-d H:i:s', 'unclutter-admin');
        return function_exists('wp_date') ? wp_date($format, $ts) : gmdate($format, $ts);
    }

    private static function role_label($role) {
        return self::role_name($role);
    }

    private static function decode_context($json) {
        $ctx = json_decode((string) $json, true);
        return is_array($ctx) ? $ctx : [];
    }

    private static function user_display($row, array $ctx) {
        if ((int) $row->user_id > 0) {
            return (string) $row->user_login;
        }
        return ($ctx['_actor'] ?? '') === 'system' ? __('System', 'unclutter-admin') : __('Visitor', 'unclutter-admin');
    }

    private static function object_type_label($object_type) {
        $fixed = [
            'user'       => __('User', 'unclutter-admin'),
            'plugin'     => __('Plugin', 'unclutter-admin'),
            'theme'      => __('Theme', 'unclutter-admin'),
            'core'       => __('WordPress', 'unclutter-admin'),
            'option'     => __('Setting', 'unclutter-admin'),
            'email'      => __('Email', 'unclutter-admin'),
            'php'        => __('PHP', 'unclutter-admin'),
            'logs'       => __('Logs', 'unclutter-admin'),
            'attachment' => __('Media', 'unclutter-admin'),
        ];
        if (isset($fixed[$object_type])) {
            return $fixed[$object_type];
        }
        return $object_type !== '' && post_type_exists($object_type) ? self::post_type_label($object_type) : (string) $object_type;
    }

    /** Rótulo + link de edição do objeto, se ele ainda existir e o usuário puder editá-lo. */
    private static function object_info($row, array $ctx) {
        $type  = (string) $row->object_type;
        $id    = (int) $row->object_id;
        $label = '';
        foreach (['title', 'name', 'login', 'option', 'theme', 'plugin'] as $key) {
            if (!empty($ctx[$key]) && is_scalar($ctx[$key])) {
                $label = (string) $ctx[$key];
                break;
            }
        }
        $url = '';
        if ($id > 0) {
            if ($type === 'user') {
                $user = get_userdata($id);
                if ($user) {
                    $label = $label ?: $user->user_login;
                    if (current_user_can('edit_user', $id)) {
                        $url = (string) get_edit_user_link($id);
                    }
                }
            } elseif ($type !== '' && $type !== 'email' && $type !== 'php') {
                $post = get_post($id);
                // post_type_exists antes do edit_post: em tipo não registrado (plugin
                // desativado) o map_meta_cap dispara _doing_it_wrong.
                if ($post && post_type_exists($post->post_type) && current_user_can('edit_post', $id)) {
                    $url   = (string) get_edit_post_link($id, 'raw');
                    $label = self::post_title($post);
                }
            }
        }
        if ($label === '' && $id > 0) {
            $label = '#' . $id;
        }
        return [
            'type'       => $type,
            'type_label' => self::object_type_label($type),
            'id'         => $id,
            'label'      => $label,
            'url'        => $url !== '' ? esc_url_raw($url) : '',
        ];
    }

    private static function format_row($row, $full = false) {
        $ctx = self::decode_context($row->context);
        $out = [
            'id'           => (int) $row->id,
            'type'         => (string) $row->type,
            'date'         => self::format_date($row->created_at),
            'level'        => (string) $row->level,
            'action'       => (string) $row->action,
            'action_label' => self::action_label($row->type, $row->action),
            'user_id'      => (int) $row->user_id,
            'user'         => self::user_display($row, $ctx),
            'role'         => self::role_label($row->user_role),
            'ip'           => (string) $row->ip,
            'message'      => (string) $row->message,
            'object'       => self::object_info($row, $ctx),
        ];
        if ($row->type === 'email') {
            $out['to']      = implode(', ', array_map('strval', (array) ($ctx['to'] ?? [])));
            $out['subject'] = (string) $row->message;
            $out['status']  = (string) ($ctx['status'] ?? 'pending');
        }
        if ($row->type === 'error') {
            $out['last_seen'] = self::format_date($row->last_seen ?: $row->created_at);
            $out['count']     = (int) $row->count;
            $out['file']      = (string) ($ctx['file'] ?? '');
            $out['line']      = (int) ($ctx['line'] ?? 0);
            $out['component'] = self::component_label($ctx['component'] ?? '');
        }
        if ($full) {
            if ($row->type === 'email') {
                $out['email'] = [
                    'from'           => (string) ($ctx['from'] ?? ''),
                    'to'             => array_map('strval', (array) ($ctx['to'] ?? [])),
                    'headers'        => array_map('strval', (array) ($ctx['headers'] ?? [])),
                    'attachments'    => array_map('strval', (array) ($ctx['attachments'] ?? [])),
                    'error'          => (string) ($ctx['error'] ?? ''),
                    'is_html'        => !empty($ctx['is_html']),
                    'body_stored'    => !empty($ctx['body_stored']),
                    'body_truncated' => !empty($ctx['body_truncated']),
                    'body'           => (string) ($ctx['body'] ?? ''),
                ];
                unset($ctx['body'], $ctx['headers'], $ctx['to'], $ctx['attachments']);
            }
            if ($row->type === 'error') {
                $out['url']        = (string) ($ctx['url'] ?? '');
                $out['first_seen'] = $out['date'];
            }
            unset($ctx['_actor']);
            $out['context'] = $ctx;
        }
        return $out;
    }

    /** Aquece caches de posts/usuários das linhas da página (evita N+1). */
    private static function prime_caches(array $rows) {
        $post_ids = [];
        $user_ids = [];
        foreach ($rows as $row) {
            if ((int) $row->object_id <= 0) {
                continue;
            }
            if ($row->object_type === 'user') {
                $user_ids[] = (int) $row->object_id;
            } elseif (!in_array($row->object_type, ['email', 'php', 'plugin', 'theme', 'core', 'option', 'logs'], true)) {
                $post_ids[] = (int) $row->object_id;
            }
        }
        if ($post_ids && function_exists('_prime_post_caches')) {
            _prime_post_caches(array_unique($post_ids), false, false);
        }
        if ($user_ids && function_exists('cache_users')) {
            cache_users(array_unique($user_ids));
        }
    }

    public static function get_stats() {
        $stats = [
            'ready'             => self::table_ready(),
            'activity'          => 0,
            'email'             => 0,
            'error'             => 0,
            'error_occurrences' => 0,
            'total'             => 0,
            'oldest'            => '',
        ];
        if (!$stats['ready']) {
            return $stats;
        }
        global $wpdb;
        $t        = self::table_name();
        $suppress = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- consulta sem valores variáveis; tabela própria de logs do plugin, sem API do WP; o nome da tabela vem de $wpdb->prefix + constante (o placeholder %i exige WP 6.2+).
        $rows     = $wpdb->get_results("SELECT type, COUNT(*) AS qty, SUM(`count`) AS occurrences, MIN(created_at) AS oldest FROM {$t} GROUP BY type");
        $wpdb->suppress_errors($suppress);
        $oldest = '';
        foreach ((array) $rows as $row) {
            if (!in_array($row->type, self::TYPES, true)) {
                continue;
            }
            $stats[$row->type] = (int) $row->qty;
            $stats['total']   += (int) $row->qty;
            if ($row->type === 'error') {
                $stats['error_occurrences'] = (int) $row->occurrences;
            }
            if ($row->oldest && ($oldest === '' || $row->oldest < $oldest)) {
                $oldest = (string) $row->oldest;
            }
        }
        $stats['oldest'] = self::format_date($oldest);
        return $stats;
    }

    // ============================================================
    // AJAX — HANDLERS
    // ============================================================

    public function ajax_query() {
        $this->verify_ajax();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado em verify_ajax() na linha anterior; os campos são sanitizados em request_type()/parse_filters().
        $src  = wp_unslash($_POST);
        $type = self::request_type($src);
        if ($type === '') {
            wp_send_json_error(['message' => __('Invalid log type.', 'unclutter-admin')], 400);
        }
        if (!self::table_ready()) {
            wp_send_json_error(['message' => __('The logs table does not exist. Reload the page to try to create it.', 'unclutter-admin')], 500);
        }

        $response = null;
        try {
            global $wpdb;
            $t = self::table_name();
            $f = self::parse_filters($src);
            list($where, $params) = self::build_where($type, $f);
            $order = self::build_order($type, $f);

            $suppress = $wpdb->suppress_errors(true);
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$where} vem de build_where() (colunas fixas + placeholders, valores em $params) e {$order} de build_order() (whitelist); tabela própria de logs do plugin, sem API do WP; o nome da tabela vem de $wpdb->prefix + constante (o placeholder %i exige WP 6.2+).
            $total    = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE {$where}", $params));
            $pages    = max(1, (int) ceil($total / self::PER_PAGE));
            $page     = min($f['page'], $pages);
            $offset   = ($page - 1) * self::PER_PAGE;
            $columns  = self::list_columns($type);
            $rows     = $wpdb->get_results($wpdb->prepare(
                "SELECT {$columns} FROM {$t} WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d",
                array_merge($params, [self::PER_PAGE, $offset])
            ));
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            $rows = is_array($rows) ? $rows : [];
            if ($type === 'email') {
                foreach ($rows as $row) {
                    $row->context = self::email_list_context($row);
                }
            }
            self::prime_caches($rows);

            $out = [];
            foreach ($rows as $row) {
                $out[] = self::format_row($row);
            }

            $response = [
                'rows'     => $out,
                'total'    => $total,
                'page'     => $page,
                'pages'    => $pages,
                'per_page' => self::PER_PAGE,
            ];

            // Opções dos selects (usuários e ações vistos no log) só quando pedidas.
            if (!empty($src['with_filters'])) {
                // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela própria de logs do plugin, sem API do WP; o nome da tabela vem de $wpdb->prefix + constante (o placeholder %i exige WP 6.2+).
                $users = $wpdb->get_results($wpdb->prepare(
                    "SELECT user_id, MAX(user_login) AS user_login FROM {$t} WHERE type = %s GROUP BY user_id ORDER BY user_login ASC LIMIT 300",
                    $type
                ));
                $actions = $wpdb->get_col($wpdb->prepare(
                    "SELECT DISTINCT action FROM {$t} WHERE type = %s ORDER BY action ASC LIMIT 300",
                    $type
                ));
                // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $user_opts = [];
                foreach ((array) $users as $u) {
                    $user_opts[] = [
                        'id'    => (int) $u->user_id,
                        'label' => (int) $u->user_id > 0 ? (string) $u->user_login : __('System / visitor', 'unclutter-admin'),
                    ];
                }
                $action_opts = [];
                foreach ((array) $actions as $a) {
                    $action_opts[] = ['value' => (string) $a, 'label' => self::action_label($type, $a)];
                }
                $response['filters'] = ['users' => $user_opts, 'actions' => $action_opts];
            }
            $wpdb->suppress_errors($suppress);
        } catch (\Throwable $e) {
            $response = null;
        }

        if ($response === null) {
            wp_send_json_error(['message' => __('Could not query the logs.', 'unclutter-admin')], 500);
        }
        wp_send_json_success($response);
    }

    /**
     * Colunas da listagem (constantes, nunca vindas do request). E-mail: o contexto
     * guarda o corpo (até 100 KB × 50 linhas) — a tabela só precisa de 'status',
     * 'to' (no começo do JSON) e '_actor' (no fim), então vêm só as pontas.
     * SUBSTR com início negativo funciona no MySQL e no SQLite.
     */
    private static function list_columns($type) {
        $base = 'id, created_at, type, level, action, object_type, object_id, user_id, user_login, user_role, ip, message, hash, `count`, last_seen';
        if ($type === 'email') {
            return $base . ', NULL AS context, SUBSTR(context, 1, 4096) AS ctx_head, SUBSTR(context, -200) AS ctx_tail';
        }
        return $base . ', context';
    }

    /** Reconstrói, das pontas do JSON, o contexto mínimo que a listagem de e-mails usa. */
    private static function email_list_context($row) {
        $head = isset($row->ctx_head) ? (string) $row->ctx_head : '';
        $tail = isset($row->ctx_tail) ? (string) $row->ctx_tail : '';
        $full = json_decode($head, true);
        if (is_array($full)) {
            unset($full['body']); // coube inteiro nos 4 KB
            return (string) wp_json_encode($full);
        }
        $ctx = [];
        if (preg_match('/"status":"([a-z_]+)"/', $head, $m)) {
            $ctx['status'] = $m[1];
        }
        // "to" é uma lista de strings JSON: casa até o "]" que fecha fora de aspas.
        if (preg_match('/"to":(\[(?:[^\[\]"]|"(?:[^"\\\\]|\\\\.)*")*\])/', $head, $m)) {
            $to = json_decode($m[1], true);
            if (is_array($to)) {
                $ctx['to'] = $to;
            }
        }
        if (preg_match('/"_actor":"(system|guest)"/', $tail, $m)) {
            $ctx['_actor'] = $m[1];
        }
        return $ctx ? (string) wp_json_encode($ctx) : null;
    }

    public function ajax_get_entry() {
        $this->verify_ajax();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado em verify_ajax() na linha anterior.
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        if (!$id || !self::table_ready()) {
            wp_send_json_error(['message' => __('Entry not found.', 'unclutter-admin')], 404);
        }
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- tabela própria de logs do plugin, sem API do WP; o nome da tabela vem de $wpdb->prefix + constante (o placeholder %i exige WP 6.2+).
        $row      = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table_name() . ' WHERE id = %d', $id));
        // phpcs:enable
        $wpdb->suppress_errors($suppress);
        if (!$row) {
            wp_send_json_error(['message' => __('Entry not found.', 'unclutter-admin')], 404);
        }
        $entry = null;
        try {
            $entry = self::format_row($row, true);
        } catch (\Throwable $e) {
            $entry = null;
        }
        if ($entry === null) {
            wp_send_json_error(['message' => __('Could not read the entry.', 'unclutter-admin')], 500);
        }
        wp_send_json_success(['entry' => $entry]);
    }

    /**
     * Neutraliza injeção de fórmula: CSV aberto no Excel/Sheets executa células que
     * começam com = + - @ (e TAB/CR). Usernames de login falho vêm de atacantes.
     */
    public static function csv_safe($value) {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        $value = (string) $value;
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }

    private static function csv_columns($type) {
        if ($type === 'email') {
            return [
                __('Date', 'unclutter-admin'),
                __('Status', 'unclutter-admin'),
                __('Recipient', 'unclutter-admin'),
                __('Subject', 'unclutter-admin'),
                __('Sender', 'unclutter-admin'),
                __('Error', 'unclutter-admin'),
                __('Headers', 'unclutter-admin'),
                __('Attachments', 'unclutter-admin'),
                __('User', 'unclutter-admin'),
                __('IP', 'unclutter-admin'),
            ];
        }
        if ($type === 'error') {
            return [
                __('Last occurrence', 'unclutter-admin'),
                __('First occurrence', 'unclutter-admin'),
                __('Level', 'unclutter-admin'),
                __('Type', 'unclutter-admin'),
                __('Message', 'unclutter-admin'),
                __('File', 'unclutter-admin'),
                __('Line', 'unclutter-admin'),
                __('Component', 'unclutter-admin'),
                __('Count', 'unclutter-admin'),
                __('URL', 'unclutter-admin'),
            ];
        }
        return [
            __('Date', 'unclutter-admin'),
            __('User', 'unclutter-admin'),
            __('Role', 'unclutter-admin'),
            __('IP', 'unclutter-admin'),
            __('Action', 'unclutter-admin'),
            __('Level', 'unclutter-admin'),
            __('Object', 'unclutter-admin'),
            __('Object ID', 'unclutter-admin'),
            __('Message', 'unclutter-admin'),
            __('Context', 'unclutter-admin'),
        ];
    }

    private static function csv_row($type, $row) {
        $ctx  = self::decode_context($row->context);
        $user = self::user_display($row, $ctx);
        if ($type === 'email') {
            return [
                self::format_date($row->created_at),
                self::action_label('email', $row->action),
                implode(', ', array_map('strval', (array) ($ctx['to'] ?? []))),
                (string) $row->message,
                (string) ($ctx['from'] ?? ''),
                (string) ($ctx['error'] ?? ''),
                implode(' | ', array_map('strval', (array) ($ctx['headers'] ?? []))),
                implode(', ', array_map('strval', (array) ($ctx['attachments'] ?? []))),
                $user,
                (string) $row->ip,
            ];
        }
        if ($type === 'error') {
            return [
                self::format_date($row->last_seen ?: $row->created_at),
                self::format_date($row->created_at),
                (string) $row->level,
                (string) $row->action,
                (string) $row->message,
                (string) ($ctx['file'] ?? ''),
                (int) ($ctx['line'] ?? 0),
                self::component_label($ctx['component'] ?? ''),
                (int) $row->count,
                (string) ($ctx['url'] ?? ''),
            ];
        }
        unset($ctx['_actor']);
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        return [
            self::format_date($row->created_at),
            $user,
            self::role_name($row->user_role),
            (string) $row->ip,
            self::action_label('activity', $row->action),
            (string) $row->level,
            (string) $row->object_type,
            (int) $row->object_id,
            (string) $row->message,
            $ctx ? (string) wp_json_encode($ctx, $flags) : '',
        ];
    }

    /**
     * Export CSV do filtro atual, em streaming (lotes de 1000 por id), até 50 mil
     * linhas. Separador ";" porque o Excel em pt-BR usa vírgula como decimal e abre
     * CSV com "," numa coluna só. BOM UTF-8 pelo mesmo motivo (acentos).
     */
    public function ajax_export() {
        // check=1: pré-checagem por AJAX (JSON) antes do download pelo iframe oculto —
        // um wp_die 403/400 dentro do iframe passaria em silêncio.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- só decide o formato da resposta de erro; o nonce é verificado na linha seguinte.
        $check = !empty($_POST['check']);
        $this->verify_ajax($check);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado em verify_ajax() na linha anterior; os campos são sanitizados em request_type()/parse_filters().
        $src  = wp_unslash($_POST);
        $type = self::request_type($src);
        if ($type === '' || !self::table_ready()) {
            if ($check) {
                wp_send_json_error(['message' => __('Nothing to export.', 'unclutter-admin')], 400);
            }
            wp_die(esc_html__('Nothing to export.', 'unclutter-admin'), '', ['response' => 400]);
        }
        global $wpdb;
        $t = self::table_name();
        $f = self::parse_filters($src);
        list($where, $params) = self::build_where($type, $f);

        if ($check) {
            $suppress = $wpdb->suppress_errors(true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$where} vem de build_where() (colunas fixas + placeholders, valores em $params); tabela própria de logs do plugin, sem API do WP.
            $rows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE {$where}", $params));
            $wpdb->suppress_errors($suppress);
            wp_send_json_success(['rows' => min($rows, self::EXPORT_CAP)]);
        }

        $filename = sprintf('wpat-logs-%s-%s.csv', $type, wp_date('Ymd-His'));
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        // Sem buffers de saída no caminho: o arquivo vai saindo enquanto é montado.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $out = fopen('php://output', 'w');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- grava o BOM no stream php://output do download CSV; WP_Filesystem não se aplica.
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::csv_columns($type), ';', '"', '');

        $suppress = $wpdb->suppress_errors(true);
        $last_id  = 0;
        $exported = 0;
        while ($exported < self::EXPORT_CAP) {
            $limit = min(self::EXPORT_CHUNK, self::EXPORT_CAP - $exported);
            $chunk_where  = $where . ($last_id ? ' AND id < %d' : '');
            $chunk_params = $last_id ? array_merge($params, [$last_id]) : $params;
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$chunk_where} é montado por build_where() só com colunas fixas e placeholders, valores no array do prepare(); tabela própria de logs do plugin, sem API do WP; o nome da tabela vem de $wpdb->prefix + constante (o placeholder %i exige WP 6.2+).
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$t} WHERE {$chunk_where} ORDER BY id DESC LIMIT %d",
                array_merge($chunk_params, [$limit])
            ));
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if (!$rows) {
                break;
            }
            foreach ($rows as $row) {
                try {
                    fputcsv($out, array_map([__CLASS__, 'csv_safe'], self::csv_row($type, $row)), ';', '"', '');
                } catch (\Throwable $e) {
                    // Linha problemática não derruba o arquivo inteiro.
                }
                $last_id = (int) $row->id;
                $exported++;
            }
            flush();
            if (count($rows) < $limit) {
                break;
            }
        }
        $wpdb->suppress_errors($suppress);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream php://output do download CSV; WP_Filesystem não se aplica.
        fclose($out);
        exit;
    }

    public function ajax_clear() {
        $this->verify_ajax();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado em verify_ajax() na linha anterior; request_type() aceita só tipos da whitelist.
        $type = self::request_type(wp_unslash($_POST));
        if ($type === '') {
            wp_send_json_error(['message' => __('Invalid log type.', 'unclutter-admin')], 400);
        }
        if (!self::table_ready()) {
            wp_send_json_error(['message' => __('The logs table does not exist.', 'unclutter-admin')], 500);
        }
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- tabela própria de logs do plugin, sem API do WP; o nome da tabela vem de $wpdb->prefix + constante (o placeholder %i exige WP 6.2+).
        $deleted  = $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table_name() . ' WHERE type = %s', $type));
        // phpcs:enable
        $wpdb->suppress_errors($suppress);
        if ($deleted === false) {
            wp_send_json_error(['message' => __('Could not delete the entries.', 'unclutter-admin')], 500);
        }
        // Trilha de auditoria: apagar logs é exatamente o que alguém faria para
        // esconder rastros. Gravado DEPOIS do DELETE para sobreviver quando o tipo
        // limpo é o próprio "Atividades".
        $labels = self::get_type_labels();
        self::log('activity', 'logs_cleared', sprintf(/* translators: 1: log type, 2: number of entries */ __('%1$s logs deleted (%2$d entries)', 'unclutter-admin'), $labels[$type], (int) $deleted), ['log_type' => $type, 'rows' => (int) $deleted], 'warning', 'logs', 0);

        wp_send_json_success(['deleted' => (int) $deleted, 'stats' => self::get_stats()]);
    }

    public function ajax_save_settings() {
        $this->verify_ajax();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verificado em verify_ajax() na linha anterior; o array passa por sanitize_settings() campo a campo.
        $input    = (isset($_POST['settings']) && is_array($_POST['settings'])) ? wp_unslash($_POST['settings']) : [];
        $settings = self::sanitize_settings($input, self::get_settings());
        update_option(self::OPTION, $settings, true);
        self::$settings_cache = $settings;
        // Oportunista: retenção/limite novos já valem, sem esperar o cron.
        self::purge();
        wp_send_json_success([
            'settings' => $settings,
            'stats'    => self::get_stats(),
            'message'  => __('Settings saved!', 'unclutter-admin'),
        ]);
    }
}
