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
         * "Update Translations" sends only the new text of a page — nothing
         * that already has a translation is replaced — so the confirmation
         * says that, for the modal's single-row action and its "Translate
         * Selected" alike.
         */
        function confirmUpdateTranslations(count, $button) {
            return latwaittAsk(latwaittText('updateConfirm', 'Translate the new text on %d page(s)? Strings that already have a translation stay as they are.').replace('%d', count), $button);
        }

        /**
         * Cells an extension wants in front of the modal table's own.
         *
         * The Update Translations modal builds its table here rather than in PHP,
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
         * sent twice, and show the queued indicator next to it.
         */
        function markLanguageQueued($checkbox) {
            $checkbox.prop('disabled', true).prop('checked', false);

            var $row = $checkbox.closest('.latwaitt-lang-row');
            $row.addClass('latwaitt-lang-disabled');

            if (!$row.find('.latwaitt-queue-indicator').length) {
                $row.append('<span class="latwaitt-queue-indicator latwaitt-queue-queued">⏳ ' + escapeHtml(latwaittText('queued', 'Queued')) + '</span>');
            }
        }

        /**
         * Undo markLanguageQueued() after a failed enqueue. Only the indicator is
         * removed — the language name and state icon are siblings and must stay.
         */
        function unmarkLanguageQueued($checkbox) {
            $checkbox.prop('disabled', false).prop('checked', true);

            var $row = $checkbox.closest('.latwaitt-lang-row');
            $row.removeClass('latwaitt-lang-disabled');
            $row.find('.latwaitt-queue-indicator').remove();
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
        function queueTranslations(postIds, targetLanguages, $button, forceFull) {
            // Disable button
            $button.prop('disabled', true);
            var originalText = $button.text();
            $button.text(latwaittText('queueing', 'Queueing…'));

            eachQueuedLanguage(postIds, targetLanguages, markLanguageQueued);

            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_queue_translations',
                    post_ids: postIds,
                    target_languages: targetLanguages,
                    // Every caller on these screens passes false. The flag
                    // stays in the request for parity with the queue
                    // handler, where it only skips the outdated-mode setting.
                    force_full: forceFull ? 1 : 0,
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
                        $button.text(originalText);
                    } else {
                        latwaittNotice(latwaittResponseMessage(response, 'queueFailed', 'The translation could not be queued.'), 'error', $button);
                        // Re-enable button and checkboxes on error
                        $button.prop('disabled', false);
                        $button.text(originalText);

                        eachQueuedLanguage(postIds, targetLanguages, unmarkLanguageQueued);
                    }
                },
                error: function(xhr, status, error) {
                    latwaittNotice(latwaittRequestFailed(error, status), 'error', $button);
                    // Re-enable button and checkboxes on error
                    $button.prop('disabled', false);
                    $button.text(originalText);

                    eachQueuedLanguage(postIds, targetLanguages, unmarkLanguageQueued);
                }
            });
        }

        // ========================================
        // UPDATE TRANSLATIONS MODAL
        // ========================================
        // Element ids and classes keep their "translate again" /
        // "retranslate" names: pro.js and the latwaitt:retranslate-* events
        // are keyed off them.

        var $latwaittRetranslateModal = $('#latwaitt-translate-again-modal');
        var $latwaittRetranslateStep1 = $('.latwaitt-modal-step-1');
        var $latwaittRetranslateStep2 = $('.latwaitt-modal-step-2');
        var latwaittRetranslatePostType = '';
        var latwaittRetranslatePage = 1;
        var latwaittRetranslatePerPage = 20;
        var latwaittRetranslateSearch = '';
        var latwaittRetranslateSearchTimer = null;

        // Open modal
        $('#latwaitt-translate-again-btn').on('click', function() {
            $latwaittRetranslateModal.fadeIn(200);
            $latwaittRetranslateStep1.show();
            $latwaittRetranslateStep2.hide();
            $('#latwaitt-retranslate-post-type').val('');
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
            loadTranslatedPosts($(this));
        });

        function renderRetranslationPosts(data) {
            var posts = data.posts;
            var activeLanguages = data.active_languages;
            var $container = $('#latwaitt-retranslate-posts-container');

            var html = '<div style="margin-bottom: 10px;">';
            html += '<input type="text" id="latwaitt-retranslate-search-input" placeholder="' + escapeHtml(latwaittText('searchPages', 'Search pages…')) + '" value="' + escapeHtml(latwaittRetranslateSearch) + '" style="width: 100%; padding: 6px 10px; box-sizing: border-box;">';
            html += '</div>';

            if (!posts || posts.length === 0) {
                html += '<p>' + escapeHtml(latwaittRetranslateSearch
                    ? latwaittText('noSearchMatch', 'No pages found matching your search.')
                    : latwaittText('noChangedPages', 'No page of this type has new text since it was translated.')) + '</p>';
                $container.html(html);
                attachRetranslateSearchHandler();
                return;
            }

            html += '<table class="wp-list-table widefat fixed striped">';
            html += '<thead><tr>';
            html += latwaittExtraCells('latwaitt:retranslate-head', {});
            html += '<th>' + escapeHtml(latwaittText('colTitle', 'Title')) + '</th>';
            html += '<th>' + escapeHtml(latwaittText('colStatus', 'Status')) + '</th>';
            html += '<th>' + escapeHtml(latwaittText('colNewText', 'New text')) + '</th>';
            html += '<th>' + escapeHtml(latwaittText('colModified', 'Last Modified')) + '</th>';
            html += '<th style="width: 110px;">' + escapeHtml(latwaittText('colActions', 'Actions')) + '</th>';
            html += '</tr></thead>';
            html += '<tbody>';

            $.each(posts, function(i, post) {
                var queued = post.queued_languages || [];

                html += '<tr>';
                html += latwaittExtraCells('latwaitt:retranslate-row', { post: post });
                html += '<td><strong>' + escapeHtml(post.title) + '</strong></td>';
                html += '<td>';
                html += post.status === 'publish'
                    ? '<span style="color: #00a32a;">● ' + escapeHtml(latwaittText('published', 'Published')) + '</span>'
                    : '<span style="color: #dba617;">● ' + escapeHtml(latwaittText('draft', 'Draft')) + '</span>';
                html += '</td>';

                html += '<td><div class="latwaitt-language-checkboxes">';
                html += '<label style="display: block; margin-bottom: 5px;">';
                html += '<input type="checkbox" class="latwaitt-retranslate-select-all-langs" data-post-id="' + parseInt(post.id, 10) + '" checked>';
                html += '<strong>' + escapeHtml(latwaittText('allLanguages', 'All Languages')) + '</strong>';
                html += '</label>';

                // Only the languages with new text; one already in the queue
                // is shown but cannot be sent a second time.
                $.each(post.outdated_languages || [], function(j, langCode) {
                    var langName = activeLanguages[langCode] ? activeLanguages[langCode].display_name : langCode;
                    var left     = post.untranslated && post.untranslated[langCode] ? post.untranslated[langCode] : 0;
                    var isQueued = queued.indexOf(langCode) !== -1;

                    html += '<label style="display: block; margin-left: 15px;">';
                    html += '<input type="checkbox" class="latwaitt-retranslate-select-lang" data-post-id="' + parseInt(post.id, 10) + '" data-lang-code="' + escapeHtml(langCode) + '"' + (isQueued ? ' disabled' : ' checked') + '> ';
                    html += escapeHtml(langName);
                    if (left) {
                        html += ' <span class="latwaitt-lang-count">' + escapeHtml(latwaittText('stringsLeft', '%d left').replace('%d', left)) + '</span>';
                    }
                    if (isQueued) {
                        html += ' <span class="latwaitt-queue-indicator latwaitt-queue-queued">⏳ ' + escapeHtml(latwaittText('queued', 'Queued')) + '</span>';
                    }
                    html += '</label>';
                });

                html += '</div></td>';
                html += '<td>' + escapeHtml(post.modified) + '</td>';
                html += '<td><button type="button" class="button latwaitt-retranslate-single" data-id="' + parseInt(post.id, 10) + '">' + escapeHtml(latwaittText('translate', 'Translate')) + '</button></td>';
                html += '</tr>';
            });

            html += '</tbody></table>';
            $container.html(html);

            renderRetranslatePagination(data, $container);
            attachRetranslateSearchHandler();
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

            var html = '<div style="display: flex; align-items: center; gap: 6px; margin-top: 10px; flex-wrap: wrap;">';
            html += '<span style="margin-right: 8px; color: #555;">Showing ' + start + '–' + end + ' of ' + total + '</span>';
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
        });

        $latwaittRetranslateRows.on('change', '.latwaitt-retranslate-select-lang', function() {
            var postId = $(this).data('post-id');
            var $langs = $('.latwaitt-retranslate-select-lang[data-post-id="' + postId + '"]').not(':disabled');
            var allChecked = $langs.length > 0 && $langs.length === $langs.filter(':checked').length;
            $('.latwaitt-retranslate-select-all-langs[data-post-id="' + postId + '"]').prop('checked', allChecked);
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

            confirmUpdateTranslations(1, $button).then(function(ok) {
                if (ok) {
                    queueRetranslation(id, selectedLangs, $button);
                }
            });
        });

        function queueRetranslation(id, targetLanguages, $button) {
            var originalText = $button.text();
            $button.prop('disabled', true).text(latwaittText('queueing', 'Queueing…'));

            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_queue_translations',
                    post_ids: [id],
                    target_languages: targetLanguages,
                    // Not forced: only the new text is ever sent, and the
                    // site's outdated-translation setting (an add-on may send
                    // the page's translations along as reference) applies.
                    force_full: 0,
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
                        $button.prop('disabled', false).text(originalText);
                    }
                },
                error: function(xhr, status, error) {
                    latwaittNotice(latwaittRequestFailed(error, status), 'error', $button);
                    $button.prop('disabled', false).text(originalText);
                }
            });
        }

        // Select every listed row
        $latwaittRetranslateRows.on('change', '#latwaitt-retranslate-select-all', function() {
            var checked = $(this).is(':checked');
            $('.latwaitt-retranslate-select-post').prop('checked', checked);
        });

        // Translate everything selected at once, reusing the same dispatcher
        // the main table's "Translate Selected" uses.
        $('#latwaitt-retranslate-selected').on('click', function() {
            var $button = $(this);
            var $selected = $('.latwaitt-retranslate-select-post:checked');

            if ($selected.length === 0) {
                latwaittNotice(latwaittText('selectPage', 'Select at least one page to translate.'), 'warning', $button);
                return;
            }

            var ids = [];
            var allSelectedLangs = [];
            $selected.each(function() {
                var id = $(this).val();
                ids.push(id);
                $.each(getSelectedRetranslationLanguagesForPost(id), function(i, lang) {
                    if (allSelectedLangs.indexOf(lang) === -1) {
                        allSelectedLangs.push(lang);
                    }
                });
            });

            if (allSelectedLangs.length === 0) {
                latwaittNotice(latwaittText('selectLanguage', 'Select at least one language to translate.'), 'warning', $button);
                return;
            }

            confirmUpdateTranslations(ids.length, $button).then(function(ok) {
                if (ok) {
                    queueTranslations(ids, allSelectedLangs, $button, false);
                }
            });
        });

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

            // Strings are identified by a typed id ('r123' for a page string,
            // 'g45' for gettext), so these stay strings.
            var stringIds = $('.latwaitt-string-cb:checked').map(function(){
                return String($(this).val());
            }).get();

            if (!stringIds.length) {
                latwaittNotice(latwaittText('selectStrings', 'Select at least one string.'), 'warning', $btn);
                return;
            }

            // Collect target langs: union of all language checkboxes that the user ticked
            // for any of the selected strings. If none ticked, fall back to all available
            // target language codes that appear next to selected rows.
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

            $btn.prop('disabled', true);
            $status.text(latwaittText('queueing', 'Queueing…'));

            $.ajax({
                url: latwaittAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'latwaitt_queue_string_translations',
                    string_ids: stringIds,
                    target_langs: targetLangs,
                    _wpnonce: latwaittAdmin.nonce
                },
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
                        $('#latwaitt-string-batch-body').html('<p style="color:#a00;">' + escHtml(resp.data && resp.data.message ? resp.data.message : latwaittText('error', 'Error')) + '</p>');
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
                            '<td><div style="white-space:pre-wrap;">' + (it.translated_value == null ? '<em style="color:#888;">—</em>' : escHtml(it.translated_value)) + '</div></td>' +
                            '</tr>';
                    });
                    html += '</tbody></table>';
                    $('#latwaitt-string-batch-body').html(html);
                },
                error: function(_x, _s, err){
                    $('#latwaitt-string-batch-body').html('<p style="color:#a00;">' + escHtml(latwaittText('requestFailed', 'The request failed: %s').replace('%s', err)) + '</p>');
                }
            });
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
        $('#latwaitt-check-responses-btn').on('click', function(e) {
            e.preventDefault();
            var $button = $(this);
            var originalHtml = $button.html();
            $button.prop('disabled', true);
            $button.html('<span class="dashicons dashicons-update dashicons-update-spin" style="vertical-align: middle; margin-top: -2px;"></span> ' + escapeHtml(latwaittText('checking', 'Checking…')));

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
