/* Shows half of the visitors a changed product page. Without a running test it does nothing and saves nothing. */
(function (data) {
    'use strict';
    var w = window, doc = document, KEY = 'cp_visit';

    function path(p) {
        try { p = decodeURIComponent(p); } catch (e) { /* stays as it is */ }
        return p.replace(/\/+$/, '');
    }
    function words(s) { return (s || '').replace(/\s+/g, ' ').trim(); }
    function ready(f) { if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', f); else f(); }
    function tell(what) {
        var body = JSON.stringify(what);
        if (!(navigator.sendBeacon && navigator.sendBeacon(data.base + '/seen', body))) fetch(data.base + '/seen', { method: 'POST', body: body, mode: 'no-cors', keepalive: true }).catch(function () {});
    }
    function titles(old) { return Array.prototype.filter.call(doc.querySelectorAll('h1'), function (h) { return words(h.textContent) === words(old); }); }
    // Only ever plain text, never code.
    function change(t) {
        var found = titles(t.old);
        if (!found.length) return false;
        if (t.what === 'title') found.forEach(function (h) { h.textContent = t.new; });
        else {
            var p = doc.createElement('p');
            p.className = 'commercepilot-note';
            p.textContent = t.new;
            found[0].insertAdjacentElement('afterend', p);
        }
        return true;
    }
    function saved() { try { return w.localStorage.getItem(KEY); } catch (e) { return null; } }
    function visitor() {
        var v = saved();
        if (/^[0-9a-f]{32}$/.test(v || '')) return v;
        try {
            v = Array.prototype.map.call(w.crypto.getRandomValues(new Uint8Array(16)), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
            w.localStorage.setItem(KEY, v);
            return v;
        } catch (e) { return null; }
    }
    // Asks the shop's own cookie banner. Who says no sees the old page and is not counted.
    function allowed(yes) {
        if (w.commercePilotConsent === false || (typeof w.wp_has_consent === 'function' && !w.wp_has_consent('statistics'))) return;
        if (!(w.Shopify && w.Shopify.loadFeatures)) return yes();
        w.Shopify.loadFeatures([{ name: 'consent-tracking-api', version: '0.1' }], function (error) {
            if (!error && w.Shopify.customerPrivacy && w.Shopify.customerPrivacy.analyticsProcessingAllowed()) yes();
        });
    }
    function preview(token) {
        fetch(data.base + '/preview/' + encodeURIComponent(token)).then(function (r) { if (!r.ok) throw 0; return r.json(); }).then(function (t) {
            ready(function () {
                var ok = change(t), bar = doc.createElement('div');
                bar.textContent = ok ? 'Preview of the new page. Only you see this.' : 'The product title was not found on this page, so this test cannot run here.';
                bar.style.cssText = 'position:fixed;left:0;right:0;bottom:0;z-index:2147483647;padding:12px 16px;text-align:center;font:600 15px sans-serif;color:#fff;background:' + (ok ? '#1d4ed8' : '#b42318');
                doc.body.appendChild(bar);
            });
        }).catch(function () {});
    }

    var token = new URLSearchParams(w.location.search).get('cp_preview');
    if (token) return preview(token);
    if (navigator.webdriver) return;
    var here = path(w.location.pathname);

    // WooCommerce shows the order number in the address of its thank-you page.
    var order = here.match(/\/order-received\/(\d{1,20})$/);
    if (order && saved()) return tell({ v: saved(), o: order[1] });

    var tests = data.tests.filter(function (t) { return here.slice(-t.path.length) === t.path; });
    if (!tests.length) return;
    allowed(function () {
        ready(function () {
            var v = visitor();
            if (!v) return;
            var seen = [], missed = [];
            tests.forEach(function (t) {
                var at = (t.id % 16) * 2, isNew = parseInt(v.slice(at, at + 2), 16) % 2 === 1;
                (titles(t.old).length && (!isNew || change(t)) ? seen : missed).push(t.id);
            });
            tell({ v: v, s: seen, m: missed });
            // Shopify hands this number on to the order, so the sale can be counted.
            if (seen.length && w.Shopify) fetch(((w.Shopify.routes && w.Shopify.routes.root) || '/') + 'cart/update.js', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ attributes: { _cp_visit: v } }) }).catch(function () {});
        });
    });
})(__DATA__);
