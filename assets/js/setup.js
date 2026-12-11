/**
 * AltPost — Setup wizard step navigation (enqueued; no inline <script>).
 * Free registration + license activate AJAX live in admin.js (shared handlers).
 */
jQuery(function ($) {
    'use strict';

    if (!$('.altpost-setup-wrap').length) {
        return;
    }

    function gotoStep(n) {
        $('.altpost-setup-pane').hide().removeClass('is-active');
        $('.altpost-setup-pane[data-pane="' + n + '"]').show().addClass('is-active');
        $('.altpost-setup-step').removeClass('is-active is-done');
        $('.altpost-setup-step').each(function () {
            var s = parseInt($(this).data('step'), 10);
            if (s < n) { $(this).addClass('is-done'); }
            if (s === n) { $(this).addClass('is-active'); }
        });
    }

    $('.altpost-setup-next').on('click', function () {
        gotoStep(parseInt($(this).data('next'), 10));
    });
    $('.altpost-setup-prev').on('click', function () {
        gotoStep(parseInt($(this).data('prev'), 10));
    });
});
