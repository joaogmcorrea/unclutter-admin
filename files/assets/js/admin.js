/**
 * WP Admin Toolkit - Admin JavaScript
 * Menu Editor Avançado com Grupos Colapsáveis
 */

(function($) {
    'use strict';

    var WPAdminToolkit = {
        
        saving: false,
        initialValues: {},
        
        init: function() {
            this.bindEvents();
            this.initAdminBarItems();
            this.initWebpToggle();
            this.initVisibilityState();
            this.captureInitialValues();
        },
        
        captureInitialValues: function() {
            this.initialValues.webp = this.getSectionValues('.wpat-webp-options');
            this.initialValues.nags = this.getSectionValues('.wpat-nags-options');
            this.initialValues['custom-login'] = this.getSectionValues('.wpat-custom-login-options');
            this.initialValues['restrict-access'] = this.getSectionValues('.wpat-restrict-access-options');
        },

        getSectionValues: function(sectionSelector) {
            var values = {};
            var $section = $(sectionSelector);

            $section.find('input[type="checkbox"].wpat-suboption').each(function() {
                var name = $(this).attr('name');
                if (name) {
                    if (name.endsWith('[]')) {
                        var baseName = name.replace('[]', '');
                        if (!values[baseName]) values[baseName] = [];
                        if ($(this).is(':checked')) values[baseName].push($(this).val());
                    } else {
                        values[name] = $(this).is(':checked') ? 1 : 0;
                    }
                }
            });

            $section.find('input[type="range"].wpat-suboption').each(function() {
                var name = $(this).attr('name');
                if (name) values[name] = $(this).val();
            });

            $section.find('input[type="number"].wpat-suboption').each(function() {
                var name = $(this).attr('name');
                if (name) values[name] = $(this).val();
            });

            $section.find('input[type="text"].wpat-suboption').each(function() {
                var name = $(this).attr('name');
                if (name) values[name] = $(this).val();
            });

            return values;
        },
        
        hasChanges: function(sectionKey, sectionSelector) {
            var current = this.getSectionValues(sectionSelector);
            var initial = this.initialValues[sectionKey] || {};
            return JSON.stringify(current) !== JSON.stringify(initial);
        },
        
        updateSaveButton: function(sectionKey, sectionSelector) {
            var $section = $(sectionSelector);
            var $btn = $section.find('.wpat-save-btn');
            
            if (this.hasChanges(sectionKey, sectionSelector)) {
                $btn.addClass('has-changes');
            } else {
                $btn.removeClass('has-changes');
            }
        },
        
        bindEvents: function() {
            var self = this;
            
            $(document).on('change', '.wpat-main-toggle[data-has-suboptions="true"]', this.handleMainToggle.bind(this));
            $(document).on('change', '#wpat-form input[type="checkbox"]:not(.wpat-main-toggle[data-has-suboptions="true"]):not(.wpat-suboption):not([name="select_all_roles"]):not([name="select_all_nags_roles"])', this.autoSave.bind(this));
            
            $(document).on('change input', '.wpat-suboption', function() {
                var $this = $(this);
                var $section = $this.closest('.wpat-suboptions');

                if ($section.hasClass('wpat-webp-options')) {
                    self.updateSaveButton('webp', '.wpat-webp-options');
                } else if ($section.hasClass('wpat-nags-options')) {
                    self.updateSaveButton('nags', '.wpat-nags-options');
                } else if ($section.hasClass('wpat-custom-login-options')) {
                    self.updateSaveButton('custom-login', '.wpat-custom-login-options');
                } else if ($section.hasClass('wpat-restrict-access-options')) {
                    self.updateSaveButton('restrict-access', '.wpat-restrict-access-options');
                }
            });
            
            $(document).on('click', '.wpat-save-btn.has-changes', this.manualSave.bind(this));
            $(document).on('click', '.wpat-upload-btn', this.openMediaUploader.bind(this));
            $(document).on('click', '.wpat-file-remove', this.removeImage.bind(this));
            $(document).on('click', '.wpat-visibility-btn', this.toggleVisibility.bind(this));
            $(document).on('input', '#webp_quality', this.updateQualityValue.bind(this));
            $(document).on('change', '#webp_resize_enabled', this.toggleResizeOptions.bind(this));
            $(document).on('change', '#select_all_roles', this.toggleAllRoles.bind(this));
            $(document).on('change', '#select_all_nags_roles', this.toggleAllNagsRoles.bind(this));
        },
        
        handleMainToggle: function(e) {
            var $toggle = $(e.currentTarget);
            var isChecked = $toggle.is(':checked');
            var $section = $toggle.closest('.wpat-col-right').find('.wpat-suboptions');
            
            if (isChecked) {
                $section.slideDown(200);
            } else {
                $section.slideUp(200);
            }
            
            this.saveSettings(function(success) {
                if (success) {
                    WPAdminToolkit.showToast(isChecked ? 'Ativado!' : 'Desativado!');
                }
            });
        },
        
        autoSave: function(e) {
            var self = this;
            // Debounce: mudanças rápidas em sequência (marcar 3 checkboxes) coalescem
            // num único save. Sem isto, o módulo admin_panel recarregava a página no
            // 1º save e as mudanças seguintes eram perdidas (o reload matava a fila).
            clearTimeout(this._autoSaveTimer);
            this._autoSaveTimer = setTimeout(function() {
                self.saveSettings(function(success) {
                    if (success) {
                        var module = $('#wpat-form').data('module');
                        if (module === 'admin_panel') {
                            location.reload(true);
                        } else {
                            self.showToast('Salvo!');
                        }
                    }
                });
            }, 500);
        },
        
        manualSave: function(e) {
            e.preventDefault();
            var self = this;
            var $btn = $(e.currentTarget);
            var $status = $btn.siblings('.wpat-section-status');
            var $section = $btn.closest('.wpat-suboptions');

            // sectionKey deriva da classe wpat-<key>-options; bate com o nome usado em initialValues.
            var sectionKey = 'nags';
            var sectionSelector = '.wpat-nags-options';
            if ($section.hasClass('wpat-webp-options')) {
                sectionKey = 'webp';
                sectionSelector = '.wpat-webp-options';
            } else if ($section.hasClass('wpat-custom-login-options')) {
                sectionKey = 'custom-login';
                sectionSelector = '.wpat-custom-login-options';
            } else if ($section.hasClass('wpat-restrict-access-options')) {
                sectionKey = 'restrict-access';
                sectionSelector = '.wpat-restrict-access-options';
            }

            $btn.removeClass('has-changes').addClass('saving').text('Salvando...');

            this.saveSettings(function(success) {
                if (success) {
                    self.initialValues[sectionKey] = self.getSectionValues(sectionSelector);

                    $btn.removeClass('saving').text('Salvar');
                    $status.text('✓ Salvo!').addClass('show');

                    setTimeout(function() {
                        $status.removeClass('show');
                    }, 2500);
                } else {
                    $btn.removeClass('saving').addClass('has-changes').text('Salvar');
                    $status.text('Erro ao salvar').addClass('show');

                    setTimeout(function() {
                        $status.removeClass('show');
                    }, 2500);
                }
            });
        },
        
        saveSettings: function(callback) {
            callback = callback || function() {};
            if (this.saving) {
                // Já há um save em voo: enfileira UMA re-execução com o callback mais
                // recente (coalescing). Assim mudanças feitas durante o save não são
                // silenciosamente descartadas — o estado final do form sempre persiste.
                this._savePending = true;
                this._savePendingCallback = callback;
                return;
            }
            this.saving = true;
            
            var $form = $('#wpat-form');
            var module = $form.data('module');
            
            if (!module) {
                this.saving = false;
                callback(false);
                return;
            }
            
            var settings = this.collectFormData($form);
            
            $.ajax({
                url: wpatAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'wpat_save_settings',
                    nonce: wpatAdmin.nonce,
                    module: module,
                    settings: settings
                },
                success: function(response) {
                    WPAdminToolkit.saving = false;
                    callback(response.success);
                    WPAdminToolkit.drainPendingSave();
                },
                error: function() {
                    WPAdminToolkit.saving = false;
                    callback(false);
                    WPAdminToolkit.drainPendingSave();
                }
            });
        },

        // Executa o save que foi enfileirado enquanto outro estava em voo.
        drainPendingSave: function() {
            if (!this._savePending) return;
            this._savePending = false;
            var cb = this._savePendingCallback || function() {};
            this._savePendingCallback = null;
            this.saveSettings(cb);
        },
        
        showToast: function(message) {
            var $toast = $('#wpat-toast');
            
            if (!$toast.length) {
                $toast = $('<div id="wpat-toast"></div>').appendTo('body');
            }
            
            $toast.text(message).addClass('show');
            
            setTimeout(function() {
                $toast.removeClass('show');
            }, 2000);
        },
        
        collectFormData: function($form) {
            var settings = {};
            
            $form.find('input[type="checkbox"]').each(function() {
                var name = $(this).attr('name');
                if (!name || name === 'select_all_roles' || name === 'select_all_nags_roles') return;
                
                if (name.endsWith('[]')) {
                    var baseName = name.replace('[]', '');
                    if (!settings[baseName]) settings[baseName] = [];
                    if ($(this).is(':checked')) settings[baseName].push($(this).val());
                } else {
                    settings[name] = $(this).is(':checked') ? 1 : 0;
                }
            });
            
            $form.find('input[type="hidden"]').each(function() {
                var name = $(this).attr('name');
                if (name) settings[name] = $(this).val();
            });
            
            $form.find('input[type="range"]').each(function() {
                var name = $(this).attr('name');
                if (name) settings[name] = parseInt($(this).val(), 10);
            });
            
            $form.find('input[type="number"]').each(function() {
                var name = $(this).attr('name');
                if (name) settings[name] = parseInt($(this).val(), 10);
            });

            $form.find('input[type="text"]').each(function() {
                var name = $(this).attr('name');
                if (name) settings[name] = $(this).val();
            });

            return settings;
        },
        
        openMediaUploader: function(e) {
            e.preventDefault();
            
            var $button = $(e.currentTarget);
            var targetId = $button.data('target');
            var $input = $('#' + targetId);
            var $preview = $('#' + targetId + '_preview');
            var $fileBox = $('#' + targetId + '_filebox');
            var $fileName = $('#' + targetId + '_filename');
            
            var mediaUploader = wp.media({
                title: wpatAdmin.strings.selectImage,
                button: { text: wpatAdmin.strings.useImage },
                library: { type: ['image/png', 'image/jpeg', 'image/jpg'] },
                multiple: false
            });
            
            mediaUploader.on('select', function() {
                var attachment = mediaUploader.state().get('selection').first().toJSON();
                
                if (attachment.mime !== 'image/png' && attachment.mime !== 'image/jpeg') {
                    alert(wpatAdmin.strings.invalidFormat);
                    return;
                }
                
                var imageUrl = attachment.sizes && attachment.sizes.thumbnail 
                    ? attachment.sizes.thumbnail.url 
                    : attachment.url;
                
                $input.val(attachment.id);
                $preview.addClass('has-image').html('<img src="' + imageUrl + '" alt="">');
                $fileName.text(attachment.filename);
                $fileBox.removeClass('hidden');
                $button.addClass('hidden');
                
                WPAdminToolkit.saveSettings(function(success) {
                    if (success) {
                        location.reload(true);
                    }
                });
            });
            
            mediaUploader.open();
        },
        
        removeImage: function(e) {
            e.preventDefault();
            
            var $button = $(e.currentTarget);
            var targetId = $button.data('target');
            var $input = $('#' + targetId);
            var $preview = $('#' + targetId + '_preview');
            var $fileBox = $('#' + targetId + '_filebox');
            var $uploadBtn = $('.wpat-upload-btn[data-target="' + targetId + '"]');
            
            $input.val('0');
            $preview.removeClass('has-image').html('<span class="dashicons dashicons-format-image"></span>');
            $fileBox.addClass('hidden');
            $uploadBtn.removeClass('hidden');
            
            WPAdminToolkit.saveSettings(function(success) {
                if (success) {
                    location.reload(true);
                }
            });
        },
        
        initVisibilityState: function() {
            var selectedItems = typeof wpatSelectedItems !== 'undefined' ? wpatSelectedItems : [];
            if (selectedItems.length > 0) {
                $('.wpat-visibility-btn[data-visibility="hide-specific"]').addClass('active');
                $('.wpat-visibility-btn[data-visibility="show-all"]').removeClass('active');
                $('.wpat-items-section').show();
            }
        },
        
        toggleVisibility: function(e) {
            e.preventDefault();
            
            var $button = $(e.currentTarget);
            var visibility = $button.data('visibility');
            
            $('.wpat-visibility-btn').removeClass('active');
            $button.addClass('active');
            
            if (visibility === 'hide-specific') {
                $('.wpat-items-section').slideDown(200);
            } else {
                $('.wpat-items-section').slideUp(200);
                $('#admin-bar-items-list input[type="checkbox"]').prop('checked', false);
                WPAdminToolkit.saveSettings(function(success) {
                    if (success) {
                        location.reload(true);
                    }
                });
            }
        },
        
        toggleAllRoles: function(e) {
            var isChecked = $(e.currentTarget).is(':checked');
            // Os checkboxes de role vivem no .wpat-checkbox-grid irmão do header
            // #admin-bar-roles-section — não DENTRO dele. O seletor antigo não casava
            // nada, então "Todos" não fazia efeito. .prop() não dispara 'change',
            // então salvamos explicitamente (admin_panel usa auto-save no change).
            $('input[name="admin_bar_roles[]"]').prop('checked', isChecked);
            this.autoSave();
        },
        
        toggleAllNagsRoles: function(e) {
            var isChecked = $(e.currentTarget).is(':checked');
            $('input[name="hide_nags_roles[]"]').prop('checked', isChecked);
            this.updateSaveButton('nags', '.wpat-nags-options');
        },
        
        initAdminBarItems: function() {
            var $container = $('#admin-bar-items-list');
            if (!$container.length) return;
            
            $.ajax({
                url: wpatAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'wpat_get_admin_bar_items',
                    nonce: wpatAdmin.nonce
                },
                success: function(response) {
                    if (response.success && response.data.items) {
                        WPAdminToolkit.renderAdminBarItems(response.data.items);
                    } else {
                        $container.html('<p style="color:#888;font-size:13px;">' + wpatAdmin.strings.noItems + '</p>');
                    }
                },
                error: function() {
                    $container.html('<p style="color:#888;font-size:13px;">' + wpatAdmin.strings.loadError + '</p>');
                }
            });
        },
        
        renderAdminBarItems: function(items) {
            var $container = $('#admin-bar-items-list');
            var html = '';
            var selectedItems = typeof wpatSelectedItems !== 'undefined' ? wpatSelectedItems : [];
            
            $.each(items, function(id, item) {
                var isChecked = selectedItems.indexOf(id) !== -1 ? 'checked' : '';
                html += '<label class="wpat-checkbox">';
                html += '<input type="checkbox" name="admin_bar_items[]" value="' + id + '" ' + isChecked + '>';
                html += '<span class="wpat-checkbox-mark"></span>';
                html += '<span class="wpat-checkbox-label">' + item.title + '</span>';
                html += '</label>';
            });
            
            $container.html(html || '<p style="color:#888;font-size:13px;">' + wpatAdmin.strings.noItemsFound + '</p>');
        },
        
        updateQualityValue: function(e) {
            $('#webp_quality_value').text($(e.currentTarget).val() + '%');
        },
        
        toggleResizeOptions: function(e) {
            if ($(e.currentTarget).is(':checked')) {
                $('.wpat-resize-options').slideDown(200);
            } else {
                $('.wpat-resize-options').slideUp(200);
            }
        },
        
        initWebpToggle: function() {
            if (!$('#webp_conversion_enabled').is(':checked')) {
                $('.wpat-webp-options').hide();
            }
            if (!$('#webp_resize_enabled').is(':checked')) {
                $('.wpat-resize-options').hide();
            }
        }
    };

    // =====================================================
    // MENU EDITOR AVANÇADO
    // =====================================================
    
    var MenuEditor = {
        
        menuData: [],
        groups: [],
        customItems: [],
        hiddenItems: {},
        renamedItems: {},
        iconChanges: {},
        hasChanges: false,
        currentIconTarget: null,
        isSmartMode: false,
        
        // Timer e estado do auto-save (debounce de 2s após qualquer alteração).
        autoSaveTimer: null,
        autoSaveDelay: 2000,

        init: function() {
            if (!$('#menu-editor-container').length) return;

            // O modo é controlado pelo toggle Smart Renaming — mas o editor SEMPRE carrega.
            this.isSmartMode = (typeof wpatAdmin !== 'undefined' && wpatAdmin.isSmartRenameEnabled) ||
                               $('#smart_rename_enabled').is(':checked');

            this.bindEvents();
            this.loadMenuStructure();
        },

        bindEvents: function() {
            var self = this;

            // Toggle Smart Renaming — não controla mais visibilidade, só o modo.
            $(document).on('change', '#smart_rename_enabled', function() {
                var isEnabled = $(this).is(':checked');
                if (isEnabled) {
                    self.applySmartRename();
                } else {
                    self.disableSmartRename();
                }
            });
            
            // Novo Grupo
            $(document).on('click', '#add-new-group', function() {
                self.openModal('modal-new-group');
            });
            
            $(document).on('click', '#confirm-new-group', function() {
                self.createNewGroup();
            });
            
            // Novo Item
            $(document).on('click', '#add-new-item', function() {
                self.populateAdminPages();
                self.openModal('modal-new-item');
            });
            
            $(document).on('change', '#new-item-target', function() {
                if ($(this).val() === 'custom') {
                    $('#field-custom-url').show();
                } else {
                    $('#field-custom-url').hide();
                }
            });
            
            $(document).on('click', '#confirm-new-item', function() {
                self.createNewItem();
            });
            
            // Expandir/Colapsar todos
            $(document).on('click', '.menu-editor-expand-all', function() {
                $('.menu-group').addClass('is-expanded');
                $('.menu-group-items').slideDown(200);
            });
            
            $(document).on('click', '.menu-editor-collapse-all', function() {
                $('.menu-group').removeClass('is-expanded');
                $('.menu-group-items').slideUp(200);
            });
            
            // Toggle grupo
            $(document).on('click', '.menu-group-header', function(e) {
                if ($(e.target).closest('.group-actions').length) return;
                var $group = $(this).closest('.menu-group');
                $group.toggleClass('is-expanded');
                $group.find('.menu-group-items').slideToggle(200);
            });
            
            // Editar item (inline)
            $(document).on('dblclick', '.menu-item-title:not(.separator-title)', function() {
                self.enableInlineEdit($(this));
            });
            
            // Editar item (botão)
            $(document).on('click', '.btn-edit-item', function(e) {
                e.stopPropagation();
                var $item = $(this).closest('.menu-item');
                self.openEditModal($item);
            });
            
            $(document).on('click', '#confirm-edit-item', function() {
                self.saveItemEdit();
            });
            
            // Ocultar item
            $(document).on('click', '.btn-hide-item', function(e) {
                e.stopPropagation();
                var $item = $(this).closest('.menu-item');
                self.openHideRolesModal($item);
            });

            // Ocultar grupo INTEIRO (com seleção de roles, igual ao item)
            $(document).on('click', '.btn-hide-group', function(e) {
                e.stopPropagation();
                var $group = $(this).closest('.menu-group');
                self.openHideGroupRolesModal($group);
            });

            // Dispatch único do modal: se houve grupo setado, salva grupo; se houve slug, salva item.
            // Garante que os dois caminhos não conflitem (cada open* zera o input do outro).
            $(document).on('click', '#confirm-hide-roles', function() {
                var groupId = $('#hide-roles-group-id').val();
                if (groupId) {
                    self.saveHideGroupRoles();
                } else {
                    self.saveHideRoles();
                }
            });
            
            // Remover item/grupo
            $(document).on('click', '.btn-remove-item', function(e) {
                e.stopPropagation();
                if (confirm('Remover este item?')) {
                    $(this).closest('.menu-item').remove();
                    self.markChanged();
                }
            });
            
            $(document).on('click', '.btn-remove-group', function(e) {
                e.stopPropagation();
                if (confirm('Remover este grupo? Os itens serão movidos para "Não Agrupados".')) {
                    var $group = $(this).closest('.menu-group');
                    // Mover itens para não agrupados
                    $group.find('.menu-item').appendTo('#ungrouped-items-list');
                    $group.remove();
                    self.markChanged();
                    self.updateUngroupedVisibility();
                }
            });
            
            // Editar grupo
            $(document).on('click', '.btn-edit-group', function(e) {
                e.stopPropagation();
                var $group = $(this).closest('.menu-group');
                self.enableGroupInlineEdit($group);
            });
            
            // Icon Picker
            $(document).on('click', '.icon-picker-trigger', function() {
                self.currentIconTarget = $(this).data('target');
                self.openModal('modal-icon-picker');
            });
            
            $(document).on('click', '.icon-option', function() {
                var icon = $(this).data('icon');
                self.selectIcon(icon);
            });
            
            $(document).on('input', '#icon-search-input', function() {
                var search = $(this).val().toLowerCase();
                $('.icon-option').each(function() {
                    var icon = $(this).data('icon');
                    if (icon.toLowerCase().indexOf(search) > -1) {
                        $(this).show();
                    } else {
                        $(this).hide();
                    }
                });
            });
            
            // Modais
            $(document).on('click', '.modal-close, .modal-cancel', function() {
                self.closeAllModals();
            });
            
            $(document).on('click', '.menu-editor-modal', function(e) {
                if ($(e.target).hasClass('menu-editor-modal')) {
                    self.closeAllModals();
                }
            });
            
            // Restaurar
            $(document).on('click', '.menu-editor-reset', function() {
                if (confirm('Restaurar menu ao padrão? Todas as customizações serão perdidas.')) {
                    self.resetMenu();
                }
            });

            // Detectar mudanças em roles → auto-save
            $(document).on('change', 'input[name="menu_apply_roles[]"]', function() {
                self.markChanged();
            });

            // Toggle A-Z por grupo (Smart Renaming ON)
            $(document).on('click', '.btn-sort-alpha', function(e) {
                e.stopPropagation();
                var $btn = $(this);
                var $group = $btn.closest('.menu-group');
                var newState = !$btn.hasClass('is-active');
                $btn.toggleClass('is-active', newState);
                $btn.attr('title', newState ? 'Cancelar ordenação A-Z' : 'Ordenar itens A-Z');
                $group.attr('data-sort-alpha', newState ? '1' : '0');
                self.sortGroupItems($group, newState);
                self.markChanged();
            });
        },

        // Marca alteração e enfileira auto-save (debounce de 2s após a última mudança).
        markChanged: function() {
            var t = this;
            t.hasChanges = true;
            t.scheduleAutoSave();
        },

        scheduleAutoSave: function() {
            var self = this;
            if (this.autoSaveTimer) clearTimeout(this.autoSaveTimer);
            this.setStatus('pending', 'Aguardando…');
            this.autoSaveTimer = setTimeout(function () {
                self.autoSaveTimer = null;
                self.saveMenu();
            }, this.autoSaveDelay);
        },

        // Estado visual do indicador (idle/pending/saving/saved/error).
        setStatus: function(state, text) {
            var $status = $('#menu-editor-status');
            $status.removeClass('is-pending is-saving is-saved is-error').addClass('is-' + state);
            $status.text(text || '');
            $status.toggleClass('show', !!text);
        },

        // Ordena os <li> de um grupo (DOM) alfabeticamente pelo título visível, ou restaura a ordem
        // original quando newState=false. Para restaurar usamos data-original-order setado uma vez.
        sortGroupItems: function($group, alpha) {
            var $list = $group.find('.menu-group-items');
            var items = $list.children('.menu-item').get();

            // Salva ordem original na primeira chamada para permitir restaurar.
            if (!$list.data('original-order')) {
                $list.data('original-order', items.map(function (li) { return li.getAttribute('data-slug'); }));
            }

            if (alpha) {
                items.sort(function (a, b) {
                    var ta = (a.querySelector('.menu-item-title')?.textContent || '').toLowerCase();
                    var tb = (b.querySelector('.menu-item-title')?.textContent || '').toLowerCase();
                    return ta.localeCompare(tb);
                });
            } else {
                var original = $list.data('original-order');
                if (original) {
                    items.sort(function (a, b) {
                        return original.indexOf(a.getAttribute('data-slug')) - original.indexOf(b.getAttribute('data-slug'));
                    });
                }
            }

            items.forEach(function (li) { $list.append(li); });
        },
        
        loadMenuStructure: function() {
            var self = this;
            
            $.ajax({
                url: wpatAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'wpat_get_menu_structure',
                    nonce: wpatAdmin.nonce
                },
                success: function(response) {
                    if (response.success && response.data.menu) {
                        // Sincronizar isSmartMode com o servidor
                        self.isSmartMode = response.data.is_smart_enabled || false;
                        
                        self.menuData = response.data.menu;
                        self.groups = response.data.groups || [];
                        self.options = response.data.options || {};
                        self.customItems = self.options.custom_items || [];
                        self.hiddenItems = self.options.hidden_items || {};
                        self.renamedItems = self.options.renamed_items || {};
                        self.iconChanges = self.options.icon_changes || {};

                        // Indexa hidden_roles por groupId. A AUSÊNCIA da chave significa
                        // grupo visível pra todos; chave presente (mesmo com array vazio)
                        // = grupo ocultado. Mesmo contrato de hidden_items.
                        self.hiddenGroups = {};
                        $.each(self.groups, function(_, g) {
                            if (g && Object.prototype.hasOwnProperty.call(g, 'hidden_roles')) {
                                self.hiddenGroups[g.id] = Array.isArray(g.hidden_roles) ? g.hidden_roles : [];
                            }
                        });
                        
                        self.renderEditor();
                    } else {
                        $('#menu-editor-container').html(
                            '<p style="color:#888;padding:20px;">' + 
                            (response.data?.message || 'Erro ao carregar menu.') + 
                            '</p>'
                        );
                    }
                },
                error: function() {
                    $('#menu-editor-container').html(
                        '<p style="color:#888;padding:20px;">Erro ao carregar menu.</p>'
                    );
                }
            });
        },
        
        // Lê o sidebar real renderizado e retorna a lista de slugs que estão escondidos
        // via CSS (display:none ou visibility:hidden). Cobre o caso do Elementor e outros
        // plugins que registram itens em $menu mas injetam <style> inline pra escondê-los,
        // o que faz o editor mostrar fantasmas que o usuário não vê no sidebar.
        getDomHiddenSlugs: function() {
            var hidden = [];
            $('#adminmenu > li.menu-top').each(function() {
                var $li = $(this);
                if ($li.css('display') !== 'none' && $li.css('visibility') !== 'hidden') return;

                var href = $li.find('a.menu-top').first().attr('href') || '';
                var liId = $li.attr('id') || '';

                // 1. ?page=X  → slug salvo no $menu costuma ser só "X" (add_menu_page)
                var pageMatch = href.match(/[?&]page=([^&]+)/);
                if (pageMatch && pageMatch[1]) hidden.push(pageMatch[1]);

                // 2. URL builtin (edit.php, edit.php?post_type=...) → slug é o file+query do href
                if (href && !pageMatch) {
                    var slug = href.split('#')[0];
                    var lastSlash = slug.lastIndexOf('/');
                    if (lastSlash >= 0) slug = slug.substring(lastSlash + 1);
                    if (slug) hidden.push(slug);
                }

                // 3. id="toplevel_page_X" → slug X (redundante com [1] mas defensivo)
                var topMatch = liId.match(/^toplevel_page_(.+)$/);
                if (topMatch && topMatch[1]) hidden.push(topMatch[1]);

                // 4. id="menu-posts-X" → slug "edit.php?post_type=X"
                var postMatch = liId.match(/^menu-posts-(.+)$/);
                if (postMatch && postMatch[1]) hidden.push('edit.php?post_type=' + postMatch[1]);
            });
            return hidden;
        },

        renderEditor: function() {
            var self = this;
            var $groupsContainer = $('#menu-groups-list');
            var $ungrouped = $('#ungrouped-items-list');
            var $ungroupedSection = $('#ungrouped-items');
            var $editorContent = $('#menu-editor-content');
            var domHidden = self.getDomHiddenSlugs();
            var usedSlugs = [];

            $groupsContainer.empty();
            $ungrouped.empty();

            $editorContent.attr('data-mode', this.isSmartMode ? 'grouped' : 'flat');

            if (this.isSmartMode) {
                // MODO GROUPED: renderiza grupos com seus itens + ungrouped no final.
                if (this.groups.length > 0) {
                    $.each(this.groups, function(i, group) {
                        var $group = self.createGroupElement(group);
                        var $items = $group.find('.menu-group-items');

                        $.each(group.items || [], function(j, slug) {
                            if (domHidden.indexOf(slug) !== -1) return;
                            var item = self.findMenuItem(slug);
                            if (item) {
                                $items.append(self.createItemElement(item));
                                usedSlugs.push(slug);
                            }
                        });

                        // Aplicar sort_alpha persistido (depois de inserir os itens, antes de pintar).
                        if (group.sort_alpha) {
                            self.sortGroupItems($group, true);
                        }

                        $groupsContainer.append($group);
                    });
                }

                // Itens não agrupados (do menu real) vão pra seção dedicada.
                $.each(this.menuData, function(i, item) {
                    if (item.type === 'separator') return;
                    if (domHidden.indexOf(item.slug) !== -1) return;
                    if (usedSlugs.indexOf(item.slug) === -1) {
                        $ungrouped.append(self.createItemElement(item));
                    }
                });
            } else {
                // MODO FLAT: lista única ordenável. Ordem vinda de menu_order salvo, com fallback
                // pra ordem natural do menuData. Itens novos (não em menu_order) ficam ao final.
                var savedOrder = (this.options && this.options.menu_order) || [];
                var byslug = {};
                $.each(this.menuData, function(_, item) {
                    if (item.type === 'separator') return;
                    if (domHidden.indexOf(item.slug) !== -1) return;
                    byslug[item.slug] = item;
                });

                savedOrder.forEach(function (slug) {
                    if (byslug[slug]) {
                        $ungrouped.append(self.createItemElement(byslug[slug]));
                        usedSlugs.push(slug);
                        delete byslug[slug];
                    }
                });
                $.each(this.menuData, function(_, item) {
                    if (item.type === 'separator') return;
                    if (domHidden.indexOf(item.slug) !== -1) return;
                    if (byslug[item.slug]) {
                        $ungrouped.append(self.createItemElement(byslug[item.slug]));
                    }
                });
            }

            // Custom Items (adicionados via "Novo Link") — aparecem em ambos os modos.
            $.each(this.customItems, function(i, item) {
                var $item = self.createItemElement({
                    type: 'custom',
                    slug: item.id,
                    title: item.title,
                    icon: item.icon,
                    url: item.url,
                    submenu: []
                });
                $item.addClass('custom-item');

                if (self.isSmartMode && item.group && $groupsContainer.find('.menu-group[data-group-id="' + item.group + '"]').length) {
                    $groupsContainer.find('.menu-group[data-group-id="' + item.group + '"] .menu-group-items').append($item);
                } else {
                    $ungrouped.append($item);
                }
            });

            $('#menu-editor-container').hide();
            $groupsContainer.toggle(this.isSmartMode && this.groups.length > 0);
            $ungroupedSection.show();
            this.updateUngroupedVisibility();

            this.initSortable();
            this.setStatus('idle', '');
        },

        createGroupElement: function(group) {
            var self = this;
            var sortActive = !!group.sort_alpha;
            var groupIsHidden = self.hiddenGroups && self.hiddenGroups[group.id] !== undefined;
            var html = '<div class="menu-group is-expanded' + (groupIsHidden ? ' is-hidden' : '') + '" data-group-id="' + group.id + '" data-sort-alpha="' + (sortActive ? '1' : '0') + '">';
            html += '<div class="menu-group-header">';
            html += '<span class="group-handle"><span class="dashicons dashicons-move"></span></span>';
            html += '<span class="group-icon"><span class="dashicons ' + (group.icon || 'dashicons-admin-generic') + '"></span></span>';
            html += '<span class="group-label">' + group.label + '</span>';
            html += '<span class="group-toggle"><span class="dashicons dashicons-arrow-down-alt2"></span></span>';
            html += '<span class="group-actions">';
            html += '<button type="button" class="btn-sort-alpha' + (sortActive ? ' is-active' : '') + '" title="' + (sortActive ? 'Cancelar ordenação A-Z' : 'Ordenar itens A-Z') + '"><span class="dashicons dashicons-sort"></span><span class="btn-sort-alpha-label">A-Z</span></button>';
            html += '<button type="button" class="btn-hide-group" title="Ocultar grupo"><span class="dashicons ' + (groupIsHidden ? 'dashicons-hidden' : 'dashicons-visibility') + '"></span></button>';
            html += '<button type="button" class="btn-edit-group" title="Editar"><span class="dashicons dashicons-edit"></span></button>';
            html += '<button type="button" class="btn-remove-group" title="Remover"><span class="dashicons dashicons-trash"></span></button>';
            html += '</span>';
            html += '</div>';
            html += '<ul class="menu-group-items menu-items-sortable"></ul>';
            html += '</div>';
            
            return $(html);
        },
        
        createItemElement: function(item) {
            var slug = item.slug || item.id;
            var title = this.renamedItems[slug] || item.custom_title || item.title;
            var icon = this.iconChanges[slug] || item.custom_icon || item.icon || 'dashicons-admin-generic';
            var isHidden = this.hiddenItems[slug] !== undefined;
            var isSeparator = item.type === 'separator';
            
            var html = '<li class="menu-item' + (isHidden ? ' is-hidden' : '') + (isSeparator ? ' is-separator' : '') + '" data-slug="' + slug + '">';
            html += '<div class="menu-item-bar">';
            html += '<span class="menu-item-handle"><span class="dashicons dashicons-move"></span></span>';

            if (isSeparator) {
                html += '<span class="menu-item-title separator-title">Separator</span>';
            } else {
                // Ícone
                if (icon.indexOf('dashicons') === 0) {
                    html += '<span class="menu-item-icon"><span class="dashicons ' + icon + '"></span></span>';
                } else if (icon.indexOf('data:') === 0 || icon.indexOf('http') === 0) {
                    html += '<span class="menu-item-icon"><img src="' + icon + '" alt=""></span>';
                } else {
                    html += '<span class="menu-item-icon"><span class="dashicons dashicons-admin-generic"></span></span>';
                }

                html += '<span class="menu-item-title">' + title + '</span>';

                if (item.submenu && item.submenu.length > 0) {
                    html += '<span class="menu-item-count">(' + item.submenu.length + ')</span>';
                }
            }

            html += '<span class="menu-item-actions">';
            if (!isSeparator) {
                html += '<button type="button" class="btn-edit-item" title="Editar"><span class="dashicons dashicons-edit"></span></button>';
                html += '<button type="button" class="btn-hide-item" title="Ocultar"><span class="dashicons ' + (isHidden ? 'dashicons-hidden' : 'dashicons-visibility') + '"></span></button>';
            }
            html += '<button type="button" class="btn-remove-item" title="Remover"><span class="dashicons dashicons-trash"></span></button>';
            html += '</span>';
            html += '</div>';
            html += '</li>';
            
            return $(html);
        },
        
        findMenuItem: function(slug) {
            var found = null;
            $.each(this.menuData, function(i, item) {
                if (item.slug === slug || item.id === slug) {
                    found = item;
                    return false;
                }
            });
            return found;
        },
        
        initSortable: function() {
            var self = this;
            
            // Grupos sortable
            $('#menu-groups-list').sortable({
                handle: '.group-handle',
                placeholder: 'menu-group-placeholder',
                tolerance: 'pointer',
                update: function() {
                    self.markChanged();
                }
            });
            
            // Itens dentro de grupos
            $('.menu-items-sortable').sortable({
                handle: '.menu-item-handle',
                placeholder: 'menu-item-placeholder',
                connectWith: '.menu-items-sortable',
                tolerance: 'pointer',
                update: function() {
                    self.markChanged();
                    self.updateUngroupedVisibility();
                }
            });
        },
        
        updateUngroupedVisibility: function() {
            var $ungrouped = $('#ungrouped-items');
            if ($('#ungrouped-items-list').children().length > 0) {
                $ungrouped.show();
            } else {
                $ungrouped.hide();
            }
        },
        
        openModal: function(modalId) {
            $('#' + modalId).fadeIn(200);
        },
        
        closeAllModals: function() {
            $('.menu-editor-modal').fadeOut(200);
        },
        
        createNewGroup: function() {
            var name = $('#new-group-name').val().trim();
            var icon = $('#new-group-icon').val();
            
            if (!name) {
                alert('Digite um nome para o grupo.');
                return;
            }
            
            var group = {
                id: 'group_' + Date.now(),
                label: name,
                icon: icon,
                items: []
            };
            
            var $group = this.createGroupElement(group);
            $('#menu-groups-list').append($group);
            
            // Reinicializar sortable
            $group.find('.menu-items-sortable').sortable({
                handle: '.menu-item-handle',
                placeholder: 'menu-item-placeholder',
                connectWith: '.menu-items-sortable',
                tolerance: 'pointer',
                update: function() {
                    MenuEditor.markChanged();
                }
            });
            
            this.markChanged();
            this.closeAllModals();
            
            // Limpar form
            $('#new-group-name').val('');
            $('#new-group-icon').val('dashicons-admin-generic');
            $('#modal-new-group .icon-picker-trigger .dashicons').attr('class', 'dashicons dashicons-admin-generic');
            $('#modal-new-group .icon-name').text('dashicons-admin-generic');
        },
        
        createNewItem: function() {
            var title = $('#new-item-title').val().trim();
            var target = $('#new-item-target').val();
            var icon = $('#new-item-icon').val();
            var url = '';
            
            if (!title) {
                alert('Digite um título.');
                return;
            }
            
            if (!target) {
                alert('Selecione um destino.');
                return;
            }
            
            if (target === 'custom') {
                url = $('#new-item-url').val().trim();
                if (!url) {
                    alert('Digite uma URL personalizada.');
                    return;
                }
            } else {
                url = target;
            }
            
            var itemId = 'custom_' + Date.now();
            var item = {
                id: itemId,
                type: 'custom',
                slug: itemId,
                title: title,
                icon: icon,
                url: url,
                submenu: [],
                group: ''
            };
            
            // Adicionar aos customItems
            this.customItems.push({
                id: itemId,
                type: 'custom',
                title: title,
                icon: icon,
                url: url,
                group: ''
            });
            
            var $item = this.createItemElement(item);
            $item.addClass('custom-item');
            
            // Adicionar ao primeiro grupo ou não agrupados
            var $firstGroup = $('#menu-groups-list .menu-group-items').first();
            if ($firstGroup.length) {
                $firstGroup.append($item);
                // Atualizar grupo do item
                var groupId = $firstGroup.closest('.menu-group').data('group-id');
                this.customItems[this.customItems.length - 1].group = groupId;
            } else {
                $('#ungrouped-items-list').append($item);
            }
            
            this.markChanged();
            this.closeAllModals();
            this.updateUngroupedVisibility();
            
            // Limpar form
            $('#new-item-title').val('');
            $('#new-item-target').val('');
            $('#new-item-url').val('');
            $('#field-custom-url').hide();
        },
        
        populateAdminPages: function() {
            var $optgroup = $('#admin-pages-optgroup');
            $optgroup.empty();
            
            // Páginas core do admin
            var corePages = [
                { slug: 'index.php', title: 'Painel' },
                { slug: 'edit.php', title: 'Posts' },
                { slug: 'edit.php?post_type=page', title: 'Páginas' },
                { slug: 'upload.php', title: 'Mídia' },
                { slug: 'edit-comments.php', title: 'Comentários' },
                { slug: 'themes.php', title: 'Aparência' },
                { slug: 'plugins.php', title: 'Plugins' },
                { slug: 'users.php', title: 'Usuários' },
                { slug: 'tools.php', title: 'Ferramentas' },
                { slug: 'options-general.php', title: 'Configurações' }
            ];
            
            // Adicionar páginas core
            $optgroup.append('<option disabled>── Páginas Core ──</option>');
            $.each(corePages, function(i, page) {
                $optgroup.append('<option value="' + page.slug + '">' + page.title + '</option>');
            });
            
            // Adicionar itens do menu capturado
            $optgroup.append('<option disabled>── Do Menu Atual ──</option>');
            $.each(this.menuData, function(i, item) {
                if (item.type === 'separator') return;
                
                // Item principal
                $optgroup.append('<option value="' + item.slug + '">' + item.title + '</option>');
                
                // Subitens
                if (item.submenu && item.submenu.length > 0) {
                    $.each(item.submenu, function(j, sub) {
                        $optgroup.append('<option value="' + sub.slug + '">  └ ' + sub.title + '</option>');
                    });
                }
            });
        },
        
        enableInlineEdit: function($title) {
            var currentText = $title.text();
            var $item = $title.closest('.menu-item');
            var slug = $item.data('slug');
            
            // Construção via objeto (não interpolação em string HTML): um título
            // renomeado com aspas (ex.: " onfocus="...) quebraria o atributo e
            // executaria JS ao focar. Relevante em multisite, onde admins não têm
            // unfiltered_html.
            var $input = $('<input>', { type: 'text', 'class': 'inline-edit-input', value: currentText });
            $title.hide().after($input);
            $input.focus().select();
            
            var self = this;
            
            $input.on('blur keypress', function(e) {
                if (e.type === 'blur' || e.which === 13) {
                    var newText = $input.val().trim();
                    if (newText && newText !== currentText) {
                        $title.text(newText);
                        self.renamedItems[slug] = newText;
                        self.markChanged();
                        $item.addClass('has-unsaved-changes');
                    }
                    $input.remove();
                    $title.show();
                }
                if (e.which === 27) { // Escape
                    $input.remove();
                    $title.show();
                }
            });
        },
        
        enableGroupInlineEdit: function($group) {
            var $label = $group.find('.group-label');
            var currentText = $label.text();

            // Ver enableInlineEdit: construção via objeto pra não quebrar o atributo
            // value com aspas no texto.
            var $input = $('<input>', { type: 'text', 'class': 'inline-edit-input', value: currentText });
            $label.hide().after($input);
            $input.focus().select();
            
            var self = this;
            
            $input.on('blur keypress', function(e) {
                if (e.type === 'blur' || e.which === 13) {
                    var newText = $input.val().trim();
                    if (newText) {
                        $label.text(newText);
                        self.markChanged();
                    }
                    $input.remove();
                    $label.show();
                }
                if (e.which === 27) {
                    $input.remove();
                    $label.show();
                }
            });
        },
        
        openEditModal: function($item) {
            var slug = $item.data('slug');
            var title = $item.find('.menu-item-title').text();
            var icon = $item.find('.menu-item-icon .dashicons').attr('class') || '';
            icon = icon.replace('dashicons ', '').trim();
            
            $('#edit-item-slug').val(slug);
            $('#edit-item-title').val(title);
            $('#edit-item-icon').val(icon);
            
            // Atualizar ícone no modal
            var $trigger = $('#modal-edit-item .icon-picker-trigger');
            $trigger.find('.dashicons').attr('class', 'dashicons ' + icon);
            $trigger.find('.icon-name').text(icon);
            
            this.openModal('modal-edit-item');
        },
        
        saveItemEdit: function() {
            var slug = $('#edit-item-slug').val();
            var title = $('#edit-item-title').val().trim();
            var icon = $('#edit-item-icon').val();
            
            var $item = $('.menu-item[data-slug="' + slug + '"]');
            
            if (title) {
                $item.find('.menu-item-title').text(title);
                this.renamedItems[slug] = title;
            }
            
            if (icon) {
                $item.find('.menu-item-icon .dashicons').attr('class', 'dashicons ' + icon);
                this.iconChanges[slug] = icon;
            }
            
            this.markChanged();
            this.closeAllModals();
        },
        
        openHideRolesModal: function($item) {
            var slug = $item.data('slug');
            var roles = this.hiddenItems[slug] || [];

            // Garante que o modal sabe que é um ITEM (limpa o input de grupo).
            $('#hide-roles-item-slug').val(slug);
            $('#hide-roles-group-id').val('');
            $('#hide-roles-description').text('Selecione os tipos de usuário que NÃO verão este item:');

            $('#hide-roles-list input[type="checkbox"]').prop('checked', false);
            $.each(roles, function(i, role) {
                $('#hide-roles-list input[value="' + role + '"]').prop('checked', true);
            });

            this.openModal('modal-hide-roles');
        },

        saveHideRoles: function() {
            var slug = $('#hide-roles-item-slug').val();
            var roles = [];

            $('#hide-roles-list input[type="checkbox"]:checked').each(function() {
                roles.push($(this).val());
            });

            var $item = $('.menu-item[data-slug="' + slug + '"]');

            if (roles.length > 0) {
                this.hiddenItems[slug] = roles;
                $item.addClass('is-hidden');
                $item.find('.btn-hide-item .dashicons').removeClass('dashicons-visibility').addClass('dashicons-hidden');
            } else {
                delete this.hiddenItems[slug];
                $item.removeClass('is-hidden');
                $item.find('.btn-hide-item .dashicons').removeClass('dashicons-hidden').addClass('dashicons-visibility');
            }

            this.markChanged();
            this.closeAllModals();
        },

        openHideGroupRolesModal: function($group) {
            var groupId = $group.data('group-id');
            var roles = (this.hiddenGroups && this.hiddenGroups[groupId]) || [];

            // Garante que o modal sabe que é um GRUPO (limpa o input de item).
            $('#hide-roles-item-slug').val('');
            $('#hide-roles-group-id').val(groupId);
            $('#hide-roles-description').text('Selecione os tipos de usuário que NÃO verão este GRUPO inteiro:');

            $('#hide-roles-list input[type="checkbox"]').prop('checked', false);
            $.each(roles, function(i, role) {
                $('#hide-roles-list input[value="' + role + '"]').prop('checked', true);
            });

            this.openModal('modal-hide-roles');
        },

        saveHideGroupRoles: function() {
            var groupId = $('#hide-roles-group-id').val();
            if (!groupId) return;
            var roles = [];

            $('#hide-roles-list input[type="checkbox"]:checked').each(function() {
                roles.push($(this).val());
            });

            var $group = $('.menu-group[data-group-id="' + groupId + '"]');
            this.hiddenGroups = this.hiddenGroups || {};

            // Convenção (espelha hiddenItems): array vazio = ocultar pra todos.
            // Pra "remover hide" (mostrar pra todos), o usuário deve usar… hmm, na verdade
            // a UX atual desliga ao salvar com zero roles. Reformulamos: se zero roles checked,
            // significa "voltar a mostrar pra todos" (delete a entry). Pra ocultar pra todos
            // o user marca todas as roles. Trade-off consistente com saveHideRoles.
            if (roles.length > 0) {
                this.hiddenGroups[groupId] = roles;
                $group.addClass('is-hidden');
                $group.find('.btn-hide-group .dashicons').removeClass('dashicons-visibility').addClass('dashicons-hidden');
            } else {
                delete this.hiddenGroups[groupId];
                $group.removeClass('is-hidden');
                $group.find('.btn-hide-group .dashicons').removeClass('dashicons-hidden').addClass('dashicons-visibility');
            }

            this.markChanged();
            this.closeAllModals();
        },
        
        selectIcon: function(icon) {
            var $target = $('#' + this.currentIconTarget);
            $target.val(icon);
            
            // Atualizar trigger visual
            var $trigger = $('[data-target="' + this.currentIconTarget + '"]');
            $trigger.find('.dashicons').attr('class', 'dashicons ' + icon);
            $trigger.find('.icon-name').text(icon);
            
            this.closeAllModals();
        },
        
        collectData: function() {
            var self = this;
            var groups = [];
            var customItems = [];
            var menuOrder = [];

            function isCustomSlug(slug) {
                return slug.indexOf('link_') === 0 ||
                       slug.indexOf('label_') === 0 ||
                       slug.indexOf('separator_') === 0 ||
                       slug.indexOf('custom_') === 0;
            }
            function takeCustom(slug, groupId) {
                for (var i = 0; i < self.customItems.length; i++) {
                    if (self.customItems[i].id === slug) {
                        var clone = $.extend({}, self.customItems[i]);
                        if (typeof groupId === 'string') clone.group = groupId;
                        return clone;
                    }
                }
                return null;
            }

            var hiddenItems = $.extend({}, this.hiddenItems || {});
            var renamedItems = $.extend({}, this.renamedItems || {});
            var iconChanges = $.extend({}, this.iconChanges || {});

            if (this.isSmartMode) {
                // GROUPED: cada grupo guarda seus items + flag sort_alpha lida do data-attr do DOM.
                $('#menu-groups-list .menu-group').each(function() {
                    var $group = $(this);
                    var groupId = $group.data('group-id');
                    var items = [];

                    $group.find('.menu-group-items > .menu-item').each(function() {
                        var $item = $(this);
                        var slug = String($item.data('slug') || '');
                        if (!slug) return;
                        if ($item.hasClass('is-separator')) return;

                        if (isCustomSlug(slug)) {
                            var ci = takeCustom(slug, groupId);
                            if (ci) customItems.push(ci);
                        } else {
                            items.push(slug);
                        }
                    });

                    var iconClass = $group.find('.group-icon .dashicons').attr('class') || 'dashicons dashicons-admin-generic';

                    var groupOut = {
                        id: groupId,
                        label: $group.find('.group-label').text().trim(),
                        icon: iconClass.replace('dashicons ', '').replace(/\s+/g, ' ').trim(),
                        items: items,
                        sort_alpha: $group.attr('data-sort-alpha') === '1'
                    };

                    // Só inclui hidden_roles quando o grupo está marcado pra ocultar — a AUSÊNCIA
                    // da chave significa "grupo visível pra todos" (espelha contrato hidden_items).
                    if (self.hiddenGroups && self.hiddenGroups[groupId] !== undefined) {
                        groupOut.hidden_roles = self.hiddenGroups[groupId];
                    }

                    groups.push(groupOut);
                });

                // Custom items que ficaram fora dos grupos.
                $('#ungrouped-items-list > .menu-item').each(function() {
                    var slug = String($(this).data('slug') || '');
                    if (isCustomSlug(slug)) {
                        var ci = takeCustom(slug, '');
                        if (ci) customItems.push(ci);
                    }
                });
            } else {
                // FLAT: ordem é a lista do #ungrouped-items-list. Custom items vão junto.
                $('#ungrouped-items-list > .menu-item').each(function() {
                    var slug = String($(this).data('slug') || '');
                    if (!slug) return;
                    if ($(this).hasClass('is-separator')) return;

                    if (isCustomSlug(slug)) {
                        var ci = takeCustom(slug);
                        if (ci) customItems.push(ci);
                    }
                    menuOrder.push(slug);
                });
            }

            var applyToRoles = [];
            $('input[name="menu_apply_roles[]"]:checked').each(function() {
                applyToRoles.push($(this).val());
            });

            return {
                enabled: 1,
                groups: groups,
                menu_order: menuOrder,
                hidden_items: hiddenItems,
                renamed_items: renamedItems,
                icon_changes: iconChanges,
                custom_items: customItems,
                apply_to_roles: applyToRoles
            };
        },
        
        findCustomItem: function(id) {
            var found = null;
            $.each(this.customItems, function(i, item) {
                if (item.id === id) {
                    found = $.extend({}, item);
                    return false;
                }
            });
            return found;
        },
        
        // Persiste o estado atual do editor. Chamado pelo timer do auto-save (debounce 2s).
        // Após o save com sucesso fazemos location.reload(true) pra refletir as mudanças
        // no sidebar real do WP — o sidebar é renderizado server-side a cada page load,
        // não tem como atualizá-lo in-place de forma confiável sem refresh.
        // A reload é adiada por 600ms pra dar tempo de o usuário ver o status "Salvo".
        // Se durante esses 600ms o user já fez outra mudança (autoSaveTimer reagendado),
        // não recarregamos — esperamos esse próximo save terminar e ele cuida do reload.
        saveMenu: function() {
            var self = this;
            var data = this.collectData();
            self.setStatus('saving', 'Salvando…');

            $.ajax({
                url: wpatAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'wpat_save_menu',
                    nonce: wpatAdmin.nonce,
                    menu_data: JSON.stringify(data)
                },
                success: function(response) {
                    if (response.success) {
                        self.hasChanges = false;
                        self.setStatus('saved', 'Salvo');
                        setTimeout(function() {
                            // Se o user fez outra alteração nesse meio tempo, ele já enfileirou
                            // outro save — deixa esse próximo cuidar do reload pra evitar duplo
                            // reload e perda de mudanças que ainda estão na fila.
                            if (!self.autoSaveTimer) {
                                location.reload(true);
                            } else {
                                self.setStatus('idle', '');
                            }
                        }, 600);
                    } else {
                        var msg = (response.data && response.data.message) ? response.data.message : 'Erro ao salvar';
                        self.setStatus('error', msg);
                    }
                },
                error: function() {
                    self.setStatus('error', 'Erro de conexão');
                }
            });
        },
        
        resetMenu: function() {
            var $btn = $('.menu-editor-reset');
            $btn.prop('disabled', true);
            
            $.ajax({
                url: wpatAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'wpat_reset_menu',
                    nonce: wpatAdmin.nonce
                },
                success: function(response) {
                    if (response.success) {
                        location.reload(true);
                    } else {
                        alert('Erro ao restaurar.');
                        $btn.prop('disabled', false);
                    }
                },
                error: function() {
                    alert('Erro ao restaurar.');
                    $btn.prop('disabled', false);
                }
            });
        },
        
        applySmartRename: function() {
            var $toggle = $('#smart_rename_enabled');

            $toggle.prop('disabled', true);

            $.ajax({
                url: wpatAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'wpat_apply_smart_rename',
                    nonce: wpatAdmin.nonce
                },
                success: function(response) {
                    if (response.success) {
                        WPAdminToolkit.showToast('Smart Renaming aplicado!');
                        setTimeout(function() {
                            location.reload(true);
                        }, 800);
                    } else {
                        alert(response.data?.message || 'Erro ao aplicar.');
                        $toggle.prop('checked', false).prop('disabled', false);
                    }
                },
                error: function() {
                    alert('Erro ao aplicar.');
                    $toggle.prop('checked', false).prop('disabled', false);
                }
            });
        },

        // Desliga Smart Renaming preservando customizações: zera só wpat_smart_rename_enabled,
        // mantém wpat_menu_editor (modo flat) intacto pra não perder ordem/rename/hide do usuário.
        disableSmartRename: function() {
            var $toggle = $('#smart_rename_enabled');

            $toggle.prop('disabled', true);

            $.ajax({
                url: wpatAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'wpat_toggle_smart_rename',
                    nonce: wpatAdmin.nonce,
                    enabled: 'false'
                },
                success: function(response) {
                    if (response.success) {
                        WPAdminToolkit.showToast('Smart Renaming desligado');
                        setTimeout(function() {
                            location.reload(true);
                        }, 600);
                    } else {
                        $toggle.prop('checked', true).prop('disabled', false);
                    }
                },
                error: function() {
                    $toggle.prop('checked', true).prop('disabled', false);
                }
            });
        }
    };
    
    $(document).ready(function() {
        WPAdminToolkit.init();
        MenuEditor.init();
    });
    
})(jQuery);
