/**
 * Settings → General, engine LATW Cloud: pairing, connection test, plan summary.
 *
 * The secret never reaches this script — pairing is driven by admin-ajax, which
 * holds the PKCE verifier and talks to LATW Cloud from the server.
 */
(function($) {
    'use strict';

    var config = window.latwaittCloud || {};
    var i18n = config.i18n || {};
    var POLL_MS = 2000;
    var POLL_LIMIT_MS = 15 * 60 * 1000;

    function request(action) {
        return $.post(config.ajaxUrl, {action: action, nonce: config.nonce});
    }

    function errorOf(response) {
        return response && response.data && response.data.message ? response.data.message : '';
    }

    function show(message, type, link) {
        var $box = $('#latwaitt-cloud-message');
        var $p = $box.find('p').empty().text(message);
        if (link) {
            $p.append(' ').append($('<a target="_blank" rel="noopener noreferrer">').attr('href', link.href).text(link.label));
        }
        $box.removeClass('notice-success notice-error notice-warning notice-info')
            .addClass('notice-' + (type || 'info'))
            .prop('hidden', false);
    }

    // The page reloads to show the connected state; the message survives the
    // reload in sessionStorage and is shown again by showSavedMessage().
    var NOTICE_KEY = 'latwaittCloudNotice';

    function reloadWith(message, type) {
        try {
            window.sessionStorage.setItem(NOTICE_KEY, JSON.stringify({message: message, type: type}));
        } catch (e) {
            // Storage blocked: the page still reloads, only without the message.
        }
        location.reload();
    }

    function showSavedMessage() {
        var saved = null;
        try {
            saved = window.sessionStorage.getItem(NOTICE_KEY);
            window.sessionStorage.removeItem(NOTICE_KEY);
        } catch (e) {
            return;
        }
        if (!saved) {
            return;
        }
        try {
            saved = JSON.parse(saved);
        } catch (e) {
            return;
        }
        if (saved && saved.message) {
            show(String(saved.message), saved.type === 'error' || saved.type === 'warning' ? saved.type : 'success');
        }
    }

    // LATW Cloud sends the plan's display name ("Free" for payg) and the Credits
    // available, exact (61.7). Before December 2026 it sent only the plan and a
    // balance in micro-USD; that answer is shown the way it was then.
    function planLabel(data) {
        if (data.plan_name) {
            return String(data.plan_name);
        }
        var plan = String(data.plan || '');
        return plan === 'payg' ? i18n.payAsYouGo : plan.charAt(0).toUpperCase() + plan.slice(1);
    }

    function balanceLabel(data) {
        if (typeof data.balance_credits !== 'number') {
            return '$' + (Number(data.balance_micro_usd || 0) / 1000000).toFixed(2);
        }
        var amount = data.balance_credits.toLocaleString(undefined, {maximumFractionDigits: 6});
        return (data.balance_credits === 1 ? i18n.creditOne : i18n.credits).replace('%s', amount);
    }

    function poll(startedAt) {
        request('latwaitt_cloud_poll').done(function(response) {
            var data = response && response.data ? response.data : {};
            if (!response || !response.success) {
                show(i18n.error + ' ' + errorOf(response), 'error');
                return;
            }
            if (data.status === 'pending') {
                if (Date.now() - startedAt > POLL_LIMIT_MS) {
                    show(i18n.expired, 'error');
                    return;
                }
                setTimeout(function() { poll(startedAt); }, POLL_MS);
                return;
            }
            if (data.status === 'connected') {
                if (data.verified) {
                    reloadWith(i18n.connected, 'success');
                } else {
                    reloadWith(i18n.connectedNotVerified + ' ' + (data.error || ''), 'error');
                }
                return;
            }
            show(data.message || i18n.expired, 'error');
            $('#latwaitt-cloud-connect').prop('disabled', false);
        }).fail(function() {
            // A dropped request is not the end of the pairing — try again.
            setTimeout(function() { poll(startedAt); }, POLL_MS);
        });
    }

    $(function() {
        showSavedMessage();

        $('#latwaitt-cloud-connect').on('click', function() {
            var $button = $(this).prop('disabled', true);
            // Opened inside the click handler, before any request: a window opened
            // later is treated as a popup and blocked by the browser.
            var popup = window.open('', 'latw-connect', 'width=560,height=760');
            show(i18n.starting, 'info');

            request('latwaitt_cloud_connect').done(function(response) {
                if (!response || !response.success) {
                    if (popup) {
                        popup.close();
                    }
                    show(i18n.error + ' ' + errorOf(response), 'error');
                    $button.prop('disabled', false);
                    return;
                }
                var url = response.data.authorize_url;
                if (popup && !popup.closed) {
                    popup.location.href = url;
                    show(i18n.waiting, 'info');
                } else {
                    show(i18n.popupBlocked, 'warning', {href: url, label: i18n.openLatw});
                }
                poll(Date.now());
            }).fail(function() {
                if (popup) {
                    popup.close();
                }
                show(i18n.error, 'error');
                $button.prop('disabled', false);
            });
        });

        $('#latwaitt-cloud-test').on('click', function() {
            var $button = $(this).prop('disabled', true);
            show(i18n.testing, 'info');
            request('latwaitt_cloud_test').done(function(response) {
                if (!response || !response.success) {
                    show(i18n.error + ' ' + errorOf(response), 'error');
                } else if (response.data.ok) {
                    show(i18n.reachable + ' (' + response.data.latency_ms + ' ms)', 'success');
                } else {
                    show(response.data.error || i18n.error, 'error');
                }
            }).fail(function() {
                show(i18n.error, 'error');
            }).always(function() {
                $button.prop('disabled', false);
            });
        });

        $('#latwaitt-cloud-disconnect').on('click', function() {
            var trigger = this;
            var asked = window.latwaittConfirm
                ? window.latwaittConfirm(i18n.disconnectConfirm, {trigger: trigger, danger: true})
                : Promise.resolve(window.confirm(i18n.disconnectConfirm));
            asked.then(function(ok) {
                if (ok) {
                    disconnect(trigger);
                }
            });
        });

        function disconnect(trigger) {
            var $button = $(trigger).prop('disabled', true);
            request('latwaitt_cloud_disconnect').done(function(response) {
                if (response && response.success) {
                    // Disconnected here even when LATW Cloud could not be told; then it says so.
                    if (response.data && response.data.warning) {
                        reloadWith(response.data.warning, 'warning');
                    } else {
                        reloadWith(i18n.disconnected, 'success');
                    }
                    return;
                }
                show(errorOf(response) || i18n.error, 'error');
                $button.prop('disabled', false);
            }).fail(function() {
                show(i18n.error, 'error');
                $button.prop('disabled', false);
            });
        }

        var $summary = $('#latwaitt-cloud-summary');
        if ($summary.length) {
            request('latwaitt_cloud_summary').done(function(response) {
                if (!response || !response.success) {
                    $summary.text(errorOf(response) || i18n.error);
                    return;
                }
                var data = response.data;
                $summary.text(planLabel(data) + ' · ' + balanceLabel(data));

                if (data.model_name) {
                    $('#latwaitt-cloud-model').text(data.model_name + ' · ' + (data.ai_source === 'byok' ? i18n.ownKeyLabel : i18n.creditsLabel));
                }

                var $jobs = $('#latwaitt-cloud-jobs');
                if (!data.jobs || !data.jobs.length) {
                    return;
                }
                var $list = $('<ul style="margin:0;">');
                $.each(data.jobs, function(_, job) {
                    $list.append($('<li>').append(
                        $('<a target="_blank" rel="noopener noreferrer">').attr('href', job.url).text('#' + job.number),
                        document.createTextNode(' · ' + String(job.status).replace(/_/g, ' ') + ' · ' + job.done_items + ' / ' + job.total_items)
                    ));
                });
                $jobs.empty().append($list);
            }).fail(function() {
                $summary.text(i18n.error);
            });
        }
    });
})(jQuery);
