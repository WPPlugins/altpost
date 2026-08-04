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
})(jQuery);
