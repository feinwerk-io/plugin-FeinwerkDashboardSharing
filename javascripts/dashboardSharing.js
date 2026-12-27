/**
 * Matomo - free/libre analytics platform
 *
 * FeinwerkDashboardSharing: share a dashboard, subscribe to shared dashboards, auto-sync subscribed
 * (linked) dashboards and publish a read-only marker for other plugins. Pure-additive: no core files
 * are modified.
 *
 * Read-only marker (consumed by e.g. FeinwerkDashboardSegment): while a mirror dashboard is open,
 * window.FeinwerkDashboardSharing.readOnly === true and #dashboardWidgetsArea has the class
 * `fwsh-readonly`. The jQuery event `fwsh:readonlychange` is triggered on `document` whenever that
 * state is (re)determined. After the auto-sync of a mirror (every visit) the server has replaced its per-widget
 * overrides: `fwsh:synced` is triggered on `document` with the dashboard id and whether the copy is drawn again now
 * (true: its widgets load again; false: the widgets on the page stay, a listener reloads what it needs itself).
 * FeinwerkDashboardSegment reloads its widget settings on that event; until it sets
 * `window.FeinwerkDashboardSegment.syncWithoutRedraw = true` (it can handle false), a copy is synced once per page
 * load and always drawn again while it is on the page.
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */
(function () {
    'use strict';

    var FeinwerkDashboardSharing = {
        readOnly: false,      // true on a subscribed (linked) dashboard
        linkedOwner: '',      // owner login of the currently-open subscribed dashboard (for the banner)
        linkedDashboards: {}, // idDashboard -> owner login, for marking subscribed dashboards in the menu
        sharedDashboards: {}, // idDashboard -> true for the user's own shared dashboards (menu marker, Share's label)
        waiting: 0,           // how many dashboards shared with the user wait to be imported (Import's label)
        synced: {}            // idDashboard -> 'pending' while its auto-sync is on its way, 'done' once it answered
    };

    // Current dashboard id from the URL hash (category `Dashboard_Dashboard`, the id is the `subcategory`). null on
    // every other page: goal pages and other reports use numeric subcategories too.
    function currentDashboardId() {
        var broadcast = window.broadcast;
        if (!broadcast) { return null; }
        var category = broadcast.getValueFromHash('category') || broadcast.getValueFromUrl('category') || '';
        if (category !== 'Dashboard_Dashboard') { return null; }
        var value = broadcast.getValueFromHash('subcategory') || broadcast.getValueFromUrl('subcategory') || '';
        var id = parseInt(value, 10);
        return isNaN(id) ? null : id;
    }

    function currentIdSite() {
        if (window.piwik && window.piwik.idSite) { return window.piwik.idSite; }
        var broadcast = window.broadcast;
        var v = (broadcast && (broadcast.getValueFromHash('idSite') || broadcast.getValueFromUrl('idSite'))) || '';
        return v || null;
    }

    // Idiomatic Matomo request via ajaxHelper (handles CSRF token + idSite/period/date defaults). The plugin shows its own
    // message for a failed request (in its dialog or notice), so Matomo's general error box stays hidden; the promise
    // still rejects with the request, whose `status` tells what went wrong. `keep`: a period, date or segment change must
    // not abort it (Matomo 5.14 and 6); where Matomo aborts it all the same (5.0), it counts as failed.
    function dsAjax(action, getParams, postParams, keep) {
        var ajax = new window.ajaxHelper();
        ajax.addParams(window.$.extend({ module: 'FeinwerkDashboardSharing', action: action }, getParams || {}), 'get');
        if (postParams) { ajax.addParams(postParams, 'post'); }
        ajax.withTokenInUrl();
        ajax.setFormat('json');
        if (typeof ajax.setErrorCallback === 'function') { ajax.setErrorCallback(null); }
        if (keep) { ajax.abortable = false; }
        var answer = ajax.send();
        return settleWhenLost(answer, ajax.requestHandle, keep);
    }

    // Matomo's ajaxHelper neither resolves nor rejects a request whose connection was lost (status 0): reject it, so the
    // caller shows its message and enables its buttons again. A request Matomo aborted on purpose stays quiet, unless
    // `evenAborted` says that the caller needs to know.
    function settleWhenLost(answer, handle, evenAborted) {
        if (!handle || typeof handle.fail !== 'function') { return answer; }
        return new Promise(function (resolve, reject) {
            answer.then(resolve, reject);
            handle.fail(function (xhr) {
                if (xhr && xhr.status === 0 && (evenAborted || xhr.statusText !== 'abort')) { reject(xhr); }
            });
        });
    }

    // Whether a dashboard is a synced copy. Not abortable: Matomo 5.14 and 6 abort every queued request on a period,
    // date or segment change, and an aborted request never answers (Matomo's ajaxHelper neither resolves nor rejects).
    // Matomo 5.0 has no such flag and aborts it anyway: its request handle reports the abort, and onLost runs.
    function requestLinkInfo(id, onLost) {
        var ajax = new window.ajaxHelper();
        ajax.addParams({ module: 'FeinwerkDashboardSharing', action: 'getLinkInfo', idDashboard: id }, 'get');
        ajax.withTokenInUrl();
        ajax.setFormat('json');
        ajax.abortable = false;
        if (typeof ajax.setErrorCallback === 'function') { ajax.setErrorCallback(null); } // a failure counts as own dashboard
        var answer = ajax.send();
        var handle = ajax.requestHandle;
        if (handle && typeof handle.fail === 'function') {
            handle.fail(function (xhr) {
                if (xhr && (xhr.statusText === 'abort' || xhr.status === 0)) { onLost(); }
            });
        }
        return answer;
    }

    // The text for a failed request, by action and HTTP status. The body of a failed controller call is Matomo's error
    // page, so only the status counts: 404 means the dashboard or the share is gone, 409 a copy linked for another user.
    function errorText(action, xhr) {
        var status = xhr && xhr.status;
        if (status === 404 && action === 'shareDashboard') { return _pk_translate('FeinwerkDashboardSharing_ErrorDashboardGone'); }
        if (status === 404 && action === 'subscribeToShare') { return _pk_translate('FeinwerkDashboardSharing_ErrorShareGone'); }
        if (status === 409 && action === 'subscribeToShare') { return _pk_translate('FeinwerkDashboardSharing_ErrorConflict'); }
        return _pk_translate('FeinwerkDashboardSharing_ShareError');
    }

    // Shows a text in a dialog's or notice's own message area (role="alert": read out at once); no text hides it. Inside
    // the dialog, so it is never covered by the dialog's dark backdrop as a Matomo toast would be.
    function showMessage($area, text) {
        if (!$area) { return; }
        if (text) { $area.text(text).show(); } else { $area.text('').hide(); }
        // a confirmation (the green notice) is read out through the dialog's live region
        if (text && $area.hasClass('fwsh-notice') && typeof $area.closest === 'function') {
            announce($area.closest('.fwsh-modal').find('.fwsh-live'), text);
        }
    }

    // A live region announces a text reliably only when it is already in the page and its text changes: the dialog
    // has one from the start, emptied first, so the same confirmation twice is read twice.
    function announce($live, text) {
        if (!$live || !$live.length) { return; }
        $live.text('');
        window.setTimeout(function () { $live.text(text); }, 100);
    }

    // For requests that can overlap (a list read again after each step): only the answer of the newest one is used, an
    // older answer that arrives later is dropped. gate() starts a request's turn; turn(fn) wraps each of its callbacks.
    function newestOnly() {
        var newest = 0;
        return function () { // one call per request: its callbacks share its turn
            var mine = ++newest;
            return function (fn) {
                return function () { if (mine === newest) { return fn.apply(this, arguments); } };
            };
        };
    }

    // An id for an element that another one names itself by (aria-labelledby, aria-describedby).
    var idCount = 0;
    function newId() { return 'fwshId' + (++idCount); }

    // The answer of a question that changes something. Not in the first half second: a question opens where the user has just
    // clicked, and the second click of a double click would answer it unread.
    function onYes($button, act) {
        var opened = Date.now();
        $button.on('click', function () { if (Date.now() - opened >= 500) { act(); } });
    }

    // The box of a question that is asked before something ends: a group named by its text, so a screen reader reads the
    // question when the focus moves to its Cancel button. `boxed`: the text stands in Matomo's warning box; without it the
    // question already sits in such a box.
    function questionBox(text, boxed) {
        var id = newId();
        return window.$('<div class="fwsh-confirm" role="group"></div>').attr('aria-labelledby', id)
            .append(window.$('<div class="fwsh-confirmText"></div>').addClass(boxed ? 'alert alert-warning' : '').attr('id', id).text(text));
    }

    // One question at a time in a dialog: an open one is taken back first. False while its request runs.
    function takeBackOpenQuestion() {
        var $cancel = window.$('.fwsh-modal .fwsh-confirm .fwsh-confirmCancel').first();
        if (!$cancel.length) { return true; }
        if ($cancel.prop('disabled')) { return false; }
        $cancel.trigger('click');
        return true;
    }

    function focusIn($el) {
        var el = $el && $el[0];
        if (el && typeof el.focus === 'function') { el.focus(); }
    }

    // A list shows Matomo's own "Loading data..." until its request answers.
    function loadingHint() {
        return window.$('<div class="fwsh-hint fwsh-loading"></div>').text(_pk_translate('General_LoadingData'));
    }

    // A list that could not be loaded shows the error hint instead of staying empty. Also the rejection handler of
    // the request: Matomo 6 answers failed requests with HTTP 400/500, so ajaxHelper's promise rejects.
    function showLoadError($container, retry, alert) {
        $container.empty();
        // `alert`: in Matomo's warning box, where the answer is needed before the form can be trusted
        var $hint = window.$('<div></div>').addClass(alert ? 'alert alert-warning fwsh-loadAlert' : 'fwsh-hint')
            .text(_pk_translate('FeinwerkDashboardSharing_LoadError'));
        if (typeof retry === 'function') {
            var $again = window.$('<button type="button" class="fwsh-linkButton fwsh-retry"></button>').text(_pk_translate('FeinwerkDashboardSharing_TryAgain'));
            $again.on('click', function () {
                var hadFocus = document.activeElement === $again[0];
                $container.empty().append(loadingHint());
                // the button goes: the focus stays in the dialog, on the list that loads again
                if (hadFocus && $container[0] && typeof $container[0].focus === 'function') { $container.attr('tabindex', '-1'); $container[0].focus(); }
                retry();
            });
            $hint.append(document.createTextNode(' ')).append($again);
        }
        $container.append($hint);
    }

    // Publish whether the open dashboard is a read-only mirror (see file header).
    // Tracked here (not via .readOnly, which callers pre-set) so the event fires only on a real change.
    var lastReadOnlyMarker = false;

    function setReadOnlyMarker(on) {
        var changed = lastReadOnlyMarker !== !!on;
        lastReadOnlyMarker = !!on;
        window.FeinwerkDashboardSharing = window.FeinwerkDashboardSharing || {};
        window.FeinwerkDashboardSharing.readOnly = !!on;
        var $area = window.$('#dashboardWidgetsArea');
        if (on) { $area.addClass('fwsh-readonly'); } else { $area.removeClass('fwsh-readonly'); }
        // A copy is read-only for real. The stylesheet hides the widgets' close and minimise
        // controls (in the area) and Manage Dashboard's add widget, layout, reset and rename entries (in the top bar,
        // hence the marker on body); dragging is switched off here. Everything comes back on an own dashboard.
        var $body = window.$('body');
        if (on) { $body.addClass('fwsh-readonlyDashboard'); } else { $body.removeClass('fwsh-readonlyDashboard'); }
        lockSorting(!!on);
        if (changed) { window.$(document).trigger('fwsh:readonlychange'); }
    }

    // On a synced copy a changed widget setting (row count, chart
    // type) applies for the moment but is not saved. Matomo 5.0 to 6 save a dashboard with one request,
    // module=Dashboard&action=saveLayout&idDashboard=N (dashboardObject.js saveLayout(), through ajaxHelper and
    // $.ajax). That request is cancelled for the open copy; its AjaxHelper treats a cancelled request as aborted and shows
    // no error. Set as default (action=saveLayoutAsDefault) and everything else go through. A lock in the page only:
    // Matomo's API still accepts writes to a copy, and the next sync replaces the copy either way.
    function isLayoutSaveOf(url, idDashboard) {
        var query = String(url || '').split('#')[0];
        var at = query.indexOf('?');
        if (at === -1) { return false; }
        var params = {};
        query.slice(at + 1).split('&').forEach(function (pair) {
            var eq = pair.indexOf('=');
            if (eq <= 0) { return; }
            var key = pair.slice(0, eq);
            var value = pair.slice(eq + 1);
            try { key = decodeURIComponent(key.replace(/\+/g, ' ')); value = decodeURIComponent(value.replace(/\+/g, ' ')); } catch (e) { return; }
            if (!(key in params)) { params[key] = value; }
        });
        return params.module === 'Dashboard' && params.action === 'saveLayout' && params.idDashboard === String(idDashboard);
    }

    function lockCopySaves() {
        if (!window.$ || typeof window.$.ajaxPrefilter !== 'function') { return; }
        window.$.ajaxPrefilter(function (options, originalOptions, jqXHR) {
            if (!FeinwerkDashboardSharing.readOnly || copyDashboardId === null) { return; }
            if (isLayoutSaveOf(options && options.url, copyDashboardId)) { jqXHR.abort('abort'); }
        });
    }

    // Matomo's dashboard makes its columns sortable (jQuery UI) on every layout build; switch that off on a copy. A
    // column without sortable yet throws: it is handled when Matomo creates it (the sortcreate handler below).
    function lockSorting(on) {
        var $cols = window.$('#dashboardWidgetsArea > .col');
        try {
            $cols.sortable(on ? 'disable' : 'enable');
        } catch (e) {
            // one column is not sortable yet: the others one by one
            $cols.each(function () {
                try { window.$(this).sortable(on ? 'disable' : 'enable'); } catch (e2) { /* not sortable (yet) */ }
            });
        }
    }

    // The name of the open dashboard, as the menu shows it. Matomo's dashboard object is only the fallback, and only once
    // the dashboard is drawn (its columns are there): before that it holds the name of the dashboard before, or none, and
    // after a renaming it may hold the former name again.
    function currentDashboardName() {
        var name = menuDashboardName(currentDashboardId());
        if (name || !window.$('#dashboardWidgetsArea > .col').length) { return name; }
        try { return window.$('#dashboardWidgetsArea').dashboard('getDashboardName') || ''; } catch (e) { return ''; }
    }

    // A dashboard's name in Matomo's reporting menu: the link's own text, without the marker this plugin adds to it.
    function menuDashboardName(id) {
        var name = '';
        window.$(DASHBOARD_MENU_LINKS).each(function () {
            if (name || id === null || menuLinkDashboardId(this.getAttribute('href')) !== String(id)) { return; }
            name = Array.prototype.map.call(this.childNodes, function (node) { return node.nodeType === 3 ? node.nodeValue : ''; }).join('').trim();
        });
        return name;
    }

    // Shows the layout a sync has just stored: reads it and draws it once, over what is there. Not through Matomo's own
    // forced reload ('loadDashboard'): Matomo 5.0.0 to 5.7.0 keeps the load handlers of dashboards opened before, and each
    // of them would add every widget again.
    var REDRAW_WAIT = 100;
    var REDRAW_TRIES = 100;

    function reloadDashboardArea(id) {
        // no widget area yet: Matomo asks for the layout later and gets the new one
        if (!window.$('#dashboardWidgetsArea').length) { return; }
        function draw(layout, triesLeft) {
            if (!layout || currentDashboardId() !== id) { return; } // nothing to show, or the user has moved on
            var $area = window.$('#dashboardWidgetsArea');
            // Without columns Matomo has cleared the area and is about to draw: two draws would double the widgets.
            if (!$area.length || !window.$('#dashboardWidgetsArea > .col').length) {
                if (triesLeft > 0) { window.setTimeout(function () { draw(layout, triesLeft - 1); }, REDRAW_WAIT); }
                return;
            }
            try {
                $area.dashboard('destroyWidgets');
                $area.empty();
                $area.dashboard({ idDashboard: id, layout: layout });
            } catch (e) {
                if (window.console) { window.console.error('FeinwerkDashboardSharing dashboard reload failed', e); }
            }
        }
        dsAjax('getDashboardLayout', { module: 'Dashboard', idDashboard: id }).then(function (layout) {
            draw(layout, REDRAW_TRIES);
        }, function () {}); // the copy stays as Matomo has drawn it, the next visit shows the new layout
    }

    // Where the share buttons go: a slot in Matomo's bar at the top (website, date, segment, Manage Dashboard), rendered
    // through Template.nextToCalendar on every reporting page.
    var TOP_SLOT = '#fwsh-topcontrol-slot';

    // Dashboard Segment reloads its widget settings on fwsh:synced. The released versions need a new drawing of the copy
    // for that; a version that handles a sync without one says so with syncWithoutRedraw.
    function segmentNeedsRedraw() {
        var segment = window.FeinwerkDashboardSegment;
        return !!segment && segment.syncWithoutRedraw !== true;
    }

    // The dashboard that getLinkInfo has confirmed as the user's own (not a synced copy); null while that answer is
    // pending, so widgets rendering before it never put the buttons into the bar of a read-only copy.
    var editableDashboardId = null;
    // the dashboard getLinkInfo confirmed as the user's synced copy: its bar keeps Import
    var copyDashboardId = null;
    // that copy keeps its last state: its user no longer has a website in common with the owner
    var copyNotUpdated = false; // or why it is not updated any more (getLinkInfo: reason)

    // Every (re)entry into a dashboard is a new round: answers, lost requests and retry timers of an earlier round do
    // nothing. A lost answer (Matomo 5.0 aborts the request) is asked again after these delays, then the dashboard
    // counts as the user's own, as after a failed request.
    var linkInfoRound = 0;
    var LINK_INFO_RETRY_DELAYS = [300, 1500];

    // Remove this plugin's controls (share/import buttons): on a read-only mirror dashboard and whenever the page context
    // changes (the top bar outlives the dashboard, so its buttons must go explicitly).
    function removeShareControls() {
        window.$(TOP_SLOT).empty();
    }

    // The control that opened the dialog: the focus goes back there when the dialog closes.
    var modalOpener = null;
    var modalCount = 0;
    var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), '
        + '[tabindex]:not([tabindex="-1"])';

    function closeModal() {
        window.$(document).off('keydown.fwshModal');
        window.$('.fwsh-overlay').remove();
        var opener = modalOpener;
        modalOpener = null;
        if (opener && typeof opener.focus === 'function' && document.body && document.body.contains(opener)) { opener.focus(); }
    }

    // A modal dialog: role dialog, named by its title, Escape closes it, Tab stays inside it (the focusable controls are
    // looked up on every key press: lists load late and parts show and hide), and the focus returns to the opener.
    // Returns the body; its message area (for missing input and failed requests) is $body.data('fwshMessage').
    function openModal(titleText) {
        closeModal();
        modalOpener = document.activeElement || null;
        var titleId = 'fwshModalTitle' + (++modalCount);
        var $overlay = window.$('<div class="fwsh-overlay"></div>');
        var $box = window.$('<div class="fwsh-modal" role="dialog" aria-modal="true"></div>').attr('aria-labelledby', titleId);
        var $head = window.$('<div class="fwsh-modalHead"></div>');
        $head.append(window.$('<h2 class="fwsh-modalTitle"></h2>').attr('id', titleId).text(titleText));
        var closeLabel = _pk_translate('FeinwerkDashboardSharing_Close');
        var $close = window.$('<button type="button" class="fwsh-modalClose"></button>').attr('aria-label', closeLabel)
            .attr('title', closeLabel).append(window.$('<span aria-hidden="true"></span>').text('\u00d7'));
        $close.on('click', closeModal);
        $head.append($close);
        var $body = window.$('<div class="fwsh-modalBody"></div>');
        var $message = window.$('<div class="alert alert-danger fwsh-message" role="alert" style="display:none"></div>');
        var $notice = window.$('<div class="alert alert-success fwsh-notice" style="display:none"></div>');
        // in view also while the dialog is scrolled
        $body.append(window.$('<div class="fwsh-messages"></div>').append($message).append($notice));
        $body.data('fwshMessage', $message);
        $body.data('fwshNotice', $notice);
        $box.append($head).append($body).append(window.$('<div class="fwsh-srOnly fwsh-live" role="status"></div>'));
        $overlay.append($box);
        $overlay.on('click', function (e) { if (e.target === $overlay[0]) { closeModal(); } });
        window.$(document).on('keydown.fwshModal', function (e) {
            if (e.key === 'Escape' || e.keyCode === 27) {
                e.preventDefault();
                // a filled search is cleared first (the ticks and the dialog stay)
                var $field = window.$(document.activeElement);
                if ($field.hasClass('fwsh-listSearch') && String($field.val() || '') !== '') {
                    $field.val('');
                    $field.trigger('input');
                    return;
                }
                // an open confirm (Stop sharing, an update that drops subscribers) goes back one step first
                var $back = $box.find('.fwsh-confirm .fwsh-confirmCancel').last();
                // not while its request runs (the buttons are disabled): the action cannot be taken back any more
                if ($back.length) { if (!$back.prop('disabled')) { $back.trigger('click'); } return; }
                closeModal();
                return;
            }
            if (e.key !== 'Tab' && e.keyCode !== 9) { return; }
            var items = $box.find(FOCUSABLE).filter(':visible');
            if (!items.length) { e.preventDefault(); return; }
            var first = items[0];
            var last = items[items.length - 1];
            var inside = $box[0].contains(document.activeElement);
            if (e.shiftKey && (!inside || document.activeElement === first)) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && (!inside || document.activeElement === last)) {
                e.preventDefault();
                first.focus();
            }
        });
        window.$('body').append($overlay);
        focusIn($close); // inside the dialog at once; the dialogs move it to their first field
        return $body;
    }

    // "Stop sharing" asks once, in place of the row or status line it belongs to (a Matomo modal would open behind this
    // dialog), and names the effect. onDone(share) runs once the share is gone (also when it already was: 404).
    // opts.$footer: hidden while the question is open (one pair of buttons); opts.inside: the question goes into $row
    // (the status line keeps its box) instead of in its place; opts.busy(): an update is on its way, which could bring the
    // share back, so nothing is asked meanwhile.
    function confirmUnshare(share, $row, $message, onDone, opts) {
        opts = opts || {};
        if (!takeBackOpenQuestion() || (opts.busy && opts.busy())) { return; }
        var $confirm = questionBox(share.subscribers > 0
            ? _pk_translate('FeinwerkDashboardSharing_UnshareConfirm', [share.name, String(share.subscribers)])
            : _pk_translate('FeinwerkDashboardSharing_UnshareConfirmNoSubscribers', [share.name]), false);
        // one look for both places: the question and its buttons in one warning box (in the status line that box is
        // the status line itself)
        if (!opts.inside) { $confirm.addClass('alert alert-warning fwsh-confirmBoxed'); }
        // a question about ending something is a warning, also where the box showed a success
        var tone = opts.inside ? statusTone($row) : null;
        function back() {
            $confirm.remove();
            if (opts.inside) { $row.children().show(); } else { $row.show(); }
            if (tone) { $row.removeClass('alert-warning').addClass(tone); }
            if (opts.$footer) { opts.$footer.show(); }
        }
        var $yes = window.$('<button type="button" class="btn btn-outline fwsh-btn fwsh-btnDanger"></button>').text(_pk_translate('FeinwerkDashboardSharing_Unshare'));
        var $no = window.$('<button type="button" class="btn btn-outline fwsh-btn fwsh-confirmCancel"></button>').text(_pk_translate('FeinwerkDashboardSharing_Cancel'));
        $no.on('click', function () {
            back();
            focusIn($row.find('.fwsh-danger'));
        });
        onYes($yes, function () {
            $yes.prop('disabled', true);
            $no.prop('disabled', true);
            showMessage($message, '');
            dsAjax('unshareDashboard', {}, { idShare: share.idshare }).then(function (result) {
                if (opts.$footer) { opts.$footer.show(); }
                onDone(endedShare(share, result));
            }, function (xhr) {
                if (xhr && xhr.status === 404) { if (opts.$footer) { opts.$footer.show(); } onDone(share); return; } // already gone
                back();
                showMessage($message, errorText('unshareDashboard', xhr));
                focusIn($row.find('.fwsh-danger')); // back where the user started
            });
        });
        $confirm.append($no).append($yes);
        if (tone) { $row.removeClass(tone).addClass('alert-warning'); }
        if (opts.inside) { $row.children().hide(); $row.append($confirm); } else { $row.hide().after($confirm); }
        if (opts.$footer) { opts.$footer.hide(); }
        focusIn($no);
    }

    // The colour class of a status box (Matomo's alert-info or alert-success), or null for a row without one.
    function statusTone($box) {
        var found = null;
        ['alert-info', 'alert-success'].forEach(function (c) { if (!found && $box.hasClass(c)) { found = c; } });
        return found;
    }

    // A share that has just ended, with the subscribers the server has counted: somebody may have subscribed since the dialog
    // has read the share.
    function endedShare(share, result) {
        if (!result || result.subscribers === undefined) { return share; }
        var ended = {};
        Object.keys(share).forEach(function (key) { ended[key] = share[key]; });
        ended.subscribers = result.subscribers;
        return ended;
    }

    // The dashboard's share as the form knows it after a share was stopped: null (a new share again) when it was the
    // form's own share, else unchanged (an older duplicate of the same dashboard is another share).
    function shareAfterUnshare(existing, unshared) {
        if (!existing || !unshared) { return existing || null; }
        return String(unshared.idshare) === String(existing.idshare) ? null : existing;
    }

    // The dialog first answers whether and with
    // whom the open dashboard is shared, then shows the form; the user's other shares are folded below it.
    function shareStatusText(share) {
        var named = shownTargets(share.targets);
        var who = everyoneText(share)
            || _pk_translate('FeinwerkDashboardSharing_ShareStatusWith', [named.shown.join(', ') + andMore(named.more)]);
        return who + subscribersSentence(share, who);
    }

    // What stands between a sentence and the next one: nothing after the full stop of Chinese and Japanese.
    function spaceAfter(sentence) { return /\u3002$/.test(sentence) ? '' : ' '; }

    // "Subscribers: 2." after the sentence `before`, with that sentence's full stop.
    function subscribersSentence(share, before) {
        var space = spaceAfter(before);
        return space + _pk_translate('FeinwerkDashboardSharing_Subscribers', [String(share.subscribers || 0)]) + (space ? '.' : '\u3002');
    }

    // The status of a share without a list of logins: with everyone or with the users of a website; else ''.
    function everyoneText(share) {
        if (share.share_to_all) { return _pk_translate('FeinwerkDashboardSharing_ShareStatusAll'); }
        if (!share.idsite) { return ''; }
        // without a name the owner no longer sees the website: the share rests, and the sentence says what to do
        return share.site_name ? _pk_translate('FeinwerkDashboardSharing_ShareStatusSite', [share.site_name]) : _pk_translate('FeinwerkDashboardSharing_ShareStatusSitePaused');
    }

    // The name of the website whose users a share is for; its id when the owner no longer sees that website.
    function siteLabel(share) { return share.site_name || 'ID ' + share.idsite; }

    // The websites whose users the dialog offers: the one the dashboard is shared with and the open one, each once. A
    // website that the owner no longer sees is no choice.
    function siteChoices(share, openSite) {
        var sites = [];
        if (share && share.idsite && share.site_name) { sites.push({ idsite: share.idsite, name: share.site_name }); }
        if (openSite && openSite.idsite && (!sites.length || String(sites[0].idsite) !== String(openSite.idsite))) {
            sites.push({ idsite: openSite.idsite, name: openSite.name || 'ID ' + openSite.idsite });
        }
        return sites;
    }

    // Who receives a share, for its row in the list: five logins and "and N more" (who), all of them (all).
    function recipientsLabel(share) {
        var one = share.share_to_all ? _pk_translate('FeinwerkDashboardSharing_ShareToAllLabel')
            : share.idsite ? _pk_translate('FeinwerkDashboardSharing_ShareToSiteLabel', [siteLabel(share)]) : '';
        var named = shownTargets(share.targets);
        return { who: one || named.shown.join(', ') + andMore(named.more), all: one || (share.targets || []).join(', ') };
    }

    // A status line names at most six recipients: five and "and N more" (N is at least 2, so no plural form is needed).
    function shownTargets(targets) {
        var all = (targets || []).map(String);
        return all.length <= 6 ? { shown: all, more: 0 } : { shown: all.slice(0, 5), more: all.length - 5 };
    }

    function andMore(more) {
        return more ? ' ' + _pk_translate('FeinwerkDashboardSharing_ShareAndMore', [String(more)]) : '';
    }

    // The status sentence in pieces, each login a piece of its own ({text, login: true}), so the page can keep a login
    // on one line. The sentence is split where the translation puts the list, so a short login that also occurs inside
    // a word of the sentence is never taken for it. The pieces read exactly as shareStatusText().
    function statusPieces(share) {
        var everyone = everyoneText(share);
        if (everyone) { return [{ text: everyone + subscribersSentence(share, everyone) }]; }
        var marker = '\u0001';
        var sentence = _pk_translate('FeinwerkDashboardSharing_ShareStatusWith', [marker]).split(marker);
        var pieces = [{ text: sentence[0] }];
        var named = shownTargets(share.targets);
        named.shown.forEach(function (login, i) {
            if (i > 0) {
                pieces[pieces.length - 1].after = ','; // the comma stays with the login before it: no line starts with it
                pieces.push({ text: ' ' });
            }
            pieces.push({ text: String(login), login: true });
        });
        if (named.more) { pieces.push({ text: andMore(named.more) }); }
        var end = sentence.slice(1).join(marker);
        pieces.push({ text: end + subscribersSentence(share, end) });
        return pieces;
    }

    // The status text with each login in a span that keeps it on one line (a hyphen in a login is no place to break).
    function statusTextNode(share) {
        var $text = window.$('<span class="fwsh-statusText"></span>');
        statusPieces(share).forEach(function (piece) {
            if (piece.login) {
                $text.append(window.$('<span class="fwsh-login"></span>').text(piece.text + (piece.after || '')));
            } else {
                $text.append(document.createTextNode(piece.text));
            }
        });
        return $text;
    }

    // What Share does after the server's preview (getSharePreview): 'new' (no share yet), 'update' (the dashboard's share,
    // also when the form did not know it, e.g. after a failed prefill), 'ask' (subscribers would be dropped) or 'error'
    // (no usable answer: nothing is saved). Never save without the server's answer.
    // 'reload': the server names a share the form does not show (its read failed): nothing is
    // saved; the form shows that share first.
    function afterPreview(preview, shown) {
        if (!preview || typeof preview !== 'object') { return 'error'; }
        if (!preview.idshare) { return 'new'; }
        if (!shown || String(shown.idshare) !== String(preview.idshare)) { return 'reload'; }
        return preview.losingUpdates > 0 ? 'ask' : 'update';
    }

    // The user's shares other than the one the form shows.
    // While the open dashboard's share could not be read (`unknown`), its own share is left out too, so it never shows
    // as another share.
    function otherShares(shares, existing, openId, unknown) {
        return (shares || []).filter(function (s) {
            if (existing) { return String(s.idshare) !== String(existing.idshare); }
            return !(unknown && String(s.iddashboard) === String(openId));
        });
    }

    function shareRow(s, $message, onDone, opts) {
        var to = recipientsLabel(s); // in the row (on a phone it wraps), all of them in its tooltip
        var $row = window.$('<div class="fwsh-shareRow"></div>');
        var nameId = newId(); // the rows' buttons all read the same: each is described by its dashboard
        $row.append(window.$('<span class="fwsh-shareName"></span>').attr('id', nameId).attr('title', s.name + ' → ' + to.all)
            .append(window.$('<span></span>').text(s.name))
            .append(window.$('<span aria-hidden="true"></span>').text(' → '))
            .append(window.$('<span class="fwsh-srOnly"></span>').text(', '))
            .append(window.$('<span></span>').text(to.who)));
        $row.append(window.$('<span class="fwsh-shareMeta"></span>').text(_pk_translate('FeinwerkDashboardSharing_Subscribers', [String(s.subscribers)])));
        var $del = window.$('<button type="button" class="fwsh-linkButton fwsh-danger"></button>').text(_pk_translate('FeinwerkDashboardSharing_Unshare'));
        $del.attr('aria-describedby', nameId);
        $del.on('click', function () { confirmUnshare(s, $row, $message, onDone, opts); });
        $row.append($del);
        return $row;
    }

    // The recipients of a shared dashboard in the dialog's two places: ticks for logins the user list shows, the login
    // field for every other one, as the owner typed it. collectTargets() reads them back (no recipient is lost when the
    // dialog of a shared dashboard is opened and saved).
    function splitTargets(targets, listed) {
        var checked = [];
        var typed = [];
        (targets || []).forEach(function (t) {
            if ((listed || []).indexOf(t) !== -1) { checked.push(t); } else { typed.push(t); }
        });
        return { checked: checked, typed: typed.join(', ') };
    }

    function collectTargets(checked, typedText) {
        var targets = [];
        (checked || []).forEach(function (t) { if (t && targets.indexOf(t) === -1) { targets.push(t); } });
        // also at the commas of Chinese and Japanese keyboards, which Matomo does not allow in a login
        String(typedText || '').split(/[,\uFF0C\u3001]/).forEach(function (t) {
            t = t.trim();
            if (t && targets.indexOf(t) === -1) { targets.push(t); }
        });
        return targets;
    }

    // The most recipients one share may name, as the server (API::MAX_TARGETS).
    var MAX_TARGETS = 500;
    function tooManyTargets(targets) { return (targets || []).length > MAX_TARGETS; }

    // What the form would save, the same for the same share: name trimmed, recipients sorted, each once. Update share
    // stays inactive while the form still shows the saved share.
    function formKey(name, shareToAll, targets, usersOfSite) {
        var list = shareToAll || usersOfSite ? [] : collectTargets(targets, '').sort();
        return JSON.stringify([String(name || '').trim(), shareToAll ? 1 : 0, list, Number(usersOfSite) || 0]);
    }

    // The key of a stored share. Its recipients are taken as stored, not as the form reads them back: a list that the form
    // reads differently (two logins stored as one) counts as changed, so Update share corrects it. A share for a website
    // that the owner no longer sees opens as one for specific users.
    function savedKey(share) {
        return formKey(share.name, share.share_to_all, share.targets, share.site_name ? share.idsite : 0);
    }

    // The user search of the share dialog: part of a login, in any case.
    function matchesSearch(login, query) {
        query = String(query || '').trim().toLowerCase();
        return !query || String(login).toLowerCase().indexOf(query) !== -1;
    }

    // The import search: part of the dashboard's name or of its owner's login, in any case.
    function matchesShare(share, query) {
        return matchesSearch((share && share.name) || '', query) || matchesSearch((share && share.owner) || '', query);
    }

    // What Enter in the user search ticks: the login typed exactly (also when others match too; in another case only
    // when a single login reads so), else the one user the search shows, else nobody.
    function enterMatch(logins, query) {
        logins = (logins || []).map(String);
        query = String(query || '').trim();
        if (logins.indexOf(query) !== -1) { return query; }
        var same = logins.filter(function (login) { return login.toLowerCase() === query.toLowerCase(); });
        if (same.length) { return same.length === 1 ? same[0] : null; }
        return logins.length === 1 ? logins[0] : null;
    }

    // The line below the user list: who is ticked, named as in the status line; nothing while nobody is.
    function selectedText(logins) {
        if (!logins || !logins.length) { return ''; }
        var named = shownTargets(logins);
        return _pk_translate('FeinwerkDashboardSharing_ShareSelectedNames', [named.shown.join(', ') + andMore(named.more)]);
    }

    // On a phone the user list has no height of its own: a long one starts with its first users and "Show all", so what
    // follows it stays within reach. 0: no limit. The ticked users always show, and a search covers every user.
    var SHORT_LIST = 20;
    var PHONE_WIDTH = 600; // as in the stylesheet
    function shortListLimit(count, width, searching, showAll) {
        return count > SHORT_LIST && width <= PHONE_WIDTH && !searching && !showAll ? SHORT_LIST : 0;
    }
    function inShortList(index, ticked, limit) {
        return !limit || index < limit || !!ticked;
    }

    // A login added from the search ("Add ... as login") joins the typed logins once, in the field's own format.
    function addLogin(typed, login) {
        login = String(login || '').trim();
        var list = collectTargets([], typed);
        if (login && list.indexOf(login) === -1) { list.push(login); }
        return list.join(', ');
    }

    // The login field folds behind its link only while a user list is shown and nothing is typed in it.
    function foldLogins(hasList, typed) {
        return !!hasList && !String(typed || '').trim();
    }

    // A search field above a long list (more than SEARCH_FROM entries), with Matomo's search icon. It only hides the
    // entries that do not match; a line says when nothing matches, `hideList` lets that line take the list's place (the
    // dialog keeps its height), and `onEmpty` may offer a next step below it.
    var SEARCH_FROM = 10;
    // Where nothing matches, the line keeps the list's height so the dialog does not jump, but never more than the list
    // has on a wide screen (its max-height in the stylesheet): on a phone the list is as long as its entries.
    var LIST_HEIGHT = 170;
    function emptyListHeight(height) {
        return Math.min(height || 0, LIST_HEIGHT);
    }
    function listSearch(o) {
        var $field = window.$('<input type="search" class="fwsh-input fwsh-listSearch" />').addClass(o.className || '')
            .attr('placeholder', o.label).attr('aria-label', o.label);
        var $none = window.$('<div class="fwsh-hint fwsh-noMatch" role="status"></div>');
        var $actions = window.$('<div class="fwsh-noMatchActions"></div>');
        // the line and its next step together, directly below the search, in the list's place
        var $box = window.$('<div class="fwsh-noMatchBox"></div>').append($none).append($actions);
        var height = 0;
        var lastShown = 1;
        var active = function () { return String($field.val() || '').trim() !== ''; };
        // which entries show: those that match, and of these only what a short list has room for (o.limit, o.keep)
        var place = function () {
            var query = String($field.val() || '');
            var shown = 0;
            var matching = 0;
            var limit = o.limit ? o.limit(active()) : 0;
            o.$list.find(o.items).each(function () {
                var match = o.match(this, query);
                var show = match && (!limit || inShortList(matching, o.keep(this), limit));
                window.$(this).toggle(show);
                if (match) { matching++; }
                if (show) { shown++; }
            });
            if (o.onPlace) { o.onPlace(matching, shown); }
            return shown;
        };
        var apply = function () {
            var query = String($field.val() || '');
            if (lastShown > 0 && o.$list.is(':visible')) { height = o.$list.outerHeight(); }
            var shown = place();
            if (o.$list[0]) { o.$list[0].scrollTop = 0; } // the first matches in view
            // where the list has no height of its own (a phone), the dialog scrolls back to the search
            if ($field[0] && typeof $field[0].scrollIntoView === 'function') { $field[0].scrollIntoView({ block: 'nearest' }); }
            // nothing matches: the dialog keeps its height
            if (o.hideList) {
                o.$list.toggle(shown > 0);
                $box.css('min-height', shown ? '' : emptyListHeight(height) + 'px');
            } else {
                o.$list.css('min-height', shown ? '' : height + 'px');
            }
            lastShown = shown;
            $none.text(shown ? '' : o.emptyText);
            $actions.empty();
            if (!shown && o.onEmpty && active()) { o.onEmpty($actions, query.trim()); }
            if (o.onFilter) { o.onFilter(active()); }
        };
        $field.on('input', apply);
        $field.on('keydown', function (e) {
            if ((e.key !== 'Enter' && e.keyCode !== 13) || !o.onEnter || (e.originalEvent || e).isComposing || e.keyCode === 229) { return; }
            e.preventDefault();
            o.onEnter(o.$list.find(o.items).filter(function () { return window.$(this).css('display') !== 'none'; }));
        });
        var $wrap = window.$('<div class="fwsh-searchWrap"></div>')
            .append(window.$('<span class="icon-search fwsh-searchIcon" aria-hidden="true"></span>')).append($field);
        return { $wrap: $wrap, $box: $box, $field: $field, apply: apply, place: place, active: active };
    }

    // How many dashboards the import panel offers (two texts: no plural forms needed).
    function importCountText(count) {
        return count === 1 ? _pk_translate('FeinwerkDashboardSharing_ImportCountOne')
            : _pk_translate('FeinwerkDashboardSharing_ImportCountMany', [String(count)]);
    }

    // What the top of the share dialog shows: the dashboard's share ('share'), that its details could not be read
    // ('error'), what sharing does ('intro', not shared) or nothing ('saved': just saved, its details not read yet).
    function statusKind(share, readFailed) {
        if (share && share.idshare && share.name !== undefined) { return 'share'; }
        if (readFailed) { return 'error'; }
        return share && share.idshare ? 'saved' : 'intro';
    }

    // After a save the dialog shows the result alone, the form comes back on request. It stays when the user has changed it
    // while the save was on its way, and when there is no share to show (kind: see statusKind()). lead: the result's sentence,
    // null at other times; now, saved: the form's keys.
    function showsResultOnly(lead, kind, now, saved) {
        return !!lead && (kind === 'share' || kind === 'saved') && saved !== null && now === saved;
    }

    // Without a subscriber nobody keeps a copy.
    function stoppedText(share) {
        return _pk_translate(share && String(share.subscribers) === '0' ? 'FeinwerkDashboardSharing_ShareStoppedNone' : 'FeinwerkDashboardSharing_ShareStopped');
    }

    function openShareDialog() {
        var id = currentDashboardId();
        if (id === null) { return; }
        var $body = openModal(_pk_translate('FeinwerkDashboardSharing_ShareDashboard'));
        var $message = $body.data('fwshMessage');
        var $notice = $body.data('fwshNotice');
        var existing = null;   // the dashboard's share (getShareOfDashboard), null while unknown or not shared
        var shareKnown = false; // getShareOfDashboard has answered
        var listed = [];       // logins of the user list
        var shares = null;     // all of the user's shares (getMyShares), null until loaded

        // first: is this dashboard shared, and with whom (or, when it is not, what sharing does)
        var $status = window.$('<div class="fwsh-status"></div>').append(loadingHint());
        $body.append($status);
        var $form = window.$('<div class="fwsh-form"></div>'); // everything but the status line and the footer
        $body.append($form);

        // name
        $form.append(window.$('<label class="fwsh-label" for="fwshShareName"></label>').text(_pk_translate('FeinwerkDashboardSharing_ShareName')));
        var $name = window.$('<input type="text" class="fwsh-input" id="fwshShareName" />')
            .val(currentDashboardName() || _pk_translate('FeinwerkDashboardSharing_DefaultShareName'));
        $form.append($name);

        // who can subscribe: a new share starts with specific users (nothing is shared with everyone by accident)
        var whoId = newId();
        $form.append(window.$('<div class="fwsh-sectionTitle"></div>').attr('id', whoId).text(_pk_translate('FeinwerkDashboardSharing_ShareWhoTitle')));
        var $who = window.$('<div role="radiogroup"></div>').attr('aria-labelledby', whoId);
        var $all = window.$('<input type="radio" name="fwshShareTarget" />');
        $who.append(window.$('<label class="fwsh-radio"></label>').append($all)
            .append(window.$('<span></span>').text(_pk_translate('FeinwerkDashboardSharing_ShareToAll'))));
        // the users of a website: filled once the dashboard's share is known (takeShare)
        var $sites = window.$('<div class="fwsh-siteChoices"></div>');
        var siteHintId = newId();
        var $siteHint = window.$('<div class="fwsh-hint fwsh-siteHint"></div>').attr('id', siteHintId).text(_pk_translate('FeinwerkDashboardSharing_ShareToSiteHint'));
        $who.append($sites);
        var $users = window.$('<input type="radio" name="fwshShareTarget" checked />');
        $who.append(window.$('<label class="fwsh-radio"></label>').append($users)
            .append(window.$('<span></span>').text(_pk_translate('FeinwerkDashboardSharing_ShareSpecificUsers'))));
        $form.append($who);

        // "specific users" is always available: a checkbox list (admins) AND a free-text login
        // field, so it works even when the user list can't be shown (non-admins).
        var $specific = window.$('<div class="fwsh-specific"></div>');
        var $userList = window.$('<div class="fwsh-userList" role="group"></div>').attr('aria-label', _pk_translate('FeinwerkDashboardSharing_ShareSpecificUsers'));
        $userList.append(loadingHint());
        $specific.append($userList);
        var $selectedTotal = window.$('<div class="fwsh-hint fwsh-selectedTotal" aria-live="polite"></div>');
        $specific.append($selectedTotal);
        var $loginsLabel = window.$('<label class="fwsh-label" for="fwshShareLogins"></label>').text(_pk_translate('FeinwerkDashboardSharing_ShareEnterLogins'));
        var $logins = window.$('<input type="text" class="fwsh-input" id="fwshShareLogins" />');
        // with a user list the login field waits behind a link: one place to find a person, the field for anyone else
        var $loginsLink = window.$('<button type="button" class="fwsh-linkButton fwsh-loginsLink"></button>').text(_pk_translate('FeinwerkDashboardSharing_ShareEnterLoginsLink')).hide();
        var loginsOpened = false; // opened by the user: it stays open
        $loginsLink.on('click', function () { loginsOpened = true; showLogins(true); });
        $specific.append($loginsLink).append($loginsLabel).append($logins);
        $form.append($specific);

        // the website whose users are chosen, 0 for none
        function chosenSite() { return parseInt($sites.find('.fwsh-siteChoice:checked').val(), 10) || 0; }
        // the parts of the form that belong to the choice made
        function showChoice() {
            $specific.toggle($users.is(':checked'));
            $siteHint.detach();
            $sites.find('.fwsh-siteChoice:checked').closest('label').after($siteHint); // below the website it is about
        }
        // The server's answer for this dashboard: its share (null without one) and the websites to choose from. A choice
        // already made stays.
        function takeShare(answer) {
            existing = answer && answer.idshare ? answer : null;
            var chosen = chosenSite();
            var at = document.activeElement;
            var hadFocus = !!at && !!$sites[0] && typeof $sites[0].contains === 'function' && $sites[0].contains(at);
            $sites.empty();
            siteChoices(existing, answer && answer.open_site).forEach(function (site) {
                var $site = window.$('<input type="radio" name="fwshShareTarget" class="fwsh-siteChoice" />').val(site.idsite).attr('aria-describedby', siteHintId);
                $sites.append(window.$('<label class="fwsh-radio"></label>').append($site)
                    .append(window.$('<span></span>').text(_pk_translate('FeinwerkDashboardSharing_ShareToSite', [site.name]))));
                if (site.idsite === chosen) { $site.prop('checked', true); }
            });
            if (chosen && !chosenSite()) { $users.prop('checked', true); }
            showChoice();
            if (hadFocus) { focusIn($who.find('input:checked').first()); } // its button was drawn anew
        }
        function showLogins(focus) {
            $loginsLink.hide();
            $loginsLabel.show();
            $logins.show();
            if (focus) { focusIn($logins); }
        }
        function placeLogins() {
            if (!loginsOpened && foldLogins(listed.length > 0, $logins.val())) {
                $loginsLabel.hide();
                $logins.hide();
                $loginsLink.show();
            } else {
                showLogins(false);
            }
        }

        // Share waits while the dialog loads, previews or saves (busy). An existing share's form is its baseline: Update
        // share waits for a change of it. A new share, or one whose read failed, can be saved at once.
        var busy = true;
        var baseline = null;
        function currentKey() {
            var checked = [];
            $userList.find('.fwsh-userCb:checked').each(function () { checked.push(window.$(this).val()); });
            return formKey($name.val(), $all.is(':checked'), collectTargets(checked, $logins.val()), chosenSite());
        }
        function updateShareButton() {
            $share.prop('disabled', busy || (baseline !== null && currentKey() === baseline));
        }
        function setBusy(on) { busy = !!on; updateShareButton(); }
        function keepAsBaseline() { baseline = savedKey(existing); updateShareButton(); }
        // the focus after a step: on Share when it can be used, else on Cancel (never on a disabled button)
        function focusMain() { focusIn($share.prop('disabled') ? $cancel : $share); }

        // Both answers are needed before the form shows the share: the user list (for the ticks) and the dashboard's
        // share. Until then the button waits, so a click cannot save over recipients that have not been shown yet.
        var pending = 2;
        function loaded() {
            if (--pending > 0) { return; }
            fillForm();
            shareKnown = true;
            renderStatus();
            renderOthers();
            setBusy(false);
            focusStart();
        }

        // Where the dialog starts once it knows the dashboard: on a shared dashboard its status line (what is shared,
        // with whom; on a phone no keyboard opens over the dialog), on a new share the name. Not when the user has
        // moved on meanwhile.
        function focusStart() {
            var at = document.activeElement;
            var box = $body.closest('.fwsh-modal')[0] || $body[0]; // the header's close button counts too
            if (at && at !== $status[0] && box && box.contains(at)) { return; }
            var $line = $status.find('.fwsh-statusLine');
            focusIn(existing && existing.idshare && $line.length ? $line : $name);
        }

        // the form shows the dashboard's share (existing), if it has one
        function fillForm() {
            if (existing && existing.idshare) {
                $name.val(existing.name);
                if (existing.share_to_all) {
                    $all.prop('checked', true);
                } else if (existing.idsite && existing.site_name) {
                    $sites.find('.fwsh-siteChoice').first().prop('checked', true); // the share's own website comes first
                } else {
                    $users.prop('checked', true);
                    var split = splitTargets(existing.targets, listed);
                    $userList.find('.fwsh-userCb').each(function () {
                        window.$(this).prop('checked', split.checked.indexOf(window.$(this).val()) !== -1);
                    });
                    $logins.val(split.typed);
                }
                showChoice();
                $share.text(_pk_translate('FeinwerkDashboardSharing_UpdateShareSubmit'));
                groupSelected();
                keepAsBaseline();
            }
            placeLogins(); // a recipient without a tick stays in view, whichever answer came first
        }

        // The ticked users of a shared dashboard come first, under "Selected (N)"; the others follow under "Other users".
        // The rows are moved, never copied: each login keeps its one checkbox. They stay where they are while the dialog
        // is open, so a click never moves a row away under the pointer.
        var $selectedHead = null;
        function groupSelected() {
            $userList.find('.fwsh-userGroup').remove();
            $selectedHead = null;
            // the list's own order first, so a user who is no longer ticked goes back to their place
            var position = {};
            listed.forEach(function (login, i) { position[login] = i; });
            var items = [];
            $userList.find('.fwsh-userItem').each(function () {
                items.push({ el: this, at: position[window.$(this).find('.fwsh-userCb').val()] });
            });
            // each row's place read once: thousands of users sort at once
            items.sort(function (x, y) { return x.at - y.at; }).forEach(function (item) { $userList.append(item.el); });
            var $checked = $userList.find('.fwsh-userCb:checked').closest('.fwsh-userItem');
            if ($checked.length) {
                // the heading counts the rows under it (they stay in place); the line below the list counts every tick
                $selectedHead = window.$('<div class="fwsh-userGroup"></div>')
                    .text(_pk_translate('FeinwerkDashboardSharing_ShareSelectedUsers', [String($checked.length)]));
                $userList.prepend($checked).prepend($selectedHead);
                if ($userList.find('.fwsh-userItem').length > $checked.length) {
                    $checked.last().after(window.$('<div class="fwsh-userGroup"></div>').text(_pk_translate('FeinwerkDashboardSharing_ShareOtherUsers')));
                }
                $userList.find('.fwsh-userGroup').toggle(!searching()); // headings only for the whole list
            }
            if (search) { search.place(); } // the rows have moved: a short list starts with other users
            countSelected();
        }
        function countSelected() {
            var ticked = [];
            $userList.find('.fwsh-userCb:checked').each(function () { ticked.push(String(window.$(this).val())); });
            // only once someone is ticked: a new share starts without the line
            $selectedTotal.text(selectedText(ticked));
        }

        // A long user list gets a search field above it: it hides the rows that do not match, the ticks stay.
        var search = null;
        var allUsers = false; // "Show all" was clicked: the list stays whole
        function searching() { return !!search && search.active(); }
        function addSearch(count) {
            if (count <= SEARCH_FROM || search) { return; }
            var $showAll = window.$('<button type="button" class="fwsh-linkButton fwsh-showAll"></button>').hide();
            $showAll.on('click', function () {
                var $hidden = $userList.find('.fwsh-userItem').filter(function () { return window.$(this).css('display') === 'none'; });
                allUsers = true;
                search.place();
                focusIn($hidden.first().find('.fwsh-userCb')); // the button goes: on with the first user it brought
            });
            search = listSearch({
                $list: $userList,
                items: '.fwsh-userItem',
                className: 'fwsh-userSearch',
                label: _pk_translate('FeinwerkDashboardSharing_ShareSearchUsers'),
                emptyText: _pk_translate('FeinwerkDashboardSharing_ShareNoUsersFound'),
                hideList: true,
                match: function (el, query) { return matchesSearch(window.$(el).find('.fwsh-userCb').val(), query); },
                limit: function (filtered) { return shortListLimit(count, window.innerWidth, filtered, allUsers); },
                keep: function (el) { return window.$(el).find('.fwsh-userCb').prop('checked'); },
                onPlace: function (matching, shown) {
                    $showAll.text(_pk_translate('FeinwerkDashboardSharing_ShareShowAllUsers', [String(matching)])).toggle(shown > 0 && shown < matching);
                },
                // nobody found: the text can still be a recipient's login (one place to find or add a person)
                onEmpty: function ($actions, query) {
                    var $add = window.$('<button type="button" class="fwsh-linkButton fwsh-addLogin"></button>')
                        .text(_pk_translate('FeinwerkDashboardSharing_ShareAddLogin', [query]));
                    $add.on('click', function () {
                        $logins.val(addLogin($logins.val(), query));
                        search.$field.val('');
                        search.apply();
                        showLogins(true); // the login is where the user can see and change it
                        showMessage($message, '');
                        updateShareButton();
                    });
                    $actions.append($add);
                },
                onFilter: function (on) { $userList.find('.fwsh-userGroup').toggle(!on); }, // headings only for the whole list
                // Enter ticks the user typed exactly, or the only one the search shows; then the search starts again
                // (the line with the selected users says it)
                onEnter: function ($shown) {
                    if (!search.active()) { return; }
                    var logins = [];
                    $shown.each(function () { logins.push(window.$(this).find('.fwsh-userCb').val()); });
                    var login = enterMatch(logins, search.$field.val());
                    if (login === null) { return; }
                    var $cb = $shown.find('.fwsh-userCb').filter(function () { return window.$(this).val() === login; });
                    if (!$cb.prop('checked')) { $cb.prop('checked', true).trigger('change'); }
                    search.$field.val('');
                    search.apply();
                }
            });
            $userList.before(search.$wrap).after($showAll).after(search.$box);
            search.place();
        }

        // The user list; after a failure Try again reads it once more. A list that comes later takes over the typed
        // logins it shows as ticks, so nothing the user typed or the share holds is lost.
        function loadUsers(first) {
            dsAjax('getShareableUsers', {}).then(function (users) {
                var hadFocus = !!$userList[0] && typeof $userList[0].contains === 'function' && $userList[0].contains(document.activeElement);
                $userList.empty();
                if (!users || !users.length) {
                    // no list for this user, or an admin with nobody else to pick: the login field stands alone, with its
                    // own label and the hint below it
                    $userList.hide();
                    $loginsLabel.text(_pk_translate('FeinwerkDashboardSharing_ShareLoginsLabel'));
                    $logins.attr('aria-describedby', 'fwshLoginsHelp')
                        .after(window.$('<div class="fwsh-hint fwsh-loginsHelp" id="fwshLoginsHelp"></div>').text(_pk_translate(window.piwik && window.piwik.userHasSomeAdminAccess ? 'FeinwerkDashboardSharing_ShareNoOtherUsers' : 'FeinwerkDashboardSharing_ShareLoginsHelp')));
                    if (hadFocus) { focusIn($logins); } // after Try again the focus was on the list
                    if (first) { loaded(); }
                    return;
                }
                listed = users;
                users.forEach(function (u) {
                    var $l = window.$('<label class="fwsh-userItem"></label>');
                    $l.append(window.$('<input type="checkbox" class="fwsh-userCb" />').val(u));
                    $l.append(window.$('<span></span>').text(u));
                    $userList.append($l);
                });
                addSearch(users.length);
                if (first) { loaded(); placeLogins(); countSelected(); return; }
                var split = splitTargets(collectTargets([], $logins.val()), listed);
                $userList.find('.fwsh-userCb').each(function () {
                    window.$(this).prop('checked', split.checked.indexOf(window.$(this).val()) !== -1);
                });
                $logins.val(split.typed);
                groupSelected();
                placeLogins();
                updateShareButton();
            }, function () {
                showLoadError($userList, function () { loadUsers(false); });
                if (first) { loaded(); }
            });
        }

        function loadForm() {
            loadUsers(true);
            // without the answer the button still works: sharing again updates the share on the server either way
            dsAjax('getShareOfDashboard', { idDashboard: id }).then(function (share) {
                takeShare(share);
                loaded();
            }, function () { prefillFailed = true; loaded(); });
        }

        // Try again after the share could not be read: the form then shows it, if there is one.
        function retryPrefill() {
            var turn = newestShare();
            dsAjax('getShareOfDashboard', { idDashboard: id }).then(turn(function (share) {
                takeShare(share);
                prefillFailed = false;
                fillForm();
                renderStatus();
                renderOthers();
                // the form shows the share now, over what may have been typed meanwhile: say so
                if (existing) { showMessage($message, _pk_translate('FeinwerkDashboardSharing_ShareAlreadyShared')); }
            }), turn(function () { renderStatus(); }));
        }

        // the form has changed: what was missing may be there now, the next click checks it again
        function edited() { showMessage($message, ''); updateShareButton(); }
        $who.on('change', 'input', function () { showChoice(); edited(); });
        $userList.on('change', '.fwsh-userCb', function () { countSelected(); edited(); });
        $name.on('input', edited);
        $logins.on('input', edited);

        // the user's other shares, folded below the form
        var $othersToggle = window.$('<button type="button" class="fwsh-linkButton fwsh-disclosure" aria-expanded="false" aria-controls="fwshOtherShares"></button>').hide();
        var $others = window.$('<div class="fwsh-otherShares" id="fwshOtherShares"></div>').hide();
        $othersToggle.on('click', function () {
            var open = $othersToggle.attr('aria-expanded') !== 'true';
            $othersToggle.attr('aria-expanded', open ? 'true' : 'false');
            if (open) { $others.show(); } else { $others.hide(); }
            var list = $others[0];
            if (open && list && typeof list.scrollIntoView === 'function') { list.scrollIntoView({ block: 'nearest' }); }
        });
        $form.append($othersToggle).append($others);

        var statusLead = null; // the result of the last save, leading the status line (alert-success) until the next step
        var prefillFailed = false; // the dashboard's share could not be read: do not claim it is not shared

        // Share waits for the preview or the save of an update
        function saving() { return busy; }

        // The status line and the list are drawn anew when their answers arrive, also over a question that was opened
        // meanwhile: then the footer it had hidden comes back. The focus, if it went with the question, stays in the
        // dialog: on Cancel, not on Share, which a key press meant for the question would set off.
        function afterRedraw() {
            if ($footer.css('display') === 'none' && !$body.find('.fwsh-confirm').length) {
                $footer.show();
                if (!$body[0] || !$body[0].contains(document.activeElement)) { focusIn($cancel); }
            }
        }

        function resultOnly() { return showsResultOnly(statusLead, statusKind(existing, prefillFailed), currentKey(), baseline); }

        // The form and Share, or the result of a save alone (see showsResultOnly). The focus never stays in a hidden form.
        function applyView() {
            var only = resultOnly();
            var at = document.activeElement;
            var lost = only && at && (at === $share[0] || ($form[0] && $form[0].contains(at)));
            $form.toggle(!only);
            $share.toggle(!only);
            if (lost) { focusIn($cancel); }
        }

        // Right after a save sending the link is the next step: the main button, unless the form is there with its own.
        // Behind it the ways back to the form and out of the share. $stop: null while the share's details are unknown
        function savedActions(share, $stop) {
            var only = resultOnly();
            var $actions = window.$('<div class="fwsh-statusActions"></div>').append(copyLinkButton(share, only ? 'main' : 'button'));
            if (only) {
                $actions.append(window.$('<button type="button" class="fwsh-linkButton fwsh-changeShare"></button>').text(_pk_translate('FeinwerkDashboardSharing_ShareChange'))
                    .on('click', function () {
                        statusLead = null;
                        showMessage($notice, '');
                        renderStatus();
                        focusIn($who.find('input:checked').first());
                        if (statusKind(existing, prefillFailed) === 'saved') { refresh(); } // recipients and Stop sharing: ask again
                    }));
            }
            return $stop ? $actions.append($stop) : $actions;
        }

        function renderStatus() {
            applyView();
            $status.empty();
            var kind = statusKind(existing, prefillFailed);
            if (kind === 'share') {
                // focusable, so the dialog of a shared dashboard can start here (see focusStart)
                var $line = window.$('<div class="alert fwsh-statusLine"></div>').attr('tabindex', '-1').addClass(statusLead ? 'alert-success' : 'alert-info');
                $line.append(window.$('<strong class="fwsh-statusLead"></strong>').text(statusLead ? statusLead + spaceAfter(statusLead) : ''));
                $line.append(statusTextNode(existing));
                var $stop = window.$('<button type="button" class="fwsh-linkButton fwsh-danger"></button>').text(_pk_translate('FeinwerkDashboardSharing_Unshare'));
                var shown = existing;
                $stop.on('click', function () {
                    confirmUnshare(shown, $line, $message, function (gone) { onUnshared(gone); refresh(); focusIn($cancel); },
                        { $footer: $footer, inside: true, busy: saving });
                });
                if (statusLead) {
                    $line.append(savedActions(existing, $stop));
                } else {
                    $line.append(document.createTextNode(' ')).append(copyLinkButton(existing, 'link')).append(document.createTextNode(' ')).append($stop);
                }
                $status.append($line);
            } else if (kind === 'error') {
                showLoadError($status, function () { retryPrefill(); }, true);
            } else if (kind === 'saved') {
                // saved, but the share could not be read again: the confirmation stands above, the link is known
                $status.append(statusLead ? savedActions(existing, null) : window.$('<div class="fwsh-statusActions"></div>').append(copyLinkButton(existing, 'button')));
            } else if (kind === 'intro') {
                $status.append(window.$('<p class="fwsh-intro"></p>').text(_pk_translate('FeinwerkDashboardSharing_ShareButtonTooltip')));
            }
            afterRedraw();
        }

        // Copies the link for the recipients. Where the browser does not allow it, the link stands below in a field, selected.
        function copyLinkButton(share, look) {
            var $copy = window.$('<button type="button"></button>').addClass(copyLinkClasses(look)).text(_pk_translate('FeinwerkDashboardSharing_ShareCopyLink'));
            $copy.on('click', function () {
                var fieldId = newId();
                $status.find('.fwsh-linkField').remove();
                $copy.text(_pk_translate('FeinwerkDashboardSharing_ShareCopyLink')); // says "copied" only for this click
                var $field = window.$('<input type="text" class="fwsh-input" readonly />').attr('id', fieldId);
                var $box = window.$('<div class="fwsh-linkField"></div>')
                    .append(window.$('<label class="fwsh-label"></label>').attr('for', fieldId).text(_pk_translate('FeinwerkDashboardSharing_ShareLinkField'))).append($field);
                $status.append($box);
                copyText(recipientLink(window.location, share.idshare, share.idsite || currentIdSite()), $field).then(function (copied) {
                    if (!copied) { return; }
                    $box.remove();
                    // the shorter text must not draw Stop sharing under a second click
                    $copy.css('min-width', Math.ceil($copy.outerWidth()) + 'px').text(_pk_translate('FeinwerkDashboardSharing_ShareLinkCopied'));
                    announce(window.$('.fwsh-modal .fwsh-live'), _pk_translate('FeinwerkDashboardSharing_ShareLinkCopied'));
                    focusIn($copy);
                });
            });
            return $copy;
        }

        function renderOthers() {
            if (!shareKnown || shares === null) { return; }
            var list = otherShares(shares, existing, id, prefillFailed);
            $others.empty();
            list.forEach(function (s) {
                $others.append(shareRow(s, $message, function (gone) { focusAfterOthers = true; onUnshared(gone); refresh(); },
                    { $footer: $footer, busy: saving }));
            });
            $othersToggle.empty().append(window.$('<span class="fwsh-disclosureIcon" aria-hidden="true"></span>'))
                .append(window.$('<span></span>').text(_pk_translate('FeinwerkDashboardSharing_OtherShares', [String(list.length)])));
            if (list.length) {
                $othersToggle.show();
            } else {
                $othersToggle.hide().attr('aria-expanded', 'false');
                $others.hide();
            }
            // after a stopped share in the list: the focus stays in the dialog (the toggle, or Share when the list is gone)
            if (focusAfterOthers) {
                focusAfterOthers = false;
                if (list.length) { focusIn($othersToggle); } else { focusMain(); }
            }
            afterRedraw();
        }
        var focusAfterOthers = false;

        var newestShares = newestOnly();
        var newestShare = newestOnly();
        function loadShares() {
            var turn = newestShares();
            dsAjax('getMyShares', {}).then(turn(function (list) {
                shares = list || [];
                followShares(shares);
                renderOthers();
            }), turn(function () {
                // the list could not be loaded: say so where it would be, unfolded
                shares = null;
                $othersToggle.hide();
                showLoadError($others, function () { loadShares(); });
                $others.show();
                afterRedraw();
            }));
        }

        // after a save or a stopped share: the status line and the list from the server
        function refresh() {
            var turn = newestShare();
            dsAjax('getShareOfDashboard', { idDashboard: id }).then(turn(function (share) {
                takeShare(share);
                if (existing) { updateShareButton(); } else { notShared(); } // ended meanwhile
                prefillFailed = false;
                renderStatus();
                renderOthers();
                if (statusLead && $body[0]) { $body[0].scrollTop = 0; } // the confirmation stands at the top of the dialog
            }), turn(function () {
                // the save itself worked: its confirmation does not depend on the answer that should have led to it
                if (statusLead) { prefillFailed = false; showMessage($notice, statusLead); }
                renderStatus();
                renderOthers();
                if (statusLead && $body[0]) { $body[0].scrollTop = 0; } // the link's button stands at the top as well
            }));
            loadShares();
        }

        // footer
        var $footer = window.$('<div class="fwsh-footer"></div>');
        var $cancel = window.$('<button type="button" class="btn btn-outline fwsh-btn"></button>').text(_pk_translate('FeinwerkDashboardSharing_Cancel'));
        $cancel.on('click', closeModal);
        var $share = window.$('<button type="button" class="btn fwsh-btn fwsh-primary" disabled></button>').text(_pk_translate('FeinwerkDashboardSharing_ShareSubmit'));

        // No share (any more): sharing again needs no change first.
        function notShared() {
            statusLead = null;
            baseline = null;
            $share.text(_pk_translate('FeinwerkDashboardSharing_ShareSubmit'));
            updateShareButton();
        }

        function onUnshared(share) {
            if (share && share.iddashboard !== undefined) { markShared(share.iddashboard, false); }
            existing = shareAfterUnshare(existing, share);
            statusLead = null;
            if (!existing) { notShared(); }
            $cancel.text(_pk_translate('FeinwerkDashboardSharing_Close')); // done, nothing left to cancel
            showMessage($notice, stoppedText(share));
        }

        // to: who receives it (shareToAll, targets, usersOfSite), as sent to the server
        function save(to, updating) {
            setBusy(true);
            var sentName = $name.val();
            var sentKey = formKey(sentName, to.shareToAll, to.targets, to.usersOfSite); // what the server gets, not what the form shows later
            dsAjax('shareDashboard', { idDashboard: id },
                { name: sentName, shareToAll: to.shareToAll, targetLogins: to.targets.join(','), usersOfSite: to.usersOfSite }
            ).then(function (result) {
                existing = { idshare: result && result.idShare };
                if (prefillFailed) { prefillFailed = false; $status.empty(); } // what could not be read before is known now
                $share.text(_pk_translate('FeinwerkDashboardSharing_UpdateShareSubmit'));
                $cancel.text(_pk_translate('FeinwerkDashboardSharing_Close'));
                baseline = sentKey; // an edit made while the save was on its way stays a change
                setBusy(false);
                markShared(id, true);
                focusMain();
                // one box: the status line leads with the result, read out through the dialog's live region
                showMessage($notice, '');
                statusLead = updating ? _pk_translate('FeinwerkDashboardSharing_ShareUpdated')
                    : _pk_translate('FeinwerkDashboardSharing_ShareSaved', [_pk_translate('FeinwerkDashboardSharing_ImportButton')]);
                announce($body.closest('.fwsh-modal').find('.fwsh-live'), statusLead);
                refresh();
            }, function (xhr) {
                setBusy(false);
                showMessage($message, errorText('shareDashboard', xhr));
                focusMain();
            });
        }

        // An update that drops subscribers asks once, above the buttons, and says how many lose their updates.
        // The footer hides meanwhile, so there is one pair of buttons; Cancel (and Escape) goes back to the form.
        function confirmLosing(count, update) {
            if (!takeBackOpenQuestion()) { setBusy(false); return; }
            var $confirm = questionBox(_pk_translate('FeinwerkDashboardSharing_ShareUpdateLosing', [String(count)]), true)
                .addClass('fwsh-confirmFooter');
            var $yes = window.$('<button type="button" class="btn fwsh-btn fwsh-primary"></button>').text(_pk_translate('FeinwerkDashboardSharing_UpdateShareSubmit'));
            var $no = window.$('<button type="button" class="btn btn-outline fwsh-btn fwsh-confirmCancel"></button>').text(_pk_translate('FeinwerkDashboardSharing_Cancel'));
            onYes($yes, function () { $confirm.remove(); $footer.show(); update(); });
            $no.on('click', function () { $confirm.remove(); $footer.show(); setBusy(false); focusMain(); });
            $confirm.append($no).append($yes);
            $footer.hide().before($confirm);
            focusIn($no);
        }

        $share.on('click', function () {
            var usersOfSite = chosenSite();
            var targets = [];
            if ($users.is(':checked')) {
                var checked = [];
                $userList.find('.fwsh-userCb:checked').each(function () { checked.push(window.$(this).val()); });
                targets = collectTargets(checked, $logins.val());
                if (!targets.length) {
                    showMessage($message, _pk_translate('FeinwerkDashboardSharing_ShareNeedsTarget'));
                    // where the user can choose: the search, else the (opened) login field
                    if (search) { focusIn(search.$field); } else { showLogins(true); }
                    return;
                }
                if (tooManyTargets(targets)) {
                    showMessage($message, _pk_translate('FeinwerkDashboardSharing_ShareTooManyTargets', [String(MAX_TARGETS)]));
                    focusIn($all);
                    return;
                }
            }
            var to = { shareToAll: $all.is(':checked') ? 1 : 0, targets: targets, usersOfSite: usersOfSite };
            showMessage($message, '');
            showMessage($notice, '');
            if (statusLead) { statusLead = null; renderStatus(); }
            // always the server's answer first: it knows whether the dashboard is shared, also when the form does not
            setBusy(true);
            dsAjax('getSharePreview', { idDashboard: id, shareToAll: to.shareToAll, targetLogins: targets.join(','), usersOfSite: usersOfSite })
                .then(function (preview) {
                    if (!document.body.contains($body[0])) { return; } // cancelled or closed meanwhile: nothing is shared
                    var next = afterPreview(preview, existing);
                    if (next === 'reload') {
                        // read the share again and show it; the user checks it and clicks again
                        dsAjax('getShareOfDashboard', { idDashboard: id }).then(function (share) {
                            takeShare(share);
                            prefillFailed = false;
                            fillForm();
                            renderStatus();
                            renderOthers();
                            setBusy(false);
                            showMessage($message, _pk_translate('FeinwerkDashboardSharing_ShareAlreadyShared'));
                            focusMain();
                        }, function (xhr) {
                            setBusy(false);
                            showMessage($message, errorText('shareDashboard', xhr));
                            focusMain();
                        });
                        return;
                    }
                    if (next === 'error') {
                        setBusy(false);
                        showMessage($message, errorText('shareDashboard', null));
                        focusMain();
                        return;
                    }
                    if (next === 'ask') {
                        confirmLosing(preview.losingUpdates, function () { save(to, true); });
                        return;
                    }
                    save(to, next === 'update');
                }, function (xhr) {
                    setBusy(false);
                    showMessage($message, errorText('shareDashboard', xhr));
                    focusMain();
                });
        });
        $footer.append($cancel).append($share);
        $body.append($footer);
        loadShares();
        loadForm();
        // inside the dialog at once, on the part that loads; focusStart() moves on when it knows the dashboard
        $status.attr('tabindex', '-1');
        focusIn($status);
    }

    // The page's URL hash with the dashboard $id open (after subscribing, the new copy is shown).
    function hashForDashboard(hash, id) {
        var h = String(hash || '');
        if (/([#?&])subcategory=[^&]*/.test(h)) {
            return h.replace(/([#?&])subcategory=[^&]*/, '$1subcategory=' + id);
        }
        var base = h || '#?';
        var sep = /[?&]$/.test(base) ? '' : '&';
        var category = /([#?&])category=/.test(base) ? '' : 'category=Dashboard_Dashboard&';
        return base + sep + category + 'subcategory=' + id;
    }

    // ---- the link for the recipients ----------------------------------------------------------

    // It names the website that is open, so a recipient who may see that website lands on one with data.
    function recipientLink(location, idShare, idSite) {
        return location.origin + location.pathname + '?module=FeinwerkDashboardSharing&action=openShare&idShare=' + idShare
            + (idSite ? '&idSite=' + idSite : '');
    }

    // look: 'main' (the filled button right after sharing), 'button' (outlined, beside a form with its own main button) or
    // 'link' (in the status line at other times).
    function copyLinkClasses(look) {
        return { main: 'btn fwsh-btn fwsh-primary', button: 'btn btn-outline fwsh-btn', link: 'fwsh-linkButton' }[look] + ' fwsh-copyLink';
    }

    // ---- Administration, Shared dashboards (super users): every user's shares, and handing one over ----------------

    // The search of that list: part of the name, the owner, a recipient or the website.
    function matchesAnyShare(share, query) {
        return [share.name, share.owner, share.site_name].concat(share.targets || []).some(function (text) { return matchesSearch(text || '', query); });
    }

    // What has to be asked before a share is handed over: '' when nobody loses anything, null without a usable answer
    // from the server (then nothing is handed over).
    function handOverQuestion(preview) {
        if (!preview || !preview.idshare) { return null; }
        if (preview.ends) { return _pk_translate('FeinwerkDashboardSharing_HandOverEnds', [preview.new_owner]); }
        var losing = (preview.losingUpdates || 0) + (preview.losingOffer || 0);
        return losing > 0 ? _pk_translate('FeinwerkDashboardSharing_HandOverLosing', [String(losing), preview.new_owner]) : '';
    }

    // login: the one the server refused, '' when none was typed
    function handOverError(share, xhr, login) {
        var status = xhr && xhr.status;
        var name = String(login || '').toLowerCase();
        if (status === 404) { return _pk_translate('FeinwerkDashboardSharing_ErrorShareGone'); }
        if (status !== 400) { return _pk_translate('FeinwerkDashboardSharing_ShareError'); }
        if (name && name === String(share.owner).toLowerCase()) { return _pk_translate('FeinwerkDashboardSharing_HandOverIsOwner', [share.owner]); }
        if (share.idsite) { return _pk_translate('FeinwerkDashboardSharing_HandOverNeedsSiteUser', [siteLabel(share)]); }
        return name && name !== 'anonymous' ? _pk_translate('FeinwerkDashboardSharing_HandOverNoUser', [login]) : _pk_translate('FeinwerkDashboardSharing_HandOverNeedsUser');
    }

    // onDone(text): the share has a new owner, or it is gone (without a text)
    function openHandOverDialog(share, onDone) {
        var $body = openModal(_pk_translate('FeinwerkDashboardSharing_HandOverTitle', [share.name]));
        var $message = $body.data('fwshMessage');
        $body.append(window.$('<p class="fwsh-intro"></p>').text(_pk_translate('FeinwerkDashboardSharing_HandOverIntro', [share.owner])));
        var fieldId = newId();
        var listId = newId();
        var $login = window.$('<input type="text" class="fwsh-input" autocomplete="off" />').attr('id', fieldId).attr('list', listId);
        var $logins = window.$('<datalist></datalist>').attr('id', listId);
        $body.append(window.$('<label class="fwsh-label"></label>').attr('for', fieldId).text(_pk_translate('FeinwerkDashboardSharing_HandOverTo'))).append($login).append($logins);
        // suggestions only: any login can be typed, the server checks it
        dsAjax('getShareableUsers', {}).then(function (logins) {
            [window.piwik.userLogin].concat(logins || []).forEach(function (login) {
                if (login !== share.owner) { $logins.append(window.$('<option></option>').attr('value', login)); }
            });
        }, function () { /* the login can be typed */ });

        var $footer = window.$('<div class="fwsh-footer"></div>');
        var $cancel = window.$('<button type="button" class="btn btn-outline fwsh-btn"></button>').text(_pk_translate('FeinwerkDashboardSharing_Cancel')).on('click', closeModal);
        var $go = window.$('<button type="button" class="btn fwsh-btn fwsh-primary"></button>').text(_pk_translate('FeinwerkDashboardSharing_HandOver'));
        $body.append($footer.append($cancel).append($go));
        var busy = false;
        // closed while a request was on its way, and perhaps another dialog opened since: its answer has no dialog here
        function isOpen() { return document.body.contains($body[0]); }
        function done(text) {
            if (isOpen()) { closeModal(); }
            onDone(text);
        }
        function failed(xhr) {
            busy = false;
            if (!isOpen()) { return; }
            showMessage($message, handOverError(share, xhr, String($login.val() || '').trim()));
            focusIn($login);
        }
        function handOver(login) {
            dsAjax('handOverShare', {}, { idShare: share.idshare, newOwnerLogin: login }).then(function (result) {
                done(_pk_translate('FeinwerkDashboardSharing_HandOverDone', [share.name, (result && result.owner) || login]));
            }, function (xhr) {
                if (xhr && xhr.status === 404) { done(''); return; } // the share is gone: list again
                failed(xhr);
            });
        }
        function ask(text, login) {
            var $confirm = questionBox(text, true).addClass('fwsh-confirmFooter');
            var $no = window.$('<button type="button" class="btn btn-outline fwsh-btn fwsh-confirmCancel"></button>').text(_pk_translate('FeinwerkDashboardSharing_Cancel'));
            var $yes = window.$('<button type="button" class="btn fwsh-btn fwsh-primary"></button>').text(_pk_translate('FeinwerkDashboardSharing_HandOver'));
            function back() { $confirm.remove(); $footer.show(); $login.prop('disabled', false); }
            $no.on('click', function () { back(); busy = false; focusIn($login); });
            onYes($yes, function () { back(); handOver(login); });
            $login.prop('disabled', true); // the question is about this login
            $footer.hide().before($confirm.append($no).append($yes));
            focusIn($no);
        }
        function start() {
            var login = String($login.val() || '').trim();
            if (busy) { return; }
            showMessage($message, '');
            if (!login) { failed({ status: 400 }); return; }
            busy = true;
            dsAjax('getHandOverPreview', {}, { idShare: share.idshare, newOwnerLogin: login }).then(function (preview) {
                if (!isOpen()) { return; } // cancelled meanwhile: nothing is handed over
                var question = handOverQuestion(preview);
                if (question === null) { failed(null); return; }
                if (question) { ask(question, login); } else { handOver(login); }
            }, failed);
        }
        $go.on('click', start);
        $login.on('input', function () { showMessage($message, ''); });
        // Enter goes on to the button and does not press it: it may also take one of the browser's suggestions
        $login.on('keydown', function (e) { if (e.key === 'Enter' && !(e.originalEvent || e).isComposing) { e.preventDefault(); focusIn($go); } });
        focusIn($login);
    }

    // done: after a hand-over, the sentence to confirm above the list ('' for none); without it the page has just opened
    // query: what the search was filtered by before
    function loadAllShares($page, done, query) {
        var $done = window.$('<div class="alert alert-success" tabindex="-1"></div>').text(done || '').toggle(!!done);
        var $list = window.$('<div tabindex="-1"></div>').append(loadingHint());
        $page.empty().append($done).append($list);
        // the button that had the focus is gone: it goes on here, unless another dialog has it by now
        if (done !== undefined && !window.$('.fwsh-modal').length) { (done ? $done : $list)[0].focus(); }
        dsAjax('getAllShares', {}).then(function (shares) {
            $list.empty();
            if (!shares || !shares.length) {
                $list.append(window.$('<p class="fwsh-hint"></p>').text(_pk_translate('FeinwerkDashboardSharing_AdminNoShares')));
                return;
            }
            var titles = ['AdminDashboard', 'AdminOwner', 'AdminRecipients', 'AdminSubscribers'].map(function (key) { return _pk_translate('FeinwerkDashboardSharing_' + key); });
            var $head = window.$('<tr></tr>');
            titles.forEach(function (title) { $head.append(window.$('<th scope="col"></th>').text(title)); });
            $head.append(window.$('<th scope="col"></th>').append(window.$('<span class="fwsh-srOnly"></span>').text(_pk_translate('FeinwerkDashboardSharing_HandOver'))));
            var $rows = window.$('<tbody></tbody>');
            var search = null;
            shares.forEach(function (share) {
                var to = recipientsLabel(share);
                var nameId = newId();
                var $row = window.$('<tr class="fwsh-adminRow"></tr>').data('fwshShare', share);
                [share.name, share.owner, to.who, String(share.subscribers)].forEach(function (text, i) {
                    // the column's title goes along: on a phone each row stands as a block of its own
                    var $cell = window.$('<td></td>').attr('data-title', _pk_translate('FeinwerkDashboardSharing_AdminLabel', [titles[i]])).text(text);
                    if (i === 0) { $cell.attr('id', nameId); }
                    if (i === 2) { $cell.attr('title', to.all); }
                    $row.append($cell);
                });
                var $over = window.$('<button type="button" class="btn btn-outline fwsh-btn"></button>').attr('aria-describedby', nameId).text(_pk_translate('FeinwerkDashboardSharing_HandOver'));
                $over.on('click', function () { openHandOverDialog(share, function (text) { loadAllShares($page, text, search ? search.$field.val() : ''); }); });
                $rows.append($row.append(window.$('<td class="fwsh-adminAction"></td>').append($over)));
            });
            var $table = window.$('<table class="entityTable fwsh-adminTable"></table>').append(window.$('<thead></thead>').append($head)).append($rows);
            if (shares.length > SEARCH_FROM) {
                search = listSearch({
                    $list: $table,
                    items: '.fwsh-adminRow',
                    className: 'fwsh-adminSearch',
                    label: _pk_translate('FeinwerkDashboardSharing_ImportSearch', [String(shares.length)]),
                    emptyText: _pk_translate('FeinwerkDashboardSharing_ImportNoMatch'),
                    hideList: true,
                    match: function (el, query) { return matchesAnyShare(window.$(el).data('fwshShare'), query); }
                });
                $list.append(search.$wrap).append(search.$box);
            }
            $list.append($table);
            if (search && query) { search.$field.val(query); search.apply(); }
        }, function () {
            showLoadError($list, function () { loadAllShares($page, '', query); });
        });
    }

    // The share a link has led to: the server names it in the slot of the bar at the top, on one page only.
    function shareInSlot($slot) {
        var value = $slot && typeof $slot.attr === 'function' ? $slot.attr('data-fwsh-share') : null;
        return /^[1-9]\d*$/.test(String(value)) ? parseInt(value, 10) : null;
    }

    // What the page does with the server's answer: the import dialog with this share alone (the others on
    // request), the copy the user already has, or the dialog with a note. An unknown share and one that is not offered to
    // the user read the same.
    function afterShareLink(answer, xhr) {
        if (answer && answer.state === 'available') { return { first: answer.idshare, owner: answer.owner }; }
        if (answer && answer.state === 'subscribed') { return { copy: answer.iddashboard }; }
        if (answer && answer.state === 'own') { return { note: _pk_translate('FeinwerkDashboardSharing_LinkOwnShare') }; }
        return { note: _pk_translate(xhr && xhr.status === 404 ? 'FeinwerkDashboardSharing_LinkNotForYou' : 'FeinwerkDashboardSharing_ShareError') };
    }

    function openFromLink(idShare) {
        function go(next) {
            if (next.copy) { openDashboard(next.copy); return; }
            openAvailablePanel(next);
        }
        dsAjax('getShareForMe', { idShare: idShare }, null, true).then(function (answer) { go(afterShareLink(answer)); },
            function (xhr) { go(afterShareLink(null, xhr)); });
    }

    // Opens one of the user's dashboards with a new page load, so the menu lists it too.
    function openDashboard(id) {
        window.location.hash = hashForDashboard(window.location.hash, id);
        window.location.reload();
    }

    // Copies a text: the browser's clipboard where the page may use it (https), else through the given selected field.
    // Resolves with whether it worked.
    function copyText(text, $field) {
        function viaField() {
            $field.val(text);
            if ($field[0] && typeof $field[0].select === 'function') { $field[0].focus(); $field[0].select(); }
            try { return !!document.execCommand('copy'); } catch (e) { return false; }
        }
        if (window.isSecureContext && window.navigator && window.navigator.clipboard) {
            return window.navigator.clipboard.writeText(text).then(function () { return true; }, viaField);
        }
        return Promise.resolve(viaField());
    }

    var SUBSCRIBED_KEY = 'fwsh.subscribedDone'; // sessionStorage: the copy to greet after the reload
    // The copy just subscribed to: taken from sessionStorage once per page load and greeted in its notice for as
    // long as it stays open, however often the notice is built again (a reload can enter the dashboard twice).
    var greeting = null;
    // The same for a copy the user has just kept as an own dashboard.
    var KEPT_KEY = 'fwsh.keptDone';
    var kept = null;

    function takeStored(key) {
        try {
            var value = window.sessionStorage.getItem(key);
            if (value !== null) { window.sessionStorage.removeItem(key); }
            return value;
        } catch (e) { return null; }
    }

    function takeGreeting() {
        greeting = takeStored(SUBSCRIBED_KEY);
        kept = takeStored(KEPT_KEY);
    }

    // opts.first: the share a link led to, shown alone until the user asks for the others, opts.owner: who shares it;
    // opts.note: a sentence above the list
    function openAvailablePanel(opts) {
        opts = opts || {};
        var $body = openModal(importTitle(opts.first && opts.owner));
        var $message = $body.data('fwshMessage');
        if (opts.note) {
            $body.append(window.$('<div class="alert alert-info fwsh-linkNote"></div>').text(opts.note));
            announce(window.$('.fwsh-modal .fwsh-live'), opts.note);
        }
        $body.append(window.$('<p class="fwsh-intro fwsh-importIntro"></p>').text(_pk_translate('FeinwerkDashboardSharing_ImportIntro')).toggle(!opts.first));
        var $list = window.$('<div class="fwsh-availList"></div>');
        $body.append($list);
        var $footer = window.$('<div class="fwsh-footer"></div>');
        $footer.append(window.$('<button type="button" class="btn btn-outline fwsh-btn"></button>')
            .text(_pk_translate('FeinwerkDashboardSharing_Close')).on('click', closeModal));
        $body.append($footer);
        loadAvailableShares($list, $message, false, opts);
    }

    // The share a link led to comes first, the others keep their order.
    function linkedFirst(shares, first) {
        if (!first) { return shares; }
        var isFirst = function (s) { return String(s.idshare) === String(first); };
        return shares.filter(isFirst).concat(shares.filter(function (s) { return !isFirst(s); }));
    }

    // What the import dialog lists: the one share a link led to (single: others wait too, a button shows them), or all of
    // them. all: the user has asked for the others.
    function offeredShares(shares, first, all) {
        var rows = linkedFirst(shares, first);
        var single = !!first && !all && rows.length > 1 && String(rows[0].idshare) === String(first);
        var linked = !!first && !all && rows.length > 0 && String(rows[0].idshare) === String(first);
        return { rows: single ? rows.slice(0, 1) : rows, total: shares.length, single: single, linked: linked };
    }

    // The title of the import dialog: a link says who shares the dashboard it was sent for (owner), a list says what it is.
    function importTitle(owner) {
        return owner ? _pk_translate('FeinwerkDashboardSharing_LinkTitle', [owner]) : _pk_translate('FeinwerkDashboardSharing_SharedDashboards');
    }

    // Subscribe is the main action for the only dashboard and for the one a link led to. Under a note the link was not about
    // the dashboards listed: none of them is then.
    function isMainSubscribe(shares, share, opts) {
        return !opts.note && (shares.length === 1 || (!!opts.first && String(share.idshare) === String(opts.first)));
    }

    // The import dialog without anything to import: whoever never had a copy is not sent to look for one in the menu.
    function noSharesText(linked, known) {
        return _pk_translate(known && !Object.keys(linked || {}).length ? 'FeinwerkDashboardSharing_NoSharesYet' : 'FeinwerkDashboardSharing_NoAvailableShares');
    }

    // takeFocus: the list is read again after a failed subscribe, the focus goes back into it; opts: see openAvailablePanel()
    function loadAvailableShares($list, $message, takeFocus, opts) {
        opts = opts || {};
        $list.empty();
        $list.append(loadingHint());
        // the dialog may be closed, and another one open, when the answer arrives
        function gone() { return !!$list[0] && !!document.body && !document.body.contains($list[0]); }
        dsAjax('getAvailableShares', {}).then(function (shares) {
            setWaiting(shares ? shares.length : 0);
            if (gone()) { return; }
            $list.empty();
            if (!shares || !shares.length) {
                sayWhat(null, false); // nothing to subscribe to: no call to do it
                $list.append(window.$('<div class="fwsh-hint fwsh-noShares"></div>').text(noSharesText(FeinwerkDashboardSharing.linkedDashboards, markersKnown)));
                focusFooterClose(takeFocus);
                return;
            }
            showOffered(shares, false);
        }, function () {
            if (gone()) { return; }
            showLoadError($list, function () { loadAvailableShares($list, $message, true, opts); });
            // on Try again, unless the user has moved on (Enter must not close the panel by surprise)
            if (takeFocus || (document.activeElement && window.$(document.activeElement).hasClass('fwsh-modalClose'))) {
                focusIn($list.find('.fwsh-retry'));
            }
        });

        // The dialog's title, and the general sentence below it: a link's dashboard needs only its own (see importTitle)
        function sayWhat(owner, intro) {
            window.$('.fwsh-modal .fwsh-modalTitle').text(importTitle(owner));
            window.$('.fwsh-modal .fwsh-importIntro').toggle(intro);
        }

        function showOffered(shares, all) {
            var offered = offeredShares(shares, opts.first, all);
            var search = null;
            var $count = null;
            var hintId = newId();
            $list.empty();
            sayWhat(offered.linked ? offered.rows[0].owner : null, !offered.linked);
            if (offered.linked) {
                // the link's dashboard alone: nothing to count or to search
            } else if (shares.length > SEARCH_FROM) {
                // a long list: the search (name or owner) says how many there are
                search = listSearch({
                    $list: $list,
                    items: '.fwsh-availRow',
                    className: 'fwsh-availSearch',
                    label: _pk_translate('FeinwerkDashboardSharing_ImportSearch', [String(shares.length)]),
                    emptyText: _pk_translate('FeinwerkDashboardSharing_ImportNoMatch'),
                    match: function (el, query) { return matchesShare(window.$(el).data('fwshShare'), query); }
                });
                $list.append(search.$wrap).append(search.$box);
            } else {
                $count = window.$('<p class="fwsh-intro fwsh-availCount"></p>').attr('tabindex', '-1').text(importCountText(shares.length));
                $list.append($count);
            }
            offered.rows.forEach(function (s) {
                var $row = window.$('<div class="fwsh-shareRow fwsh-availRow"></div>').data('fwshShare', s);
                // the name and, below it, who shares it: a long name gives way, the owner stays readable
                var sharedBy = _pk_translate('FeinwerkDashboardSharing_SharedBy', [s.owner]);
                var nameId = newId();
                var $rowName = window.$('<span class="fwsh-shareName"></span>').attr('id', nameId)
                    .append(window.$('<span class="fwsh-availName"></span>').attr('title', s.name).text(s.name));
                if (!offered.linked) { $rowName.append(window.$('<span class="fwsh-availOwner"></span>').attr('title', sharedBy).text(sharedBy)); } // else the title says it
                $row.append($rowName);
                // a filled button only when it is the only one or the one a link led to (one main action per dialog)
                var $sub = window.$(isMainSubscribe(shares, s, opts) ? '<button type="button" class="btn fwsh-btn fwsh-primary"></button>'
                    : '<button type="button" class="btn btn-outline fwsh-btn"></button>').text(_pk_translate('FeinwerkDashboardSharing_Subscribe'));
                $sub.attr('aria-describedby', offered.linked ? nameId + ' ' + hintId : nameId);
                $sub.on('click', function () {
                    showMessage($message, '');
                    $sub.prop('disabled', true);
                    dsAjax('subscribeToShare', {}, { idShare: s.idshare }).then(function (result) {
                        closeModal();
                        // open the new copy; the reload lets the menu list it, the copy's notice then confirms
                        var copy = result && result.idDashboard;
                        if (copy) {
                            try { window.sessionStorage.setItem(SUBSCRIBED_KEY, String(copy)); } catch (e) { /* no storage */ }
                            openDashboard(copy);
                            return;
                        }
                        window.location.reload();
                    }, function (xhr) {
                        $sub.prop('disabled', false);
                        showMessage($message, errorText('subscribeToShare', xhr));
                        if (xhr && xhr.status === 404) { loadAvailableShares($list, $message, true, { note: opts.note }); return; } // the share is gone: list again
                        focusIn($sub);
                    });
                });
                $row.append($sub);
                $list.append($row);
            });
            if (offered.linked) {
                $list.append(window.$('<p class="fwsh-hint fwsh-linkHint"></p>').attr('id', hintId).text(_pk_translate('FeinwerkDashboardSharing_LinkCopyHint')));
            }
            if (offered.single) {
                var $showAll = window.$('<button type="button" class="fwsh-linkButton fwsh-availShowAll"></button>')
                    .text(_pk_translate('FeinwerkDashboardSharing_ImportShowAll', [String(offered.total)]));
                $showAll.on('click', function () { showMessage($message, ''); showOffered(shares, true); });
                $list.append($showAll);
            }
            if (all) {
                // the button is gone: to the start of the list, never onto a Subscribe button, which a held Enter would press
                if (search && window.innerWidth > 600) { focusIn(search.$field); return; }
                if (!$count) { announce(window.$('.fwsh-modal .fwsh-live'), importCountText(shares.length)); }
                focusIn($count || $list.find('.fwsh-availRow').first().attr('tabindex', '-1'));
                return;
            }
            if (opts.note) { focusFooterClose(takeFocus); return; }
            // into the list, unless the user has moved on from the dialog's start (the close button)
            if (takeFocus || (document.activeElement && window.$(document.activeElement).hasClass('fwsh-modalClose'))) {
                // the search on a wide screen; on a phone the first row (a search field would open the keyboard)
                focusIn(search && window.innerWidth > 600 ? search.$field : $list.find('button').first());
            }
        }
    }

    // Nothing to choose in the import dialog: the focus moves from the x to the footer's Close (Enter closes), unless
    // the user has moved on.
    function focusFooterClose(force) {
        if (force || (document.activeElement && window.$(document.activeElement).hasClass('fwsh-modalClose'))) {
            focusIn(window.$('.fwsh-modal .fwsh-footer .fwsh-btn').first());
        }
    }

    // A button in Matomo's own top-control markup (as Dashboard.DashboardSettings, "Manage Dashboard"), so it looks like
    // the controls next to it in light and dark mode. a.title, not button.title: Matomo 5.0 styles only span and a.
    function makeTopControl(linkClass, iconClass, label, tooltip, onClick) {
        var $ctrl = window.$('<div class="piwikSelector borderedControl piwikTopControl fwsh-topControl"></div>');
        // tabindex 4 as Matomo's own top controls (site, date, segment, Manage Dashboard), so Tab reaches them before the menu
        var $link = window.$('<a href="javascript:;" role="button" class="title" tabindex="4"></a>').addClass(linkClass).attr('title', tooltip)
            .data('fwshLabel', label).data('fwshTooltip', tooltip);
        $link.append(window.$('<span class="icon icon-fixed fwsh-topControlIcon" aria-hidden="true"></span>').addClass(iconClass));
        $link.append(window.$('<span class="fwsh-topControlText"></span>').text(label));
        $link.append(window.$('<span class="fwsh-topControlCount" aria-hidden="true"></span>')); // see labelImportButton()
        $link.on('click', function (e) { e.preventDefault(); e.stopPropagation(); onClick(); });
        // a link with the role of a button also opens with the space bar
        $link.on('keydown', function (e) {
            if (e.key === ' ' || e.keyCode === 32) { e.preventDefault(); onClick(); }
        });
        $ctrl.append($link);
        return $ctrl;
    }

    // Compact top bar: when Matomo's top bar would otherwise need another row, a button shows only its icon; the label
    // stays for screen readers (visually hidden) and leads the tooltip. Which buttons give way decides the shared
    // javascripts/fwtopbar.js (the same file in FeinwerkDashboardSegment, whose button goes first): both plugins register
    // each button there (see registerTopBar), so they also give way together when only all of them save the row.
    // level 0: the full label; 1: the short label ("Share", "Import"); 2: the icon only. From level 1 on the tooltip
    // leads with the full label.
    function setCompact($controls, level) {
        $controls.toggleClass('fwsh-topControl--compact', level === 2);
        $controls.find('a.title').each(function () {
            var $a = window.$(this);
            var full = $a.data('fwshLabel');
            $a.find('.fwsh-topControlText').text(level === 1 ? ($a.data('fwshShort') || full) : full);
            $a.attr('title', level > 0 ? full + '\n' + $a.data('fwshTooltip') : $a.data('fwshTooltip'));
        });
    }

    // What the four steps of the top-bar fit mean for the two buttons. Import gives way first (short label, then icon);
    // Share never shows less than Import: its steps take Import along.
    function topBarLevels(steps) {
        steps = steps || {};
        var share = steps.shareIcon ? 2 : (steps.shareShort ? 1 : 0);
        var own = steps.importIcon ? 2 : (steps.importShort ? 1 : 0);
        return { share: share, import: Math.max(own, share) };
    }

    // Two steps per button, in turn with Dashboard Segment's own (10, 30, 40): first the short labels, Import (15) before
    // Share (17); the icons, Import (32) before Share (35), normally after Segment's label is short as well (30). Share never
    // shows less than Import: its steps take Import along, also when the fit takes back Import's own step because Share's
    // alone saves the row.
    var compactSteps = {};
    function applyTopBar() {
        var levels = topBarLevels(compactSteps);
        var control = function (link) { return window.$(TOP_SLOT).find(link).closest('.fwsh-topControl'); };
        setCompact(control('.fwsh-shareLink'), levels.share);
        setCompact(control('.fwsh-availLink'), levels.import);
    }
    function registerTopBar() {
        var fit = window.fwTopBar;
        if (!fit || typeof fit.register !== 'function') { return; }
        compactSteps = {};
        // one registration per step and element (the fit keeps one per element): the link for the short label, the
        // control for the icon
        [['importShort', '.fwsh-availLink', 15, false], ['shareShort', '.fwsh-shareLink', 17, false],
            ['importIcon', '.fwsh-availLink', 32, true], ['shareIcon', '.fwsh-shareLink', 35, true]].forEach(function (step) {
            var $link = window.$(TOP_SLOT).find(step[1]);
            var $el = step[3] ? $link.closest('.fwsh-topControl') : $link;
            if (!$el.length || !$el[0]) { return; }
            fit.register({ el: $el[0], order: step[2], set: function (on) { compactSteps[step[0]] = !!on; applyTopBar(); } });
        });
        fitTopBar();
    }

    // Fits the bar now instead of a moment later (the shared fit waits for changes to settle): new or changed labels
    // would otherwise show in a second row first.
    function fitTopBar() {
        var fit = window.fwTopBar;
        if (fit && typeof fit.fit === 'function') { fit.fit(); }
    }

    // Share's label and tooltip: on a shared dashboard it reads "Shared", so the state shows without opening the dialog.
    function shareButtonTexts(shared) {
        return shared
            ? { label: _pk_translate('FeinwerkDashboardSharing_ShareButtonShared'), short: _pk_translate('FeinwerkDashboardSharing_ShareButtonShared'), tooltip: _pk_translate('FeinwerkDashboardSharing_ShareButtonSharedTooltip') }
            : { label: _pk_translate('FeinwerkDashboardSharing_ShareButton'), short: _pk_translate('FeinwerkDashboardSharing_ShareSubmit'), tooltip: _pk_translate('FeinwerkDashboardSharing_ShareButtonTooltip') };
    }

    function labelShareButton() {
        var $link = window.$(TOP_SLOT).find('.fwsh-shareLink');
        if (!$link.length) { return; }
        var id = currentDashboardId();
        var texts = shareButtonTexts(id !== null && Object.prototype.hasOwnProperty.call(FeinwerkDashboardSharing.sharedDashboards, id));
        $link.data('fwshLabel', texts.label).data('fwshShort', texts.short).data('fwshTooltip', texts.tooltip);
        setCompact($link.closest('.fwsh-topControl'), topBarLevels(compactSteps).share);
    }

    // Import's label and tooltip: it says how many dashboards shared with the user wait to be imported. `count` stands
    // beside the icon where the bar has no room for a label.
    function importButtonTexts(waiting) {
        if (!waiting) {
            return { label: _pk_translate('FeinwerkDashboardSharing_ImportButton'), short: _pk_translate('FeinwerkDashboardSharing_ImportButtonShort'), tooltip: _pk_translate('FeinwerkDashboardSharing_ImportButtonTooltip'), count: '' };
        }
        // a list of its own for each text: Matomo's _pk_translate() changes the one it gets
        var count = String(waiting);
        return { label: _pk_translate('FeinwerkDashboardSharing_ImportButtonWaiting', [count]), short: _pk_translate('FeinwerkDashboardSharing_ImportButtonShortWaiting', [count]), tooltip: _pk_translate('FeinwerkDashboardSharing_ImportButtonWaitingTooltip', [count]), count: count };
    }

    function labelImportButton() {
        var $link = window.$(TOP_SLOT).find('.fwsh-availLink');
        if (!$link.length) { return; }
        var texts = importButtonTexts(FeinwerkDashboardSharing.waiting);
        $link.data('fwshLabel', texts.label).data('fwshShort', texts.short).data('fwshTooltip', texts.tooltip);
        $link.find('.fwsh-topControlCount').text(texts.count);
        setCompact($link.closest('.fwsh-topControl'), topBarLevels(compactSteps).import);
    }

    // The server's count, or the list the import dialog has just read. A longer label may need the bar's fit again.
    function setWaiting(count) {
        count = Number(count) || 0;
        if (count === FeinwerkDashboardSharing.waiting) { return; }
        FeinwerkDashboardSharing.waiting = count;
        labelImportButton();
        fitTopBar();
    }

    // The share and import buttons, while a dashboard of the user's own or a synced copy is open. This plugin owns them, so they work with
    // or without FeinwerkDashboardSegment installed (whose button sits right before them in the bar).
    // Which buttons the bar gets: Share and Import on an own dashboard; on a synced copy Import only (sharing a copy is
    // not possible, importing another dashboard is).
    function topControlsFor(onCopy) {
        return onCopy ? ['import'] : ['share', 'import'];
    }

    function injectShareControls() {
        var id = currentDashboardId();
        if (id === null) { return; }
        var onCopy = !!FeinwerkDashboardSharing.readOnly && id === copyDashboardId;
        var onOwn = !FeinwerkDashboardSharing.readOnly && id === editableDashboardId;
        if (!onCopy && !onOwn) { return; }
        if (window.$(onCopy ? '.fwsh-availLink' : '.fwsh-shareLink').length) { return; }
        var controls = topControlsFor(onCopy);
        var $slot = window.$(TOP_SLOT);
        if ($slot.length) {
            if (controls.indexOf('share') !== -1) {
                $slot.append(makeTopControl('fwsh-shareLink', 'icon-export', _pk_translate('FeinwerkDashboardSharing_ShareButton'),
                    _pk_translate('FeinwerkDashboardSharing_ShareButtonTooltip'), openShareDialog));
            }
            $slot.append(makeTopControl('fwsh-availLink', 'icon-download', _pk_translate('FeinwerkDashboardSharing_ImportButton'),
                _pk_translate('FeinwerkDashboardSharing_ImportButtonTooltip'), openAvailablePanel));
            compactSteps = {};
            labelShareButton();
            labelImportButton();
            registerTopBar();
            return;
        }
    }

    function removeLinkedBanner() { window.$('#fwshLinked').remove(); }

    // The page URL with the user's first dashboard (id 1: always there, stored or Matomo's built-in default) in place
    // of the current one. Reloading on a removed copy makes Matomo switch dashboards right after loading, which aborts
    // its widget list request ("Loading widget metadata was aborted").
    function firstDashboardUrl(href) {
        return String(href).replace(/([#&?]subcategory=)\d+(?=&|$)/g, function (match, prefix) { return prefix + '1'; });
    }

    function reloadOnFirstDashboard() {
        var url = firstDashboardUrl(window.location.href);
        if (url !== window.location.href && window.history && window.history.replaceState) {
            window.history.replaceState(window.history.state, '', url);
        }
        window.location.reload();
    }

    function keepCopyQuestion(owner, notUpdated) {
        return notUpdated || !owner ? _pk_translate('FeinwerkDashboardSharing_KeepCopyConfirmNotUpdated')
            : _pk_translate('FeinwerkDashboardSharing_KeepCopyConfirm', [owner]);
    }

    // The text of a copy's notice: synced (false), or why it is not updated any more.
    function noticeKey(reason) {
        if (!reason) { return 'FeinwerkDashboardSharing_SyncedNotice'; }
        return reason === 'no_website_access' ? 'FeinwerkDashboardSharing_CopyNotUpdatedNoticeSite' : 'FeinwerkDashboardSharing_CopyNotUpdatedNotice';
    }

    // A question in the copy's notice, in place of its links. o: text, yes (the button), danger, send() (the request) and
    // done(gone) (after it; gone: the server knows no such copy any more, 404).
    function askInNotice($notice, $links, $opener, $msg, o) {
        $links.hide();
        $msg.text('');
        var $confirm = questionBox(o.text, false);
        // a question about ending something is a warning; taken back, the notice is an information again
        $notice.removeClass('alert-info').addClass('alert-warning');
        function back() {
            $confirm.remove();
            $notice.removeClass('alert-warning').addClass('alert-info');
            $links.show();
        }
        var $yes = window.$('<button type="button" class="btn btn-outline fwsh-btn"></button>').addClass(o.danger ? 'fwsh-btnDanger' : '').text(o.yes);
        var $no = window.$('<button type="button" class="btn btn-outline fwsh-btn fwsh-confirmCancel"></button>').text(_pk_translate('FeinwerkDashboardSharing_Cancel'));
        $no.on('click', function () {
            back();
            focusIn($opener);
        });
        // Escape takes the question back, as in the dialogs; not while its request runs
        $confirm.on('keydown', function (e) {
            if ((e.key === 'Escape' || e.keyCode === 27) && !$no.prop('disabled')) {
                e.preventDefault();
                e.stopPropagation();
                $no.trigger('click');
            }
        });
        onYes($yes, function () {
            $yes.prop('disabled', true);
            $no.prop('disabled', true);
            o.send().then(function () { o.done(false); }, function (xhr) {
                if (xhr && xhr.status === 404) { o.done(true); return; }
                back();
                $msg.text(errorText('unsubscribe', xhr));
                focusIn($opener);
            });
        });
        $confirm.append($no).append($yes);
        $links.after($confirm);
        focusIn($no);
    }

    // A copy that has just become an own dashboard says so once, in the notice's place, until the user leaves it.
    function showKeptNotice(id) {
        if (kept === null || kept !== String(id) || window.$('#fwshLinked').length) { return; }
        var $area = window.$('#dashboardWidgetsArea');
        if (!$area.length) { return; }
        var $b = window.$('<div id="fwshLinked" class="alert alert-success fwsh-linked" role="status"></div>');
        $area.before($b);
        announce($b, _pk_translate('FeinwerkDashboardSharing_KeepCopyDone'));
    }

    // The notice of the confirmed copy, also when Matomo has built the widget area again.
    function showLinkedBanner() {
        var owner = FeinwerkDashboardSharing.linkedOwner;
        removeLinkedBanner();
        var $area = window.$('#dashboardWidgetsArea');
        if (!$area.length) { return; }
        // Matomo's own info notice (light and dark)
        var $b = window.$('<div id="fwshLinked" class="alert alert-info fwsh-linked"></div>');
        // empty at first: a screen reader reads out what comes into it once it is on the page
        var $done = window.$('<span class="fwsh-linkedDone" role="status"></span>');
        $b.append($done);
        $b.append(window.$('<span class="fwsh-linkedText"></span>').text(
            _pk_translate(noticeKey(copyNotUpdated), [owner || '?'])));
        var $msg = window.$('<span class="fwsh-linkedMessage" role="alert"></span>');
        var id = currentDashboardId();
        // Two ways out of a copy, each asks once: keep it as an own dashboard, or remove it.
        var $keep = window.$('<button type="button" class="fwsh-linkButton fwsh-keepCopy"></button>').text(_pk_translate('FeinwerkDashboardSharing_KeepCopy'));
        var $unsub = window.$('<button type="button" class="fwsh-linkButton fwsh-unsubscribe"></button>').text(_pk_translate('FeinwerkDashboardSharing_Unsubscribe'));
        var $links = window.$('<span class="fwsh-linkedActions"></span>').append($keep).append(document.createTextNode(' ')).append($unsub);
        $keep.on('click', function () {
            askInNotice($b, $links, $keep, $msg, {
                text: keepCopyQuestion(owner, copyNotUpdated),
                yes: _pk_translate('FeinwerkDashboardSharing_KeepCopyConfirmButton'),
                send: function () { return dsAjax('keepCopy', {}, { idDashboard: id }); },
                done: function (gone) {
                    // loaded again as an own dashboard: Matomo and other plugins start with it unlocked. Nothing to
                    // confirm when it was no copy any more (unsubscribed in another tab, or no longer shared).
                    if (!gone) { try { window.sessionStorage.setItem(KEPT_KEY, String(id)); } catch (e) { /* no storage */ } }
                    window.location.reload();
                }
            });
        });
        $unsub.on('click', function () {
            askInNotice($b, $links, $unsub, $msg, {
                // a copy that is not updated any more cannot be imported again either: the question says so
                text: _pk_translate(copyNotUpdated ? 'FeinwerkDashboardSharing_UnsubscribeConfirmNotUpdated' : 'FeinwerkDashboardSharing_UnsubscribeConfirm'),
                yes: _pk_translate('FeinwerkDashboardSharing_UnsubscribeConfirmButton'),
                danger: true,
                send: function () { return dsAjax('unsubscribe', {}, { idDashboard: id }); },
                done: reloadOnFirstDashboard
            });
        });
        $b.append(document.createTextNode(' ')).append($links).append($msg);
        $area.before($b);
        if (greeting !== null && greeting === String(currentDashboardId())) {
            announce($done, _pk_translate('FeinwerkDashboardSharing_SubscribedDone') + ' ');
        }
    }

    // Entry point for (re)entering a dashboard: subscribed/linked dashboards auto-sync from source.
    // `attempt`: the number of earlier requests for this dashboard whose answer was lost (0 when entering it).
    function enterDashboard(attempt) {
        var id = currentDashboardId();
        var round = ++linkInfoRound;
        attempt = typeof attempt === 'number' ? attempt : 0;
        editableDashboardId = null;
        copyDashboardId = null;
        if (id === null) {
            FeinwerkDashboardSharing.readOnly = false;
            setReadOnlyMarker(false);
            removeLinkedBanner();
            return;
        }
        // No answer, or a failed request: as before, an unknown state counts as the user's own dashboard.
        function showAsOwn() {
            editableDashboardId = id;
            FeinwerkDashboardSharing.readOnly = false;
            setReadOnlyMarker(false);
            removeLinkedBanner(); // a copy's banner left from the dashboard before
            showKeptNotice(id);
            injectShareControls();
        }
        // still this round, on this dashboard (the user has not moved on, no newer request was sent)
        function current() { return round === linkInfoRound && currentDashboardId() === id; }
        function onLost() {
            if (!current()) { return; }
            if (attempt >= LINK_INFO_RETRY_DELAYS.length) { showAsOwn(); return; }
            // after Matomo's abort pass (a request sent from inside it would be aborted by the same pass)
            window.setTimeout(function () {
                if (current()) { enterDashboard(attempt + 1); }
            }, LINK_INFO_RETRY_DELAYS[attempt]);
        }
        requestLinkInfo(id, onLost).then(function (info) {
            if (!current()) { return; } // the user has moved on, or a newer request answers for this dashboard
            markLinked(id, info && info.linked ? (info.owner || '') : null);
            if (info && info.linked) {
                FeinwerkDashboardSharing.readOnly = true;
                FeinwerkDashboardSharing.linkedOwner = info.owner || '';
                setReadOnlyMarker(true);
                removeShareControls();
                copyDashboardId = id;
                copyNotUpdated = info.active === false && info.owner ? info.reason || 'no_common_website' : false;
                showLinkedBanner();
                injectShareControls(); // Import only
                if (copyNotUpdated) { return; } // the server would refuse to sync it
                // Every visit brings the copy up to date, one request at a time per copy; once per page load where
                // Dashboard Segment needs a new drawing after each sync (each sync would draw the copy twice).
                var syncState = FeinwerkDashboardSharing.synced[id];
                if (syncState !== 'pending' && !(syncState === 'done' && segmentNeedsRedraw())) {
                    FeinwerkDashboardSharing.synced[id] = 'pending';
                    dsAjax('syncLinkedDashboard', {}, { idDashboard: id }, true).then(function (result) {
                        FeinwerkDashboardSharing.synced[id] = 'done';
                        if (currentDashboardId() !== id) { return; } // left meanwhile: the next visit loads the new layout
                        if (!result || !result.synced) { return; }
                        // Drawn again when the layout changed (a server that does not say so: changed), and where
                        // Dashboard Segment needs it: it reloads its widget settings on fwsh:synced, and only a new
                        // drawing shows them.
                        var redraw = result.changed !== false || segmentNeedsRedraw();
                        if (redraw) { reloadDashboardArea(id); }
                        // The server replaced the copy's per-widget overrides: let other plugins that loaded them for
                        // this page (FeinwerkDashboardSegment) read them again.
                        window.$(document).trigger('fwsh:synced', [id, redraw]);
                    }, function () { delete FeinwerkDashboardSharing.synced[id]; }); // not synced: the next visit asks again
                }
            } else {
                showAsOwn();
            }
        }, function () {
            if (!current()) { return; }
            showAsOwn();
        });
    }

    // ---- "shared" marker on dashboard tabs --------------------------------------------------

    // Links to the user's dashboards in Matomo's reporting menu (desktop + mobile; not the site selector, whose links
    // point to the same dashboards on other sites).
    var DASHBOARD_MENU_LINKS = '#secondNavBar .reportingMenu a[href*="category=Dashboard_Dashboard"]';

    // Dashboard id a menu link opens (category=Dashboard_Dashboard&subcategory=<id> in its hash), or null.
    function menuLinkDashboardId(href) {
        href = String(href || '');
        if (!/[?#&]category=Dashboard_Dashboard(&|$)/.test(href)) { return null; }
        var m = /[?#&]subcategory=(\d+)(&|$)/.exec(href);
        return m ? m[1] : null;
    }

    // What a dashboard's menu link shows: 'copy' (a synced copy, with its owner), 'shared' (one of the user's own that
    // they share) or null. A copy wins: old data may hold a share of a copy.
    function markerKind(id, linked, shared) {
        if (id === null) { return null; }
        if (Object.prototype.hasOwnProperty.call(linked, id)) { return 'copy'; }
        return Object.prototype.hasOwnProperty.call(shared, id) ? 'shared' : null;
    }

    function decorateTabs() {
        var linked = FeinwerkDashboardSharing.linkedDashboards;
        var shared = FeinwerkDashboardSharing.sharedDashboards;
        window.$(DASHBOARD_MENU_LINKS).each(function () {
            var $a = window.$(this);
            var id = menuLinkDashboardId($a.attr('href'));
            var kind = markerKind(id, linked, shared);
            var $icon = $a.find('.fwsh-sharedTabIcon');
            var has = $icon.length ? ($icon.hasClass('fwsh-ownShared') ? 'shared' : 'copy') : null;
            var title = kind === 'copy' ? _pk_translate('FeinwerkDashboardSharing_SyncedBadge', [linked[id] || '?'])
                : _pk_translate('FeinwerkDashboardSharing_SharedByYouBadge');
            if (kind === has && (!kind || $a.attr('title') === title)) { return; }
            // a marker that no longer fits (a stopped share, a new dashboard with a removed copy's id) goes with its tooltip
            $icon.remove();
            $a.find('.fwsh-tabMarkerText').remove();
            if (kind === null) { $a.removeAttr('title'); return; }
            // the icon is decoration; screen readers get its meaning as text
            $a.append(window.$('<span class="fwsh-sharedTabIcon" aria-hidden="true"></span>')
                .addClass(kind === 'copy' ? 'icon-users' : 'icon-export fwsh-ownShared'));
            $a.append(window.$('<span class="fwsh-srOnly fwsh-tabMarkerText"></span>').text(', ' + title));
            $a.attr('title', title);
        });
    }

    // What the share dialog has just changed: the menu and Share's label follow without a reload. A menu answer that
    // comes later is older than that and no longer replaces the list.
    var sharedFromDialog = false;
    function markShared(id, on) {
        var key = String(id);
        var shared = FeinwerkDashboardSharing.sharedDashboards;
        if (on) { shared[key] = true; } else { delete shared[key]; }
        sharedFromDialog = true;
        decorateTabs();
        labelShareButton();
    }

    // The user's shares as the dialog has just read them (getMyShares) are the whole list: a dashboard that still has
    // another share (older versions left some twice) keeps its marker after one of them is stopped.
    function followShares(list) {
        var shared = {};
        (list || []).forEach(function (s) { shared[String(s.iddashboard)] = true; });
        FeinwerkDashboardSharing.sharedDashboards = shared;
        sharedFromDialog = true;
        decorateTabs();
        labelShareButton();
    }

    // What getLinkInfo has just said about a dashboard corrects the marker list read at page load.
    function markLinked(id, owner) {
        var key = String(id);
        var linked = FeinwerkDashboardSharing.linkedDashboards;
        var had = Object.prototype.hasOwnProperty.call(linked, key);
        if (owner === null && had) { delete linked[key]; } else if (owner !== null && (!had || linked[key] !== owner)) { linked[key] = owner; } else { return; }
        decorateTabs();
    }

    // The marker belongs to Matomo's reporting menu; admin pages and embedded dashboards have none.
    function hasDashboardMenu() {
        return !!(document.querySelector && document.querySelector('#secondNavBar.Menu--dashboard'));
    }

    var markersKnown = false; // the page's request has answered: linkedDashboards is the whole list

    // The user's synced copies and shared dashboards and the number of those that wait for them, in one request per page.
    function loadMenuMarkers() {
        dsAjax('getMenuMarkers', {}).then(function (markers) {
            var map = {};
            ((markers && markers.copies) || []).forEach(function (d) { map[String(d.iddashboard)] = d.owner; });
            FeinwerkDashboardSharing.linkedDashboards = map;
            if (!sharedFromDialog) {
                var shared = {};
                ((markers && markers.shared) || []).forEach(function (id) { shared[String(id)] = true; });
                FeinwerkDashboardSharing.sharedDashboards = shared;
            }
            markersKnown = true;
            window.$('.fwsh-modal .fwsh-noShares').text(noSharesText(map, true)); // in an import dialog that is open already
            decorateTabs();
            labelShareButton();
            setWaiting(markers && markers.waiting);
        }, function () {});
    }

    // The menu is built/rebuilt asynchronously (Vue); watch it and (re)apply the marker.
    function watchTabs(retries) {
        var menu = document.getElementById('secondNavBar');
        if (menu && window.MutationObserver) {
            decorateTabs();
            new window.MutationObserver(function () { decorateTabs(); })
                .observe(menu, { childList: true, subtree: true });
            return;
        }
        if ((retries || 0) < 40) {
            window.setTimeout(function () { watchTabs((retries || 0) + 1); }, 250);
        }
    }

    // Expose helpers (also used by tests/jsSmoke.js).
    FeinwerkDashboardSharing.setReadOnlyMarker = setReadOnlyMarker;
    FeinwerkDashboardSharing.enterDashboard = enterDashboard;
    FeinwerkDashboardSharing.menuLinkDashboardId = menuLinkDashboardId;
    FeinwerkDashboardSharing.dashboardMenuLinks = DASHBOARD_MENU_LINKS;
    FeinwerkDashboardSharing.currentDashboardName = currentDashboardName;
    FeinwerkDashboardSharing.openShareDialog = openShareDialog;
    FeinwerkDashboardSharing.openAvailablePanel = openAvailablePanel;
    FeinwerkDashboardSharing.injectShareControls = injectShareControls;
    FeinwerkDashboardSharing.errorText = errorText;
    FeinwerkDashboardSharing.settleWhenLost = settleWhenLost;
    FeinwerkDashboardSharing.reloadDashboardArea = reloadDashboardArea;
    FeinwerkDashboardSharing.statusTone = statusTone;
    FeinwerkDashboardSharing.statusKind = statusKind;
    FeinwerkDashboardSharing.onYes = onYes;
    FeinwerkDashboardSharing.splitTargets = splitTargets;
    FeinwerkDashboardSharing.afterPreview = afterPreview;
    FeinwerkDashboardSharing.shareStatusText = shareStatusText;
    FeinwerkDashboardSharing.statusPieces = statusPieces;
    FeinwerkDashboardSharing.newestOnly = newestOnly;
    FeinwerkDashboardSharing.hasDashboardMenu = hasDashboardMenu;
    FeinwerkDashboardSharing.otherShares = otherShares;
    FeinwerkDashboardSharing.topControlsFor = topControlsFor;
    FeinwerkDashboardSharing.shareAfterUnshare = shareAfterUnshare;
    FeinwerkDashboardSharing.endedShare = endedShare;
    FeinwerkDashboardSharing.hashForDashboard = hashForDashboard;
    FeinwerkDashboardSharing.collectTargets = collectTargets;
    FeinwerkDashboardSharing.shownTargets = shownTargets;
    FeinwerkDashboardSharing.shareButtonTexts = shareButtonTexts;
    FeinwerkDashboardSharing.importButtonTexts = importButtonTexts;
    FeinwerkDashboardSharing.noSharesText = noSharesText;
    FeinwerkDashboardSharing.recipientLink = recipientLink;
    FeinwerkDashboardSharing.siteLabel = siteLabel;
    FeinwerkDashboardSharing.siteChoices = siteChoices;
    FeinwerkDashboardSharing.recipientsLabel = recipientsLabel;
    FeinwerkDashboardSharing.noticeKey = noticeKey;
    FeinwerkDashboardSharing.shareInSlot = shareInSlot;
    FeinwerkDashboardSharing.afterShareLink = afterShareLink;
    FeinwerkDashboardSharing.matchesAnyShare = matchesAnyShare;
    FeinwerkDashboardSharing.handOverQuestion = handOverQuestion;
    FeinwerkDashboardSharing.handOverError = handOverError;
    FeinwerkDashboardSharing.linkedFirst = linkedFirst;
    FeinwerkDashboardSharing.offeredShares = offeredShares;
    FeinwerkDashboardSharing.isMainSubscribe = isMainSubscribe;
    FeinwerkDashboardSharing.importTitle = importTitle;
    FeinwerkDashboardSharing.showsResultOnly = showsResultOnly;
    FeinwerkDashboardSharing.stoppedText = stoppedText;
    FeinwerkDashboardSharing.copyLinkClasses = copyLinkClasses;
    FeinwerkDashboardSharing.keepCopyQuestion = keepCopyQuestion;
    FeinwerkDashboardSharing.showKeptNotice = showKeptNotice;
    FeinwerkDashboardSharing.matchesShare = matchesShare;
    FeinwerkDashboardSharing.addLogin = addLogin;
    FeinwerkDashboardSharing.foldLogins = foldLogins;
    FeinwerkDashboardSharing.markerKind = markerKind;
    FeinwerkDashboardSharing.topBarLevels = topBarLevels;
    FeinwerkDashboardSharing.enterMatch = enterMatch;
    FeinwerkDashboardSharing.selectedText = selectedText;
    FeinwerkDashboardSharing.shortListLimit = shortListLimit;
    FeinwerkDashboardSharing.inShortList = inShortList;
    FeinwerkDashboardSharing.emptyListHeight = emptyListHeight;
    FeinwerkDashboardSharing.followShares = followShares;
    FeinwerkDashboardSharing.formKey = formKey;
    FeinwerkDashboardSharing.savedKey = savedKey;
    FeinwerkDashboardSharing.spaceAfter = spaceAfter;
    FeinwerkDashboardSharing.matchesSearch = matchesSearch;
    FeinwerkDashboardSharing.tooManyTargets = tooManyTargets;
    FeinwerkDashboardSharing.importCountText = importCountText;
    FeinwerkDashboardSharing.firstDashboardUrl = firstDashboardUrl;
    window.FeinwerkDashboardSharing = FeinwerkDashboardSharing;

    window.$(function () {
        // Anonymous viewers (public dashboards) have nothing to load or save: every endpoint of this
        // plugin needs a signed-in user. Stay idle so the dashboard renders normally.
        if (!window.piwik || !window.piwik.userLogin || window.piwik.userLogin === 'anonymous') {
            return;
        }

        var $allShares = window.$('#fwshAllShares');
        if ($allShares.length) { loadAllShares($allShares); }

        lockCopySaves();

        // Matomo rebuilds the sortable columns with every layout: keep a copy's widgets in place.
        window.$(document).on('sortcreate', '#dashboardWidgetsArea > .col', function () {
            if (FeinwerkDashboardSharing.readOnly && copyDashboardId !== null && copyDashboardId === currentDashboardId()) {
                try { window.$(this).sortable('disable'); } catch (e) { /* not sortable */ }
            }
        });

        // Keep the controls/banner/marker present whenever widgets (re)render.
        window.$(document).on('widget:create', function (e, widget) {
            if (!widget || !widget.uniqueId) { return; }
            // only on the confirmed copy: while the check of the next dashboard runs, readOnly still says "copy"
            if (FeinwerkDashboardSharing.readOnly && copyDashboardId !== null && copyDashboardId === currentDashboardId()) {
                // keep the "synced from <owner>, read-only" banner and CSS class across re-renders
                window.$('#dashboardWidgetsArea').addClass('fwsh-readonly');
                if (!window.$('#fwshLinked').length) { showLinkedBanner(); }
            }
            if (editableDashboardId !== null && editableDashboardId === currentDashboardId()) { showKeptNotice(editableDashboardId); }
            injectShareControls(); // own dashboard: Share and Import; confirmed copy: Import; anything else: nothing
        });

        takeGreeting();
        var linkedShare = shareInSlot(window.$(TOP_SLOT));
        if (linkedShare !== null) { openFromLink(linkedShare); }
        enterDashboard();
        if (hasDashboardMenu()) {
            loadMenuMarkers();
            watchTabs();
        }

        var lastContext = currentIdSite() + '|' + currentDashboardId();
        function onContextMaybeChanged() {
            var ctx = currentIdSite() + '|' + currentDashboardId();
            if (ctx === lastContext) { return; }
            if (greeting !== null && String(currentDashboardId()) !== greeting) { greeting = null; } // greeted once, then left
            if (kept !== null && String(currentDashboardId()) !== kept) { kept = null; }
            lastContext = ctx;
            removeShareControls();
            removeLinkedBanner();
            enterDashboard();
            decorateTabs();
        }
        window.$(window).on('hashchange', onContextMaybeChanged);
        if (window.piwik && window.piwik.on) {
            window.piwik.on('Dashboard.loadDashboard', onContextMaybeChanged);
        }
    });
})();
