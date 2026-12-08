/**
 * WP Admin Toolkit — Snippets List
 *
 * Toggle inline, bulk actions, busca live, import/export.
 * Usa wpatAdmin (localizado pelo Core na settings page) e wpatSnippetsList.strings
 * (textos traduzíveis, localizados pelo Core só na aba Snippets).
 */
(function ($) {
    'use strict';

    if (typeof wpatAdmin === 'undefined') {
        return;
    }

    var S = (window.wpatSnippetsList && window.wpatSnippetsList.strings) || {};
    function t(key, fallback) {
        return S[key] || fallback;
    }

    // Mensagem de erro do servidor: verify_request responde 403 com JSON
    // ({data: {message}}) e o jQuery trata como falha — não é "erro de rede".
    function failMessage(xhr, fallback) {
        var r = xhr && xhr.responseJSON;
        return (r && r.data && r.data.message) || fallback;
    }

    var $search       = $('.wpat-snippets-search');
    var $filterType   = $('.wpat-snippets-filter-type');
    var $filterScope  = $('.wpat-snippets-filter-scope');
    var $filterTag    = $('.wpat-snippets-filter-tag');
    var $selectAll    = $('.wpat-snippets-select-all');
    var $bulkSelect   = $('.wpat-bulk-action-select');
    var $bulkApply    = $('.wpat-bulk-apply');
    var $importForm   = $('.wpat-import-form');
    var $importResult = $('.wpat-import-result');

    // ============================================================
    // Filtros live
    // ============================================================
    function applyFilters() {
        var q     = ($search.val() || '').toLowerCase().trim();
        var type  = $filterType.val() || '';
        var scope = $filterScope.val() || '';
        var tag   = $filterTag.val() || '';

        $('.wpat-snippet-row').each(function () {
            var $r       = $(this);
            var title    = ($r.data('title') || '') + '';
            // Linhas sem data-type (não deveria acontecer) contam como php — mesmo
            // default da meta _wpat_type ausente no PHP.
            var rowType  = ($r.data('type') || 'php') + '';
            var rowScope = ($r.data('scope') || '') + '';
            var rowTags  = (($r.data('tags') || '') + '').split(',');

            var matchQ     = !q || title.indexOf(q) !== -1;
            var matchType  = !type || rowType === type;
            var matchScope = !scope || rowScope === scope;
            var matchTag   = !tag || $.inArray(tag, rowTags) !== -1;

            $r.toggle(matchQ && matchType && matchScope && matchTag);
        });
    }

    $search.on('input', applyFilters);
    $filterType.on('change', applyFilters);
    $filterScope.on('change', applyFilters);
    $filterTag.on('change', applyFilters);

    // ============================================================
    // Select all (apenas visíveis)
    // ============================================================
    $selectAll.on('change', function () {
        $('.wpat-snippet-row:visible .wpat-snippet-checkbox').prop('checked', this.checked);
    });

    // ============================================================
    // Toggle ON/OFF inline
    // ============================================================
    $(document).on('change', '.wpat-snippet-toggle', function () {
        var $cb        = $(this);
        var id         = $cb.data('id');
        var wasChecked = $cb.is(':checked');

        $.post(wpatAdmin.ajaxUrl, {
            action: 'wpat_toggle_snippet',
            nonce: wpatAdmin.nonce,
            id: id,
            // Estado desejado explícito: o servidor aplica este, não inverte o do banco.
            active: wasChecked ? 1 : 0
        }).done(function (resp) {
            if (!resp || !resp.success) {
                $cb.prop('checked', !wasChecked);
                var msg = (resp && resp.data && resp.data.message) || t('toggleError', 'Erro ao alternar.');
                window.alert(msg);
                return;
            }
            // Remove badge erro se snippet foi religado (passou de wpat-error pra publish).
            var $row = $cb.closest('tr');
            $row.removeClass('is-error').find('.wpat-badge-error').remove();
        }).fail(function (xhr) {
            $cb.prop('checked', !wasChecked);
            window.alert(failMessage(xhr, t('networkError', 'Erro de rede.')));
        });
    });

    // ============================================================
    // Delete individual (lixeira)
    // ============================================================
    $(document).on('click', '.wpat-snippet-delete', function () {
        if (!window.confirm(t('confirmDelete', 'Deletar este snippet permanentemente?'))) {
            return;
        }

        var $btn = $(this);
        var id   = $btn.data('id');

        $.post(wpatAdmin.ajaxUrl, {
            action: 'wpat_delete_snippet',
            nonce: wpatAdmin.nonce,
            id: id
        }).done(function (resp) {
            if (resp && resp.success) {
                $btn.closest('tr').fadeOut(200, function () { $(this).remove(); });
            } else {
                var msg = (resp && resp.data && resp.data.message) || t('deleteError', 'Erro ao deletar.');
                window.alert(msg);
            }
        }).fail(function (xhr) {
            window.alert(failMessage(xhr, t('networkError', 'Erro de rede.')));
        });
    });

    // ============================================================
    // Bulk actions
    // ============================================================
    $bulkApply.on('click', function () {
        var action = $bulkSelect.val();
        if (!action) {
            return;
        }

        var ids = $('.wpat-snippet-checkbox:checked').map(function () { return $(this).val(); }).get();
        if (ids.length === 0) {
            window.alert(t('selectOne', 'Selecione pelo menos um snippet.'));
            return;
        }

        if (action === 'delete' && !window.confirm(t('confirmBulkDelete', 'Deletar %d snippet(s) permanentemente?').replace('%d', ids.length))) {
            return;
        }

        if (action === 'export') {
            // Export via form POST normal (resposta é arquivo pra download).
            var $exportForm = $('<form>', {
                method: 'POST',
                action: wpatAdmin.ajaxUrl,
                style: 'display:none'
            });
            $exportForm.append($('<input>', { type: 'hidden', name: 'action', value: 'wpat_export_snippets' }));
            $exportForm.append($('<input>', { type: 'hidden', name: 'nonce', value: wpatAdmin.nonce }));
            ids.forEach(function (id) {
                $exportForm.append($('<input>', { type: 'hidden', name: 'ids[]', value: id }));
            });
            $('body').append($exportForm);
            $exportForm.trigger('submit');
            $exportForm.remove();
            return;
        }

        $.post(wpatAdmin.ajaxUrl, {
            action: 'wpat_bulk_snippets',
            nonce: wpatAdmin.nonce,
            bulk_action: action,
            ids: ids
        }).done(function (resp) {
            if (resp && resp.success) {
                window.location.reload();
            } else {
                var msg = (resp && resp.data && resp.data.message) || t('bulkError', 'Erro na ação em lote.');
                window.alert(msg);
            }
        }).fail(function (xhr) {
            window.alert(failMessage(xhr, t('networkError', 'Erro de rede.')));
        });
    });

    // ============================================================
    // Import via form upload
    // ============================================================
    $importForm.on('submit', function (e) {
        e.preventDefault();

        var formData = new FormData(this);
        formData.append('action', 'wpat_import_snippets');
        formData.append('nonce', wpatAdmin.nonce);

        // "is-failed" e não "error": o CSS do "Ocultar Admin Notices" (Utilities)
        // esconde qualquer .error com !important e a mensagem sumia.
        $importResult.removeClass('success is-failed').text(t('importing', 'Importando...'));

        $.ajax({
            url: wpatAdmin.ajaxUrl,
            method: 'POST',
            data: formData,
            processData: false,
            contentType: false
        }).done(function (resp) {
            if (resp && resp.success) {
                $importResult.addClass('success').text(resp.data.message || t('imported', 'Importado!'));
                setTimeout(function () { window.location.reload(); }, 1500);
            } else {
                var msg = (resp && resp.data && resp.data.message) || t('importError', 'Erro ao importar.');
                $importResult.addClass('is-failed').text(msg);
            }
        }).fail(function (xhr) {
            $importResult.addClass('is-failed').text(failMessage(xhr, t('importNetworkError', 'Erro de rede ao importar.')));
        });
    });

})(jQuery);
