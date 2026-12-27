/*
 * Feinwerk kit: the connector installer page. One click only: the button turns into a progress label and ignores
 * further clicks while Matomo downloads and activates the connector (a plain link otherwise starts a second run).
 *
 * Every Feinwerk plugin ships this file, in different versions, and Matomo merges all copies. So one click is one action, whatever the number and versions of the copies:
 * - window.fwciKit: a copy binds only when no equal or newer copy did;
 * - a capture listener notes on the click whether the button was already busy before any copy's handler ran
 *   (fwciWasBusy); the decision uses that, never the attribute an earlier handler of the same click just set (version 1
 *   read it and cancelled the navigation when a second copy had bound);
 * - the first handler marks the click (fwciHandled); later handlers of the same click leave it alone;
 * - the busy state is the element property fwciBusy at once; the attribute, class and label follow after this click's
 *   dispatch, so an older copy that runs later in the same click (version 1, or the first copy without any version
 *   guard) still finds the button free and does not cancel the navigation.
 * Version 3, whichever copy handles the click: the capture listener keeps
 * the button's label (data-fwci-label) and fills the status region ([data-fwci-status], role=status) with the progress
 * label for screen readers; a page restored from the browser's back-forward cache (pageshow, persisted) gets its
 * button back instead of a stuck progress label.
 * Version 4: the page that comes back after a failed click puts the focus on its message (.fwci__error, .fwci__again).
 * The message is there before the page has loaded, and screen readers do not announce such an alert by themselves. It
 * needs nothing in the template, so it helps the page of every plugin, whichever copy runs.
 * Version 5: the focus stays on the copy button of the console command. Matomo copies through a hidden field that it
 * focuses and removes, which leaves the keyboard at the top of the page.
 * Version 6: after the click the address names the page instead of the click, whose key is used up: loading the page again
 * otherwise only asks for another click. Copying the command fills the status region, too.
 * Tested with 1 to 20 copies, mixed with older and newer versions.
 */
(function ($) {
    'use strict';
    var VERSION = 6;
    if ((window.fwciKit || 0) >= VERSION) {
        return;
    }
    window.fwciKit = VERSION;

    function runOf(target) {
        return target && target.closest ? target.closest('.fwci__run') : null;
    }

    function busy(run) {
        return run.fwciBusy === true || run.getAttribute('aria-disabled') === 'true';
    }

    document.addEventListener('click', function (ev) {
        var run = runOf(ev.target);
        if (!run) {
            return;
        }
        if (typeof ev.fwciWasBusy !== 'boolean') {
            ev.fwciWasBusy = busy(run);
        }
        // version 3: before any copy's handler changes it, the label for a reset; after them, the status region
        if (!run.hasAttribute('data-fwci-label')) {
            run.setAttribute('data-fwci-label', String($(run).text()).trim());
        }
        window.setTimeout(function () {
            if (busy(run)) {
                $(run).closest('.fwci').find('[data-fwci-status]').text(run.getAttribute('data-fwci-busy') || '');
            }
        }, 0);
    }, true);

    // back from the back-forward cache: the page was left mid-run, its button works again
    window.addEventListener('pageshow', function (ev) {
        if (!ev.persisted) {
            return;
        }
        $('.fwci__run').each(function () {
            var label = this.getAttribute('data-fwci-label');
            this.fwciBusy = false;
            $(this).removeAttr('aria-disabled').removeClass('fwci__run--busy');
            if (label) {
                $(this).text(label);
            }
            $(this).closest('.fwci').removeAttr('aria-busy').find('[data-fwci-status]').text('');
        });
    });

    $(function () {
        var here = window.URLSearchParams ? new window.URLSearchParams(window.location.search) : null;
        if (here && here.get('action') === 'connectorInstallerRun' && $('.fwci').length && window.history.replaceState) {
            here.set('action', 'connectorInstaller');
            ['nonce', 'retry', 'install'].forEach(function (name) {
                here.delete(name);
            });
            window.history.replaceState(window.history.state, '', '?' + here.toString());
        }

        var $message = $('.fwci .fwci__error, .fwci .fwci__again').first();
        if (!$message.length) {
            return;
        }
        // focusable only until the focus leaves it: a later click on the text does not take the focus again
        $message.attr('tabindex', '-1').one('blur', function () {
            $(this).removeAttr('tabindex');
        });
        $message.get(0).focus();
    });

    // Matomo's own handler sits on the button and has run by now
    $(document).on('click', '.fwci .copyToClipboardButton', function () {
        this.focus();
        var $status = $(this).closest('.fwci').find('[data-fwci-status]');
        var copied = $(this).parent().find('.copyToClipboardCopiedDiv').text();
        // emptied first: the same words a second time are no change that a screen reader announces
        $status.text('');
        window.setTimeout(function () {
            $status.text(copied);
        }, 100);
    });

    $(document).on('click', '.fwci__run', function (ev) {
        var run = this;
        var click = ev.originalEvent || {};
        if (click.fwciHandled) {
            return;
        }
        click.fwciHandled = true;
        var wasBusy = typeof click.fwciWasBusy === 'boolean'
            ? click.fwciWasBusy
            : run.fwciBusy === true || run.getAttribute('aria-disabled') === 'true';
        if (wasBusy) {
            ev.preventDefault();
            return;
        }
        run.fwciBusy = true;
        window.setTimeout(function () {
            var $run = $(run);
            var busy = $run.attr('data-fwci-busy');
            $run.attr('aria-disabled', 'true').addClass('fwci__run--busy');
            if (busy) {
                $run.text(busy);
            }
            $run.closest('.fwci').attr('aria-busy', 'true');
        }, 0);
    });
})(jQuery);
