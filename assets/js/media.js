/**
 * AltPost — media modal integration.
 *
 * Loaded only on upload.php, post.php, post-new.php. Provides:
 *   1. Click handler for the "Regenerate with AI" button inside the
 *      attachment details modal.
 *   2. On success, writes the new alt text into the modal's alt input
 *      AND into the underlying Backbone model so WP's own save logic
 *      can't stomp it on close.
 */
(function ($) {
    'use strict';

    if (typeof ALTPOST_MEDIA === 'undefined') {
        return;
    }

    // Delegated click handler — the modal markup is re-rendered on every open.
    $(document).on('click', '.altpost-modal-regen', function (e) {
        e.preventDefault();

        var $btn    = $(this);
        var $status = $btn.siblings('.altpost-modal-regen-status');
        var id      = parseInt($btn.data('id'), 10);

        if (!id || $btn.prop('disabled')) {
            return;
        }

        $btn.prop('disabled', true);
        $status.text(' ' + ALTPOST_MEDIA.i18n.working).css('color', '#646970');

        $.post(ALTPOST_MEDIA.ajax, {
            action: 'altpost_modal_regenerate',
            nonce:  ALTPOST_MEDIA.nonce,
            id:     id
        })
            .done(function (resp) {
                if (resp && resp.success && resp.data && resp.data.alt) {
                    var newAlt = resp.data.alt;

                    // 1. Update the visible alt input inside the modal.
                    var $altInput = $('[data-setting="alt"] input, [data-setting="alt"] textarea').filter(function () {
                        return $(this).closest('.attachment-details, .media-sidebar').length > 0;
                    });
                    $altInput.val(newAlt).trigger('change');

                    // 2. Update the Backbone attachment model so closing the modal
                    //    doesn't revert the value.
                    try {
                        if (window.wp && wp.media && wp.media.attachment) {
                            var model = wp.media.attachment(id);
                            if (model) {
                                model.set('alt', newAlt);
                                // Mark clean so WP doesn't try to resave the old value.
                                if (typeof model.save === 'function') {
                                    model.save({ alt: newAlt }, { patch: true });
                                }
                            }
                        }
                    } catch (err) {
                        // Non-fatal — the input update above is the user-visible fix.
                    }

                    $status.text(' ' + ALTPOST_MEDIA.i18n.done).css('color', '#008a20');
                } else {
                    var msg = (resp && resp.data && resp.data.message) ? resp.data.message : ALTPOST_MEDIA.i18n.failed;
                    $status.text(' ' + msg).css('color', '#d63638');
                }
            })
            .fail(function () {
                $status.text(' ' + ALTPOST_MEDIA.i18n.failed).css('color', '#d63638');
            })
            .always(function () {
                $btn.prop('disabled', false);
                setTimeout(function () { $status.text(''); }, 4000);
            });
    });

    function updateLibraryRow(id, alt, statusSlug, statusLabel) {
        var $row = $('#post-' + id);
        if (!$row.length) {
            return;
        }
        var $cell = $row.find('.column-altpost_alt');
        if ($cell.length) {
            var $badge = $cell.find('.altpost-lib-status');
            if ($badge.length && statusSlug && statusLabel) {
                $badge.attr('class', 'altpost-lib-status altpost-lib-status--' + statusSlug).text(statusLabel);
            }
            var $btn = $cell.find('.altpost-library-generate');
            if ($btn.length) {
                $btn.attr('data-overwrite', '1').text('Regenerate');
            }
        }
        $row.find('.altpost-library-generate').attr('data-overwrite', '1').each(function () {
            var $el = $(this);
            if ($el.is('a')) {
                $el.text(ALTPOST_MEDIA.i18n.regenerate_alt || 'Regenerate alt');
            } else {
                $el.text('Regenerate');
            }
        });
        if (alt) {
            $row.attr('data-altpost-alt', alt);
        }
    }

    $(document).on('click', '.altpost-library-generate', function (e) {
        e.preventDefault();

        var $btn = $(this);
        var id = parseInt($btn.data('id'), 10);
        var overwrite = String($btn.data('overwrite')) === '1';
        var $status = $btn.siblings('.altpost-library-generate-status');
        if (!$status.length) {
            $status = $btn.closest('tr').find('.altpost-library-generate-status').first();
        }

        if (!id || $btn.data('busy')) {
            return;
        }

        $btn.data('busy', 1);
        if ($status.length) {
            $status.text(' ' + ALTPOST_MEDIA.i18n.working).css('color', '#646970');
        }

        $.post(ALTPOST_MEDIA.ajax, {
            action: 'altpost_library_generate',
            nonce: ALTPOST_MEDIA.nonce,
            id: id,
            overwrite: overwrite ? 1 : 0
        })
            .done(function (resp) {
                if (resp && resp.success && resp.data && resp.data.alt) {
                    updateLibraryRow(id, resp.data.alt, resp.data.status, resp.data.label);
                    if ($status.length) {
                        $status.text(' ' + ALTPOST_MEDIA.i18n.done).css('color', '#008a20');
                    }
                } else {
                    var msg = (resp && resp.data && resp.data.message) ? resp.data.message : ALTPOST_MEDIA.i18n.failed;
                    if ($status.length) {
                        $status.text(' ' + msg).css('color', '#d63638');
                    }
                }
            })
            .fail(function () {
                if ($status.length) {
                    $status.text(' ' + ALTPOST_MEDIA.i18n.failed).css('color', '#d63638');
                }
            })
            .always(function () {
                $btn.data('busy', 0);
                setTimeout(function () {
                    if ($status.length) {
                        $status.text('');
                    }
                }, 4000);
            });
    });
})(jQuery);
