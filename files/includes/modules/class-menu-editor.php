<?php
/**
 * Módulo Menu Editor Avançado
 * Grupos colapsáveis, drag & drop, edição inline, Smart Renaming
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPAT_Menu_Editor {
    
    private $options;
    private $is_smart_enabled = false;

    // Mapa id-do-custom-item (como aparece em menu_order / custom_items[].group)
    // => slug real gravado em $menu por add_custom_items. Preenchido em runtime;
    // usado por apply_flat_order / apply_group_structure pra posicionar os custom
    // items no lugar escolhido pelo usuário (o slug real difere do id).
    private $custom_item_slugs = [];

    // Mapa inverso pela IDENTIDADE da entrada em $menu: id HTML ($menu[5],
    // 'menu-custom-<id>') => id do custom item. O slug real não serve pra isso:
    // um custom link que aponta pra uma página que já está no menu (ex.: edit.php)
    // tem o MESMO slug do item nativo, e a reordenação por slug achava um no lugar
    // do outro (o custom link sumia). Ver get_menu_item_ref().
    private $custom_item_refs = [];

    // Estrutura predefinida do Smart Renaming
    private $smart_rename_structure = [
        'loja' => [
            'label' => 'LOJA',
            'icon' => 'dashicons-store',
            'requires' => 'woocommerce',
            'items' => [
                'woocommerce' => 'WooCommerce',
                'edit.php?post_type=product' => 'Produtos',
                'edit.php?post_type=shop_order' => 'Pedidos',
                'wc-admin&path=/customers' => 'Clientes',
                'edit.php?post_type=shop_coupon' => 'Cupons',
                'wc-reports' => 'Relatórios',
                'wc-settings' => 'Configurações',
                'wc-admin&path=/payments/overview' => 'Pagamentos',
                'wc-admin&path=/marketing' => 'Marketing',
                'wc-admin&path=/analytics/overview' => 'Análises',
            ],
            'hide' => [],
        ],
        'blog' => [
            'label' => 'BLOG',
            'icon' => 'dashicons-admin-post',
            'items' => [
                'edit.php' => 'Posts',
                'edit-comments.php' => 'Comentários',
            ],
        ],
        'site' => [
            'label' => 'SITE',
            'icon' => 'dashicons-admin-home',
            'items' => [
                'index.php' => 'Painel',
                'themes.php' => 'Aparência',
                'upload.php' => 'Arquivos',
                'edit.php?post_type=wp_template' => 'Templates',
                'edit.php?post_type=page' => 'Páginas',
            ],
        ],
        'plugins' => [
            'label' => 'PLUGINS',
            'icon' => 'dashicons-admin-plugins',
            'items' => [
                'plugins.php' => 'Plugins',
            ],
            'include_all_plugins' => true,
        ],
        'configuracoes' => [
            'label' => 'CONFIGURAÇÕES',
            'icon' => 'dashicons-admin-settings',
            'items' => [
                'options-general.php' => 'Configurações',
                'tools.php' => 'Ferramentas',
                'users.php' => 'Usuários',
            ],
        ],
    ];
    
    public function __construct() {
        // Verificar se Smart Rename está habilitado
        $this->is_smart_enabled = get_option('wpat_smart_rename_enabled', false);
        
        // Carregar opções do modo correto
        if ($this->is_smart_enabled) {
            $this->options = get_option('wpat_menu_editor_smart', []);
        } else {
            $this->options = get_option('wpat_menu_editor', []);
        }
        
        $this->init_hooks();
    }
    
    private function init_hooks() {
        add_action('admin_menu', [$this, 'capture_menu'], 9999);
        add_action('admin_menu', [$this, 'apply_customizations'], 99999);
        
        // AJAX handlers
        add_action('wp_ajax_wpat_get_menu_structure', [$this, 'ajax_get_menu_structure']);
        add_action('wp_ajax_wpat_save_menu', [$this, 'ajax_save_menu']);
        add_action('wp_ajax_wpat_reset_menu', [$this, 'ajax_reset_menu']);
        add_action('wp_ajax_wpat_apply_smart_rename', [$this, 'ajax_apply_smart_rename']);
        add_action('wp_ajax_wpat_toggle_smart_rename', [$this, 'ajax_toggle_smart_rename']);
    }
    
    /**
     * Captura a estrutura original do menu
     */
    public function capture_menu() {
        global $menu, $submenu;

        if (empty($menu)) {
            return;
        }

        // Só captura pra quem administra o plugin. O snapshot é consumido só por
        // endpoints manage_options (editor + template). Antes, QUALQUER user logado
        // sobrescrevia o transient global com o SEU menu (filtrado por capability):
        // um editor navegando o wp-admin fazia o admin abrir o editor vendo um menu
        // sem Plugins/Usuários/Configurações — e o save então removia esses slugs
        // dos grupos. Capturar só pra admin elimina isso e ainda corta writes no hot path.
        if (!current_user_can('manage_options')) {
            return;
        }

        $captured = [];

        // O WP só ordena $menu (uksort + strnatcasecmp) DEPOIS do hook admin_menu, e o
        // core insere Posts/Páginas depois de Comentários. Sem ordenar aqui o editor
        // mostrava Dashboard, Mídia, Comentários, Posts, Páginas — e o primeiro
        // auto-save no modo flat gravava essa ordem errada no sidebar real.
        $sorted_menu = $menu;
        uksort($sorted_menu, 'strnatcasecmp');

        foreach ($sorted_menu as $position => $item) {
            $classes = isset($item[4]) ? $item[4] : '';
            $is_separator = (
                strpos($classes, 'wp-menu-separator') !== false
                || (empty($item[0]) && empty($item[2]))
            );

            if ($is_separator) {
                $captured[] = [
                    'type' => 'separator',
                    'position' => $position,
                    'id' => 'separator-' . $position,
                    'slug' => isset($item[2]) ? $item[2] : '',
                    'classes' => $classes,
                ];
                continue;
            }

            // Espelha o filtro de capability do WP (wp-admin/includes/menu.php):
            // sem isso, o editor lista itens que o usuário não consegue ver no sidebar real.
            if (!current_user_can($item[1])) {
                continue;
            }

            $menu_item = [
                'type' => 'menu',
                'id' => $item[2],
                'title' => $this->clean_title($item[0]),
                'title_raw' => $item[0],
                'capability' => $item[1],
                'slug' => $item[2],
                'icon' => isset($item[6]) ? $item[6] : 'dashicons-admin-generic',
                'position' => $position,
                'classes' => $classes,
                'submenu' => [],
            ];

            if (!empty($submenu[$item[2]])) {
                foreach ($submenu[$item[2]] as $sub_position => $sub_item) {
                    if (!current_user_can($sub_item[1])) {
                        continue;
                    }
                    $menu_item['submenu'][] = [
                        'type' => 'submenu',
                        'id' => $sub_item[2],
                        'title' => $this->clean_title($sub_item[0]),
                        'title_raw' => $sub_item[0],
                        'capability' => $sub_item[1],
                        'slug' => $sub_item[2],
                        'parent' => $item[2],
                        'position' => $sub_position,
                    ];
                }
            }

            $captured[] = $menu_item;
        }

        set_transient('wpat_original_menu', $captured, DAY_IN_SECONDS);
    }

    /**
     * Detecta slugs deixados em groups[].items[] por capturas antigas que confundiam
     * os separators nativos do WP (`separator1`, `separator2`, `separator-last`, etc.)
     * com itens vazios. Esses slugs não representam itens reais e devem ser ignorados
     * em qualquer leitura/escrita do option do Menu Editor.
     */
    private function is_phantom_separator_slug($slug) {
        return is_string($slug) && preg_match('/^separator[-_]?(?:\d+|last)$/i', $slug);
    }
    
    /**
     * Remove tags HTML e contadores do título (preserva badge).
     * Public porque é usado por callbacks de usort em apply_group_structure (sort_alpha por grupo).
     */
    public function clean_title($title) {
        // Preservar badge de contagem
        preg_match('/<span class="[^"]*awaiting-mod[^"]*"[^>]*>([0-9]+)<\/span>/i', $title, $badge_match);
        $badge = isset($badge_match[1]) ? ' (' . $badge_match[1] . ')' : '';
        
        // Remove spans
        $title = preg_replace('/<span[^>]*>.*?<\/span>/i', '', $title);
        return trim(wp_strip_all_tags($title)) . $badge;
    }
    
    /**
     * Aplica customizações ao menu
     */
    public function apply_customizations() {
        global $menu, $submenu;
        
        if (!$this->is_enabled()) {
            return;
        }
        
        $hidden_items = $this->options['hidden_items'] ?? [];
        $renamed_items = $this->options['renamed_items'] ?? [];
        $icon_changes = $this->options['icon_changes'] ?? [];
        $groups = $this->options['groups'] ?? [];
        $custom_items = $this->options['custom_items'] ?? [];
        $menu_order = $this->options['menu_order'] ?? [];

        if (!$this->should_apply_customizations()) {
            return;
        }

        // 1. Ocultar itens
        if (!empty($hidden_items)) {
            $this->hide_menu_items($hidden_items);
        }

        // 2. Renomear itens
        if (!empty($renamed_items)) {
            $this->rename_menu_items($renamed_items);
        }

        // 3. Alterar ícones
        if (!empty($icon_changes)) {
            $this->change_icons($icon_changes);
        }

        // 4. Adicionar custom items ao menu
        if (!empty($custom_items)) {
            $this->add_custom_items($custom_items);
        }

        // 5. Reordenar: Smart Renaming usa grupos; modo flat usa menu_order salvo pelo editor.
        //    apply_group_structure suporta sort_alpha por grupo (ordena itens A-Z internamente).
        if ($this->is_smart_enabled && !empty($groups)) {
            $this->apply_group_structure($groups);
        } elseif (!$this->is_smart_enabled && !empty($menu_order)) {
            $this->apply_flat_order($menu_order);
        }
    }

    /**
     * Separator nativo do WP (separator1/2/last, separator-woocommerce...). Detecção
     * pela classe em $menu[4]: o slug NÃO é vazio, então checar título/slug vazio não basta.
     */
    private function is_native_separator($menu_item) {
        $classes = isset($menu_item[4]) ? (string) $menu_item[4] : '';
        return strpos($classes, 'wp-menu-separator') !== false;
    }

    /**
     * Referência de uma entrada de $menu no vocabulário das options do editor
     * (menu_order / groups[].items): o id do custom item (custom_<ts>) quando a entrada
     * foi criada por add_custom_items, ou o slug ($menu[2]) para todo o resto.
     *
     * Identificar custom items pelo id HTML ($menu[5]) e não pelo slug evita colisão:
     * um custom link para "edit.php" tem o mesmo slug do item Posts nativo.
     */
    private function get_menu_item_ref($menu_item) {
        $html_id = isset($menu_item[5]) ? (string) $menu_item[5] : '';
        if ($html_id !== '' && isset($this->custom_item_refs[$html_id])) {
            return $this->custom_item_refs[$html_id];
        }
        return isset($menu_item[2]) ? (string) $menu_item[2] : '';
    }

    /**
     * Entrada que não representa item real: vazia (sem título e sem slug) ou slug phantom
     * de captura antiga. Separators nativos são tratados à parte (is_native_separator).
     */
    private function is_discardable_menu_entry($menu_item) {
        if (!isset($menu_item[2])) return true;
        if (empty($menu_item[0]) && empty($menu_item[2])) return true;
        return $this->is_phantom_separator_slug($menu_item[2]) && !$this->is_native_separator($menu_item);
    }

    /**
     * Modo flat (Smart Renaming OFF): reordena $menu segundo a lista de refs em $menu_order.
     * Itens não listados (ex.: plugin novo) vão pro fim, na ordem visual do WP.
     *
     * Separators nativos: o editor não os mostra nem os salva em menu_order, então eles são
     * re-inseridos "ancorados" ao item que os precede na ordem visual do WP — depois de
     * colocar o item X, se no menu original X era seguido por um separator, ele vai logo
     * após X. Assim o separator acompanha o item quando o usuário o arrasta. Antes eles
     * eram descartados e o menu flat ficava sem nenhum separator após o primeiro save.
     */
    private function apply_flat_order($menu_order) {
        global $menu;

        if (empty($menu) || !is_array($menu)) {
            return;
        }

        // $menu ainda NÃO está ordenado neste hook (o WP faz uksort + strnatcasecmp só
        // depois do admin_menu, e o core insere Posts/Páginas depois de Comentários).
        // "Ordem original" = cópia ordenada do mesmo jeito que o WP vai ordenar.
        $sorted = $menu;
        uksort($sorted, 'strnatcasecmp');

        // 1. Índice ref => entrada (primeira ocorrência) e âncora de cada separator.
        //    A âncora é o último item NÃO-separator visto antes dele. Como hide_menu_items
        //    já removeu os itens ocultos de $menu, um separator que vinha depois de um item
        //    oculto ancora no item visível anterior — e dois separators que ficaram
        //    encostados (itens entre eles ocultos) disputam a mesma âncora: só o primeiro
        //    fica, então não empilham. Separator sem item antes (início do menu) é descartado.
        $by_ref = [];
        $separator_after = []; // ref do item âncora => entrada do separator
        $prev_ref = null;
        foreach ($sorted as $menu_item) {
            if ($this->is_native_separator($menu_item)) {
                if ($prev_ref !== null && !isset($separator_after[$prev_ref])) {
                    $separator_after[$prev_ref] = $menu_item;
                }
                continue;
            }
            if ($this->is_discardable_menu_entry($menu_item)) continue;

            $ref = $this->get_menu_item_ref($menu_item);
            // Slug duplicado (dois plugins com o mesmo slug): só a 1ª ocorrência entra
            // (o editor também só consegue listar/salvar uma). A âncora vale pra ela.
            if (!isset($by_ref[$ref])) {
                $by_ref[$ref] = $menu_item;
            }
            $prev_ref = $ref;
        }

        // 2. Ordem final dos itens (sem separators): primeiro a ordem salva, depois o resto.
        $ordered_refs = [];
        $used = [];
        foreach ((array) $menu_order as $ref) {
            $ref = (string) $ref;
            if ($this->is_phantom_separator_slug($ref)) continue;
            if (!isset($by_ref[$ref]) || isset($used[$ref])) continue;
            $ordered_refs[] = $ref;
            $used[$ref] = true;
        }
        foreach ($by_ref as $ref => $menu_item) {
            if (isset($used[$ref])) continue;
            $ordered_refs[] = $ref;
            $used[$ref] = true;
        }

        // 3. Monta o menu intercalando os separators ancorados. Por construção:
        //    - separator só entra logo DEPOIS de um item → nunca no início, nunca dois seguidos;
        //    - cada separator tem no máximo uma âncora e cada ref aparece uma vez → nunca duplica.
        //    Só o fim precisa de poda. (O WP também limpa separators adjacentes depois do
        //    hook, mas só os que ficam adjacentes após o filtro de capability — não
        //    dependemos disso.)
        $new_menu = [];
        $position = 0;
        foreach ($ordered_refs as $ref) {
            $new_menu[$position++] = $by_ref[$ref];
            if (isset($separator_after[$ref])) {
                $new_menu[$position++] = $separator_after[$ref];
            }
        }

        // Nunca terminar com separator (ex.: o último item da ordem era âncora).
        while (!empty($new_menu)) {
            $last_key = array_key_last($new_menu);
            if (!$this->is_native_separator($new_menu[$last_key])) break;
            unset($new_menu[$last_key]);
        }

        $menu = $new_menu;
    }
    
    /**
     * Adiciona itens customizados ao menu global do WordPress
     */
    private function add_custom_items($custom_items) {
        global $menu;
        
        if (empty($custom_items)) {
            return;
        }
        
        // Encontrar a maior posição usada. Cast pra int: plugins registram posições
        // decimais ('26.1234'); somar 1 a uma string decimal gera float e usar float
        // como chave de array emite deprecation no PHP 8.1+ ("loses precision").
        $max_position = 0;
        foreach ($menu as $position => $item) {
            $numeric_position = (int) floor((float) $position);
            if ($numeric_position > $max_position) {
                $max_position = $numeric_position;
            }
        }

        $position = $max_position + 1;
        
        // Armazenar links externos para redirecionamento
        $external_links = [];
        
        foreach ($custom_items as $item) {
            // Pular separadores e labels - eles são visuais apenas
            if (empty($item['title'])) {
                continue;
            }
            
            $type = $item['type'] ?? 'link';
            if ($type === 'separator' || $type === 'label') {
                continue;
            }
            
            $url = !empty($item['url']) ? $item['url'] : '#';
            $icon = !empty($item['icon']) ? $item['icon'] : 'dashicons-admin-links';
            $item_id = !empty($item['id']) ? $item['id'] : 'custom_' . $position;
            
            // Verificar se URL é externa
            $is_external = (strpos($url, 'http://') === 0 || strpos($url, 'https://') === 0);
            
            // Verificar se é URL admin interna (sem http)
            $is_admin_url = !$is_external && (
                strpos($url, '.php') !== false || 
                strpos($url, 'admin.php') !== false ||
                strpos($url, '?page=') !== false
            );
            
            if ($is_external) {
                // Link externo: criar slug único para redirecionamento
                $menu_slug = 'wpat-ext-' . sanitize_key($item_id);
                $external_links[$menu_slug] = $url;
            } else if ($is_admin_url) {
                // URL admin interna: usar direto
                $menu_slug = $url;
            } else {
                // Outro tipo de link
                $menu_slug = $url;
            }

            // Registra o mapeamento id => slug real. menu_order e custom_items[].group
            // referenciam o item pelo seu id (ex.: custom_123); o slug em $menu[2] é
            // outra coisa (wpat-ext-... ou a URL). Sem o mapa, a reordenação nunca
            // encontrava o item e ele caía sempre no fim do menu.
            $this->custom_item_slugs[$item_id] = $menu_slug;
            $html_id = 'menu-custom-' . sanitize_html_class($item_id);
            $this->custom_item_refs[$html_id] = $item_id;

            // Capability 'read': custom items são links (frequentemente client-facing).
            // A EXIBIÇÃO já é escopada por apply_to_roles em should_apply_customizations
            // — quando roles são definidas, apply_customizations nem roda pra quem está
            // fora delas. 'read' aqui é intencional pra permitir links visíveis a users
            // de baixo privilégio quando o admin assim configurou.
            $menu[$position] = [
                $item['title'],                                    // [0] Título
                'read',                                            // [1] Capability
                $menu_slug,                                        // [2] Slug/URL
                $item['title'],                                    // [3] Page title
                'menu-top menu-custom-item',                       // [4] Classes
                $html_id,                                          // [5] ID (vira o id do <li>; admin-menu-groups.js acha o item por ele)
                $icon,                                             // [6] Ícone
            ];

            $position++;
        }
        
        // Registrar páginas para links externos
        if (!empty($external_links)) {
            $this->register_external_link_redirects($external_links);
        }
    }
    
    /**
     * Registra páginas de redirecionamento para links externos
     */
    private function register_external_link_redirects($links) {
        foreach ($links as $slug => $url) {
            $hook = add_submenu_page(
                '', // Parent slug vazio = página oculta (null emite deprecation no PHP 8.1+)
                '',
                '',
                'read',
                $slug,
                '__return_null' // callback de render não é usado — redirecionamos antes do output
            );

            // Redireciona no hook load-{$hook}, que dispara ANTES de qualquer output do
            // admin. No callback de render o admin-header.php já foi enviado, então
            // wp_redirect falharia ("headers already sent"). esc_url_raw (não esc_url):
            // esc_url codifica & como &#038; e trunca a URL no Location.
            if ($hook) {
                add_action('load-' . $hook, function() use ($url) {
                    wp_redirect(esc_url_raw($url));
                    exit;
                });
            }
        }
    }
    
    public function is_enabled() {
        return !empty($this->options['enabled']);
    }

    /**
     * Decide se o grupo inteiro deve ser ocultado para o usuário atual.
     * Espelha a lógica de hide_menu_items por item:
     * - `hidden_roles` ausente → grupo visível
     * - `hidden_roles` array vazio → ocultar para todos
     * - `hidden_roles` com roles → ocultar só pra usuários que têm uma dessas roles
     */
    private function should_hide_group($group) {
        if (!isset($group['hidden_roles']) || !is_array($group['hidden_roles'])) {
            return false;
        }
        $roles = $group['hidden_roles'];
        if (empty($roles)) {
            return true;
        }
        $user = wp_get_current_user();
        return !empty(array_intersect($user->roles, $roles));
    }
    
    /**
     * Classe CSS que marca, no <li> do sidebar, os itens de um grupo do Smart Renaming.
     * O admin-menu-groups.js monta o mesmo nome a partir de groups[].id (ver groupClass()).
     */
    private function group_css_class($group_id) {
        $group_id = sanitize_html_class((string) $group_id);
        return $group_id === '' ? '' : 'wpat-group-' . $group_id;
    }

    private function should_apply_customizations() {
        $apply_to_roles = $this->options['apply_to_roles'] ?? [];
        if (empty($apply_to_roles)) return true;
        $user = wp_get_current_user();
        return !empty(array_intersect($user->roles, $apply_to_roles));
    }
    
    private function hide_menu_items($items_to_hide) {
        global $menu, $submenu;
        $user = wp_get_current_user();
        $user_roles = $user->roles;
        
        foreach ($items_to_hide as $item_id => $roles) {
            if (is_array($roles) && !empty($roles)) {
                if (empty(array_intersect($user_roles, $roles))) continue;
            }
            
            if (strpos($item_id, '::') !== false) {
                list($parent, $sub_slug) = explode('::', $item_id);
                if (isset($submenu[$parent])) {
                    foreach ($submenu[$parent] as $key => $sub_item) {
                        if ($sub_item[2] === $sub_slug) {
                            unset($submenu[$parent][$key]);
                            break;
                        }
                    }
                }
            } else {
                foreach ($menu as $key => $item) {
                    if (isset($item[2]) && $item[2] === $item_id) {
                        unset($menu[$key]);
                        if (isset($submenu[$item_id])) unset($submenu[$item_id]);
                        break;
                    }
                }
            }
        }
    }
    
    private function rename_menu_items($renamed_items) {
        global $menu, $submenu;
        
        foreach ($renamed_items as $item_id => $new_title) {
            if (empty($new_title)) continue;
            
            if (strpos($item_id, '::') !== false) {
                list($parent, $sub_slug) = explode('::', $item_id);
                if (isset($submenu[$parent])) {
                    foreach ($submenu[$parent] as $key => $sub_item) {
                        if ($sub_item[2] === $sub_slug) {
                            $submenu[$parent][$key][0] = $new_title;
                            break;
                        }
                    }
                }
            } else {
                foreach ($menu as $key => $item) {
                    if (isset($item[2]) && $item[2] === $item_id) {
                        $menu[$key][0] = $new_title;
                        break;
                    }
                }
            }
        }
    }
    
    private function change_icons($icon_changes) {
        global $menu;
        foreach ($icon_changes as $item_id => $new_icon) {
            if (empty($new_icon)) continue;
            foreach ($menu as $key => $item) {
                if (isset($item[2]) && $item[2] === $item_id) {
                    $menu[$key][6] = $new_icon;
                    break;
                }
            }
        }
    }
    
    private function apply_group_structure($groups) {
        global $menu;

        if (empty($menu) || !is_array($menu)) {
            return;
        }

        $new_menu = [];
        $position = 0;
        $used_items = []; // ref => true

        // Índice ref => entrada de $menu, na ordem visual do WP ($menu ainda não está
        // ordenado neste hook). ref = id do custom item (custom_<ts>) ou slug — o mesmo
        // vocabulário de groups[].items. Ver get_menu_item_ref().
        $sorted = $menu;
        uksort($sorted, 'strnatcasecmp');
        $by_ref = [];
        foreach ($sorted as $menu_item) {
            if (!isset($menu_item[2])) continue;
            $ref = $this->get_menu_item_ref($menu_item);
            if (!isset($by_ref[$ref])) {
                $by_ref[$ref] = $menu_item;
            }
        }

        // Custom items: a posição dentro do grupo vem do próprio id em groups[].items
        // (gravado pelo editor na ordem do DOM). Dados antigos só têm custom_items[].group;
        // pra esses mantemos o comportamento anterior: entram no FIM do grupo indicado.
        $listed_refs = [];
        foreach ($groups as $group) {
            foreach ((array) ($group['items'] ?? []) as $ref) {
                $listed_refs[(string) $ref] = true;
            }
        }
        $legacy_custom_by_group = [];
        foreach (($this->options['custom_items'] ?? []) as $ci) {
            $ci_id = (string) ($ci['id'] ?? '');
            $ci_group = (string) ($ci['group'] ?? '');
            if ($ci_id === '' || $ci_group === '' || isset($listed_refs[$ci_id])) continue;
            $legacy_custom_by_group[$ci_group][] = $ci_id;
        }

        foreach ($groups as $group) {
            // Hide group inteiro pra roles especificadas (espelha a lógica de hide_menu_items
            // por item). Quando o grupo é ocultado, seus itens NÃO entram no new_menu e
            // o separator final também é pulado — o grupo simplesmente não existe na sidebar.
            $group_id = (string) ($group['id'] ?? '');
            // Refs deste grupo = items[] (slugs e ids de custom na posição salva) +
            // custom items legados atribuídos a ele (no fim).
            $group_refs = array_map('strval', (array) ($group['items'] ?? []));
            if ($group_id !== '' && !empty($legacy_custom_by_group[$group_id])) {
                $group_refs = array_merge($group_refs, $legacy_custom_by_group[$group_id]);
            }

            if ($this->should_hide_group($group)) {
                // Marcar os items deste grupo como "consumidos" pra eles não caírem no
                // bloco ungrouped no final do método (senão sumiriam do grupo mas ficariam
                // soltos no fim do menu).
                foreach ($group_refs as $ref) {
                    if (!$this->is_phantom_separator_slug($ref)) {
                        $used_items[$ref] = true;
                    }
                }
                continue;
            }

            // Resolver itens deste grupo na ordem de items[] (custom legados no fim).
            $resolved = [];
            foreach ($group_refs as $ref) {
                if ($this->is_phantom_separator_slug($ref)) continue;
                if (!isset($by_ref[$ref]) || isset($used_items[$ref])) continue;
                if ($this->is_native_separator($by_ref[$ref])) continue;
                $resolved[] = ['slug' => $ref, 'item' => $by_ref[$ref]];
                $used_items[$ref] = true;
            }

            // sort_alpha por grupo: quando o usuário liga, ordena os itens deste grupo A-Z pelo título.
            // O título considera renomeação aplicada via Smart Renaming (ou WP default).
            if (!empty($group['sort_alpha'])) {
                $self = $this;
                usort($resolved, function ($a, $b) use ($self) {
                    $titleA = $self->clean_title($a['item'][0] ?? '');
                    $titleB = $self->clean_title($b['item'][0] ?? '');
                    return strcasecmp($titleA, $titleB);
                });
            }

            // Cada item ganha a classe do grupo ($menu[4] vira o class do <li>): o
            // admin-menu-groups.js põe o header e o recolher exatamente nos itens que este
            // método colocou no grupo. Antes o JS adivinhava pelo href e errava quando o item
            // não estava no sidebar: com o BLOG oculto, "edit.php" (Posts) casava com Páginas
            // (edit.php?post_type=page) e o header BLOG aparecia no meio do SITE (Sessão 25).
            $group_class = $this->group_css_class($group_id);
            foreach ($resolved as $entry) {
                $item = $entry['item'];
                if ($group_class !== '') {
                    $item[4] = trim((isset($item[4]) ? (string) $item[4] : '') . ' ' . $group_class);
                }
                $new_menu[$position++] = $item;
            }

            // Sem separator após grupo — decisão de v0.5.0+ a pedido do user. O sidebar fica
            // limpo entre os grupos; a separação visual fica por conta do header LI da
            // admin-menu-groups.js no estado expandido (e nada no folded).
        }

        // Itens não agrupados (fallback): tudo que existe em $menu e não está em nenhum grupo
        // — plugin instalado depois, item removido de um grupo no editor, grupos preservados
        // ao reativar o Smart Renaming — entra no fim, na ordem visual do WP. Nada some.
        foreach ($sorted as $menu_item) {
            if (!isset($menu_item[2])) continue;
            if (empty($menu_item[0]) && empty($menu_item[2])) continue;

            // Separators nativos do WP ficam órfãos depois do reagrupamento (decisão v0.5.0+:
            // sem separators entre grupos), então são descartados aqui.
            if ($this->is_native_separator($menu_item)) {
                continue;
            }

            if (isset($used_items[$this->get_menu_item_ref($menu_item)])) continue;

            $new_menu[$position] = $menu_item;
            $position++;
        }

        $menu = $new_menu;
    }

    /**
     * Aplica a regra "Restringir Acesso ao Plugin" (Utilities) nos endpoints AJAX do
     * Menu Editor. O nonce wpat_nonce vale 12–24h: um admin restringido que estava com
     * a página aberta antes da restrição continuaria editando o menu com ele. Mesmo
     * padrão de ajax_save_settings no core. Encerra o request (wp_send_json_error) se
     * o usuário não tem acesso.
     *
     * Chamar SÓ em tempo de request: este módulo é instanciado dentro do construtor de
     * WPAT_Core, então chamar WPAT_Core::user_can_access_plugin() no nosso construtor
     * recriaria o singleton em loop.
     */
    private function deny_if_no_plugin_access() {
        if (!WPAT_Core::user_can_access_plugin()) {
            wp_send_json_error(['message' => __('Sem acesso ao plugin.', 'wp-admin-toolkit')], 403);
        }
    }

    public function ajax_get_menu_structure() {
        check_ajax_referer('wpat_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permissão negada', 'wp-admin-toolkit')]);
        }

        $this->deny_if_no_plugin_access();
        
        $original_menu = get_transient('wpat_original_menu');
        
        if (empty($original_menu)) {
            wp_send_json_error(['message' => __('Menu não capturado. Recarregue a página.', 'wp-admin-toolkit')]);
        }
        
        // IMPORTANTE: Recarregar estado do Smart Rename e opções do banco
        $is_smart_enabled = get_option('wpat_smart_rename_enabled', false);
        
        if ($is_smart_enabled) {
            $options = get_option('wpat_menu_editor_smart', []);
        } else {
            $options = get_option('wpat_menu_editor', []);
        }
        
        $hidden_items = $options['hidden_items'] ?? [];
        $renamed_items = $options['renamed_items'] ?? [];
        $icon_changes = $options['icon_changes'] ?? [];
        $custom_items = $options['custom_items'] ?? [];
        
        foreach ($original_menu as &$item) {
            if ($item['type'] === 'separator') continue;
            
            $slug = $item['slug'];
            $item['hidden'] = isset($hidden_items[$slug]);
            $item['hidden_roles'] = $hidden_items[$slug] ?? [];
            $item['custom_title'] = $renamed_items[$slug] ?? '';
            $item['custom_icon'] = $icon_changes[$slug] ?? '';
            
            foreach ($item['submenu'] as &$sub) {
                $full_id = $slug . '::' . $sub['slug'];
                $sub['hidden'] = isset($hidden_items[$full_id]);
                $sub['hidden_roles'] = $hidden_items[$full_id] ?? [];
                $sub['custom_title'] = $renamed_items[$full_id] ?? '';
            }
        }
        
        // Higieniza groups antes de devolver pro editor: tira phantom seps que sobraram de
        // capturas antigas e desduplica slugs entre grupos (espelhando apply_group_structure).
        $clean_groups = [];
        $seen_slugs   = [];
        foreach (($options['groups'] ?? []) as $group) {
            $items = [];
            foreach ((array) ($group['items'] ?? []) as $slug) {
                if ($this->is_phantom_separator_slug($slug)) continue;
                if (in_array($slug, $seen_slugs, true)) continue;
                $items[] = $slug;
                $seen_slugs[] = $slug;
            }
            $group['items'] = $items;
            $clean_groups[] = $group;
        }

        wp_send_json_success([
            'menu' => $original_menu,
            'groups' => $clean_groups,
            'options' => [
                'hidden_items' => $hidden_items,
                'renamed_items' => $renamed_items,
                'icon_changes' => $icon_changes,
                'custom_items' => $custom_items,
                'menu_order' => $options['menu_order'] ?? [],
            ],
            'is_smart_enabled' => (bool) $is_smart_enabled,
            'woocommerce_active' => class_exists('WooCommerce'),
        ]);
    }
    
    public function ajax_save_menu() {
        check_ajax_referer('wpat_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permissão negada', 'wp-admin-toolkit')]);
        }

        $this->deny_if_no_plugin_access();
        
        // CORREÇÃO: Decodificar JSON único enviado pelo JavaScript
        $raw_data = isset($_POST['menu_data']) ? stripslashes($_POST['menu_data']) : '';

        if (empty($raw_data)) {
            wp_send_json_error(['message' => __('Dados não recebidos', 'wp-admin-toolkit')]);
        }
        
        $data = json_decode($raw_data, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            wp_send_json_error([
                'message' => __('Erro ao decodificar dados: ', 'wp-admin-toolkit') . json_last_error_msg(),
                'debug' => substr($raw_data, 0, 200)
            ]);
        }

        // Extrair e sanitizar dados
        $enabled = isset($data['enabled']) ? intval($data['enabled']) : 1;
        $groups = isset($data['groups']) && is_array($data['groups']) ? $this->sanitize_groups($data['groups']) : [];
        $hidden_items = isset($data['hidden_items']) && is_array($data['hidden_items']) ? $this->sanitize_hidden_items($data['hidden_items']) : [];
        $renamed_items = isset($data['renamed_items']) && is_array($data['renamed_items']) ? $this->sanitize_renamed_items($data['renamed_items']) : [];
        $icon_changes = isset($data['icon_changes']) && is_array($data['icon_changes']) ? $this->sanitize_icon_changes($data['icon_changes']) : [];
        $apply_to_roles = isset($data['apply_to_roles']) && is_array($data['apply_to_roles']) ? array_map('sanitize_key', $data['apply_to_roles']) : [];
        $custom_items = isset($data['custom_items']) && is_array($data['custom_items']) ? $this->sanitize_custom_items($data['custom_items']) : [];
        $menu_order = isset($data['menu_order']) && is_array($data['menu_order']) ? $this->sanitize_menu_order($data['menu_order']) : [];

        // groups[].items agora também carrega ids de custom items (custom_<ts>) na posição
        // do DOM. Reconcilia com custom_items: o grupo que contém o id é a verdade.
        $this->reconcile_custom_items_with_groups($groups, $custom_items, $menu_order);

        $options = [
            'enabled' => $enabled,
            'groups' => $groups,
            'hidden_items' => $hidden_items,
            'renamed_items' => $renamed_items,
            'icon_changes' => $icon_changes,
            'apply_to_roles' => $apply_to_roles,
            'custom_items' => $custom_items,
            'menu_order' => $menu_order,
            'last_modified' => current_time('mysql'),
        ];

        // Salvar na option correta baseado no modo atual
        $option_name = $this->is_smart_enabled ? 'wpat_menu_editor_smart' : 'wpat_menu_editor';
        $result = update_option($option_name, $options);
        
        // Limpar transient para forçar recaptura
        delete_transient('wpat_original_menu');
        
        // Verificar se salvou corretamente
        $saved = get_option($option_name);
        if ($saved && isset($saved['last_modified']) && $saved['last_modified'] === $options['last_modified']) {
            wp_send_json_success([
                'message' => __('Menu salvo!', 'wp-admin-toolkit'),
                'saved_to' => $option_name,
                'groups_count' => count($groups),
                'custom_items_count' => count($custom_items),
                'hidden_items_count' => count($hidden_items),
                'renamed_items_count' => count($renamed_items),
            ]);
        } else {
            wp_send_json_error([
                'message' => __('Falha ao verificar salvamento', 'wp-admin-toolkit'),
                'option_name' => $option_name,
            ]);
        }
    }
    
    private function sanitize_slug_map($items) {
        if (!is_array($items)) return [];
        $sanitized = [];
        foreach ($items as $slug => $value) {
            $slug  = sanitize_text_field($slug);
            $value = sanitize_text_field($value);
            if ($slug !== '' && $value !== '') {
                $sanitized[$slug] = $value;
            }
        }
        return $sanitized;
    }

    private function sanitize_renamed_items($items) {
        return $this->sanitize_slug_map($items);
    }

    private function sanitize_icon_changes($items) {
        return $this->sanitize_slug_map($items);
    }
    
    private function sanitize_custom_items($items) {
        $sanitized = [];
        foreach ((array) $items as $item) {
            $sanitized[] = [
                'id' => sanitize_key($item['id'] ?? uniqid('custom_')),
                'type' => sanitize_key($item['type'] ?? 'link'),
                'title' => sanitize_text_field($item['title'] ?? ''),
                'icon' => sanitize_text_field($item['icon'] ?? 'dashicons-admin-links'),
                'url' => esc_url_raw($item['url'] ?? ''),
                'group' => sanitize_key($item['group'] ?? ''),
            ];
        }
        return $sanitized;
    }
    
    private function sanitize_groups($groups) {
        $sanitized = [];
        $seen_items = [];

        foreach ((array) $groups as $group) {
            if (!is_array($group)) continue;
            $clean_items = [];
            // items[] aceita slugs de $menu E ids de custom items (custom_<ts>), estes na
            // posição em que o usuário os colocou no grupo. sanitize_text_field preserva
            // ambos; a consistência com custom_items é feita depois, em
            // reconcile_custom_items_with_groups().
            foreach ((array) ($group['items'] ?? []) as $raw_item) {
                $item = sanitize_text_field($raw_item);
                if ($item === '') continue;
                if ($this->is_phantom_separator_slug($item)) continue;
                // Um mesmo slug em dois grupos nunca renderiza em ambos (apply_group_structure
                // dedup por used_items); persistir duplicado só polui o option.
                if (in_array($item, $seen_items, true)) continue;
                $clean_items[] = $item;
                $seen_items[] = $item;
            }

            $sanitized_group = [
                'id' => sanitize_key($group['id'] ?? uniqid('group_')),
                'label' => sanitize_text_field($group['label'] ?? ''),
                'icon' => sanitize_text_field($group['icon'] ?? 'dashicons-admin-generic'),
                'items' => $clean_items,
                'collapsed' => !empty($group['collapsed']),
                'sort_alpha' => !empty($group['sort_alpha']),
            ];

            // hidden_roles é OPCIONAL — só persistimos quando o usuário definiu.
            // A ausência do campo significa "grupo visível pra todos"; uma chave existindo
            // (mesmo com array vazio) significa "ocultar". Espelha o contrato do hidden_items.
            // array_values: garante lista (JSON array). Chaves não sequenciais virariam
            // objeto no JSON e o editor não reconheceria as roles marcadas.
            if (array_key_exists('hidden_roles', $group) && is_array($group['hidden_roles'])) {
                $sanitized_group['hidden_roles'] = array_values(array_map('sanitize_key', $group['hidden_roles']));
            }

            $sanitized[] = $sanitized_group;
        }
        return $sanitized;
    }

    /**
     * Id no formato que o editor gera para custom items: 'custom_' + Date.now() (JS) ou
     * uniqid (fallback do sanitize_custom_items). Formato estrito de propósito: um slug
     * real de plugin pode começar com "custom_" (ex.: custom_reports) e não pode ser
     * confundido com um custom item removido.
     */
    private function looks_like_custom_item_id($ref) {
        return is_string($ref) && preg_match('/^custom_(?:\d{10,}|[0-9a-f]{13})$/', $ref);
    }

    /**
     * Mantém groups[].items / menu_order coerentes com custom_items no save:
     * - o grupo cujo items[] contém o id do custom item vira o custom_items[].group dele
     *   (a posição no DOM é a verdade; custom_items[].group fica só como compat/legado);
     * - ids de custom item que não existem mais em custom_items (item removido) saem
     *   de items[] e de menu_order — sem lixo no option.
     */
    private function reconcile_custom_items_with_groups(array &$groups, array &$custom_items, array &$menu_order = []) {
        $custom_ids = [];
        foreach ($custom_items as $ci) {
            if (!empty($ci['id'])) {
                $custom_ids[$ci['id']] = true;
            }
        }

        $owner = [];
        foreach ($groups as &$group) {
            $items = [];
            foreach ($group['items'] as $ref) {
                if (isset($custom_ids[$ref])) {
                    $owner[$ref] = $group['id'];
                } elseif ($this->looks_like_custom_item_id($ref)) {
                    continue; // custom item removido
                }
                $items[] = $ref;
            }
            $group['items'] = $items;
        }
        unset($group);

        foreach ($custom_items as &$ci) {
            if (isset($owner[$ci['id']])) {
                $ci['group'] = $owner[$ci['id']];
            }
        }
        unset($ci);

        $menu_order = array_values(array_filter($menu_order, function ($ref) use ($custom_ids) {
            return isset($custom_ids[$ref]) || !$this->looks_like_custom_item_id($ref);
        }));
    }

    /**
     * Sanitiza menu_order (modo flat): preserva ordem mas remove duplicatas e phantom seps.
     */
    private function sanitize_menu_order($menu_order) {
        $seen = [];
        $clean = [];
        foreach ((array) $menu_order as $raw) {
            $slug = sanitize_text_field($raw);
            if ($slug === '') continue;
            if ($this->is_phantom_separator_slug($slug)) continue;
            if (in_array($slug, $seen, true)) continue;
            $seen[] = $slug;
            $clean[] = $slug;
        }
        return $clean;
    }

    /**
     * hidden_items: mapa slug => roles[]. [] = oculto pra TODAS as roles (o editor grava []
     * quando todas as roles estão marcadas no modal; o auto-hide do Utilities também);
     * roles = oculto só pra elas; chave ausente = visível.
     */
    private function sanitize_hidden_items($items) {
        $sanitized = [];
        foreach ((array) $items as $item_id => $roles) {
            $item_id = sanitize_text_field($item_id);
            if ($item_id === '') continue;
            $sanitized[$item_id] = is_array($roles) ? array_values(array_map('sanitize_key', $roles)) : [];
        }
        return $sanitized;
    }
    
    public function ajax_reset_menu() {
        check_ajax_referer('wpat_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permissão negada', 'wp-admin-toolkit')]);
        }

        $this->deny_if_no_plugin_access();
        
        // Desativar Smart Rename
        update_option('wpat_smart_rename_enabled', false);
        
        // Limpar opções de ambos os modos
        delete_option('wpat_menu_editor');
        delete_option('wpat_menu_editor_smart');
        delete_transient('wpat_original_menu');
        
        wp_send_json_success(['message' => __('Menu restaurado!', 'wp-admin-toolkit')]);
    }
    
    /**
     * Liga o Smart Renaming (chamado pelo toggle do editor).
     *
     * Se wpat_menu_editor_smart já tem estrutura de grupos, ela é REUSADA — só o flag muda.
     * Antes este endpoint sempre regenerava a estrutura e o usuário perdia grupos, labels,
     * ordem, sort_alpha, hidden_roles e renomes a cada desliga/religa do toggle. A estrutura
     * padrão só é gerada quando não existe nenhuma (1ª ativação, ou depois do "Restaurar",
     * que apaga as duas options — esse é o caminho explícito pra regenerar).
     */
    public function ajax_apply_smart_rename() {
        check_ajax_referer('wpat_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permissão negada', 'wp-admin-toolkit')]);
        }

        $this->deny_if_no_plugin_access();

        $result = $this->enable_smart_mode();
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        wp_send_json_success([
            'message' => $result['preserved']
                ? __('Smart Renaming reativado com seus grupos.', 'wp-admin-toolkit')
                : __('Smart Renaming aplicado!', 'wp-admin-toolkit'),
            'preserved' => $result['preserved'],
            'groups' => $result['groups'],
        ]);
    }
    
    /**
     * Toggle Smart Rename on/off.
     * O editor usa este endpoint só pra DESLIGAR (preserva as duas options). Ligar por aqui
     * segue a mesma regra de ajax_apply_smart_rename (reusa a estrutura existente).
     */
    public function ajax_toggle_smart_rename() {
        check_ajax_referer('wpat_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permissão negada', 'wp-admin-toolkit')]);
        }

        $this->deny_if_no_plugin_access();
        
        $enabled = filter_var($_POST['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($enabled) {
            $result = $this->enable_smart_mode();
            if (is_wp_error($result)) {
                wp_send_json_error(['message' => $result->get_error_message()]);
            }
        } else {
            update_option('wpat_smart_rename_enabled', false);
        }
        $this->is_smart_enabled = $enabled;
        
        wp_send_json_success([
            'message' => $enabled ? __('Smart Rename ativado!', 'wp-admin-toolkit') : __('Smart Rename desativado!', 'wp-admin-toolkit'),
            'is_smart_enabled' => $enabled,
        ]);
    }

    /**
     * Liga o modo Smart reusando a estrutura salva quando existe; senão gera a padrão.
     *
     * @return array|WP_Error ['preserved' => bool, 'groups' => array]
     */
    private function enable_smart_mode() {
        $existing = get_option('wpat_menu_editor_smart', []);
        if (!is_array($existing)) {
            $existing = [];
        }

        if ($this->has_smart_structure($existing)) {
            // Garante enabled = 1: sem ele apply_customizations sai cedo e os grupos
            // preservados não aparecem (ex.: option tocada por fora do editor).
            if (empty($existing['enabled'])) {
                $existing['enabled'] = 1;
                update_option('wpat_menu_editor_smart', $existing);
            }
            update_option('wpat_smart_rename_enabled', true);
            // Itens que existem hoje mas não estão em nenhum grupo (plugin instalado com o
            // Smart desligado) não precisam de tratamento aqui: apply_group_structure os
            // coloca no fim do sidebar e o editor os lista em "Itens Não Agrupados".
            return ['preserved' => true, 'groups' => array_values((array) $existing['groups'])];
        }

        $original_menu = get_transient('wpat_original_menu');
        if (empty($original_menu) || !is_array($original_menu)) {
            return new WP_Error('wpat_menu_not_captured', __('Menu não capturado.', 'wp-admin-toolkit'));
        }

        $options = $this->build_smart_rename_options($original_menu, $existing);

        // Option antes do flag: se algo falhar no meio, o modo continua flat (menu intacto)
        // em vez de ficar Smart sem estrutura.
        update_option('wpat_menu_editor_smart', $options);
        update_option('wpat_smart_rename_enabled', true);

        return ['preserved' => false, 'groups' => $options['groups']];
    }

    /**
     * Existe estrutura de grupos que vale preservar? Pelo menos um grupo com itens (ou com
     * custom item legado atribuído via custom_items[].group). Grupos todos vazios contam
     * como "sem estrutura": é o que o antigo generate_initial_smart_structure gravava
     * (casca com items []), e reusar a casca deixaria o usuário com grupos vazios e o menu
     * inteiro em "Não Agrupados" até clicar em Restaurar.
     */
    private function has_smart_structure($options) {
        $groups = $options['groups'] ?? [];
        if (empty($groups) || !is_array($groups)) {
            return false;
        }

        $groups_with_custom = [];
        foreach ((array) ($options['custom_items'] ?? []) as $ci) {
            if (is_array($ci) && !empty($ci['group'])) {
                $groups_with_custom[(string) $ci['group']] = true;
            }
        }

        foreach ($groups as $group) {
            if (!is_array($group)) continue;
            if (!empty($group['items'])) return true;
            if (isset($groups_with_custom[(string) ($group['id'] ?? '')])) return true;
        }
        return false;
    }

    /**
     * Monta a estrutura padrão do Smart Renaming (grupos + renomes) a partir do snapshot
     * do menu. Não grava nada.
     *
     * $existing: option smart atual SEM estrutura de grupos (ex.: o usuário removeu todos os
     * grupos). O que não é estrutura — custom items, ícones, ocultos, renomes, "Aplicar
     * Para" — é mantido; renomes/ocultos do usuário vencem os automáticos. Depois do
     * "Restaurar" a option não existe e $existing vem vazio (regeneração limpa).
     */
    private function build_smart_rename_options($original_menu, $existing = []) {
        $groups = [];
        $renamed_items = [];
        $hidden_items = [];
        $woo_active = class_exists('WooCommerce');
        
        // Mapear slugs
        $available_slugs = [];
        foreach ($original_menu as $item) {
            if ($item['type'] !== 'separator') {
                $available_slugs[$item['slug']] = $item;
                foreach ($item['submenu'] as $sub) {
                    $available_slugs[$sub['slug']] = $sub;
                }
            }
        }
        
        foreach ($this->smart_rename_structure as $group_id => $config) {
            if (!empty($config['requires']) && $config['requires'] === 'woocommerce' && !$woo_active) {
                continue;
            }
            
            $group_items = [];
            $used_slugs = [];
            
            foreach ($config['items'] as $slug => $label) {
                $found = null;

                // Match exato (preferido).
                foreach ($available_slugs as $avail => $data) {
                    if (in_array($avail, $used_slugs)) continue;
                    if ($avail === $slug) {
                        $found = $avail;
                        break;
                    }
                }

                // Match por parâmetro `page=` (admin.php?page=…, com `path=` opcional para wc-admin).
                // O strpos solto que existia antes casava falsos positivos como
                // `edit.php?post_type=wp_template` ⊃ `edit.php`, fazendo Posts virar "Templates".
                if (!$found) {
                    $slugPage = preg_match('/[?&]page=([^&]+)/', $slug, $sp) ? $sp[1] : null;
                    if ($slugPage) {
                        foreach ($available_slugs as $avail => $data) {
                            if (in_array($avail, $used_slugs)) continue;
                            $availPage = preg_match('/[?&]page=([^&]+)/', $avail, $ap) ? $ap[1] : null;
                            if ($availPage !== $slugPage) continue;

                            $slugPath  = preg_match('/path=([^&]+)/', $slug, $sPath) ? $sPath[1] : '';
                            $availPath = preg_match('/path=([^&]+)/', $avail, $aPath) ? $aPath[1] : '';

                            if ($slugPath && $availPath && strpos($availPath, $slugPath) !== false) {
                                $found = $avail;
                                break;
                            } elseif (!$slugPath && !$availPath) {
                                $found = $avail;
                                break;
                            }
                        }
                    }
                }

                if ($found) {
                    $group_items[] = $found;
                    $used_slugs[] = $found;
                    $renamed_items[$found] = $label;
                }
            }
            
            if (!empty($config['include_all_plugins'])) {
                $core_slugs = ['index.php','edit.php','upload.php','edit-comments.php','themes.php',
                    'plugins.php','users.php','tools.php','options-general.php','edit.php?post_type=page','woocommerce'];
                
                // Também excluir itens WooCommerce do grupo PLUGINS
                $woo_related = ['wc-', 'woocommerce', 'product', 'shop_order', 'shop_coupon'];
                
                foreach ($original_menu as $item) {
                    if ($item['type'] !== 'separator' && !in_array($item['slug'], $group_items) && !in_array($item['slug'], $core_slugs)) {
                        // Verificar se é item WooCommerce
                        $is_woo = false;
                        foreach ($woo_related as $woo_check) {
                            if (strpos($item['slug'], $woo_check) !== false) {
                                $is_woo = true;
                                break;
                            }
                        }
                        
                        if (!$is_woo && !in_array($item['slug'], $used_slugs)) {
                            $group_items[] = $item['slug'];
                            $used_slugs[] = $item['slug'];
                        }
                    }
                }
            }
            
            if (!empty($config['hide'])) {
                foreach ($config['hide'] as $h) {
                    $hidden_items[$h] = [];
                }
            }
            
            if (!empty($group_items)) {
                $groups[] = [
                    'id' => $group_id,
                    'label' => $config['label'],
                    'icon' => $config['icon'],
                    'items' => $group_items,
                    'collapsed' => false,
                ];
            }
        }
        
        // Operador + (não array_merge): preserva chaves numéricas e dá prioridade ao lado
        // esquerdo (customizações do usuário).
        return [
            'enabled' => 1,
            'groups' => $groups,
            'hidden_items' => (array) ($existing['hidden_items'] ?? []) + $hidden_items,
            'renamed_items' => (array) ($existing['renamed_items'] ?? []) + $renamed_items,
            'icon_changes' => (array) ($existing['icon_changes'] ?? []),
            'apply_to_roles' => (array) ($existing['apply_to_roles'] ?? []),
            'custom_items' => (array) ($existing['custom_items'] ?? []),
            'last_modified' => current_time('mysql'),
        ];
    }
    
    public static function get_dashicons() {
        return [
            'dashicons-admin-appearance','dashicons-admin-comments','dashicons-admin-customizer',
            'dashicons-admin-generic','dashicons-admin-home','dashicons-admin-links',
            'dashicons-admin-media','dashicons-admin-network','dashicons-admin-page',
            'dashicons-admin-plugins','dashicons-admin-post','dashicons-admin-settings',
            'dashicons-admin-site','dashicons-admin-tools','dashicons-admin-users',
            'dashicons-analytics','dashicons-archive','dashicons-awards','dashicons-backup',
            'dashicons-book','dashicons-building','dashicons-businessman','dashicons-calendar',
            'dashicons-camera','dashicons-carrot','dashicons-cart','dashicons-category',
            'dashicons-chart-area','dashicons-chart-bar','dashicons-chart-line','dashicons-chart-pie',
            'dashicons-clipboard','dashicons-clock','dashicons-cloud','dashicons-dashboard',
            'dashicons-desktop','dashicons-download','dashicons-edit','dashicons-email',
            'dashicons-email-alt','dashicons-excerpt-view','dashicons-external','dashicons-feedback',
            'dashicons-filter','dashicons-flag','dashicons-format-aside','dashicons-format-audio',
            'dashicons-format-chat','dashicons-format-gallery','dashicons-format-image',
            'dashicons-format-quote','dashicons-format-status','dashicons-format-video',
            'dashicons-forms','dashicons-grid-view','dashicons-groups','dashicons-hammer',
            'dashicons-heart','dashicons-hidden','dashicons-id','dashicons-image-crop',
            'dashicons-image-filter','dashicons-images-alt','dashicons-images-alt2',
            'dashicons-index-card','dashicons-info','dashicons-laptop','dashicons-layout',
            'dashicons-lightbulb','dashicons-list-view','dashicons-location','dashicons-location-alt',
            'dashicons-lock','dashicons-marker','dashicons-media-archive','dashicons-media-audio',
            'dashicons-media-code','dashicons-media-default','dashicons-media-document',
            'dashicons-media-text','dashicons-media-video','dashicons-megaphone','dashicons-menu',
            'dashicons-microphone','dashicons-migrate','dashicons-money','dashicons-move',
            'dashicons-nametag','dashicons-networking','dashicons-palmtree','dashicons-paperclip',
            'dashicons-performance','dashicons-phone','dashicons-playlist-audio',
            'dashicons-playlist-video','dashicons-plus','dashicons-plus-alt','dashicons-portfolio',
            'dashicons-post-status','dashicons-pressthis','dashicons-products','dashicons-randomize',
            'dashicons-redo','dashicons-rss','dashicons-schedule','dashicons-screenoptions',
            'dashicons-search','dashicons-share','dashicons-shield','dashicons-slides',
            'dashicons-smartphone','dashicons-smiley','dashicons-sort','dashicons-sos',
            'dashicons-star-empty','dashicons-star-filled','dashicons-star-half','dashicons-sticky',
            'dashicons-store','dashicons-tablet','dashicons-tag','dashicons-tagcloud',
            'dashicons-testimonial','dashicons-text','dashicons-thumbs-down','dashicons-thumbs-up',
            'dashicons-tickets','dashicons-translation','dashicons-trash','dashicons-undo',
            'dashicons-unlock','dashicons-update','dashicons-upload','dashicons-vault',
            'dashicons-video-alt','dashicons-video-alt2','dashicons-video-alt3','dashicons-visibility',
            'dashicons-warning','dashicons-welcome-add-page','dashicons-welcome-learn-more',
            'dashicons-welcome-view-site','dashicons-welcome-widgets-menus','dashicons-welcome-write-blog',
            'dashicons-wordpress','dashicons-yes',
        ];
    }
    
    public function get_options() {
        return $this->options;
    }
}
