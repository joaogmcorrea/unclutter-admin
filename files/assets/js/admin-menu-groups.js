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

                // Itens escondidos por CSS de outro plugin não contam: grupo só com eles
                // ficaria com um header vazio. Mede antes de aplicar o .collapsed.
                var hasVisible = $groupItems.filter(function() {
                    return $(this).css('display') !== 'none';
                }).length > 0;
                if (!hasVisible) return;

                // Grupo da página atual nunca começa recolhido: senão o item ativo some
                // do menu (ex.: abrir Produtos com a LOJA recolhida). Não mexe no estado
                // salvo — ao sair da página o grupo volta a abrir recolhido.
                var hasCurrent = $groupItems.filter('.current, .wp-has-current-submenu, .wp-menu-open').length > 0;
                var isCollapsed = self.collapsedGroups.indexOf(group.id) !== -1 && !hasCurrent;

                // Header: label + seta. No menu minimizado (folded/auto-fold) o CSS o
                // esconde e mostra todos os itens. role=button + tabindex: recolhe pelo
                // teclado (Enter/Espaço) e o leitor de tela anuncia o estado.
                var $header = $('<li class="menu-group-header" role="button" tabindex="0"></li>')
                    .attr('data-group-id', group.id)
                    .attr('aria-expanded', isCollapsed ? 'false' : 'true')
                    .toggleClass('collapsed', isCollapsed)
                    .append($('<span class="group-label"></span>').text(group.label))
                    .append('<span class="group-arrow dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>');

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

            $(document).on('click', '#adminmenu .menu-group-header', function(e) {
                e.preventDefault();
                e.stopPropagation();
                self.toggle($(this));
            });

            $(document).on('keydown', '#adminmenu .menu-group-header', function(e) {
                if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
                    e.preventDefault();
                    self.toggle($(this));
                }
            });
        },

        toggle: function($header) {
            var groupId = String($header.attr('data-group-id'));
            var collapse = !$header.hasClass('collapsed');
            var $items = $('#adminmenu .menu-group-item').filter(function() {
                return $(this).attr('data-group') === groupId;
            });

            $header.toggleClass('collapsed', collapse).attr('aria-expanded', collapse ? 'false' : 'true');
            $items.toggleClass('collapsed', collapse);

            this.collapsedGroups = this.collapsedGroups.filter(function(id) {
                return String(id) !== groupId;
            });
            if (collapse) {
                this.collapsedGroups.push(groupId);
            }
            this.saveCollapsedState();
        }
    };
    
    $(document).ready(function() {
        AdminMenuGroups.init();
    });
    
})(jQuery);
