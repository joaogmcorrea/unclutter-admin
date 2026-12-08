<?php
/**
 * Módulo Utilities
 * Gerencia: SVG Upload, Hide Admin Nags, Comentários, Busca, Login customizado,
 * Restrição de acesso. (A conversão para WebP virou o módulo Imagens —
 * WPAT_Image_Optimizer.)
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPAT_Utilities {

    private $options;
    private $is_custom_login_request = false;

    public function __construct() {
        $this->options = get_option('wpat_utilities', []);
        $this->init_hooks();
    }

    private function init_hooks() {
        // SVG Upload
        if (!empty($this->options['svg_upload_enabled'])) {
            add_filter('upload_mimes', [$this, 'allow_svg_upload']);
            add_filter('wp_check_filetype_and_ext', [$this, 'check_svg_filetype'], 10, 4);
            add_filter('wp_handle_upload_prefilter', [$this, 'sanitize_svg_content']);
        }

        // Hide Admin Nags (com verificação de role)
        if (!empty($this->options['hide_admin_nags'])) {
            add_action('admin_init', [$this, 'hide_admin_nags'], 999);
        }

        // Disable WordPress Comments
        // Força o trio de options do core: default fechado, encerrar antigos, 1 dia.
        if (!empty($this->options['disable_comments_enabled'])) {
            add_filter('pre_option_default_comment_status', [$this, 'force_comments_closed']);
            add_filter('pre_option_close_comments_for_old_posts', [$this, 'force_one']);
            add_filter('pre_option_close_comments_days_old', [$this, 'force_one_day']);
        }

        // Custom Login URL
        // Bloqueia /wp-login.php direto (404) e serve o login pelo slug customizado.
        if (!empty($this->options['custom_login_url_enabled'])) {
            $this->maybe_intercept_custom_login();
            $this->register_custom_login_filters();
        }

        // Auto-hide página de Comentários no sidebar quando disable_comments transiciona OFF→ON.
        // Roda só no save da option de utilities — não em todo request.
        add_action('update_option_wpat_utilities', [$this, 'maybe_auto_hide_comments_menu'], 10, 2);
    }

    /**
     * Quando o toggle disable_comments_enabled transita OFF → ON, adiciona automaticamente
     * `edit-comments.php` ao `hidden_items` da option ativa do Menu Editor.
     *
     * O user pode reverter manualmente via Menu Editor (remover da lista de ocultos) se
     * quiser manter o Comments visível mesmo com a feature de disable_comments ativa.
     * Não removemos da hidden_items quando o toggle volta a OFF — preservamos a escolha
     * explícita do user no Menu Editor.
     *
     * @param array $old_value Valor antigo da option wpat_utilities.
     * @param array $value     Novo valor.
     */
    public function maybe_auto_hide_comments_menu($old_value, $value) {
        $was_enabled = !empty($old_value['disable_comments_enabled']);
        $is_enabled  = !empty($value['disable_comments_enabled']);

        if ($was_enabled || !$is_enabled) {
            return; // sem transição OFF → ON
        }

        $is_smart   = get_option('wpat_smart_rename_enabled', false);
        $option_key = $is_smart ? 'wpat_menu_editor_smart' : 'wpat_menu_editor';
        $menu_opts  = get_option($option_key, []);

        if (!isset($menu_opts['hidden_items']) || !is_array($menu_opts['hidden_items'])) {
            $menu_opts['hidden_items'] = [];
        }

        // hidden_items é um mapa associativo slug => roles[] (array vazio = oculta
        // pra todas as roles). Usar índice numérico (hidden_items[] = slug) nunca
        // casava no consumidor hide_menu_items() — a página Comentários jamais era
        // ocultada e o próximo save do Menu Editor ainda transformava a entrada
        // em lixo.
        $changed = false;

        // O Menu Editor só aplica customizações com enabled = 1. O save do editor
        // grava 1, mas a ativação do plugin cria a option com enabled = false — num
        // site onde o Menu Editor nunca foi salvo, o item oculto ficava gravado e
        // a página Comentários continuava no menu.
        if (empty($menu_opts['enabled'])) {
            $menu_opts['enabled'] = 1;
            $changed = true;
        }

        if (!array_key_exists('edit-comments.php', $menu_opts['hidden_items'])) {
            $menu_opts['hidden_items']['edit-comments.php'] = [];
            $changed = true;
        }

        if ($changed) {
            update_option($option_key, $menu_opts);
        }
    }
    
    /**
     * Permite upload de SVG
     */
    public function allow_svg_upload($mimes) {
        $mimes['svg'] = 'image/svg+xml';
        return $mimes;
    }
    
    /**
     * Verifica tipo de arquivo SVG
     */
    public function check_svg_filetype($data, $file, $filename, $mimes) {
        // strtolower: "logo.SVG" também é SVG (o WP compara extensões sem caixa).
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        
        if ($ext === 'svg') {
            $data['ext'] = 'svg';
            $data['type'] = 'image/svg+xml';
        }
        
        return $data;
    }

    /**
     * SEGURANÇA: Sanitiza o conteúdo do SVG antes do upload final
     * Remove scripts, iframes, eventos JS e URLs maliciosas.
     */
    public function sanitize_svg_content($file) {
        // A extensão manda: o type vem do navegador (o cliente escolhe), então um
        // "logo.SVG" enviado como application/octet-stream escapava da sanitização e
        // ainda passava no wp_check_filetype (que ignora caixa). Extensão svg em
        // qualquer caixa → sanitiza sempre; type SVG/XML também sanitiza, como antes.
        $ext    = strtolower((string) pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        $type   = (string) ($file['type'] ?? '');
        $is_svg = ($ext === 'svg') || $type === 'image/svg+xml' || $type === 'text/xml';
        if (!$is_svg) {
            return $file;
        }

        $file_path = $file['tmp_name'];
        
        if (!file_exists($file_path)) {
            return $file;
        }

        // Carregar conteúdo
        $content = file_get_contents($file_path);
        
        // Se estiver vazio ou não parecer XML
        if (empty($content) || strpos($content, '<') === false) {
            return $file;
        }

        // Usar DOMDocument para limpeza
        $dom = new DOMDocument();
        $libxml_previous_state = libxml_use_internal_errors(true);

        // LIBXML_NONET: bloqueia carregamento de DTDs/entidades externas via rede (proteção XXE)
        $loaded = $dom->loadXML($content, LIBXML_NONET | LIBXML_NOBLANKS);

        // Se o parse falhar não temos como sanitizar com segurança — rejeita o
        // upload em vez de gravar um arquivo vazio por cima (perda de dados) ou
        // deixar passar SVG não sanitizado (buraco de segurança).
        if ($loaded === false) {
            libxml_clear_errors();
            libxml_use_internal_errors($libxml_previous_state);
            $file['error'] = __('SVG inválido ou malformado — não foi possível sanitizar. Corrija o arquivo e tente novamente.', 'unclutter-admin');
            return $file;
        }

        // ALLOWLIST (v0.8): só passam elementos/atributos SVG conhecidos. A blocklist
        // anterior teve 3 bypasses (xlink:href namespaced, <x:script> com prefixo,
        // "java&#9;script:"); com allowlist, qualquer coisa desconhecida cai fora.
        $root = $dom->documentElement;
        if (!$root || $root->localName !== 'svg' || !$this->is_svg_namespace($root->namespaceURI)) {
            libxml_clear_errors();
            libxml_use_internal_errors($libxml_previous_state);
            $file['error'] = __('O arquivo não é um SVG válido (elemento raiz <svg> ausente).', 'unclutter-admin');
            return $file;
        }

        // DOCTYPE fora: entidades internas declaradas no DTD (<!ENTITY x "<script>...">)
        // são expandidas pelo navegador e não aparecem como elementos no DOM do PHP.
        if ($dom->doctype) {
            $dom->removeChild($dom->doctype);
        }
        // Nós de nível de documento (ex.: a processing instruction xml-stylesheet, que pode carregar XSLT).
        foreach (iterator_to_array($dom->childNodes) as $node) {
            if ($node !== $root) {
                $dom->removeChild($node);
            }
        }

        // A raiz também tem atributos (ex.: <svg onload=...>) — sanitize_svg_node só
        // trata os filhos.
        $this->sanitize_svg_attributes($root, 'svg');
        $this->sanitize_svg_node($root);

        // Salvar SVG limpo
        $cleaned_content = $dom->saveXML();
        file_put_contents($file_path, $cleaned_content);
        
        libxml_clear_errors();
        libxml_use_internal_errors($libxml_previous_state);

        return $file;
    }
    
    // ============================================================
    // SVG — sanitização por allowlist
    // ============================================================

    /** Elementos SVG permitidos (localName em minúsculas). Fora: script, style
     *  externo, foreignObject, animate/set (podem reescrever href p/ javascript:),
     *  feImage, iframe, metadata e qualquer coisa fora do namespace SVG. */
    private static $svg_allowed_elements = [
        'svg', 'g', 'defs', 'symbol', 'use', 'switch', 'view', 'title', 'desc', 'a',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textpath', 'image', 'marker', 'pattern', 'mask', 'clippath',
        'lineargradient', 'radialgradient', 'stop', 'style',
        'filter', 'feblend', 'fecolormatrix', 'fecomponenttransfer', 'fecomposite',
        'feconvolvematrix', 'fediffuselighting', 'fedisplacementmap', 'fedistantlight',
        'fedropshadow', 'feflood', 'fefunca', 'fefuncb', 'fefuncg', 'fefuncr',
        'fegaussianblur', 'femerge', 'femergenode', 'femorphology', 'feoffset',
        'fepointlight', 'fespecularlighting', 'fespotlight', 'fetile', 'feturbulence',
    ];

    /** Atributos permitidos (localName em minúsculas), sem namespace ou xml:/xlink:.
     *  data-* e aria-* também passam (ver is_allowed_svg_attribute). */
    private static $svg_allowed_attributes = [
        'id', 'class', 'style', 'lang', 'role', 'focusable', 'version', 'space', 'href', 'title', 'target',
        'x', 'y', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'fr', 'z',
        'width', 'height', 'd', 'points', 'transform', 'transform-origin', 'viewbox', 'preserveaspectratio',
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin',
        'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity',
        'color', 'display', 'visibility', 'overflow', 'clip-path', 'clip-rule', 'clippathunits',
        'mask', 'maskunits', 'maskcontentunits', 'filter', 'filterunits', 'primitiveunits',
        'gradientunits', 'gradienttransform', 'spreadmethod', 'offset', 'stop-color', 'stop-opacity',
        'patternunits', 'patterncontentunits', 'patterntransform', 'markerwidth', 'markerheight',
        'markerunits', 'refx', 'refy', 'orient', 'marker-start', 'marker-mid', 'marker-end',
        'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant', 'font-stretch',
        'text-anchor', 'dominant-baseline', 'alignment-baseline', 'baseline-shift', 'letter-spacing',
        'word-spacing', 'text-decoration', 'writing-mode', 'dx', 'dy', 'rotate', 'textlength',
        'lengthadjust', 'startoffset', 'method', 'spacing', 'side',
        'enable-background', 'isolation', 'mix-blend-mode', 'shape-rendering', 'image-rendering',
        'text-rendering', 'color-interpolation', 'color-interpolation-filters', 'vector-effect',
        'paint-order', 'flood-color', 'flood-opacity', 'lighting-color',
        'in', 'in2', 'result', 'stddeviation', 'mode', 'type', 'values', 'tablevalues', 'slope',
        'intercept', 'amplitude', 'exponent', 'operator', 'k1', 'k2', 'k3', 'k4', 'scale',
        'xchannelselector', 'ychannelselector', 'basefrequency', 'numoctaves', 'seed', 'stitchtiles',
        'radius', 'edgemode', 'kernelmatrix', 'kernelunitlength', 'order', 'divisor', 'bias',
        'targetx', 'targety', 'preservealpha', 'surfacescale', 'diffuseconstant', 'specularconstant',
        'specularexponent', 'azimuth', 'elevation', 'pointsatx', 'pointsaty', 'pointsatz',
        'limitingconeangle', 'systemlanguage',
    ];

    private function is_svg_namespace($ns) {
        // Aceita SVG sem xmlns (namespace nulo): o navegador não o interpreta como SVG
        // ativo quando servido como image/svg+xml, e os nomes continuam na allowlist.
        return $ns === 'http://www.w3.org/2000/svg' || $ns === null || $ns === '';
    }

    /**
     * Percorre a árvore removendo tudo que não está na allowlist.
     * Comentários, PIs e referências de entidade também saem.
     */
    private function sanitize_svg_node(DOMNode $node) {
        foreach (iterator_to_array($node->childNodes) as $child) {
            switch ($child->nodeType) {
                case XML_ELEMENT_NODE:
                    $name = strtolower($child->localName);
                    if (!$this->is_svg_namespace($child->namespaceURI)
                        || !in_array($name, self::$svg_allowed_elements, true)) {
                        $node->removeChild($child);
                        break;
                    }
                    $this->sanitize_svg_attributes($child, $name);
                    if ($name === 'style') {
                        // <style>: mantém (exports do Illustrator dependem de classes .st0)
                        // mas só com o CSS sanitizado, como texto puro.
                        $css = $this->sanitize_svg_css($child->textContent);
                        while ($child->firstChild) {
                            $child->removeChild($child->firstChild);
                        }
                        $child->appendChild($child->ownerDocument->createTextNode($css));
                        break;
                    }
                    $this->sanitize_svg_node($child);
                    break;

                case XML_TEXT_NODE:
                case XML_CDATA_SECTION_NODE:
                    break; // texto é inerte fora de <style>/<script> (script já não passa)

                default:
                    // Comentários, processing instructions, entity refs etc.
                    $node->removeChild($child);
            }
        }
    }

    private function sanitize_svg_attributes(DOMElement $element, $element_name) {
        $to_remove = [];

        foreach (iterator_to_array($element->attributes) as $attr) {
            $ns   = $attr->namespaceURI;
            $name = strtolower($attr->localName);

            // Namespaces aceitos: nenhum, xlink (href/title) e xml (space/lang).
            $ns_ok = ($ns === null || $ns === '')
                || ($ns === 'http://www.w3.org/1999/xlink' && in_array($name, ['href', 'title'], true))
                || ($ns === 'http://www.w3.org/XML/1998/namespace' && in_array($name, ['space', 'lang'], true));

            $name_ok = in_array($name, self::$svg_allowed_attributes, true)
                || strpos($name, 'data-') === 0
                || strpos($name, 'aria-') === 0;

            if (!$ns_ok || !$name_ok) {
                $to_remove[] = $attr;
                continue;
            }

            if ($name === 'href' && !$this->is_safe_svg_href($element_name, $attr->value)) {
                $to_remove[] = $attr;
                continue;
            }

            if ($name === 'style') {
                $attr->value = $this->sanitize_svg_css($attr->value);
                continue;
            }

            // Cinto de segurança: qualquer valor com esquema executável sai, mesmo em
            // atributo permitido (ex.: fill="url(javascript:...)").
            $compact = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', $attr->value));
            if (preg_match('/(javascript|vbscript|livescript|mhtml):/', $compact)) {
                $to_remove[] = $attr;
            }
        }

        // removeAttributeNode remove o nó real, inclusive atributos com namespace.
        foreach ($to_remove as $attr) {
            $element->removeAttributeNode($attr);
        }
    }

    /**
     * href/xlink:href: <a> aceita http(s), mailto, relativo e #âncora; <image> aceita
     * #id ou data: de imagem raster; o resto (use, gradientes, pattern, textPath,
     * filter) só referência local #id — evita carregar documentos externos.
     */
    private function is_safe_svg_href($element_name, $value) {
        // O parser de URL do navegador ignora TAB/LF/CR e espaços nas pontas.
        $v = preg_replace('/[\x00-\x20\x7f]+/', '', $value);

        if ($v === '' || $v[0] === '#') {
            return true;
        }
        if ($element_name === 'image') {
            return (bool) preg_match('#^data:image/(png|jpe?g|gif|webp);base64,[a-z0-9+/=]+$#i', $v);
        }
        if ($element_name === 'a') {
            if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $v, $m)) {
                return in_array(strtolower($m[1]), ['http', 'https', 'mailto'], true);
            }
            return true; // relativo, sem esquema
        }
        return false;
    }

    /**
     * CSS de style="" e <style>: remove @import, url() que não seja #referência
     * local, construções executáveis legadas e "<" (impede fechar a tag se o SVG
     * for embutido inline num HTML).
     */
    private function sanitize_svg_css($css) {
        $css = str_replace('<', '', (string) $css);
        $css = preg_replace('/@import[^;]*;?/i', '', $css);
        $css = preg_replace_callback('/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/is', function ($m) {
            $target = preg_replace('/[\x00-\x20\x7f]+/', '', $m[2]);
            return (strpos($target, '#') === 0) ? 'url(' . $target . ')' : 'none';
        }, $css);
        $compact = strtolower(preg_replace('/[\x00-\x20\x7f\\\\]+/', '', $css));
        if (preg_match('/(expression\(|javascript:|vbscript:|-moz-binding|behavior:)/', $compact)) {
            return '';
        }
        return $css;
    }

    /**
     * Oculta admin notices baseado em user roles
     */
    public function hide_admin_nags() {
        $roles_to_apply = $this->options['hide_nags_roles'] ?? [];
        
        if (empty($roles_to_apply)) {
            $this->do_hide_admin_nags();
            return;
        }
        
        $user = wp_get_current_user();
        $user_roles = $user->roles;
        
        if (!empty(array_intersect($user_roles, $roles_to_apply))) {
            $this->do_hide_admin_nags();
        }
    }
    
    /**
     * Executa a ocultação dos admin notices
     */
    private function do_hide_admin_nags() {
        remove_all_actions('admin_notices');
        remove_all_actions('all_admin_notices');

        // .wpat-notice escapa de TODOS os seletores (não só do .notice): avisos do
        // próprio plugin (crash de snippet, senha vazada, 2FA) precisam aparecer.
        add_action('admin_enqueue_scripts', function() {
            wp_register_style('wpat-hide-notices', false, [], WPAT_VERSION);
            wp_enqueue_style('wpat-hide-notices');
            wp_add_inline_style('wpat-hide-notices', '.notice:not(.wpat-notice), .update-nag:not(.wpat-notice), .updated:not(.wpat-notice), .error:not(.wpat-notice), .is-dismissible:not(.wpat-notice) { display: none !important; }');
        });
    }

    // -- Disable Comments helpers --
    // Os 3 filtros `pre_option_*` retornam um valor não-falso e o WP usa esse retorno
    // em vez de consultar a option no banco. Mantém a configuração nativa intacta —
    // basta desativar a feature pra voltar ao comportamento original.
    public function force_comments_closed($pre) {
        return 'closed';
    }
    public function force_one($pre) {
        return '1';
    }
    public function force_one_day($pre) {
        return '1';
    }

    // -- Custom Login URL --

    public static function get_reserved_login_slugs() {
        return ['login', 'wp-login', 'admin', 'wp-admin', 'dashboard', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'wp', 'wordpress'];
    }

    public static function sanitize_login_slug($raw) {
        $slug = sanitize_title(trim((string) $raw));
        if (empty($slug) || in_array($slug, self::get_reserved_login_slugs(), true)) {
            return 'painel';
        }
        return $slug;
    }

    private function get_custom_login_slug() {
        return self::sanitize_login_slug($this->options['custom_login_slug'] ?? '');
    }

    private function register_custom_login_filters() {
        // Reescreve qualquer URL que contenha 'wp-login.php' para o slug customizado.
        // Cobre site_url(), login_url(), logout_url(), lostpassword_url(), register_url(),
        // network_site_url() e qualquer wp_redirect() destinado ao login.
        add_filter('site_url',          [$this, 'replace_login_in_url']);
        add_filter('network_site_url',  [$this, 'replace_login_in_url']);
        add_filter('wp_redirect',       [$this, 'replace_login_in_url']);
        add_filter('login_url',         [$this, 'replace_login_in_url']);
        add_filter('logout_url',        [$this, 'replace_login_in_url']);
        add_filter('lostpassword_url',  [$this, 'replace_login_in_url']);
        add_filter('register_url',      [$this, 'replace_login_in_url']);

        // login_init só dispara dentro do wp-login.php; usamos como gate pra 404 acesso direto.
        add_action('login_init', [$this, 'block_direct_login_access'], 0);
    }

    /**
     * Roda no construtor (durante plugins_loaded p10). Se a request path bate com
     * o slug customizado, força $pagenow e inclui wp-login.php — efetivamente
     * servindo o login do WP via uma URL diferente.
     */
    private function maybe_intercept_custom_login() {
        if (!isset($_SERVER['REQUEST_URI'])) {
            return;
        }

        $slug = $this->get_custom_login_slug();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- só extrai o path para comparar com o slug salvo; não é exibido nem gravado (sanitizar alteraria paths com %xx).
        $request_path = wp_parse_url((string) wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH);
        if (!is_string($request_path) || $request_path === '') {
            return;
        }

        $request_path = trim($request_path, '/');

        // Normaliza removendo o caminho da instalação. Aceita o caminho do home E o
        // do siteurl: com o WordPress no próprio diretório (siteurl /wp, home /), o
        // login_url() vira /wp/<slug> (site_url + filtro) enquanto o usuário também
        // pode digitar /<slug> — os dois precisam cair no login.
        $matched = false;
        foreach ($this->get_install_paths() as $base_path) {
            if ($base_path === '') {
                $candidate = $request_path;
            } elseif (strpos($request_path, $base_path . '/') === 0) {
                $candidate = substr($request_path, strlen($base_path) + 1);
            } elseif ($request_path === $base_path) {
                $candidate = '';
            } else {
                continue;
            }
            if ($candidate === $slug) {
                $matched = true;
                break;
            }
        }

        if ($matched) {
            $this->is_custom_login_request = true;
            global $pagenow;
            $pagenow = 'wp-login.php';
            // O wp-login.php só é carregado no wp_loaded. Antes, ele era incluído aqui,
            // no plugins_loaded — antes do init: constantes (AUTOSAVE_INTERVAL),
            // traduções e scripts ainda não existiam, e qualquer tela de login que
            // enfileirasse scripts (ex.: a etapa do 2FA) dava erro fatal. Além disso,
            // módulos criados depois do Utilities nunca registravam seus hooks de login.
            add_action('wp_loaded', [$this, 'load_custom_login_page'], PHP_INT_MAX);
        }
    }

    /**
     * Caminhos (sem barras) do home e do siteurl, o mais longo primeiro e sem repetir.
     * '' = instalação na raiz.
     */
    private function get_install_paths() {
        $paths = [];
        foreach ([home_url('/'), site_url('/')] as $url) {
            $path = wp_parse_url($url, PHP_URL_PATH);
            $paths[] = is_string($path) ? trim($path, '/') : '';
        }
        $paths = array_values(array_unique($paths));
        usort($paths, function ($a, $b) {
            return strlen($b) - strlen($a);
        });
        return $paths;
    }

    /**
     * Serve a tela de login pelo slug customizado (wp_loaded, com o WP já inicializado).
     */
    public function load_custom_login_page() {
        // O wp-login.php espera estas variáveis no escopo GLOBAL (login_header() faz
        // "global $error, $interim_login, $action"). Incluído de dentro de um método,
        // o código do topo do arquivo as criaria como locais sem isto.
        global $error, $interim_login, $action, $user_login;
        require_once ABSPATH . 'wp-login.php';
        exit;
    }

    public function replace_login_in_url($url) {
        if (!is_string($url) || strpos($url, 'wp-login.php') === false) {
            return $url;
        }
        return str_replace('wp-login.php', $this->get_custom_login_slug(), $url);
    }

    public function block_direct_login_access() {
        // Quando o request veio pelo slug customizado, maybe_intercept_custom_login
        // marca a flag e tudo bem. Sem a flag, é acesso direto a wp-login.php → 404.
        if ($this->is_custom_login_request) {
            return;
        }

        $this->send_404_and_exit();
    }

    private function send_404_and_exit() {
        global $wp_query;
        if ($wp_query instanceof WP_Query) {
            $wp_query->set_404();
        }
        status_header(404);
        nocache_headers();

        if (function_exists('get_404_template')) {
            $template = get_404_template();
            if ($template && file_exists($template)) {
                include $template;
                exit;
            }
        }

        wp_die(esc_html__('Página não encontrada.', 'unclutter-admin'), '404 Not Found', ['response' => 404]);
    }
}