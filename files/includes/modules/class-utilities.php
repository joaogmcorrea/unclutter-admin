<?php
/**
 * Módulo Utilities
 * Gerencia: SVG Upload, WebP Conversion, Hide Admin Nags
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

        // WebP Conversion
        if (!empty($this->options['webp_conversion_enabled'])) {
            // Desativar big_image_size_threshold se vamos redimensionar nós mesmos
            if (!empty($this->options['webp_resize_enabled'])) {
                add_filter('big_image_size_threshold', '__return_false');
            }
            add_filter('wp_handle_upload', [$this, 'convert_to_webp']);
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
        if (array_key_exists('edit-comments.php', $menu_opts['hidden_items'])) {
            return; // já tá oculto
        }

        $menu_opts['hidden_items']['edit-comments.php'] = [];
        update_option($option_key, $menu_opts);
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
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        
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
        if ($file['type'] !== 'image/svg+xml' && $file['type'] !== 'text/xml') {
            // Verificação extra pela extensão caso o type falhe
            if (pathinfo($file['name'], PATHINFO_EXTENSION) !== 'svg') {
                return $file;
            }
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
            $file['error'] = __('SVG inválido ou malformado — não foi possível sanitizar. Corrija o arquivo e tente novamente.', 'wp-admin-toolkit');
            return $file;
        }

        // Tags perigosas para remover
        $dangerous_tags = ['script', 'iframe', 'object', 'embed', 'foreignObject', 'applet', 'meta', 'link', 'style'];
        
        // Converter NodeList para array ANTES de iterar (evita problemas com live collection)
        $all_elements = iterator_to_array($dom->getElementsByTagName('*'));
        
        foreach ($all_elements as $element) {
            // Verificar se o elemento ainda está no DOM (pode ter sido removido como filho)
            if (!$element->parentNode) {
                continue;
            }
            
            if (in_array(strtolower($element->tagName), $dangerous_tags)) {
                $element->parentNode->removeChild($element);
                continue;
            }

            // Atributos perigosos para verificar
            if ($element->hasAttributes()) {
                // Coletamos os NÓS de atributo (DOMAttr), não os nomes: atributos
                // com namespace (ex.: xlink:href) têm $attr->name == "href", e
                // removeAttribute('href') NÃO remove um atributo namespaced —
                // deixaria passar o vetor de XSS mais comum em SVG
                // (<a xlink:href="javascript:...">). removeAttributeNode remove o nó
                // real independentemente de namespace.
                $attrs_to_remove = [];

                foreach ($element->attributes as $attr) {
                    // localName ignora o prefixo de namespace (href, não xlink:href).
                    $attr_name  = strtolower($attr->localName);
                    $attr_value = strtolower(trim($attr->value));

                    // Remover event handlers (on*)
                    if (strpos($attr_name, 'on') === 0) {
                        $attrs_to_remove[] = $attr;
                        continue;
                    }

                    // Remover URLs maliciosas em href, xlink:href, src, etc.
                    if (in_array($attr_name, ['href', 'src', 'data', 'formaction'], true)) {
                        if (preg_match('/^\s*(javascript|data|vbscript|mhtml):/i', $attr_value)) {
                            $attrs_to_remove[] = $attr;
                            continue;
                        }
                    }

                    // Verificar valores que contêm protocolos perigosos
                    if (preg_match('/(javascript|vbscript|mhtml):/i', $attr_value)) {
                        $attrs_to_remove[] = $attr;
                    }
                }

                // Remover atributos marcados (por nó — cobre namespaced).
                foreach ($attrs_to_remove as $attr_node) {
                    $element->removeAttributeNode($attr_node);
                }
            }
        }
        
        // Salvar SVG limpo
        $cleaned_content = $dom->saveXML();
        file_put_contents($file_path, $cleaned_content);
        
        libxml_clear_errors();
        libxml_use_internal_errors($libxml_previous_state);

        return $file;
    }
    
    /**
     * Converte imagens para WebP no upload
     * CORREÇÃO: Try/Catch adicionado para proteção de memória
     * NOVO: Redimensionamento opcional por aresta longa
     */
    public function convert_to_webp($upload) {
        if (!in_array($upload['type'], ['image/jpeg', 'image/png', 'image/gif'])) {
            return $upload;
        }
        
        if (!extension_loaded('imagick') && !extension_loaded('gd')) {
            return $upload;
        }

        // Proteção contra estouro de memória ou erros de biblioteca
        try {
            $file_path = $upload['file'];
            
            // Verificação básica de existência
            if (!file_exists($file_path)) {
                return $upload;
            }

            $image_editor = wp_get_image_editor($file_path);
            
            if (is_wp_error($image_editor)) {
                return $upload;
            }
            
            // Redimensionar por aresta longa (se ativado)
            if (!empty($this->options['webp_resize_enabled'])) {
                $max_dimension = intval($this->options['webp_max_dimension'] ?? 2048);
                $max_dimension = max(100, min(4096, $max_dimension)); // Clamp entre 100-4096
                
                $size = $image_editor->get_size();
                
                // Só redimensiona se a imagem for maior que o limite
                if ($size['width'] > $max_dimension || $size['height'] > $max_dimension) {
                    // Passando o mesmo valor para width e height com crop=false
                    // O WP redimensiona baseando-se na aresta mais longa
                    $image_editor->resize($max_dimension, $max_dimension, false);
                }
            }
            
            // Definir qualidade
            $quality = $this->options['webp_quality'] ?? 80;
            $image_editor->set_quality($quality);
            
            // Gerar caminho do WebP
            $file_info = pathinfo($file_path);
            $dirname = $file_info['dirname'];
            $filename = $file_info['filename'];
            $new_filename = wp_unique_filename($dirname, $filename . '.webp');
            $new_file_path = $dirname . '/' . $new_filename;
            
            // Salvar como WebP
            $saved_image = $image_editor->save($new_file_path, 'image/webp');
            
            if (!is_wp_error($saved_image) && file_exists($saved_image['path'])) {
                // Atualizar dados do upload
                $upload['file'] = $saved_image['path'];
                $upload['url'] = str_replace(basename($upload['url']), basename($saved_image['path']), $upload['url']);
                $upload['type'] = 'image/webp';
                
                // Deletar original se configurado
                if (empty($this->options['webp_keep_original'])) {
                    unlink($file_path);
                }
            }
        } catch (Exception $e) {
            // Em caso de erro, silencia e mantém a imagem original
            // Opcional: error_log('WebP Conversion Error: ' . $e->getMessage());
            return $upload;
        } catch (Throwable $t) {
            // Captura erros fatais no PHP 7+
            return $upload;
        }
        
        return $upload;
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

        add_action('admin_head', function() {
            echo '<style>.notice:not(.wpat-notice), .update-nag, .updated, .error, .is-dismissible { display: none !important; }</style>';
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
        $request_path = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (!is_string($request_path) || $request_path === '') {
            return;
        }

        $request_path = trim($request_path, '/');

        // Normaliza removendo o caminho da instalação (instalação em subdiretório).
        $home_url_path = parse_url(home_url('/'), PHP_URL_PATH);
        $home_path = is_string($home_url_path) ? trim($home_url_path, '/') : '';
        if ($home_path !== '' && strpos($request_path, $home_path . '/') === 0) {
            $request_path = substr($request_path, strlen($home_path) + 1);
        } elseif ($home_path !== '' && $request_path === $home_path) {
            $request_path = '';
        }

        if ($request_path === $slug) {
            $this->is_custom_login_request = true;
            global $pagenow;
            $pagenow = 'wp-login.php';
            require_once ABSPATH . 'wp-login.php';
            exit;
        }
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

        wp_die(__('Página não encontrada.', 'wp-admin-toolkit'), '404 Not Found', ['response' => 404]);
    }
}