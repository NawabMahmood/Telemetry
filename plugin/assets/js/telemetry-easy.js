/**
 * Ease-of-use features that live on every screen or on the Schedule screen:
 *   - Search (the magnifier in the top bar, or Ctrl+K)
 *   - Publish (Schedule): save, check, and show the links to share; with a publish endpoint set, Check and Publish send the schedule
 *   - Fill it for me (Schedule): fill the rest of the block from the Library
 *   - Undo and redo for the Schedule lists (Ctrl+Z, Ctrl+Y)
 *   - Everyday words (when body has class tm-plain)
 * Data: `telemetryEasy` {ajaxUrl, nonce, channel}; `telemetryData` on the Schedule screen.
 */
(function () {
    'use strict';
    var cfg = window.telemetryEasy || {};
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function post(action, fields, nonce) {
        var fd = new FormData();
        fd.append('action', action);
        fd.append('nonce', nonce || cfg.nonce || '');
        Object.keys(fields || {}).forEach(function (k) { fd.append(k, fields[k]); });
        return fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
    }
    function typing(el) { return el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT' || el.isContentEditable); }
    function overlay(cls, label) {
        var o = document.createElement('div');
        o.className = 'tm-overlay ' + cls;
        o.innerHTML = '<div class="tm-overlay-box" role="dialog" aria-modal="true" aria-label="' + esc(label) + '"></div>';
        var host = document.querySelector('.tm') || document.body;
        host.appendChild(o);
        var last = document.activeElement;
        var close = function () { o.remove(); document.removeEventListener('keydown', onKey, true); if (last && last.focus) last.focus(); };
        var onKey = function (e) { if (e.key === 'Escape') { e.preventDefault(); close(); } };
        document.addEventListener('keydown', onKey, true);
        o.addEventListener('mousedown', function (e) { if (e.target === o) close(); });
        return { el: o, box: o.firstChild, close: close };
    }

    /* ---------------------------------------------------------------- search */
    var openBtn = document.getElementById('tm-search-open');
    function openSearch() {
        if (document.querySelector('.tm-search-overlay')) return;
        var ov = overlay('tm-search-overlay', 'Search Telemetry');
        ov.box.innerHTML = '<div class="tm-search-row"><span class="dashicons dashicons-search" aria-hidden="true"></span><input type="search" id="tm-search-q" placeholder="Search screens, settings, videos, help…" autocomplete="off" aria-label="Search" aria-controls="tm-search-list"></div>'
            + '<ul id="tm-search-list" class="tm-search-list" role="listbox"></ul><p class="tm-search-hint">Type to search. Up and down arrows to move, Enter to open, Esc to close.</p>';
        var q = ov.box.querySelector('#tm-search-q'), list = ov.box.querySelector('#tm-search-list'), hint = ov.box.querySelector('.tm-search-hint');
        var items = [], at = 0, req = 0, timer = null;
        function paint() {
            list.innerHTML = items.map(function (r, i) { return '<li role="option" aria-selected="' + (i === at) + '"><a href="' + esc(r.url) + '"' + (i === at ? ' class="is-at"' : '') + '><span class="tm-search-type">' + esc(r.type) + '</span><span>' + esc(r.label) + '</span></a></li>'; }).join('');
            hint.textContent = items.length ? '' : (q.value.trim() ? 'Nothing matches "' + q.value.trim() + '". Try a shorter word.' : 'Type to search. Up and down arrows to move, Enter to open, Esc to close.');
            var cur = list.querySelector('.is-at'); if (cur) cur.scrollIntoView({ block: 'nearest' });
        }
        function run() {
            var text = q.value.trim(), mine = ++req;
            if (!text) { items = []; paint(); return; }
            post('telemetry_search', { q: text }).then(function (j) { if (mine !== req) return; items = j && j.success ? j.data.results : []; at = 0; paint(); }).catch(function () {});
        }
        q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 140); });
        q.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown') { e.preventDefault(); if (items.length) { at = (at + 1) % items.length; paint(); } }
            else if (e.key === 'ArrowUp') { e.preventDefault(); if (items.length) { at = (at + items.length - 1) % items.length; paint(); } }
            else if (e.key === 'Enter') { e.preventDefault(); if (items[at]) { var u = items[at].url; var same = u.split('#')[0] === window.location.href.split('#')[0]; window.location.href = u; if (same) { ov.close(); window.location.reload(); } } }
        });
        q.focus();
    }
    if (openBtn) openBtn.addEventListener('click', openSearch);
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && e.key.toLowerCase() === 'k' && openBtn) { e.preventDefault(); openSearch(); }
        else if (e.key === '/' && !typing(document.activeElement) && openBtn && !e.ctrlKey && !e.metaKey && !document.querySelector('.tm-overlay, .tm-dialog')) { e.preventDefault(); openSearch(); }
    });

    /* ---------------------------------------------------------------- everyday words */
    if (document.body.classList.contains('tm-plain')) {
        var WORDS = [
            [/\bB-roll fill\b/g, 'Filler'], [/\bB-roll\b/g, 'Filler'], [/\bb-roll\b/g, 'filler'],
            [/\bPre-flight check\b/g, 'Safety check'], [/\bPre-flight\b/g, 'Safety check'], [/\bpre-flight\b/g, 'safety check'],
            [/\bPrimary Sequence\b/g, 'Lineup'], [/\bSequence\b/g, 'Lineup'], [/\bsequence\b/g, 'lineup'],
            [/\bAs-run record\b/g, 'Aired log'], [/\bAs-run\b/g, 'Aired log'], [/\bas-run record\b/g, 'aired log'], [/\bas-run\b/g, 'aired log'],
            [/\b(\d+)-hour blocks\b/g, '$1-hour cycles'], [/\bBlock length\b/g, 'Cycle length'], [/\bBlock full\b/g, 'Cycle full'], [/\bblocks\b/g, 'cycles'], [/\bblock\b/g, 'cycle'],
            [/\bFixed events\b/g, 'Fixed-time shows'], [/\bfixed events\b/g, 'fixed-time shows'],
            [/\bplayout log\b/g, 'playback log'], [/\bplayout system\b/g, 'playback system'], [/\bPlayout\b/g, 'Playback'],
            [/\bInterstitials\b/g, 'Breaks'], [/\binterstitials\b/g, 'breaks'],
        ];
        var swap = function (t) { var o = t; for (var i = 0; i < WORDS.length; i++) o = o.replace(WORDS[i][0], WORDS[i][1]); return o; };
        var skip = function (n) { var p = n.parentElement; return !p || p.closest('script, style, textarea, code, pre, input, .tm-code, [data-keep-words], .xmltv-row .row-title'); };
        var walk = function (root) {
            if (root.nodeType === 3) { if (!skip(root)) { var a = root.nodeValue, b = swap(a); if (a !== b) root.nodeValue = b; } return; }
            if (root.nodeType !== 1) return;
            var w = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, null), n, list = [];
            while ((n = w.nextNode())) list.push(n);
            list.forEach(function (t) { if (!skip(t)) { var a = t.nodeValue, b = swap(a); if (a !== b) t.nodeValue = b; } });
            (root.querySelectorAll ? root.querySelectorAll('[title], [aria-label], [placeholder], [data-confirm]') : []).forEach(function (el) {
                ['title', 'aria-label', 'placeholder', 'data-confirm'].forEach(function (at) { var v = el.getAttribute(at); if (v) { var nv = swap(v); if (nv !== v) el.setAttribute(at, nv); } });
            });
        };
        var app = document.querySelector('.tm');
        if (app) {
            walk(app);
            var busy = false;
            new MutationObserver(function (muts) {
                if (busy) return; busy = true;
                muts.forEach(function (m) { if (m.type === 'characterData') walk(m.target); else m.addedNodes.forEach(walk); });
                busy = false;
            }).observe(app, { childList: true, subtree: true, characterData: true });
        }
    }

    /* ---------------------------------------------------------------- Schedule screen only */
    var cont = document.getElementById('xmltv-programs-container');
    if (!cont) return;
    var LISTS = { main: 'xmltv-programs-container', interstitial: 'xmltv-interstitial-container', broll: 'xmltv-broll-container', fixed: 'xmltv-fixed-container' };
    var FIELDS = ['title', 'desc', 'url', 'url_status', 'vod_source', 'sub_title', 'episode_num', 'icon_url', 'rating', 'date', 'category', 'series', 'time'];
    function val(row, f) { var el = row.querySelector('[name$="[' + f + ']"]'); return el ? (el.type === 'checkbox' ? (el.checked ? '1' : '') : String(el.value || '')) : ''; }

    /* ---- undo and redo ---- */
    function snapshot() {
        var s = {};
        Object.keys(LISTS).forEach(function (list) {
            var c = document.getElementById(LISTS[list]);
            s[list] = c ? Array.prototype.map.call(c.querySelectorAll('.xmltv-row'), function (row) {
                var it = { duration: window.parseDuration(val(row, 'duration')), locked: val(row, 'locked') === 'true', is_new: val(row, 'is_new'), is_live: val(row, 'is_live') };
                FIELDS.forEach(function (f) { it[f] = val(row, f); });
                // An unlocked row's start time is worked out from the rows above it. Leaving it out keeps a
                // recalculation from looking like an edit (which made the first Undo appear to do nothing).
                if (list === 'main' && !it.locked) it.time = '';
                return it;
            }) : [];
        });
        return JSON.stringify(s);
    }
    var stack = [], at = -1, restoring = false;
    var undoBtn = document.getElementById('tm-undo'), redoBtn = document.getElementById('tm-redo');
    function buttons() { if (undoBtn) undoBtn.disabled = at <= 0; if (redoBtn) redoBtn.disabled = at >= stack.length - 1; }
    function remember() {
        if (restoring) return;
        var s = snapshot();
        if (stack[at] === s) return;
        stack = stack.slice(0, at + 1); stack.push(s);
        if (stack.length > 80) stack.shift();
        at = stack.length - 1;
        buttons();
    }
    function restore(json) {
        restoring = true;
        var s = JSON.parse(json);
        Object.keys(LISTS).forEach(function (list) {
            var c = document.getElementById(LISTS[list]);
            if (!c) return;
            c.querySelectorAll('.xmltv-row').forEach(function (r) { r.remove(); });
            (s[list] || []).forEach(function (it) {
                var row = window.createRow(list, it, { skipUpdate: true });
                if (!row) return;
                var ser = row.querySelector('[name$="[series]"]'); if (ser) ser.value = it.series || '';
                if (list !== 'main' && list !== 'fixed') { var tm = row.querySelector('[name$="[time]"]'); if (tm && it.time) tm.value = it.time; }
            });
            if (window.updateSimpleCalculations) window.updateSimpleCalculations(c);
        });
        if (window.updateLiveCalculations) window.updateLiveCalculations();
        document.dispatchEvent(new Event('tm:edited'));
        setTimeout(function () { restoring = false; buttons(); }, 0);
    }
    window.tmUndo = function () { if (at <= 0) return false; at--; restore(stack[at]); if (window.tmToast) window.tmToast('Undone.', { action: 'Redo', run: window.tmRedo }); return true; };
    window.tmRedo = function () { if (at >= stack.length - 1) return false; at++; restore(stack[at]); if (window.tmToast) window.tmToast('Redone.', { action: 'Undo', run: window.tmUndo }); return true; };
    document.addEventListener('telemetry:block', function () { setTimeout(remember, 0); });
    document.addEventListener('tm:edited', function () { setTimeout(remember, 0); });
    if (undoBtn) undoBtn.addEventListener('click', window.tmUndo);
    if (redoBtn) redoBtn.addEventListener('click', window.tmRedo);
    document.addEventListener('keydown', function (e) {
        if (!(e.ctrlKey || e.metaKey) || e.altKey) return;
        var k = e.key.toLowerCase();
        if (k !== 'z' && k !== 'y') return;
        // Inside a text box, Ctrl+Z belongs to the typing; a row's own fields are covered when they lose focus.
        var el = document.activeElement;
        if (el && (el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && /^(text|url|search|number|time|date)$/.test(el.type)) || el.isContentEditable)) return;
        if (document.querySelector('.tm-dialog, .tm-overlay')) return;
        e.preventDefault();
        if (k === 'y' || e.shiftKey) window.tmRedo(); else window.tmUndo();
    });
    setTimeout(remember, 600);   // the state the page loaded with

    /* ---- fill it for me ---- */
    var fillBtn = document.getElementById('tm-fill-btn'), sugBox = document.getElementById('tm-suggest'), block = null;
    function context() {
        var rows = Array.prototype.slice.call(cont.querySelectorAll('.xmltv-row'));
        var fields = function (r) { return { title: val(r, 'title'), url: val(r, 'url'), series: val(r, 'series'), episode_num: val(r, 'episode_num'), category: val(r, 'category'), rating: val(r, 'rating'), date: val(r, 'date') }; };
        var progs = rows.filter(function (r) { var c = val(r, 'category'); return c !== 'promo' && c !== 'commercial' && c !== 'broll'; });
        return { remaining: block ? Math.max(0, block.target - block.run) : 0, last: progs.length ? fields(progs[progs.length - 1]) : {}, used: rows.map(function (r) { return { title: val(r, 'title'), url: val(r, 'url') }; }) };
    }
    document.addEventListener('telemetry:block', function (e) {
        block = e.detail;
        if (!fillBtn) return;
        var room = block.target - block.run >= 60;
        fillBtn.hidden = !room;
        // The Suggestions block may have nothing to suggest yet; show it anyway so the button is reachable.
        if (room && sugBox && sugBox.hidden) sugBox.hidden = false;
    });
    if (fillBtn) fillBtn.addEventListener('click', function () {
        var ctx = context();
        if (ctx.remaining < 60) return;
        fillBtn.disabled = true;
        post('telemetry_fill', { context: JSON.stringify(ctx) }, (window.telemetryData || {}).libraryNonce).then(function (j) {
            fillBtn.disabled = false;
            var items = j && j.success ? j.data.items : [];
            if (!items.length) { if (window.tmToast) window.tmToast('Nothing in the Library fits the time left. Add more videos, or turn on filler under Gaps and breaks.'); return; }
            var first = null;
            items.forEach(function (it, i) { var row = window.createRow('main', Object.assign({}, it, { time: '', locked: false }), { skipUpdate: i < items.length - 1 }); if (!first) first = row; });
            if (first && window.flashRow) window.flashRow(first);
            if (window.tmToast) window.tmToast('Added ' + items.length + (items.length === 1 ? ' program' : ' programs') + ' (' + window.formatDuration(j.data.seconds) + ').', { action: 'Undo', run: window.tmUndo });
        }).catch(function () { fillBtn.disabled = false; });
    });

    /* ---- publish ---- */
    var pubBtn = document.getElementById('tm-publish-btn'), saveBtn = document.querySelector('button[name="xmltv_save_settings"]'), changes = document.getElementById('tm-changes-btn');
    var channel = cfg.channel || (function () { var el = document.querySelector('input[name="xmltv_active_channel"], input[name="channel"]'); return el ? el.value : ''; })();
    function unsaved() { return changes && /\d/.test(changes.textContent) && !/^\s*No /i.test(changes.textContent); }
    function flag(v) { try { if (v === undefined) return window.sessionStorage.getItem('tm_publish'); if (v === null) window.sessionStorage.removeItem('tm_publish'); else window.sessionStorage.setItem('tm_publish', v); } catch (e) { return null; } }
    // With a publish endpoint saved (Settings > AWS MediaTailor), the window can send the schedule itself.
    // Check asks the endpoint to test the schedule and changes nothing; Publish sends it for real.
    function sendSection(d) {
        var s = d.send;
        if (!s) return '';
        if (!s.ready) return '<h3 class="tm-publish-h">Send to MediaTailor</h3><p class="tm-publish-send-note">A publish endpoint is set, but its key isn\'t saved yet. <a href="' + esc(s.settings) + '">Add the key</a></p>';
        return '<h3 class="tm-publish-h">Send to MediaTailor</h3>'
            + '<p class="tm-publish-send-note">Sends the saved schedule to <strong>' + esc(s.host) + '</strong> for the AWS channel <strong>' + esc(s.channel) + '</strong>. Check only tests it and changes nothing.</p>'
            + '<p class="tm-publish-send"><button type="button" class="tm-btn" data-send="1">Check</button><button type="button" class="tm-btn is-primary" data-send="0"' + (d.errors ? ' disabled title="Fix the problems above first"' : '') + '>Publish</button><span class="tm-muted" data-send-wait hidden></span></p>'
            + '<div class="tm-publish-result" data-send-result role="status" aria-live="polite"></div>';
    }
    function sendResult(r) {
        var li = function (x) { return '<li>' + esc(x) + '</li>'; };
        return '<p class="tm-publish-result-head"><span class="tm-dot is-' + (r.ok ? 'ok' : 'bad') + '"></span><strong>' + esc(r.title) + '</strong></p>'
            + (r.lines && r.lines.length ? '<ul>' + r.lines.map(li).join('') + '</ul>' : '')
            + (r.errors && r.errors.length ? '<ul class="tm-publish-result-errors">' + r.errors.map(li).join('') + (r.more ? li('And ' + r.more + ' more.') : '') + '</ul>' : '');
    }
    function runSend(box, dry) {
        var btns = [].slice.call(box.querySelectorAll('[data-send]')), wait = box.querySelector('[data-send-wait]'), out = box.querySelector('[data-send-result]');
        var was = btns.map(function (b) { return b.disabled; });
        btns.forEach(function (b) { b.disabled = true; });
        wait.hidden = false; wait.textContent = (dry ? 'Checking' : 'Publishing') + '… this can take up to a minute.';
        out.innerHTML = '';
        var done = function (r) { btns.forEach(function (b, i) { b.disabled = was[i]; }); wait.hidden = true; out.innerHTML = sendResult(r); };
        // If Telemetry itself gives no answer, a check still changed nothing, but a publish may have gone through.
        var unsure = dry ? 'Nothing was changed.' : 'It isn\'t known whether the schedule was accepted. Run Check to see what the endpoint has now.';
        post('telemetry_publish_send', { channel: channel, dry_run: dry ? '1' : '0' }).then(function (j) {
            if (j && j.success && j.data) done(j.data);
            else done({ ok: false, title: 'The request was not sent', lines: ['Reload the page and try again.', 'Nothing was changed.'] });
        }).catch(function () { done({ ok: false, title: 'Telemetry gave no answer', lines: [unsure] }); });
    }
    function showPublish() {
        var ov = overlay('tm-publish-overlay', 'Publish');
        ov.box.innerHTML = '<p class="tm-publish-wait">Checking the saved schedule…</p>';
        post('telemetry_publish', { channel: channel }).then(function (j) {
            if (!j || !j.success) { ov.box.innerHTML = '<p>The schedule could not be checked. Reload the page and try again.</p><p><button type="button" class="tm-btn" data-x>Close</button></p>'; ov.box.querySelector('[data-x]').addEventListener('click', ov.close); return; }
            var d = j.data, dot = { ok: 'ok', warn: 'warn', error: 'bad' };
            var head = d.errors ? 'Fix ' + d.errors + (d.errors === 1 ? ' problem' : ' problems') + ' before publishing' : (d.warnings ? 'Ready to publish, with ' + d.warnings + (d.warnings === 1 ? ' thing' : ' things') + ' to look at' : 'Ready to publish');
            ov.box.innerHTML = '<header class="tm-publish-head"><span class="tm-dot is-' + (d.errors ? 'bad' : (d.warnings ? 'warn' : 'ok')) + '"></span><h2>' + esc(head) + '</h2><button type="button" class="tm-icon" data-x aria-label="Close">&times;</button></header>'
                + '<p class="tm-muted" style="margin:0 0 10px">' + esc(d.name) + ' · the schedule as last saved</p>'
                + '<ul class="tm-publish-checks">' + d.checks.map(function (c) { return '<li><span class="tm-dot is-' + dot[c.level] + '"></span><span>' + esc(c.text) + (c.fix && c.level !== 'ok' ? ' <a href="' + esc(c.fix.url) + '">' + esc(c.fix.label) + '</a>' : '') + '</span></li>'; }).join('') + '</ul>'
                + sendSection(d)
                + '<h3 class="tm-publish-h">Links to share</h3>'
                + '<ul class="tm-publish-links">' + d.links.map(function (l, i) { return '<li><div><strong>' + esc(l.label) + '</strong><span class="tm-muted">' + esc(l.hint) + '</span></div><input type="text" readonly value="' + esc(l.url) + '" aria-label="' + esc(l.label) + ' link" id="tm-pl-' + i + '"><button type="button" class="tm-btn is-small" data-copy-link="tm-pl-' + i + '">Copy</button><a class="tm-btn is-small" href="' + esc(l.url) + '" target="_blank" rel="noopener">Open</a></li>'; }).join('') + '</ul>'
                + '<p class="tm-hint" style="margin:10px 0 0">Each link always gives the latest saved schedule, so you share it once. Anyone with a link can read that feed. Run Pre-flight for a full check of every video.</p>';
            ov.box.querySelector('[data-x]').addEventListener('click', ov.close);
            ov.box.addEventListener('click', function (e) {
                var sb = e.target.closest('[data-send]');
                if (sb) { if (!sb.disabled) runSend(ov.box, sb.getAttribute('data-send') === '1'); return; }
                var b = e.target.closest('[data-copy-link]'); if (!b) return;
                var inp = document.getElementById(b.getAttribute('data-copy-link')); inp.select();
                var done = function () { b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy'; }, 1600); };
                if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(inp.value).then(done, function () { document.execCommand('copy'); done(); }); else { document.execCommand('copy'); done(); }
            });
            var f = ov.box.querySelector('[data-copy-link]'); if (f) f.focus();
        }).catch(function () { ov.box.innerHTML = '<p>The schedule could not be checked. Reload the page and try again.</p>'; });
    }
    if (pubBtn) pubBtn.addEventListener('click', function () {
        if (unsaved() && saveBtn) { flag('1'); if (window.tmToast) window.tmToast('Saving first…'); saveBtn.click(); return; }
        showPublish();
    });
    // After the save that Publish asked for (or arriving from Home's Publish button), open the dialog.
    if (flag() === '1' || window.location.hash === '#publish') {
        var saved = flag() === '1';
        flag(null);
        if (window.location.hash === '#publish') history.replaceState(null, '', window.location.pathname + window.location.search);
        if (pubBtn && (!saved || document.querySelector('.notice-success'))) setTimeout(showPublish, 350);
    }
})();
