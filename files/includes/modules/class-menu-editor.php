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

    // Ordem final de $menu (slugs) depois de apply_flat_order / apply_group_structure.
    // null = não reordenamos nada neste request. Devolvida no filtro menu_order com
    // prioridade máxima: o core reordena $menu DEPOIS do admin_menu quando algum plugin
    // liga custom_menu_order (o WooCommerce liga e põe Produtos logo depois de WooCommerce),
    // e sem isso o sidebar ignorava a ordem do editor.
    private $final_menu_order = null;

    // Itens que ficaram fora de todos os grupos neste request (modo Smart). Quando há,
    // o sidebar ganha um grupo virtual "OUTROS" para eles (get_sidebar_groups).
    private $has_ungrouped_items = false;

    // Id do grupo virtual dos itens sem grupo. Não colide com os ids do Smart
    // (loja|blog|site|plugins|configuracoes) nem com os do editor (group_<ts>).
    const UNGROUPED_GROUP_ID = 'wpat-outros';

    /** Cache de smart_structure() neste request. */
    private $smart_structure = null;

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
        add_filter('custom_menu_order', [$this, 'filter_custom_menu_order'], PHP_INT_MAX);
        add_filter('menu_order', [$this, 'filter_menu_order'], PHP_INT_MAX);
        
        // AJAX handlers
        add_action('wp_ajax_wpat_get_menu_structure', [$this, 'ajax_get_menu_structure']);
        add_action('wp_ajax_wpat_save_menu', [$this, 'ajax_save_menu']);
        add_action('wp_ajax_wpat_reset_menu', [$this, 'ajax_reset_menu']);
        add_action('wp_ajax_wpat_apply_smart_rename', [$this, 'ajax_apply_smart_rename']);
        add_action('wp_ajax_wpat_toggle_smart_rename', [$this, 'ajax_toggle_smart_rename']);
    }
    
    /**
     * Estrutura predefinida do Smart Renaming. Ordem dos grupos = ordem no sidebar: SITE
     * primeiro, para o Painel (tela inicial do admin) ficar no topo do menu.
     * items: slug => rótulo (null = entra no grupo sem renomear). Slug de 1º nível entra no
     * grupo; slug que só existe como submenu (Pedidos, Clientes… do WooCommerce) só ganha o
     * renome, gravado como "pai::sub" (formato de rename_menu_items).
     * Método, e não propriedade, porque os rótulos são traduzíveis. Os nomes são gravados na
     * option quando o Smart é ligado: trocar o idioma depois não renomeia o menu já montado.
     */
    private function smart_structure() {
        if ($this->smart_structure === null) {
            $this->smart_structure = [
                'site' => [
                    'label' => __('SITE', 'unclutter-admin'),
                    'icon' => 'dashicons-admin-home',
                    'items' => [
                        'index.php' => __('Dashboard', 'unclutter-admin'),
                        'themes.php' => __('Appearance', 'unclutter-admin'),
                        'upload.php' => __('Files', 'unclutter-admin'),
                        'edit.php?post_type=wp_template' => __('Templates', 'unclutter-admin'),
                        'edit.php?post_type=page' => __('Pages', 'unclutter-admin'),
                    ],
                    // Tipos de conteúdo (CPT) de plugin ou tema também são conteúdo do site
                    // (ver is_content_type_item). Antes caíam em PLUGINS.
                    'include_post_types' => true,
                ],
                'loja' => [
                    'label' => __('STORE', 'unclutter-admin'),
                    'icon' => 'dashicons-store',
                    'requires' => 'woocommerce',
                    'items' => [
                        'woocommerce' => null,
                        'edit.php?post_type=product' => __('Products', 'unclutter-admin'),
                        'admin.php?page=wc-settings&tab=checkout&from=PAYMENTS_MENU_ITEM' => __('Payments', 'unclutter-admin'),
                        'wc-admin&path=/payments/overview' => __('Payments', 'unclutter-admin'),
                        'wc-admin&path=/analytics/overview' => __('Analytics', 'unclutter-admin'),
                        'woocommerce-marketing' => __('Marketing', 'unclutter-admin'),
                        'wc-admin&path=/marketing' => __('Marketing', 'unclutter-admin'),
                        // Submenus (só renome):
                        'wc-orders' => __('Orders', 'unclutter-admin'),
                        'edit.php?post_type=shop_order' => __('Orders', 'unclutter-admin'),
                        'wc-admin&path=/customers' => __('Customers', 'unclutter-admin'),
                        'edit.php?post_type=shop_coupon' => __('Coupons', 'unclutter-admin'),
                        'coupons-moved' => __('Coupons', 'unclutter-admin'),
                        'wc-reports' => __('Reports', 'unclutter-admin'),
                        'wc-settings' => __('Settings', 'unclutter-admin'),
                    ],
                    // Além dos itens acima, entra na LOJA todo item de 1º nível que seja da loja
                    // (ver is_store_menu_item): menus próprios do WooCommerce e de plugins de pedidos.
                    'include_store_items' => true,
                    'hide' => [],
                ],
                'blog' => [
                    'label' => __('BLOG', 'unclutter-admin'),
                    'icon' => 'dashicons-admin-post',
                    'items' => [
                        'edit.php' => __('Posts', 'unclutter-admin'),
                        'edit-comments.php' => __('Comments', 'unclutter-admin'),
                    ],
                ],
                'plugins' => [
                    'label' => __('PLUGINS', 'unclutter-admin'),
                    'icon' => 'dashicons-admin-plugins',
                    'items' => [
                        'plugins.php' => __('Plugins', 'unclutter-admin'),
                    ],
                    'include_all_plugins' => true,
                ],
                'configuracoes' => [
                    'label' => __('SETTINGS', 'unclutter-admin'),
                    'icon' => 'dashicons-admin-settings',
                    'items' => [
                        'options-general.php' => __('Settings', 'unclutter-admin'),
                        'tools.php' => __('Tools', 'unclutter-admin'),
                        'users.php' => __('Users', 'unclutter-admin'),
                    ],
                    // Renomes de itens que o snapshot do admin não tem: quem não lista usuários
                    // (Editor, Autor…) vê "Profile" no 1º nível. O item entra no grupo na hora,
                    // pela classificação de itens novos (ver auto_grouped_refs).
                    'extra_renames' => [
                        'profile.php' => __('Profile', 'unclutter-admin'),
                    ],
                ],
            ];
        }
        return $this->smart_structure;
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
        // Ordem igual à do sidebar: uksort do core + o filtro menu_order (WooCommerce põe
        // Produtos logo depois de WooCommerce). Sem o filtro o editor listava outra ordem.
        $sorted_menu = $this->sort_like_core($menu);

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
                'badge' => $this->badge_count($item[0]),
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
                        'badge' => $this->badge_count($sub_item[0]),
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

        $this->upgrade_smart_option($captured);
    }

    /**
     * Cópia de $menu na ordem em que o core vai mostrá-la: uksort(strnatcasecmp) e, se
     * algum plugin ligou custom_menu_order, o filtro menu_order com o mesmo critério de
     * sort_menu() do core (wp-admin/includes/menu.php). $menu ainda não está ordenado no
     * hook admin_menu. Nosso próprio filter_menu_order só age depois de reordenarmos,
     * então aqui ele devolve a lista sem mexer.
     */
    private function sort_like_core($menu_items) {
        $sorted = (array) $menu_items;
        uksort($sorted, 'strnatcasecmp');

        if (!apply_filters('custom_menu_order', false)) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro do núcleo, reproduzido como o WP faz em menu.php.
            return $sorted;
        }

        $default_slugs = [];
        foreach ($sorted as $item) {
            $default_slugs[] = isset($item[2]) ? (string) $item[2] : '';
        }
        $order = apply_filters('menu_order', $default_slugs); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro do núcleo, reproduzido como o WP faz em menu.php.
        if (!is_array($order)) {
            return $sorted;
        }
        $order   = array_flip($order);
        $default = array_flip($default_slugs);

        usort($sorted, function ($a, $b) use ($order, $default) {
            $a = isset($a[2]) ? (string) $a[2] : '';
            $b = isset($b[2]) ? (string) $b[2] : '';
            $in_a = isset($order[$a]);
            $in_b = isset($order[$b]);
            if ($in_a && !$in_b) return -1;
            if (!$in_a && $in_b) return 1;
            if ($in_a && $in_b) {
                return $order[$a] <=> $order[$b];
            }
            return ($default[$a] ?? 0) <=> ($default[$b] ?? 0);
        });
        return $sorted;
    }

    /**
     * Liga custom_menu_order quando reordenamos o menu neste request (ver $final_menu_order).
     */
    public function filter_custom_menu_order($enabled) {
        return $this->final_menu_order !== null ? true : $enabled;
    }

    /**
     * Devolve a nossa ordem final, por cima do filtro do WooCommerce e de qualquer outro.
     * Slug que chegou depois (plugin que mexe no menu após o nosso admin_menu) vai pro fim.
     */
    public function filter_menu_order($menu_order) {
        if ($this->final_menu_order === null) {
            return $menu_order;
        }
        $final = $this->final_menu_order;
        $seen  = array_flip($final);
        foreach ((array) $menu_order as $slug) {
            if (!isset($seen[$slug])) {
                $final[] = $slug;
                $seen[$slug] = true;
            }
        }
        return $final;
    }

    /**
     * Grupos que o admin-menu-groups.js monta no sidebar: os salvos e, se houve item sem
     * grupo neste request, o grupo virtual "OUTROS" (os itens já vêm com a classe dele).
     * Antes esses itens ficavam soltos sob o header do último grupo e não recolhiam.
     */
    public function get_sidebar_groups($groups) {
        $groups = array_values((array) $groups);
        if ($this->has_ungrouped_items) {
            $groups[] = [
                'id' => self::UNGROUPED_GROUP_ID,
                'label' => __('OTHERS', 'unclutter-admin'),
                'icon' => 'dashicons-menu',
                'items' => [],
            ];
        }
        return $groups;
    }

    /**
     * Roles de hidden_items: [] (ou valor não-array) = oculto pra todos; [roles] = oculto
     * só pra quem tem uma delas.
     */
    private function is_hidden_for_current_user($roles) {
        if (!is_array($roles) || empty($roles)) {
            return true;
        }
        return !empty(array_intersect(wp_get_current_user()->roles, $roles));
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
     * Separa o título de um item de menu em texto e HTML dos badges de contagem.
     *
     * Badge = <span> cuja classe tem awaiting-mod, update-plugins, menu-counter ou count-N,
     * com tudo o que estiver dentro dele. O formato do core e do WooCommerce é ANINHADO
     * (<span class="awaiting-mod count-27"><span class="processing-count">27</span></span>),
     * então o fim do badge é achado contando aberturas e fechamentos de <span>: um regex
     * "até o primeiro </span>" cortava o badge no meio e perdia a contagem.
     *
     * @return array{text: string, badges: string} text ainda pode ter HTML que não é badge.
     */
    private function split_title_badges($title) {
        $rest   = (string) $title;
        $badges = [];
        $offset = 0;
        $open   = '/<span\b[^>]*\bclass\s*=\s*(["\'])[^"\']*\b(?:awaiting-mod|update-plugins|menu-counter|count-\d+)\b[^"\']*\1[^>]*>/i';

        while ($offset < strlen($rest) && preg_match($open, $rest, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $start = $m[0][1];
            $pos   = $start;
            $depth = 0;
            while (preg_match('/<(\/?)span\b[^>]*>/i', $rest, $tag, PREG_OFFSET_CAPTURE, $pos)) {
                $depth += ($tag[1][0] === '/') ? -1 : 1;
                $pos    = $tag[0][1] + strlen($tag[0][0]);
                if ($depth === 0) break;
            }
            if ($depth !== 0) {
                $pos = strlen($rest); // HTML desbalanceado: o badge vai até o fim
            }
            $badges[] = substr($rest, $start, $pos - $start);
            $rest     = substr($rest, 0, $start) . substr($rest, $pos);
            $offset   = $start;
        }

        return ['text' => $rest, 'badges' => implode(' ', $badges)];
    }

    /**
     * Título em texto puro, sem badge nem HTML. É o que o editor mostra e edita e o que o
     * sort_alpha compara. A contagem do badge vai à parte (badge_count), porque juntá-la
     * ao título fazia o renomear pelo editor gravar "Pedidos (27)" como nome fixo.
     * Public porque é usado por callbacks de usort em apply_group_structure.
     */
    public function clean_title($title) {
        $text = $this->split_title_badges($title)['text'];
        // Texto para leitor de tela (fora de badge) não faz parte do nome visível.
        $text = preg_replace('/<span\b[^>]*\bscreen-reader-text\b[^>]*>.*?<\/span>/is', '', $text);
        return trim(wp_strip_all_tags($text));
    }

    /**
     * Número do badge do título (primeiro número dentro dele), ou '' se não há badge.
     */
    private function badge_count($title) {
        $badges = $this->split_title_badges($title)['badges'];
        if ($badges === '' || !preg_match('/>\s*(\d[\d.,]*)\s*</', $badges, $m)) {
            return '';
        }
        return $m[1];
    }

    /**
     * Novo título com os badges do título original anexados, no formato do core
     * ("Nome <span class=…>"). Sem isso renomear apagava a contagem de pedidos,
     * comentários e atualizações.
     */
    private function title_keeping_badges($new_title, $original_title) {
        $badges = $this->split_title_badges($original_title)['badges'];
        return $badges === '' ? $new_title : $new_title . ' ' . $badges;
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

        // 2. Renomear itens (+ o rótulo padrão dos itens novos que o Smart classifica sozinho)
        if ($this->is_smart_enabled && !empty($groups)) {
            $menu_caps = [];
            foreach ((array) $menu as $menu_item) {
                if (isset($menu_item[2]) && !$this->is_native_separator($menu_item)) {
                    $menu_caps[$this->get_menu_item_ref($menu_item)] = isset($menu_item[1]) ? $menu_item[1] : '';
                }
            }
            $renamed_items = (array) $renamed_items + $this->auto_renames($groups, $menu_caps, $this->options['known_items'] ?? null);
        }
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
        } else {
            return;
        }

        // 6. Trava a ordem contra o reordenamento do core (custom_menu_order + menu_order),
        //    que roda depois deste hook. Ver filter_menu_order().
        $this->final_menu_order = [];
        foreach ($menu as $menu_item) {
            $this->final_menu_order[] = isset($menu_item[2]) ? (string) $menu_item[2] : '';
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
        $sorted = $this->sort_like_core($menu);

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

        // Renomear/ícone/ocultar de um custom item ficam chaveados pelo id (custom_<ts>):
        // é o que o editor grava. hide/rename/change_icons casam pelo slug de $menu e
        // rodam antes deste método, então o custom item é tratado aqui mesmo.
        $hidden_items  = (array) ($this->options['hidden_items'] ?? []);
        $renamed_items = (array) ($this->options['renamed_items'] ?? []);
        $icon_changes  = (array) ($this->options['icon_changes'] ?? []);

        foreach ($custom_items as $item) {
            // Pular separadores e labels - eles são visuais apenas
            if (empty($item['title'])) {
                continue;
            }

            $type = $item['type'] ?? 'link';
            if ($type === 'separator' || $type === 'label') {
                continue;
            }

            $item_id = !empty($item['id']) ? $item['id'] : 'custom_' . $position;

            if (array_key_exists($item_id, $hidden_items) && $this->is_hidden_for_current_user($hidden_items[$item_id])) {
                continue;
            }

            $title = !empty($renamed_items[$item_id]) ? $renamed_items[$item_id] : $item['title'];
            $url   = !empty($item['url']) ? $item['url'] : '#';
            $icon  = !empty($icon_changes[$item_id]) ? $icon_changes[$item_id]
                   : (!empty($item['icon']) ? $item['icon'] : 'dashicons-admin-links');

            if (strpos($url, 'http://') === 0 || strpos($url, 'https://') === 0) {
                // Link externo: página oculta que redireciona (slug único).
                $menu_slug = 'wpat-ext-' . sanitize_key($item_id);
                $external_links[$menu_slug] = $url;
            } else {
                // Link interno: slug ÚNICO (a URL com o marcador wpat_link). Com o mesmo
                // slug de um item nativo (ex.: upload.php), o reordenamento do core por
                // slug (custom_menu_order, ligado pelo WooCommerce) jogava o nativo para
                // o fim, e o link herdava o submenu dele ($submenu['upload.php']).
                $menu_slug = $this->internal_link_slug($url, $item_id);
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
                $title,                                            // [0] Título
                'read',                                            // [1] Capability
                $menu_slug,                                        // [2] Slug/URL
                $title,                                            // [3] Page title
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
     * Slug de $menu para um custom link interno: a própria URL (o core usa o slug como
     * href) com o marcador wpat_link=<id>, que nenhum item nativo tem. Slug de página
     * sem arquivo (ex.: "woocommerce", "wc-admin&path=/x") vira admin.php?page=….
     */
    private function internal_link_slug($url, $item_id) {
        $url      = (string) $url;
        $fragment = '';
        $hash     = strpos($url, '#');
        if ($hash !== false) {
            $fragment = substr($url, $hash);
            $url      = substr($url, 0, $hash);
        }
        if ($url !== '' && strpos($url, '.php') === false && strpos($url, '/') === false
            && preg_match('/^[A-Za-z0-9_\-]+(?:&|$)/', $url)) {
            $url = 'admin.php?page=' . $url;
        }
        $marker = 'wpat_link=' . rawurlencode((string) $item_id);
        if ($url === '') {
            return '#' . $marker;
        }
        return $url . (strpos($url, '?') === false ? '?' : '&') . $marker . $fragment;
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
                    // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- item de menu "link externo" configurado pelo administrador; o destino é externo por definição, então wp_safe_redirect o bloquearia.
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

    /**
     * O usuário atual está em "Aplicar Para" (ou a lista está vazia)? O Core usa para não
     * carregar os grupos do sidebar para quem vê o menu padrão.
     */
    public function applies_to_current_user() {
        return $this->is_enabled() && $this->should_apply_customizations();
    }

    private function should_apply_customizations() {
        $apply_to_roles = $this->options['apply_to_roles'] ?? [];
        if (empty($apply_to_roles)) return true;
        $user = wp_get_current_user();
        return !empty(array_intersect($user->roles, $apply_to_roles));
    }
    
    private function hide_menu_items($items_to_hide) {
        global $menu, $submenu;

        foreach ($items_to_hide as $item_id => $roles) {
            if (!$this->is_hidden_for_current_user($roles)) continue;
            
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
                            $submenu[$parent][$key][0] = $this->title_keeping_badges($new_title, $sub_item[0]);
                            break;
                        }
                    }
                }
            } else {
                foreach ($menu as $key => $item) {
                    if (isset($item[2]) && $item[2] === $item_id) {
                        $menu[$key][0] = $this->title_keeping_badges($new_title, $item[0]);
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
        $sorted = $this->sort_like_core($menu);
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

        // Itens novos entram no fim do grupo padrão deles (ver auto_grouped_refs).
        $menu_caps = [];
        foreach ($by_ref as $ref => $menu_item) {
            if ($this->is_native_separator($menu_item)) continue;
            $menu_caps[$ref] = isset($menu_item[1]) ? $menu_item[1] : '';
        }
        $auto_by_group = $this->auto_grouped_refs($groups, $menu_caps, $this->options['known_items'] ?? null);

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
            if ($group_id !== '' && !empty($auto_by_group[$group_id])) {
                $group_refs = array_merge($group_refs, $auto_by_group[$group_id]);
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
                // Sem acento na comparação: strcasecmp compara bytes e punha "Painel" antes
                // de "Páginas"; o editor (localeCompare) faz o contrário.
                usort($resolved, function ($a, $b) use ($self) {
                    $titleA = remove_accents($self->clean_title($a['item'][0] ?? ''));
                    $titleB = remove_accents($self->clean_title($b['item'][0] ?? ''));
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
        // Ganham a classe do grupo virtual "OUTROS" (get_sidebar_groups): sem header
        // próprio pareciam fazer parte do último grupo e não recolhiam com ele.
        $ungrouped_class = $this->group_css_class(self::UNGROUPED_GROUP_ID);
        foreach ($sorted as $menu_item) {
            if (!isset($menu_item[2])) continue;
            if (empty($menu_item[0]) && empty($menu_item[2])) continue;

            // Separators nativos do WP ficam órfãos depois do reagrupamento (decisão v0.5.0+:
            // sem separators entre grupos), então são descartados aqui.
            if ($this->is_native_separator($menu_item)) {
                continue;
            }

            if (isset($used_items[$this->get_menu_item_ref($menu_item)])) continue;

            $menu_item[4] = trim((isset($menu_item[4]) ? (string) $menu_item[4] : '') . ' ' . $ungrouped_class);
            $this->has_ungrouped_items = true;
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
            wp_send_json_error(['message' => __('No access to the plugin.', 'unclutter-admin')], 403);
        }
    }

    public function ajax_get_menu_structure() {
        check_ajax_referer('wpat_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied', 'unclutter-admin')]);
        }

        $this->deny_if_no_plugin_access();
        
        $original_menu = get_transient('wpat_original_menu');
        
        if (empty($original_menu)) {
            wp_send_json_error(['message' => __('Menu not captured. Reload the page.', 'unclutter-admin')]);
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
        unset($item, $sub);
        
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

        // Mesma classificação de itens novos do sidebar (apply_group_structure): o editor
        // mostra o item no grupo onde ele aparece, e o próximo save o grava lá.
        if ($is_smart_enabled) {
            $menu_caps = [];
            foreach ($original_menu as $menu_item) {
                if (($menu_item['type'] ?? '') !== 'menu') continue;
                $menu_caps[$menu_item['slug']] = $menu_item['capability'] ?? '';
            }
            $auto_by_group = $this->auto_grouped_refs($clean_groups, $menu_caps, $options['known_items'] ?? null);
            // O editor mostra (e o save grava) o mesmo rótulo padrão que o sidebar aplica.
            $auto_renames = $this->auto_renames($clean_groups, $menu_caps, $options['known_items'] ?? null);
            if ($auto_renames) {
                $renamed_items = (array) $renamed_items + $auto_renames;
                foreach ($original_menu as $k => $menu_item) {
                    $slug = $menu_item['slug'] ?? '';
                    if (($menu_item['type'] ?? '') === 'menu' && isset($auto_renames[$slug]) && empty($menu_item['custom_title'])) {
                        $original_menu[$k]['custom_title'] = $auto_renames[$slug];
                    }
                }
            }
            foreach ($clean_groups as $i => $group) {
                $gid = (string) ($group['id'] ?? '');
                if ($gid !== '' && !empty($auto_by_group[$gid])) {
                    $clean_groups[$i]['items'] = array_merge($group['items'], $auto_by_group[$gid]);
                }
            }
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
            wp_send_json_error(['message' => __('Permission denied', 'unclutter-admin')]);
        }

        $this->deny_if_no_plugin_access();
        
        if (empty($_POST['menu_data']) || !is_string($_POST['menu_data'])) {
            wp_send_json_error(['message' => __('No data received', 'unclutter-admin')]);
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON: sanitizar o texto o quebraria; sanitize_menu_payload() sanitiza todos os campos logo após decodificar.
        $data = $this->sanitize_menu_payload(json_decode(wp_unslash($_POST['menu_data']), true));

        if ($data === null) {
            wp_send_json_error(['message' => __('Could not decode the data.', 'unclutter-admin')]);
        }

        $groups        = $data['groups'];
        $hidden_items  = $data['hidden_items'];
        $renamed_items = $data['renamed_items'];
        $custom_items  = $data['custom_items'];
        $menu_order    = $data['menu_order'];

        // groups[].items agora também carrega ids de custom items (custom_<ts>) na posição
        // do DOM. Reconcilia com custom_items: o grupo que contém o id é a verdade.
        $this->reconcile_custom_items_with_groups($groups, $custom_items, $menu_order);

        $options = [
            'enabled' => $data['enabled'],
            'groups' => $groups,
            'hidden_items' => $hidden_items,
            'renamed_items' => $renamed_items,
            'icon_changes' => $data['icon_changes'],
            'apply_to_roles' => $data['apply_to_roles'],
            'custom_items' => $custom_items,
            'menu_order' => $menu_order,
            'last_modified' => current_time('mysql'),
        ];

        // Smart: o menu que o editor mostrou passa a ser o "conhecido" — o que ficou fora
        // dos grupos foi escolha do usuário e não é mais classificado sozinho. Vem do JS (o
        // que aquele editor carregou); o snapshot atual pode já ter um plugin novo que o
        // editor nunca mostrou. Cliente antigo sem o campo: snapshot.
        if ($this->is_smart_enabled) {
            $snapshot = get_transient('wpat_original_menu');
            if ($data['known_items'] !== null) {
                $options['known_items'] = $data['known_items'];
            } elseif (is_array($snapshot) && !empty($snapshot)) {
                $known = [];
                foreach ($snapshot as $snap_item) {
                    if (($snap_item['type'] ?? '') === 'menu') $known[] = (string) $snap_item['slug'];
                }
                $options['known_items'] = $known;
            } else {
                $previous = get_option('wpat_menu_editor_smart', []);
                if (isset($previous['known_items'])) {
                    $options['known_items'] = (array) $previous['known_items'];
                }
            }
        }

        // Salvar na option correta baseado no modo atual
        $option_name = $this->is_smart_enabled ? 'wpat_menu_editor_smart' : 'wpat_menu_editor';
        $result = update_option($option_name, $options);
        
        // O snapshot NÃO é apagado aqui: todo carregamento de página do admin o recaptura, e
        // apagá-lo fazia "ligar o Smart" logo depois de um save falhar com "Menu não capturado".

        // Verificar se salvou corretamente
        $saved = get_option($option_name);
        if ($saved && isset($saved['last_modified']) && $saved['last_modified'] === $options['last_modified']) {
            wp_send_json_success([
                'message' => __('Menu saved!', 'unclutter-admin'),
                'saved_to' => $option_name,
                'groups_count' => count($groups),
                'custom_items_count' => count($custom_items),
                'hidden_items_count' => count($hidden_items),
                'renamed_items_count' => count($renamed_items),
            ]);
        } else {
            wp_send_json_error([
                'message' => __('Could not verify that it was saved', 'unclutter-admin'),
                'option_name' => $option_name,
            ]);
        }
    }
    
    /**
     * Payload do editor (JSON já decodificado) → só os campos conhecidos, todos
     * sanitizados. json_decode não sanitiza: nada do payload é usado sem passar por aqui.
     *
     * @param mixed $payload
     * @return array|null null = não é um payload válido; known_items null = campo ausente
     */
    private function sanitize_menu_payload($payload) {
        if (!is_array($payload)) {
            return null;
        }
        $list = function ($key) use ($payload) {
            return isset($payload[$key]) && is_array($payload[$key]) ? $payload[$key] : [];
        };
        $known = null;
        if (isset($payload['known_items']) && is_array($payload['known_items'])) {
            $known = array_values(array_unique(array_filter(array_map(function ($ref) {
                return is_scalar($ref) ? sanitize_text_field((string) $ref) : '';
            }, $payload['known_items']), 'strlen')));
        }
        return [
            'enabled'        => isset($payload['enabled']) ? intval($payload['enabled']) : 1,
            'groups'         => $this->sanitize_groups($list('groups')),
            'hidden_items'   => $this->sanitize_hidden_items($list('hidden_items')),
            'renamed_items'  => $this->sanitize_renamed_items($list('renamed_items')),
            'icon_changes'   => $this->sanitize_icon_changes($list('icon_changes')),
            'apply_to_roles' => array_map('sanitize_key', $list('apply_to_roles')),
            'custom_items'   => $this->sanitize_custom_items($list('custom_items')),
            'menu_order'     => $this->sanitize_menu_order($list('menu_order')),
            'known_items'    => $known,
        ];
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
            wp_send_json_error(['message' => __('Permission denied', 'unclutter-admin')]);
        }

        $this->deny_if_no_plugin_access();
        
        // Desativar Smart Rename
        update_option('wpat_smart_rename_enabled', false);
        
        // Limpar opções de ambos os modos
        delete_option('wpat_menu_editor');
        delete_option('wpat_menu_editor_smart');
        delete_transient('wpat_original_menu');
        
        wp_send_json_success(['message' => __('Menu restored!', 'unclutter-admin')]);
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
            wp_send_json_error(['message' => __('Permission denied', 'unclutter-admin')]);
        }

        $this->deny_if_no_plugin_access();

        $result = $this->enable_smart_mode();
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        wp_send_json_success([
            'message' => $result['preserved']
                ? __('Smart Renaming turned back on with your groups.', 'unclutter-admin')
                : __('Smart Renaming applied!', 'unclutter-admin'),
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
            wp_send_json_error(['message' => __('Permission denied', 'unclutter-admin')]);
        }

        $this->deny_if_no_plugin_access();
        
        $enabled = isset($_POST['enabled']) ? filter_var(wp_unslash($_POST['enabled']), FILTER_VALIDATE_BOOLEAN) : false;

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
            'message' => $enabled ? __('Smart Rename turned on!', 'unclutter-admin') : __('Smart Rename turned off!', 'unclutter-admin'),
            'is_smart_enabled' => $enabled,
        ]);
    }

    /**
     * Liga o modo Smart reusando a estrutura salva quando existe; senão gera a padrão.
     *
     * @return array|WP_Error ['preserved' => bool, 'groups' => array]
     */
    private function enable_smart_mode() {
        $existing = get_option('wpat_menu_editor_smart', null);
        if ($existing === null || $existing === false) {
            // Primeira ativação (a option Smart nunca existiu): herda do modo plano o que
            // não é estrutura — renomes, ocultos, ícones, links e "Aplicar Para". Sem isso
            // o que o usuário fez no plano sumia ao ligar o Smart, sem aviso.
            $existing = $this->inheritable_flat_customizations();
        } elseif (!is_array($existing)) {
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
            // Itens que surgiram com o Smart desligado (fora de known_items) não precisam de
            // tratamento aqui: auto_grouped_refs os põe no grupo padrão, no sidebar e no editor.
            return ['preserved' => true, 'groups' => array_values((array) $existing['groups'])];
        }

        $original_menu = get_transient('wpat_original_menu');
        if (empty($original_menu) || !is_array($original_menu)) {
            return new WP_Error('wpat_menu_not_captured', __('Menu not captured.', 'unclutter-admin'));
        }

        $options = $this->build_smart_rename_options($original_menu, $existing);

        // Option antes do flag: se algo falhar no meio, o modo continua flat (menu intacto)
        // em vez de ficar Smart sem estrutura.
        update_option('wpat_menu_editor_smart', $options);
        update_option('wpat_smart_rename_enabled', true);

        return ['preserved' => false, 'groups' => $options['groups']];
    }

    /**
     * Personalizações do modo plano que fazem sentido no Smart. Custom items perdem o
     * grupo (no plano não há grupo) e entram em "Não Agrupados" / OUTROS.
     */
    private function inheritable_flat_customizations() {
        $flat = get_option('wpat_menu_editor', []);
        if (!is_array($flat)) {
            return [];
        }
        $custom_items = [];
        foreach ((array) ($flat['custom_items'] ?? []) as $ci) {
            if (!is_array($ci)) continue;
            $ci['group'] = '';
            $custom_items[] = $ci;
        }
        return [
            'hidden_items' => (array) ($flat['hidden_items'] ?? []),
            'renamed_items' => (array) ($flat['renamed_items'] ?? []),
            'icon_changes' => (array) ($flat['icon_changes'] ?? []),
            'apply_to_roles' => (array) ($flat['apply_to_roles'] ?? []),
            'custom_items' => $custom_items,
        ];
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
        // Slugs já postos num grupo (vale entre grupos): um item que a LOJA pegou pela
        // capability não pode entrar também em PLUGINS.
        $assigned = [];

        // Itens de 1º nível (entram em grupos) e submenus (só ganham renome "pai::sub").
        // Antes os dois iam pra mesma lista: Pedidos, Clientes, Relatórios… do WooCommerce
        // eram gravados como item de grupo e renome sem o pai — nunca resolviam.
        $top = [];
        $sub_parent = [];
        foreach ($original_menu as $item) {
            if (($item['type'] ?? '') === 'separator' || !isset($item['slug'])) continue;
            $top[$item['slug']] = $item;
            foreach ((array) ($item['submenu'] ?? []) as $sub) {
                if (isset($sub['slug']) && !isset($sub_parent[$sub['slug']])) {
                    $sub_parent[$sub['slug']] = $item['slug'];
                }
            }
        }
        $top_slugs = array_keys($top);
        $sub_slugs = array_keys($sub_parent);

        $core_slugs = ['index.php', 'edit.php', 'upload.php', 'edit-comments.php', 'themes.php',
            'plugins.php', 'users.php', 'tools.php', 'options-general.php', 'profile.php',
            'edit.php?post_type=page', 'woocommerce'];

        foreach ($this->smart_structure() as $group_id => $config) {
            if (!empty($config['requires']) && $config['requires'] === 'woocommerce' && !$woo_active) {
                continue;
            }

            $group_items = [];

            foreach ($config['items'] as $slug => $label) {
                $found = $this->match_menu_slug($slug, $top_slugs);
                if ($found !== null) {
                    if (isset($assigned[$found])) continue;
                    $group_items[] = $found;
                    $assigned[$found] = true;
                    if ($label !== null) {
                        $renamed_items[$found] = $label;
                    }
                    continue;
                }
                $found_sub = $label !== null ? $this->match_menu_slug($slug, $sub_slugs) : null;
                if ($found_sub !== null) {
                    $key = $sub_parent[$found_sub] . '::' . $found_sub;
                    if (!isset($renamed_items[$key])) {
                        $renamed_items[$key] = $label;
                    }
                }
            }

            foreach ((array) ($config['extra_renames'] ?? []) as $slug => $label) {
                $renamed_items[$slug] = $label;
            }

            // Tipos de conteúdo (CPT) de plugin/tema → SITE. Os da loja (produto, pedido,
            // cupom) ficam para a LOJA.
            if (!empty($config['include_post_types'])) {
                foreach ($top as $slug => $item) {
                    if (isset($assigned[$slug])) continue;
                    if (!$this->is_content_type_item($item) || $this->is_store_menu_item($item)) continue;
                    $group_items[] = $slug;
                    $assigned[$slug] = true;
                }
            }

            if (!empty($config['include_store_items'])) {
                foreach ($top as $slug => $item) {
                    if (isset($assigned[$slug]) || !$this->is_store_menu_item($item)) continue;
                    $group_items[] = $slug;
                    $assigned[$slug] = true;
                }
            }

            if (!empty($config['include_all_plugins'])) {
                foreach ($top as $slug => $item) {
                    if (isset($assigned[$slug]) || in_array($slug, $core_slugs, true)) continue;
                    // Sem WooCommerce ativo a LOJA não existe: item da loja fica de fora
                    // (vai para OUTROS) em vez de virar "plugin".
                    if ($this->is_store_menu_item($item)) continue;
                    $group_items[] = $slug;
                    $assigned[$slug] = true;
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
            'known_items' => $top_slugs,
            'last_modified' => current_time('mysql'),
        ];
    }

    /**
     * Acha em $candidates o slug do menu que corresponde a $slug da estrutura Smart:
     * igual, ou mesma página (`page=`) com o mesmo `tab=` e o `path=` contido. O strpos
     * solto de antes casava `edit.php?post_type=wp_template` com `edit.php`.
     */
    private function match_menu_slug($slug, $candidates) {
        if (in_array($slug, $candidates, true)) {
            return $slug;
        }
        $page = $this->slug_query_arg($slug, 'page');
        if ($page === '') {
            return null;
        }
        $path = $this->slug_query_arg($slug, 'path');
        $tab  = $this->slug_query_arg($slug, 'tab');
        foreach ($candidates as $candidate) {
            if ($this->slug_query_arg($candidate, 'page') !== $page) continue;
            if ($this->slug_query_arg($candidate, 'tab') !== $tab) continue;
            $candidate_path = $this->slug_query_arg($candidate, 'path');
            if ($path === '' && $candidate_path === '') return $candidate;
            if ($path !== '' && $candidate_path !== '' && strpos($candidate_path, $path) !== false) return $candidate;
        }
        return null;
    }

    private function slug_query_arg($slug, $arg) {
        return preg_match('/(?:^|[?&])' . preg_quote($arg, '/') . '=([^&]*)/', (string) $slug, $m) ? $m[1] : '';
    }

    /**
     * Tipo de conteúdo registrado por plugin ou tema (edit.php?post_type=…), fora os do
     * núcleo que já têm lugar fixo na estrutura.
     */
    private function is_content_type_item($item) {
        $slug = (string) ($item['slug'] ?? '');
        if (strpos($slug, 'edit.php?post_type=') !== 0) return false;
        if (in_array($slug, ['edit.php?post_type=page', 'edit.php?post_type=wp_template'], true)) return false;
        // Tipo só administrativo (campos do ACF, snippets, formulários…) não é conteúdo do
        // site: fica em PLUGINS. Público = tem página no site.
        $post_type = sanitize_key(substr($slug, strlen('edit.php?post_type=')));
        $object = get_post_type_object($post_type);
        return $object ? is_post_type_viewable($object) : true;
    }

    /**
     * Grupo padrão do Smart para um item de 1º nível, com as mesmas regras da geração:
     * item da lista fixa → o grupo dela; da loja → LOJA; CPT → SITE; resto → PLUGINS.
     */
    private function default_group_for_item($slug, $capability) {
        foreach ($this->smart_structure() as $group_id => $config) {
            if (array_key_exists($slug, $config['items']) || isset($config['extra_renames'][$slug])) {
                return $group_id;
            }
        }
        $item = ['slug' => $slug, 'capability' => $capability];
        if ($this->is_store_menu_item($item)) return 'loja';
        if ($this->is_content_type_item($item)) return 'site';
        return 'plugins';
    }

    /**
     * Itens novos (fora de todos os grupos e fora de known_items — o menu que existia
     * quando a estrutura foi gerada ou salva pela última vez) vão para o grupo padrão
     * deles, se esse grupo existe — oculto para o usuário inclusive (o item some junto,
     * como os outros do grupo; igual ao que o save do admin gravaria). Plugin instalado depois
     * de ligar o Smart (e o "Perfil" de quem não é admin) caía em OUTROS. Item que o
     * usuário deixou fora dos grupos no editor está em known_items e continua em OUTROS.
     *
     * @param array $groups       grupos da option.
     * @param array $menu_items   [ref => capability] dos itens de 1º nível, na ordem do menu.
     * @return array [group_id => [refs]]
     */
    private function auto_grouped_refs($groups, $menu_items, $known_items) {
        if (!is_array($known_items)) {
            return [];
        }
        $known = array_flip(array_map('strval', $known_items));
        $listed = [];
        $existing_groups = [];
        foreach ((array) $groups as $group) {
            foreach ((array) ($group['items'] ?? []) as $ref) {
                $listed[(string) $ref] = true;
            }
            if (!empty($group['id'])) {
                $existing_groups[(string) $group['id']] = true;
            }
        }
        foreach ((array) ($this->options['custom_items'] ?? []) as $ci) {
            if (!empty($ci['id'])) $listed[(string) $ci['id']] = true;
        }

        $auto = [];
        foreach ($menu_items as $ref => $capability) {
            $ref = (string) $ref;
            if ($ref === '' || isset($listed[$ref]) || isset($known[$ref])) continue;
            if ($this->is_phantom_separator_slug($ref) || $this->looks_like_custom_item_id($ref)) continue;
            $target = $this->default_group_for_item($ref, (string) $capability);
            if (isset($existing_groups[$target])) {
                $auto[$target][] = $ref;
            }
        }
        return $auto;
    }

    /**
     * Rótulo da estrutura padrão (Produtos, Perfil…) para os itens que auto_grouped_refs
     * classifica sozinho, quando o usuário não deu outro nome. Ex.: WooCommerce ativado
     * depois de ligar o Smart — os itens dele iam para a LOJA com o nome original.
     *
     * @return array [slug => rótulo]
     */
    private function auto_renames($groups, $menu_items, $known_items) {
        $labels = [];
        foreach ($this->smart_structure() as $config) {
            foreach ($config['items'] as $slug => $label) {
                if ($label !== null && !isset($labels[$slug])) $labels[$slug] = $label;
            }
            foreach ((array) ($config['extra_renames'] ?? []) as $slug => $label) {
                $labels[$slug] = $label;
            }
        }
        $out = [];
        foreach ($this->auto_grouped_refs($groups, $menu_items, $known_items) as $refs) {
            foreach ($refs as $ref) {
                if (isset($labels[$ref])) $out[$ref] = $labels[$ref];
            }
        }
        return $out;
    }

    /**
     * Uma vez por instalação (chamada no capture_menu, com o snapshot do admin):
     * - known_items ausente (option de versão anterior) → o menu de agora. Assim só item
     *   que surgir daqui pra frente é classificado sozinho; o que o usuário deixou em
     *   OUTROS fica lá.
     * - renomes de submenu gravados sem o pai (geração antiga do Smart: "wc-reports" em vez
     *   de "woocommerce::wc-reports") viram "pai::sub", e esses slugs saem dos grupos.
     */
    private function upgrade_smart_option($captured) {
        $options = get_option('wpat_menu_editor_smart', null);
        if (!is_array($options) || isset($options['known_items'])) {
            return;
        }

        $top = [];
        $sub_parent = [];
        foreach ($captured as $item) {
            if (($item['type'] ?? '') !== 'menu') continue;
            $top[$item['slug']] = true;
            foreach ((array) $item['submenu'] as $sub) {
                if (!isset($sub_parent[$sub['slug']])) {
                    $sub_parent[$sub['slug']] = $item['slug'];
                }
            }
        }

        $renamed = [];
        foreach ((array) ($options['renamed_items'] ?? []) as $key => $label) {
            $key = (string) $key;
            if (strpos($key, '::') === false && !isset($top[$key]) && isset($sub_parent[$key])) {
                $new_key = $sub_parent[$key] . '::' . $key;
                if (!isset($options['renamed_items'][$new_key])) {
                    $renamed[$new_key] = $label;
                }
                continue;
            }
            $renamed[$key] = $label;
        }
        // "Perfil" entrou na estrutura padrão junto com a migração.
        if (!isset($renamed['profile.php'])) {
            $renamed['profile.php'] = __('Profile', 'unclutter-admin');
        }
        $options['renamed_items'] = $renamed;

        foreach ((array) ($options['groups'] ?? []) as $i => $group) {
            if (!is_array($group)) continue;
            $options['groups'][$i]['items'] = array_values(array_filter((array) ($group['items'] ?? []), function ($ref) use ($top, $sub_parent) {
                return isset($top[$ref]) || !isset($sub_parent[$ref]);
            }));
        }

        $options['known_items'] = array_keys($top);
        update_option('wpat_menu_editor_smart', $options);
        if ($this->is_smart_enabled) {
            $this->options = $options;
        }
    }

    /**
     * Item de 1º nível que pertence à loja: slug do WooCommerce (wc-*, woocommerce*,
     * produtos, pedidos, cupons) ou capability de loja (plugins de pedidos costumam usar
     * edit_shop_orders / manage_woocommerce).
     */
    private function is_store_menu_item($item) {
        $slug = (string) ($item['slug'] ?? '');
        $page = preg_match('/[?&]page=([^&]+)/', $slug, $m) ? $m[1] : $slug;
        if (strpos($page, 'wc-') === 0 || strpos($page, 'woocommerce') === 0) return true;
        foreach (['post_type=product', 'post_type=shop_order', 'post_type=shop_coupon'] as $needle) {
            if (strpos($slug, $needle) !== false) return true;
        }
        $store_caps = ['manage_woocommerce', 'edit_shop_orders', 'edit_others_shop_orders',
            'view_woocommerce_reports', 'edit_products', 'edit_shop_coupons'];
        return in_array((string) ($item['capability'] ?? ''), $store_caps, true);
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
