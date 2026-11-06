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
            
            var $menuItems = $adminMenu.children('li');

            // Processar cada grupo
            $.each(this.groups, function(index, group) {
                // Itens do grupo = os <li> que o PHP marcou com a classe do grupo
                // (apply_group_structure). Nada de adivinhar pelo href: um item fora do
                // sidebar (grupo oculto, item oculto por role) casava com outro de mesmo
                // arquivo base — "edit.php" (Posts) pegava Páginas — e o header ia parar
                // no meio de outro grupo. Grupo oculto ou sem itens visíveis → sem header.
                var groupClass = self.groupClass(group.id);
                if (!groupClass) return;

                // O header vai antes do PRIMEIRO EM ORDEM DO DOM (o filter mantém a ordem
                // do documento): com sort_alpha ou custom items, items[0] não é o primeiro.
                var $groupItems = $menuItems.filter(function() {
                    return $(this).hasClass(groupClass);
                });

                if (!$groupItems.length) return;

                // Criar header do grupo. No expanded mostra label + arrow; no folded o header
                // inteiro é escondido via CSS (display:none) e o wp-menu-separator que vem
                // depois do grupo vira o divisor visual (linha verde de 1px).
                var isCollapsed = self.collapsedGroups.indexOf(group.id) !== -1;
                var $header = $('<li class="menu-group-header' + (isCollapsed ? ' collapsed' : '') + '" data-group-id="' + group.id + '">' +
                    '<span class="group-label">' + group.label + '</span>' +
                    '<span class="group-arrow dashicons dashicons-arrow-down-alt2"></span>' +
                '</li>');

                // Inserir header antes do primeiro item
                $groupItems.first().before($header);

                // Marcar itens do grupo e aplicar estado colapsado
                $groupItems.addClass('menu-group-item').attr('data-group', group.id);
                if (isCollapsed) {
                    $groupItems.addClass('collapsed');
                }
            });
        },
        
        // Mesmo nome que WPAT_Menu_Editor::group_css_class() grava no $menu[4]
        // (sanitize_html_class: tira %XX e tudo fora de A-Za-z0-9_-).
        groupClass: function(groupId) {
            var id = String(groupId == null ? '' : groupId)
                .replace(/%[a-fA-F0-9][a-fA-F0-9]/g, '')
                .replace(/[^A-Za-z0-9_-]/g, '');
            return id ? 'wpat-group-' + id : '';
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
