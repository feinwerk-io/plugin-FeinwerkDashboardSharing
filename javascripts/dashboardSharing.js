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
 * state is (re)determined. After an auto-sync replaced a mirror's layout and per-widget overrides on the
 * server, `fwsh:synced` is triggered on `document` with the dashboard id.
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */
(function () {
    'use strict';

    var FeinwerkDashboardSharing = {
        readOnly: false,      // true on a subscribed (linked) dashboard
        linkedOwner: '',      // owner login of the currently-open subscribed dashboard (for the banner)
        linkedDashboards: {}, // idDashboard -> owner login, for marking subscribed dashboards in the tab menu
        synced: {}            // idDashboard -> true once auto-synced this page session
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
    }

    // An id for an element that another one names itself by (aria-labelledby, aria-describedby).
    var idCount = 0;
    function newId() { return 'fwshId' + (++idCount); }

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
    function showLoadError($container) {
        $container.empty();
        $container.append(window.$('<div class="fwsh-hint"></div>').text(_pk_translate('FeinwerkDashboardSharing_ShareError')));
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

    function currentDashboardName() {
        try { return window.$('#dashboardWidgetsArea').dashboard('getDashboardName') || ''; } catch (e) { return ''; }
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
    // through Template.nextToCalendar. Where the bar is missing, they sit in a row above the widgets (#fwshControls).
    var TOP_SLOT = '#fwsh-topcontrol-slot';

    // The dashboard that getLinkInfo has confirmed as the user's own (not a synced copy); null while that answer is
    // pending, so widgets rendering before it never put the buttons into the bar of a read-only copy.
    var editableDashboardId = null;
    // the dashboard getLinkInfo confirmed as the user's synced copy: its bar keeps Import
    var copyDashboardId = null;

    // Every (re)entry into a dashboard is a new round: answers, lost requests and retry timers of an earlier round do
    // nothing. A lost answer (Matomo 5.0 aborts the request) is asked again after these delays, then the dashboard
    // counts as the user's own, as after a failed request.
    var linkInfoRound = 0;
    var LINK_INFO_RETRY_DELAYS = [300, 1500];

    // Remove this plugin's controls (share/import buttons): on a read-only mirror dashboard and whenever the page context
    // changes (the top bar outlives the dashboard, so its buttons must go explicitly).
    function removeShareControls() {
        window.$('#fwshControls').remove();
        window.$(TOP_SLOT).empty();
    }

    function stripDecorations() {
        removeShareControls();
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
        var $notice = window.$('<div class="alert alert-success fwsh-notice" role="status" style="display:none"></div>');
        // in view also while the dialog is scrolled
        $body.append(window.$('<div class="fwsh-messages"></div>').append($message).append($notice));
        $body.data('fwshMessage', $message);
        $body.data('fwshNotice', $notice);
        $box.append($head).append($body);
        $overlay.append($box);
        $overlay.on('click', function (e) { if (e.target === $overlay[0]) { closeModal(); } });
        window.$(document).on('keydown.fwshModal', function (e) {
            if (e.key === 'Escape' || e.keyCode === 27) {
                e.preventDefault();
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
            : _pk_translate('FeinwerkDashboardSharing_UnshareConfirmNoSubscribers', [share.name]), !opts.inside);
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
        $yes.on('click', function () {
            $yes.prop('disabled', true);
            $no.prop('disabled', true);
            showMessage($message, '');
            dsAjax('unshareDashboard', {}, { idShare: share.idshare }).then(function () {
                if (opts.$footer) { opts.$footer.show(); }
                onDone(share);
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

    // The dashboard's share as the form knows it after a share was stopped: null (a new share again) when it was the
    // form's own share, else unchanged (an older duplicate of the same dashboard is another share).
    function shareAfterUnshare(existing, unshared) {
        if (!existing || !unshared) { return existing || null; }
        return String(unshared.idshare) === String(existing.idshare) ? null : existing;
    }

    // The dialog first answers whether and with
    // whom the open dashboard is shared, then shows the form; the user's other shares are folded below it.
    function shareStatusText(share) {
        var who = share.share_to_all
            ? _pk_translate('FeinwerkDashboardSharing_ShareStatusAll')
            : _pk_translate('FeinwerkDashboardSharing_ShareStatusWith', [(share.targets || []).join(', ')]);
        return who + ' ' + _pk_translate('FeinwerkDashboardSharing_Subscribers', [String(share.subscribers || 0)]) + '.';
    }

    // The status text with each login in a span that keeps it on one line (a hyphen in a login is no place to break);
    // the characters stay exactly as typed.
    function statusTextNode(share) {
        var $text = window.$('<span class="fwsh-statusText"></span>');
        var text = shareStatusText(share);
        var logins = share.share_to_all ? [] : (share.targets || []).map(String).filter(function (t) { return t !== ''; });
        var at = 0;
        logins.forEach(function (login) {
            var i = text.indexOf(login, at);
            if (i === -1) { return; }
            $text.append(document.createTextNode(text.slice(at, i)));
            $text.append(window.$('<span class="fwsh-login"></span>').text(login));
            at = i + login.length;
        });
        $text.append(document.createTextNode(text.slice(at)));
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
    function otherShares(shares, existing) {
        return (shares || []).filter(function (s) { return !existing || String(s.idshare) !== String(existing.idshare); });
    }

    function shareRow(s, $message, onDone, opts) {
        var who = s.share_to_all ? _pk_translate('FeinwerkDashboardSharing_ShareToAllLabel') : (s.targets || []).join(', ');
        var $row = window.$('<div class="fwsh-shareRow"></div>');
        var nameId = newId(); // the rows' buttons all read the same: each is described by its dashboard
        $row.append(window.$('<span class="fwsh-shareName"></span>').attr('id', nameId).attr('title', s.name + ' → ' + who)
            .append(window.$('<span></span>').text(s.name))
            .append(window.$('<span aria-hidden="true"></span>').text(' → '))
            .append(window.$('<span class="fwsh-srOnly"></span>').text(', '))
            .append(window.$('<span></span>').text(who)));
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
        String(typedText || '').split(',').forEach(function (t) {
            t = t.trim();
            if (t && targets.indexOf(t) === -1) { targets.push(t); }
        });
        return targets;
    }

    // What the top of the share dialog shows: the dashboard's share ('share'), that its details could not be read
    // ('error'), what sharing does ('intro', not shared) or nothing ('saved': just saved, its details not read yet).
    function statusKind(share, readFailed) {
        if (share && share.idshare && share.name !== undefined) { return 'share'; }
        if (readFailed) { return 'error'; }
        return share && share.idshare ? 'saved' : 'intro';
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

        // name
        $body.append(window.$('<label class="fwsh-label" for="fwshShareName"></label>').text(_pk_translate('FeinwerkDashboardSharing_ShareName')));
        var $name = window.$('<input type="text" class="fwsh-input" id="fwshShareName" />')
            .val(currentDashboardName() || _pk_translate('FeinwerkDashboardSharing_DefaultShareName'));
        $body.append($name);

        // who can subscribe
        $body.append(window.$('<div class="fwsh-sectionTitle"></div>').text(_pk_translate('FeinwerkDashboardSharing_ShareWhoTitle')));
        var $all = window.$('<input type="radio" name="fwshShareTarget" checked />');
        $body.append(window.$('<label class="fwsh-radio"></label>').append($all)
            .append(window.$('<span></span>').text(_pk_translate('FeinwerkDashboardSharing_ShareToAll'))));
        var $users = window.$('<input type="radio" name="fwshShareTarget" />');
        $body.append(window.$('<label class="fwsh-radio"></label>').append($users)
            .append(window.$('<span></span>').text(_pk_translate('FeinwerkDashboardSharing_ShareSpecificUsers'))));

        // "specific users" is always available: a checkbox list (admins) AND a free-text login
        // field, so it works even when the user list can't be shown (non-admins).
        var $specific = window.$('<div class="fwsh-specific" style="display:none"></div>');
        var $userList = window.$('<div class="fwsh-userList"></div>');
        $userList.append(loadingHint());
        $specific.append($userList);
        $specific.append(window.$('<label class="fwsh-label" for="fwshShareLogins"></label>').text(_pk_translate('FeinwerkDashboardSharing_ShareEnterLogins')));
        var $logins = window.$('<input type="text" class="fwsh-input" id="fwshShareLogins" />');
        $specific.append($logins);
        $body.append($specific);

        // Both answers are needed before the form shows the share: the user list (for the ticks) and the dashboard's
        // share. Until then the button waits, so a click cannot save over recipients that have not been shown yet.
        var pending = 2;
        function loaded() {
            if (--pending > 0) { return; }
            fillForm();
            shareKnown = true;
            renderStatus();
            renderOthers();
            $share.prop('disabled', false);
        }

        // the form shows the dashboard's share (existing), if it has one
        function fillForm() {
            if (existing && existing.idshare) {
                $name.val(existing.name);
                if (existing.share_to_all) {
                    $all.prop('checked', true);
                    $specific.hide();
                } else {
                    $users.prop('checked', true);
                    $specific.show();
                    var split = splitTargets(existing.targets, listed);
                    $userList.find('.fwsh-userCb').each(function () {
                        window.$(this).prop('checked', split.checked.indexOf(window.$(this).val()) !== -1);
                    });
                    $logins.val(split.typed);
                }
                $share.text(_pk_translate('FeinwerkDashboardSharing_UpdateShareSubmit'));
            }
        }

        function loadForm() {
            // cache-busted so a stale (empty) response from before isn't reused
            dsAjax('getShareableUsers', { _: (new Date()).getTime() }).then(function (users) {
                $userList.empty();
                if (!users || !users.length) {
                    $userList.append(window.$('<div class="fwsh-hint"></div>').text(_pk_translate('FeinwerkDashboardSharing_ShareUsersAdminOnly')));
                    loaded();
                    return;
                }
                listed = users;
                users.forEach(function (u) {
                    var $l = window.$('<label class="fwsh-userItem"></label>');
                    $l.append(window.$('<input type="checkbox" class="fwsh-userCb" />').val(u));
                    $l.append(window.$('<span></span>').text(u));
                    $userList.append($l);
                });
                loaded();
            }, function () { showLoadError($userList); loaded(); });
            // without the answer the button still works: sharing again updates the share on the server either way
            dsAjax('getShareOfDashboard', { idDashboard: id, _: (new Date()).getTime() }).then(function (share) {
                existing = share && share.idshare ? share : null;
                loaded();
            }, function () { prefillFailed = true; loaded(); });
        }
        $all.on('change', function () { $specific.hide(); });
        $users.on('change', function () { $specific.show(); });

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
        $body.append($othersToggle).append($others);

        var statusLead = null; // the result of the last save, leading the status line (alert-success) until the next step
        var prefillFailed = false; // the dashboard's share could not be read: do not claim it is not shared

        // Share waits for the preview or the save of an update
        function saving() { return !!$share.prop('disabled'); }

        // The status line and the list are drawn anew when their answers arrive, also over a question that was opened
        // meanwhile: then the footer it had hidden comes back. The focus, if it went with the question, stays in the
        // dialog: on Cancel, not on Share, which a key press meant for the question would set off.
        function afterRedraw() {
            if ($footer.css('display') === 'none' && !$body.find('.fwsh-confirm').length) {
                $footer.show();
                if (!$body[0] || !$body[0].contains(document.activeElement)) { focusIn($cancel); }
            }
        }

        function renderStatus() {
            $status.empty();
            var kind = statusKind(existing, prefillFailed);
            if (kind === 'share') {
                var $line = window.$('<div class="alert fwsh-statusLine"></div>').addClass(statusLead ? 'alert-success' : 'alert-info');
                $line.append(window.$('<strong class="fwsh-statusLead" role="status"></strong>').text(statusLead ? statusLead + ' ' : ''));
                $line.append(statusTextNode(existing));
                var $stop = window.$('<button type="button" class="fwsh-linkButton fwsh-danger"></button>').text(_pk_translate('FeinwerkDashboardSharing_Unshare'));
                var shown = existing;
                $stop.on('click', function () {
                    confirmUnshare(shown, $line, $message, function (gone) { onUnshared(gone); refresh(); focusIn($share); },
                        { $footer: $footer, inside: true, busy: saving });
                });
                $line.append(document.createTextNode(' ')).append($stop);
                $status.append($line);
            } else if (kind === 'error') {
                showLoadError($status);
            } else if (kind === 'intro') {
                $status.append(window.$('<p class="fwsh-intro"></p>').text(_pk_translate('FeinwerkDashboardSharing_ShareButtonTooltip')));
            }
            afterRedraw();
        }

        function renderOthers() {
            if (!shareKnown || shares === null) { return; }
            var list = otherShares(shares, existing);
            $others.empty();
            list.forEach(function (s) {
                $others.append(shareRow(s, $message, function (gone) { focusAfterOthers = true; onUnshared(gone); refresh(); },
                    { $footer: $footer, busy: saving }));
            });
            $othersToggle.text(_pk_translate('FeinwerkDashboardSharing_OtherShares', [String(list.length)]));
            if (list.length) {
                $othersToggle.show();
            } else {
                $othersToggle.hide().attr('aria-expanded', 'false');
                $others.hide();
            }
            // after a stopped share in the list: the focus stays in the dialog (the toggle, or Share when the list is gone)
            if (focusAfterOthers) {
                focusAfterOthers = false;
                focusIn(list.length ? $othersToggle : $share);
            }
            afterRedraw();
        }
        var focusAfterOthers = false;

        function loadShares() {
            dsAjax('getMyShares', { _: (new Date()).getTime() }).then(function (list) {
                shares = list || [];
                renderOthers();
            }, function () {
                // the list could not be loaded: say so where it would be, unfolded
                shares = null;
                $othersToggle.hide();
                showLoadError($others);
                $others.show();
                afterRedraw();
            });
        }

        // after a save or a stopped share: the status line and the list from the server
        function refresh() {
            dsAjax('getShareOfDashboard', { idDashboard: id, _: (new Date()).getTime() }).then(function (share) {
                existing = share && share.idshare ? share : null;
                prefillFailed = false;
                renderStatus();
                renderOthers();
                if (statusLead && $body[0]) { $body[0].scrollTop = 0; } // the confirmation stands at the top of the dialog
            }, function () {
                // the save itself worked: its confirmation does not depend on the answer that should have led to it
                if (statusLead) { prefillFailed = false; showMessage($notice, statusLead); }
                renderStatus();
                renderOthers();
            });
            loadShares();
        }

        // footer
        var $footer = window.$('<div class="fwsh-footer"></div>');
        var $cancel = window.$('<button type="button" class="btn btn-outline fwsh-btn"></button>').text(_pk_translate('FeinwerkDashboardSharing_Cancel'));
        $cancel.on('click', closeModal);
        var $share = window.$('<button type="button" class="btn fwsh-btn fwsh-btnPrimary fwsh-primary" disabled></button>').text(_pk_translate('FeinwerkDashboardSharing_ShareSubmit'));

        function onUnshared(share) {
            existing = shareAfterUnshare(existing, share);
            statusLead = null;
            if (!existing) {
                $share.text(_pk_translate('FeinwerkDashboardSharing_ShareSubmit'));
                $cancel.text(_pk_translate('FeinwerkDashboardSharing_Cancel'));
            }
            showMessage($notice, _pk_translate('FeinwerkDashboardSharing_ShareStopped'));
        }

        function save(shareToAll, targets, updating) {
            $share.prop('disabled', true);
            dsAjax('shareDashboard', { idDashboard: id },
                { name: $name.val(), shareToAll: shareToAll, targetLogins: targets.join(',') }
            ).then(function (result) {
                existing = { idshare: result && result.idShare };
                $share.prop('disabled', false).text(_pk_translate('FeinwerkDashboardSharing_UpdateShareSubmit'));
                $cancel.text(_pk_translate('FeinwerkDashboardSharing_Close'));
                focusIn($share);
                // one box: the status line leads with the result (announced through its role=status part)
                showMessage($notice, '');
                statusLead = updating ? _pk_translate('FeinwerkDashboardSharing_ShareUpdated')
                    : _pk_translate('FeinwerkDashboardSharing_ShareSaved', [_pk_translate('FeinwerkDashboardSharing_ImportButton')]);
                refresh();
            }, function (xhr) {
                $share.prop('disabled', false);
                showMessage($message, errorText('shareDashboard', xhr));
                focusIn($share);
            });
        }

        // An update that drops subscribers asks once, above the buttons, and says how many lose their updates.
        // The footer hides meanwhile, so there is one pair of buttons; Cancel (and Escape) goes back to the form.
        function confirmLosing(count, onYes) {
            if (!takeBackOpenQuestion()) { $share.prop('disabled', false); return; }
            var $confirm = questionBox(_pk_translate('FeinwerkDashboardSharing_ShareUpdateLosing', [String(count)]), true)
                .addClass('fwsh-confirmFooter');
            var $yes = window.$('<button type="button" class="btn fwsh-btn fwsh-btnPrimary fwsh-primary"></button>').text(_pk_translate('FeinwerkDashboardSharing_UpdateShareSubmit'));
            var $no = window.$('<button type="button" class="btn btn-outline fwsh-btn fwsh-confirmCancel"></button>').text(_pk_translate('FeinwerkDashboardSharing_Cancel'));
            $yes.on('click', function () { $confirm.remove(); $footer.show(); onYes(); });
            $no.on('click', function () { $confirm.remove(); $footer.show(); $share.prop('disabled', false); focusIn($share); });
            $confirm.append($no).append($yes);
            $footer.hide().before($confirm);
            focusIn($no);
        }

        $share.on('click', function () {
            var shareToAll = $all.is(':checked') ? 1 : 0;
            var targets = [];
            if (!shareToAll) {
                var checked = [];
                $userList.find('.fwsh-userCb:checked').each(function () { checked.push(window.$(this).val()); });
                targets = collectTargets(checked, $logins.val());
                if (!targets.length) {
                    showMessage($message, _pk_translate('FeinwerkDashboardSharing_ShareNeedsTarget'));
                    focusIn($logins);
                    return;
                }
            }
            showMessage($message, '');
            showMessage($notice, '');
            if (statusLead) { statusLead = null; renderStatus(); }
            // always the server's answer first: it knows whether the dashboard is shared, also when the form does not
            $share.prop('disabled', true);
            dsAjax('getSharePreview', { idDashboard: id, shareToAll: shareToAll, targetLogins: targets.join(','), _: (new Date()).getTime() })
                .then(function (preview) {
                    var next = afterPreview(preview, existing);
                    if (next === 'reload') {
                        // read the share again and show it; the user checks it and clicks again
                        dsAjax('getShareOfDashboard', { idDashboard: id, _: (new Date()).getTime() }).then(function (share) {
                            existing = share && share.idshare ? share : null;
                            prefillFailed = false;
                            fillForm();
                            renderStatus();
                            renderOthers();
                            $share.prop('disabled', false);
                            showMessage($message, _pk_translate('FeinwerkDashboardSharing_ShareAlreadyShared'));
                            focusIn($share);
                        }, function (xhr) {
                            $share.prop('disabled', false);
                            showMessage($message, errorText('shareDashboard', xhr));
                            focusIn($share);
                        });
                        return;
                    }
                    if (next === 'error') {
                        $share.prop('disabled', false);
                        showMessage($message, errorText('shareDashboard', null));
                        focusIn($share);
                        return;
                    }
                    if (next === 'ask') {
                        confirmLosing(preview.losingUpdates, function () { save(shareToAll, targets, true); });
                        return;
                    }
                    save(shareToAll, targets, next === 'update');
                }, function (xhr) {
                    $share.prop('disabled', false);
                    showMessage($message, errorText('shareDashboard', xhr));
                    focusIn($share);
                });
        });
        $footer.append($cancel).append($share);
        $body.append($footer);
        loadShares();
        loadForm();
        focusIn($name);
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

    var SUBSCRIBED_KEY = 'fwsh.subscribedDone'; // sessionStorage: the copy to greet after the reload
    // The copy just subscribed to: taken from sessionStorage once per page load and greeted in its notice for as
    // long as it stays open, however often the notice is built again (a reload can enter the dashboard twice).
    var greeting = null;

    function takeGreeting() {
        try {
            greeting = window.sessionStorage.getItem(SUBSCRIBED_KEY);
            if (greeting !== null) { window.sessionStorage.removeItem(SUBSCRIBED_KEY); }
        } catch (e) { greeting = null; }
    }

    function openAvailablePanel() {
        var $body = openModal(_pk_translate('FeinwerkDashboardSharing_SharedDashboards'));
        var $message = $body.data('fwshMessage');
        $body.append(window.$('<p class="fwsh-intro"></p>').text(_pk_translate('FeinwerkDashboardSharing_ImportIntro')));
        var $list = window.$('<div class="fwsh-availList"></div>');
        $body.append($list);
        var $footer = window.$('<div class="fwsh-footer"></div>');
        $footer.append(window.$('<button type="button" class="btn btn-outline fwsh-btn"></button>')
            .text(_pk_translate('FeinwerkDashboardSharing_Close')).on('click', closeModal));
        $body.append($footer);
        loadAvailableShares($list, $message);
    }

    // takeFocus: the list is read again after a failed subscribe, the focus goes back into it
    function loadAvailableShares($list, $message, takeFocus) {
        $list.empty();
        $list.append(loadingHint());
        dsAjax('getAvailableShares', {}).then(function (shares) {
            $list.empty();
            if (!shares || !shares.length) {
                $list.append(window.$('<div class="fwsh-hint"></div>').text(_pk_translate('FeinwerkDashboardSharing_NoAvailableShares')));
                focusFooterClose(takeFocus);
                return;
            }
            shares.forEach(function (s) {
                var $row = window.$('<div class="fwsh-shareRow fwsh-availRow"></div>');
                // the name and, below it, who shares it: a long name gives way, the owner stays readable
                var sharedBy = _pk_translate('FeinwerkDashboardSharing_SharedBy', [s.owner]);
                var nameId = newId();
                $row.append(window.$('<span class="fwsh-shareName"></span>').attr('id', nameId)
                    .append(window.$('<span class="fwsh-availName"></span>').attr('title', s.name).text(s.name))
                    .append(window.$('<span class="fwsh-availOwner"></span>').attr('title', sharedBy).text(sharedBy)));
                // a filled button only when it is the only one (one main action per dialog)
                var $sub = window.$(shares.length === 1 ? '<button type="button" class="btn fwsh-btn fwsh-btnPrimary fwsh-primary"></button>'
                    : '<button type="button" class="btn btn-outline fwsh-btn fwsh-btnSubscribe"></button>').text(_pk_translate('FeinwerkDashboardSharing_Subscribe'));
                $sub.attr('aria-describedby', nameId);
                $sub.on('click', function () {
                    showMessage($message, '');
                    $sub.prop('disabled', true);
                    dsAjax('subscribeToShare', {}, { idShare: s.idshare }).then(function (result) {
                        closeModal();
                        // open the new copy; the reload lets the menu list it, the copy's notice then confirms
                        var copy = result && result.idDashboard;
                        if (copy) {
                            try { window.sessionStorage.setItem(SUBSCRIBED_KEY, String(copy)); } catch (e) { /* no storage */ }
                            window.location.hash = hashForDashboard(window.location.hash, copy);
                        }
                        window.location.reload();
                    }, function (xhr) {
                        $sub.prop('disabled', false);
                        showMessage($message, errorText('subscribeToShare', xhr));
                        if (xhr && xhr.status === 404) { loadAvailableShares($list, $message, true); return; } // the share is gone: list again
                        focusIn($sub);
                    });
                });
                $row.append($sub);
                $list.append($row);
            });
            // into the list, unless the user has moved on from the dialog's start (the close button)
            if (takeFocus || (document.activeElement && window.$(document.activeElement).hasClass('fwsh-modalClose'))) {
                focusIn($list.find('button').first());
            }
        }, function () { showLoadError($list); focusFooterClose(takeFocus); });
    }

    // Nothing to choose in the import dialog: the focus moves from the x to the footer's Close (Enter closes), unless
    // the user has moved on.
    function focusFooterClose(force) {
        if (force || (document.activeElement && window.$(document.activeElement).hasClass('fwsh-modalClose'))) {
            focusIn(window.$('.fwsh-modal .fwsh-footer .fwsh-btn').first());
        }
    }

    function makeIconButton(iconClass, label, onClick) {
        var $b = window.$('<button type="button" class="btn btn-outline fwsh-btn"></button>');
        $b.append(window.$('<span class="' + iconClass + '"></span>'));
        $b.append(document.createTextNode(' ' + label));
        $b.on('click', function (e) { e.stopPropagation(); onClick(); });
        return $b;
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
        $link.on('click', function (e) { e.preventDefault(); e.stopPropagation(); onClick(); });
        // a link with the role of a button also opens with the space bar
        $link.on('keydown', function (e) {
            if (e.key === ' ' || e.keyCode === 32) { e.preventDefault(); onClick(); }
        });
        $ctrl.append($link);
        return $ctrl;
    }

    // Compact top bar: when Matomo's top bar would otherwise need another row, the two buttons
    // show only their icons; the label stays for screen readers (visually hidden) and leads the tooltip. Which buttons
    // give way decides the shared javascripts/fwtopbar.js (the same file in FeinwerkDashboardSegment, whose button goes
    // first): both plugins register there, so they also give way together when only both save the row.
    function setCompact($controls, on) {
        $controls.toggleClass('fwsh-topControl--compact', !!on);
        $controls.find('a.title').each(function () {
            var $a = window.$(this);
            $a.attr('title', on ? $a.data('fwshLabel') + '\n' + $a.data('fwshTooltip') : $a.data('fwshTooltip'));
        });
    }

    function registerTopBar() {
        var $controls = window.$(TOP_SLOT).find('.fwsh-topControl');
        var fit = window.fwTopBar;
        if (!$controls.length || !$controls[0] || !fit || typeof fit.register !== 'function') { return; }
        fit.register({
            el: $controls[0],
            order: 20,
            set: function (on) { setCompact(window.$(TOP_SLOT).find('.fwsh-topControl'), on); }
        });
    }

    // The share and import buttons, only while an editable dashboard is open. This plugin owns them, so they work with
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
            registerTopBar();
            return;
        }
        var $area = window.$('#dashboardWidgetsArea');
        if (!$area.length) { return; }
        var $wrap = window.$('<div id="fwshControls" class="fwsh-shareControls"></div>');
        if (controls.indexOf('share') !== -1) {
            $wrap.append(makeIconButton('icon-export', _pk_translate('FeinwerkDashboardSharing_ShareDashboard'), openShareDialog).addClass('fwsh-shareLink'));
        }
        $wrap.append(makeIconButton('icon-download', _pk_translate('FeinwerkDashboardSharing_SharedDashboards'), openAvailablePanel).addClass('fwsh-availLink'));
        $area.before($wrap);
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

    function showLinkedBanner(owner) {
        removeLinkedBanner();
        var $area = window.$('#dashboardWidgetsArea');
        if (!$area.length) { return; }
        // Matomo's own info notice (light and dark)
        var $b = window.$('<div id="fwshLinked" class="alert alert-info fwsh-linked"></div>');
        var $done = window.$('<span class="fwsh-linkedDone" role="status"></span>');
        if (greeting !== null && greeting === String(currentDashboardId())) {
            $done.text(_pk_translate('FeinwerkDashboardSharing_SubscribedDone') + ' ');
        }
        $b.append($done);
        $b.append(window.$('<span class="fwsh-linkedText"></span>').text(_pk_translate('FeinwerkDashboardSharing_SyncedNotice', [owner || '?'])));
        var $unsub = window.$('<button type="button" class="fwsh-linkButton"></button>').text(_pk_translate('FeinwerkDashboardSharing_Unsubscribe'));
        var $msg = window.$('<span class="fwsh-linkedMessage" role="alert"></span>');
        // "Unsubscribe" removes the copy: it asks once, in the notice
        $unsub.on('click', function () {
            $unsub.hide();
            $msg.text('');
            var $confirm = questionBox(_pk_translate('FeinwerkDashboardSharing_UnsubscribeConfirm'), false);
            // a question about ending something is a warning; taken back, the notice is an information again
            $b.removeClass('alert-info').addClass('alert-warning');
            function back() {
                $confirm.remove();
                $b.removeClass('alert-warning').addClass('alert-info');
                $unsub.show();
            }
            var $yes = window.$('<button type="button" class="btn btn-outline fwsh-btn fwsh-btnDanger"></button>').text(_pk_translate('FeinwerkDashboardSharing_UnsubscribeConfirmButton'));
            var $no = window.$('<button type="button" class="btn btn-outline fwsh-btn fwsh-confirmCancel"></button>').text(_pk_translate('FeinwerkDashboardSharing_Cancel'));
            $no.on('click', function () {
                back();
                focusIn($unsub);
            });
            // Escape takes the question back, as in the dialogs; not while its request runs
            $confirm.on('keydown', function (e) {
                if ((e.key === 'Escape' || e.keyCode === 27) && !$no.prop('disabled')) {
                    e.preventDefault();
                    e.stopPropagation();
                    $no.trigger('click');
                }
            });
            $yes.on('click', function () {
                $yes.prop('disabled', true);
                $no.prop('disabled', true);
                dsAjax('unsubscribe', {}, { idDashboard: currentDashboardId() }).then(reloadOnFirstDashboard, function (xhr) {
                    if (xhr && xhr.status === 404) { reloadOnFirstDashboard(); return; } // already no synced copy
                    back();
                    $msg.text(errorText('unsubscribe', xhr));
                    focusIn($unsub);
                });
            });
            $confirm.append($no).append($yes);
            $unsub.after($confirm);
            focusIn($no);
        });
        $b.append(document.createTextNode(' ')).append($unsub).append($msg);
        $area.before($b);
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
            if (info && info.linked) {
                FeinwerkDashboardSharing.readOnly = true;
                FeinwerkDashboardSharing.linkedOwner = info.owner || '';
                setReadOnlyMarker(true);
                stripDecorations();
                copyDashboardId = id;
                showLinkedBanner(info.owner);
                injectShareControls(); // Import only
                if (!FeinwerkDashboardSharing.synced[id]) {
                    FeinwerkDashboardSharing.synced[id] = true;
                    dsAjax('syncLinkedDashboard', {}, { idDashboard: id }, true).then(function (result) {
                        if (currentDashboardId() !== id) { return; } // left meanwhile: the next visit loads the new layout
                        reloadDashboardArea(id);
                        // The server replaced the copy's layout and per-widget overrides: let other plugins that
                        // loaded them for this page (FeinwerkDashboardSegment) read them again.
                        if (result && result.synced) { window.$(document).trigger('fwsh:synced', [id]); }
                    }, function () { delete FeinwerkDashboardSharing.synced[id]; }); // not synced: the next visit asks again
                }
            } else {
                editableDashboardId = id;
                FeinwerkDashboardSharing.readOnly = false;
                setReadOnlyMarker(false);
                removeLinkedBanner();
                injectShareControls();
            }
        }, function () {
            if (!current()) { return; }
            showAsOwn();
        });
    }

    // ---- "shared" marker on dashboard tabs --------------------------------------------------

    // Links to the user's dashboards: Matomo 5's reporting menu (desktop + mobile; not the site selector, whose
    // links point to the same dashboards on other sites), and the older dashboard tab menu.
    var DASHBOARD_MENU_LINKS = '#secondNavBar .reportingMenu a[href*="category=Dashboard_Dashboard"], #Dashboard a[data-iddashboard]';

    // Dashboard id a menu link opens, or null. The reporting menu has it in the hash
    // (category=Dashboard_Dashboard&subcategory=<id>), the tab menu in data-iddashboard.
    function menuLinkDashboardId(href, dataId) {
        if (dataId) { return String(dataId); }
        href = String(href || '');
        if (!/[?#&]category=Dashboard_Dashboard(&|$)/.test(href)) { return null; }
        var m = /[?#&]subcategory=(\d+)(&|$)/.exec(href);
        return m ? m[1] : null;
    }

    function decorateTabs() {
        var linked = FeinwerkDashboardSharing.linkedDashboards;
        window.$(DASHBOARD_MENU_LINKS).each(function () {
            var $a = window.$(this);
            var id = menuLinkDashboardId($a.attr('href'), $a.attr('data-iddashboard'));
            if (id !== null && Object.prototype.hasOwnProperty.call(linked, id) && !$a.find('.fwsh-sharedTabIcon').length) {
                $a.append(window.$('<span class="fwsh-sharedTabIcon icon-users"></span>'));
                $a.attr('title', _pk_translate('FeinwerkDashboardSharing_SyncedBadge', [linked[id] || '?']));
            }
        });
    }

    function loadLinkedDashboards() {
        dsAjax('getMyLinkedDashboards', {}).then(function (list) {
            var map = {};
            (list || []).forEach(function (d) { map[String(d.iddashboard)] = d.owner; });
            FeinwerkDashboardSharing.linkedDashboards = map;
            decorateTabs();
        }, function () {});
    }

    // The menu is built/rebuilt asynchronously (Vue); watch it and (re)apply the marker.
    function watchTabs(retries) {
        var menu = document.getElementById('secondNavBar') || document.getElementById('Dashboard');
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

    // Expose helpers (also used by tests/jsSmoke.js). Keep any marker already published.
    FeinwerkDashboardSharing.setReadOnlyMarker = setReadOnlyMarker;
    FeinwerkDashboardSharing.enterDashboard = enterDashboard;
    FeinwerkDashboardSharing.menuLinkDashboardId = menuLinkDashboardId;
    FeinwerkDashboardSharing.dashboardMenuLinks = DASHBOARD_MENU_LINKS;
    FeinwerkDashboardSharing.openShareDialog = openShareDialog;
    FeinwerkDashboardSharing.openAvailablePanel = openAvailablePanel;
    FeinwerkDashboardSharing.injectShareControls = injectShareControls;
    FeinwerkDashboardSharing.errorText = errorText;
    FeinwerkDashboardSharing.settleWhenLost = settleWhenLost;
    FeinwerkDashboardSharing.reloadDashboardArea = reloadDashboardArea;
    FeinwerkDashboardSharing.statusTone = statusTone;
    FeinwerkDashboardSharing.statusKind = statusKind;
    FeinwerkDashboardSharing.splitTargets = splitTargets;
    FeinwerkDashboardSharing.afterPreview = afterPreview;
    FeinwerkDashboardSharing.shareStatusText = shareStatusText;
    FeinwerkDashboardSharing.otherShares = otherShares;
    FeinwerkDashboardSharing.topControlsFor = topControlsFor;
    FeinwerkDashboardSharing.shareAfterUnshare = shareAfterUnshare;
    FeinwerkDashboardSharing.hashForDashboard = hashForDashboard;
    FeinwerkDashboardSharing.collectTargets = collectTargets;
    FeinwerkDashboardSharing.firstDashboardUrl = firstDashboardUrl;
    window.FeinwerkDashboardSharing = FeinwerkDashboardSharing;

    window.$(function () {
        // Anonymous viewers (public dashboards) have nothing to load or save: every endpoint of this
        // plugin needs a signed-in user. Stay idle so the dashboard renders normally.
        if (!window.piwik || !window.piwik.userLogin || window.piwik.userLogin === 'anonymous') {
            return;
        }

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
                if (!window.$('#fwshLinked').length) { showLinkedBanner(FeinwerkDashboardSharing.linkedOwner); }
            }
            injectShareControls(); // own dashboard: Share and Import; confirmed copy: Import; anything else: nothing
        });

        takeGreeting();
        enterDashboard();
        loadLinkedDashboards();
        watchTabs();

        var lastContext = currentIdSite() + '|' + currentDashboardId();
        function onContextMaybeChanged() {
            var ctx = currentIdSite() + '|' + currentDashboardId();
            if (ctx === lastContext) { return; }
            if (greeting !== null && String(currentDashboardId()) !== greeting) { greeting = null; } // greeted once, then left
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
