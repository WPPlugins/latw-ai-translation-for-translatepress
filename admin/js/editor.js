/**
 * LATW AI Translation — TranslatePress editor integration.
 *
 * TranslatePress's editors are a compiled Vue application with no hook API,
 * so this script watches the DOM and adds a "Translate with AI" button next
 * to every translation field it recognises. The selectors below are not a
 * public TranslatePress API. When a release renames them the script finds
 * nothing and does nothing: no button, no error, the editor unaffected.
 * Everything that touches the page is wrapped so it can never throw into
 * TranslatePress's own code.
 *
 * Markup relied on (TranslatePress 3.x):
 *   #trp-translation-section            the translation panel
 *     > div#trp-language-{locale}       one block per language, source first
 *       .translation-input              one per string being edited
 *         .trp-translation-input-parent
 *           textarea|input.trp-translation-input
 *       .trp-translation-input-footer[data-dictionary-entry]   the entry JSON
 */
(function () {
    'use strict';

    var data = (window.trp_editor_data && window.trp_editor_data.latwaitt) || window.latwaittEditor;

    if (!data || !data.enabled) {
        return;
    }

    var i18n = data.i18n || {};
    var BUTTON_CLASS = 'latwaitt-editor-ai-btn';
    var LANG_PREFIX = 'trp-language-';

    /* ------------------------------------------------------------------
     * Translate with AI button
     * ------------------------------------------------------------------ */

    function languageBlocks(section) {
        var out = [];
        var children = section.querySelectorAll('[id^="' + LANG_PREFIX + '"]');
        for (var i = 0; i < children.length; i++) {
            out.push(children[i]);
        }
        return out;
    }

    function inputOf(wrapper) {
        return wrapper.querySelector('textarea.trp-translation-input, input.trp-translation-input');
    }

    /**
     * The dictionary entry TranslatePress rendered for the string a field
     * belongs to, or null.
     */
    function entryFor(wrapper, block) {
        var footers = block.querySelectorAll('.trp-translation-input-footer[data-dictionary-entry]');
        var wrappers = block.querySelectorAll('.translation-input');
        var index = Array.prototype.indexOf.call(wrappers, wrapper);
        var footer = footers[index] || null;

        if (!footer) {
            return null;
        }

        try {
            return JSON.parse(footer.getAttribute('data-dictionary-entry'));
        } catch (e) {
            return null;
        }
    }

    /**
     * The original text: the matching field of the source-language block,
     * falling back to the entry's `original`.
     */
    function originalFor(wrapper, block, sourceBlock, entry) {
        var index = Array.prototype.indexOf.call(block.querySelectorAll('.translation-input'), wrapper);
        var sourceWrapper = sourceBlock.querySelectorAll('.translation-input')[index];
        var sourceInput = sourceWrapper ? inputOf(sourceWrapper) : null;

        if (sourceInput && sourceInput.value) {
            return sourceInput.value;
        }

        return entry && typeof entry.original === 'string' ? entry.original : '';
    }

    function setBusy(button, busy) {
        button.disabled = busy;
        button.textContent = busy ? (i18n.working || '…') : (i18n.button || 'AI');
    }

    /**
     * A message under the button instead of a browser alert(), which would
     * freeze the whole editor until it was clicked away. One per button; a
     * new message or the next click replaces it.
     *
     * @param {Element} button
     * @param {string}  message Plain text.
     * @param {string}  type    'error' or 'success'.
     */
    function say(button, message, type) {
        try {
            var parent = button.parentNode;
            if (!parent) {
                return;
            }
            var old = parent.querySelector('.latwaitt-editor-msg');
            if (old) {
                old.parentNode.removeChild(old);
            }
            if (!message) {
                return;
            }
            var el = document.createElement('div');
            el.className = 'latwaitt-editor-msg latwaitt-editor-msg-' + type;
            el.setAttribute('role', type === 'error' ? 'alert' : 'status');
            el.textContent = message;
            button.insertAdjacentElement('afterend', el);
        } catch (e) {
            // A message must never break the editor.
        }
    }

    function translate(button, input, original, lang, type) {
        say(button, '', 'success');

        if (!data.has_key) {
            say(button, i18n.noKey || i18n.failed, 'error');
            return;
        }

        var body = new FormData();
        body.append('action', 'latwaitt_translate_editor_string');
        body.append('nonce', data.nonce);
        body.append('original', original);
        body.append('target_lang', lang);
        body.append('type', type);

        setBusy(button, true);

        fetch(data.ajax_url, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                setBusy(button, false);

                if (!json || !json.success || !json.data || typeof json.data.translation !== 'string') {
                    say(button, (json && json.data && json.data.message) || i18n.failed, 'error');
                    return;
                }

                input.value = json.data.translation;
                // Vue listens for input events; without one it keeps its old
                // value and TranslatePress's Save would store that instead.
                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.focus();
                say(button, i18n.done, 'success');
            })
            .catch(function () {
                setBusy(button, false);
                say(button, i18n.failed, 'error');
            });
    }

    function addButtons() {
        var section = document.getElementById('trp-translation-section');
        if (!section) {
            return;
        }

        var blocks = languageBlocks(section);
        if (blocks.length < 2) {
            return;
        }

        var sourceBlock = blocks[0];

        for (var b = 1; b < blocks.length; b++) {
            var block = blocks[b];
            var lang = block.id.substring(LANG_PREFIX.length);
            var wrappers = block.querySelectorAll('.translation-input');

            for (var w = 0; w < wrappers.length; w++) {
                var wrapper = wrappers[w];
                var input = inputOf(wrapper);

                if (!input || input.readOnly || wrapper.querySelector('.' + BUTTON_CLASS)) {
                    continue;
                }

                var entry = entryFor(wrapper, block);
                var type = entry && entry.type === 'gettext' ? 'gettext' : 'regular';

                // Slugs and media URLs are TranslatePress's own business.
                if (entry && entry.type && entry.type !== 'regular' && entry.type !== 'gettext') {
                    continue;
                }
                if (input.classList.contains('trp-input-media')) {
                    continue;
                }

                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'button ' + BUTTON_CLASS;
                setBusy(button, false);

                (function (btn, field, wrap, blk, lng, typ, ent) {
                    btn.addEventListener('click', function (event) {
                        event.preventDefault();
                        var original = originalFor(wrap, blk, sourceBlock, ent);
                        if (original) {
                            translate(btn, field, original, lng, typ);
                        }
                    });
                })(button, input, wrapper, block, lang, type, entry);

                wrapper.appendChild(button);
            }
        }
    }

    /* ------------------------------------------------------------------
     * String Translation bulk action
     *
     * TranslatePress follows every bulk action with its "entries were
     * deleted" alert, whatever the action was. The request for ours is
     * recognised on its way out and the alert that follows it carries our
     * own message instead.
     * ------------------------------------------------------------------ */

    var pendingAlert = null;

    function watchBulkRequests() {
        if (!data.bulkAction || !window.XMLHttpRequest || typeof FormData === 'undefined') {
            return;
        }

        var prefix = 'trp_string_translation_' + data.bulkAction + '_';
        var nativeSend = XMLHttpRequest.prototype.send;
        var nativeAlert = window.alert;

        XMLHttpRequest.prototype.send = function (body) {
            try {
                if (body instanceof FormData && typeof body.get === 'function') {
                    var action = body.get('action');
                    if (typeof action === 'string' && action.indexOf(prefix) === 0) {
                        this.addEventListener('load', function () {
                            var message = i18n.bulkFailed;
                            try {
                                var json = JSON.parse(this.responseText);
                                if (json && json.data && json.data.message) {
                                    message = json.data.message;
                                } else if (json && json.success) {
                                    message = i18n.bulkDone;
                                }
                            } catch (e) {
                                message = this.status === 400 ? i18n.bulkBadType : i18n.bulkFailed;
                            }

                            if (this.status >= 400) {
                                // TranslatePress shows nothing for a failed
                                // request; say what happened ourselves.
                                nativeAlert.call(window, message);
                            } else {
                                pendingAlert = message;
                            }
                        });
                    }
                }
            } catch (e) {
                // Never stand between TranslatePress and its own request.
            }

            return nativeSend.apply(this, arguments);
        };

        window.alert = function (message) {
            if (pendingAlert !== null) {
                var ours = pendingAlert;
                pendingAlert = null;
                return nativeAlert.call(window, ours);
            }
            return nativeAlert.apply(window, arguments);
        };
    }

    /* ------------------------------------------------------------------
     * Boot
     * ------------------------------------------------------------------ */

    var scheduled = false;

    function schedule() {
        if (scheduled) {
            return;
        }
        scheduled = true;
        window.requestAnimationFrame(function () {
            scheduled = false;
            try {
                addButtons();
            } catch (e) {
                // Markup we do not recognise: no button, no noise.
            }
        });
    }

    function boot() {
        try {
            watchBulkRequests();
        } catch (e) {
            // As above.
        }

        if (typeof MutationObserver === 'undefined' || !document.body) {
            return;
        }

        new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true });
        schedule();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
