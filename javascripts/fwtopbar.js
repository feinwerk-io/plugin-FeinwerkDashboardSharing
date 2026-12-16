/*
 * Feinwerk top bar fit, version 4. The same file in Feinwerk Dashboard Segment and Feinwerk Dashboard Sharing (copy it
 * byte-identical).
 *
 * The labels of these plugins' buttons in Matomo's top bar (website, date, segment) give way when the bar would otherwise
 * need another row: the buttons then show a shorter label or only their icon, the full label stays for screen readers and
 * in the tooltip (each plugin's CSS and markup).
 *
 * Each plugin registers its buttons: window.fwTopBar.register({ el: Element, order: Number, set: function (on) {} }).
 * The fit shortens the fewest of them, in their order, that bring the bar to the fewest rows it can have, and none when
 * that saves no row or below 600 px, where Matomo stacks the controls in a column. A step that a later one has made
 * unnecessary is taken back, the latest first. It runs again on resize, on changes inside the bar and when a plugin calls
 * window.fwTopBar.schedule(). Only the bar on the page is watched, and only while it holds a registered button. A newer
 * copy replaces the functions of an older one and keeps its registrations; an equal or older copy leaves the page to the
 * one that runs.
 */
(function () {
    'use strict';
    var VERSION = 4;
    var current = window.fwTopBar;
    if (current && current.v >= VERSION) { return; }

    var api = current || { items: [] };
    var timer = null;
    var observed = null;
    var observer = null;
    var resizing = false;
    var fitting = false;

    // An older copy leaves its observer behind when a newer one takes over: the newer one stops it.
    if (current && current.stopWatching) {
        try { current.stopWatching(); } catch (e) { /* an older copy without a working stop */ }
    }

    function bar() {
        return document.querySelector('.top_controls');
    }

    function attached(item) {
        return !!(item && item.el && document.documentElement.contains(item.el));
    }

    // Rows of the bar: its flex items (the children of display:contents slots count themselves), grouped by top/bottom.
    function rows(top) {
        var rects = [];
        Array.prototype.forEach.call(top.children, function (child) {
            var items = window.getComputedStyle(child).display === 'contents' ? Array.prototype.slice.call(child.children) : [child];
            items.forEach(function (el) {
                var r = el.getBoundingClientRect();
                if (r.width > 0 && r.height > 0) { rects.push(r); }
            });
        });
        rects.sort(function (a, b) { return a.top - b.top; });
        var count = 0;
        var bottom = -Infinity;
        rects.forEach(function (r) {
            if (r.top >= bottom - 2) { count++; bottom = r.bottom; } else { bottom = Math.max(bottom, r.bottom); }
        });
        return count;
    }

    api.v = VERSION;

    api.fit = function () {
        var top = bar();
        var items = api.items.filter(attached).sort(function (a, b) { return a.order - b.order; });
        if (!top || !items.length) {
            // no button of ours on this page: nothing to fit until one registers again
            api.stopWatching();
            return;
        }
        api.watch(); // a button that is on the page again without a new registration: the bar is watched again
        fitting = true;
        try {
            var apply = function (on) { items.forEach(function (item, i) { item.set(on[i]); }); };
            var first = function (k) { return items.map(function (item, i) { return i < k; }); };
            var choice = first(0);
            if (window.innerWidth >= 600) {
                apply(choice);
                var none = rows(top);
                apply(first(items.length));
                var all = rows(top);
                if (all < none) {
                    for (var k = 1; k <= items.length; k++) {
                        choice = first(k);
                        apply(choice);
                        if (k === items.length || rows(top) <= all) { break; }
                    }
                    // the last step of the choice is needed, an earlier one may not be any more
                    for (var i = k - 2; i >= 0; i--) {
                        choice[i] = false;
                        apply(choice);
                        if (rows(top) > all) { choice[i] = true; }
                    }
                }
            }
            apply(choice);
        } catch (e) {
            // the buttons keep what they show
        }
        // the class changes this fit made are no reason for another fit
        if (observer && typeof observer.takeRecords === 'function') {
            try { observer.takeRecords(); } catch (e2) { /* nothing to drop */ }
        }
        // an observer an older copy left behind reports them all the same, right after this, and must not start it again
        Promise.resolve().then(function () { fitting = false; });
    };

    api.schedule = function () {
        if (fitting) { return; }
        window.clearTimeout(timer);
        timer = window.setTimeout(function () { (window.fwTopBar || api).fit(); }, 60);
    };

    api.register = function (item) {
        api.items = api.items.filter(function (it) { return it.el !== item.el && attached(it); });
        api.items.push(item);
        api.watch();
        api.schedule();
    };

    api.stopWatching = function () {
        if (observer) {
            try { observer.disconnect(); } catch (e) { /* already gone */ }
        }
        observer = null;
        observed = null;
    };

    api.watch = function () {
        if (!resizing) {
            resizing = true;
            window.addEventListener('resize', function () { (window.fwTopBar || api).schedule(); });
        }
        var top = bar();
        if (top && observed !== top && typeof window.MutationObserver === 'function') {
            api.stopWatching(); // a replaced bar: its observer goes
            observed = top;
            // also a control shown or hidden by its style or class (Matomo shows Manage Dashboard so, after
            // the dashboard has loaded); not the title, which the buttons change themselves
            observer = new window.MutationObserver(function () { (window.fwTopBar || api).schedule(); });
            observer.observe(top, {
                childList: true, subtree: true, characterData: true,
                attributes: true, attributeFilter: ['style', 'class', 'hidden'],
            });
        }
    };

    window.fwTopBar = api;
})();
