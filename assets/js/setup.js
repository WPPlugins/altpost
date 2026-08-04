/**
 * AltPost — Setup wizard (enqueued; no inline <script>).
 */
jQuery(function ($) {
    'use strict';

    if (!$('.altpost-setup-wrap').length) {
        return;
    }

    var i18n = (window.ALTPOST && ALTPOST.i18n) ? ALTPOST.i18n : {};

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

    $('#altpost-register-free').on('click', function () {
        var $btn = $(this);
        var $status = $('#altpost-register-status');
        var email = ($('#altpost-reg-email').val() || '').trim();
        var name = ($('#altpost-reg-name').val() || '').trim();
        var consent = $('#altpost-reg-consent').is(':checked');

        if (!email) {
            $status.removeClass('is-ok').addClass('is-error').text(i18n.email_required || 'Please enter your email address.');
            return;
        }
        if (!ALTPOST.is_org && !consent) {
            $status.removeClass('is-ok').addClass('is-error').text(i18n.consent_required || 'Please agree to receive product updates before continuing.');
            return;
        }

        $btn.prop('disabled', true);
        $status.removeClass('is-ok is-error').text(i18n.registering || 'Registering…');

        $.post(ALTPOST.ajax, {
            action: 'altpost_register_free',
            nonce: ALTPOST.nonce,
            email: email,
            name: name,
            consent: consent ? 1 : 0
        }).done(function (resp) {
            if (resp && resp.success) {
                window.location.href = ALTPOST.dashboard_url || ALTPOST.setup_url;
                return;
            }
            var msg = (resp && resp.data && resp.data.message) ? resp.data.message : (i18n.registration_failed || 'Registration failed.');
            $status.removeClass('is-ok').addClass('is-error').text(msg);
            $btn.prop('disabled', false);
        }).fail(function () {
            $status.removeClass('is-ok').addClass('is-error').text(i18n.registration_failed || 'Registration failed.');
            $btn.prop('disabled', false);
        });
    });

    $('#altpost-activate').on('click', function () {
        var $status = $('#altpost-license-status');
        var key = ($('#altpost-license-key').val() || '').trim();
        if (!key) {
            $status.removeClass('is-ok').addClass('is-error').text(i18n.license_required || 'Please enter a license key.');
            return;
        }
        $status.removeClass('is-ok is-error').text(i18n.activating || 'Activating…');
        $.post(ALTPOST.ajax, {
            action: 'altpost_activate_license',
            nonce: ALTPOST.nonce,
            key: key
        }).done(function (resp) {
            if (resp && resp.success) {
                window.location.href = ALTPOST.dashboard_url || ALTPOST.setup_url;
                return;
            }
            var msg = (resp && resp.data && resp.data.message) ? resp.data.message : (i18n.activation_failed || 'Activation failed.');
            $status.removeClass('is-ok').addClass('is-error').text(msg);
        });
    });
});
