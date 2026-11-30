/**
 * Schedule screen: the Suggestions block under the sequence.
 *
 * Each time the sequence changes it asks the server which library assets would make
 * sense next, given the last item, what is already in the sequence and the time left
 * in the block, and lists them with the reasons and an Add button.
 * Needs telemetry-engine.js (window.createRow, the "telemetry:block" event) and the
 * localized `telemetryData` {ajaxUrl, libraryNonce}.
 */
(function () {
    'use strict';
    var box = document.getElementById('tm-suggest');
    var cont = document.getElementById('xmltv-programs-container');
    var cfg = window.telemetryData;
    if (!box || !cont || !cfg || !window.fetch) return;
    var list = document.getElementById('tm-suggest-list');
    var why = document.getElementById('tm-suggest-why');
    var toggle = document.getElementById('tm-suggest-toggle');
    var CATS = { feature: 'Feature', live: 'Live', promo: 'Promo', commercial: 'Ad', broll: 'B-roll' };
    var block = null, timer = null, req = 0, lastSent = '', items = [];

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function tc(s) { s = Math.max(0, Math.round(+s || 0)); var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60; return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m + ':' + (x < 10 ? '0' : '') + x; }
    function val(row, f) { var el = row.querySelector('[name$="[' + f + ']"]'); return el ? String(el.value || '').trim() : ''; }
    function store(k, v) { try { if (v === undefined) return window.localStorage.getItem(k); window.localStorage.setItem(k, v); } catch (e) { return null; } }

    function context() {
        var rows = Array.prototype.slice.call(cont.querySelectorAll('.xmltv-row'));
        var fields = function (r) { return { title: val(r, 'title'), url: val(r, 'url'), series: val(r, 'series'), episode_num: val(r, 'episode_num'), category: val(r, 'category'), rating: val(r, 'rating'), date: val(r, 'date') }; };
        // Breaks placed in the sequence say nothing about what program should come next.
        var programs = rows.filter(function (r) { var c = val(r, 'category'); return c !== 'promo' && c !== 'commercial' && c !== 'broll'; });
        var last = programs.length ? fields(programs[programs.length - 1]) : {};
        return {
            list: 'main',
            remaining: block ? Math.max(0, block.target - block.run) : 0,
            last: last,
            used: rows.map(function (r) { return { title: val(r, 'title'), url: val(r, 'url') }; })
        };
    }

    function render(ctx) {
        // With nothing to suggest the block still shows while "Fill it for me" has room to work.
        var fb = document.getElementById('tm-fill-btn');
        if (!items.length) { list.innerHTML = ''; why.textContent = ctx.remaining > 0 ? tc(ctx.remaining) + ' left in this block' : ''; box.hidden = !(fb && !fb.hidden); return; }
        box.hidden = false;
        var bits = [];
        if (ctx.remaining > 0) bits.push(tc(ctx.remaining) + ' left in this block');
        else if (block && block.run > block.target) bits.push('The block is ' + tc(block.run - block.target) + ' over');
        else if (block) bits.push('The block is full');
        if (ctx.last && ctx.last.title) bits.push('after "' + ctx.last.title + '"');
        why.textContent = bits.join(' · ');
        list.innerHTML = items.map(function (s, i) {
            var it = s.item, cat = String(it.category || 'feature').toLowerCase();
            var reasons = (s.reasons || []).map(esc).join(' · ');
            return '<li class="tm-suggest-item' + (s.fits ? '' : ' is-over') + '">'
                + '<div class="tm-suggest-text"><strong>' + esc(it.title) + '</strong>'
                + '<span class="tm-suggest-meta"><span class="tm-tc">' + tc(it.duration) + '</span> <span class="tm-cat-tag" data-cat="' + esc(cat) + '">' + esc(CATS[cat] || cat) + '</span></span>'
                + '<span class="tm-suggest-why">' + (s.fit ? '<span class="tm-suggest-fit">' + esc(s.fit) + '</span>' : '') + (s.fit && reasons ? ' · ' : '') + reasons + '</span></div>'
                + '<button type="button" class="tm-btn is-small" data-suggest="' + i + '" aria-label="' + esc('Add ' + it.title + ' to the sequence') + '"><span class="dashicons dashicons-plus-alt2"></span>Add</button>'
                + '</li>';
        }).join('');
    }

    function load() {
        var ctx = context();
        var body = JSON.stringify(ctx);
        if (body === lastSent) return;
        lastSent = body;
        var mine = ++req;
        var fd = new FormData();
        fd.append('action', 'telemetry_suggest');
        fd.append('nonce', cfg.libraryNonce || '');
        fd.append('context', body);
        fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (mine !== req) return;
                items = j && j.success && j.data && j.data.suggestions ? j.data.suggestions : [];
                render(ctx);
            })
            .catch(function () { if (mine === req) { items = []; box.hidden = true; } });
    }
    function soon() { clearTimeout(timer); timer = setTimeout(load, 350); }

    document.addEventListener('telemetry:block', function (e) { block = e.detail; soon(); });
    cont.addEventListener('change', soon);
    list.addEventListener('click', function (e) {
        var b = e.target.closest('[data-suggest]');
        if (!b) return;
        var s = items[+b.getAttribute('data-suggest')];
        if (!s || !window.createRow) return;
        var row = window.createRow('main', Object.assign({}, s.item, { time: '', locked: false }));
        if (row && window.flashRow) window.flashRow(row);
        if (window.tmToast) window.tmToast('Added "' + s.item.title + '" to the sequence.');
        soon();
    });
    function setOpen(open) {
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        list.hidden = !open;
        box.classList.toggle('is-closed', !open);
    }
    toggle.addEventListener('click', function () { var open = toggle.getAttribute('aria-expanded') !== 'true'; setOpen(open); store('tm_suggest_open', open ? '1' : '0'); });
    setOpen(store('tm_suggest_open') !== '0');
    soon();
})();
