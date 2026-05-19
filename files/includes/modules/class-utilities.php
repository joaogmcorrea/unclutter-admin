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
        $dom->loadXML($content, LIBXML_NONET | LIBXML_NOBLANKS);
        
        // Tags perigosas para remover
        $dangerous_tags = ['script', 'iframe', 'object', 'embed', 'foreignObject', 'applet', 'meta', 'link'];
        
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
                $attrs_to_remove = [];
                
                foreach ($element->attributes as $attr) {
                    $attr_name = strtolower($attr->name);
                    $attr_value = strtolower(trim($attr->value));
                    
                    // Remover event handlers (on*)
                    if (strpos($attr_name, 'on') === 0) {
                        $attrs_to_remove[] = $attr->name;
                        continue;
                    }
                    
                    // Remover URLs maliciosas em href, xlink:href, src, etc.
                    if (in_array($attr_name, ['href', 'xlink:href', 'src', 'data', 'formaction'])) {
                        if (preg_match('/^\s*(javascript|data|vbscript|mhtml):/i', $attr_value)) {
                            $attrs_to_remove[] = $attr->name;
                            continue;
                        }
                    }
                    
                    // Verificar valores que contêm protocolos perigosos
                    if (preg_match('/(javascript|vbscript|mhtml):/i', $attr_value)) {
                        $attrs_to_remove[] = $attr->name;
                    }
                }
                
                // Remover atributos marcados
                foreach ($attrs_to_remove as $attr_name) {
                    $element->removeAttribute($attr_name);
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
}