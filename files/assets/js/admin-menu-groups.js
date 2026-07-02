/**
 * Admin Menu Groups - Grupos Colapsáveis no Menu Lateral
 * Aplica os grupos ao menu admin do WordPress
 */

(function($) {
    'use strict';
    
    var AdminMenuGroups = {
        
        groups: [],
        collapsedGroups: [],
        
        init: function() {
            if (typeof wpatMenuGroups === 'undefined' || !wpatMenuGroups.groups) {
                return;
            }
            
            this.groups = wpatMenuGroups.groups;
            this.loadCollapsedState();
            this.applyGroups();
            this.bindEvents();
        },
        
        loadCollapsedState: function() {
            var stored = localStorage.getItem('wpat_collapsed_groups');
            if (stored) {
                try {
                    var parsed = JSON.parse(stored);
                    // Precisa ser array: um valor não-array (ex.: "{}" gravado por
                    // outra coisa) faria .indexOf() estourar em applyGroups e quebrar
                    // o agrupamento do sidebar em toda página admin.
                    this.collapsedGroups = Array.isArray(parsed) ? parsed : [];
                } catch(e) {
                    this.collapsedGroups = [];
                }
            }
        },
        
        saveCollapsedState: function() {
            localStorage.setItem('wpat_collapsed_groups', JSON.stringify(this.collapsedGroups));
        },
        
        applyGroups: function() {
            var self = this;
            var $adminMenu = $('#adminmenu');
            
            if (!$adminMenu.length) return;
            
            // Processar cada grupo
            $.each(this.groups, function(index, group) {
                if (!group.items || group.items.length === 0) return;
                
                // Encontrar o primeiro item do grupo
                var $firstItem = self.findMenuItemBySlug(group.items[0]);
                
                if (!$firstItem || !$firstItem.length) return;
                
                // Criar header do grupo. No expanded mostra label + arrow; no folded o header
                // inteiro é escondido via CSS (display:none) e o wp-menu-separator que vem
                // depois do grupo vira o divisor visual (linha verde de 1px).
                var isCollapsed = self.collapsedGroups.indexOf(group.id) !== -1;
                var $header = $('<li class="menu-group-header' + (isCollapsed ? ' collapsed' : '') + '" data-group-id="' + group.id + '">' +
                    '<span class="group-label">' + group.label + '</span>' +
                    '<span class="group-arrow dashicons dashicons-arrow-down-alt2"></span>' +
                '</li>');
                
                // Inserir header antes do primeiro item
                $firstItem.before($header);
                
                // Marcar itens do grupo e aplicar estado colapsado
                $.each(group.items, function(i, slug) {
                    var $item = self.findMenuItemBySlug(slug);
                    if ($item && $item.length) {
                        $item.addClass('menu-group-item').attr('data-group', group.id);
                        if (isCollapsed) {
                            $item.addClass('collapsed');
                        }
                    }
                });
            });
        },
        
        findMenuItemBySlug: function(slug) {
            var $found = null;

            $('#adminmenu > li.menu-top').each(function() {
                var $item = $(this);
                var $link = $item.find('a.menu-top').first();
                if (!$link.length) return;

                var href = $link.attr('href') || '';

                // 1. Match exato (slugs nativos como edit.php, plugins.php)
                if (href === slug) {
                    $found = $item;
                    return false;
                }

                // 2. Match por parâmetro page= no href quando slug é só o identificador
                //    (ex: WP guarda `$menu[X][2] = 'elementor-home'` mas o href fica
                //    `admin.php?page=elementor-home`). Sem esta checagem o admin-menu-groups
                //    falhava em achar o item, NÃO injetava o header acima dele, e o grupo
                //    sumia visualmente do sidebar — virava lista de itens avulsos.
                var hrefPage = href.match(/[?&]page=([^&]+)/);
                if (hrefPage && hrefPage[1] === slug) {
                    $found = $item;
                    return false;
                }

                // 3. Match por parâmetro page= em ambos os lados (slug já vem com ?page=X)
                var slugPage = slug.match(/[?&]page=([^&]+)/);
                if (hrefPage && slugPage && hrefPage[1] === slugPage[1]) {
                    $found = $item;
                    return false;
                }

                // 4. Match por arquivo base (slugs builtin sem query)
                var hrefBase = href.split('?')[0].split('/').pop();
                var slugBase = slug.split('?')[0].split('/').pop();
                if (hrefBase && slugBase && hrefBase === slugBase && !slug.includes('?')) {
                    $found = $item;
                    return false;
                }
            });

            return $found;
        },
        
        bindEvents: function() {
            var self = this;
            
            // Click no header do grupo para colapsar/expandir
            $(document).on('click', '.menu-group-header', function(e) {
                e.preventDefault();
                e.stopPropagation();
                
                var $header = $(this);
                var groupId = $header.data('group-id');
                var isCollapsed = $header.hasClass('collapsed');
                
                if (isCollapsed) {
                    // Expandir
                    $header.removeClass('collapsed');
                    $('#adminmenu .menu-group-item[data-group="' + groupId + '"]').removeClass('collapsed');
                    self.collapsedGroups = self.collapsedGroups.filter(function(id) {
                        return id !== groupId;
                    });
                } else {
                    // Colapsar
                    $header.addClass('collapsed');
                    $('#adminmenu .menu-group-item[data-group="' + groupId + '"]').addClass('collapsed');
                    if (self.collapsedGroups.indexOf(groupId) === -1) {
                        self.collapsedGroups.push(groupId);
                    }
                }
                
                self.saveCollapsedState();
            });
        }
    };
    
    $(document).ready(function() {
        AdminMenuGroups.init();
    });
    
})(jQuery);
