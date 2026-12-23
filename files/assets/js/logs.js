/**
 * Unclutter Admin — Logs (aba "Logs" da settings page)
 *
 * Sub-abas Atividades | E-mails | Erros | Configurações, listas via AJAX com
 * filtros/paginação/ordenação, modal de detalhes, export CSV, limpar por tipo e
 * auto-save das configurações.
 *
 * SEGURANÇA: conteúdo de log vem de fora (usernames de login falho, assuntos de
 * e-mail, mensagens de erro). Todo texto entra no DOM via .text()/atributos —
 * nunca .html(). A única exceção deliberada é o corpo HTML de e-mail, que vai
 * para um <iframe sandbox> (origem opaca, sem scripts) via srcdoc + CSP.
 *
 * Usa wpatLogs (localizado por WPAT_System_Logs::enqueue_assets).
 */
(function ($) {
    'use strict';

    var cfg = window.wpatLogs;
    var $root = $('#wpat-logs');
    if (!cfg || !$root.length) {
        return;
    }

    var S = cfg.strings || {};
    // Idioma do admin (lang do <html>, vindo do WP); vazio = padrão do navegador.
    var LOCALE = document.documentElement.lang || undefined;
    var LIST_TYPES = ['activity', 'email', 'error'];
    var TAB_KEYS = LIST_TYPES.concat(['settings']);
    var LEVELS = ['info', 'notice', 'warning', 'error', 'critical'];
    var EMAIL_STATUSES = ['pending', 'sent', 'failed', 'external', 'blocked'];
    var HASH_PREFIX = 'logs-'; // #logs-email etc. — prefixo evita casar com ids da página (e o scroll junto)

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

    function safeLevel(level) {
        return LEVELS.indexOf(level) !== -1 ? level : 'info';
    }

    /** Só aceita links http(s) ou relativos — bloqueia javascript:/data: mesmo vindo do servidor. */
    function safeUrl(url) {
        url = txt(url);
        return /^(https?:\/\/|\/)/i.test(url) ? url : '';
    }

    function muted(text) {
        return $('<span class="wpat-logs-muted"></span>').text(text || '—');
    }

    function post(data) {
        data.nonce = cfg.nonce;
        return $.ajax({
            url: cfg.ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: data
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
        $toast.text(message).toggleClass('wpat-logs-toast-error', !!isError).addClass('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            $toast.removeClass('show');
        }, 2500);
    }

    // ============================================================
    // Células
    // ============================================================

    function cellDate(row) {
        return $('<span class="wpat-logs-date"></span>').text(txt(row.date));
    }

    function cellText(key) {
        return function (row) {
            var value = txt(row[key]);
            return value ? $('<span></span>').text(value) : muted();
        };
    }

    function cellClamp(key) {
        return function (row) {
            var value = txt(row[key]);
            return value ? $('<span class="wpat-logs-clamp"></span>').attr('title', value).text(value) : muted();
        };
    }

    function cellUser(row) {
        var $wrap = $('<span class="wpat-logs-user"></span>');
        $('<span class="wpat-logs-user-name"></span>')
            .toggleClass('wpat-logs-muted', !(parseInt(row.user_id, 10) > 0))
            .text(txt(row.user))
            .appendTo($wrap);
        if (row.role) {
            $('<span class="wpat-logs-user-role"></span>').text(txt(row.role)).appendTo($wrap);
        }
        return $wrap;
    }

    function cellAction(row) {
        return $('<span class="wpat-logs-action"></span>')
            .addClass('is-' + safeLevel(row.level))
            .text(txt(row.action_label || row.action));
    }

    function cellObject(row) {
        var obj = row.object || {};
        var label = txt(obj.label);
        var typeLabel = txt(obj.type_label);
        if (!label && !typeLabel) {
            return muted();
        }
        var $wrap = $('<span class="wpat-logs-object"></span>');
        if (label) {
            var url = safeUrl(obj.url);
            if (url) {
                $('<a></a>').attr('href', url).text(label).appendTo($wrap);
            } else {
                $('<span class="wpat-logs-object-label"></span>').text(label).appendTo($wrap);
            }
        }
        if (typeLabel) {
            $('<span class="wpat-logs-object-type"></span>').text(typeLabel).appendTo($wrap);
        }
        return $wrap;
    }

    function cellMessage(row) {
        var message = txt(row.message);
        return $('<span class="wpat-logs-clamp"></span>').attr('title', message).text(message);
    }

    function cellStatus(row) {
        var status = EMAIL_STATUSES.indexOf(row.status) !== -1 ? row.status : 'pending';
        return $('<span class="wpat-logs-badge"></span>')
            .addClass('wpat-logs-status-' + status)
            .text(txt(row.action_label || status));
    }

    function cellLevel(row) {
        var level = safeLevel(row.level);
        return $('<span class="wpat-logs-badge"></span>')
            .addClass('wpat-logs-level-' + level)
            .text(txt((cfg.levels || {})[level] || level));
    }

    function fileLine(row) {
        var file = txt(row.file);
        if (!file) {
            return '';
        }
        return file + (parseInt(row.line, 10) > 0 ? ':' + parseInt(row.line, 10) : '');
    }

    function cellFile(row) {
        var value = fileLine(row);
        return value ? $('<code class="wpat-logs-file"></code>').attr('title', value).text(value) : muted();
    }

    function cellCount(row) {
        return $('<span class="wpat-logs-count"></span>').text('×' + num(row.count || 1));
    }

    function cellView(row) {
        return $('<button type="button" class="wpat-logs-view"></button>')
            .attr('data-id', String(parseInt(row.id, 10) || 0))
            .text(str('view'));
    }

    var COLUMNS = {
        activity: [
            { label: str('colDate'), sort: 'date', cls: 'col-date', render: cellDate },
            { label: str('colUser'), sort: 'user', cls: 'col-user', render: cellUser },
            { label: str('colIp'), sort: 'ip', cls: 'col-ip', render: cellText('ip') },
            { label: str('colAction'), sort: 'action', cls: 'col-action', render: cellAction },
            { label: str('colObject'), cls: 'col-object', render: cellObject },
            { label: str('colMessage'), cls: 'col-message', render: cellMessage },
            { label: '', cls: 'col-view', render: cellView }
        ],
        email: [
            { label: str('colDate'), sort: 'date', cls: 'col-date', render: cellDate },
            { label: str('colTo'), cls: 'col-to', render: cellClamp('to') },
            { label: str('colSubject'), cls: 'col-subject', render: cellClamp('subject') },
            { label: str('colStatus'), sort: 'action', cls: 'col-status', render: cellStatus },
            { label: '', cls: 'col-view', render: cellView }
        ],
        error: [
            { label: str('colLastSeen'), sort: 'date', cls: 'col-date', render: cellText('last_seen') },
            { label: str('colLevel'), sort: 'level', cls: 'col-level', render: cellLevel },
            { label: str('colMessage'), cls: 'col-message', render: cellMessage },
            { label: str('colFile'), cls: 'col-file', render: cellFile },
            { label: str('colComponent'), cls: 'col-component', render: cellText('component') },
            { label: str('colCount'), sort: 'count', cls: 'col-count', render: cellCount },
            { label: '', cls: 'col-view', render: cellView }
        ]
    };

    // ============================================================
    // Listas
    // ============================================================

    var state = {};
    LIST_TYPES.forEach(function (type) {
        state[type] = {
            page: 1,
            orderby: 'date',
            order: 'desc',
            loaded: false,
            filtersLoaded: false,
            seq: 0
        };
    });

    function panel(type) {
        return $root.find('.wpat-logs-panel').filter(function () {
            return this.getAttribute('data-panel') === type;
        });
    }

    function typeOf(el) {
        var type = $(el).closest('.wpat-logs-panel').attr('data-panel');
        return LIST_TYPES.indexOf(type) !== -1 ? type : '';
    }

    function filterParams(type) {
        var $p = panel(type);
        return {
            type: type,
            period: $p.find('.wpat-logs-f-period').val() || 'all',
            from: $p.find('.wpat-logs-f-from').val() || '',
            to: $p.find('.wpat-logs-f-to').val() || '',
            user: $p.find('.wpat-logs-f-user').val() || '',
            // "event" e não "action": action é o nome da ação do admin-ajax.
            event: $p.find('.wpat-logs-f-event').val() || '',
            level: $p.find('.wpat-logs-f-level').val() || '',
            search: $.trim($p.find('.wpat-logs-f-search').val() || ''),
            orderby: state[type].orderby,
            order: state[type].order
        };
    }

    function renderHead(type) {
        var st = state[type];
        var $tr = $('<tr></tr>');
        COLUMNS[type].forEach(function (col) {
            var $th = $('<th scope="col"></th>').addClass(col.cls);
            if (col.sort) {
                var $btn = $('<button type="button" class="wpat-logs-sort"></button>')
                    .attr('data-sort', col.sort)
                    .text(col.label);
                if (st.orderby === col.sort) {
                    $btn.addClass('is-active is-' + (st.order === 'asc' ? 'asc' : 'desc'));
                    $th.attr('aria-sort', st.order === 'asc' ? 'ascending' : 'descending');
                }
                $th.append($btn);
            } else {
                $th.text(col.label);
            }
            $tr.append($th);
        });
        panel(type).find('thead').empty().append($tr);
    }

    function fillSelect($select, items, valueKey, labelKey) {
        var current = txt($select.val());
        $select.find('option').slice(1).remove();
        (items || []).forEach(function (item) {
            $('<option></option>')
                .attr('value', txt(item[valueKey]))
                .text(txt(item[labelKey]))
                .appendTo($select);
        });
        var stillThere = $select.find('option').filter(function () {
            return this.value === current;
        }).length > 0;
        $select.val(stillThere ? current : '');
    }

    function renderPagination(type, page, pages) {
        var $pg = panel(type).find('.wpat-logs-pagination').empty();
        if (pages <= 1) {
            return;
        }
        function button(label, aria, target, disabled) {
            return $('<button type="button" class="wpat-logs-page"></button>')
                .text(label)
                .attr('aria-label', aria)
                .attr('data-page', String(target))
                .prop('disabled', disabled);
        }
        $pg.append(
            button('«', str('first'), 1, page <= 1),
            button('‹', str('prev'), page - 1, page <= 1),
            $('<span class="wpat-logs-page-info"></span>').text(fmt(str('pageOf'), num(page), num(pages))),
            button('›', str('next'), page + 1, page >= pages),
            button('»', str('last'), pages, page >= pages)
        );
    }

    function renderRows(type, data) {
        var $p = panel(type);
        var $tbody = $p.find('tbody').empty();
        var rows = data.rows || [];

        renderHead(type);
        rows.forEach(function (row) {
            var $tr = $('<tr></tr>').addClass('is-level-' + safeLevel(row.level));
            COLUMNS[type].forEach(function (col) {
                $('<td></td>').addClass(col.cls).append(col.render(row)).appendTo($tr);
            });
            $tbody.append($tr);
        });

        $p.find('.wpat-logs-table').prop('hidden', rows.length === 0);
        $p.find('.wpat-logs-empty').prop('hidden', rows.length > 0);
        $p.find('.wpat-logs-empty-text').text(str('empty'));
        $p.find('.wpat-logs-summary').text(fmt(str('records'), num(data.total)));
        renderPagination(type, parseInt(data.page, 10) || 1, parseInt(data.pages, 10) || 1);
    }

    function showListError(type, message) {
        var $p = panel(type);
        $p.find('tbody').empty();
        $p.find('.wpat-logs-table').prop('hidden', true);
        $p.find('.wpat-logs-pagination').empty();
        $p.find('.wpat-logs-summary').text('');
        $p.find('.wpat-logs-empty').prop('hidden', false);
        $p.find('.wpat-logs-empty-text').text(message);
    }

    function load(type, opts) {
        opts = opts || {};
        var st = state[type];
        var $p = panel(type);
        var seq = ++st.seq; // respostas fora de ordem (filtro digitado rápido) são descartadas

        var data = filterParams(type);
        data.action = 'wpat_logs_query';
        data.page = st.page;
        if (!st.filtersLoaded || opts.refreshFilters) {
            data.with_filters = 1;
        }

        $p.find('.wpat-logs-table-wrap').addClass('is-loading');
        $p.find('.wpat-logs-summary').text(str('loading'));

        post(data).done(function (resp) {
            if (seq !== st.seq) {
                return;
            }
            if (!resp || !resp.success || !resp.data) {
                showListError(type, responseError(resp, str('loadError')));
                return;
            }
            st.loaded = true;
            if (resp.data.filters) {
                fillSelect($p.find('.wpat-logs-f-user'), resp.data.filters.users, 'id', 'label');
                fillSelect($p.find('.wpat-logs-f-event'), resp.data.filters.actions, 'value', 'label');
                st.filtersLoaded = true;
            }
            st.page = parseInt(resp.data.page, 10) || 1;
            renderRows(type, resp.data);
        }).fail(function (xhr) {
            if (seq !== st.seq) {
                return;
            }
            showListError(type, xhrError(xhr, str('loadError')));
        }).always(function () {
            if (seq === st.seq) {
                $p.find('.wpat-logs-table-wrap').removeClass('is-loading');
            }
        });
    }

    function reload(type) {
        state[type].page = 1;
        load(type);
    }

    // Filtros
    $root.on('change', '.wpat-logs-f-period', function () {
        var type = typeOf(this);
        if (!type) {
            return;
        }
        var custom = this.value === 'custom';
        panel(type).find('.wpat-logs-range').prop('hidden', !custom);
        reload(type);
    });

    $root.on('change', '.wpat-logs-f-from, .wpat-logs-f-to, .wpat-logs-f-user, .wpat-logs-f-event, .wpat-logs-f-level', function () {
        var type = typeOf(this);
        if (type) {
            reload(type);
        }
    });

    var searchTimers = {};
    $root.on('input', '.wpat-logs-f-search', function () {
        var type = typeOf(this);
        if (!type) {
            return;
        }
        clearTimeout(searchTimers[type]);
        searchTimers[type] = setTimeout(function () {
            reload(type);
        }, 400);
    });

    // Ordenação
    $root.on('click', '.wpat-logs-sort', function () {
        var type = typeOf(this);
        if (!type) {
            return;
        }
        var key = this.getAttribute('data-sort');
        var st = state[type];
        if (st.orderby === key) {
            st.order = st.order === 'asc' ? 'desc' : 'asc';
        } else {
            st.orderby = key;
            st.order = 'desc';
        }
        reload(type);
    });

    // Paginação
    $root.on('click', '.wpat-logs-page', function () {
        var type = typeOf(this);
        var target = parseInt(this.getAttribute('data-page'), 10) || 1;
        if (!type) {
            return;
        }
        state[type].page = Math.max(1, target);
        load(type);
        var top = panel(type).find('.wpat-logs-toolbar').offset();
        if (top && window.scrollY > top.top) {
            window.scrollTo(0, Math.max(0, top.top - 50));
        }
    });

    // Export CSV — form POST para o iframe oculto: o download acontece sem sair da página.
    // Antes, uma pré-checagem por AJAX (check=1): erro de nonce/permissão dentro do
    // iframe seria um wp_die invisível enquanto o toast dizia "Exportação iniciada".
    function submitExport(type) {
        var data = filterParams(type);
        data.action = 'wpat_logs_export';
        data.nonce = cfg.nonce;

        var $form = $('<form method="post" target="wpat-logs-export-frame" hidden></form>').attr('action', cfg.ajaxUrl);
        $.each(data, function (name, value) {
            $('<input type="hidden">').attr('name', name).val(txt(value)).appendTo($form);
        });
        $form.appendTo($root);
        $form[0].submit();
        setTimeout(function () {
            $form.remove();
        }, 2000);
        toast(str('exportStarted'));
    }

    $root.on('click', '.wpat-logs-export', function () {
        var type = typeOf(this);
        if (!type) {
            return;
        }
        var $btn = $(this).prop('disabled', true);
        var data = filterParams(type);
        data.action = 'wpat_logs_export';
        data.check = 1;
        post(data).done(function (resp) {
            if (!resp || !resp.success) {
                toast(responseError(resp, str('error')), true);
                return;
            }
            if (!resp.data || !resp.data.rows) {
                toast(str('exportEmpty'));
                return;
            }
            submitExport(type);
        }).fail(function (xhr) {
            toast(xhrError(xhr, str('error')), true);
        }).always(function () {
            $btn.prop('disabled', false);
        });
    });

    // Limpar por tipo
    $root.on('click', '.wpat-logs-clear', function () {
        var type = typeOf(this);
        if (!type) {
            return;
        }
        var label = txt(this.getAttribute('data-label')) || type;
        if (!window.confirm(fmt(str('confirmClear'), label))) {
            return;
        }
        var $btn = $(this).prop('disabled', true);
        post({ action: 'wpat_logs_clear', type: type }).done(function (resp) {
            if (!resp || !resp.success) {
                toast(responseError(resp, str('error')), true);
                return;
            }
            toast(str('cleared'));
            if (resp.data && resp.data.stats) {
                renderStats(resp.data.stats);
            }
            state[type].page = 1;
            load(type, { refreshFilters: true });
            // A limpeza gera uma entrada "Logs limpos" em Atividades.
            if (type !== 'activity' && state.activity.loaded) {
                load('activity', { refreshFilters: true });
            }
        }).fail(function (xhr) {
            toast(xhrError(xhr, str('error')), true);
        }).always(function () {
            $btn.prop('disabled', false);
        });
    });

    // ============================================================
    // Modal de detalhes
    // ============================================================

    var $modal = $root.find('.wpat-logs-modal');
    var $modalBody = $modal.find('.wpat-logs-modal-body');
    var $modalTitle = $modal.find('#wpat-logs-modal-title');
    var modalSeq = 0;
    var lastFocus = null;

    function openModal() {
        lastFocus = document.activeElement;
        $modalTitle.text(str('details'));
        $modalBody.empty().append(muted(str('loading')));
        $modal.prop('hidden', false);
        $('body').addClass('wpat-logs-modal-open');
        $modal.find('.wpat-logs-modal-dialog').trigger('focus');
    }

    function closeModal() {
        modalSeq++;
        $modal.prop('hidden', true);
        $modalBody.empty(); // remove o iframe do e-mail (e qualquer carregamento dele)
        $('body').removeClass('wpat-logs-modal-open');
        if (lastFocus && document.body.contains(lastFocus)) {
            $(lastFocus).trigger('focus');
        }
    }

    function userText(entry) {
        var user = txt(entry.user);
        return entry.role ? user + ' (' + txt(entry.role) + ')' : user;
    }

    /**
     * Corpo HTML do e-mail num iframe sandbox="" (sem scripts, sem formulários,
     * sem popups, origem opaca). A CSP no topo do srcdoc bloqueia recursos
     * externos por padrão: abrir um e-mail no log não deve disparar pixel de
     * rastreamento nem vazar o IP de quem está auditando.
     */
    function mailFrame(html, allowRemote) {
        var csp = "default-src 'none'; style-src 'unsafe-inline'; img-src data:" +
            (allowRemote ? ' https: http:' : '') + '; font-src data:' + (allowRemote ? ' https:' : '');
        var iframe = document.createElement('iframe');
        iframe.className = 'wpat-logs-mail-frame';
        iframe.setAttribute('sandbox', '');
        iframe.setAttribute('referrerpolicy', 'no-referrer');
        iframe.setAttribute('title', str('fieldBody'));
        iframe.srcdoc = '<meta http-equiv="Content-Security-Policy" content="' + csp + '">' + txt(html);
        return iframe;
    }

    function renderMailBody(mail) {
        var $section = $('<div class="wpat-logs-mail-body"></div>');
        $section.append($('<h4></h4>').text(str('fieldBody')));
        if (!mail.body_stored) {
            $section.append(muted(str('bodyNotStored')));
            return $section;
        }
        if (mail.body_truncated) {
            $section.append($('<p class="wpat-logs-hint"></p>').text(str('bodyTruncated')));
        }
        if (mail.is_html) {
            var frame = mailFrame(mail.body, false);
            var $bar = $('<div class="wpat-logs-mail-bar"></div>');
            var $show = $('<button type="button" class="wpat-logs-btn wpat-logs-btn-small"></button>').text(str('remoteShow'));
            $show.on('click', function () {
                var next = mailFrame(mail.body, true);
                frame.parentNode.replaceChild(next, frame);
                frame = next;
                $bar.remove();
            });
            $bar.append($('<span class="wpat-logs-hint"></span>').text(str('remoteBlocked')), $show);
            $section.append($bar, frame);
        } else {
            $section.append($('<pre class="wpat-logs-pre wpat-logs-mail-text"></pre>').text(txt(mail.body)));
        }
        return $section;
    }

    function renderEntry(entry) {
        var $dl = $('<dl class="wpat-logs-dl"></dl>');
        function add(label, value, cls) {
            if (value === '' || value === null || value === undefined) {
                return;
            }
            var $dd = $('<dd></dd>');
            if (value && value.jquery) {
                $dd.append(value);
            } else {
                $dd.text(txt(value));
            }
            if (cls) {
                $dd.addClass(cls);
            }
            $dl.append($('<dt></dt>').text(label), $dd);
        }

        $modalTitle.text(txt(entry.action_label) || str('details'));
        $modalBody.empty();

        if (entry.type === 'error') {
            add(str('fieldLastSeen'), entry.last_seen);
            add(str('fieldFirstSeen'), entry.first_seen);
            add(str('fieldCount'), num(entry.count || 1));
            add(str('fieldLevel'), cellLevel(entry));
            add(str('fieldMessage'), entry.message, 'is-pre');
            add(str('fieldFile'), fileLine(entry), 'is-code');
            add(str('fieldComponent'), entry.component);
            add(str('fieldUrl'), entry.url, 'is-code');
            add(str('fieldUser'), userText(entry));
            add(str('fieldIp'), entry.ip);
        } else if (entry.type === 'email') {
            var mail = entry.email || {};
            add(str('fieldDate'), entry.date);
            add(str('fieldStatus'), cellStatus(entry));
            add(str('fieldFrom'), mail.from);
            add(str('fieldTo'), (mail.to || []).join(', '));
            add(str('fieldSubject'), entry.subject);
            add(str('fieldError'), mail.error, 'is-error');
            add(str('fieldAttach'), (mail.attachments || []).join(', '));
            add(str('fieldUser'), userText(entry));
            add(str('fieldIp'), entry.ip);
        } else {
            add(str('fieldDate'), entry.date);
            add(str('fieldUser'), userText(entry));
            add(str('fieldIp'), entry.ip);
            add(str('fieldAction'), cellAction(entry));
            add(str('fieldLevel'), cellLevel(entry));
            add(str('fieldObject'), cellObject(entry));
            add(str('fieldMessage'), entry.message, 'is-pre');
        }
        $modalBody.append($dl);

        if (entry.type === 'email') {
            var m = entry.email || {};
            if (m.headers && m.headers.length) {
                $modalBody.append(
                    $('<h4></h4>').text(str('fieldHeaders')),
                    $('<pre class="wpat-logs-pre"></pre>').text(m.headers.join('\n'))
                );
            }
            $modalBody.append(renderMailBody(m));
            return;
        }

        var ctx = entry.context;
        if (ctx && typeof ctx === 'object' && Object.keys(ctx).length) {
            $modalBody.append(
                $('<h4></h4>').text(str('fieldContext')),
                $('<pre class="wpat-logs-pre"></pre>').text(JSON.stringify(ctx, null, 2))
            );
        }
    }

    $root.on('click', '.wpat-logs-view', function () {
        var id = parseInt(this.getAttribute('data-id'), 10) || 0;
        if (!id) {
            return;
        }
        var seq = ++modalSeq;
        openModal();
        post({ action: 'wpat_logs_get_entry', id: id }).done(function (resp) {
            if (seq !== modalSeq) {
                return;
            }
            if (!resp || !resp.success || !resp.data || !resp.data.entry) {
                $modalBody.empty().append(muted(responseError(resp, str('loadError'))));
                return;
            }
            renderEntry(resp.data.entry);
        }).fail(function (xhr) {
            if (seq !== modalSeq) {
                return;
            }
            $modalBody.empty().append(muted(xhrError(xhr, str('loadError'))));
        });
    });

    $modal.on('click', '[data-wpat-logs-close]', closeModal);
    $(document).on('keydown', function (e) {
        if ((e.key === 'Escape' || e.key === 'Esc') && !$modal.prop('hidden')) {
            closeModal();
        }
    });

    // ============================================================
    // Configurações (auto-save)
    // ============================================================

    var $settings = $root.find('.wpat-logs-settings');
    var saveTimer = null;
    var saving = false;
    var savePending = false;

    function settingInputs() {
        return $settings.find('[data-wpat-logs-setting]');
    }

    function collectSettings() {
        var out = {};
        settingInputs().each(function () {
            var key = this.getAttribute('data-wpat-logs-setting');
            out[key] = this.type === 'checkbox' ? (this.checked ? '1' : '0') : txt(this.value);
        });
        return out;
    }

    /** Sub-opções ficam esmaecidas quando o toggle pai está desligado (mas continuam editáveis). */
    function syncDependents() {
        $settings.find('[data-wpat-logs-parent]').each(function () {
            var parentKey = this.getAttribute('data-wpat-logs-parent');
            var on = settingInputs().filter(function () {
                return this.getAttribute('data-wpat-logs-setting') === parentKey;
            }).is(':checked');
            $(this).toggleClass('is-disabled', !on);
        });
    }

    /** Só números voltam do servidor diferentes do enviado (clamp de faixa). */
    function applyNumbers(settings) {
        settingInputs().each(function () {
            var key = this.getAttribute('data-wpat-logs-setting');
            if (this.type === 'checkbox' || this === document.activeElement) {
                return;
            }
            if (settings && Object.prototype.hasOwnProperty.call(settings, key)) {
                this.value = txt(settings[key]);
            }
        });
    }

    function renderStats(stats) {
        var text;
        if (!stats || !(parseInt(stats.total, 10) > 0)) {
            text = str('statsEmpty');
        } else {
            text = fmt(str('statsLine'), num(stats.activity), num(stats.email), num(stats.error), num(stats.error_occurrences));
            if (stats.oldest) {
                text += ' · ' + fmt(str('statsOldest'), txt(stats.oldest));
            }
        }
        $root.find('.wpat-logs-stats').text(text);
    }

    function saveSettings() {
        if (saving) {
            // Mudança durante um save em voo: salva de novo no fim, com o estado final.
            savePending = true;
            return;
        }
        saving = true;
        post({ action: 'wpat_logs_save_settings', settings: collectSettings() }).done(function (resp) {
            if (!resp || !resp.success) {
                toast(responseError(resp, str('saveError')), true);
                return;
            }
            if (!savePending && resp.data) {
                applyNumbers(resp.data.settings);
            }
            if (resp.data && resp.data.stats) {
                renderStats(resp.data.stats);
            }
            toast(str('saved'));
        }).fail(function (xhr) {
            toast(xhrError(xhr, str('saveError')), true);
        }).always(function () {
            saving = false;
            if (savePending) {
                savePending = false;
                saveSettings();
            }
        });
    }

    $settings.on('change', '[data-wpat-logs-setting]', function () {
        syncDependents();
        clearTimeout(saveTimer);
        saveTimer = setTimeout(saveSettings, 400);
    });

    // Enter num campo numérico confirma (dispara change) em vez de não fazer nada.
    $settings.on('keydown', 'input[type="number"][data-wpat-logs-setting]', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            $(this).trigger('change');
        }
    });

    // ============================================================
    // Sub-abas
    // ============================================================

    function activate(tab, updateHash) {
        if (TAB_KEYS.indexOf(tab) === -1) {
            tab = 'activity';
        }
        $root.find('.wpat-logs-tab').each(function () {
            var on = this.getAttribute('data-tab') === tab;
            $(this).toggleClass('is-active', on)
                .attr('aria-selected', on ? 'true' : 'false')
                .attr('tabindex', on ? '0' : '-1');
        });
        $root.find('.wpat-logs-panel').each(function () {
            this.hidden = this.getAttribute('data-panel') !== tab;
        });
        if (LIST_TYPES.indexOf(tab) !== -1 && !state[tab].loaded) {
            load(tab);
        }
        if (updateHash && window.history && window.history.replaceState) {
            try {
                window.history.replaceState(null, '', '#' + HASH_PREFIX + tab);
            } catch (e) {
                // Sem history API: segue sem lembrar a sub-aba.
            }
        }
    }

    $root.on('click', '.wpat-logs-tab', function () {
        activate(this.getAttribute('data-tab'), true);
    });

    // Setas ←/→ entre as sub-abas (padrão de tablist acessível).
    $root.on('keydown', '.wpat-logs-tab', function (e) {
        if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') {
            return;
        }
        var $tabs = $root.find('.wpat-logs-tab');
        var index = $tabs.index(this) + (e.key === 'ArrowRight' ? 1 : -1);
        var next = $tabs.get((index + $tabs.length) % $tabs.length);
        e.preventDefault();
        activate(next.getAttribute('data-tab'), true);
        next.focus();
    });

    // ============================================================
    // Init
    // ============================================================

    syncDependents();
    var initial = (window.location.hash || '').replace(/^#/, '');
    activate(initial.indexOf(HASH_PREFIX) === 0 ? initial.slice(HASH_PREFIX.length) : 'activity', false);

})(jQuery);
