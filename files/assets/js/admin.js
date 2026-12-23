/**
 * Unclutter Admin - Admin JavaScript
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

            // "Todos" acompanha as roles: desmarcar uma desmarca "Todos"; marcar a última
            // marca. Roda antes do save (o auto-save tem debounce), então o que vai para o
            // PHP é o estado sincronizado.
            this.bindAllRolesSync('#select_all_roles', 'input[name="admin_bar_roles[]"]');
            this.bindAllRolesSync('#select_all_nags_roles', 'input[name="hide_nags_roles[]"]');
        },

        // Checkbox "Todos" (master) x checkboxes de role (filhos): mantém o master igual a
        // "todos os filhos marcados". O master em si é tratado por quem chama.
        bindAllRolesSync: function(masterSelector, childSelector) {
            $(document).on('change', childSelector, function() {
                var $children = $(childSelector);
                $(masterSelector).prop('checked', $children.length > 0 && $children.filter(':checked').length === $children.length);
            });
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
            
            this.saveSettings(function(success, message) {
                if (success) {
                    WPAdminToolkit.showToast(isChecked ? WPAdminToolkit.str('activated', 'Turned on!') : WPAdminToolkit.str('deactivated', 'Turned off!'));
                    return;
                }
                // Não salvou (ex.: o servidor recusou uma config que trancaria o
                // usuário): volta o toggle para o estado gravado e mostra o motivo.
                $toggle.prop('checked', !isChecked);
                if (isChecked) {
                    $section.slideUp(200);
                } else {
                    $section.slideDown(200);
                }
                WPAdminToolkit.showToast(message || WPAdminToolkit.str('error', 'Error saving'), true);
            });
        },

        // Texto localizado (wpatAdmin.strings, Core) com fallback em inglês.
        str: function(key, fallback) {
            return (window.wpatAdmin && wpatAdmin.strings && wpatAdmin.strings[key]) || fallback;
        },
        
        autoSave: function(e) {
            var self = this;
            // Guarda cada checkbox mexido na janela do debounce com o estado de ANTES da
            // 1ª mudança: se o save for recusado (outra seção inválida), eles voltam a ele
            // em vez de mostrar algo que não foi gravado.
            this._autoSaveChanged = this._autoSaveChanged || [];
            if (e && e.currentTarget && $(e.currentTarget).is(':checkbox')) {
                var el = e.currentTarget;
                var known = $.grep(this._autoSaveChanged, function(c) { return c.el === el; });
                if (!known.length) {
                    this._autoSaveChanged.push({ el: el, orig: !el.checked });
                }
            }
            // Debounce: mudanças rápidas em sequência (marcar 3 checkboxes) coalescem
            // num único save. Sem isto, o módulo admin_panel recarregava a página no
            // 1º save e as mudanças seguintes eram perdidas (o reload matava a fila).
            clearTimeout(this._autoSaveTimer);
            this._autoSaveTimer = setTimeout(function() {
                var changed = self._autoSaveChanged || [];
                self._autoSaveChanged = [];
                self.saveSettings(function(success, message) {
                    if (success) {
                        var module = $('#wpat-form').data('module');
                        if (module === 'admin_panel') {
                            location.reload(true);
                        } else {
                            self.showToast(self.str('saved', 'Saved!'));
                        }
                    } else {
                        $.each(changed, function(i, c) {
                            c.el.checked = c.orig;
                        });
                        self.showToast(message || self.str('error', 'Error saving'), true);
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

            $btn.removeClass('has-changes').addClass('saving').text(self.str('saving', 'Saving...'));

            this.saveSettings(function(success, message) {
                if (success) {
                    self.initialValues[sectionKey] = self.getSectionValues(sectionSelector);

                    $btn.removeClass('saving').text(self.str('save', 'Save'));
                    $status.text('✓ ' + self.str('saved', 'Saved!')).removeClass('is-error').addClass('show');

                    setTimeout(function() {
                        $status.removeClass('show');
                    }, 2500);
                } else {
                    $btn.removeClass('saving').addClass('has-changes').text(self.str('save', 'Save'));
                    // Mensagem do servidor (ex.: config recusada) fica mais tempo: é para ler.
                    $status.text(message || self.str('error', 'Error saving')).addClass('show is-error');

                    setTimeout(function() {
                        $status.removeClass('show');
                    }, message ? 8000 : 2500);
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
                // O callback recebe (success, message): a mensagem do servidor deixa a
                // tela explicar por que um save foi recusado em vez de "Erro ao salvar".
                success: function(response) {
                    WPAdminToolkit.saving = false;
                    callback(!!(response && response.success), response && response.data ? response.data.message : '');
                    WPAdminToolkit.drainPendingSave();
                },
                error: function(xhr) {
                    var r = xhr && xhr.responseJSON;
                    WPAdminToolkit.saving = false;
                    callback(false, r && r.data ? r.data.message : '');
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
        
        showToast: function(message, isError) {
            var $toast = $('#wpat-toast');
            
            if (!$toast.length) {
                $toast = $('<div id="wpat-toast"></div>').appendTo('body');
            }
            
            $toast.text(message).toggleClass('is-error', !!isError).addClass('show');
            
            clearTimeout(this._toastTimer);
            // Erro fica mais tempo na tela: costuma ser uma frase para ler, não um "Salvo!".
            this._toastTimer = setTimeout(function() {
                $toast.removeClass('show');
            }, isError ? 7000 : 2000);
        },
        
        collectFormData: function($form) {
            var settings = {};
            
            $form.find('input[type="checkbox"]').each(function() {
                var name = $(this).attr('name');
                // select_all_* ("Todos") vão como 0/1: o PHP grava "todas as roles,
                // inclusive as criadas depois" quando marcado.
                if (!name) return;
                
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

            // textarea/select com name (aba Imagens: padrões de exclusão, GIF animado).
            // As abas antigas não têm nenhum dentro do #wpat-form — nada muda para elas.
            $form.find('textarea, select').each(function() {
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
                // "Mostrar Todos" é intenção explícita de limpar a lista, mesmo que ela
                // ainda não tenha carregado: libera o servidor a gravar admin_bar_items vazio.
                $('#admin_bar_items_loaded').val('1');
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
                        // Sem lista não marcamos "carregado": o save preserva os itens salvos.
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
            var selectedItems = typeof wpatSelectedItems !== 'undefined' ? wpatSelectedItems : [];
            var seen = {};
            var $list = $();

            var makeItem = function(id, label, checked) {
                // Montado via jQuery (text/val), não por concatenação: id e título vêm
                // da admin bar de terceiros.
                var $label = $('<label class="wpat-checkbox"></label>');
                $('<input type="checkbox" name="admin_bar_items[]">').val(id).prop('checked', checked).appendTo($label);
                $('<span class="wpat-checkbox-mark"></span>').appendTo($label);
                $('<span class="wpat-checkbox-label"></span>').text(label).appendTo($label);
                return $label;
            };

            $.each(items || {}, function(id, item) {
                seen[id] = true;
                $list = $list.add(makeItem(id, (item && item.title) || id, selectedItems.indexOf(id) !== -1));
            });

            // Ids salvos que não estão no snapshot (item só do front-end, plugin que
            // some em algumas telas, cache expirado) entram marcados com o id como
            // rótulo — senão o próximo save os apagaria sem o usuário ver.
            $.each(selectedItems, function(_, id) {
                if (!seen[id]) {
                    seen[id] = true;
                    $list = $list.add(makeItem(id, id, true));
                }
            });

            if ($list.length) {
                $container.empty().append($list);
            } else {
                $container.html('<p style="color:#888;font-size:13px;">' + wpatAdmin.strings.noItemsFound + '</p>');
            }
            // A partir daqui o form reflete a lista real: o save pode regravar admin_bar_items.
            $('#admin_bar_items_loaded').val('1');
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
        // O save NUNCA recarrega a página (decisão do owner, Sessão 26): o reload com
        // modal aberto fechava o modal e perdia o texto digitado, e a rolagem voltava ao
        // topo a cada arraste. O sidebar só muda no próximo carregamento — o botão
        // "Atualizar menu lateral" aparece depois do primeiro save.
        autoSaveTimer: null,
        autoSaveDelay: 2000,
        saveRequest: null,      // jqXHR do save em andamento
        saveAgain: false,       // houve mudança durante o save → salvar de novo ao terminar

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
                // Grava antes o que estiver pendente: depois da troca o save iria para a
                // option do outro modo.
                self.flushSave().always(function() {
                    if (isEnabled) {
                        self.applySmartRename();
                    } else {
                        self.disableSmartRename();
                    }
                });
            });
            
            // Novo Grupo
            $(document).on('click', '#add-new-group', function() {
                self.resetNewGroupForm();
                self.openModal('modal-new-group');
            });
            
            $(document).on('click', '#confirm-new-group', function() {
                self.createNewGroup();
            });
            
            // Novo Item
            $(document).on('click', '#add-new-item', function() {
                self.populateAdminPages();
                self.resetNewItemForm();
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
                if (confirm(WPAdminToolkit.str('confirmRemoveItem', 'Remove this item?'))) {
                    $(this).closest('.menu-item').remove();
                    self.markChanged();
                }
            });
            
            $(document).on('click', '.btn-remove-group', function(e) {
                e.stopPropagation();
                if (confirm(WPAdminToolkit.str('confirmRemoveGroup', 'Remove this group? Its items will be moved to "Ungrouped Items".'))) {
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
            
            // Modais: cada um fecha SÓ a si mesmo. O seletor de ícone abre por cima de
            // "Novo Link" / "Novo Grupo" / "Editar Item"; fechar todos aqui fazia o modal
            // de baixo sumir junto ao escolher, cancelar ou fechar o ícone (B1).
            $(document).on('click', '.modal-close, .modal-cancel', function() {
                self.closeModal($(this).closest('.menu-editor-modal').attr('id'));
            });
            
            $(document).on('click', '.menu-editor-modal', function(e) {
                if ($(e.target).hasClass('menu-editor-modal')) {
                    self.closeModal(e.target.id);
                }
            });

            // Esc fecha só o modal de cima (o último aberto no DOM = o seletor de ícone).
            $(document).on('keydown', function(e) {
                if (e.key !== 'Escape') return;
                var $open = $('.menu-editor-modal:visible');
                if ($open.length) {
                    self.closeModal($open.last().attr('id'));
                }
            });

            // Recarregar para ver o menu lateral com as alterações salvas.
            $(document).on('click', '#menu-editor-refresh-sidebar', function() {
                var $btn = $(this).prop('disabled', true);
                self.flushSave().always(function() {
                    location.reload();
                });
                setTimeout(function() { $btn.prop('disabled', false); }, 5000);
            });

            // Saindo da página com um save agendado: envia na hora (sendBeacon sobrevive
            // ao unload). Sem reload automático, sair logo depois de mexer é o caso comum.
            $(window).on('pagehide', function() {
                if (!self.autoSaveTimer) return;
                clearTimeout(self.autoSaveTimer);
                self.autoSaveTimer = null;
                if (navigator.sendBeacon) {
                    var fd = new FormData();
                    fd.append('action', 'wpat_save_menu');
                    fd.append('nonce', wpatAdmin.nonce);
                    fd.append('menu_data', JSON.stringify(self.collectData()));
                    navigator.sendBeacon(wpatAdmin.ajaxUrl, fd);
                }
            });
            
            // Restaurar
            $(document).on('click', '.menu-editor-reset', function() {
                if (confirm(WPAdminToolkit.str('confirmReset', 'Restore the default menu? All customizations will be lost.'))) {
                    self.resetMenu();
                }
            });

            // Detectar mudanças em roles → auto-save
            $(document).on('change', 'input[name="menu_apply_roles[]"]', function() {
                self.markChanged();
            });
            // "Todos" do Aplicar Para: marca/desmarca todas; o save grava [] (= todos,
            // inclusive tipos de usuário criados depois).
            $(document).on('change', '#menu_apply_roles_all', function() {
                $('input[name="menu_apply_roles[]"]').prop('checked', this.checked);
                self.markChanged();
            });
            WPAdminToolkit.bindAllRolesSync('#menu_apply_roles_all', 'input[name="menu_apply_roles[]"]');

            // "Todos" do modal de ocultar por role.
            $(document).on('change', '#hide_roles_all', function() {
                $('#hide-roles-list input[type="checkbox"]').prop('checked', this.checked);
            });
            WPAdminToolkit.bindAllRolesSync('#hide_roles_all', '#hide-roles-list input[type="checkbox"]');

            // Toggle A-Z por grupo (Smart Renaming ON)
            $(document).on('click', '.btn-sort-alpha', function(e) {
                e.stopPropagation();
                var $btn = $(this);
                var $group = $btn.closest('.menu-group');
                var newState = !$btn.hasClass('is-active');
                $btn.toggleClass('is-active', newState);
                $btn.attr('title', newState ? WPAdminToolkit.str('cancelSort', 'Cancel A-Z sorting') : WPAdminToolkit.str('sort', 'Sort items A-Z'));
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
            this.setStatus('pending', WPAdminToolkit.str('menuPending', 'Waiting…'));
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
                        // Mapa PHP vazio chega como [] no JSON. Normaliza pra objeto: chaves
                        // string num array JS somem no JSON.stringify.
                        var asMap = function(v) { return (v && typeof v === 'object' && !Array.isArray(v)) ? v : {}; };
                        self.hiddenItems = asMap(self.options.hidden_items);
                        self.renamedItems = asMap(self.options.renamed_items);
                        self.iconChanges = asMap(self.options.icon_changes);

                        // Indexa hidden_roles por groupId. A AUSÊNCIA da chave significa
                        // grupo visível pra todos; chave presente com array vazio = oculto
                        // pra todos; com roles = oculto só pra elas (contrato de hidden_items).
                        // Espelha should_hide_group no PHP: só array conta como "ocultar"
                        // (null/escalar = visível). Array PHP com chaves não sequenciais
                        // chega como objeto no JSON — vira lista de valores; tratar como []
                        // inverteria o sentido (ocultaria pra todos).
                        self.hiddenGroups = {};
                        $.each(self.groups, function(_, g) {
                            if (!g || !Object.prototype.hasOwnProperty.call(g, 'hidden_roles')) return;
                            var hr = g.hidden_roles;
                            if (Array.isArray(hr)) {
                                self.hiddenGroups[g.id] = hr;
                            } else if (hr && typeof hr === 'object') {
                                self.hiddenGroups[g.id] = Object.keys(hr).map(function(k) { return hr[k]; });
                            }
                        });
                        
                        self.renderEditor();
                    } else {
                        $('#menu-editor-container').html(
                            '<p style="color:#888;padding:20px;">' + 
                            (response.data?.message || WPAdminToolkit.str('menuLoadError', 'Could not load the menu.')) + 
                            '</p>'
                        );
                    }
                },
                error: function() {
                    $('#menu-editor-container').html(
                        '<p style="color:#888;padding:20px;">' + WPAdminToolkit.str('menuLoadError', 'Could not load the menu.') + '</p>'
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

            // Itens de grupo colapsado no sidebar (admin-menu-groups.js) estão com
            // display:none pela NOSSA classe .collapsed — não por CSS de plugin. Sem tirar
            // a classe antes de medir, eles entravam como "escondidos", sumiam do editor e
            // o próximo auto-save os removia de groups[].items. A classe volta no mesmo
            // tick (sem repaint entre remover e recolocar → sem flicker).
            var $collapsed = $('#adminmenu > li.menu-group-item.collapsed').removeClass('collapsed');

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

            $collapsed.addClass('collapsed');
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

            // Custom items podem aparecer em groups[].items (modo grouped) e em menu_order
            // (modo flat) pelo id, na posição em que o usuário os colocou. Os que já foram
            // renderizados ali não entram de novo no loop de custom items do fim.
            // Object.create(null): sem protótipo, um slug real como "constructor" não é
            // confundido com custom item.
            var customById = Object.create(null);
            var renderedCustom = Object.create(null);
            $.each(this.customItems, function(_, ci) {
                if (ci && ci.id) customById[ci.id] = ci;
            });
            function renderCustomAt(id, $list) {
                if (!customById[id] || renderedCustom[id]) return;
                $list.append(self.createCustomItemElement(customById[id]));
                renderedCustom[id] = true;
            }

            $groupsContainer.empty();
            $ungrouped.empty();

            $editorContent.attr('data-mode', this.isSmartMode ? 'grouped' : 'flat');

            if (this.isSmartMode) {
                // MODO GROUPED: renderiza grupos com seus itens + ungrouped no final.
                // Refs do grupo que o editor não mostra (item escondido por CSS de plugin,
                // plugin desativado agora): o collectData os devolve ao grupo. Sem isso,
                // qualquer save os tirava do grupo e eles iam parar em OUTROS.
                self.unrenderedRefs = {};
                if (this.groups.length > 0) {
                    $.each(this.groups, function(i, group) {
                        var $group = self.createGroupElement(group);
                        var $items = $group.find('.menu-group-items');
                        var keepRefs = [];

                        $.each(group.items || [], function(j, slug) {
                            if (customById[slug]) {
                                renderCustomAt(slug, $items);
                                return;
                            }
                            var item = domHidden.indexOf(slug) === -1 ? self.findMenuItem(slug) : null;
                            if (item) {
                                $items.append(self.createItemElement(item));
                                usedSlugs.push(slug);
                            } else if (slug && !/^(custom|link|label|separator)_\d+$/.test(String(slug))) {
                                // Itens próprios do editor sem definição foram excluídos:
                                // não há o que devolver ao grupo.
                                keepRefs.push(String(slug));
                                usedSlugs.push(slug);
                            }
                        });
                        self.unrenderedRefs[String(group.id)] = keepRefs;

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

                // Separators nativos não são itens do editor: o PHP os reinsere logo depois
                // do item que os precedia (apply_flat_order). Marca esse item para mostrar
                // a linha do separador abaixo dele.
                var prevSlug = null;
                $.each(this.menuData, function(_, item) {
                    if (item.type === 'separator') {
                        if (prevSlug) {
                            var anchor = self.findMenuItem(prevSlug);
                            if (anchor) anchor.separator_after = true;
                            prevSlug = null;
                        }
                        return;
                    }
                    if (domHidden.indexOf(item.slug) !== -1) return;
                    prevSlug = item.slug;
                });
                $.each(this.menuData, function(_, item) {
                    if (item.type === 'separator') return;
                    if (domHidden.indexOf(item.slug) !== -1) return;
                    byslug[item.slug] = item;
                });

                savedOrder.forEach(function (slug) {
                    if (customById[slug]) {
                        renderCustomAt(slug, $ungrouped);
                        return;
                    }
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

            // Custom Items (adicionados via "Novo Link") que ainda não foram posicionados acima.
            // Dados antigos (id fora de groups[].items / menu_order) mantêm o comportamento
            // anterior: fim do grupo de custom_items[].group, ou fim da lista.
            $.each(this.customItems, function(i, item) {
                if (!item || renderedCustom[item.id]) return;
                var $item = self.createCustomItemElement(item);
                renderedCustom[item.id] = true;

                var $targetGroup = (self.isSmartMode && item.group)
                    ? $groupsContainer.children('.menu-group').filter(function() {
                        return $(this).attr('data-group-id') === String(item.group);
                    })
                    : $();
                if ($targetGroup.length) {
                    $targetGroup.first().find('.menu-group-items').append($item);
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
            html += '<button type="button" class="btn-sort-alpha' + (sortActive ? ' is-active' : '') + '" title="' + (sortActive ? WPAdminToolkit.str('cancelSort', 'Cancel A-Z sorting') : WPAdminToolkit.str('sort', 'Sort items A-Z')) + '"><span class="dashicons dashicons-sort"></span><span class="btn-sort-alpha-label">A-Z</span></button>';
            html += '<button type="button" class="btn-hide-group" title="' + WPAdminToolkit.str('hideGroup', 'Hide group') + '"><span class="dashicons ' + (groupIsHidden ? 'dashicons-hidden' : 'dashicons-visibility') + '"></span></button>';
            html += '<button type="button" class="btn-edit-group" title="' + WPAdminToolkit.str('edit', 'Edit') + '"><span class="dashicons dashicons-edit"></span></button>';
            html += '<button type="button" class="btn-remove-group" title="' + WPAdminToolkit.str('remove', 'Remove') + '"><span class="dashicons dashicons-trash"></span></button>';
            html += '</span>';
            html += '</div>';
            html += '<ul class="menu-group-items menu-items-sortable" data-empty="' + WPAdminToolkit.str('emptyGroup', 'Drag items here') + '"></ul>';
            html += '</div>';
            
            return $(html);
        },
        
        createItemElement: function(item) {
            var slug = item.slug || item.id;
            var title = this.renamedItems[slug] || item.custom_title || item.title;
            var icon = this.iconChanges[slug] || item.custom_icon || item.icon || 'dashicons-admin-generic';
            var isHidden = this.hiddenItems[slug] !== undefined;
            var isSeparator = item.type === 'separator';
            
            var sepAfter = !!item.separator_after;
            var html = '<li class="menu-item' + (isHidden ? ' is-hidden' : '') + (isSeparator ? ' is-separator' : '') + (sepAfter ? ' has-separator-after' : '') + '" data-slug="' + slug + '"' + (sepAfter ? ' title="' + WPAdminToolkit.str('separatorAfter', 'Followed by a separator in the admin menu (it moves with the item)') + '"' : '') + '>';
            html += '<div class="menu-item-bar">';
            html += '<span class="menu-item-handle"><span class="dashicons dashicons-move"></span></span>';

            if (isSeparator) {
                html += '<span class="menu-item-title separator-title">Separator</span>';
            } else {
                // Ícone
                if (icon.indexOf('dashicons') === 0) {
                    html += '<span class="menu-item-icon"><span class="dashicons ' + icon + '"></span></span>';
                } else if (icon.indexOf('data:image/svg+xml') === 0) {
                    // SVG de plugin (ex.: WP Mail Logging) costuma vir com fill branco: como
                    // <img> sumia no fundo branco. Vira máscara pintada com a cor dos
                    // dashicons (o sidebar faz o mesmo com o wp.svgPainter). A URL entra
                    // pelo .css() abaixo, não no HTML, por causa das aspas do data URI.
                    html += '<span class="menu-item-icon"><span class="menu-item-icon-svg"></span></span>';
                } else if (icon.indexOf('data:') === 0 || icon.indexOf('http') === 0) {
                    html += '<span class="menu-item-icon"><img src="' + icon + '" alt=""></span>';
                } else {
                    html += '<span class="menu-item-icon"><span class="dashicons dashicons-admin-generic"></span></span>';
                }

                html += '<span class="menu-item-title">' + title + '</span>';

                // Badge atual do item (pedidos, comentários, atualizações). Fica fora do
                // título: renomear não mexe nele, e o PHP o mantém no sidebar.
                if (item.badge && item.badge !== '0') {
                    html += '<span class="menu-item-badge" title="' + WPAdminToolkit.str('badge', 'Current counter of the item in the admin menu') + '">' + item.badge + '</span>';
                }

                if (item.submenu && item.submenu.length > 0) {
                    var n = item.submenu.length;
                    html += '<span class="menu-item-count" title="' + WPAdminToolkit.str('subitems', 'Submenu items') + '">' + n + ' ' + (n === 1 ? WPAdminToolkit.str('subitemOne', 'subitem') : WPAdminToolkit.str('subitemMany', 'subitems')) + '</span>';
                }
            }

            html += '<span class="menu-item-actions">';
            if (!isSeparator) {
                html += '<button type="button" class="btn-edit-item" title="' + WPAdminToolkit.str('edit', 'Edit') + '"><span class="dashicons dashicons-edit"></span></button>';
                html += '<button type="button" class="btn-hide-item" title="' + WPAdminToolkit.str('hide', 'Hide') + '"><span class="dashicons ' + (isHidden ? 'dashicons-hidden' : 'dashicons-visibility') + '"></span></button>';
            }
            html += '<button type="button" class="btn-remove-item" title="' + WPAdminToolkit.str('remove', 'Remove') + '"><span class="dashicons dashicons-trash"></span></button>';
            html += '</span>';
            html += '</div>';
            html += '</li>';
            
            var $li = $(html);
            if (!isSeparator && icon.indexOf('data:image/svg+xml') === 0) {
                var mask = 'url("' + icon.replace(/["\\]/g, '\\$&') + '")';
                $li.find('.menu-item-icon-svg').css({ '-webkit-mask-image': mask, 'mask-image': mask });
            }
            return $li;
        },
        
        // <li> de um custom item (data-slug = id custom_<ts>, o mesmo valor salvo em
        // groups[].items / menu_order).
        createCustomItemElement: function(ci) {
            var $item = this.createItemElement({
                type: 'custom',
                slug: ci.id,
                title: ci.title,
                icon: ci.icon,
                url: ci.url,
                submenu: []
            });
            $item.addClass('custom-item');
            return $item;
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
            $('#' + modalId).stop(true, true).fadeIn(200);
        },

        closeModal: function(modalId) {
            if (!modalId) return;
            $('#' + modalId).stop(true, true).fadeOut(200);
        },

        // "Novo Link" / "Novo Grupo" sempre abrem no padrão: cancelar ou fechar não
        // limpava, e o rascunho anterior (título, ícone, destino) voltava ao reabrir.
        // Limpar na ABERTURA cobre Cancelar, ×, overlay e Esc de uma vez.
        // ("Editar Item" e "Ocultar" já se preenchem a partir do item ao abrir.)
        setIconPicker: function(modalId, inputId, icon) {
            $('#' + inputId).val(icon);
            $('#' + modalId + ' .icon-picker-trigger .dashicons').attr('class', 'dashicons ' + icon);
            $('#' + modalId + ' .icon-name').text(icon);
        },

        resetNewItemForm: function() {
            $('#new-item-title').val('');
            $('#new-item-target').val('');
            $('#new-item-url').val('');
            $('#field-custom-url').hide();
            this.setIconPicker('modal-new-item', 'new-item-icon', 'dashicons-admin-links');
        },

        resetNewGroupForm: function() {
            $('#new-group-name').val('');
            this.setIconPicker('modal-new-group', 'new-group-icon', 'dashicons-admin-generic');
        },
        
        createNewGroup: function() {
            var name = $('#new-group-name').val().trim();
            var icon = $('#new-group-icon').val();
            
            if (!name) {
                alert(WPAdminToolkit.str('needGroupName', 'Enter a name for the group.'));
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
            this.closeModal('modal-new-group');
            
            this.resetNewGroupForm();
        },
        
        createNewItem: function() {
            var title = $('#new-item-title').val().trim();
            var target = $('#new-item-target').val();
            var icon = $('#new-item-icon').val();
            var url = '';
            
            if (!title) {
                alert(WPAdminToolkit.str('needTitle', 'Enter a title.'));
                return;
            }
            
            if (!target) {
                alert(WPAdminToolkit.str('needTarget', 'Select a destination.'));
                return;
            }
            
            if (target === 'custom') {
                url = $('#new-item-url').val().trim();
                if (!url) {
                    alert(WPAdminToolkit.str('needUrl', 'Enter a custom URL.'));
                    return;
                }
            } else {
                url = target;
            }
            
            var itemId = 'custom_' + Date.now();
            var customItem = {
                id: itemId,
                type: 'custom',
                title: title,
                icon: icon,
                url: url,
                group: ''
            };

            // Adicionar aos customItems
            this.customItems.push(customItem);

            var $item = this.createCustomItemElement(customItem);

            // Adicionar ao primeiro grupo ou não agrupados (a posição exata é salva pelo
            // collectData a partir do DOM — arrastar depois pro meio do grupo persiste).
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
            this.closeModal('modal-new-item');
            this.updateUngroupedVisibility();
            
            this.resetNewItemForm();
        },
        
        populateAdminPages: function() {
            var $optgroup = $('#admin-pages-optgroup');
            $optgroup.empty();
            
            // Páginas core do admin
            var corePages = [
                { slug: 'index.php', title: WPAdminToolkit.str('dashboard', 'Dashboard') },
                { slug: 'edit.php', title: WPAdminToolkit.str('posts', 'Posts') },
                { slug: 'edit.php?post_type=page', title: WPAdminToolkit.str('pages', 'Pages') },
                { slug: 'upload.php', title: WPAdminToolkit.str('media', 'Media') },
                { slug: 'edit-comments.php', title: WPAdminToolkit.str('comments', 'Comments') },
                { slug: 'themes.php', title: WPAdminToolkit.str('appearance', 'Appearance') },
                { slug: 'plugins.php', title: WPAdminToolkit.str('plugins', 'Plugins') },
                { slug: 'users.php', title: WPAdminToolkit.str('users', 'Users') },
                { slug: 'tools.php', title: WPAdminToolkit.str('tools', 'Tools') },
                { slug: 'options-general.php', title: WPAdminToolkit.str('settings', 'Settings') }
            ];
            
            // Adicionar páginas core
            $optgroup.append('<option disabled>── ' + WPAdminToolkit.str('corePages', 'Core Pages') + ' ──</option>');
            $.each(corePages, function(i, page) {
                $optgroup.append('<option value="' + page.slug + '">' + page.title + '</option>');
            });
            
            // URL de verdade do item, como o WP monta o href: slug com .php é o próprio
            // arquivo; slug de página (add_menu_page) vira admin.php?page=…, ou
            // pai.php?page=… quando o pai é um arquivo. O slug cru ("woocommerce") passava
            // pelo esc_url_raw do save como "http://woocommerce".
            function pageUrl(slug, parent) {
                slug = String(slug || '');
                if (slug.indexOf('.php') !== -1 || /^https?:/.test(slug)) return slug;
                if (parent && String(parent).indexOf('.php') !== -1) {
                    return parent + (parent.indexOf('?') === -1 ? '?' : '&') + 'page=' + slug;
                }
                return 'admin.php?page=' + slug;
            }
            function opt(value, label) {
                return $('<option>', { value: value, text: label });
            }

            // Adicionar itens do menu capturado
            $optgroup.append('<option disabled>── ' + WPAdminToolkit.str('currentMenu', 'From the Current Menu') + ' ──</option>');
            $.each(this.menuData, function(i, item) {
                if (item.type === 'separator') return;
                
                // Item principal
                $optgroup.append(opt(pageUrl(item.slug), item.title));
                
                // Subitens
                if (item.submenu && item.submenu.length > 0) {
                    $.each(item.submenu, function(j, sub) {
                        $optgroup.append(opt(pageUrl(sub.slug, item.slug), '  └ ' + sub.title));
                    });
                }
            });
        },
        
        enableInlineEdit: function($title) {
            var currentText = $title.text();
            var $item = $title.closest('.menu-item');
            var slug = String($item.attr('data-slug'));
            
            // Construção via objeto (não interpolação em string HTML): um título
            // renomeado com aspas (ex.: " onfocus="...) quebraria o atributo e
            // executaria JS ao focar. Relevante em multisite, onde admins não têm
            // unfiltered_html.
            var $input = $('<input>', { type: 'text', 'class': 'inline-edit-input', value: currentText });
            $title.hide().after($input);
            $input.focus().select();
            
            var self = this;
            var done = false;

            // keydown (keypress não dispara para Esc). "done" evita que o blur causado
            // por remover o input salve depois de um Esc.
            $input.on('blur keydown', function(e) {
                if (done) return;
                if (e.type === 'keydown' && e.key === 'Escape') {
                    done = true;
                    $input.remove();
                    $title.show();
                    return;
                }
                if (e.type === 'blur' || e.key === 'Enter') {
                    done = true;
                    var newText = $input.val().trim();
                    if (newText && newText !== currentText) {
                        $title.text(newText);
                        self.setItemTitle(slug, newText);
                        self.markChanged();
                        $item.addClass('has-unsaved-changes');
                    }
                    $input.remove();
                    $title.show();
                }
            });
        },

        // Título/ícone de um item. Custom item: muda o próprio objeto em customItems (é o
        // que o PHP usa pra montar o link). Item do WP: renamed_items / icon_changes, e só
        // quando difere do original — voltar ao nome/ícone original remove a chave (antes
        // editar só o título gravava também o ícone atual em icon_changes).
        setItemTitle: function(slug, title) {
            var ci = this.getCustomItemRef(slug);
            if (ci) {
                ci.title = title;
                delete this.renamedItems[slug];
                return;
            }
            var original = this.findMenuItem(slug);
            if (original && title === original.title) {
                delete this.renamedItems[slug];
            } else {
                this.renamedItems[slug] = title;
            }
        },

        setItemIcon: function(slug, icon) {
            var ci = this.getCustomItemRef(slug);
            if (ci) {
                ci.icon = icon;
                delete this.iconChanges[slug];
                return;
            }
            var original = this.findMenuItem(slug);
            if (original && icon === (original.icon || '')) {
                delete this.iconChanges[slug];
            } else {
                this.iconChanges[slug] = icon;
            }
        },

        // Referência (não cópia) do custom item com esse id, ou null.
        getCustomItemRef: function(id) {
            for (var i = 0; i < this.customItems.length; i++) {
                if (this.customItems[i] && this.customItems[i].id === id) return this.customItems[i];
            }
            return null;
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
            var slug = String($item.attr('data-slug'));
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
            
            var $item = $('.menu-item').filter(function() { return $(this).attr('data-slug') === slug; });
            
            if (title) {
                $item.find('.menu-item-title').text(title);
                this.setItemTitle(slug, title);
            }
            
            if (icon) {
                // Ícone em imagem/SVG (data:, http) é trocado por um dashicon no editor.
                $item.find('.menu-item-icon').html('<span class="dashicons ' + icon + '"></span>');
                this.setItemIcon(slug, icon);
            }
            
            this.markChanged();
            this.closeModal('modal-edit-item');
        },
        
        // ---------------------------------------------------------------------
        // Modal "Ocultar para Roles" (itens e grupos) — contrato do PHP:
        //   chave ausente      → visível pra todos
        //   []                 → oculto pra TODAS as roles (inclusive roles criadas depois;
        //                        é o que o auto-hide de Comentários do Utilities grava)
        //   [roles...]         → oculto só pra essas roles
        // No modal: [] abre com TODAS marcadas; aplicar com todas marcadas grava [];
        // nenhuma marcada = volta a exibir (remove a chave); subconjunto = esse array.
        // Antes um item com [] abria sem nada marcado (parecia visível) e "Aplicar"
        // sem mexer em nada o desocultava.
        // ---------------------------------------------------------------------

        // Marca os checkboxes do modal a partir do valor salvo (undefined = chave ausente).
        fillHideRolesModal: function(roles) {
            var $boxes = $('#hide-roles-list input[type="checkbox"]');
            // Lista PHP com chaves não sequenciais chega como objeto no JSON.
            if (roles && typeof roles === 'object' && !Array.isArray(roles)) {
                roles = Object.keys(roles).map(function(k) { return roles[k]; });
            }
            if (Array.isArray(roles) && roles.length === 0) {
                $boxes.prop('checked', true);
                $('#hide_roles_all').prop('checked', true);
                return;
            }
            $boxes.prop('checked', false);
            $.each(Array.isArray(roles) ? roles : [], function(i, role) {
                $boxes.filter(function() { return this.value === String(role); }).prop('checked', true);
            });
            $('#hide_roles_all').prop('checked', $boxes.length > 0 && $boxes.filter(':checked').length === $boxes.length);
        },

        // Lê o modal: null = nenhuma marcada (exibir); [] = todas; [roles] = subconjunto.
        readHideRolesModal: function() {
            var $boxes = $('#hide-roles-list input[type="checkbox"]');
            if ($('#hide_roles_all').is(':checked')) return [];
            var roles = $boxes.filter(':checked').map(function() { return this.value; }).get();
            if (roles.length === 0) return null;
            if (roles.length === $boxes.length) return [];
            return roles;
        },

        openHideRolesModal: function($item) {
            var slug = $item.data('slug');
            var roles = Object.prototype.hasOwnProperty.call(this.hiddenItems, slug) ? this.hiddenItems[slug] : undefined;

            // Garante que o modal sabe que é um ITEM (limpa o input de grupo).
            $('#hide-roles-item-slug').val(slug);
            $('#hide-roles-group-id').val('');
            $('#hide-roles-description').text(WPAdminToolkit.str('hideItemFrom', 'Select the user roles that will NOT see this item:'));

            this.fillHideRolesModal(roles);
            this.openModal('modal-hide-roles');
        },

        saveHideRoles: function() {
            var slug = $('#hide-roles-item-slug').val();
            var roles = this.readHideRolesModal();

            // attr (não .data): .data() converte strings numéricas e o seletor por atributo
            // quebraria com aspas no slug.
            var $item = $('.menu-item').filter(function() { return $(this).attr('data-slug') === slug; });

            if (roles !== null) {
                this.hiddenItems[slug] = roles;
                $item.addClass('is-hidden');
                $item.find('.btn-hide-item .dashicons').removeClass('dashicons-visibility').addClass('dashicons-hidden');
            } else {
                delete this.hiddenItems[slug];
                $item.removeClass('is-hidden');
                $item.find('.btn-hide-item .dashicons').removeClass('dashicons-hidden').addClass('dashicons-visibility');
            }

            this.markChanged();
            this.closeModal('modal-hide-roles');
        },

        openHideGroupRolesModal: function($group) {
            var groupId = $group.data('group-id');
            var hidden = this.hiddenGroups || {};
            var roles = Object.prototype.hasOwnProperty.call(hidden, groupId) ? hidden[groupId] : undefined;

            // Garante que o modal sabe que é um GRUPO (limpa o input de item).
            $('#hide-roles-item-slug').val('');
            $('#hide-roles-group-id').val(groupId);
            $('#hide-roles-description').text(WPAdminToolkit.str('hideGroupFrom', 'Select the user roles that will NOT see this whole GROUP:'));

            this.fillHideRolesModal(roles);
            this.openModal('modal-hide-roles');
        },

        // Mesma regra do item, aplicada a groups[].hidden_roles (ver should_hide_group no PHP).
        saveHideGroupRoles: function() {
            var groupId = $('#hide-roles-group-id').val();
            if (!groupId) return;
            var roles = this.readHideRolesModal();

            var $group = $('.menu-group').filter(function() { return $(this).attr('data-group-id') === groupId; });
            this.hiddenGroups = this.hiddenGroups || {};

            if (roles !== null) {
                this.hiddenGroups[groupId] = roles;
                $group.addClass('is-hidden');
                $group.find('.btn-hide-group .dashicons').removeClass('dashicons-visibility').addClass('dashicons-hidden');
            } else {
                delete this.hiddenGroups[groupId];
                $group.removeClass('is-hidden');
                $group.find('.btn-hide-group .dashicons').removeClass('dashicons-hidden').addClass('dashicons-visibility');
            }

            this.markChanged();
            this.closeModal('modal-hide-roles');
        },
        
        selectIcon: function(icon) {
            var $target = $('#' + this.currentIconTarget);
            $target.val(icon);
            
            // Atualizar trigger visual
            var $trigger = $('[data-target="' + this.currentIconTarget + '"]');
            $trigger.find('.dashicons').attr('class', 'dashicons ' + icon);
            $trigger.find('.icon-name').text(icon);
            
            this.closeModal('modal-icon-picker');
        },
        
        collectData: function() {
            var self = this;
            var groups = [];
            var customItems = [];
            var menuOrder = [];

            // Custom item = o slug do <li> é o id de um item em self.customItems. Decidir por
            // pertencimento (e não pelo prefixo "custom_") evita descartar slug real de
            // plugin que comece com "custom_".
            function takeCustom(slug, groupId) {
                for (var i = 0; i < self.customItems.length; i++) {
                    if (self.customItems[i] && self.customItems[i].id === slug) {
                        var clone = $.extend({}, self.customItems[i]);
                        if (groupId !== undefined) clone.group = String(groupId);
                        return clone;
                    }
                }
                return null;
            }
            // Ids no formato gerado pelo editor (custom_<timestamp>, e os prefixos legados do
            // antigo botão "Separador"/labels) sem custom item correspondente = órfãos: não
            // vão pro option.
            function isOrphanEditorId(slug) {
                return /^(custom|link|label|separator)_\d+$/.test(slug);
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

                        // Custom items também entram em items[] pelo id, na posição do DOM —
                        // é o que permite ao PHP (apply_group_structure) colocá-los no meio
                        // do grupo e ao renderEditor reabri-los no mesmo lugar.
                        var ci = takeCustom(slug, groupId);
                        if (ci) {
                            customItems.push(ci);
                            items.push(slug);
                        } else if (!isOrphanEditorId(slug)) {
                            items.push(slug);
                        }
                    });

                    $.each((self.unrenderedRefs || {})[String(groupId)] || [], function(k, ref) {
                        if (items.indexOf(ref) === -1) items.push(ref);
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
                    var ci = takeCustom(slug, '');
                    if (ci) customItems.push(ci);
                });
            } else {
                // FLAT: ordem é a lista do #ungrouped-items-list. Custom items vão junto,
                // pelo id, na posição do DOM (renderEditor reabre no mesmo lugar).
                $('#ungrouped-items-list > .menu-item').each(function() {
                    var slug = String($(this).data('slug') || '');
                    if (!slug) return;
                    if ($(this).hasClass('is-separator')) return;

                    var ci = takeCustom(slug);
                    if (ci) {
                        customItems.push(ci);
                    } else if (isOrphanEditorId(slug)) {
                        return;
                    }
                    menuOrder.push(slug);
                });
            }

            // [] = todos os tipos de usuário, inclusive os criados depois ("Todos").
            var applyToRoles = [];
            if (!$('#menu_apply_roles_all').is(':checked')) {
                $('input[name="menu_apply_roles[]"]:checked').each(function() {
                    applyToRoles.push($(this).val());
                });
            }

            // Smart: itens de 1º nível que este editor carregou viram "conhecidos" no PHP
            // (o que ficou fora dos grupos foi escolha do usuário). Vem do que foi mostrado,
            // não do snapshot atual: outra aba pode ter recapturado o menu com um plugin novo.
            var knownItems = [];
            $.each(this.menuData || [], function(i, item) {
                if (item && item.type !== 'separator' && item.slug) knownItems.push(String(item.slug));
            });

            return {
                enabled: 1,
                groups: groups,
                known_items: knownItems,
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
        // Sem reload (B2): o editor já mostra o estado novo; o sidebar do WP é montado no
        // servidor e só reflete o save no próximo carregamento, que o usuário pede pelo
        // botão "Atualizar menu lateral". Um save por vez: mudança durante o save marca
        // saveAgain e salva de novo ao terminar (dois POSTs simultâneos podiam chegar fora
        // de ordem e o mais velho vencer). Devolve o jqXHR (flushSave encadeia nele).
        saveMenu: function() {
            var self = this;
            if (this.saveRequest) {
                this.saveAgain = true;
                return this.saveRequest;
            }
            var data = this.collectData();
            self.setStatus('saving', WPAdminToolkit.str('menuSaving', 'Saving…'));

            this.saveRequest = $.ajax({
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
                        $('.menu-item.has-unsaved-changes').removeClass('has-unsaved-changes');
                        if (!self.autoSaveTimer && !self.saveAgain) {
                            self.setStatus('saved', WPAdminToolkit.str('menuSaved', 'Saved'));
                        }
                        $('#menu-editor-refresh-sidebar').show();
                    } else {
                        var msg = (response.data && response.data.message) ? response.data.message : WPAdminToolkit.str('error', 'Error saving');
                        self.setStatus('error', msg);
                    }
                    self.afterSave();
                },
                error: function() {
                    self.setStatus('error', WPAdminToolkit.str('connectionError', 'Connection error'));
                    self.afterSave();
                }
            });
            return this.saveRequest;
        },

        // Fim de um save. Roda dentro do success/error — antes dos .then() de quem
        // encadeou (flushSave) —, então quem encadeia já enxerga o save seguinte em
        // this.saveRequest.
        afterSave: function() {
            this.saveRequest = null;
            if (this.saveAgain) {
                this.saveAgain = false;
                if (!this.autoSaveTimer) this.saveMenu();
            }
        },

        // Salva já o que estiver pendente (timer agendado ou save em andamento) e devolve
        // uma promise. Usado antes de recarregar ou de trocar o modo Smart, que muda a
        // option em que o save grava.
        flushSave: function() {
            if (this.autoSaveTimer) {
                clearTimeout(this.autoSaveTimer);
                this.autoSaveTimer = null;
                this.saveAgain = false;
                var save = this.saveMenu.bind(this);
                return this.saveRequest ? this.saveRequest.then(save, save) : this.saveMenu();
            }
            if (this.saveRequest) {
                var self = this;
                return this.saveRequest.then(function() {
                    return self.saveRequest; // o save seguinte (saveAgain), se houve
                });
            }
            return $.Deferred().resolve().promise();
        },
        
        resetMenu: function() {
            var $btn = $('.menu-editor-reset');
            $btn.prop('disabled', true);
            // O reset apaga tudo: um save agendado não pode chegar depois e regravar.
            if (this.autoSaveTimer) {
                clearTimeout(this.autoSaveTimer);
                this.autoSaveTimer = null;
            }
            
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
                        alert(WPAdminToolkit.str('resetError', 'Could not restore.'));
                        $btn.prop('disabled', false);
                    }
                },
                error: function() {
                    alert(WPAdminToolkit.str('resetError', 'Could not restore.'));
                    $btn.prop('disabled', false);
                }
            });
        },
        
        // Liga Smart Renaming. O PHP reusa os grupos já salvos em wpat_menu_editor_smart
        // (response.data.preserved = true) e só gera a estrutura padrão quando não há
        // nenhuma — pra regenerar do zero, "Restaurar" e religar.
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
                        WPAdminToolkit.showToast(
                            (response.data && response.data.message) ||
                            (response.data && response.data.preserved ? WPAdminToolkit.str('smartRestored', 'Smart Renaming turned back on with your groups.') : WPAdminToolkit.str('smartApplied', 'Smart Renaming applied!'))
                        );
                        setTimeout(function() {
                            location.reload(true);
                        }, 800);
                    } else {
                        alert(response.data?.message || WPAdminToolkit.str('smartError', 'Could not apply it.'));
                        $toggle.prop('checked', false).prop('disabled', false);
                    }
                },
                error: function() {
                    alert(WPAdminToolkit.str('smartError', 'Could not apply it.'));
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
                        WPAdminToolkit.showToast(WPAdminToolkit.str('smartOff', 'Smart Renaming turned off'));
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
