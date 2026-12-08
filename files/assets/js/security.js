/**
 * WP Admin Toolkit — Segurança (aba "Segurança" da settings page)
 *
 * Auto-save das configurações (endpoint próprio wpat_security_save_settings), lista
 * de IPs bloqueados (desbloquear / limpar), verificação de integridade sob demanda e
 * e-mail de teste dos alertas.
 *
 * SEGURANÇA: o "usuário tentado" dos bloqueios vem do atacante e nomes de arquivo da
 * verificação de integridade podem ter sido criados por um invasor. Todo texto entra
 * no DOM via .text()/atributos — nunca .html().
 *
 * Não usa as classes que o admin.js escuta globalmente (#wpat-form, .wpat-main-toggle,
 * .wpat-suboption, .wpat-save-btn): os campos são marcados com data-wpat-sec-setting.
 *
 * Usa wpatSecurity (localizado por WPAT_Security::enqueue_assets).
 */
(function ($) {
    'use strict';

    var cfg = window.wpatSecurity;
    var $root = $('#wpat-security');
    if (!cfg || !$root.length) {
        return;
    }

    var S = cfg.strings || {};
    // Idioma do admin (lang do <html>, vindo do WP); vazio = padrão do navegador.
    var LOCALE = document.documentElement.lang || undefined;
    var STATUS_ICONS = {
        ok: 'dashicons-yes-alt',
        warn: 'dashicons-warning',
        error: 'dashicons-dismiss',
        info: 'dashicons-info'
    };

    // ============================================================
    // Utilitários
    // ============================================================

    function txt(value) {
        return (value === null || value === undefined) ? '' : String(value);
    }

    function str(key) {
        return txt(S[key]);
    }

    /** sprintf mínimo: %s sequencial e %1$s posicional (mesmo formato das strings do PHP). */
    function fmt(template) {
        var args = arguments;
        var i = 0;
        return txt(template).replace(/%(\d+)\$s|%s/g, function (match, pos) {
            if (pos) {
                return txt(args[parseInt(pos, 10)]);
            }
            i++;
            return txt(args[i]);
        });
    }

    function num(value) {
        var n = parseInt(value, 10) || 0;
        try {
            return n.toLocaleString(LOCALE);
        } catch (e) {
            return String(n);
        }
    }

    function post(data, timeout) {
        data.nonce = cfg.nonce;
        return $.ajax({
            url: cfg.ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: data,
            timeout: timeout || 30000
        });
    }

    function responseError(resp, fallback) {
        return (resp && resp.data && resp.data.message) ? txt(resp.data.message) : fallback;
    }

    function xhrError(xhr, fallback) {
        return responseError(xhr && xhr.responseJSON, fallback);
    }

    var toastTimer = null;
    function toast(message, isError) {
        var $toast = $('#wpat-toast');
        if (!$toast.length) {
            // Dentro do .wpat-wrap para herdar --wpat-accent (o #wpat-toast usa a variável).
            $toast = $('<div id="wpat-toast"></div>').appendTo($root);
        }
        $toast.text(message).toggleClass('wpat-sec-toast-error', !!isError).addClass('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            $toast.removeClass('show');
        }, isError ? 4000 : 2500);
    }

    /** Linha de status (ícone + texto) usada no .htaccess e no e-mail de teste. */
    function setStatus($el, level, text) {
        level = STATUS_ICONS[level] ? level : 'info';
        $el.removeClass('is-ok is-warn is-error is-info').addClass('is-' + level);
        $el.find('.dashicons').first()
            .removeClass(Object.keys(STATUS_ICONS).map(function (k) { return STATUS_ICONS[k]; }).join(' '))
            .addClass(STATUS_ICONS[level]);
        $el.find('.wpat-sec-status-text').text(txt(text));
        $el.prop('hidden', false);
    }

    function setBusy($btn, busy) {
        $btn.prop('disabled', !!busy).toggleClass('is-busy', !!busy);
    }

    // ============================================================
    // Configurações (auto-save)
    // ============================================================

    var saveTimer = null;
    var saving = false;
    var savePending = false;
    var afterSave = [];

    function settingInputs() {
        return $root.find('[data-wpat-sec-setting]');
    }

    function collectSettings() {
        var out = {};
        settingInputs().each(function () {
            var key = this.getAttribute('data-wpat-sec-setting');
            if (this.type === 'checkbox') {
                out[key] = this.checked ? '1' : '0';
            } else if (this.type === 'radio') {
                if (this.checked) {
                    out[key] = txt(this.value);
                }
            } else {
                out[key] = txt(this.value);
            }
        });
        return out;
    }

    function inputFor(key) {
        return settingInputs().filter(function () {
            return this.getAttribute('data-wpat-sec-setting') === key;
        });
    }

    /** Sub-opções ficam esmaecidas quando o toggle pai está desligado (mas continuam editáveis). */
    function syncDependents() {
        $root.find('[data-wpat-sec-parent]').each(function () {
            var on = inputFor(this.getAttribute('data-wpat-sec-parent')).is(':checked');
            $(this).toggleClass('is-disabled', !on);
        });
        $root.find('.wpat-sec-source').each(function () {
            $(this).toggleClass('is-selected', $(this).find('input[type="radio"]').is(':checked'));
        });
    }

    /**
     * O servidor devolve números já limitados à faixa e listas normalizadas (linhas
     * inválidas removidas). Campo com foco não é tocado (a pessoa ainda está digitando).
     */
    function applyServerValues(settings) {
        if (!settings) {
            return;
        }
        settingInputs().each(function () {
            var key = this.getAttribute('data-wpat-sec-setting');
            if (!Object.prototype.hasOwnProperty.call(settings, key) || this === document.activeElement) {
                return;
            }
            if (this.type === 'checkbox') {
                this.checked = !!settings[key];
            } else if (this.type === 'radio') {
                this.checked = this.value === txt(settings[key]);
            } else {
                this.value = txt(settings[key]);
            }
        });
        syncDependents();
    }

    function renderInvalid(which, lines, template) {
        var $note = $root.find('[data-wpat-sec-invalid="' + which + '"]');
        if (!lines || !lines.length) {
            $note.prop('hidden', true);
            return;
        }
        $note.find('.wpat-sec-invalid-text').text(fmt(template, lines.map(txt).join(', ')));
        $note.prop('hidden', false);
    }

    function renderForbiddenExisting(list) {
        var $note = $root.find('.wpat-sec-forbidden-existing');
        if (!list || !list.length) {
            $note.prop('hidden', true);
            return;
        }
        $note.find('.wpat-sec-forbidden-existing-text').text(fmt(str('forbiddenExisting'), list.map(txt).join(', ')));
        $note.prop('hidden', false);
    }

    function renderClientIp(ip) {
        cfg.clientIp = txt(ip);
        var $label = $root.find('.wpat-sec-client-ip').empty();
        var parts = str('clientIpLabel').split('%s');
        $label.append(document.createTextNode(parts[0] || ''));
        $label.append($('<code></code>').text(cfg.clientIp || '—'));
        $label.append(document.createTextNode(parts.slice(1).join('%s')));
        $root.find('.wpat-sec-add-my-ip').prop('disabled', !cfg.clientIp);
    }

    function saveSettings() {
        if (saving) {
            // Mudança durante um save em voo: salva de novo no fim, com o estado final.
            savePending = true;
            return;
        }
        saving = true;
        post({ action: 'wpat_security_save_settings', settings: collectSettings() }).done(function (resp) {
            if (!resp || !resp.success) {
                toast(responseError(resp, str('saveError')), true);
                return;
            }
            var data = resp.data || {};
            if (!savePending) {
                applyServerValues(data.settings);
            }
            if (data.invalid) {
                renderInvalid('whitelist', data.invalid.whitelist_invalid, str('invalidLines'));
                renderInvalid('recipients', data.invalid.recipients_invalid, str('invalidRecipients'));
            }
            if (data.htaccess) {
                setStatus($root.find('.wpat-sec-ht-status'), data.htaccess.level, data.htaccess.text);
            }
            renderForbiddenExisting(data.forbiddenExisting);
            if (Object.prototype.hasOwnProperty.call(data, 'clientIp')) {
                renderClientIp(data.clientIp);
            }
            if (data.htaccessError) {
                toast(txt(data.htaccessError), true);
            } else {
                toast(str('saved'));
            }
        }).fail(function (xhr) {
            toast(xhrError(xhr, str('saveError')), true);
        }).always(function () {
            saving = false;
            if (savePending) {
                savePending = false;
                saveSettings();
                return;
            }
            var queue = afterSave;
            afterSave = [];
            queue.forEach(function (fn) {
                fn();
            });
        });
    }

    function scheduleSave(delay) {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(function () {
            saveTimer = null;
            saveSettings();
        }, delay);
    }

    /** Executa fn depois que não houver save agendado nem em voo (ex.: e-mail de teste). */
    function whenSaved(fn) {
        if (saveTimer) {
            clearTimeout(saveTimer);
            saveTimer = null;
            saveSettings();
        }
        if (saving) {
            afterSave.push(fn);
        } else {
            fn();
        }
    }

    // Checkbox, rádio e select salvam logo; texto e número salvam ao sair do campo
    // (evento change), para não gravar a cada tecla.
    $root.on('change', '[data-wpat-sec-setting]', function () {
        syncDependents();
        scheduleSave(this.tagName === 'TEXTAREA' || this.type === 'number' ? 150 : 400);
    });

    // Enter num campo numérico confirma (dispara change) em vez de não fazer nada.
    $root.on('keydown', 'input[type="number"][data-wpat-sec-setting]', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            $(this).trigger('change');
        }
    });

    // "Adicionar meu IP" à lista de permissão.
    $root.on('click', '.wpat-sec-add-my-ip', function () {
        var ip = txt(cfg.clientIp);
        if (!ip) {
            toast(str('myIpUnknown'), true);
            return;
        }
        var $field = inputFor('bf_whitelist');
        var lines = txt($field.val()).split(/\r?\n/).map(function (line) {
            return line.replace(/#.*$/, '').trim();
        });
        if (lines.indexOf(ip) !== -1) {
            toast(str('myIpAlready'));
            return;
        }
        var current = txt($field.val()).replace(/\s+$/, '');
        $field.val(current ? current + '\n' + ip : ip).trigger('change');
        toast(str('addMyIp'));
    });

    // ============================================================
    // Bloqueios ativos
    // ============================================================

    var $lockouts = $root.find('.wpat-sec-lockouts');

    function renderLockouts(list) {
        list = $.isArray(list) ? list : [];
        var $tbody = $lockouts.find('tbody').empty();
        $lockouts.find('.wpat-sec-table-wrap').prop('hidden', !list.length);
        $lockouts.find('.wpat-sec-empty').prop('hidden', !!list.length);
        $lockouts.find('.wpat-sec-clear-lockouts').prop('disabled', !list.length);
        $lockouts.find('.wpat-sec-lockouts-count').text(list.length ? fmt(str('lockoutsCount'), num(list.length)) : '');

        // 3 colunas empilhadas (IP + usuário | motivo + até | ação): a coluna da direita
        // tem ~300px numa tela de 1024px — 5 colunas obrigavam a rolar de lado.
        list.forEach(function (row) {
            var $tr = $('<tr></tr>');
            $('<td class="col-ip"></td>')
                .append($('<code class="wpat-sec-break"></code>').text(txt(row.ip)))
                .append(row.username
                    ? $('<span class="wpat-sec-block wpat-sec-break wpat-sec-user"></span>').text(txt(row.username))
                    : $('<span class="wpat-sec-block wpat-sec-muted"></span>').text(str('noUser')))
                .appendTo($tr);
            $('<td class="col-reason"></td>')
                .append($('<span class="wpat-sec-block"></span>').text(txt(row.reason)))
                .append($('<span class="wpat-sec-hint wpat-sec-block"></span>').text(
                    fmt(str('untilLine'), txt(row.until), num(row.remaining))
                ))
                .appendTo($tr);
            $('<td class="col-actions"></td>').append(
                $('<button type="button" class="wpat-sec-btn wpat-sec-btn-small wpat-sec-unlock"></button>')
                    .attr('data-ip', txt(row.ip))
                    .text(str('unlock'))
            ).appendTo($tr);
            $tbody.append($tr);
        });
    }

    $lockouts.on('click', '.wpat-sec-unlock', function () {
        var $btn = $(this);
        var ip = txt($btn.attr('data-ip'));
        if (!ip || !window.confirm(fmt(str('unlockConfirm'), ip))) {
            return;
        }
        setBusy($btn, true);
        post({ action: 'wpat_security_unlock_ip', ip: ip }).done(function (resp) {
            if (!resp || !resp.success) {
                toast(responseError(resp, str('requestError')), true);
                setBusy($btn, false);
                return;
            }
            renderLockouts(resp.data && resp.data.lockouts);
            toast(str('unlocked'));
        }).fail(function (xhr) {
            toast(xhrError(xhr, str('requestError')), true);
            setBusy($btn, false);
        });
    });

    $lockouts.on('click', '.wpat-sec-clear-lockouts', function () {
        var $btn = $(this);
        var count = $lockouts.find('tbody tr').length;
        if (!count || !window.confirm(fmt(str('clearConfirm'), num(count)))) {
            return;
        }
        setBusy($btn, true);
        post({ action: 'wpat_security_clear_lockouts' }).done(function (resp) {
            if (!resp || !resp.success) {
                toast(responseError(resp, str('requestError')), true);
                return;
            }
            renderLockouts([]);
            toast(str('cleared'));
        }).fail(function (xhr) {
            toast(xhrError(xhr, str('requestError')), true);
        }).always(function () {
            setBusy($btn, false);
            $btn.prop('disabled', !$lockouts.find('tbody tr').length);
        });
    });

    // ============================================================
    // Integridade do core
    // ============================================================

    var $integrity = $root.find('.wpat-sec-integrity');

    function fileList(title, files, total) {
        files = $.isArray(files) ? files : [];
        var $details = $('<details class="wpat-sec-details wpat-sec-filelist"></details>');
        $('<summary></summary>').text(fmt(title, num(total))).appendTo($details);
        var $ul = $('<ul></ul>');
        files.forEach(function (file) {
            $('<li></li>').append($('<code></code>').text(txt(file))).appendTo($ul);
        });
        $details.append($ul);
        if (total > files.length) {
            $('<p class="wpat-sec-hint"></p>').text(fmt(str('andMore'), num(total - files.length))).appendTo($details);
        }
        return $details;
    }

    function renderIntegrity(r) {
        var $box = $integrity.find('.wpat-sec-integrity-result').empty();
        if (!r || r.status === 'never') {
            $('<p class="wpat-sec-muted"></p>').text(str('integrityNever')).appendTo($box);
            return;
        }
        var status = ['ok', 'issues', 'error'].indexOf(r.status) !== -1 ? r.status : 'error';
        var labels = { ok: str('statusOk'), issues: str('statusIssues'), error: str('statusError') };

        var $head = $('<div class="wpat-sec-integrity-head"></div>');
        $('<span class="wpat-sec-badge"></span>').addClass('is-' + status).text(labels[status]).appendTo($head);
        $('<span class="wpat-sec-integrity-meta"></span>')
            .text(fmt(str('integrityMeta'), r.time, r.version, r.locale) + ' · ' + (r.context === 'cron' ? str('contextCron') : str('contextManual')))
            .appendTo($head);
        $box.append($head);

        if (r.message) {
            $('<p class="wpat-sec-integrity-message"></p>').toggleClass('is-error', status === 'error').text(txt(r.message)).appendTo($box);
        }
        if (status === 'error') {
            return;
        }
        var seconds = parseFloat(r.duration) || 0;
        try {
            seconds = seconds.toLocaleString(LOCALE, { maximumFractionDigits: 1 });
        } catch (e) {
            seconds = String(Math.round(seconds * 10) / 10);
        }
        $('<p class="wpat-sec-hint"></p>')
            .text(fmt(str('integrityChecked'), num(r.checked), num(r.total), seconds))
            .appendTo($box);

        var counts = r.counts || {};
        if (status === 'ok') {
            $('<p class="wpat-sec-integrity-ok"></p>').text(str('integrityAllOk')).appendTo($box);
            return;
        }
        if (counts.modified > 0) {
            $box.append(fileList(str('listModified'), r.modified, counts.modified).attr('open', 'open'));
        }
        if (counts.unknown > 0) {
            $box.append(fileList(str('listUnknown'), r.unknown, counts.unknown).attr('open', 'open'));
        }
        if (counts.missing > 0) {
            $box.append(fileList(str('listMissing'), r.missing, counts.missing));
        }
    }

    $integrity.on('click', '.wpat-sec-run-integrity', function () {
        var $btn = $(this);
        var $progress = $integrity.find('.wpat-sec-integrity-progress');
        setBusy($btn, true);
        $progress.text(str('integrityRunning')).prop('hidden', false);
        // Até 2 chamadas ao WordPress.org + leitura de ~2.000 arquivos: timeout folgado.
        post({ action: 'wpat_security_run_integrity' }, 180000).done(function (resp) {
            if (!resp || !resp.success) {
                toast(responseError(resp, str('requestError')), true);
                return;
            }
            renderIntegrity(resp.data && resp.data.integrity);
            toast(str('integrityDone'));
        }).fail(function (xhr) {
            toast(xhrError(xhr, str('requestError')), true);
        }).always(function () {
            setBusy($btn, false);
            $progress.prop('hidden', true).text('');
        });
    });

    // ============================================================
    // E-mail de teste
    // ============================================================

    $root.on('click', '.wpat-sec-test-alert', function () {
        var $btn = $(this);
        var $result = $root.find('.wpat-sec-test-result');
        setBusy($btn, true);
        setStatus($result, 'info', str('testSending'));
        // Destinatários recém-digitados precisam estar salvos antes do envio.
        whenSaved(function () {
            post({ action: 'wpat_security_test_alert' }, 60000).done(function (resp) {
                if (!resp || !resp.success) {
                    setStatus($result, 'error', responseError(resp, str('requestError')));
                    return;
                }
                var data = resp.data || {};
                var to = ($.isArray(data.recipients) ? data.recipients : []).map(txt).join(', ') || '—';
                if (data.sent) {
                    setStatus($result, 'ok', fmt(str('testSent'), to));
                } else {
                    setStatus($result, 'error', fmt(str('testFailed'), to));
                }
            }).fail(function (xhr) {
                setStatus($result, 'error', xhrError(xhr, str('requestError')));
            }).always(function () {
                setBusy($btn, false);
            });
        });
    });

    // ============================================================
    // Init
    // ============================================================

    syncDependents();
    renderLockouts(cfg.lockouts);
    renderIntegrity(cfg.integrity);

})(jQuery);
