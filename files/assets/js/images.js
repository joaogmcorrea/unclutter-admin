/**
 * Unclutter Admin — aba Imagens
 *
 * - Auto-save dos campos que o admin.js não escuta (range/number/textarea/select),
 *   via um checkbox-ponte sem name (#wpat-images-save-bridge): disparar "change"
 *   nele aciona o autoSave do admin.js, que salva o form inteiro pelo
 *   wpat_save_settings. Assim não duplicamos o fluxo de save nem mexemos no admin.js.
 * - Otimização em lote (wpat_images_process_batch / wpat_images_remove_all) com
 *   barra de progresso, Pausar/Continuar e Cancelar. O estado vive no meta de cada
 *   anexo (servidor); o JS só repete as chamadas.
 * - Log: linhas novas entram no topo da tabela; "Limpar log".
 *
 * Usa wpatAdmin (ajaxUrl, nonce) do Core e wpatImages (strings) localizado na aba.
 */
(function ($) {
    'use strict';

    if (typeof wpatAdmin === 'undefined' || !$('#wpat-images-app').length) {
        return;
    }

    var cfg = window.wpatImages || {};
    var S = cfg.strings || {};
    // Idioma do admin (lang do <html>, vindo do WP); vazio = padrão do navegador.
    var LOCALE = document.documentElement.lang || undefined;
    var LABELS = cfg.statusLabels || {};
    var LOG_ROWS = 50;

    var $app = $('#wpat-images-app');
    var $form = $('#wpat-form');
    var $bridge = $('#wpat-images-save-bridge');
    var $progress = $app.find('.wpat-img-progress');
    var $bar = $progress.find('.wpat-img-progress-bar');
    var $barFill = $bar.find('span');
    var $progressText = $progress.find('.wpat-img-progress-text');
    var $pauseBtn = $app.find('[data-img-action="pause"]');
    var $status = $app.find('.wpat-img-status');
    var $logBody = $app.find('.wpat-img-log-table tbody');

    // ============================================================
    // Auto-save
    // ============================================================
    var saveTimer = null;
    var rescanTimer = null;
    // Mudança ainda não enviada ao servidor / saves em voo. O lote e a recontagem
    // esperam os dois zerarem: um atraso fixo não cobre debounce + rede lenta.
    var saveDirty = false;
    var savesInFlight = 0;
    var SAVE_WAIT_MAX = 10000; // não esperar para sempre se um save nunca disparar

    function isSaveRequest(settings) {
        return settings && typeof settings.data === 'string' && settings.data.indexOf('action=wpat_save_settings') !== -1;
    }
    // O save é do admin.js; acompanhamos pelos eventos globais do jQuery.
    $(document).ajaxSend(function (e, xhr, settings) {
        if (isSaveRequest(settings)) {
            saveDirty = false; // o form foi serializado agora: a mudança vai junto
            savesInFlight++;
        }
    }).ajaxComplete(function (e, xhr, settings) {
        if (isSaveRequest(settings)) {
            savesInFlight = Math.max(0, savesInFlight - 1);
        }
    });

    function markDirty() {
        saveDirty = true;
    }

    function whenSettingsSaved(callback) {
        var startedAt = Date.now();
        (function check() {
            if ((!saveDirty && savesInFlight === 0) || Date.now() - startedAt > SAVE_WAIT_MAX) {
                callback();
                return;
            }
            setTimeout(check, 150);
        })();
    }

    function requestSave(delay) {
        markDirty();
        clearTimeout(saveTimer);
        saveTimer = setTimeout(function () {
            $bridge.trigger('change');
        }, delay || 0);
        scheduleRescan();
    }

    // Contadores dependem de formatos/exclusões: recontar depois que o save assentar.
    function scheduleRescan() {
        clearTimeout(rescanTimer);
        rescanTimer = setTimeout(function () {
            whenSettingsSaved(function () {
                if (!run) {
                    scan();
                }
            });
        }, 600);
    }

    $form.on('input', 'input[type="range"]', function () {
        $form.find('[data-range-for="' + this.id + '"]').text(this.value + '%');
    });

    // Número fora da faixa: corrige na tela também (o servidor já faz clamp), para o
    // valor exibido bater com o salvo. Vazio é válido (ex.: lazy = padrão do WP).
    $form.on('change', 'input[type="number"]', function () {
        var v = this.value;
        if (v !== '') {
            var n = parseInt(v, 10);
            var min = this.min !== '' ? parseInt(this.min, 10) : null;
            var max = this.max !== '' ? parseInt(this.max, 10) : null;
            if (isNaN(n)) { n = min !== null ? min : 0; }
            if (min !== null && n < min) { n = min; }
            if (max !== null && n > max) { n = max; }
            this.value = n;
        }
    });

    $form.on('change', 'input[type="range"], input[type="number"], select', function () {
        requestSave(0);
    });
    $form.on('input', 'textarea', function () {
        requestSave(1200);
    });
    $form.on('change', 'textarea', function () {
        requestSave(0);
    });

    // Checkboxes já são salvos pelo admin.js; aqui só marcamos a mudança pendente
    // (o lote espera o save assentar) e mostramos/ocultamos o campo de dimensão.
    $form.on('change', 'input[type="checkbox"]', function () {
        if (this.id === 'wpat-images-save-bridge') {
            return;
        }
        markDirty();
        scheduleRescan();
    });
    $('#wpat_img_resize_enabled').on('change', function () {
        $form.find('.wpat-img-resize-field').prop('hidden', !this.checked);
    });

    // ============================================================
    // Helpers
    // ============================================================
    function ajax(action, data) {
        return $.ajax({
            url: wpatAdmin.ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: $.extend({ action: action, nonce: wpatAdmin.nonce }, data || {})
        });
    }

    function fmtNumber(n) {
        return (Number(n) || 0).toLocaleString(LOCALE);
    }

    function fmtBytes(bytes) {
        bytes = Number(bytes) || 0;
        if (bytes <= 0) { return '0 B'; }
        var units = ['B', 'KB', 'MB', 'GB', 'TB'];
        var i = Math.min(units.length - 1, Math.floor(Math.log(bytes) / Math.log(1024)));
        var v = bytes / Math.pow(1024, i);
        return v.toLocaleString(LOCALE, { maximumFractionDigits: i ? 1 : 0 }) + ' ' + units[i];
    }

    // O servidor manda 'when' já no fuso do site (igual às linhas renderizadas no PHP);
    // o fuso do navegador fica só de reserva.
    function fmtTime(e) {
        if (e.when) { return String(e.when); }
        var d = new Date((Number(e.t) || 0) * 1000);
        function p(x) { return (x < 10 ? '0' : '') + x; }
        return p(d.getDate()) + '/' + p(d.getMonth() + 1) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
    }

    function basename(path) {
        path = String(path || '');
        var i = path.lastIndexOf('/');
        return i === -1 ? path : path.slice(i + 1);
    }

    function setStatus(text, isError) {
        $status.text(text || '').toggleClass('is-error', !!isError);
    }

    function renderCounts(counts) {
        if (!counts) { return; }
        $app.find('[data-count]').each(function () {
            var key = $(this).data('count');
            if (counts[key] !== undefined) {
                $(this).text(fmtNumber(counts[key]));
            }
        });
    }

    function renderStats(stats) {
        if (!stats) { return; }
        var saved = Math.max(0, (stats.before || 0) - (stats.after || 0));
        var pct = stats.before > 0 ? Math.round(100 * saved / stats.before) : 0;
        $app.find('[data-total="sources"]').text(fmtNumber(stats.sources));
        $app.find('[data-total="saved"]').text(fmtBytes(saved));
        $app.find('[data-total="pct"]').text(pct + '%');
    }

    // Linhas montadas com .text() — nome de arquivo e mensagens nunca viram HTML.
    function appendLog(entries) {
        if (!entries || !entries.length) { return; }
        $logBody.find('.wpat-img-log-empty').remove();
        // entries vem do mais recente para o mais antigo; inserir de trás pra frente
        // no topo mantém a ordem.
        for (var i = entries.length - 1; i >= 0; i--) {
            var e = entries[i];
            var $tr = $('<tr>');
            $('<td class="nowrap">').text(fmtTime(e)).appendTo($tr);
            $('<td class="file">').attr('title', e.file || '').text(e.file ? basename(e.file) : '—').appendTo($tr);
            $('<td>').text(e.format ? String(e.format).toUpperCase() : '—').appendTo($tr);
            $('<td class="num">').text(e.before ? fmtBytes(e.before) : '—').appendTo($tr);
            $('<td class="num">').text(e.after ? fmtBytes(e.after) : '—').appendTo($tr);
            var $result = $('<td>');
            $('<span class="wpat-img-log-status">').addClass('is-' + e.status).text(LABELS[e.status] || e.status).appendTo($result);
            if (e.msg) {
                $('<span class="wpat-img-log-msg">').text(e.msg).appendTo($result);
            }
            $result.appendTo($tr);
            $logBody.prepend($tr);
        }
        $logBody.children('tr').slice(LOG_ROWS).remove();
    }

    function scan() {
        return ajax('wpat_images_scan').done(function (r) {
            if (r && r.success) {
                renderCounts(r.data.counts);
                renderStats(r.data.stats);
                // Rodada "Re-otimizar tudo" interrompida (fica salva no servidor).
                if (!run && r.data.forceSince && !$status.text()) {
                    setStatus(S.forceResume);
                }
            }
        });
    }

    // ============================================================
    // Lote
    // ============================================================
    var run = null; // { mode, since, cursor, done, total, paused, cancelled, inFlight, lastIds, repeats }

    function setRunning(isRunning) {
        $app.find('[data-img-action="optimize"], [data-img-action="force"], [data-img-action="remove"]').prop('disabled', isRunning);
        $progress.prop('hidden', !isRunning);
        $pauseBtn.text(S.pause || 'Pause');
    }

    function updateProgress() {
        var total = Math.max(run.total || 0, run.done);
        var pct = total > 0 ? Math.round(100 * run.done / total) : 100;
        $barFill.css('width', pct + '%');
        $bar.attr('aria-valuenow', pct);
        $progressText.text(fmtNumber(run.done) + ' ' + (S.of || 'de') + ' ' + fmtNumber(total) + ' (' + pct + '%)');
    }

    function start(mode) {
        if (run) { return; }
        if (mode === 'remove' && !window.confirm(S.confirmRemove)) { return; }
        if (mode === 'force' && !window.confirm(S.confirmForce)) { return; }

        run = { mode: mode, since: 0, cursor: 0, done: 0, total: null, paused: false, cancelled: false, inFlight: false, lastIds: '', repeats: 0 };
        setRunning(true);
        $barFill.css('width', '0%');
        $progressText.text('');
        setStatus(mode === 'remove' ? S.removing : S.optimizing);

        // Espera o auto-save gravar uma mudança recente de configuração antes de o
        // servidor ler as opções.
        whenSettingsSaved(function () {
            if (run) { step(); }
        });
    }

    function step() {
        if (!run || run.inFlight) { return; }
        if (run.cancelled) { return finish(S.cancelled); }
        if (run.paused) { return; }

        var isRemove = run.mode === 'remove';
        var action = isRemove ? 'wpat_images_remove_all' : 'wpat_images_process_batch';
        var data = isRemove ? {} : { force: run.mode === 'force' ? 1 : 0, since: run.since || 0, cursor: run.cursor || 0, cont: run.total === null ? 0 : 1 };

        run.inFlight = true;
        ajax(action, data).done(function (r) {
            run.inFlight = false;
            if (!r || !r.success) {
                return fail((r && r.data && r.data.message) || S.error);
            }
            var d = r.data;
            if (d.since) { run.since = d.since; }
            if (d.cursor !== undefined) { run.cursor = Number(d.cursor) || 0; }

            var processed = d.processed || [];
            run.done += processed.length;
            if (run.total === null) {
                run.total = run.done + (d.remaining || 0);
            } else {
                run.total = Math.max(run.total, run.done + (d.remaining || 0));
            }

            renderCounts(d.counts);
            renderStats(d.stats);
            appendLog(d.log);
            updateProgress();

            if (d.done || !processed.length) {
                return finish(run.done ? S.finished : S.nothingToDo);
            }

            // Guarda contra laço: o mesmo conjunto de IDs 3 vezes seguidas = não avança.
            // Anexo grande que volta "pendente" por tempo repete o ID, mas o servidor
            // avisa que codificou algo ('progress') — isso não conta como repetição.
            var ids = processed.map(function (p) { return p.id; }).join(',');
            var progressed = processed.some(function (p) { return !!p.progress; });
            run.repeats = (ids === run.lastIds && !progressed) ? run.repeats + 1 : 0;
            run.lastIds = ids;
            if (run.repeats >= 3) {
                return fail(S.stuck);
            }

            if (run.cancelled) { return finish(S.cancelled); }
            if (run.paused) { return setStatus(S.paused); }
            setTimeout(step, 150);
        }).fail(function (xhr) {
            run.inFlight = false;
            var msg = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || S.error;
            fail(msg);
        });
    }

    // Erro: pausa (em vez de encerrar) para o usuário poder tentar "Continuar".
    function fail(message) {
        if (!run) { return; }
        run.paused = true;
        $pauseBtn.text(S.resume || 'Continue');
        setStatus(message, true);
    }

    function finish(message) {
        run = null;
        setRunning(false);
        setStatus(message);
        scan();
    }

    $app.on('click', '[data-img-action]', function (e) {
        e.preventDefault();
        var action = $(this).data('img-action');

        if (action === 'optimize' || action === 'force' || action === 'remove') {
            start(action);
        } else if (action === 'pause' && run) {
            if (run.paused) {
                run.paused = false;
                // "Continuar" depois de um aviso de travamento: nova chance completa.
                run.repeats = 0;
                run.lastIds = '';
                $pauseBtn.text(S.pause || 'Pause');
                setStatus(run.mode === 'remove' ? S.removing : S.optimizing);
                step();
            } else {
                run.paused = true;
                $pauseBtn.text(S.resume || 'Continue');
                setStatus(S.paused);
            }
        } else if (action === 'cancel' && run) {
            run.cancelled = true;
            if (!run.inFlight) {
                finish(S.cancelled);
            }
        } else if (action === 'clear-log') {
            if (!window.confirm(S.confirmClear)) { return; }
            ajax('wpat_images_clear_log').done(function (r) {
                if (r && r.success) {
                    $logBody.empty().append(
                        $('<tr class="wpat-img-log-empty">').append($('<td colspan="6">').text(S.logEmpty || ''))
                    );
                }
            });
        }
    });

    // Contadores carregam por AJAX: a contagem varre a biblioteca e não deve atrasar a página.
    scan();

})(jQuery);
