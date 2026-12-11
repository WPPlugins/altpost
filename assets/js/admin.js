/**
 * AltPost — Admin JavaScript.
 * Batch runner, inline autosave, license activation.
 */
jQuery(function ($) {
    'use strict';

    var running  = false;
    var paused   = false;
    var stopped  = false;
    var freshRun = false; // true until the first non-locked successful tick
    var pendingIds = null; // selected IDs for start/retry until the queue is accepted
    var selectedIds = {}; // { id: true } across pages
    var runCompletedIds = {}; // succeeded IDs in the current run (quota resume drops these)
    var queuePage = 1;
    var queueMeta = { total: 0, pages: 1, credits_remaining: -1, default_select_count: 0 };
    var queueSeeded = false; // auto-select defaults only once per refresh

    /* ------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------ */

    function escapeHtml(str) {
        return $('<div>').text(str == null ? '' : str).html();
    }

    function setStatus($el, text, cls) {
        $el.removeClass('is-ok is-error').text(text);
        if (cls) { $el.addClass(cls); }
    }

    // Maximum rows we keep in the DOM. Anything older is dropped so long
    // runs can't balloon the page memory.
    var MAX_DOM_ROWS = 200;
    var batchScoreBefore = -1;

    function showBatchWinModal() {
        var $modal = $('#altpost-win-modal');
        if (!$modal.length) {
            return;
        }
        $.post(ALTPOST.ajax, {
            action: 'altpost_batch_win',
            nonce: ALTPOST.nonce,
            before_score: batchScoreBefore
        }).done(function (resp) {
            if (!resp || !resp.success || !resp.data) {
                return;
            }
            var d = resp.data;
            $('#altpost-win-message').text(d.message || 'Batch finished.');
            var sub = '';
            if (typeof d.missing === 'number') {
                sub = d.missing > 0
                    ? (d.missing + ' images still missing alt text.')
                    : 'No missing alt text remaining in the scored library.';
            }
            $('#altpost-win-sub').text(sub);
            if (d.show_review) {
                $('#altpost-win-review').show();
            } else {
                $('#altpost-win-review').hide();
            }
            if (d.health && typeof applyHealth === 'function') {
                applyHealth(d.health);
            } else if (typeof d.after === 'number' && typeof applyHealth === 'function') {
                applyHealth({ score: d.after, issues: d.issues || null });
            }
            $modal.attr('aria-hidden', 'false').addClass('is-open');
            $modal.find('.altpost-modal-close').trigger('focus');
        });
    }

    // Oneshot overwrite is scoped to the selection that armed it (health modal).
    // Failed/quota restarts can re-arm for the same IDs; a later unrelated
    // selection cannot silently overwrite without the modal.
    var oneshotArmed = false;
    var oneshotScopeIdsKey = null;
    var oneshotAwaitingQueue = false;
    var oneshotClearPromise = null;
    // Set when a server clear fails so Start retries before creating a batch.
    var oneshotServerNeedsClear = false;
    var queueLoadSeq = 0;

    function selectedIdsKey() {
        return selectedIdList().slice().sort(function (a, b) { return a - b; }).join(',');
    }

    function bindOneshotOverwriteScope() {
        oneshotScopeIdsKey = selectedIdsKey();
    }

    function armOneshotOverwrite(opts) {
        oneshotArmed = true;
        ALTPOST.overwrite = true;
        oneshotServerNeedsClear = false;
        if (opts && opts.awaitQueue) {
            oneshotAwaitingQueue = true;
            oneshotScopeIdsKey = null;
            return;
        }
        oneshotAwaitingQueue = false;
        bindOneshotOverwriteScope();
    }

    function oneshotOverwriteActiveForSelection() {
        return oneshotArmed
            && !ALTPOST.overwrite_setting
            && !!ALTPOST.overwrite
            && !oneshotAwaitingQueue
            && oneshotScopeIdsKey !== null
            && oneshotScopeIdsKey === selectedIdsKey();
    }

    function resetOneshotOverwriteFlag(opts) {
        oneshotArmed = false;
        oneshotAwaitingQueue = false;
        oneshotScopeIdsKey = null;
        ALTPOST.overwrite = !!ALTPOST.overwrite_setting;
        if (opts && opts.clearServer && !ALTPOST.overwrite_setting) {
            // Track the in-flight clear so Start can wait before building a batch.
            oneshotServerNeedsClear = true;
            var clearReq = $.post(ALTPOST.ajax, {
                action: 'altpost_clear_overwrite',
                nonce: ALTPOST.nonce
            });
            oneshotClearPromise = clearReq;
            clearReq.done(function () {
                oneshotServerNeedsClear = false;
            }).always(function () {
                if (oneshotClearPromise === clearReq) {
                    oneshotClearPromise = null;
                }
            });
            return clearReq;
        }
        return $.Deferred().resolve().promise();
    }

    function invalidateOneshotIfSelectionChanged() {
        if (!oneshotArmed || ALTPOST.overwrite_setting || oneshotAwaitingQueue) {
            return;
        }
        if (oneshotScopeIdsKey !== selectedIdsKey()) {
            resetOneshotOverwriteFlag({ clearServer: true });
        }
    }

    // Only bind once, after the health-modal continue seeds the queue.
    // Do not rebind on refresh/sort/other issue filters — that would silently
    // expand overwrite to a different selection.
    function syncOneshotScopeAfterQueueLoad() {
        if (!oneshotArmed || ALTPOST.overwrite_setting || !oneshotAwaitingQueue) {
            return;
        }
        oneshotAwaitingQueue = false;
        bindOneshotOverwriteScope();
    }

    $(document).on('click', '#altpost-win-modal [data-close="1"]', function (e) {
        e.preventDefault();
        $('#altpost-win-modal').attr('aria-hidden', 'true').removeClass('is-open');
    });

    $(document).on('click', '.altpost-decorative', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var $btn = $(this);
        var id = parseInt($btn.data('id'), 10);
        if (!id) { return; }
        var currently = String($btn.data('decorative') || '0') === '1';
        var next = currently ? 0 : 1;
        $btn.prop('disabled', true);
        $.post(ALTPOST.ajax, {
            action: 'altpost_toggle_decorative',
            nonce: ALTPOST.nonce,
            id: id,
            decorative: next
        }).done(function (resp) {
            $btn.prop('disabled', false);
            if (!resp || !resp.success) {
                window.alert((resp && resp.data && resp.data.message) || 'Could not update decorative flag.');
                return;
            }
            var on = !!(resp.data && resp.data.decorative);
            var alt = (resp.data && typeof resp.data.alt === 'string') ? resp.data.alt : '';
            // Keep every decorative control for this attachment in sync (row + modal).
            $('.altpost-decorative').each(function () {
                var $b = $(this);
                if (parseInt($b.data('id'), 10) !== id) { return; }
                $b.attr('data-decorative', on ? '1' : '0').data('decorative', on ? '1' : '0');
                $b.text(on ? 'Unmark decorative' : ( $b.closest('#altpost-summary-body').length ? 'Mark decorative' : 'Decorative' ));
            });
            $('tr[data-id="' + id + '"] .altpost-alt').text(alt);
            if (on && selectedIds[id]) {
                delete selectedIds[id];
                updateQueueHint();
            }
            if ($('#altpost-summary-modal').hasClass('is-open')) {
                openSummaryModal(id);
            }
        }).fail(function () {
            $btn.prop('disabled', false);
            window.alert('Network error updating decorative flag.');
        });
    });

    $('#altpost-refresh-credits').on('click', function (e) {
        e.preventDefault();
        var $btn = $(this);
        var $status = $('#altpost-refresh-credits-status');
        $btn.prop('disabled', true);
        $status.text('Refreshing…');
        $.post(ALTPOST.ajax, {
            action: 'altpost_refresh_credits',
            nonce: ALTPOST.nonce
        }).done(function (resp) {
            $btn.prop('disabled', false);
            if (!resp || !resp.success) {
                $status.text((resp && resp.data && resp.data.message) || 'Could not refresh credits.');
                return;
            }
            $status.text(resp.data.label || 'Credits refreshed.');
            if (resp.data.quota && typeof applyQuota === 'function') {
                applyQuota({
                    used: resp.data.used,
                    limit: resp.data.limit,
                    remaining: resp.data.quota.credits_remaining,
                    plan: resp.data.plan
                });
            }
        }).fail(function () {
            $btn.prop('disabled', false);
            $status.text('Network error.');
        });
    });

    function rowHtml(r) {
        var statusText  = r.status || '';
        var statusClass = 'altpost-status-' + statusText.replace(/\s+/g, '-');
        var alt         = r.alt || r.msg || '';
        var thumb       = r.thumb || '';
        var lang        = r.lang || '';

        // data-status + data-search are read by the search/filter logic below.
        var searchBlob = (r.id + ' ' + alt + ' ' + statusText + ' ' + lang).toLowerCase();

        return '<tr data-id="' + r.id + '" data-lang="' + escapeHtml(lang) + '" data-status="' + escapeHtml(statusText) + '" data-search="' + escapeHtml(searchBlob) + '">' +
            '<td class="altpost-thumb">' + thumb + '</td>' +
            '<td class="altpost-id-cell">#' + r.id + '</td>' +
            '<td class="altpost-lang">' + escapeHtml(lang || '—') + '</td>' +
            '<td><div class="altpost-alt" contenteditable="true" role="textbox" aria-label="Alt text for attachment ' + r.id + '">' + escapeHtml(alt) + '</div></td>' +
            '<td><span class="' + statusClass + '">' + escapeHtml(statusText) + '</span></td>' +
            '<td>' +
                '<button type="button" class="button altpost-rerun" data-id="' + r.id + '">Re-run</button> ' +
                '<button type="button" class="button altpost-rollback" data-id="' + r.id + '" data-lang="' + escapeHtml(lang) + '">Rollback</button> ' +
                '<button type="button" class="button altpost-decorative" data-id="' + r.id + '" data-decorative="' + (r.decorative ? '1' : '0') + '" title="Mark as decorative (empty alt)">' +
                    (r.decorative ? 'Unmark decorative' : 'Decorative') +
                '</button>' +
            '</td>' +
        '</tr>';
    }

    function renderResults(rows) {
        var $body = $('#altpost-results');
        if (!rows || !rows.length) {
            $body.html('<tr class="altpost-empty-row"><td colspan="6">No results yet. Click Start to begin.</td></tr>');
            applyResultsFilter();
            return;
        }

        var html = '';
        rows.forEach(function (r) { html += rowHtml(r); });
        $body.html(html);
        applyResultsFilter();
    }

    // Prepend a tick of new results to the existing feed. Dedupes by id+lang so a
    // re-run on an already-visible image updates in place instead of stacking.
    function prependResults(rows) {
        if (!rows || !rows.length) { return; }

        var $body = $('#altpost-results');
        $body.find('.altpost-empty-row').remove();

        // Iterate newest-first (rows come from the server in tick order).
        for (var i = rows.length - 1; i >= 0; i--) {
            var r = rows[i];
            var lang = r.lang || '';
            var $existing = $body.find('tr[data-id="' + r.id + '"][data-lang="' + lang + '"]');
            if (!$existing.length && !lang) {
                $existing = $body.find('tr[data-id="' + r.id + '"]').filter(function () {
                    return !$(this).attr('data-lang');
                });
            }
            var $row = $(rowHtml(r));

            if ($existing.length) {
                $existing.replaceWith($row);
            } else {
                $body.prepend($row);
            }

            // Briefly flash the row so the user can see activity.
            $row.addClass('altpost-row-flash');
            (function ($r) {
                setTimeout(function () { $r.removeClass('altpost-row-flash'); }, 1200);
            })($row);
        }

        // Trim overflow off the bottom.
        var $rowsAll = $body.children('tr');
        if ($rowsAll.length > MAX_DOM_ROWS) {
            $rowsAll.slice(MAX_DOM_ROWS).remove();
        }

        // Re-apply any active search/filter so newly-added rows respect them.
        applyResultsFilter();
    }

    /* ──────────────────────────────────────────────────────────────
       Attachment Summary Modal — click thumbnail or ID for details
       ────────────────────────────────────────────────────────────── */

    function openSummaryModal(id) {
        var $modal = $('#altpost-summary-modal');
        if (!$modal.length) return;

        $modal.attr('aria-hidden', 'false').addClass('is-open');
        $('#altpost-summary-body').html('<p class="description">Loading…</p>');

        $.post(ALTPOST.ajax, {
            action: 'altpost_attachment_summary',
            nonce:  ALTPOST.nonce,
            id:     id
        })
        .done(function (resp) {
            if (!resp || !resp.success) {
                $('#altpost-summary-body').html('<p style="color:#d63638;">' + escapeHtml((resp && resp.data && resp.data.message) || 'Failed to load') + '</p>');
                return;
            }
            renderSummary(resp.data);
        })
        .fail(function () {
            $('#altpost-summary-body').html('<p style="color:#d63638;">Network error.</p>');
        });
    }

    function diffField(label, current, previous) {
        var changed = !!(previous) && (current || '') !== (previous || '');
        var prevBlock = '';
        if (previous && changed) {
            prevBlock = '<div class="altpost-summary-prev"><strong>Was:</strong> <span class="altpost-summary-prev-text">' + escapeHtml(previous) + '</span></div>';
        }
        var emptyClass = !current ? ' altpost-summary-empty' : '';
        return '<div class="altpost-summary-field' + (changed ? ' is-changed' : '') + '">' +
            '<div class="altpost-summary-label">' + escapeHtml(label) + (changed ? ' <span class="altpost-summary-changed-tag">changed</span>' : '') + '</div>' +
            '<div class="altpost-summary-value' + emptyClass + '">' + (current ? escapeHtml(current) : '<em>empty</em>') + '</div>' +
            prevBlock +
        '</div>';
    }

    function renderSummary(d) {
        var html = '';
        html += '<div class="altpost-summary-grid">';
        html += '  <div class="altpost-summary-preview">';
        html += '    <img src="' + escapeHtml(d.preview || '') + '" alt="" />';
        html += '    <div class="altpost-summary-meta">';
        html += '      <div><strong>#' + d.id + '</strong></div>';
        html += '      <div class="altpost-summary-filename">' + escapeHtml(d.filename || '') + '</div>';
        if (d.generated_at) {
            html += '      <div class="altpost-summary-when">Generated: ' + escapeHtml(d.generated_at) + '</div>';
        }
        html += '      <div style="margin-top:10px;">';
        html += '        <a href="' + escapeHtml(d.edit_url || '#') + '" target="_blank" class="button button-small">Edit attachment</a> ';
        html += '        <button type="button" class="button button-small altpost-decorative" data-id="' + d.id + '" data-decorative="' + (d.decorative ? '1' : '0') + '">';
        html += d.decorative ? 'Unmark decorative' : 'Mark decorative';
        html += '        </button>';
        html += '      </div>';
        if (d.decorative) {
            html += '      <p class="description">Marked decorative — skipped by Batch Runner (WCAG empty alt).</p>';
        }
        html += '    </div>';
        html += '  </div>';
        html += '  <div class="altpost-summary-fields">';
        html += diffField('Alt text',    d.current.alt,         d.previous.alt);
        html += diffField('Title',       d.current.title,       d.previous.title);
        html += diffField('Caption',     d.current.caption,     d.previous.caption);
        html += diffField('Description', d.current.description, d.previous.description);
        html += '  </div>';
        html += '</div>';

        $('#altpost-summary-body').html(html);
        $('#altpost-summary-modal .altpost-modal-close').trigger('focus');
    }

    function closeSummaryModal() {
        $('#altpost-summary-modal').attr('aria-hidden', 'true').removeClass('is-open');
    }

    // Click thumbnail or ID cell in the results table to open summary.
    $(document).on('click', '#altpost-results td.altpost-thumb, #altpost-results td.altpost-id-cell', function (e) {
        // Don't fire when clicking inside the contenteditable alt cell.
        if ($(e.target).closest('.altpost-alt').length) return;

        var $row = $(this).closest('tr');
        var id   = parseInt($row.attr('data-id'), 10);
        if (id > 0) {
            e.preventDefault();
            openSummaryModal(id);
        }
    });

    // Click in the run log opens the modal too — handy for the "what just got updated" question.
    $(document).on('click', '.altpost-run-log-item', function (e) {
        var idText = $(this).find('.altpost-log-id').text().replace(/[^0-9]/g, '');
        var id = parseInt(idText, 10);
        if (id > 0) {
            e.preventDefault();
            openSummaryModal(id);
        }
    });

    $(document).on('click', '#altpost-summary-modal [data-close="1"]', function (e) {
        e.preventDefault();
        closeSummaryModal();
    });

    $(document).on('keydown', function (e) {
        if (e.key !== 'Escape') {
            return;
        }
        if ($('#altpost-summary-modal').hasClass('is-open')) {
            closeSummaryModal();
        }
        if ($('#altpost-win-modal').hasClass('is-open')) {
            $('#altpost-win-modal').attr('aria-hidden', 'true').removeClass('is-open');
        }
    });

    /* ──────────────────────────────────────────────────────────────
       Live Results Feed — client-side search + status filter
       ────────────────────────────────────────────────────────────── */

    var resultsFilterState = {
        status: 'all',
        query:  ''
    };

    function applyResultsFilter() {
        var $body  = $('#altpost-results');
        if (!$body.length) return;

        var $rows  = $body.children('tr').not('.altpost-empty-row');
        var status = resultsFilterState.status;
        var query  = resultsFilterState.query.trim().toLowerCase();

        // Counts — by status across the FULL set, ignoring search query.
        var counts = { all: $rows.length };
        $rows.each(function () {
            var s = $(this).attr('data-status') || '';
            counts[s] = (counts[s] || 0) + 1;
        });
        $('.altpost-results-filter-count').each(function () {
            var key = $(this).attr('data-count-for');
            $(this).text((counts[key] || 0).toLocaleString());
        });

        var visible = 0;
        $rows.each(function () {
            var $r = $(this);
            var rowStatus = $r.attr('data-status') || '';
            var rowBlob   = $r.attr('data-search') || '';

            var passStatus = (status === 'all') || (rowStatus === status);
            var passQuery  = !query || rowBlob.indexOf(query) !== -1;

            if (passStatus && passQuery) {
                $r.show();
                visible++;
            } else {
                $r.hide();
            }
        });

        // "No matches" message + filter chip active state
        $('#altpost-results-empty-msg').toggle($rows.length > 0 && visible === 0);
        $('.altpost-results-filter').each(function () {
            $(this).toggleClass('is-active', $(this).attr('data-status') === status);
        });
        $('#altpost-results-clear').toggle(query.length > 0);
    }

    // Status filter chips
    $(document).on('click', '.altpost-results-filter', function () {
        resultsFilterState.status = $(this).attr('data-status') || 'all';
        applyResultsFilter();
    });

    // Search input (debounced)
    var resultsSearchTimer = null;
    $(document).on('input', '#altpost-results-search', function () {
        var v = this.value;
        clearTimeout(resultsSearchTimer);
        resultsSearchTimer = setTimeout(function () {
            resultsFilterState.query = v;
            applyResultsFilter();
        }, 120);
    });

    // Clear button
    $(document).on('click', '#altpost-results-clear', function () {
        $('#altpost-results-search').val('').focus();
        resultsFilterState.query = '';
        applyResultsFilter();
    });

    // Keyboard: ESC clears search when focused in the search box
    $(document).on('keydown', '#altpost-results-search', function (e) {
        if (e.key === 'Escape') {
            this.value = '';
            resultsFilterState.query = '';
            applyResultsFilter();
        }
    });

    function applyStats(s) {
        s = s || {};
        $('#altpost-total').text((s.total || 0).toLocaleString());
        $('#altpost-with').text((s.with_alt || 0).toLocaleString());
        $('#altpost-without').text((s.without_alt || 0).toLocaleString());
    }

    // Update the dashboard credits/quota card from the proxy-synced quota in
    // each batch response. Keeps "X / Y credits" current after every tick.
    function applyQuota(q) {
        if (!q) { return; }
        var $cell = $('#altpost-quota');
        if (!$cell.length) { return; }

        var used  = q.used || 0;
        var limit = q.limit || 0;

        if (limit > 0) {
            $cell.text(used.toLocaleString() + ' / ' + limit.toLocaleString());
            var pct = Math.min(100, Math.round((used / limit) * 100));
            var color = pct >= 90 ? '#d63638' : (pct >= 70 ? '#dba617' : '#00a32a');
            $('.altpost-quota-bar > div').css({ width: pct + '%', background: color });
            queueMeta.credits_remaining = Math.max(0, limit - used);
        } else {
            $cell.text(used.toLocaleString() + ' (unlimited)');
            queueMeta.credits_remaining = -1;
        }
        if (typeof updateQueueHint === 'function') {
            updateQueueHint();
        }
    }

    function applyTotals(t) {
        if (!t) {
            $('#altpost-run-counter').text('0 / 0');
            $('#altpost-run-breakdown').text('');
            return;
        }
        var processed = (t.processed || 0).toLocaleString();
        var total     = (t.total || 0).toLocaleString();
        $('#altpost-run-counter').text(processed + ' / ' + total);

        var parts = [];
        if (t.succeeded) { parts.push(t.succeeded.toLocaleString() + ' updated'); }
        if (t.failed)    { parts.push(t.failed.toLocaleString() + ' failed'); }
        $('#altpost-run-breakdown').text(parts.length ? '(' + parts.join(', ') + ')' : '');
    }

    // Append a short status line to the run log (under the Run Now controls).
    // Keeps only the last ~6 entries so the page doesn't grow unbounded.
    var RUN_LOG_MAX = 6;
    function pushRunLog(r) {
        if (!r) return;
        var $log = $('#altpost-run-log');
        if (!$log.length) return;

        var ok       = r.status === 'updated';
        var failed   = r.status === 'failed';
        var icon     = failed ? '✗' : (ok ? '✓' : '·');
        var iconCls  = failed ? 'altpost-log-fail' : (ok ? 'altpost-log-ok' : '');
        var filename = r.filename || ('image-' + r.id);
        var snippet  = r.alt || r.msg || '';
        if (snippet.length > 80) { snippet = snippet.substring(0, 80) + '…'; }

        var $li = $('<li class="altpost-run-log-item">' +
            '<span class="altpost-log-icon ' + iconCls + '">' + icon + '</span> ' +
            '<span class="altpost-log-id">#' + r.id + '</span> ' +
            '<span class="altpost-log-name">' + escapeHtml(filename) + '</span>' +
            (snippet ? ' <span class="altpost-log-status">— ' + escapeHtml(r.status || '') + '</span>' +
                       ' <span class="altpost-log-snippet">' + escapeHtml(snippet) + '</span>' : '') +
            '</li>');

        $log.prepend($li);

        // Trim
        var $items = $log.children('li');
        if ($items.length > RUN_LOG_MAX) {
            $items.slice(RUN_LOG_MAX).remove();
        }
    }

    // Initial load only: hydrate the results feed from the last run so the
    // user sees history when they come back to the page. Called once on DOM
    // ready — not between ticks (ticks append directly from their response).
    function hydrateFromServer() {
        $.post(ALTPOST.ajax, { action: 'altpost_stats', nonce: ALTPOST.nonce }, function (resp) {
            if (resp && resp.success) {
                applyStats(resp.data.stats);
                applyTotals(resp.data.totals);
                renderResults(resp.data.results || []);
            }
        });
    }

    // Counters-only refresh: never re-renders the results table.
    function refreshStatsOnly() {
        $.post(ALTPOST.ajax, { action: 'altpost_stats', nonce: ALTPOST.nonce }, function (resp) {
            if (resp && resp.success) {
                applyStats(resp.data.stats);
            }
        });
    }

    /* ------------------------------------------------------------
     * Queue picker (credit-safe selection)
     * ------------------------------------------------------------ */

    function selectedCount() {
        return Object.keys(selectedIds).length;
    }

    function selectedIdList() {
        return Object.keys(selectedIds).map(function (id) { return parseInt(id, 10); }).filter(Boolean);
    }

    function updateQueueHint() {
        var $hint = $('#altpost-queue-hint');
        if (!$hint.length) { return; }
        var credits = queueMeta.credits_remaining;
        var creditsLabel = (credits < 0) ? '∞' : String(credits);
        var tpl = (ALTPOST.i18n && ALTPOST.i18n.credits_selected) || '%1$s credits left — %2$s selected';
        $hint.text(tpl.replace('%1$s', creditsLabel).replace('%2$s', String(selectedCount())));
        var canGen = !!(ALTPOST.can_generate || ALTPOST.registered || ALTPOST.licensed || ALTPOST.dev_mode);
        $('#altpost-start').prop('disabled', !canGen || selectedCount() < 1 || running);
    }

    function renderQueueRows(items) {
        var $body = $('#altpost-queue-body');
        if (!$body.length) { return; }
        if (!items || !items.length) {
            var emptyMsg = ALTPOST.i18n.queue_empty || 'No images need alt text right now.';
            if (ALTPOST.health_issue) {
                emptyMsg = healthFilterMessage('empty');
            }
            $body.html('<tr class="altpost-empty-row"><td colspan="5">' + escapeHtml(emptyMsg) + '</td></tr>');
            return;
        }
        var html = items.map(function (item) {
            var id = parseInt(item.id, 10);
            var checked = selectedIds[id] ? ' checked' : '';
            var thumb = item.thumb
                ? '<img src="' + escapeHtml(item.thumb) + '" alt="" width="48" height="48" />'
                : '<span class="altpost-queue-no-thumb">—</span>';
            var file = escapeHtml(item.filename || item.title || '');
            var alt = escapeHtml(item.alt || '');
            return '<tr data-id="' + id + '">' +
                '<td><input type="checkbox" class="altpost-queue-check" value="' + id + '"' + checked + ' /></td>' +
                '<td class="altpost-thumb">' + thumb + '</td>' +
                '<td>#' + id + '</td>' +
                '<td class="altpost-queue-file">' + file + '</td>' +
                '<td class="altpost-queue-alt">' + (alt || '<em>—</em>') + '</td>' +
                '</tr>';
        }).join('');
        $body.html(html);
    }

    function healthIssueLabel(issue) {
        issue = issue || ALTPOST.health_issue || '';
        if (!issue) { return ''; }
        var labels = ALTPOST.health_labels || {};
        if (labels[issue]) { return labels[issue]; }
        var $link = $('.altpost-health-issue-link[data-issue="' + issue + '"]');
        var fromLab = $link.find('.lab').text();
        if (fromLab) { return $.trim(fromLab); }
        if ($link.length) { return $.trim($link.text().replace(/^\d+/, '')); }
        return issue.replace(/_/g, ' ');
    }

    function healthFilterMessage(kind, total) {
        var label = healthIssueLabel();
        var i18n = ALTPOST.i18n || {};
        if (kind === 'loading') {
            return (i18n.health_queue_loading || 'Loading %s images…').replace('%s', label);
        }
        if (kind === 'empty') {
            return (i18n.health_queue_empty || 'No images found with %s.').replace('%s', label);
        }
        return (i18n.health_queue_ready || 'Showing %1$s images with %2$s — select and run to update.')
            .replace('%1$s', String(total || 0))
            .replace('%2$s', label);
    }

    function setHealthFilterStatus(msg, isEmpty, isLoading) {
        var $healthStatus = $('#altpost-health-filter-status');
        var $queueStatus = $('#altpost-queue-filter-status');
        if ($healthStatus.length) {
            $healthStatus.text(msg || '');
        }
        if ($queueStatus.length) {
            if (msg) {
                $queueStatus
                    .prop('hidden', false)
                    .toggleClass('is-empty', !!isEmpty)
                    .toggleClass('is-loading', !!isLoading)
                    .text(msg);
            } else {
                $queueStatus.prop('hidden', true).removeClass('is-empty is-loading').text('');
            }
        }
    }

    function selectHealthIssue(issue) {
        $('.altpost-health-issue-link')
            .removeClass('is-selected')
            .removeAttr('aria-current');
        if (!issue) { return; }
        $('.altpost-health-issue-link[data-issue="' + issue + '"]')
            .addClass('is-selected')
            .attr('aria-current', 'true');
    }

    var pendingOverwriteIssue = '';
    var overwriteModalLastFocus = null;

    function issueNeedsOverwrite(issue) {
        if (!issue || issue === 'missing') { return false; }
        // Filename-like alts can be regenerated without global overwrite when that setting is on.
        if (issue === 'filename' && ALTPOST.ignore_filename_alt) { return false; }
        return true;
    }

    function openOverwriteModal(issue) {
        var $modal = $('#altpost-overwrite-modal');
        if (!$modal.length) { return; }
        pendingOverwriteIssue = issue || '';
        overwriteModalLastFocus = document.activeElement;
        var label = healthIssueLabel(issue);
        var bodyTpl = (ALTPOST.i18n && ALTPOST.i18n.overwrite_body) ||
            'These images already have alt text (%s). To regenerate and update them in Batch Runner, enable “Replace existing alt text when present” in Settings.';
        $('#altpost-overwrite-title').text((ALTPOST.i18n && ALTPOST.i18n.overwrite_title) || 'Overwrite existing alt text?');
        $('#altpost-overwrite-message').text(bodyTpl.replace('%s', label));
        $('#altpost-overwrite-enable')
            .prop('disabled', false)
            .text((ALTPOST.i18n && ALTPOST.i18n.overwrite_enable) || 'Enable overwrite & continue');
        if (ALTPOST.settings_url) {
            $('#altpost-overwrite-settings-link').attr('href', ALTPOST.settings_url);
        }
        $modal.attr('aria-hidden', 'false').addClass('is-open');
        setTimeout(function () {
            $('#altpost-overwrite-enable').trigger('focus');
        }, 50);
    }

    function closeOverwriteModal(opts) {
        opts = opts || {};
        var $modal = $('#altpost-overwrite-modal');
        if (!$modal.length) { return; }
        var pending = pendingOverwriteIssue;
        $modal.attr('aria-hidden', 'true').removeClass('is-open');
        pendingOverwriteIssue = '';
        // If user cancelled before enabling, drop the temporary selection highlight
        // unless a health filter is already active on the queue.
        if (!opts.continuing) {
            if (pending && !ALTPOST.health_issue) {
                selectHealthIssue('');
            } else if (ALTPOST.health_issue) {
                selectHealthIssue(ALTPOST.health_issue);
            }
        }
        if (overwriteModalLastFocus && typeof overwriteModalLastFocus.focus === 'function') {
            overwriteModalLastFocus.focus();
        }
        overwriteModalLastFocus = null;
    }

    function applyHealthIssueFilter(issue, opts) {
        opts = opts || {};
        if (!issue || !$('#altpost-queue-body').length) { return; }
        selectHealthIssue(issue);
        // Drop a prior oneshot before the modal check so switching between
        // overwrite-required filters re-prompts instead of loading without overwrite.
        if (oneshotArmed && !ALTPOST.overwrite_setting && !oneshotAwaitingQueue) {
            if (!issueNeedsOverwrite(issue) || (ALTPOST.health_issue && ALTPOST.health_issue !== issue)) {
                resetOneshotOverwriteFlag({ clearServer: true });
            }
        }
        if (issueNeedsOverwrite(issue) && !ALTPOST.overwrite) {
            openOverwriteModal(issue);
            return;
        }
        ALTPOST.health_issue = issue;
        setHealthFilterStatus(healthFilterMessage('loading'), false, true);
        if (opts.scroll !== false) {
            focusBatchRunner();
        }
        loadQueue(1, true);
    }

    function focusBatchRunner() {
        var $panel = $('#altpost-batch-panel');
        if (!$panel.length) {
            $panel = $('#altpost-queue-body').closest('.altpost-panel');
        }
        if (!$panel.length) { return; }
        var top = $panel.offset().top - 40;
        $('html, body').animate({ scrollTop: top }, 350, function () {
            if (!$panel.attr('tabindex')) {
                $panel.attr('tabindex', '-1');
            }
            $panel.trigger('focus');
        });
    }

    function setQueueLoadingState(msg) {
        var $body = $('#altpost-queue-body');
        if (!$body.length) { return; }
        var text = msg || (ALTPOST.i18n.queue_loading || 'Loading queue…');
        $body.html(
            '<tr class="altpost-empty-row altpost-queue-loading"><td colspan="5">' +
            '<span class="spinner is-active" aria-hidden="true"></span> ' +
            '<span>' + escapeHtml(text) + '</span>' +
            '</td></tr>'
        );
        $('#altpost-queue-scroll, .altpost-queue-scroll').addClass('is-loading');
    }

    function clearQueueLoadingState() {
        $('.altpost-queue-scroll').removeClass('is-loading');
    }

    function renderQueuePager() {
        var $pager = $('#altpost-queue-pager');
        if (!$pager.length) { return; }
        if (queueMeta.pages <= 1) {
            $pager.text(queueMeta.total ? ('Showing page 1 of 1 · ' + queueMeta.total + ' images') : '');
            return;
        }
        $pager.html(
            '<button type="button" class="button button-small" id="altpost-queue-prev"' + (queuePage <= 1 ? ' disabled' : '') + '>&larr;</button> ' +
            'Page ' + queuePage + ' / ' + queueMeta.pages + ' · ' + queueMeta.total + ' images ' +
            '<button type="button" class="button button-small" id="altpost-queue-next"' + (queuePage >= queueMeta.pages ? ' disabled' : '') + '>&rarr;</button>'
        );
    }

    function seedDefaultSelection(defaultIds) {
        if (queueSeeded) { return; }
        (defaultIds || []).forEach(function (id) {
            id = parseInt(id, 10);
            if (id) { selectedIds[id] = true; }
        });
        queueSeeded = true;
    }

    function loadQueue(page, resetSelection) {
        if (!$('#altpost-queue-body').length) { return; }
        page = page || 1;
        if (resetSelection) {
            selectedIds = {};
            queueSeeded = false;
        }
        var loadingMsg = ALTPOST.health_issue
            ? healthFilterMessage('loading')
            : (ALTPOST.i18n.queue_loading || 'Loading queue…');
        setQueueLoadingState(loadingMsg);
        if (ALTPOST.health_issue) {
            setHealthFilterStatus(loadingMsg, false, true);
        } else {
            setHealthFilterStatus('', false, false);
        }
        var seq = ++queueLoadSeq;
        $.post(ALTPOST.ajax, {
            action: 'altpost_queue_preview',
            nonce: ALTPOST.nonce,
            page: page,
            per_page: 20,
            sort: $('#altpost-queue-sort').val() || 'newest',
            health_issue: ALTPOST.health_issue || ''
        }).done(function (resp) {
            if (seq !== queueLoadSeq) {
                return;
            }
            clearQueueLoadingState();
            if (!resp || !resp.success || !resp.data) {
                $('#altpost-queue-body').html('<tr class="altpost-empty-row"><td colspan="5">' + escapeHtml(ALTPOST.i18n.failed || 'Failed') + '</td></tr>');
                if (ALTPOST.health_issue) {
                    setHealthFilterStatus(ALTPOST.i18n.failed || 'Failed', true, false);
                }
                return;
            }
            var d = resp.data;
            queuePage = d.page || 1;
            queueMeta = {
                total: d.total || 0,
                pages: d.pages || 1,
                credits_remaining: typeof d.credits_remaining === 'number' ? d.credits_remaining : -1,
                default_select_count: d.default_select_count || 0
            };
            if (ALTPOST.quota && queueMeta.credits_remaining >= 0) {
                ALTPOST.quota.remaining = queueMeta.credits_remaining;
            }
            if (resetSelection || !queueSeeded) {
                seedDefaultSelection(d.default_ids || []);
            }
            syncOneshotScopeAfterQueueLoad();
            // Programmatic reseeds must not silently keep overwrite for a new set.
            invalidateOneshotIfSelectionChanged();
            renderQueueRows(d.items || []);
            renderQueuePager();
            updateQueueHint();
            if (ALTPOST.health_issue) {
                if (!queueMeta.total) {
                    setHealthFilterStatus(healthFilterMessage('empty'), true, false);
                } else {
                    setHealthFilterStatus(healthFilterMessage('ready', queueMeta.total), false, false);
                }
            }
        }).fail(function () {
            if (seq !== queueLoadSeq) {
                return;
            }
            clearQueueLoadingState();
            if (oneshotAwaitingQueue) {
                // Queue never seeded — drop oneshot so Start cannot race a stale server flag.
                resetOneshotOverwriteFlag({ clearServer: true });
            }
            $('#altpost-queue-body').html('<tr class="altpost-empty-row"><td colspan="5">' + escapeHtml(ALTPOST.i18n.network_error || 'Failed') + '</td></tr>');
            if (ALTPOST.health_issue) {
                setHealthFilterStatus(ALTPOST.i18n.network_error || 'Failed', true, false);
            }
        });
    }

    $(document).on('change', '.altpost-queue-check', function () {
        var id = parseInt($(this).val(), 10);
        if (!id) { return; }
        if ($(this).is(':checked')) {
            selectedIds[id] = true;
        } else {
            delete selectedIds[id];
        }
        invalidateOneshotIfSelectionChanged();
        updateQueueHint();
    });

    $('#altpost-queue-select-page').on('click', function (e) {
        e.preventDefault();
        $('#altpost-queue-body .altpost-queue-check').each(function () {
            var id = parseInt($(this).val(), 10);
            if (id) {
                selectedIds[id] = true;
                $(this).prop('checked', true);
            }
        });
        invalidateOneshotIfSelectionChanged();
        updateQueueHint();
    });

    $('#altpost-queue-clear-page').on('click', function (e) {
        e.preventDefault();
        $('#altpost-queue-body .altpost-queue-check').each(function () {
            var id = parseInt($(this).val(), 10);
            if (id) {
                delete selectedIds[id];
                $(this).prop('checked', false);
            }
        });
        invalidateOneshotIfSelectionChanged();
        updateQueueHint();
    });

    $('#altpost-queue-clear-all').on('click', function (e) {
        e.preventDefault();
        selectedIds = {};
        invalidateOneshotIfSelectionChanged();
        queueSeeded = true;
        $('#altpost-queue-body .altpost-queue-check').prop('checked', false);
        updateQueueHint();
    });

    $('#altpost-queue-refresh').on('click', function (e) {
        e.preventDefault();
        loadQueue(1, true);
    });

    $('#altpost-queue-sort').on('change', function () {
        loadQueue(1, true);
    });

    $(document).on('click', '#altpost-queue-prev', function (e) {
        e.preventDefault();
        if (queuePage > 1) { loadQueue(queuePage - 1, false); }
    });

    $(document).on('click', '#altpost-queue-next', function (e) {
        e.preventDefault();
        if (queuePage < queueMeta.pages) { loadQueue(queuePage + 1, false); }
    });

    // Initial load on Dashboard (gate overwrite-required deep links).
    if ($('#altpost-queue-body').length) {
        var deepHealthIssue = ALTPOST.health_issue || '';
        if (deepHealthIssue && issueNeedsOverwrite(deepHealthIssue) && !ALTPOST.overwrite) {
            ALTPOST.health_issue = '';
            loadQueue(1, true);
            selectHealthIssue(deepHealthIssue);
            openOverwriteModal(deepHealthIssue);
        } else {
            if (deepHealthIssue) {
                selectHealthIssue(deepHealthIssue);
            }
            loadQueue(1, true);
        }
    }

    /* ------------------------------------------------------------
     * Batch runner
     * ------------------------------------------------------------ */

    // Network retry counter — reset after every successful tick.
    var stepRetries = 0;

    function step() {
        if (stopped) {
            running = false;
            setStatus($('#altpost-run-status'), ALTPOST.i18n.stopped);
            updateQueueHint();
            return;
        }

        if (paused) {
            running = false;
            setStatus($('#altpost-run-status'), ALTPOST.i18n.paused);
            updateQueueHint();
            return;
        }

        var size = parseInt($('#altpost-batch-size').val(), 10) || 3;
        if (size < 1)  { size = 1; }
        if (size > 25) { size = 25; }

        setStatus($('#altpost-run-status'), ALTPOST.i18n.running);

        var payload = {
            action: 'altpost_run_batch',
            nonce:  ALTPOST.nonce,
            size:   size,
            sort:   $('#altpost-queue-sort').val() || 'newest',
            fresh:  freshRun ? 1 : 0
        };
        // Keep sending the selection until a non-locked tick accepts the queue,
        // including network retries that intentionally drop fresh=1.
        if (pendingIds && pendingIds.length) {
            payload.ids = JSON.stringify(pendingIds);
        }

        $.ajax({
            url:     ALTPOST.ajax,
            method:  'POST',
            // Generous client-side budget — the server caps each tick at ~20s,
            // but slow networks / OpenAI tail latencies need headroom.
            timeout: 90000,
            data: payload
        }).done(function (resp) {
            if (!resp || !resp.success) {
                running = false;
                // Keep oneshot client flag so Start can re-arm and finish the same overwrite run.
                var msg = (resp && resp.data && resp.data.message) ? resp.data.message : ALTPOST.i18n.failed;
                setStatus($('#altpost-run-status'), msg, 'is-error');
                updateQueueHint();
                return;
            }

            var d = resp.data;

            // Lock means the queue was not accepted yet — keep fresh + ids.
            // Still clear the network-retry budget: the server did respond.
            if (d.locked) {
                stepRetries = 0;
                setTimeout(step, 700);
                return;
            }

            // Queue accepted / tick ran. Later ticks must not rebuild.
            freshRun = false;
            pendingIds = null;
            stepRetries = 0;

            if (d.paused) {
                running = false;
                applyTotals(d.totals);
                setStatus($('#altpost-run-status'), ALTPOST.i18n.paused);
                updateQueueHint();
                return;
            }

            // Append the freshly-processed rows to the top of the feed,
            // and push a short log line per item under the Run Now button.
            if (d.tick_results && d.tick_results.length) {
                prependResults(d.tick_results);
                d.tick_results.forEach(function (r) {
                    pushRunLog(r);
                    var id = parseInt(r.id, 10);
                    if (!id) { return; }
                    var st = r.status || '';
                    if (st && st !== 'failed' && st !== 'incomplete' && !r.quota_hit && r.code !== 'quota_exceeded') {
                        runCompletedIds[id] = true;
                    }
                });
            }

            // Drive the bar from this run's progress, not the library-wide %.
            $('#altpost-bar').css('width', (d.run_progress || 0) + '%');

            applyTotals(d.totals);
            applyStats(d.stats);
            applyQuota(d.quota);

            if (d.quota_reached) {
                running = false;
                // Drop images already completed this run so Start resumes only
                // the remaining selection (and oneshot scope stays aligned).
                Object.keys(runCompletedIds).forEach(function (id) {
                    id = parseInt(id, 10);
                    if (!id) { return; }
                    delete selectedIds[id];
                    $('#altpost-queue-body .altpost-queue-check[value="' + id + '"]').prop('checked', false);
                });
                if (oneshotArmed && !ALTPOST.overwrite_setting) {
                    if (selectedCount() < 1) {
                        resetOneshotOverwriteFlag({ clearServer: true });
                    } else {
                        bindOneshotOverwriteScope();
                    }
                }
                setStatus($('#altpost-run-status'), ALTPOST.i18n.quota_reached, 'is-error');
                updateQueueHint();
                loadQueue(1, false);
                return;
            }

            if (d.done || (d.remaining || 0) <= 0) {
                running = false;
                resetOneshotOverwriteFlag();
                setStatus($('#altpost-run-status'), ALTPOST.i18n.done, 'is-ok');
                updateQueueHint();
                loadQueue(1, true);
                showBatchWinModal();
                return;
            }

            // Tiny gap keeps the browser responsive.
            setTimeout(step, 200);
        }).fail(function (xhr, textStatus) {
            // A single network blip shouldn't kill a long run. Retry up to 3x.
            // If the first fresh request may already have built the queue,
            // retry without fresh=1 (but still with pendingIds) so we continue
            // instead of rebuilding and re-spending credits.
            if (freshRun) {
                freshRun = false;
            }
            stepRetries++;
            if (stepRetries <= 3 && textStatus !== 'abort' && !stopped) {
                setStatus($('#altpost-run-status'), 'Retrying (' + stepRetries + '/3)…');
                setTimeout(step, 1500 * stepRetries);
                return;
            }
            running = false;
            stepRetries = 0;
            pendingIds = null;
            // Keep oneshot client flag so Start can re-arm after a transient failure.
            setStatus($('#altpost-run-status'), ALTPOST.i18n.failed, 'is-error');
            updateQueueHint();
        });
    }

    $('#altpost-start').on('click', function (e) {
        e.preventDefault();
        if (running) { return; }
        var canRun = !!(ALTPOST.can_generate || ALTPOST.registered || ALTPOST.licensed || ALTPOST.dev_mode);
        if (!canRun) {
            setStatus($('#altpost-run-status'), ALTPOST.i18n.registration_required, 'is-error');
            if (ALTPOST.setup_url) {
                window.setTimeout(function () {
                    if (window.confirm(ALTPOST.i18n.open_setup + '?')) {
                        window.location.href = ALTPOST.setup_url;
                    }
                }, 50);
            }
            return;
        }
        if (selectedCount() < 1) {
            setStatus($('#altpost-run-status'), ALTPOST.i18n.select_images || 'Select at least one image to run.', 'is-error');
            return;
        }

        function beginFreshRun() {
            running     = true;
            paused      = false;
            stopped     = false;
            stepRetries = 0;
            runCompletedIds = {};
            // Reset the visible progress bar and counter for the new run. The
            // server also resets these when a fresh queue is built.
            $('#altpost-bar').css('width', '0%');
            $('#altpost-run-counter').text('0 / 0');
            $('#altpost-run-breakdown').text('');
            $('#altpost-run-log').empty();
            // Mark this as a brand-new run so the first AJAX tick clears any
            // stale queue server-side and rebuilds with the selected IDs.
            freshRun = true;
            pendingIds = selectedIdList();
            batchScoreBefore = parseInt($('#altpost-health-panel').attr('data-score'), 10);
            if (isNaN(batchScoreBefore)) {
                batchScoreBefore = -1;
            }
            updateQueueHint();
            step();
        }

        function proceedStart() {
            // Re-arm only when oneshot is still scoped to this exact selection.
            if (oneshotOverwriteActiveForSelection()) {
                running = true;
                setStatus($('#altpost-run-status'), (ALTPOST.i18n && ALTPOST.i18n.overwrite_enabling) || 'Enabling overwrite…');
                $.post(ALTPOST.ajax, {
                    action: 'altpost_enable_overwrite',
                    nonce: ALTPOST.nonce
                }).done(function (resp) {
                    if (!resp || !resp.success) {
                        var fail = (resp && resp.data && resp.data.message)
                            ? resp.data.message
                            : ((ALTPOST.i18n && ALTPOST.i18n.overwrite_failed) || 'Could not enable overwrite. Try Settings.');
                        resetOneshotOverwriteFlag({ clearServer: true }).always(function () {
                            running = false;
                            setStatus($('#altpost-run-status'), fail, 'is-error');
                        });
                        return;
                    }
                    beginFreshRun();
                }).fail(function () {
                    resetOneshotOverwriteFlag({ clearServer: true }).always(function () {
                        running = false;
                        setStatus(
                            $('#altpost-run-status'),
                            (ALTPOST.i18n && ALTPOST.i18n.overwrite_failed) || 'Could not enable overwrite. Try Settings.',
                            'is-error'
                        );
                    });
                });
                return;
            }
            // Stale oneshot (different selection or still waiting on queue) — clear
            // server flag before a missing-only run so it cannot leak.
            if (oneshotArmed && !ALTPOST.overwrite_setting) {
                running = true;
                resetOneshotOverwriteFlag({ clearServer: true }).always(function () {
                    beginFreshRun();
                });
                return;
            }
            beginFreshRun();
        }

        // Selection-change clears are async — wait so Start cannot consume a
        // leftover server oneshot against a new selection. Only proceed after
        // a successful clear; a failed clear must retry, not start the batch.
        function waitForOneshotClearThenStart() {
            running = true;
            setStatus($('#altpost-run-status'), 'Preparing…');
            var clearWait = oneshotClearPromise;
            if (!clearWait && oneshotServerNeedsClear && !ALTPOST.overwrite_setting) {
                clearWait = resetOneshotOverwriteFlag({ clearServer: true });
            }
            if (!clearWait) {
                running = false;
                proceedStart();
                return;
            }
            clearWait.done(function () {
                oneshotServerNeedsClear = false;
                running = false;
                if (selectedCount() < 1) {
                    setStatus($('#altpost-run-status'), ALTPOST.i18n.select_images || 'Select at least one image to run.', 'is-error');
                    return;
                }
                proceedStart();
            }).fail(function () {
                running = false;
                oneshotServerNeedsClear = true;
                setStatus(
                    $('#altpost-run-status'),
                    (ALTPOST.i18n && ALTPOST.i18n.overwrite_failed) || 'Could not reset overwrite. Click Start again.',
                    'is-error'
                );
            });
        }

        if (oneshotClearPromise || (oneshotServerNeedsClear && !ALTPOST.overwrite_setting)) {
            waitForOneshotClearThenStart();
            return;
        }
        proceedStart();
    });

    $('#altpost-pause').on('click', function (e) {
        e.preventDefault();
        paused = true;
        $.post(ALTPOST.ajax, { action: 'altpost_pause', nonce: ALTPOST.nonce });
    });

    $('#altpost-stop').on('click', function (e) {
        e.preventDefault();
        stopped     = true;
        paused      = false;
        running     = false;
        stepRetries = 0;
        freshRun    = false;
        pendingIds  = null;
        $.post(ALTPOST.ajax, { action: 'altpost_stop', nonce: ALTPOST.nonce }, function () {
            resetOneshotOverwriteFlag();
            $('#altpost-bar').css('width', '0%');
            $('#altpost-run-counter').text('0 / 0');
            $('#altpost-run-breakdown').text('');
            setStatus($('#altpost-run-status'), ALTPOST.i18n.stopped);
            updateQueueHint();
        });
    });

    /* ------------------------------------------------------------
     * Per-row actions
     * ------------------------------------------------------------ */

    $(document).on('click', '.altpost-rerun', function (e) {
        e.preventDefault();
        var id = $(this).data('id');
        var $btn = $(this).prop('disabled', true);
        $.post(ALTPOST.ajax, { action: 'altpost_rerun_single', nonce: ALTPOST.nonce, id: id }, function (resp) {
            $btn.prop('disabled', false);
            if (resp && resp.success && resp.data) {
                var $cell = $('tr[data-id="' + id + '"] .altpost-alt');
                // Suppress the debounced autosave that contenteditable changes would trigger.
                $cell.data('altpost-skip-save', true);
                $cell.text(resp.data.alt || '').addClass('altpost-saved');
                setTimeout(function () {
                    $cell.removeClass('altpost-saved');
                    $cell.removeData('altpost-skip-save');
                }, 900);
            }
            // Counters only — re-rendering would wipe the row with stale data.
            refreshStatsOnly();
        });
    });

    $(document).on('click', '.altpost-rollback', function (e) {
        e.preventDefault();
        if (!confirm(ALTPOST.i18n.confirmRb)) { return; }
        var id = $(this).data('id');
        var lang = $(this).data('lang') || '';
        var $btn = $(this).prop('disabled', true);
        $.post(ALTPOST.ajax, { action: 'altpost_rollback_single', nonce: ALTPOST.nonce, id: id, lang: lang }, function (resp) {
            $btn.prop('disabled', false);
            if (resp && resp.success) {
                var $row = lang
                    ? $('tr[data-id="' + id + '"][data-lang="' + lang + '"]')
                    : $('tr[data-id="' + id + '"]').first();
                var $cell = $row.find('.altpost-alt');
                $cell.data('altpost-skip-save', true);
                $cell.text(resp.data.alt || '').addClass('altpost-saved');
                setTimeout(function () {
                    $cell.removeClass('altpost-saved');
                    $cell.removeData('altpost-skip-save');
                }, 900);
                refreshStatsOnly();
            }
        });
    });

    /* ------------------------------------------------------------
     * Inline editable alt text (debounced autosave)
     * ------------------------------------------------------------ */

    var saveTimer;
    $(document).on('input', '.altpost-alt', function () {
        var $cell = $(this);
        // Skip autosave if this input event came from a programmatic update
        // (Re-run / Rollback) rather than a real user keystroke.
        if ($cell.data('altpost-skip-save')) {
            return;
        }
        var $row = $cell.closest('tr');
        var id   = $row.data('id');
        var lang = $row.data('lang') || '';
        var val  = $cell.text().trim();
        clearTimeout(saveTimer);
        saveTimer = setTimeout(function () {
            $.post(ALTPOST.ajax, {
                action: 'altpost_save_alt',
                nonce:  ALTPOST.nonce,
                id:     id,
                lang:   lang,
                alt:    val
            }).done(function (resp) {
                if (resp && resp.success) {
                    $cell.addClass('altpost-saved');
                    setTimeout(function () { $cell.removeClass('altpost-saved'); }, 900);
                } else {
                    $cell.addClass('altpost-save-error');
                    setTimeout(function () { $cell.removeClass('altpost-save-error'); }, 1500);
                }
            }).fail(function () {
                $cell.addClass('altpost-save-error');
                setTimeout(function () { $cell.removeClass('altpost-save-error'); }, 1500);
            });
        }, 500);
    });

    /* ------------------------------------------------------------
     * Background processing
     * ------------------------------------------------------------ */

    var bgPolling = false;

    function showBgPanel(s) {
        var $panel = $('#altpost-bg-panel');
        if (!s || !s.active) {
            $panel.hide();
            bgPolling = false;
            return;
        }

        $panel.show();

        var pct = s.total > 0 ? Math.round((s.processed / s.total) * 100) : 0;
        $('#altpost-bg-bar').css('width', pct + '%');
        $('#altpost-bg-counter').text((s.processed || 0).toLocaleString() + ' / ' + (s.total || 0).toLocaleString());

        var parts = [];
        if (s.succeeded) { parts.push(s.succeeded.toLocaleString() + ' updated'); }
        if (s.failed)    { parts.push(s.failed.toLocaleString() + ' failed'); }
        $('#altpost-bg-breakdown').text(parts.length ? '(' + parts.join(', ') + ')' : '');

        var method = s.method === 'action_scheduler' ? 'Action Scheduler' : 'WP-Cron';
        $('#altpost-bg-status-text').text('Active via ' + method).css('color', '#00a32a');
    }

    function pollBgStatus() {
        if (!bgPolling) { return; }
        $.post(ALTPOST.ajax, { action: 'altpost_bg_status', nonce: ALTPOST.nonce }, function (resp) {
            if (resp && resp.success) {
                var s = resp.data;
                showBgPanel(s);

                if (s.active) {
                    setTimeout(pollBgStatus, 5000);
                } else {
                    bgPolling = false;
                    if (s.finish_reason === 'done') {
                        $('#altpost-bg-status-text').text('Completed').css('color', '#00a32a');
                    } else if (s.finish_reason === 'quota_reached') {
                        $('#altpost-bg-status-text').text('Stopped — quota reached').css('color', '#d63638');
                    } else {
                        $('#altpost-bg-status-text').text('Stopped').css('color', '#646970');
                    }
                    // Refresh stats to show new counts.
                    hydrateFromServer();
                }
            }
        });
    }

    $('#altpost-start-bg').on('click', function (e) {
        e.preventDefault();
        var $btn = $(this).prop('disabled', true);

        $.post(ALTPOST.ajax, { action: 'altpost_start_background', nonce: ALTPOST.nonce }, function (resp) {
            $btn.prop('disabled', false);
            if (resp && resp.success) {
                bgPolling = true;
                showBgPanel(resp.data);
                pollBgStatus();
            } else {
                var msg = (resp && resp.data && resp.data.message) ? resp.data.message : 'Failed to start';
                alert(msg);
            }
        });
    });

    $('#altpost-stop-bg').on('click', function (e) {
        e.preventDefault();
        bgPolling = false;
        $.post(ALTPOST.ajax, { action: 'altpost_stop_background', nonce: ALTPOST.nonce }, function () {
            $('#altpost-bg-status-text').text('Cancelled').css('color', '#646970');
            setTimeout(function () { $('#altpost-bg-panel').fadeOut(); }, 2000);
        });
    });

    /* ------------------------------------------------------------
     * License activation
     * ------------------------------------------------------------ */

    $('#altpost-activate').on('click', function (e) {
        e.preventDefault();
        var key     = $('#altpost-license-key').val();
        var $status = $('#altpost-license-status');
        var $btn    = $(this).prop('disabled', true);

        setStatus($status, ALTPOST.i18n.checking);

        $.post(ALTPOST.ajax, {
            action: 'altpost_activate_license',
            nonce:  ALTPOST.nonce,
            key:    key
        }, function (resp) {
            $btn.prop('disabled', false);
            var msg = (resp && resp.data && resp.data.message) ? resp.data.message : '';
            if (resp && resp.success) {
                setStatus($status, '✓ ' + msg, 'is-ok');
                setTimeout(function () { location.reload(); }, 900);
            } else {
                setStatus($status, '✗ ' + msg, 'is-error');
            }
        });
    });

    $('#altpost-deactivate').on('click', function (e) {
        e.preventDefault();
        var $status = $('#altpost-license-status');
        var $btn    = $(this).prop('disabled', true);

        $.post(ALTPOST.ajax, {
            action: 'altpost_deactivate_license',
            nonce:  ALTPOST.nonce
        }, function (resp) {
            $btn.prop('disabled', false);
            if (resp && resp.success) {
                setStatus($status, resp.data.message || '', 'is-ok');
                setTimeout(function () { location.reload(); }, 700);
            }
        });
    });

    /* Hub-hosted Paddle checkout (runs on a63.ai — no per-site domain approval) */
    function altpostActiveBillingInterval() {
        try {
            var saved = localStorage.getItem('altpost_billing');
            if (saved === 'yearly' || saved === 'monthly') return saved;
        } catch (e) {}
        return 'monthly';
    }

    function altpostPricingUrl(plan, interval) {
        var url = (ALTPOST && ALTPOST.pricing_url) ? ALTPOST.pricing_url : '';
        if (!url) {
            return '#';
        }
        if (plan) {
            url += (url.indexOf('?') >= 0 ? '&' : '?') + 'plan=' + encodeURIComponent(plan);
            if (interval) {
                url += '&interval=' + encodeURIComponent(interval);
            }
        }
        return url;
    }

    function altpostHostedCheckoutUrl(plan, interval) {
        var base = (ALTPOST && ALTPOST.paddle && ALTPOST.paddle.checkoutApi) ? ALTPOST.paddle.checkoutApi : '';
        if (!base || !plan) {
            return altpostPricingUrl(plan, interval);
        }
        var params = [
            'plan=' + encodeURIComponent(plan),
            'period=' + encodeURIComponent(interval || 'monthly'),
            'site_url=' + encodeURIComponent((ALTPOST.paddle.siteUrl) || window.location.origin),
            'return_url=' + encodeURIComponent((ALTPOST.paddle.successUrl) || (ALTPOST.license_url || ''))
        ];
        return base + (base.indexOf('?') >= 0 ? '&' : '?') + params.join('&');
    }

    function altpostOpenHostedCheckout($el) {
        var interval = altpostActiveBillingInterval();
        var plan = $el.data('plan') || '';
        var url = altpostHostedCheckoutUrl(plan, interval);

        if (!url || url === '#') {
            window.location.href = altpostPricingUrl(plan, interval);
            return;
        }

        var win = window.open(url, '_blank', 'noopener,noreferrer');
        if (!win) {
            window.location.href = url;
        }
    }

    $(document).on('click', '.altpost-paddle-checkout, .altpost-upgrade-paddle', function (e) {
        e.preventDefault();
        altpostOpenHostedCheckout($(this));
    });

    /* Settings: quality tier description swap */
    $('#altpost-model-select').on('change', function () {
        var desc = $(this).find('option:selected').attr('data-desc') || '';
        $('#altpost-model-desc').text(desc);
    });

    /* Settings: fallback image picker */
    (function () {
        var frame;
        $('#altpost-pick-fallback').on('click', function (e) {
            e.preventDefault();
            if (typeof wp === 'undefined' || !wp.media) { return; }
            if (frame) { frame.open(); return; }
            frame = wp.media({
                title: (ALTPOST.i18n && ALTPOST.i18n.choose_fallback) || 'Choose fallback image',
                button: { text: (ALTPOST.i18n && ALTPOST.i18n.use_fallback) || 'Use this image' },
                library: { type: 'image' },
                multiple: false
            });
            frame.on('select', function () {
                var att = frame.state().get('selection').first().toJSON();
                var thumb = (att.sizes && att.sizes.thumbnail && att.sizes.thumbnail.url) ? att.sizes.thumbnail.url : att.url;
                $('#altpost-fallback-id').val(att.id);
                $('#altpost-fallback-preview').html('<img src="' + thumb + '" style="max-width:120px;height:auto;border:1px solid #e1e4e8;border-radius:4px;" />');
            });
            frame.open();
        });
        $('#altpost-clear-fallback').on('click', function (e) {
            e.preventDefault();
            $('#altpost-fallback-id').val('0');
            $('#altpost-fallback-preview').html('<em>' + ((ALTPOST.i18n && ALTPOST.i18n.no_fallback) || 'No fallback image set') + '</em>');
            $(this).hide();
        });
    })();

    /* Pricing / Upgrade page: monthly / yearly toggle */
    (function () {
        var billingToggle = document.getElementById('altpost-billing-toggle')
            || document.getElementById('altpost-upgrade-billing-toggle');
        var currencyToggle = document.getElementById('altpost-currency-toggle');
        if (!billingToggle && !currencyToggle) { return; }

        var btns = currencyToggle ? currencyToggle.querySelectorAll('.altpost-cur-btn') : [];
        var billingBtns = billingToggle ? billingToggle.querySelectorAll('.altpost-billing-btn') : [];
        var curCode = 'eur';
        var billing = 'monthly';

        function detectBilling() {
            try {
                var saved = localStorage.getItem('altpost_billing');
                if (saved && /^(monthly|yearly)$/.test(saved)) { return saved; }
            } catch (e) {}
            return 'monthly';
        }

        function applyPrices() {
            Array.prototype.forEach.call(btns, function (b) {
                b.classList.toggle('altpost-cur-active', b.getAttribute('data-cur') === curCode);
            });
            Array.prototype.forEach.call(billingBtns, function (b) {
                b.classList.toggle('altpost-billing-active', b.getAttribute('data-interval') === billing);
            });

            document.querySelectorAll('.altpost-plan-price[data-prices]').forEach(function (el) {
                try {
                    var attr = billing === 'yearly' && el.getAttribute('data-prices-yearly') ? 'data-prices-yearly' : 'data-prices';
                    var p = JSON.parse(el.getAttribute(attr));
                    var v = el.querySelector('.altpost-price-val');
                    var s = el.querySelector('.altpost-price-suffix');
                    if (v && p[curCode]) { v.textContent = p[curCode]; }
                    if (s) { s.textContent = billing === 'yearly' ? ' / yr' : ' / mo'; }
                } catch (e) {}
            });

            document.querySelectorAll('.altpost-plan-period[data-periods]').forEach(function (el) {
                try {
                    var attr = billing === 'yearly' && el.getAttribute('data-periods-yearly') ? 'data-periods-yearly' : 'data-periods';
                    var p = JSON.parse(el.getAttribute(attr));
                    if (p[curCode]) { el.textContent = p[curCode]; }
                } catch (e) {}
            });

            // Org Upgrade page: explicit monthly/yearly spans.
            document.querySelectorAll('.altpost-upgrade-pricing').forEach(function (grid) {
                grid.setAttribute('data-billing', billing);
            });
            document.querySelectorAll('.altpost-price-monthly').forEach(function (el) {
                if (billing === 'monthly') { el.removeAttribute('hidden'); }
                else { el.setAttribute('hidden', 'hidden'); }
            });
            document.querySelectorAll('.altpost-price-yearly').forEach(function (el) {
                if (billing === 'yearly') { el.removeAttribute('hidden'); }
                else { el.setAttribute('hidden', 'hidden'); }
            });

            try {
                localStorage.setItem('altpost_currency', curCode);
                localStorage.setItem('altpost_billing', billing);
            } catch (e) {}
        }

        Array.prototype.forEach.call(btns, function (b) {
            b.addEventListener('click', function () { curCode = this.getAttribute('data-cur'); applyPrices(); });
        });
        Array.prototype.forEach.call(billingBtns, function (b) {
            b.addEventListener('click', function () { billing = this.getAttribute('data-interval'); applyPrices(); });
        });

        billing = detectBilling();
        applyPrices();
    })();

    /* Initial stats load on dashboard */
    if ($('#altpost-results').length) {
        hydrateFromServer();

        // Check if there's an active background run and resume polling.
        $.post(ALTPOST.ajax, { action: 'altpost_bg_status', nonce: ALTPOST.nonce }, function (resp) {
            if (resp && resp.success && resp.data && resp.data.active) {
                bgPolling = true;
                showBgPanel(resp.data);
                pollBgStatus();
            }
        });
    }

    /* Alt Text Health Score */
    function applyHealth(data) {
        if (!data || typeof data.score === 'undefined') { return; }
        var score = parseInt(data.score, 10) || 0;
        var dash = 2 * Math.PI * 42;
        var offset = dash * (1 - (score / 100));
        var tone = score >= 80 ? 'good' : (score >= 50 ? 'warn' : 'bad');
        $('#altpost-health-panel').attr('data-score', score);
        $('#altpost-health-score-text').text(String(score));
        $('#altpost-health-ring')
            .attr('stroke-dashoffset', offset)
            .removeClass('tone-good tone-warn tone-bad')
            .addClass('tone-' + tone);
        if (data.issues) {
            Object.keys(data.issues).forEach(function (slug) {
                var c = (data.issues[slug] && data.issues[slug].count) ? data.issues[slug].count : 0;
                $('[data-issue-count="' + slug + '"]').text(String(c));
            });
        }
    }

    $('#altpost-health-refresh').on('click', function () {
        var $btn = $(this).prop('disabled', true);
        $btn.text(ALTPOST.i18n.health_refreshing || 'Scanning…');
        $.post(ALTPOST.ajax, { action: 'altpost_health_refresh', nonce: ALTPOST.nonce })
            .done(function (resp) {
                if (resp && resp.success && resp.data) {
                    applyHealth(resp.data);
                }
            })
            .always(function () {
                $btn.prop('disabled', false).text('Refresh scan');
            });
    });

    $('.altpost-health-issue-link').on('click', function (e) {
        var issue = $(this).data('issue');
        if (!issue || !$('#altpost-queue-body').length) { return; }
        e.preventDefault();
        applyHealthIssueFilter(issue, { scroll: true });
    });

    $(document).on('click', '#altpost-overwrite-modal [data-close="1"]', function (e) {
        e.preventDefault();
        closeOverwriteModal();
    });

    $(document).on('keydown', function (e) {
        if (e.key === 'Escape' && $('#altpost-overwrite-modal').hasClass('is-open')) {
            closeOverwriteModal();
        }
    });

    $('#altpost-overwrite-enable').on('click', function () {
        var $btn = $(this);
        var issue = pendingOverwriteIssue;
        if (!issue) {
            closeOverwriteModal();
            return;
        }
        $btn.prop('disabled', true).text((ALTPOST.i18n && ALTPOST.i18n.overwrite_enabling) || 'Enabling…');
        $.post(ALTPOST.ajax, {
            action: 'altpost_enable_overwrite',
            nonce: ALTPOST.nonce
        }).done(function (resp) {
            if (!resp || !resp.success) {
                var fail = (resp && resp.data && resp.data.message)
                    ? resp.data.message
                    : ((ALTPOST.i18n && ALTPOST.i18n.overwrite_failed) || 'Could not enable overwrite. Try Settings.');
                $('#altpost-overwrite-message').text(fail);
                $btn.prop('disabled', false).text((ALTPOST.i18n && ALTPOST.i18n.overwrite_enable) || 'Enable overwrite & continue');
                return;
            }
            // Arm now so applyHealthIssueFilter skips the modal; bind scope
            // after loadQueue seeds the issue selection.
            armOneshotOverwrite({ awaitQueue: true });
            closeOverwriteModal({ continuing: true });
            applyHealthIssueFilter(issue, { scroll: true });
        }).fail(function () {
            $('#altpost-overwrite-message').text((ALTPOST.i18n && ALTPOST.i18n.overwrite_failed) || 'Could not enable overwrite. Try Settings.');
            $btn.prop('disabled', false).text((ALTPOST.i18n && ALTPOST.i18n.overwrite_enable) || 'Enable overwrite & continue');
        });
    });

    /* Batch history undo */
    $(document).on('click', '.altpost-undo-batch', function () {
        var $btn = $(this);
        var batchId = $btn.data('batch-id');
        if (!batchId) { return; }
        if (!window.confirm(ALTPOST.i18n.undo_confirm || 'Undo this entire batch?')) { return; }
        var $status = $btn.siblings('.altpost-undo-status');
        $btn.prop('disabled', true);
        $status.text(ALTPOST.i18n.undo_working || 'Undoing…');
        $.post(ALTPOST.ajax, {
            action: 'altpost_undo_batch',
            nonce: ALTPOST.nonce,
            batch_id: batchId
        }).done(function (resp) {
            if (resp && resp.success) {
                $status.text(ALTPOST.i18n.undo_done || 'Done');
                $btn.closest('tr').find('.altpost-batch-status').text('reverted');
                $btn.remove();
            } else {
                $status.text((resp && resp.data && resp.data.message) ? resp.data.message : (ALTPOST.i18n.failed || 'Failed'));
                $btn.prop('disabled', false);
            }
        }).fail(function () {
            $status.text(ALTPOST.i18n.failed || 'Failed');
            $btn.prop('disabled', false);
        });
    });

    /* Compliance report export */
    function reportRange() {
        return {
            from: ($('#altpost-report-from').val() || '').trim(),
            to: ($('#altpost-report-to').val() || '').trim(),
            appendix: $('#altpost-report-appendix').is(':checked') ? '1' : '0'
        };
    }

    function setReportStatus(msg) {
        $('#altpost-report-status').text(msg || '');
    }

    $('#altpost-report-csv').on('click', function () {
        var $btn = $(this).prop('disabled', true);
        var range = reportRange();
        setReportStatus(ALTPOST.i18n.exporting || 'Preparing report…');
        $.post(ALTPOST.ajax, {
            action: 'altpost_compliance_csv',
            nonce: ALTPOST.nonce,
            from: range.from,
            to: range.to
        }).done(function (resp) {
            if (!resp || !resp.success || !resp.data || !resp.data.csv) {
                setReportStatus(ALTPOST.i18n.export_failed || 'Could not export the report.');
                return;
            }
            var blob = new Blob([resp.data.csv], { type: 'text/csv;charset=utf-8;' });
            var url = URL.createObjectURL(blob);
            var a = document.createElement('a');
            a.href = url;
            a.download = resp.data.filename || 'altpost-compliance.csv';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
            setReportStatus(ALTPOST.i18n.csv_ready || 'CSV download started.');
        }).fail(function () {
            setReportStatus(ALTPOST.i18n.export_failed || 'Could not export the report.');
        }).always(function () {
            $btn.prop('disabled', false);
        });
    });

    $('#altpost-report-pdf').on('click', function () {
        var range = reportRange();
        var base = ALTPOST.compliance_print_url || (ALTPOST.ajax || '').replace('admin-ajax.php', 'admin-post.php');
        var nonce = ALTPOST.compliance_print_nonce || ALTPOST.nonce;
        var url = base
            + '?action=altpost_compliance_print'
            + '&_wpnonce=' + encodeURIComponent(nonce)
            + '&from=' + encodeURIComponent(range.from)
            + '&to=' + encodeURIComponent(range.to)
            + '&appendix=' + encodeURIComponent(range.appendix);
        window.open(url, '_blank', 'noopener');
        setReportStatus('');
    });

    /* ------------------------------------------------------------
     * Free-tier registration (Dashboard + setup wizard)
     * ------------------------------------------------------------ */
    $('#altpost-register-free').on('click', function () {
        var i18n = (window.ALTPOST && ALTPOST.i18n) ? ALTPOST.i18n : {};
        var $btn = $(this);
        var $status = $('#altpost-register-status');
        var email = ($('#altpost-reg-email').val() || '').trim();
        var name = ($('#altpost-reg-name').val() || '').trim();
        var consent = $('#altpost-reg-consent').is(':checked');

        if (!email) {
            setStatus($status, i18n.email_required || 'Please enter your email address.', 'is-error');
            return;
        }
        if (!ALTPOST.is_org && !consent) {
            setStatus($status, i18n.consent_required || 'Please agree to receive product updates before continuing.', 'is-error');
            return;
        }

        $btn.prop('disabled', true);
        setStatus($status, i18n.registering || 'Registering…', '');

        $.post(ALTPOST.ajax, {
            action: 'altpost_register_free',
            nonce: ALTPOST.nonce,
            email: email,
            name: name,
            consent: consent ? 1 : 0
        }).done(function (resp) {
            if (resp && resp.success) {
                window.location.href = ALTPOST.dashboard_url || window.location.href;
                return;
            }
            var msg = (resp && resp.data && resp.data.message) ? resp.data.message : (i18n.registration_failed || 'Registration failed.');
            setStatus($status, msg, 'is-error');
            $btn.prop('disabled', false);
        }).fail(function () {
            setStatus($status, i18n.registration_failed || 'Registration failed.', 'is-error');
            $btn.prop('disabled', false);
        });
    });
});
