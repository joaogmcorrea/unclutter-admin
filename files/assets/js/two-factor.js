/**
 * Unclutter Admin — Verificação em duas etapas (2FA)
 *
 * Um arquivo, três telas (detectadas pelo DOM):
 *  1. Login (wp-login.php?action=wpat_2fa): QR da configuração forçada, copiar/baixar
 *     códigos de recuperação, teclado numérico no campo do código.
 *  2. Perfil (profile.php / user-edit.php): ativar, reconfigurar, desativar, gerar
 *     códigos, esquecer dispositivos e "Redefinir 2FA" (admin em outro usuário).
 *  3. Aba Segurança do plugin: auto-save das configurações (AJAX próprio).
 *
 * JS puro (sem jQuery): a tela de login do WP não carrega jQuery.
 * SEGURANÇA: tudo que vem do servidor entra no DOM por textContent/atributos; o único
 * innerHTML é o SVG gerado localmente pelo wpatQR (só <rect>/<path> numéricos).
 *
 * Usa window.wpat2FA (localizado por WPAT_Two_Factor::js_config) e window.wpatQR.
 */
(function () {
    'use strict';

    var cfg = window.wpat2FA || {};
    var S = cfg.strings || {};

    // ============================================================
    // Utilitários
    // ============================================================

    function str(key) {
        return (S[key] === undefined || S[key] === null) ? '' : String(S[key]);
    }

    /** Número/data no idioma do WP (lang do <html>); tag inválida cai no padrão do navegador. */
    function localized(value) {
        try {
            return value.toLocaleString(document.documentElement.lang || undefined);
        } catch (e) {
            return value.toLocaleString();
        }
    }

    function fmt(template) {
        var args = arguments;
        var i = 0;
        return String(template).replace(/%(\d+)\$s|%s/g, function (match, pos) {
            if (pos) {
                return String(args[parseInt(pos, 10)]);
            }
            i++;
            return String(args[i]);
        });
    }

    function qs(root, selector) {
        return root.querySelector(selector);
    }

    function qsa(root, selector) {
        return Array.prototype.slice.call(root.querySelectorAll(selector));
    }

    function show(el, on) {
        if (el) {
            el.hidden = !on;
        }
    }

    /** POST no admin-ajax; sempre resolve com {success, data} (erros de rede viram success:false). */
    function post(action, data) {
        var body = new URLSearchParams();
        body.append('action', action);
        body.append('nonce', cfg.nonce || '');
        Object.keys(data || {}).forEach(function (key) {
            body.append(key, data[key]);
        });
        return fetch(cfg.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        }).then(function (resp) {
            return resp.json().catch(function () {
                return null;
            });
        }).then(function (json) {
            if (!json || typeof json !== 'object') {
                return { success: false, data: { message: str('networkError') } };
            }
            return json;
        }, function () {
            return { success: false, data: { message: str('networkError') } };
        });
    }

    function errorMessage(resp) {
        return (resp && resp.data && resp.data.message) ? String(resp.data.message) : str('networkError');
    }

    // ============================================================
    // QR + códigos de recuperação (compartilhado login/perfil)
    // ============================================================

    function renderQr(target, uri) {
        target.textContent = '';
        if (!uri) {
            return;
        }
        try {
            if (!window.wpatQR) {
                throw new Error('wpatQR ausente');
            }
            // SVG gerado localmente (só números) — nítido em qualquer zoom.
            target.innerHTML = window.wpatQR.toSvg(uri, { scale: 4, margin: 4 });
        } catch (e) {
            var p = document.createElement('p');
            p.className = 'wpat-2fa-qr-error';
            p.textContent = str('qrError');
            target.appendChild(p);
        }
    }

    function codesFrom(box) {
        return qsa(box, '.wpat-2fa-codes-list code').map(function (el) {
            return el.textContent.trim();
        });
    }

    function codesText(box) {
        var lines = [
            str('fileTitle'),
            str('fileSite') + ': ' + (box.getAttribute('data-site') || ''),
            str('fileUser') + ': ' + (box.getAttribute('data-user') || ''),
            str('fileDate') + ': ' + localized(new Date()),
            ''
        ];
        codesFrom(box).forEach(function (code, i) {
            lines.push((i + 1 < 10 ? ' ' : '') + (i + 1) + '. ' + code);
        });
        lines.push('', str('fileFooter'), '');
        return lines.join('\r\n');
    }

    function feedback(box, message) {
        var el = qs(box, '.wpat-2fa-codes-feedback');
        if (el) {
            el.textContent = message;
            clearTimeout(el._wpatTimer);
            el._wpatTimer = setTimeout(function () {
                el.textContent = '';
            }, 3000);
        }
    }

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }
        // Fallback (HTTP sem TLS: a Clipboard API só existe em contexto seguro).
        return new Promise(function (resolve, reject) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            var ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (e) {
                ok = false;
            }
            document.body.removeChild(ta);
            if (ok) {
                resolve();
            } else {
                reject();
            }
        });
    }

    function downloadText(filename, text) {
        var blob = new Blob([text], { type: 'text/plain;charset=utf-8' });
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        setTimeout(function () {
            URL.revokeObjectURL(url);
        }, 1000);
    }

    /** Nome do arquivo: "Agência Corrêa" → "agencia-correa". */
    function slug(text) {
        var s = String(text || '').toLowerCase();
        if (s.normalize) {
            s = s.normalize('NFD').replace(/[\u0300-\u036f]/g, ''); // tira acentos
        }
        s = s.replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
        return s || 'site';
    }

    /** Liga os botões Copiar/Baixar de qualquer bloco [data-wpat-2fa-codes] (delegação no document). */
    function bindCodeButtons() {
        document.addEventListener('click', function (e) {
            var target = e.target;
            if (!target || !target.closest) {
                return;
            }
            var copyBtn = target.closest('[data-wpat-2fa-copy]');
            var dlBtn = target.closest('[data-wpat-2fa-download]');
            if (!copyBtn && !dlBtn) {
                return;
            }
            var box = (copyBtn || dlBtn).closest('[data-wpat-2fa-codes]');
            if (!box) {
                return;
            }
            e.preventDefault();
            if (copyBtn) {
                copyText(codesFrom(box).join('\n')).then(function () {
                    feedback(box, str('copied'));
                }, function () {
                    feedback(box, str('copyFailed'));
                });
            } else {
                downloadText('codigos-recuperacao-' + slug(box.getAttribute('data-site')) + '.txt', codesText(box));
                feedback(box, str('downloaded'));
            }
        });
    }

    // ============================================================
    // 1. Telas do login
    // ============================================================

    function initLogin() {
        var form = document.querySelector('[data-wpat-2fa-login]');
        if (!form) {
            return;
        }
        var mode = form.getAttribute('data-wpat-2fa-login');

        qsa(form, '[data-wpat-2fa-qr]').forEach(function (el) {
            renderQr(el, el.getAttribute('data-wpat-2fa-qr'));
        });

        // Tela do código: teclado numérico por padrão (melhoria progressiva — sem JS o campo
        // aceita qualquer texto) e link para alternar para código de recuperação.
        var input = qs(form, '[data-wpat-2fa-code-input]');
        if (mode === 'verify' && input) {
            input.setAttribute('inputmode', 'numeric');
            var hint = qs(form, '.wpat-2fa-hint');
            var toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'button-link wpat-2fa-toggle-recovery';
            toggle.textContent = str('useRecovery');
            toggle.addEventListener('click', function () {
                var numeric = input.getAttribute('inputmode') === 'numeric';
                input.setAttribute('inputmode', numeric ? 'text' : 'numeric');
                toggle.textContent = numeric ? str('useApp') : str('useRecovery');
                input.focus();
            });
            if (hint) {
                hint.appendChild(document.createTextNode(' '));
                hint.appendChild(toggle);
            }
        }

        // Evita duplo envio (o código seria "reusado" e recusado na segunda tentativa).
        form.addEventListener('submit', function () {
            var btn = qs(form, '[type="submit"]');
            if (btn) {
                setTimeout(function () {
                    btn.disabled = true;
                }, 0);
            }
        });
    }

    // ============================================================
    // 2. Perfil
    // ============================================================

    function initProfile() {
        var root = document.querySelector('[data-wpat-2fa-profile]');
        if (!root) {
            return;
        }
        var mode = root.getAttribute('data-wpat-2fa-profile');
        var feedbackEl = qs(root, '[data-wpat-2fa-feedback]');
        var actions = qs(root, '[data-wpat-2fa-actions]');
        var purpose = '';
        var busy = false;

        function say(message, isError) {
            if (!feedbackEl) {
                return;
            }
            feedbackEl.textContent = message || '';
            feedbackEl.classList.toggle('is-error', !!isError);
            feedbackEl.classList.toggle('is-success', !isError && !!message);
        }

        function openPanel(name) {
            qsa(root, '[data-wpat-2fa-panel]').forEach(function (panel) {
                show(panel, panel.getAttribute('data-wpat-2fa-panel') === name);
            });
            show(actions, !name);
            say('');
            var focusable = name ? qs(root, '[data-wpat-2fa-panel="' + name + '"] input') : null;
            if (focusable) {
                focusable.value = '';
                focusable.focus();
            }
        }

        function setBusy(on, button) {
            busy = on;
            qsa(root, 'button').forEach(function (b) {
                b.disabled = on;
            });
            if (on && button) {
                say(str('working'));
            }
        }

        function showCodes(codes) {
            var list = qs(root, '[data-wpat-2fa-panel="codes"] .wpat-2fa-codes-list');
            list.textContent = '';
            (codes || []).forEach(function (code) {
                var li = document.createElement('li');
                var c = document.createElement('code');
                c.textContent = String(code);
                li.appendChild(c);
                list.appendChild(li);
            });
            openPanel('codes');
        }

        function beginEnroll(verifyValue) {
            var data = {};
            if (verifyValue !== undefined) {
                data.verify = verifyValue;
            }
            setBusy(true, true);
            post('wpat_2fa_begin_enroll', data).then(function (resp) {
                setBusy(false);
                if (!resp.success) {
                    say(errorMessage(resp), true);
                    return;
                }
                var d = resp.data || {};
                openPanel('enroll');
                renderQr(qs(root, '[data-wpat-2fa-qr-target]'), String(d.uri || ''));
                qs(root, '[data-wpat-2fa-key]').textContent = String(d.display || '');
                var acc = qs(root, '[data-wpat-2fa-account]');
                if (acc) {
                    acc.textContent = fmt(str('account'), String(d.issuer || '') + ' (' + String(d.account || '') + ')');
                }
                var input = qs(root, '[data-wpat-2fa-enroll-input]');
                if (input) {
                    input.focus();
                }
            });
        }

        function confirmEnroll() {
            var input = qs(root, '[data-wpat-2fa-enroll-input]');
            var code = (input.value || '').replace(/[\s-]+/g, '');
            if (!/^\d{6}$/.test(code)) {
                say(str('enterCode'), true);
                input.focus();
                return;
            }
            setBusy(true, true);
            post('wpat_2fa_confirm_enroll', { code: code }).then(function (resp) {
                setBusy(false);
                if (!resp.success) {
                    if (resp.data && resp.data.restart) {
                        openPanel('');
                    }
                    say(errorMessage(resp), true);
                    if (!(resp.data && resp.data.restart)) {
                        input.select();
                    }
                    return;
                }
                showCodes(resp.data && resp.data.codes);
                say(str('enabled'));
            });
        }

        function confirmVerify() {
            var input = qs(root, '[data-wpat-2fa-verify-input]');
            var value = input.value || '';
            if (!value.trim()) {
                say(str('enterVerify'), true);
                input.focus();
                return;
            }
            if (purpose === 'reconfigure') {
                beginEnroll(value);
                return;
            }
            if (purpose === 'regenerate') {
                setBusy(true, true);
                post('wpat_2fa_regenerate_codes', { verify: value }).then(function (resp) {
                    setBusy(false);
                    if (!resp.success) {
                        say(errorMessage(resp), true);
                        input.select();
                        return;
                    }
                    showCodes(resp.data && resp.data.codes);
                });
                return;
            }
            setBusy(true, true);
            post('wpat_2fa_disable', { verify: value }).then(function (resp) {
                setBusy(false);
                if (!resp.success) {
                    say(errorMessage(resp), true);
                    input.select();
                    return;
                }
                say(errorMessage(resp), false);
                window.location.reload();
            });
        }

        function simpleAction(action, confirmText, onSuccess) {
            if (confirmText && !window.confirm(confirmText)) {
                return;
            }
            setBusy(true, true);
            var data = {};
            if (mode === 'admin') {
                data.user_id = root.getAttribute('data-user-id') || '';
            }
            post(action, data).then(function (resp) {
                setBusy(false);
                if (!resp.success) {
                    say(errorMessage(resp), true);
                    return;
                }
                onSuccess(resp.data || {});
            });
        }

        root.addEventListener('click', function (e) {
            var btn = e.target && e.target.closest ? e.target.closest('[data-wpat-2fa-action]') : null;
            if (!btn || !root.contains(btn)) {
                return;
            }
            e.preventDefault();
            if (busy) {
                return;
            }
            var action = btn.getAttribute('data-wpat-2fa-action');
            switch (action) {
                case 'enable':
                    beginEnroll();
                    break;
                case 'reconfigure':
                case 'disable':
                case 'regenerate':
                    // As três exigem provar posse da conta (o servidor confere em verify_owner).
                    purpose = action;
                    openPanel('verify');
                    qs(root, '[data-wpat-2fa-verify-text]').textContent = str(action === 'disable' ? 'verifyDisable' : (action === 'regenerate' ? 'verifyRegen' : 'verifyReconfig'));
                    break;
                case 'confirm-verify':
                    confirmVerify();
                    break;
                case 'confirm-enroll':
                    confirmEnroll();
                    break;
                case 'cancel':
                    openPanel('');
                    break;
                case 'forget-devices':
                    simpleAction('wpat_2fa_forget_devices', str('confirmForget'), function (data) {
                        say(String(data.message || ''), false);
                    });
                    break;
                case 'admin-reset':
                    simpleAction('wpat_2fa_admin_reset', str('confirmReset'), function (data) {
                        var badge = qs(root, '[data-wpat-2fa-status]');
                        if (badge) {
                            badge.textContent = String(data.status || '');
                            badge.className = 'wpat-2fa-badge' + (data.key === 'pending' ? ' is-pending' : '');
                        }
                        btn.disabled = true;
                        say(String(data.message || ''), false);
                        // O detalhe ao lado do selo ("desde…", "N códigos restantes")
                        // vem do servidor; recarregar evita mostrar dado de antes do reset.
                        window.setTimeout(function () { window.location.reload(); }, 1200);
                    });
                    break;
                case 'done':
                    window.location.reload();
                    break;
            }
        });

        // Enter num campo nosso NÃO pode enviar o formulário do perfil inteiro.
        root.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' || !e.target || e.target.tagName !== 'INPUT') {
                return;
            }
            e.preventDefault();
            var panel = e.target.closest('[data-wpat-2fa-panel]');
            var primary = panel ? qs(panel, '.button-primary[data-wpat-2fa-action]') : null;
            if (primary) {
                primary.click();
            }
        });

        // Veio do bloqueio pós-prazo (?wpat_2fa_required=1#wpat-2fa): já destaca a seção.
        if (/[?&]wpat_2fa_required=1/.test(window.location.search)) {
            root.classList.add('is-highlighted');
        }
    }

    // ============================================================
    // 3. Aba Segurança — configurações
    // ============================================================

    function initSettings() {
        var root = document.getElementById('wpat-2fa-settings');
        if (!root || !cfg.ajaxUrl) {
            return;
        }
        var ownRoles = [];
        try {
            ownRoles = JSON.parse(root.getAttribute('data-wpat-2fa-own-roles') || '[]') || [];
        } catch (e) {
            ownRoles = [];
        }
        var selfActive = root.getAttribute('data-wpat-2fa-self-active') === '1';
        var timer = null;
        var saving = false;
        var pending = false;

        function toast(message, isError) {
            var t = document.getElementById('wpat-toast');
            if (!t) {
                // Dentro do .wpat-wrap para herdar --wpat-accent (o #wpat-toast usa a variável).
                t = document.createElement('div');
                t.id = 'wpat-toast';
                (root.closest('.wpat-wrap') || document.body).appendChild(t);
            }
            t.textContent = message;
            t.classList.toggle('wpat-2fa-toast-error', !!isError);
            t.classList.add('show');
            clearTimeout(t._wpatTimer);
            t._wpatTimer = setTimeout(function () {
                t.classList.remove('show');
            }, 2500);
        }

        function collect() {
            var out = {};
            qsa(root, '[data-wpat-2fa-setting]').forEach(function (el) {
                var key = el.getAttribute('data-wpat-2fa-setting');
                if (el.type === 'checkbox') {
                    out[key] = el.checked ? '1' : '0';
                } else if (el.type === 'radio') {
                    if (el.checked) {
                        out[key] = el.value;
                    }
                } else {
                    out[key] = el.value;
                }
            });
            // Lista separada por vírgula: array vazio some na serialização do POST.
            out.required_roles = qsa(root, '[data-wpat-2fa-role]').filter(function (el) {
                return el.checked;
            }).map(function (el) {
                return el.getAttribute('data-wpat-2fa-role');
            }).join(',');
            return out;
        }

        function syncOwnWarning() {
            var warn = qs(root, '[data-wpat-2fa-own-warning]');
            if (!warn) {
                return;
            }
            var hit = qsa(root, '[data-wpat-2fa-role]').some(function (el) {
                return el.checked && ownRoles.indexOf(el.getAttribute('data-wpat-2fa-role')) !== -1;
            });
            show(warn, hit && !selfActive);
        }

        function renderStats(stats) {
            var el = qs(root, '[data-wpat-2fa-stats]');
            if (!el || !stats) {
                return;
            }
            var active = parseInt(stats.active, 10) || 0;
            var users = active === 1 ? str('statsUsersOne') : fmt(str('statsUsersMany'), localized(active));
            el.textContent = fmt(str('statsLine'), users, localized(parseInt(stats.pending, 10) || 0));
        }

        function applyNumbers(settings) {
            qsa(root, 'input[type="number"][data-wpat-2fa-setting]').forEach(function (el) {
                var key = el.getAttribute('data-wpat-2fa-setting');
                if (el !== document.activeElement && settings && Object.prototype.hasOwnProperty.call(settings, key)) {
                    el.value = String(settings[key]);
                }
            });
        }

        function save() {
            if (saving) {
                pending = true; // mudança durante um save em voo: salva de novo no fim
                return;
            }
            saving = true;
            var settings = collect();
            var data = {};
            Object.keys(settings).forEach(function (key) {
                data['settings[' + key + ']'] = settings[key];
            });
            post('wpat_2fa_save_settings', data).then(function (resp) {
                saving = false;
                if (!resp.success) {
                    toast(errorMessage(resp) || str('saveError'), true);
                } else {
                    if (!pending) {
                        applyNumbers(resp.data && resp.data.settings);
                    }
                    renderStats(resp.data && resp.data.stats);
                    toast(str('saved'));
                }
                if (pending) {
                    pending = false;
                    save();
                }
            });
        }

        function schedule() {
            syncOwnWarning();
            clearTimeout(timer);
            timer = setTimeout(save, 400);
        }

        // stopPropagation: o admin.js tem handlers delegados no document para inputs do
        // #wpat-form; se esta seção for parar dentro dele, o evento não chega lá.
        root.addEventListener('change', function (e) {
            // "Todos" x funções: o master marca/desmarca todas; cada função mantém o
            // master igual a "todas marcadas". Antes do schedule(): o save lê o estado final.
            if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-wpat-2fa-role-all')) {
                qsa(root, '[data-wpat-2fa-role]').forEach(function (el) {
                    el.checked = e.target.checked;
                });
            } else if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-wpat-2fa-role')) {
                var all = qs(root, '[data-wpat-2fa-role-all]');
                var boxes = qsa(root, '[data-wpat-2fa-role]');
                if (all) {
                    all.checked = boxes.length > 0 && boxes.every(function (el) { return el.checked; });
                }
            }
            if (e.target && (e.target.hasAttribute('data-wpat-2fa-setting') || e.target.hasAttribute('data-wpat-2fa-role'))) {
                e.stopPropagation();
                schedule();
            }
        });
        root.addEventListener('input', function (e) {
            if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-wpat-2fa-setting')) {
                e.stopPropagation();
            }
        });
        root.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && e.target && e.target.type === 'number') {
                e.preventDefault();
                e.target.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });

        syncOwnWarning();
    }

    function init() {
        bindCodeButtons();
        initLogin();
        initProfile();
        initSettings();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
