/**
 * Admin JavaScript for LATW AI Translation for TranslatePress
 */
(function($) {
    'use strict';

    $(document).ready(function() {
        // ========================================
        // REVIEW NOTICE DISMISS
        // ========================================

        // "Maybe later" and the X hide the current milestone only; the next
        // milestone takes over when it falls due. "Don't show again" stops the
        // notices for good. Following the review link itself changes nothing —
        // we cannot tell whether a review was actually left, so the admin stays
        // in control of when the asking stops.
        function latwaittDismissReview($notice, mode) {
            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_dismiss_review_notice',
                    _wpnonce: latwaittAdmin.nonce,
                    stage: $notice.data('stage'),
                    mode: mode
                }
            });
        }

        $(document).on('click', '.latwaitt-review-notice .latwaitt-review-later', function(e) {
            e.preventDefault();
            var $notice = $(this).closest('.latwaitt-review-notice');
            latwaittDismissReview($notice, 'later');
            $notice.fadeOut(200, function() {
                $(this).remove();
            });
        });

        $(document).on('click', '.latwaitt-review-notice .latwaitt-review-never', function(e) {
            e.preventDefault();
            var $notice = $(this).closest('.latwaitt-review-notice');
            latwaittDismissReview($notice, 'never');
            $notice.fadeOut(200, function() {
                $(this).remove();
            });
        });

        // ========================================
        // UPGRADE BANNER DISMISS
        // ========================================
        $('#latwaitt-dismiss-upgrade-banner').on('click', function(e) {
            e.preventDefault();
            var $banner = $('#latwaitt-upgrade-banner');

            // Fade out banner
            $banner.fadeOut(300);

            // Save dismissed state via AJAX
            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_dismiss_upgrade_banner',
                    _wpnonce: latwaittAdmin.nonce
                }
            });
        });

        // Translations Panel - Select All Posts
        $('.latwaitt-select-all-posts').on('change', function() {
            var postType = $(this).data('post-type');
            var checked = $(this).is(':checked');
            // Skip disabled rows — a row an add-on marks as blocked must not
            // be swept up by "select all".
            $('.latwaitt-select-post[data-post-type="' + postType + '"]')
                .not(':disabled')
                .prop('checked', checked);
        });

        // Translations Panel - Select All Languages for a post
        $('.latwaitt-select-all-langs').on('change', function() {
            var postId = $(this).data('post-id');
            var checked = $(this).is(':checked');
            // Skip disabled boxes — a language with an in-flight job must not
            // be swept up by "all languages".
            $('.latwaitt-select-lang[data-post-id="' + postId + '"]')
                .not(':disabled')
                .prop('checked', checked);
        });

        // Translations Panel - Individual language checkbox changed
        $('.latwaitt-select-lang').on('change', function() {
            var postId = $(this).data('post-id');
            var $allLangsCheckbox = $('.latwaitt-select-all-langs[data-post-id="' + postId + '"]');

            // Update "All Languages" from the boxes the user can actually tick.
            var $enabledLangs = $('.latwaitt-select-lang[data-post-id="' + postId + '"]').filter(':not(:disabled)');
            var allChecked = $enabledLangs.length > 0 && $enabledLangs.length === $enabledLangs.filter(':checked').length;
            $allLangsCheckbox.prop('checked', allChecked);
        });

        // Translations Panel - Translate Single Post
        $('.latwaitt-translate-single').on('click', function(e) {
            e.preventDefault();
            var $button = $(this);
            var postId = $button.data('post-id');
            var selectedLangs = getSelectedLanguagesForPost(postId);

            if (selectedLangs.length === 0) {
                latwaittNotice(latwaittText('selectLanguage', 'Select at least one language to translate.'), 'warning', $button);
                return;
            }

            queueTranslations([postId], selectedLangs, $button, false);
        });

        /**
         * Text from latwaittAdmin.i18n, or the English fallback when the key
         * is missing (an add-on replacing the object, a cached old script).
         */
        function latwaittText(key, fallback) {
            return (latwaittAdmin.i18n && latwaittAdmin.i18n[key]) ? latwaittAdmin.i18n[key] : fallback;
        }

        /**
         * Ask in the plugin's own dialog (confirm.js) instead of the
         * browser's confirm() box. Resolves true when confirmed. The
         * browser's box is only the fallback for a script that did not load.
         *
         * @param {string} message
         * @param {jQuery} $trigger Element that asked; its text labels the
         *                          confirming button and it gets the focus back.
         * @param {Object} options  latwaittConfirm options (danger, confirm, cancel).
         * @return {Promise<boolean>}
         */
        function latwaittAsk(message, $trigger, options) {
            var opts = $.extend({ trigger: $trigger && $trigger.length ? $trigger[0] : undefined }, options || {});
            return window.latwaittConfirm
                ? window.latwaittConfirm(message, opts)
                : Promise.resolve(window.confirm(message)); // phpcs:ignore -- fallback only
        }

        // For the add-on's scripts, which load after this one.
        window.latwaittNotice = latwaittNotice;

        /**
         * Show a WordPress-style notice instead of alert().
         *
         * alert() blocks the whole tab until it is clicked away — browser
         * automation included — so messages go on the page. Inside a modal
         * the notice goes to the top of the modal, where the user is looking;
         * elsewhere under the screen heading. One JS notice at a time.
         *
         * @param {string} message Plain text; never parsed as HTML.
         * @param {string} type    success | error | warning | info
         * @param {jQuery} $near   Element the message is about (optional).
         */
        function latwaittNotice(message, type, $near) {
            var $notice = $('<div class="notice is-dismissible latwaitt-js-notice"><p></p></div>')
                .addClass('notice-' + (type || 'info'));
            $notice.find('p').text(message);

            $('.latwaitt-js-notice').remove();

            var $modalBody = ($near && $near.length) ? $near.closest('.latwaitt-modal-body') : $();
            if ($modalBody.length) {
                $modalBody.prepend($notice.addClass('inline'));
                $modalBody.scrollTop(0);
            } else {
                // Sticky below the admin bar (confirm.css), so it is in view
                // wherever the page was scrolled to.
                var $wrap = $('.wrap').first();
                var $anchor = $wrap.find('.wp-header-end').first();
                if (!$anchor.length) {
                    $anchor = $wrap.find('h1').first();
                }
                if ($anchor.length) {
                    $anchor.after($notice);
                } else {
                    $wrap.prepend($notice);
                }
            }

            // Core's common.js adds the dismiss button to notices it is told about.
            $(document).trigger('wp-notice-added');
        }

        /**
         * The server's own message when it sent one, otherwise the fallback.
         */
        function latwaittResponseMessage(response, key, fallback) {
            return (response && response.data && response.data.message)
                ? response.data.message
                : latwaittText(key, fallback);
        }

        /**
         * Message for a request that never got a JSON answer.
         */
        function latwaittRequestFailed(error, status) {
            return latwaittText('requestFailed', 'The request failed: %s').replace('%s', error || status || '?');
        }

        /**
         * Reload the screen and show the server's message once it is back.
         * The message survives the reload in sessionStorage; when storage is
         * unavailable the reload still happens, just without the notice.
         */
        function latwaittReloadWithNotice(message) {
            if (message) {
                try {
                    window.sessionStorage.setItem('latwaittNotice', message);
                } catch (err) {}
            }
            location.reload();
        }

        (function() {
            var message = null;
            try {
                message = window.sessionStorage.getItem('latwaittNotice');
                window.sessionStorage.removeItem('latwaittNotice');
            } catch (err) {}
            if (message) {
                latwaittNotice(message, 'success');
            }
        })();

        /**
         * Bring the Active Translation Queue up to date without reloading.
         *
         * A reload waits for a PHP worker the just-queued job may be holding,
         * so the tab can sit blank. Instead the screen is fetched in the
         * background and only its queue section is swapped in — the rest of
         * the page, and whatever the user is doing on it, is left alone. A
         * failed fetch is harmless: the queue shows on the next visit.
         */
        function latwaittRefreshQueue() {
            $.ajax({ url: window.location.href, type: 'GET', dataType: 'html' }).done(function(html) {
                var $fresh = $('<div>').append($.parseHTML(html)).find('.latwaitt-queue-section').first();
                var $current = $('.latwaitt-queue-section').first();

                if ($current.length) {
                    if ($fresh.length) {
                        $current.replaceWith($fresh);
                    } else {
                        $current.remove();
                    }
                } else if ($fresh.length) {
                    // Same place the partial sits in the view: above the tabs.
                    var $anchor = $('.nav-tab-wrapper').first();
                    if ($anchor.length) {
                        $anchor.before($fresh);
                    } else {
                        $('.wrap').first().find('.wp-header-end').first().after($fresh);
                    }
                }
            });
        }

        /**
         * Which "Translate Again" the modal is set to: 'machine' replaces
         * machine translations and keeps hand corrections, 'keep_latw' keeps
         * the ones LATW made as well, 'all' replaces every string. Sent as
         * again_scope; the handler reads anything else as 'machine'.
         */
        function retranslateScope() {
            var value = $('#latwaitt-retranslate-scope').val();
            return value === 'all' || value === 'keep_latw' ? value : 'machine';
        }

        /**
         * The confirmation says what "Translate Again" is about to replace —
         * hand corrections or not — for the modal's single-row action and
         * its "Translate Selected" alike.
         */
        function confirmTranslateAgain(count, $button) {
            var scope = retranslateScope();
            var text = scope === 'all'
                ? latwaittText('againConfirm', 'Translate %d page(s) again from scratch? Every string of the page is replaced in the selected languages, including translations you corrected by hand.')
                : (scope === 'keep_latw'
                    ? latwaittText('againConfirmKeepLatw', 'Translate %d page(s) again? Machine translations of the page are replaced in the selected languages, except the ones made with LATW. Translations you corrected by hand are kept.')
                    : latwaittText('againConfirmMachine', 'Translate %d page(s) again? Every machine translation of the page is replaced in the selected languages. Translations you corrected by hand are kept.'));

            return latwaittAsk(text.replace('%d', count), $button);
        }

        /**
         * Cells an extension wants in front of the modal table's own.
         *
         * The Translate Again modal builds its table here rather than in PHP,
         * so the hooks around it are events rather than actions. A listener
         * pushes finished HTML onto payload.cells; nothing listening means no
         * extra column, which is what this plugin renders on its own.
         *
         * The PHP side of the same table uses
         * latwaitt_translations_table_header and
         * latwaitt_translations_table_row.
         */
        function latwaittExtraCells(event, payload) {
            payload.cells = [];
            $(document).trigger(event, [payload]);

            return payload.cells.join('');
        }

        // Translations Panel - Translate Selected
        $('.latwaitt-translate-selected').on('click', function(e) {
            e.preventDefault();
            var $button = $(this);
            var postType = $button.data('post-type');
            var $selected = $('.latwaitt-select-post[data-post-type="' + postType + '"]:checked');

            if ($selected.length === 0) {
                latwaittNotice(latwaittText('selectPage', 'Select at least one page to translate.'), 'warning', $button);
                return;
            }

            var postIds = [];
            var allSelectedLangs = [];
            $selected.each(function() {
                var postId = $(this).val();
                postIds.push(postId);

                $.each(getSelectedLanguagesForPost(postId), function(i, lang) {
                    if (allSelectedLangs.indexOf(lang) === -1) {
                        allSelectedLangs.push(lang);
                    }
                });
            });

            if (allSelectedLangs.length === 0) {
                latwaittNotice(latwaittText('selectLanguage', 'Select at least one language to translate.'), 'warning', $button);
                return;
            }

            latwaittAsk(latwaittText('queueConfirm', 'Queue %d page(s) for translation?').replace('%d', postIds.length), $button).then(function(ok) {
                if (ok) {
                    queueTranslations(postIds, allSelectedLangs, $button, false);
                }
            });
        });

        /**
         * Get selected languages for a specific post
         */
        function getSelectedLanguagesForPost(postId) {
            var selectedLangs = [];
            $('.latwaitt-select-lang[data-post-id="' + postId + '"]:checked').each(function() {
                selectedLangs.push($(this).data('lang-code'));
            });
            return selectedLangs;
        }

        /**
         * Mark one language as in-flight: block the box so the same job cannot be
         * sent twice, and show the language as queued. Its previous state icon
         * comes back if the request fails (unmarkLanguageQueued).
         */
        function markLanguageQueued($checkbox) {
            $checkbox.prop('disabled', true).prop('checked', false);

            var $label = $checkbox.closest('.latwaitt-lang-checkbox-label');
            $label.addClass('latwaitt-lang-disabled');

            var $state = $label.find('.latwaitt-lang-state');
            if ($state.length) {
                $state.data('latwaittPrev', $state.attr('class')).attr('class', 'latwaitt-lang-state is-queued');
            } else if (!$label.find('.latwaitt-queue-indicator').length) {
                $label.append('<span class="latwaitt-queue-indicator latwaitt-queue-queued">' + escapeHtml(latwaittText('queued', 'Queued')) + '</span>');
            }
        }

        /**
         * Undo markLanguageQueued() after a failed enqueue. The language name is
         * a sibling and stays; the box goes back to how the page rendered it
         * (finished languages start unticked).
         */
        function unmarkLanguageQueued($checkbox) {
            $checkbox.prop('disabled', false).prop('checked', $checkbox.attr('data-state') !== 'translated');

            var $label = $checkbox.closest('.latwaitt-lang-checkbox-label');
            $label.removeClass('latwaitt-lang-disabled');

            var $state = $label.find('.latwaitt-lang-state');
            if ($state.data('latwaittPrev')) {
                $state.attr('class', $state.data('latwaittPrev'));
            }
            $label.find('.latwaitt-queue-indicator').remove();
        }

        /**
         * Run a callback over every language checkbox in a queue request.
         */
        function eachQueuedLanguage(postIds, targetLanguages, callback) {
            $.each(postIds, function(i, postId) {
                $.each(targetLanguages, function(j, langCode) {
                    callback($('.latwaitt-select-lang[data-post-id="' + postId + '"][data-lang-code="' + langCode + '"]'));
                });
            });
        }

        /**
         * Queue translations via AJAX
         */
        function queueTranslations(postIds, targetLanguages, $button, forceFull, againScope) {
            // Disable button
            $button.prop('disabled', true);
            var originalHtml = $button.html();
            $button.text(latwaittText('queueing', 'Queueing…'));

            eachQueuedLanguage(postIds, targetLanguages, markLanguageQueued);

            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_queue_translations',
                    post_ids: postIds,
                    target_languages: targetLanguages,
                    // True only from the Translate Again modal: the page's
                    // existing translations are replaced, not only the
                    // missing ones filled in — hand corrections too only
                    // with again_scope 'all'.
                    force_full: forceFull ? 1 : 0,
                    again_scope: forceFull ? againScope : '',
                    _wpnonce: latwaittAdmin.nonce
                },
                success: function(response) {
                    if (response.success) {
                        // Confirm in place rather than reloading. The job
                        // runs on WP-Cron, and on a host with few PHP workers
                        // a reload has to wait for one that the job holds —
                        // the tab then sits blank until the job is done. The
                        // languages stay marked "Queued" and the queue table
                        // is refreshed in the background.
                        latwaittNotice(latwaittResponseMessage(response, 'queued', 'Added to the translation queue.'), 'success', $button);
                        latwaittRefreshQueue();
                        $button.prop('disabled', false);
                        $button.html(originalHtml);
                    } else {
                        latwaittNotice(latwaittResponseMessage(response, 'queueFailed', 'The translation could not be queued.'), 'error', $button);
                        // Re-enable button and checkboxes on error
                        $button.prop('disabled', false);
                        $button.html(originalHtml);

                        eachQueuedLanguage(postIds, targetLanguages, unmarkLanguageQueued);
                    }
                },
                error: function(xhr, status, error) {
                    latwaittNotice(latwaittRequestFailed(error, status), 'error', $button);
                    // Re-enable button and checkboxes on error
                    $button.prop('disabled', false);
                    $button.html(originalHtml);

                    eachQueuedLanguage(postIds, targetLanguages, unmarkLanguageQueued);
                }
            });
        }

        // ========================================
        // TRANSLATE AGAIN MODAL
        // ========================================
        // pro.js and the latwaitt:retranslate-* events are keyed off the
        // element ids and classes below.

        var $latwaittRetranslateModal = $('#latwaitt-translate-again-modal');
        var $latwaittRetranslateStep1 = $('.latwaitt-modal-step-1');
        var $latwaittRetranslateStep2 = $('.latwaitt-modal-step-2');
        var latwaittRetranslatePostType = '';
        var latwaittRetranslatePage = 1;
        var latwaittRetranslatePerPage = 20;
        var latwaittRetranslateSearch = '';
        var latwaittRetranslateSearchTimer = null;
        // Page sizes the handler accepts (RETRANSLATE_PAGE_SIZES).
        var latwaittRetranslatePageSizes = [20, 50, 100, 200];
        // Posts per "Translate Selected" request: a long selection is sent in
        // slices, so no single request has to queue hundreds of pages.
        var latwaittRetranslateSendChunk = 10;

        /*
         * The selection survives paging and searching: the checkboxes are
         * re-rendered on every page, so what is ticked lives here.
         * selected: post id => true. langs: post id => the languages ticked
         * for it when last seen. A post selected through "select all that
         * match" and never shown has no entry in langs.
         */
        var latwaittRetranslateSelection = { selected: {}, langs: {}, total: 0 };

        function resetRetranslateSelection() {
            latwaittRetranslateSelection = { selected: {}, langs: {}, total: 0 };
        }

        function retranslateSelectedIds() {
            return Object.keys(latwaittRetranslateSelection.selected);
        }

        // Open modal
        $('#latwaitt-translate-again-btn').on('click', function() {
            $latwaittRetranslateModal.fadeIn(200);
            $latwaittRetranslateStep1.show();
            $latwaittRetranslateStep2.hide();
            $('#latwaitt-retranslate-post-type').val('');
            // Every opening starts from the choice that keeps hand corrections.
            $('#latwaitt-retranslate-scope').val('machine').trigger('change');
            resetRetranslateSelection();
        });

        // The note under "What to replace" follows the selected choice.
        $('#latwaitt-retranslate-scope').on('change', function() {
            var scope = $(this).val();
            $('.latwaitt-retranslate-scope-note').each(function() {
                $(this).toggle($(this).attr('data-scope') === scope);
            });
        });

        // Close modal
        $latwaittRetranslateModal.find('.latwaitt-modal-close, .latwaitt-modal-overlay').on('click', function() {
            $latwaittRetranslateModal.fadeOut(200);
        });

        $latwaittRetranslateModal.find('.latwaitt-modal-content').on('click', function(e) {
            e.stopPropagation();
        });

        // Load posts once a content type is picked
        $('#latwaitt-load-translated-posts').on('click', function() {
            var postType = $('#latwaitt-retranslate-post-type').val();

            if (!postType) {
                latwaittNotice(latwaittText('selectContentType', 'Select a content type.'), 'warning', $(this));
                return;
            }

            latwaittRetranslatePostType = postType;
            latwaittRetranslatePage = 1;
            latwaittRetranslateSearch = '';
            resetRetranslateSelection();
            loadTranslatedPosts($(this));
        });

        function renderRetranslationPosts(data) {
            var posts = data.posts;
            var activeLanguages = data.active_languages;
            var $container = $('#latwaitt-retranslate-posts-container');

            var html = '<div class="latwaitt-modal-search">';
            html += '<input type="search" id="latwaitt-retranslate-search-input" placeholder="' + escapeHtml(latwaittText('searchPages', 'Search pages…')) + '" value="' + escapeHtml(latwaittRetranslateSearch) + '">';
            html += '</div>';
            html += '<div class="latwaitt-retranslate-selection" style="display:none;"></div>';

            if (!posts || posts.length === 0) {
                html += '<p>' + escapeHtml(latwaittRetranslateSearch
                    ? latwaittText('noSearchMatch', 'No pages found matching your search.')
                    : latwaittText('noTranslatedPages', 'No page of this type has a translation yet.')) + '</p>';
                $container.html(html);
                attachRetranslateSearchHandler();
                return;
            }

            html += '<table class="wp-list-table widefat fixed striped">';
            html += '<thead><tr>';
            html += latwaittExtraCells('latwaitt:retranslate-head', {});
            html += '<th>' + escapeHtml(latwaittText('colTitle', 'Title')) + '</th>';
            html += '<th>' + escapeHtml(latwaittText('colStatus', 'Status')) + '</th>';
            html += '<th>' + escapeHtml(latwaittText('colLanguages', 'Languages')) + '</th>';
            html += '<th>' + escapeHtml(latwaittText('colModified', 'Last Modified')) + '</th>';
            html += '<th>' + escapeHtml(latwaittText('colActions', 'Actions')) + '</th>';
            html += '</tr></thead>';
            html += '<tbody>';

            $.each(posts, function(i, post) {
                var queued = post.queued_languages || [];

                html += '<tr>';
                html += latwaittExtraCells('latwaitt:retranslate-row', { post: post });
                html += '<td><strong>' + escapeHtml(post.title) + '</strong></td>';
                html += '<td>';
                html += post.status === 'publish'
                    ? '<span class="latwaitt-post-status latwaitt-post-status-publish"><span class="latwaitt-dot"></span>' + escapeHtml(latwaittText('published', 'Published')) + '</span>'
                    : '<span class="latwaitt-post-status latwaitt-post-status-draft"><span class="latwaitt-dot"></span>' + escapeHtml(latwaittText('draft', 'Draft')) + '</span>';
                html += '</td>';

                html += '<td><div class="latwaitt-language-checkboxes">';
                html += '<label class="latwaitt-lang-checkbox-label latwaitt-lang-all">';
                html += '<input type="checkbox" class="latwaitt-retranslate-select-all-langs" data-post-id="' + parseInt(post.id, 10) + '" checked>';
                html += '<strong>' + escapeHtml(latwaittText('allLanguages', 'All Languages')) + '</strong>';
                html += '</label>';

                // The languages the page has a translation in; one already in
                // the queue is shown but cannot be sent a second time.
                $.each(post.translated_languages || [], function(j, langCode) {
                    var langName = activeLanguages[langCode] ? activeLanguages[langCode].display_name : langCode;
                    var isQueued = queued.indexOf(langCode) !== -1;

                    html += '<label class="latwaitt-lang-checkbox-label' + (isQueued ? ' latwaitt-lang-disabled' : '') + '">';
                    html += '<input type="checkbox" class="latwaitt-retranslate-select-lang" data-post-id="' + parseInt(post.id, 10) + '" data-lang-code="' + escapeHtml(langCode) + '"' + (isQueued ? ' disabled' : ' checked') + '> ';
                    html += escapeHtml(langName);
                    if (isQueued) {
                        html += ' <span class="latwaitt-lang-state is-queued" aria-hidden="true"></span>';
                        html += ' <span class="latwaitt-queue-indicator latwaitt-queue-queued">' + escapeHtml(latwaittText('queued', 'Queued')) + '</span>';
                    }
                    html += '</label>';
                });

                html += '</div></td>';
                html += '<td>' + escapeHtml(post.modified) + '</td>';
                html += '<td><button type="button" class="button button-primary latwaitt-retranslate-single" data-id="' + parseInt(post.id, 10) + '"><span class="latwaitt-mark" aria-hidden="true"></span>' + escapeHtml(latwaittText('translate', 'Translate')) + '</button></td>';
                html += '</tr>';
            });

            html += '</tbody></table>';
            $container.html(html);

            latwaittRetranslateSelection.total = data.total || 0;

            renderRetranslatePagination(data, $container);
            applyRetranslateSelection($container);
            attachRetranslateSearchHandler();
        }

        /**
         * Tick the rows of this page that are in the selection, and refresh
         * the selection bar. The checkbox column comes from an extension
         * (latwaitt:retranslate-row); without one there is nothing to tick.
         */
        function applyRetranslateSelection($container) {
            var $boxes = $container.find('.latwaitt-retranslate-select-post');

            $boxes.each(function() {
                $(this).prop('checked', latwaittRetranslateSelection.selected[String($(this).val())] === true);
            });

            $('#latwaitt-retranslate-select-all').prop('checked', $boxes.length > 0 && $boxes.length === $boxes.filter(':checked').length);

            renderRetranslateSelectionBar($container);
        }

        /**
         * "N selected · Select all M that match · Clear selection".
         */
        function renderRetranslateSelectionBar($container) {
            var $bar = $container.find('.latwaitt-retranslate-selection');
            if (!$bar.length) {
                return;
            }

            if (!$container.find('.latwaitt-retranslate-select-post').length) {
                $bar.hide().empty();
                return;
            }

            var count = retranslateSelectedIds().length;
            var total = latwaittRetranslateSelection.total;
            var html  = '';

            if (count > 0) {
                html += '<strong>' + escapeHtml(latwaittText('pagesSelected', '%d page(s) selected').replace('%d', count)) + '</strong> ';
            }
            if (total > count) {
                html += '<button type="button" class="button-link latwaitt-retranslate-select-matching">' + escapeHtml(latwaittText('selectAllMatching', 'Select all %d matching pages').replace('%d', total)) + '</button> ';
            }
            if (count > 0) {
                html += '<button type="button" class="button-link latwaitt-retranslate-clear-selection">' + escapeHtml(latwaittText('clearSelection', 'Clear selection')) + '</button>';
            }

            if (html === '') {
                $bar.hide().empty();
            } else {
                $bar.html(html).css('display', 'flex');
            }
        }

        /** The languages ticked for a post on the current page. */
        function rememberRetranslateLangs(postId) {
            latwaittRetranslateSelection.langs[String(postId)] = getSelectedRetranslationLanguagesForPost(postId);
        }

        function setRetranslateSelected(postId, selected) {
            var key = String(postId);
            if (selected) {
                latwaittRetranslateSelection.selected[key] = true;
                rememberRetranslateLangs(key);
            } else {
                delete latwaittRetranslateSelection.selected[key];
                delete latwaittRetranslateSelection.langs[key];
            }
        }

        function loadTranslatedPosts($loadBtn) {
            var $container = $('#latwaitt-retranslate-posts-container');
            if ($loadBtn) {
                $loadBtn.prop('disabled', true).text(latwaittText('loading', 'Loading…'));
            } else {
                $container.html('<p>Loading...</p>');
            }

            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_get_translated_posts',
                    post_type: latwaittRetranslatePostType,
                    page: latwaittRetranslatePage,
                    per_page: latwaittRetranslatePerPage,
                    search: latwaittRetranslateSearch,
                    _wpnonce: latwaittAdmin.nonce
                },
                success: function(response) {
                    if (response.success) {
                        renderRetranslationPosts(response.data);
                        $latwaittRetranslateStep1.hide();
                        $latwaittRetranslateStep2.show();
                    } else {
                        latwaittNotice(latwaittResponseMessage(response, 'loadFailed', 'The pages could not be loaded.'), 'error', $latwaittRetranslateStep1);
                    }
                    if ($loadBtn) $loadBtn.prop('disabled', false).text(latwaittText('loadPages', 'Load Pages'));
                },
                error: function(xhr, status, error) {
                    latwaittNotice(latwaittRequestFailed(error, status), 'error', $latwaittRetranslateStep1);
                    if ($loadBtn) $loadBtn.prop('disabled', false).text(latwaittText('loadPages', 'Load Pages'));
                }
            });
        }

        function renderRetranslatePagination(data, $container) {
            var total      = data.total || 0;
            var page       = data.page || 1;
            var totalPages = data.total_pages || 1;

            if (total === 0) return;

            var perPageVal = data.per_page || latwaittRetranslatePerPage;
            var start = (page - 1) * perPageVal + 1;
            var end   = Math.min(page * perPageVal, total);

            var html = '<div class="latwaitt-modal-pages">';
            html += '<label class="screen-reader-text" for="latwaitt-retranslate-per-page">' + escapeHtml(latwaittText('itemsPerPage', 'Items per page')) + '</label>';
            html += '<select id="latwaitt-retranslate-per-page" class="latwaitt-retranslate-per-page">';
            $.each(latwaittRetranslatePageSizes, function(i, size) {
                html += '<option value="' + size + '"' + (size === latwaittRetranslatePerPage ? ' selected' : '') + '>' + escapeHtml(latwaittText('perPage', '%d / page').replace('%d', size)) + '</option>';
            });
            html += '</select>';
            html += '<span class="latwaitt-modal-pages-info">Showing ' + start + '–' + end + ' of ' + total + '</span>';
            html += '<button type="button" class="button latwaitt-retranslate-page-btn" data-page="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>&laquo; Prev</button>';

            var startPage = Math.max(1, page - 2);
            var endPage   = Math.min(totalPages, page + 2);
            for (var p = startPage; p <= endPage; p++) {
                html += '<button type="button" class="button' + (p === page ? ' button-primary' : '') + ' latwaitt-retranslate-page-btn" data-page="' + p + '">' + p + '</button>';
            }

            html += '<button type="button" class="button latwaitt-retranslate-page-btn" data-page="' + (page + 1) + '"' + (page >= totalPages ? ' disabled' : '') + '>Next &raquo;</button>';
            html += '</div>';

            $container.append(html);

            $container.find('.latwaitt-retranslate-page-btn').on('click', function() {
                var newPage = parseInt($(this).data('page'), 10);
                if (newPage < 1 || newPage > totalPages) return;
                latwaittRetranslatePage = newPage;
                loadTranslatedPosts(null);
            });

            $container.find('.latwaitt-retranslate-per-page').on('change', function() {
                var size = parseInt($(this).val(), 10);
                if (latwaittRetranslatePageSizes.indexOf(size) === -1) return;
                latwaittRetranslatePerPage = size;
                latwaittRetranslatePage = 1;
                loadTranslatedPosts(null);
            });
        }

        function attachRetranslateSearchHandler() {
            $('#latwaitt-retranslate-search-input').on('keyup', function() {
                var val = $(this).val();
                clearTimeout(latwaittRetranslateSearchTimer);
                latwaittRetranslateSearchTimer = setTimeout(function() {
                    latwaittRetranslateSearch = val;
                    latwaittRetranslatePage = 1;
                    loadTranslatedPosts(null);
                }, 400);
            });
        }

        // Rows are re-rendered on every page change and search, so the row
        // handlers are delegated off the results container.
        var $latwaittRetranslateRows = $('#latwaitt-retranslate-posts-container');

        $latwaittRetranslateRows.on('change', '.latwaitt-retranslate-select-all-langs', function() {
            var postId = $(this).data('post-id');
            var checked = $(this).is(':checked');
            $('.latwaitt-retranslate-select-lang[data-post-id="' + postId + '"]').not(':disabled').prop('checked', checked);
            if (latwaittRetranslateSelection.selected[String(postId)]) {
                rememberRetranslateLangs(postId);
            }
        });

        $latwaittRetranslateRows.on('change', '.latwaitt-retranslate-select-lang', function() {
            var postId = $(this).data('post-id');
            var $langs = $('.latwaitt-retranslate-select-lang[data-post-id="' + postId + '"]').not(':disabled');
            var allChecked = $langs.length > 0 && $langs.length === $langs.filter(':checked').length;
            $('.latwaitt-retranslate-select-all-langs[data-post-id="' + postId + '"]').prop('checked', allChecked);
            if (latwaittRetranslateSelection.selected[String(postId)]) {
                rememberRetranslateLangs(postId);
            }
        });

        // One row ticked or unticked: kept in the selection across pages.
        $latwaittRetranslateRows.on('change', '.latwaitt-retranslate-select-post', function() {
            setRetranslateSelected($(this).val(), $(this).is(':checked'));
            var $boxes = $latwaittRetranslateRows.find('.latwaitt-retranslate-select-post');
            $('#latwaitt-retranslate-select-all').prop('checked', $boxes.length > 0 && $boxes.length === $boxes.filter(':checked').length);
            renderRetranslateSelectionBar($latwaittRetranslateRows);
        });

        // "Select all that match": every post this search lists, on every
        // page, up to the handler's RETRANSLATE_SELECT_LIMIT.
        $latwaittRetranslateRows.on('click', '.latwaitt-retranslate-select-matching', function() {
            var $link = $(this);
            $link.prop('disabled', true);

            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_get_translated_posts',
                    post_type: latwaittRetranslatePostType,
                    search: latwaittRetranslateSearch,
                    ids_only: 1,
                    _wpnonce: latwaittAdmin.nonce
                },
                success: function(response) {
                    if (!response.success) {
                        latwaittNotice(latwaittResponseMessage(response, 'loadFailed', 'The pages could not be loaded.'), 'error', $link);
                        $link.prop('disabled', false);
                        return;
                    }

                    $.each(response.data.ids || [], function(i, id) {
                        latwaittRetranslateSelection.selected[String(id)] = true;
                    });
                    // The rows on this page keep the languages ticked on them.
                    $latwaittRetranslateRows.find('.latwaitt-retranslate-select-post').each(function() {
                        setRetranslateSelected($(this).val(), true);
                    });

                    var selected = (response.data.ids || []).length;
                    if (response.data.total > selected) {
                        latwaittNotice(
                            latwaittText('selectedLimit', 'Only the first %1$d of %2$d matching pages were selected.')
                                .replace('%1$d', selected)
                                .replace('%2$d', response.data.total),
                            'warning',
                            $latwaittRetranslateRows
                        );
                    }

                    applyRetranslateSelection($latwaittRetranslateRows);
                },
                error: function(xhr, status, error) {
                    latwaittNotice(latwaittRequestFailed(error, status), 'error', $link);
                    $link.prop('disabled', false);
                }
            });
        });

        $latwaittRetranslateRows.on('click', '.latwaitt-retranslate-clear-selection', function() {
            var total = latwaittRetranslateSelection.total;
            resetRetranslateSelection();
            latwaittRetranslateSelection.total = total;
            applyRetranslateSelection($latwaittRetranslateRows);
        });

        function getSelectedRetranslationLanguagesForPost(postId) {
            var selectedLangs = [];
            $('.latwaitt-retranslate-select-lang[data-post-id="' + postId + '"]:checked').each(function() {
                selectedLangs.push($(this).data('lang-code'));
            });
            return selectedLangs;
        }

        // Translate one post from the modal
        $latwaittRetranslateRows.on('click', '.latwaitt-retranslate-single', function() {
            var $button = $(this);
            var id = $button.data('id');
            var selectedLangs = getSelectedRetranslationLanguagesForPost(id);

            if (selectedLangs.length === 0) {
                latwaittNotice(latwaittText('selectLanguage', 'Select at least one language to translate.'), 'warning', $button);
                return;
            }

            var scope = retranslateScope();

            confirmTranslateAgain(1, $button).then(function(ok) {
                if (ok) {
                    queueRetranslation(id, selectedLangs, $button, scope);
                }
            });
        });

        function queueRetranslation(id, targetLanguages, $button, againScope) {
            var originalHtml = $button.html();
            $button.prop('disabled', true).text(latwaittText('queueing', 'Queueing…'));

            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_queue_translations',
                    post_ids: [id],
                    target_languages: targetLanguages,
                    // Translate Again: machine translations are replaced, and
                    // hand corrections too with again_scope 'all'.
                    force_full: 1,
                    again_scope: againScope,
                    _wpnonce: latwaittAdmin.nonce
                },
                success: function(response) {
                    if (response.success) {
                        // In place, for the same reason as queueTranslations().
                        latwaittNotice(latwaittResponseMessage(response, 'queued', 'Added to the translation queue.'), 'success', $button);
                        latwaittRefreshQueue();
                        $button.text(latwaittText('queued', 'Queued'));
                        $('.latwaitt-retranslate-select-lang[data-post-id="' + id + '"], .latwaitt-retranslate-select-all-langs[data-post-id="' + id + '"]').prop('disabled', true);
                    } else {
                        latwaittNotice(latwaittResponseMessage(response, 'queueFailed', 'The translation could not be queued.'), 'error', $button);
                        $button.prop('disabled', false).html(originalHtml);
                    }
                },
                error: function(xhr, status, error) {
                    latwaittNotice(latwaittRequestFailed(error, status), 'error', $button);
                    $button.prop('disabled', false).html(originalHtml);
                }
            });
        }

        // Select every row of this page (the selection on other pages stays)
        $latwaittRetranslateRows.on('change', '#latwaitt-retranslate-select-all', function() {
            var checked = $(this).is(':checked');
            $latwaittRetranslateRows.find('.latwaitt-retranslate-select-post').each(function() {
                $(this).prop('checked', checked);
                setRetranslateSelected($(this).val(), checked);
            });
            renderRetranslateSelectionBar($latwaittRetranslateRows);
        });

        // Translate everything selected, on this page and on the others.
        $('#latwaitt-retranslate-selected').on('click', function() {
            var $button = $(this);
            var ids = retranslateSelectedIds();

            if (ids.length === 0) {
                latwaittNotice(latwaittText('selectPage', 'Select at least one page to translate.'), 'warning', $button);
                return;
            }

            // The rows on this page may have changed since they were ticked.
            $latwaittRetranslateRows.find('.latwaitt-retranslate-select-post:checked').each(function() {
                rememberRetranslateLangs($(this).val());
            });

            // As before paging existed: the union of the languages ticked for
            // the selected pages goes to every one of them. A page selected
            // through "select all that match" and never shown adds none.
            var allSelectedLangs = [];
            $.each(ids, function(i, id) {
                $.each(latwaittRetranslateSelection.langs[id] || [], function(j, lang) {
                    if (allSelectedLangs.indexOf(lang) === -1) {
                        allSelectedLangs.push(lang);
                    }
                });
            });

            if (allSelectedLangs.length === 0) {
                latwaittNotice(latwaittText('selectLanguage', 'Select at least one language to translate.'), 'warning', $button);
                return;
            }

            var scope = retranslateScope();

            confirmTranslateAgain(ids.length, $button).then(function(ok) {
                if (ok) {
                    queueRetranslationBatch(ids, allSelectedLangs, $button, scope);
                }
            });
        });

        /**
         * Queue a Translate Again selection in slices of
         * latwaittRetranslateSendChunk pages, one request after the other,
         * and report once at the end. A slice that fails does not stop the
         * rest; its message is shown with the summary.
         */
        function queueRetranslationBatch(ids, targetLanguages, $button, againScope) {
            var originalHtml = $button.html();
            var chunks = [];
            for (var i = 0; i < ids.length; i += latwaittRetranslateSendChunk) {
                chunks.push(ids.slice(i, i + latwaittRetranslateSendChunk));
            }

            var queued = 0;
            var skipped = 0;
            var sent = 0;
            var messages = [];
            var errors = [];
            // Pages whose slice was accepted; a failed slice stays selected
            // so it can be sent again.
            var done = [];

            $button.prop('disabled', true);

            function progress() {
                $button.text(latwaittText('queueingProgress', 'Queueing %1$d of %2$d…')
                    .replace('%1$d', Math.min(sent, ids.length))
                    .replace('%2$d', ids.length));
            }

            function finish() {
                $button.prop('disabled', false).html(originalHtml);

                var text;
                if (chunks.length === 1) {
                    text = messages.concat(errors).join(' ');
                } else {
                    text = latwaittText('batchQueued', '%1$d translation(s) added to the queue. %2$d had nothing to replace and were skipped.')
                        .replace('%1$d', queued)
                        .replace('%2$d', skipped);
                    if (errors.length) {
                        text += ' ' + errors.join(' ');
                    }
                }

                latwaittNotice(text || latwaittText('queued', 'Queued'), errors.length && queued === 0 ? 'error' : (errors.length ? 'warning' : 'success'), $button);

                if (queued > 0) {
                    latwaittRefreshQueue();
                }

                // What was sent is no longer selected; this page shows it queued.
                $.each(done, function(k, id) {
                    delete latwaittRetranslateSelection.selected[id];
                    delete latwaittRetranslateSelection.langs[id];
                    $('.latwaitt-retranslate-select-lang[data-post-id="' + id + '"], .latwaitt-retranslate-select-all-langs[data-post-id="' + id + '"]').prop('disabled', true);
                });
                applyRetranslateSelection($latwaittRetranslateRows);
            }

            function next() {
                if (chunks.length === 0) {
                    finish();
                    return;
                }

                var chunk = chunks.shift();
                progress();

                $.ajax({
                    url: latwaittAdmin.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'latwaitt_queue_translations',
                        post_ids: chunk,
                        target_languages: targetLanguages,
                        force_full: 1,
                        again_scope: againScope,
                        _wpnonce: latwaittAdmin.nonce
                    },
                    success: function(response) {
                        sent += chunk.length;
                        if (response.success) {
                            done = done.concat(chunk);
                            queued += parseInt(response.data.queued_count, 10) || 0;
                            skipped += parseInt(response.data.up_to_date_count, 10) || 0;
                            if (response.data.message) {
                                messages.push(response.data.message);
                            }
                        } else {
                            errors.push(latwaittResponseMessage(response, 'queueFailed', 'The translation could not be queued.'));
                        }
                        next();
                    },
                    error: function(xhr, status, error) {
                        sent += chunk.length;
                        errors.push(latwaittRequestFailed(error, status));
                        next();
                    }
                });
            }

            next();
        }

        // Back button
        $('#latwaitt-retranslate-back').on('click', function() {
            $latwaittRetranslateStep2.hide();
            $latwaittRetranslateStep1.show();
        });

        function escapeHtml(text) {
            if (text === null || text === undefined) {
                return '';
            }
            var map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
            return String(text).replace(/[&<>"']/g, function(m) { return map[m]; });
        }

        // ========================================
        // CANCEL TRANSLATION
        // ========================================
        // ========================================
        // STRING TRANSLATION (batch per language)
        // ========================================
        $(document).on('click', '#latwaitt-translate-strings-btn', function(e) {
            e.preventDefault();
            var $btn = $(this);
            var $status = $('#latwaitt-strings-status');

            // "Select all that match" (string-translations.js): the request
            // carries the screen's filters and the handler lists the strings
            // again on the server, so rows on other pages count too.
            var $matching = $('#latwaitt-strings-select-matching');
            var selectAll = $matching.length > 0 && $matching.attr('data-selected-all') === '1';

            // Strings are identified by a typed id ('r123' for a page string,
            // 'g45' for gettext), so these stay strings.
            var stringIds = $('.latwaitt-string-cb:checked').map(function(){
                return String($(this).val());
            }).get();

            if (!stringIds.length) {
                latwaittNotice(latwaittText('selectStrings', 'Select at least one string.'), 'warning', $btn);
                return;
            }

            // Target languages: the union of the language boxes ticked for any
            // of the selected strings. With every match selected, that is the
            // boxes ticked on this page.
            var langSet = {};
            $('.latwaitt-target-lang-cb:checked').each(function(){
                var sid = String($(this).data('string-id'));
                if (stringIds.indexOf(sid) === -1) return;
                langSet[$(this).val()] = true;
            });
            var targetLangs = Object.keys(langSet);

            if (!targetLangs.length) {
                latwaittNotice(latwaittText('selectStringLangs', 'Select at least one target language for the chosen strings.'), 'warning', $btn);
                return;
            }

            // '' fills in missing translations; 'machine', 'keep_latw' and
            // 'all' are Translate Again, sent as on the Pages screen.
            var mode = $('#latwaitt-strings-mode').val() || '';
            var count = selectAll ? parseInt($matching.attr('data-total'), 10) || stringIds.length : stringIds.length;

            var ask;
            if (mode === 'all') {
                ask = latwaittAsk(latwaittText('stringsAgainConfirm', 'Translate %d string(s) again from scratch? Every translation they have is replaced in the selected languages, including translations you corrected by hand and, for theme and plugin strings, translations from language files. There is no undo.').replace('%d', count), $btn, { danger: true });
            } else if (mode === 'keep_latw') {
                ask = latwaittAsk(latwaittText('stringsAgainConfirmKeepLatw', 'Translate %d string(s) again? Their machine translations are replaced in the selected languages, except the ones made with LATW. Translations you corrected by hand are kept.').replace('%d', count), $btn);
            } else if (mode === 'machine') {
                ask = latwaittAsk(latwaittText('stringsAgainConfirmMachine', 'Translate %d string(s) again? Their machine translations are replaced in the selected languages. Translations you corrected by hand are kept.').replace('%d', count), $btn);
            } else if (selectAll) {
                ask = latwaittAsk(latwaittText('stringsQueueConfirm', 'Translate the missing translations of %d string(s) in the selected languages?').replace('%d', count), $btn);
            } else {
                ask = Promise.resolve(true);
            }

            ask.then(function(ok) {
                if (!ok) {
                    return;
                }

                var data = {
                    action: 'latwaitt_queue_string_translations',
                    target_langs: targetLangs,
                    force_full: mode !== '' ? 1 : 0,
                    again_scope: mode,
                    _wpnonce: latwaittAdmin.nonce
                };

                if (selectAll) {
                    data.select_all = 1;
                    data.filters = JSON.parse($matching.attr('data-filters') || '{}');
                } else {
                    data.string_ids = stringIds;
                }

                $btn.prop('disabled', true);
                $status.text(latwaittText('queueing', 'Queueing…'));

                $.ajax({
                    url: latwaittAdmin.ajax_url,
                    type: 'POST',
                    data: data,
                    success: function(response) {
                        if (response.success) {
                            $status.text(response.data.message || '');
                            latwaittReloadWithNotice(response.data.message);
                        } else {
                            latwaittNotice(latwaittResponseMessage(response, 'queueFailed', 'The translation could not be queued.'), 'error', $btn);
                            $btn.prop('disabled', false);
                            $status.text('');
                        }
                    },
                    error: function(xhr, st, err) {
                        latwaittNotice(latwaittRequestFailed(err, st), 'error', $btn);
                        $btn.prop('disabled', false);
                        $status.text('');
                    }
                });
            });
        });

        // ========================================
        // STRING BATCH DETAILS POPUP
        // ========================================
        function escHtml(s){
            return String(s == null ? '' : s)
                .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
                .replace(/"/g,'&quot;').replace(/'/g,'&#39;');
        }
        function ensureStringBatchModal(){
            var $m = $('#latwaitt-string-batch-modal');
            if ($m.length) return $m;
            $m = $(
                '<div id="latwaitt-string-batch-modal" class="latwaitt-modal" style="display:none;">' +
                    '<div class="latwaitt-modal-overlay"></div>' +
                    '<div class="latwaitt-modal-content" style="max-width:1100px;">' +
                        '<div class="latwaitt-modal-header">' +
                            '<h2 id="latwaitt-string-batch-title"></h2>' +
                            '<button type="button" class="latwaitt-modal-close" aria-label="' + escHtml(latwaittText('close', 'Close')) + '">×</button>' +
                        '</div>' +
                        '<div class="latwaitt-modal-body">' +
                            '<div id="latwaitt-string-batch-body" style="max-height:65vh;overflow:auto;"></div>' +
                        '</div>' +
                    '</div>' +
                '</div>'
            ).appendTo('body');
            $m.find('.latwaitt-modal-overlay, .latwaitt-modal-close').on('click', function(){
                $m.fadeOut(150);
            });
            return $m;
        }
        $(document).on('click', '.latwaitt-string-batch-link', function(e){
            e.preventDefault();
            e.stopPropagation();
            var translationId = parseInt($(this).attr('data-translation-id'), 10);
            if (!translationId) return;
            var $modal = ensureStringBatchModal();
            $('#latwaitt-string-batch-body').html('<p>' + escHtml(latwaittText('loading', 'Loading…')) + '</p>');
            $('#latwaitt-string-batch-title').text(latwaittText('batchTitle', 'String batch #%d').replace('%d', translationId));
            $modal.fadeIn(150);

            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_get_string_batch_details',
                    translation_id: translationId,
                    _wpnonce: latwaittAdmin.nonce
                },
                success: function(resp){
                    if (!resp.success) {
                        $('#latwaitt-string-batch-body').html('<p class="latwaitt-text-error">' + escHtml(resp.data && resp.data.message ? resp.data.message : latwaittText('error', 'Error')) + '</p>');
                        return;
                    }
                    var d = resp.data;
                    var html = '<p><strong>' + escHtml(d.source_lang) + ' → ' + escHtml(d.target_lang) + '</strong> · ' +
                            escHtml(latwaittText('batchStatus', 'status: %s').replace('%s', d.status)) + ' · ' +
                            escHtml(latwaittText('batchCount', 'strings: %d').replace('%d', d.items.length)) + '</p>';
                    html += '<table class="wp-list-table widefat fixed striped"><thead><tr>' +
                            '<th style="width:60px;">' + escHtml(latwaittText('colId', 'ID')) + '</th>' +
                            '<th style="width:140px;">' + escHtml(latwaittText('colKind', 'Kind')) + '</th>' +
                            '<th style="width:160px;">' + escHtml(latwaittText('colName', 'Name')) + '</th>' +
                            '<th>' + escHtml(latwaittText('colSource', 'Source')) + '</th>' +
                            '<th>' + escHtml(latwaittText('colTranslation', 'Translation')) + '</th>' +
                            '</tr></thead><tbody>';
                    $.each(d.items, function(i, it){
                        html += '<tr>' +
                            '<td>' + escHtml(it.id) + '</td>' +
                            '<td>' + escHtml(it.context) + '</td>' +
                            '<td>' + escHtml(it.name) + '</td>' +
                            '<td><div style="white-space:pre-wrap;">' + escHtml(it.source_value) + '</div></td>' +
                            '<td><div style="white-space:pre-wrap;">' + (it.translated_value == null ? '<em class="latwaitt-muted">—</em>' : escHtml(it.translated_value)) + '</div></td>' +
                            '</tr>';
                    });
                    html += '</tbody></table>';
                    $('#latwaitt-string-batch-body').html(html);
                },
                error: function(_x, _s, err){
                    $('#latwaitt-string-batch-body').html('<p class="latwaitt-text-error">' + escHtml(latwaittText('requestFailed', 'The request failed: %s').replace('%s', err)) + '</p>');
                }
            });
        });

        // ========================================
        // STRINGS PREVIEW (Pages, Taxonomy Translation)
        // ========================================
        // Read-only: every string of one page or term in one language, its
        // translation and status, and whether a translation started now would
        // send it. The server works that out for every mode at once
        // (LATWAITT_TRP_Service::preview_strings()), so switching the mode
        // here only re-reads what it sent.
        var preview = { type: '', id: 0, taxonomy: '', langs: [], lang: '', mode: '', filter: 'all', data: null, xhr: null };
        var PREVIEW_MODES = [
            { value: '',          key: 'modeMissing',  fallback: 'Missing translations only' },
            { value: 'machine',   key: 'modeMachine',  fallback: 'Translate again: machine translations only' },
            { value: 'keep_latw', key: 'modeKeepLatw', fallback: 'Translate again: machine translations, except those made with LATW' },
            { value: 'all',       key: 'modeAll',      fallback: 'Translate again: everything, from scratch' }
        ];
        var PREVIEW_STATUSES = {
            missing: { key: 'statusMissing', fallback: 'Not translated' },
            machine: { key: 'statusMachine', fallback: 'Translated automatically', hint: 'statusMachineHint' },
            latw:    { key: 'statusLatw',    fallback: 'Translated with LATW' },
            manual:  { key: 'statusManual',  fallback: 'Translated by hand', hint: 'statusManualHint' }
        };
        var PREVIEW_REASONS = {
            translated: { key: 'reasonTranslated', fallback: 'Kept: already translated' },
            manual:     { key: 'reasonManual',     fallback: 'Kept: translated by hand. Only “everything, from scratch” replaces it.' },
            latw:       { key: 'reasonLatw',       fallback: 'Kept: translated with LATW' },
            duplicate:  { key: 'reasonDuplicate',  fallback: 'Sent once: the same text appears above' }
        };

        function ensurePreviewModal() {
            var $m = $('#latwaitt-preview-modal');
            if ($m.length) return $m;

            var modes = '';
            $.each(PREVIEW_MODES, function(_i, m) {
                modes += '<option value="' + escHtml(m.value) + '">' + escHtml(latwaittText(m.key, m.fallback)) + '</option>';
            });

            $m = $(
                '<div id="latwaitt-preview-modal" class="latwaitt-modal latwaitt-preview" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="latwaitt-preview-title">' +
                    '<div class="latwaitt-modal-overlay"></div>' +
                    '<div class="latwaitt-modal-content">' +
                        '<div class="latwaitt-modal-header">' +
                            '<h2 id="latwaitt-preview-title"></h2>' +
                            '<button type="button" class="latwaitt-modal-close" aria-label="' + escHtml(latwaittText('close', 'Close')) + '">×</button>' +
                        '</div>' +
                        '<div class="latwaitt-modal-body">' +
                            '<div class="latwaitt-preview-toolbar">' +
                                '<div class="latwaitt-preview-langs" role="group" aria-label="' + escHtml(latwaittText('previewLanguages', 'Language')) + '"></div>' +
                                '<label class="latwaitt-preview-mode">' +
                                    '<span>' + escHtml(latwaittText('previewMode', 'If you translate now with')) + '</span>' +
                                    '<select>' + modes + '</select>' +
                                '</label>' +
                            '</div>' +
                            '<div class="latwaitt-preview-notes"></div>' +
                            '<div class="latwaitt-preview-filters" role="group"></div>' +
                            '<p class="latwaitt-preview-summary"></p>' +
                            '<div class="latwaitt-preview-table"></div>' +
                            '<p class="latwaitt-preview-readonly">' + escHtml(latwaittText('previewReadOnly', 'Read-only. Nothing is sent or changed here; to correct a translation, use TranslatePress’s translation editor.')) + '</p>' +
                        '</div>' +
                    '</div>' +
                '</div>'
            ).appendTo('body');

            $m.find('.latwaitt-modal-overlay, .latwaitt-modal-close').on('click', closePreview);
            $m.on('keydown', function(e) {
                if (e.key === 'Escape') closePreview();
            });
            $m.on('click', '.latwaitt-preview-lang', function() {
                var lang = String($(this).attr('data-lang'));
                if (lang !== preview.lang) {
                    preview.lang = lang;
                    loadPreview();
                }
            });
            $m.on('change', '.latwaitt-preview-mode select', function() {
                preview.mode = String($(this).val() || '');
                renderPreview();
            });
            $m.on('click', '.latwaitt-preview-filter', function() {
                preview.filter = String($(this).attr('data-filter'));
                renderPreview();
            });
            return $m;
        }

        function closePreview() {
            if (preview.xhr) preview.xhr.abort();
            $('#latwaitt-preview-modal').fadeOut(150);
            if (preview.opener) $(preview.opener).trigger('focus');
        }

        function renderPreviewLangs() {
            var html = '';
            $.each(preview.langs, function(_i, l) {
                var on = l.code === preview.lang;
                html += '<button type="button" class="latwaitt-preview-lang' + (on ? ' is-current' : '') + '" data-lang="' + escHtml(l.code) + '" aria-pressed="' + (on ? 'true' : 'false') + '">' + escHtml(l.label) + '</button>';
            });
            $('#latwaitt-preview-modal .latwaitt-preview-langs').html(html);
        }

        function loadPreview() {
            var $m = ensurePreviewModal();
            renderPreviewLangs();
            preview.data = null;
            $m.find('.latwaitt-preview-notes, .latwaitt-preview-filters, .latwaitt-preview-summary').empty();
            $m.find('.latwaitt-preview-table').html('<p>' + escHtml(latwaittText('loading', 'Loading…')) + '</p>');

            if (preview.xhr) preview.xhr.abort();
            preview.xhr = $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_preview_strings',
                    _wpnonce: latwaittAdmin.nonce,
                    object_type: preview.type,
                    object_id: preview.id,
                    taxonomy: preview.taxonomy,
                    target_lang: preview.lang
                }
            }).done(function(resp) {
                if (!resp || !resp.success) {
                    $m.find('.latwaitt-preview-table').html('<p class="latwaitt-text-error">' + escHtml(resp && resp.data && resp.data.message ? resp.data.message : latwaittText('error', 'Error')) + '</p>');
                    return;
                }
                preview.data = resp.data;
                $('#latwaitt-preview-title').text(latwaittText('previewTitle', 'Strings of “%s”').replace('%s', resp.data.title));

                // Not offered before LATW knows which translations are its own;
                // the queue handlers refuse it then too.
                var $keep = $m.find('.latwaitt-preview-mode option[value="keep_latw"]');
                $keep.prop('disabled', !resp.data.registry_ready);
                if (!resp.data.registry_ready && preview.mode === 'keep_latw') {
                    preview.mode = 'machine';
                }
                $m.find('.latwaitt-preview-mode select').val(preview.mode);

                var notes = '';
                $.each(resp.data.notes || [], function(_i, n) {
                    notes += '<div class="notice notice-info inline"><p>' + escHtml(n) + '</p></div>';
                });
                $m.find('.latwaitt-preview-notes').html(notes);
                renderPreview();
            }).fail(function(_x, st, err) {
                if (st === 'abort') return;
                $m.find('.latwaitt-preview-table').html('<p class="latwaitt-text-error">' + escHtml(latwaittText('requestFailed', 'The request failed: %s').replace('%s', err || st)) + '</p>');
            });
        }

        function renderPreview() {
            var $m = $('#latwaitt-preview-modal');
            var d = preview.data;
            if (!d) return;

            var mode = preview.mode;
            var c = d.counts;
            var filters = [
                { id: 'all',     label: latwaittText('filterAll', 'All'), count: c.total },
                { id: 'send',    label: latwaittText('willSend', 'Will be sent'), count: c.send[mode] },
                { id: 'missing', label: latwaittText('statusMissing', 'Not translated'), count: c.missing },
                { id: 'machine', label: latwaittText('statusMachine', 'Translated automatically'), count: c.machine },
                { id: 'latw',    label: latwaittText('statusLatw', 'Translated with LATW'), count: c.latw },
                { id: 'manual',  label: latwaittText('statusManual', 'Translated by hand'), count: c.manual }
            ];
            var fhtml = '';
            $.each(filters, function(_i, f) {
                var on = preview.filter === f.id;
                fhtml += '<button type="button" class="latwaitt-preview-filter' + (on ? ' is-current' : '') + '" data-filter="' + f.id + '" aria-pressed="' + (on ? 'true' : 'false') + '">' +
                    escHtml(f.label) + ' <span class="latwaitt-preview-count">' + Number(f.count || 0) + '</span></button>';
            });
            $m.find('.latwaitt-preview-filters').html(fhtml);

            $m.find('.latwaitt-preview-summary').text(
                latwaittText('previewSummary', '%1$d of %2$d strings would be sent.')
                    .replace('%1$d', Number(c.send[mode] || 0))
                    .replace('%2$d', Number(c.total || 0))
            );

            if (!d.items.length) {
                $m.find('.latwaitt-preview-table').empty();
                return;
            }

            var rows = '';
            $.each(d.items, function(i, it) {
                var sends = !!it.send[mode];
                if (preview.filter === 'send' ? !sends : (preview.filter !== 'all' && it.status !== preview.filter)) {
                    return;
                }
                var st = PREVIEW_STATUSES[it.status] || PREVIEW_STATUSES.missing;
                var hint = st.hint ? latwaittText(st.hint, '') : '';
                var verdict;
                if (sends) {
                    verdict = '<span class="latwaitt-preview-send is-send">' + escHtml(latwaittText('willSend', 'Will be sent')) + '</span>';
                } else {
                    var r = PREVIEW_REASONS[it.reason[mode]] || PREVIEW_REASONS.translated;
                    verdict = '<span class="latwaitt-preview-send">' + escHtml(latwaittText(r.key, r.fallback)) + '</span>';
                }
                rows += '<tr class="' + (sends ? 'is-send' : 'is-kept') + '">' +
                    '<td class="latwaitt-preview-num">' + (i + 1) + '</td>' +
                    '<td><div class="latwaitt-preview-text">' + escHtml(it.source) + '</div></td>' +
                    '<td><div class="latwaitt-preview-text">' + (it.translation === '' ? '<span class="latwaitt-preview-none">—</span>' : escHtml(it.translation)) + '</div></td>' +
                    '<td><span class="latwaitt-preview-status is-' + escHtml(it.status) + '"' + (hint ? ' title="' + escHtml(hint) + '"' : '') + '>' + escHtml(latwaittText(st.key, st.fallback)) + '</span></td>' +
                    '<td>' + verdict + '</td>' +
                    '</tr>';
            });

            if (rows === '') {
                $m.find('.latwaitt-preview-table').html('<p class="latwaitt-preview-empty">' + escHtml(latwaittText('previewEmptyFilter', 'No strings in this view.')) + '</p>');
                return;
            }

            $m.find('.latwaitt-preview-table').html(
                '<table class="wp-list-table widefat fixed striped"><thead><tr>' +
                    '<th class="latwaitt-preview-num">#</th>' +
                    '<th>' + escHtml(latwaittText('colSource', 'Source')) + '</th>' +
                    '<th>' + escHtml(latwaittText('colTranslation', 'Translation')) + '</th>' +
                    '<th class="latwaitt-preview-col-status">' + escHtml(latwaittText('colStatus', 'Status')) + '</th>' +
                    '<th class="latwaitt-preview-col-send">' + escHtml(latwaittText('colSendNow', 'If you translate now')) + '</th>' +
                '</tr></thead><tbody>' + rows + '</tbody></table>'
            );
        }

        $(document).on('click', '.latwaitt-preview-strings', function(e) {
            e.preventDefault();
            var $btn = $(this);
            var $cell = $btn.closest('.latwaitt-language-checkboxes');
            var langs = [];
            var first = '';

            // The languages of the row, as its chips show them.
            $cell.find('.latwaitt-lang-checkbox-label[data-lang-code]').each(function() {
                var $chip = $(this);
                var code = String($chip.attr('data-lang-code'));
                var $label = $chip.clone();
                $label.find('span, input').remove();
                langs.push({ code: code, label: $.trim($label.text()) || code });
                if (first === '' && $chip.find('input').attr('data-state') !== 'translated') {
                    first = code;
                }
            });
            if (!langs.length) return;

            // The Taxonomy Translation screen's mode, when there is one.
            var $mode = $('#latwaitt-tax-mode');

            preview.type = String($btn.attr('data-object-type'));
            preview.id = parseInt($btn.attr('data-object-id'), 10) || 0;
            preview.taxonomy = String($btn.attr('data-taxonomy') || '');
            preview.langs = langs;
            preview.lang = first || langs[0].code;
            preview.mode = $mode.length ? String($mode.val() || '') : '';
            preview.filter = 'all';
            preview.opener = this;

            var $m = ensurePreviewModal();
            $('#latwaitt-preview-title').text(latwaittText('previewTitle', 'Strings of “%s”').replace('%s', $.trim($btn.closest('tr').find('.row-title, .column-primary strong a').first().text())));
            $m.fadeIn(150);
            $m.find('.latwaitt-modal-close').trigger('focus');
            loadPreview();
        });

        $(document).on('click', '.latwaitt-cancel-translation', function() {
            var $button = $(this);
            var translationId = $button.data('translation-id');
            // A row waiting for LATW Cloud may already be with the AI provider.
            var confirmKey = String($button.data('cloud')) === '1' ? 'cancelConfirmCloud' : 'cancelConfirm';
            var confirmMsg = (latwaittAdmin.i18n && latwaittAdmin.i18n[confirmKey])
                ? latwaittAdmin.i18n[confirmKey]
                : 'Are you sure you want to cancel this translation?';

            latwaittAsk(confirmMsg, $button, {
                danger: true,
                confirm: latwaittText('cancelTranslation', 'Cancel translation'),
                cancel: latwaittText('keepTranslation', 'Keep it')
            }).then(function(ok) {
                if (ok) {
                    cancelTranslation($button, translationId);
                }
            });
        });

        function cancelTranslation($button, translationId) {
            $button.prop('disabled', true).text(latwaittText('cancelling', 'Cancelling…'));

            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_cancel_translation',
                    translation_id: translationId,
                    _wpnonce: latwaittAdmin.nonce
                },
                success: function(response) {
                    if (response.success) {
                        var $row = $button.closest('tr');
                        var $tbody = $row.closest('tbody');
                        $row.remove();
                        if ($tbody.find('tr').length === 0) {
                            $tbody.closest('.latwaitt-queue-section').remove();
                        }
                        latwaittNotice(latwaittResponseMessage(response, 'cancelled', 'Translation cancelled'), 'success');
                    } else {
                        latwaittNotice(latwaittResponseMessage(response, 'cancelFailed', 'The translation could not be cancelled.'), 'error', $button);
                        $button.prop('disabled', false).text(latwaittText('cancel', 'Cancel'));
                    }
                },
                error: function(xhr, status, error) {
                    latwaittNotice(latwaittRequestFailed(error, status), 'error', $button);
                    $button.prop('disabled', false).text(latwaittText('cancel', 'Cancel'));
                }
            });
        }

        // ========================================
        // CHECK RESPONSES (MANUAL CRON)
        // ========================================
        $('.latwaitt-check-responses-btn').on('click', function(e) {
            e.preventDefault();
            var $button = $(this);
            var originalHtml = $button.html();
            // Keep the width while the label is swapped, so the button does not jump.
            $button.css('width', $button.outerWidth() + 'px');
            $button.prop('disabled', true);
            $button.html('<span class="dashicons dashicons-update dashicons-update-spin"></span> ' + escapeHtml(latwaittText('checking', 'Checking…')));

            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_check_responses',
                    _wpnonce: latwaittAdmin.nonce
                },
                success: function(response) {
                    if (response.success) {
                        latwaittReloadWithNotice(response.data && response.data.message);
                    } else {
                        latwaittNotice(latwaittResponseMessage(response, 'checkFailed', 'The responses could not be checked.'), 'error', $button);
                    }
                },
                error: function(xhr, status, error) {
                    latwaittNotice(latwaittRequestFailed(error, status), 'error', $button);
                },
                complete: function() {
                    $button.prop('disabled', false);
                    $button.html(originalHtml);
                    $button.css('width', '');
                }
            });
        });


        // ========================================
        // HISTORY PAGE - DATA POPUP
        // ========================================
        if ($('#latwaitt-history-table').length) {
            $(document).on('click', '.latwaitt-data-view-btn', function() {
                var rowId  = $(this).attr('data-row-id');
                var type   = $(this).attr('data-type');
                var title  = $(this).attr('data-title');
                var el     = document.getElementById('latwaitt-' + type + '-' + rowId);
                var content = el ? el.value : '';
                try { content = JSON.stringify(JSON.parse(content), null, 2); } catch(e) {}
                $('#latwaitt-data-modal-title').text(title);
                $('#latwaitt-data-modal-content').text(content);
                $('#latwaitt-data-modal').fadeIn(200);
            });

            $('#latwaitt-data-modal .latwaitt-modal-close').on('click', function() {
                $('#latwaitt-data-modal').fadeOut(200);
            });
            $('#latwaitt-data-modal .latwaitt-modal-overlay').on('click', function() {
                $('#latwaitt-data-modal').fadeOut(200);
            });
        }

        // ========================================
        // SETTINGS - UNSAVED CHANGES
        // ========================================
        // The card of a settings form whose values differ from the saved ones
        // gets a blue border, and its Save button an "Unsaved changes" note.
        // Comparing with a snapshot (not just "something was typed") clears
        // both when a value is put back. Saving reloads the page, which starts
        // a fresh snapshot.
        (function() {
            if (new URLSearchParams(window.location.search).get('page') !== 'latwaitt-settings') {
                return;
            }

            var label = latwaittText('unsavedChanges', 'Unsaved changes');

            $('.wrap form[method="post"]').each(function() {
                var $form  = $(this);
                // The form's own cards; a form inside a card (License Key) marks that card.
                var $cards = $form.find('.form-table');
                if (!$cards.length) {
                    $cards = $form.closest('.form-table');
                }
                if (!$cards.length) {
                    return;
                }

                var $note = $('<span class="latwaitt-unsaved" role="status" hidden></span>').text(label);
                $form.find('p.submit').first().append($note);

                var saved = null;

                function check() {
                    if (saved === null) {
                        return;
                    }
                    var dirty = $form.serialize() !== saved;
                    $cards.toggleClass('latwaitt-is-dirty', dirty);
                    $note.prop('hidden', !dirty);
                }

                $form.on('input change', check);
                // Buttons that set fields from script (select all, etc.) fire no change event.
                $form.on('click', function() {
                    setTimeout(check, 0);
                });

                // After the screen's own scripts have set their starting values.
                setTimeout(function() {
                    saved = $form.serialize();
                }, 0);
            });
        })();

        // ========================================
        // TRANSLATIONS FILTER - LOCALSTORAGE
        // ========================================
        (function() {
            if (!$('.latwaitt-filter-bar').length) {
                return;
            }

            var filterFields = ['filter_status', 'filter_author', 'filter_cat', 'filter_tag'];

            try {
                var urlParams   = new URLSearchParams(window.location.search);
                var tab         = urlParams.get('tab') || '';
                var storageKey  = 'latwaitt_filters_' + tab;

                var hasFiltersInUrl = filterFields.some(function(f) {
                    return urlParams.has(f) && urlParams.get(f) !== '' && urlParams.get(f) !== '0';
                });

                if (hasFiltersInUrl) {
                    // Persist current URL filter values to localStorage
                    var toSave = {};
                    filterFields.forEach(function(f) { toSave[f] = urlParams.get(f) || ''; });
                    localStorage.setItem(storageKey, JSON.stringify(toSave));
                } else {
                    // Restore from localStorage unless user navigated back (avoid redirect loop)
                    var navEntry = window.performance && window.performance.getEntriesByType && window.performance.getEntriesByType('navigation')[0];
                    var navType  = navEntry ? navEntry.type : 'navigate';

                    if (navType !== 'back_forward') {
                        var stored = localStorage.getItem(storageKey);
                        if (stored) {
                            var savedFilters = JSON.parse(stored);
                            var hasValues = filterFields.some(function(f) {
                                return savedFilters[f] && savedFilters[f] !== '' && savedFilters[f] !== '0';
                            });
                            if (hasValues) {
                                var newUrl = new URL(window.location.href);
                                filterFields.forEach(function(f) {
                                    if (savedFilters[f] && savedFilters[f] !== '0') {
                                        newUrl.searchParams.set(f, savedFilters[f]);
                                    }
                                });
                                window.location.href = newUrl.toString();
                                return;
                            }
                        }
                    }
                }

                // Clear filters button: wipe localStorage then navigate to clear URL
                $(document).on('click', '.latwaitt-clear-filters', function(e) {
                    e.preventDefault();
                    try { localStorage.removeItem(storageKey); } catch(ex) {}
                    window.location.href = $(this).attr('href');
                });

                // Save to localStorage on filter form submit
                $('#latwaitt-filter-form').on('submit', function() {
                    var $form  = $(this);
                    var toSave = {};
                    filterFields.forEach(function(f) {
                        var $el = $form.find('[name="' + f + '"]');
                        if ($el.length) { toSave[f] = $el.val() || ''; }
                    });
                    try { localStorage.setItem(storageKey, JSON.stringify(toSave)); } catch(ex) {}
                });

            } catch(ex) {
                // localStorage not available, no-op
            }
        })();

        // ========================================
        // SETTINGS PAGE - RESET PROMPT
        // ========================================
    });

})(jQuery);
