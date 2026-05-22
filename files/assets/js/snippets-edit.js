/**
 * WP Admin Toolkit — Snippets Editor
 *
 * CodeMirror inicializa via wp.codeEditor. Save explicito (sem auto-save).
 * Dirty flag dispara confirm em navegação/fechamento sem salvar.
 */
(function ($) {
    'use strict';

    if (typeof wpatSnippetsEdit === 'undefined') {
        return;
    }

    var $form = $('#wpat-snippet-form');
    if (!$form.length) {
        return;
    }

    var editor       = null;
    var $title       = $('#wpat-snippet-title');
    var $codeTA      = $('#wpat-snippet-code');
    var $description = $('#wpat-snippet-description');
    var $tags        = $('#wpat-snippet-tags');
    var $priority    = $('#wpat-snippet-priority');
    var $status      = $('.wpat-save-status');
    var $codeWrap    = $('.wpat-code-editor-wrap');

    var isDirty          = false;
    var originalSnapshot = '';

    function getCode() {
        return editor ? editor.getValue() : $codeTA.val();
    }

    function snapshot() {
        return JSON.stringify({
            title: $title.val() || '',
            code: getCode(),
            description: $description.val() || '',
            tags: $tags.val() || '',
            priority: $priority.val() || '',
            scope: $('input[name="scope"]:checked').val() || ''
        });
    }

    function markDirty() {
        isDirty = (snapshot() !== originalSnapshot);
    }

    function setStatus(state, text) {
        $status.removeClass('is-saving is-saved is-error');
        if (state) {
            $status.addClass('is-' + state);
        }
        $status.text(text || '');
    }

    function initCodeMirror() {
        if (typeof wp === 'undefined' || !wp.codeEditor || typeof wp.codeEditor.initialize !== 'function') {
            // Fallback: textarea simples já está renderizada.
            $codeWrap.addClass('fallback');
            $codeTA.on('input', markDirty);
            return;
        }

        try {
            var settings = wp.codeEditor.initialize($codeTA, {
                codemirror: {
                    mode: 'application/x-httpd-php',
                    lineNumbers: true,
                    indentUnit: 4,
                    tabSize: 4,
                    indentWithTabs: false,
                    lineWrapping: false,
                    matchBrackets: true,
                    autoCloseBrackets: true
                }
            });
            editor = settings.codemirror;
            editor.on('change', markDirty);
        } catch (e) {
            // Se algo falhou na init, mantém o textarea funcional.
            $codeWrap.addClass('fallback');
            $codeTA.on('input', markDirty);
        }
    }

    function collectPayload(activate) {
        return {
            action: 'wpat_save_snippet',
            nonce: wpatSnippetsEdit.nonce,
            id: parseInt($form.data('id'), 10) || 0,
            title: $title.val() || '',
            code: getCode(),
            description: $description.val() || '',
            scope: $('input[name="scope"]:checked').val() || 'everywhere',
            tags: $tags.val() || '',
            priority: parseInt($priority.val(), 10) || 10,
            activate: activate ? 1 : 0
        };
    }

    function save(activate) {
        setStatus('saving', wpatSnippetsEdit.strings.saving);

        $.post(wpatSnippetsEdit.ajaxUrl, collectPayload(activate))
            .done(function (resp) {
                if (resp && resp.success) {
                    setStatus('saved', wpatSnippetsEdit.strings.saved);
                    isDirty = false;

                    if (resp.data && resp.data.id) {
                        $form.data('id', resp.data.id);

                        // Se era novo e agora salvou, atualizar URL pra modo edit sem reload.
                        var isNewFlag = $form.data('is-new');
                        if (isNewFlag === 1 || isNewFlag === '1') {
                            var newUrl = window.location.pathname +
                                '?page=wp-admin-toolkit-snippet-edit&id=' + resp.data.id;
                            window.history.replaceState({}, '', newUrl);
                            $form.data('is-new', 0);
                        }
                    }

                    originalSnapshot = snapshot();
                    setTimeout(function () { setStatus('', ''); }, 2000);
                } else {
                    var msg = (resp && resp.data && resp.data.message)
                        ? resp.data.message
                        : wpatSnippetsEdit.strings.error;
                    setStatus('error', msg);
                }
            })
            .fail(function () {
                setStatus('error', wpatSnippetsEdit.strings.error);
            });
    }

    function deleteSnippet() {
        if (!window.confirm(wpatSnippetsEdit.strings.confirmDelete)) {
            return;
        }

        $.post(wpatSnippetsEdit.ajaxUrl, {
            action: 'wpat_delete_snippet',
            nonce: wpatSnippetsEdit.nonce,
            id: parseInt($form.data('id'), 10) || 0
        }).done(function (resp) {
            if (resp && resp.success) {
                isDirty = false;
                window.location.href = wpatSnippetsEdit.listUrl;
            } else {
                var msg = (resp && resp.data && resp.data.message)
                    ? resp.data.message
                    : wpatSnippetsEdit.strings.error;
                setStatus('error', msg);
            }
        }).fail(function () {
            setStatus('error', wpatSnippetsEdit.strings.error);
        });
    }

    // Event bindings
    $('#wpat-snippet-save').on('click', function () { save(false); });
    $('#wpat-snippet-save-activate').on('click', function () { save(true); });
    $('#wpat-snippet-delete').on('click', deleteSnippet);

    $title.on('input', markDirty);
    $description.on('input', markDirty);
    $tags.on('input', markDirty);
    $priority.on('input', markDirty);
    $('input[name="scope"]').on('change', markDirty);

    // Beforeunload warning quando dirty.
    $(window).on('beforeunload', function () {
        if (isDirty) {
            return wpatSnippetsEdit.strings.unsavedChanges;
        }
    });

    // Confirmação ao clicar em "Voltar para Snippets".
    $('.wpat-snippet-edit-back').on('click', function (e) {
        if (isDirty && !window.confirm(wpatSnippetsEdit.strings.unsavedChanges)) {
            e.preventDefault();
        }
    });

    // Atalho Ctrl+S / Cmd+S salva.
    $(document).on('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && e.which === 83) {
            e.preventDefault();
            save(false);
        }
    });

    // Boot
    $(function () {
        initCodeMirror();
        originalSnapshot = snapshot();
    });

})(jQuery);
