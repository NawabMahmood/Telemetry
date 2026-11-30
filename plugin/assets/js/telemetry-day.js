/**
 * Telemetry — Day editor (view=day)
 *
 * One date on a vertical timeline (left) and a content finder (right). Items are
 * pinned where they're dropped; Autofill asks the server to add breaks and B-roll
 * by the channel's own policy. What the timeline draws follows the scheduler's
 * splice_day() rules: an item running into the next one is cut there, empty time
 * is off air, a program still playing at midnight finishes unless something is
 * pinned before it ends, and after the day the regular schedule resumes at its
 * next event boundary.
 *
 * Data: #tm-day-data (JSON from Telemetry_Admin::render_day_view) and the
 * localized `telemetryDay` {ajaxUrl, libraryNonce, dayNonce}.
 */
(function () {
    'use strict';

    const dataEl = document.getElementById('tm-day-data');
    if (!dataEl) return;
    let D;
    try { D = JSON.parse(dataEl.textContent); } catch (e) { return; }
    const cfg = window.telemetryDay || {};
    const byId = (id) => document.getElementById(id);

    /* ------------------------------------------------------------------ *
     * Helpers
     * ------------------------------------------------------------------ */
    const esc = (t) => String(t == null ? '' : t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    const pad = (n) => String(n).padStart(2, '0');
    const tc = (s) => { s = Math.max(0, Math.round(s)); return pad(Math.floor(s / 3600)) + ':' + pad(Math.floor(s % 3600 / 60)) + ':' + pad(s % 60); };
    const human = (s) => {
        s = Math.max(0, Math.round(s));
        const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), sec = s % 60;
        if (h) return h + 'h ' + pad(m) + 'm';
        if (m) return m + 'm' + (sec ? ' ' + pad(sec) + 's' : '');
        return sec + 's';
    };
    // In-page dialogs from telemetry-engine.js, with the browser's own as a fallback.
    const ask = (text, opts) => (window.tmConfirm ? window.tmConfirm(text, opts) : Promise.resolve(window.confirm(text)));
    const tell = (text) => (window.tmAlert ? window.tmAlert(text) : Promise.resolve(window.alert(text)));
    const askText = (text, opts) => (window.tmPrompt ? window.tmPrompt(text, opts) : Promise.resolve(window.prompt(text, '')));
    const getStore = (k, d) => { try { const v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } };
    const setStore = (k, v) => { try { localStorage.setItem(k, v); } catch (e) {} };

    // Site-time labels. Offsets are [seconds after midnight, UTC offset] pairs, so a
    // 23- or 25-hour day still labels every moment correctly.
    const offsets = (D.offsets && D.offsets.length) ? D.offsets : [[0, 0]];
    const offAt = (e) => { let o = offsets[0][1]; for (const [t, off] of offsets) { if (e >= t) o = off; else break; } return o; };
    const wall = (e) => e + offAt(e) - offAt(0);                 // seconds since this date's local midnight
    const fromWall = (w) => {                                     // first moment with that wall-clock time
        for (let i = 0; i < offsets.length; i++) {
            const e = w - offsets[i][1] + offAt(0);
            const segEnd = i + 1 < offsets.length ? offsets[i + 1][0] : Infinity;
            if (e >= offsets[i][0] && e < segEnd) return e;
        }
        return w;
    };
    function clock(e, secs) {
        let w = wall(e);
        w = ((w % 86400) + 86400) % 86400;
        const h = Math.floor(w / 3600), m = Math.floor(w % 3600 / 60), s = w % 60;
        return (h % 12 || 12) + ':' + pad(m) + ((secs || s) ? ':' + pad(s) : '') + ' ' + (h < 12 ? 'AM' : 'PM');
    }
    const clock24 = (e) => tc(((wall(e) % 86400) + 86400) % 86400);
    function parseClock(str) {
        const m = String(str || '').trim().toLowerCase().match(/^(\d{1,2})(?::(\d{2}))?(?::(\d{2}))?\s*(am|pm|a|p)?$/);
        if (!m) return null;
        let h = +m[1]; const mi = +(m[2] || 0), s = +(m[3] || 0);
        if (m[4]) { if (h < 1 || h > 12) return null; h = h % 12 + (m[4][0] === 'p' ? 12 : 0); }
        if (h > 23 || mi > 59 || s > 59) return null;
        return h * 3600 + mi * 60 + s;
    }
    function parseDur(str) {
        const s = String(str || '').trim();
        if (/^\d+$/.test(s)) return parseInt(s, 10);
        const p = s.split(':').map((x) => parseInt(x, 10));
        if (!s || p.some(isNaN)) return null;
        if (p.length === 3) return p[0] * 3600 + p[1] * 60 + p[2];
        if (p.length === 2) return p[0] * 60 + p[1];
        return null;
    }
    const CATS = { feature: 'Feature', live: 'Live', promo: 'Promo', commercial: 'Ad', broll: 'B-roll' };
    const catOf = (c) => { c = String(c || '').toLowerCase(); return CATS[c] ? c : 'feature'; };
    const FIELDS = ['title', 'desc', 'url', 'vod_source', 'category', 'sub_title', 'episode_num', 'icon_url', 'rating', 'date', 'is_new', 'is_live'];
    const fieldsOf = (src) => { const o = {}; FIELDS.forEach((k) => { o[k] = src[k] == null ? '' : String(src[k]); }); o.category = o.category || 'feature'; return o; };

    /* ------------------------------------------------------------------ *
     * State
     * ------------------------------------------------------------------ */
    const DAY = D.dayLen;
    let uidSeq = 0;
    const mk = (it) => Object.assign(fieldsOf(it), {
        uid: 'i' + (++uidSeq),
        start: Math.max(0, Math.round(+it.start || 0)),
        duration: Math.max(1, Math.round(+it.duration || 0)),
        src_dur: Math.max(0, Math.round(+it.src_dur || +it.duration || 0)),
        fill: it.fill ? '1' : '',
    });
    let items = (D.items || []).filter((it) => +it.duration > 0).map(mk);
    let selected = null;
    let dirty = false;
    let pxPerMin = [1.5, 3, 6, 12].includes(+getStore('tm_day_zoom', '3')) ? +getStore('tm_day_zoom', '3') : 3;
    let snap = [1, 60, 300, 900, 1800].includes(+getStore('tm_day_snap', '300')) ? +getStore('tm_day_snap', '300') : 300;
    let showRef = getStore('tm_day_ref', '1') === '1';
    let L = null;          // current layout
    let insertAt = 0;
    let autofillMsg = null;
    const scale = () => pxPerMin / 60;   // px per second
    const y = (secs) => Math.round(secs * scale() * 100) / 100;

    /* ------------------------------------------------------------------ *
     * Layout: the same rules as Telemetry_Scheduler::splice_day()
     * ------------------------------------------------------------------ */
    function layout(list, opts) {
        opts = opts || {};
        const valid = list.map((it, i) => ({ it, i })).filter((x) => x.it.duration > 0 && x.it.start >= 0 && x.it.start < DAY && x.it.uid !== opts.exclude)
            .sort((a, b) => a.it.start - b.it.start || a.i - b.i);
        const rows = [], hidden = [];
        for (let k = 0; k < valid.length; k++) {
            const it = valid[k].it, nx = valid[k + 1];
            const s = it.start;
            let e = s + it.duration, cutBy = null;
            if (nx && nx.it.start < e) { e = nx.it.start; cutBy = nx.it; }
            if (e <= s) { hidden.push({ it, by: nx.it }); continue; }
            rows.push({ it, s, e, cutBy });
        }
        const first = rows.length ? rows[0].s : null;
        const end = rows.length ? Math.max(DAY, rows[rows.length - 1].e) : DAY;
        let carry = null, cursor = 0;
        if (D.carry) {
            const c = D.carry;
            const plays = (c.kind === 'program' || c.kind === 'interstitial') && String(c.category).toLowerCase() !== 'broll';
            const cend = plays ? Math.min(c.end, first === null ? end : first) : 0;
            carry = { c, plays, end: Math.max(0, cend), cut: plays && cend < c.end };
            cursor = carry.end;
        }
        const gaps = [];
        for (const r of rows) { if (r.s > cursor) gaps.push({ s: cursor, e: r.s }); cursor = Math.max(cursor, r.e); }
        if (cursor < end) gaps.push({ s: cursor, e: end });

        // Where the regular schedule picks up again.
        let resume = null;
        if (!D.nextCustom) {
            const reg = D.regular || [];
            const under = reg.find((r) => r.start < end && r.end > end);
            const nextProg = (from) => reg.find((r) => r.start >= from && r.kind === 'program');
            if (under && under.kind !== 'gap' && under.kind !== 'broll') {
                resume = { at: under.end, fillFrom: end, fillKind: (D.policy.broll && D.policy.brollCount) ? 'broll' : 'gap', next: nextProg(under.end) };
            } else {
                resume = { at: end, fillFrom: null, next: nextProg(end) };
            }
        }
        return { rows, hidden, carry, gaps, end, resume, carryEnd: carry ? carry.end : 0 };
    }

    /* ------------------------------------------------------------------ *
     * DOM
     * ------------------------------------------------------------------ */
    const el = {
        scroll: byId('tm-day-scroll'), canvas: byId('tm-day-canvas'), gutter: byId('tm-day-gutter'),
        ref: byId('tm-day-ref'), track: byId('tm-day-track'), summary: byId('tm-day-summary'),
        notes: byId('tm-day-notes'), state: byId('tm-day-state'), live: byId('tm-day-live'),
        insert: byId('tm-day-insert'), insertHint: byId('tm-day-insert-hint'),
        insp: byId('tm-day-inspector'), form: byId('tm-day-form'), payload: byId('tm-day-payload'),
        autofill: byId('tm-day-autofill'), head: byId('tm-day-head'),
    };
    const announce = (msg) => { if (el.live) { el.live.textContent = ''; setTimeout(() => { el.live.textContent = msg; }, 30); } };

    function canvasSecs() {
        let t = Math.max(DAY + 3600, L.end + 1800);
        if (L.resume) t = Math.max(t, L.resume.at + 1800);
        return Math.min(DAY + D.tail, t);
    }

    function blockHtml(r, opts) {
        const it = r.it, h = y(r.e - r.s);
        const cat = catOf(it.category);
        const size = h < 16 ? ' is-tiny' : (h < 42 ? ' is-short' : '');
        const cutSecs = it.duration - (r.e - r.s);
        const trimmed = it.src_dur > (r.e - r.s);
        const meta = human(r.e - r.s) + ' · ' + CATS[cat] + (cutSecs > 0 ? ' · cut ' + human(cutSecs) : '') + (it.fill ? ' · autofill' : '');
        if (opts && opts.ref) {
            return '<div class="tm-dblk is-ref' + size + (it.kind === 'gap' ? ' is-gapref' : '') + '" data-ref="' + opts.index + '" data-cat="' + (it.kind === 'gap' ? 'gap' : (it.kind === 'broll' ? 'broll' : cat)) + '" style="top:' + y(r.s) + 'px;height:' + Math.max(2, h) + 'px" title="' + esc(clock(r.s) + ' ' + it.title + ' (' + human(r.e - r.s) + ')') + '">'
                + '<span class="tm-dblk-time">' + esc(clock(r.s)) + '</span><span class="tm-dblk-title">' + esc(it.kind === 'gap' ? 'Off air' : it.title) + '</span></div>';
        }
        const label = clock(r.s) + ', ' + it.title + ', ' + human(r.e - r.s) + ', ' + CATS[cat] + (cutSecs > 0 ? ', cut ' + human(cutSecs) + ' short' : '') + (it.fill ? ', added by Autofill' : '');
        return '<div class="tm-dblk' + size + (it.fill ? ' is-fill' : '') + (cutSecs > 0 || trimmed ? ' is-cut' : '') + (it.uid === selected ? ' is-selected' : '') + '" role="listitem" tabindex="0" data-uid="' + it.uid + '" data-cat="' + cat + '" style="top:' + y(r.s) + 'px;height:' + Math.max(3, h) + 'px" aria-label="' + esc(label) + '" title="' + esc(clock(r.s, true) + '–' + clock(r.e, true) + '\n' + it.title + '\n' + meta) + '">'
            + '<span class="tm-dblk-grip" aria-hidden="true"></span>'
            + '<span class="tm-dblk-time">' + esc(clock(r.s)) + '</span>'
            + '<span class="tm-dblk-title">' + esc(it.title) + '</span>'
            + '<span class="tm-dblk-meta">' + esc(meta) + '</span>'
            + '<button type="button" class="tm-dblk-x" tabindex="-1" aria-label="' + esc('Remove ' + it.title) + '"><span class="dashicons dashicons-no-alt"></span></button>'
            + '</div>';
    }

    // Back-to-back B-roll that Autofill added reads as one stretch of filler, as in the guide grid.
    function groupRows(rows) {
        const out = [];
        rows.forEach((r) => {
            const isFill = r.it.fill && catOf(r.it.category) === 'broll';
            const last = out[out.length - 1];
            if (isFill && last && last.fillRun && last.e === r.s) { last.e = r.e; last.members.push(r.it.uid); return; }
            out.push(isFill ? { fillRun: true, s: r.s, e: r.e, members: [r.it.uid], first: r } : r);
        });
        return out.map((g) => (g.fillRun && g.members.length === 1 ? g.first : g));
    }
    function groupHtml(g) {
        const h = y(g.e - g.s);
        const size = h < 16 ? ' is-tiny' : (h < 42 ? ' is-short' : '');
        return '<div class="tm-dblk is-fill is-group' + size + '" data-cat="broll" data-members="' + g.members.join(' ') + '" style="top:' + y(g.s) + 'px;height:' + Math.max(3, h) + 'px" title="' + esc('B-roll fill, ' + clock(g.s, true) + '–' + clock(g.e, true) + ', ' + g.members.length + ' clips. Click to add something here; it replaces the fill.') + '">'
            + '<span class="tm-dblk-time">' + esc(clock(g.s)) + '</span>'
            + '<span class="tm-dblk-title">B-roll fill</span>'
            + '<span class="tm-dblk-meta">' + esc(human(g.e - g.s) + ' · ' + g.members.length + ' clips') + '</span>'
            + '<button type="button" class="tm-dblk-x" tabindex="-1" aria-label="Remove this B-roll fill"><span class="dashicons dashicons-no-alt"></span></button>'
            + '</div>';
    }

    // Undo and redo: every change to the day's items is remembered when the day is redrawn.
    const undoStack = []; let undoAt = -1, undoing = false;
    function undoRemember() {
        if (undoing) return;
        const s = JSON.stringify(items);
        if (undoStack[undoAt] === s) return;
        undoStack.length = undoAt + 1; undoStack.push(s);
        if (undoStack.length > 80) undoStack.shift();
        undoAt = undoStack.length - 1;
    }
    function undoGo(step) {
        const to = undoAt + step;
        if (to < 0 || to >= undoStack.length) { announce(step < 0 ? 'Nothing to undo.' : 'Nothing to redo.'); return; }
        undoAt = to; undoing = true;
        items = JSON.parse(undoStack[undoAt]);
        selected = null; dirty = true; autofillMsg = null;
        render();
        undoing = false;
        announce(step < 0 ? 'Undone.' : 'Redone.');
        if (window.tmToast) window.tmToast(step < 0 ? 'Undone.' : 'Redone.', { action: step < 0 ? 'Redo' : 'Undo', run: () => undoGo(-step) });
    }
    document.addEventListener('keydown', (e) => {
        if (!(e.ctrlKey || e.metaKey) || e.altKey) return;
        const k = e.key.toLowerCase();
        if (k !== 'z' && k !== 'y') return;
        const a = document.activeElement;
        if (a && (a.tagName === 'TEXTAREA' || (a.tagName === 'INPUT' && /^(text|url|search|number|time|date)$/.test(a.type)))) return;
        e.preventDefault();
        undoGo(k === 'y' || e.shiftKey ? 1 : -1);
    });

    function render() {
        undoRemember();
        L = layout(items);
        if (typeof queueSuggest === 'function') queueSuggest();
        const total = canvasSecs();
        el.canvas.style.height = y(total) + 'px';
        el.canvas.classList.toggle('no-ref', !showRef);
        if (el.head) el.head.classList.toggle('no-ref', !showRef);

        // Hour rules, hour labels, midnight. The quarter-hour guides (:15, :30, :45) go in a
        // layer drawn over the lanes, so they stay visible across items and off-air time,
        // with a small label in the time column. The :15 and :45 labels are left out at
        // the Compact zoom, where they would crowd the hour labels.
        let grid = '', marks = '', ticks = '';
        const minuteOf = (t) => ':' + pad(Math.floor((((wall(t) % 3600) + 3600) % 3600) / 60));
        (D.marks || []).forEach(([t, label]) => {
            if (t > total) return;
            const midnight = t === 0 || t === DAY;
            grid += '<div class="tm-dline' + (midnight ? ' is-midnight' : '') + '" style="top:' + y(t) + 'px"></div>';
            marks += '<div class="tm-dmark' + (midnight ? ' is-midnight' : '') + '" style="top:' + y(t) + 'px"' + (t === DAY ? ' title="Midnight: the next day starts"' : '') + '>' + esc(label) + '</div>';
            if (!midnight) ticks += '<div class="tm-dtick is-hour" style="top:' + y(t) + 'px"></div>';
            [900, 1800, 2700].forEach((q) => {
                const at = t + q;
                if (at >= total) return;
                const half = q === 1800;
                ticks += '<div class="tm-dtick ' + (half ? 'is-half' : 'is-quarter') + '" style="top:' + y(at) + 'px"></div>';
                if (half || pxPerMin >= 3) marks += '<div class="tm-dmark is-minor' + (half ? ' is-half' : '') + '" style="top:' + y(at) + 'px">' + minuteOf(at) + '</div>';
            });
        });
        el.gutter.innerHTML = marks;
        el.canvas.querySelectorAll('.tm-dgrid, .tm-dticks').forEach((n) => n.remove());
        el.canvas.insertAdjacentHTML('afterbegin', '<div class="tm-dgrid" aria-hidden="true">' + grid + (D.now !== null && D.now !== undefined ? '<div class="tm-dnow" style="top:' + y(D.now) + 'px"><span>Now</span></div>' : '') + '</div>');
        el.canvas.insertAdjacentHTML('beforeend', '<div class="tm-dticks" aria-hidden="true">' + ticks + '</div>');

        // Reference lane: what the regular schedule airs on this date.
        if (showRef) {
            let ref = '';
            if (D.carry) ref += '<div class="tm-dcarry is-ref" style="top:0;height:' + y(Math.max(0, D.carry.end)) + 'px" title="' + esc(D.carry.title + ' (from ' + D.carry.from + ')') + '"></div>';
            (D.regular || []).forEach((r, i) => { if (r.start < total) ref += blockHtml({ it: r, s: r.start, e: r.end }, { ref: true, index: i }); });
            el.ref.innerHTML = ref;
        }

        // The day itself.
        let html = '';
        if (D.floor > 0) html += '<div class="tm-dfloor" style="top:0;height:' + y(Math.min(D.floor, total)) + 'px"><span>The channel starts at ' + esc(clock(D.floor)) + '</span></div>';
        if (L.carry && L.carry.plays && L.carry.end > 0) {
            const c = L.carry.c;
            html += '<div class="tm-dcarry" style="top:0;height:' + y(L.carry.end) + 'px"><span><strong>' + esc(c.title) + '</strong> still playing from ' + esc(c.from) + (L.carry.cut ? ', cut at ' + esc(clock(L.carry.end)) : '') + '</span></div>';
        }
        L.gaps.forEach((g) => {
            if (g.e <= D.floor) return;
            const s = Math.max(g.s, D.floor), h = y(g.e - s);
            html += '<div class="tm-dgap" data-s="' + s + '" style="top:' + y(s) + 'px;height:' + h + 'px">' + (h >= 18 ? '<span>Off air · ' + esc(human(g.e - s)) + '</span>' : '') + '</div>';
        });
        groupRows(L.rows).forEach((g) => { html += g.members ? groupHtml(g) : blockHtml(g); });
        L.hidden.forEach((hd) => { html += '<div class="tm-dhidden" style="top:' + y(hd.it.start) + 'px" title="' + esc(hd.it.title + ' never airs: ' + hd.by.title + ' starts at the same time') + '"></div>'; });
        if (D.nextCustom) {
            html += '<div class="tm-dresume" style="top:' + y(DAY) + 'px"><span>The next day has its own layout. It starts at midnight' + (L.end > DAY ? ' and cuts whatever is still playing when its first item starts' : '') + '.</span></div>';
        } else if (L.resume) {
            const rs = L.resume;
            if (rs.fillFrom !== null && rs.at > rs.fillFrom) {
                html += '<div class="tm-dfill is-' + rs.fillKind + '" style="top:' + y(rs.fillFrom) + 'px;height:' + y(rs.at - rs.fillFrom) + 'px"><span>' + (rs.fillKind === 'broll' ? 'B-roll' : 'Off air') + ' until the regular schedule resumes</span></div>';
            }
            html += '<div class="tm-dresume" style="top:' + y(rs.at) + 'px"><span>Regular schedule resumes at ' + esc(clock(rs.at)) + (rs.next ? ' · next: <strong>' + esc(rs.next.title) + '</strong> at ' + esc(clock(rs.next.start)) : '') + '</span></div>';
        }
        html += '<div class="tm-dinsert' + (y(insertAt) < 14 ? ' is-top' : '') + '" id="tm-dinsert" style="top:' + y(insertAt) + 'px"><span>Add here · ' + esc(clock(insertAt, true)) + '</span></div>';
        const focusedUid = document.activeElement && document.activeElement.dataset ? document.activeElement.dataset.uid : null;
        el.track.innerHTML = html;
        if (focusedUid) { const b = el.track.querySelector('[data-uid="' + focusedUid + '"]'); if (b) b.focus({ preventScroll: true }); }

        renderSummary();
        renderNotes();
        renderState();
        renderInspector();
        renderInsert();
        if (player) player.paint();   // the track was rebuilt: put the playhead and the "playing" mark back
    }

    function renderSummary() {
        const sum = { program: 0, interstitial: 0, broll: 0 };
        L.rows.forEach((r) => { const k = catOf(r.it.category) === 'broll' ? 'broll' : (['commercial', 'promo'].includes(catOf(r.it.category)) ? 'interstitial' : 'program'); sum[k] += Math.min(r.e, DAY) - Math.min(r.s, DAY); });
        let empty = 0;
        L.gaps.forEach((g) => { const s = Math.max(g.s, D.floor), e = Math.min(g.e, DAY); if (e > s) empty += e - s; });
        if (!items.length) {
            el.summary.innerHTML = D.hasCustom ? 'Empty: the channel is off air all day.' : 'Nothing placed yet. The reference lane shows the regular schedule for this date.';
            return;
        }
        el.summary.innerHTML = '<span><b>' + items.length + '</b> ' + (items.length === 1 ? 'item' : 'items') + '</span>'
            + '<span><i class="tm-sw" data-cat="feature"></i>Programs ' + esc(human(sum.program)) + '</span>'
            + '<span><i class="tm-sw" data-cat="commercial"></i>Breaks ' + esc(human(sum.interstitial)) + '</span>'
            + '<span><i class="tm-sw" data-cat="broll"></i>B-roll ' + esc(human(sum.broll)) + '</span>'
            + '<span class="' + (empty ? 'is-warn' : 'is-ok') + '"><i class="tm-sw" data-cat="gap"></i>Off air ' + esc(human(empty)) + '</span>';
    }

    function renderNotes() {
        const notes = [];
        if (autofillMsg) notes.push({ cls: 'is-info', html: autofillMsg });
        L.rows.forEach((r) => {
            if (r.cutBy && !r.it.fill) notes.push({ cls: 'is-warn', html: '<strong>' + esc(r.it.title) + '</strong> is cut ' + esc(human(r.it.duration - (r.e - r.s))) + ' short: <strong>' + esc(r.cutBy.title) + '</strong> starts at ' + esc(clock(r.e)) + '.', uid: r.it.uid });
            else if (!r.it.fill && r.it.src_dur > r.it.duration && !r.cutBy) notes.push({ cls: 'is-muted', html: '<strong>' + esc(r.it.title) + '</strong> is set to ' + esc(human(r.it.duration)) + ' of its ' + esc(human(r.it.src_dur)) + ', so it\'s cut at the end.', uid: r.it.uid });
        });
        L.rows.filter((r) => r.s < D.floor).forEach((r) => notes.push({ cls: 'is-bad', html: '<strong>' + esc(r.it.title) + '</strong> is before the channel starts at ' + esc(clock(D.floor)) + ', so it won\'t air.', uid: r.it.uid }));
        L.hidden.forEach((h) => notes.push({ cls: 'is-bad', html: '<strong>' + esc(h.it.title) + '</strong> never airs: <strong>' + esc(h.by.title) + '</strong> starts at the same time.', uid: h.it.uid }));
        if (L.carry && L.carry.cut) notes.push({ cls: 'is-muted', html: '<strong>' + esc(L.carry.c.title) + '</strong>, still playing from the day before, is cut at ' + esc(clock(L.carry.end)) + '.' });
        if (L.end > DAY && !D.nextCustom && L.resume) notes.push({ cls: 'is-muted', html: 'The last item runs ' + esc(human(L.end - DAY)) + ' past midnight. The regular schedule resumes at ' + esc(clock(L.resume.at)) + ' the next day.' });
        if (items.length > D.maxItems) notes.push({ cls: 'is-bad', html: 'A day can hold at most ' + D.maxItems + ' items. Only the first ' + D.maxItems + ' are saved.' });
        if (!notes.length) { el.notes.hidden = true; el.notes.innerHTML = ''; return; }
        const shown = notes.slice(0, 8);
        el.notes.hidden = false;
        el.notes.innerHTML = '<ul>' + shown.map((n) => '<li class="' + n.cls + '">' + n.html + (n.uid ? ' <button type="button" class="button-link" data-show="' + n.uid + '">Show</button>' : '') + '</li>').join('')
            + (notes.length > shown.length ? '<li class="is-muted">and ' + (notes.length - shown.length) + ' more</li>' : '') + '</ul>';
    }

    function renderState() {
        const note = byId('tm-day-export-note');
        if (note) {
            note.classList.toggle('is-dirty', dirty);
            note.textContent = dirty
                ? 'You have unsaved changes. These exports show the saved layout until you save the day.'
                : 'Exports use the saved layout. These links contain this channel\'s secret, so share them only with the apps that need them.';
        }
        if (!el.state) return;
        const wk = D.weekly && D.weekly.active;
        const st = dirty ? 'dirty' : (D.hasCustom || wk ? 'custom' : 'regular');
        el.state.dataset.status = st;
        el.state.textContent = dirty ? 'Unsaved changes' : (D.hasCustom ? 'Custom day' : (wk ? 'Weekly ' + D.weekly.weekday + ' layout' : 'Regular schedule'));
    }

    function renderInsert() {
        if (document.activeElement !== el.insert) el.insert.value = clock24(insertAt);
        el.insertHint.textContent = clock(insertAt, true);
        document.querySelectorAll('.tm-fcard-add').forEach((b) => {
            const at = b.dataset.fixed !== undefined && b.dataset.fixed !== '' ? fixedAt(b.dataset.fixed) : insertAt;
            const title = b.closest('.tm-fcard').dataset.title || '';
            b.setAttribute('aria-label', 'Add ' + title + ' at ' + clock(at));
            b.title = 'Add at ' + clock(at);
        });
    }

    /* ------------------------------------------------------------------ *
     * Editing
     * ------------------------------------------------------------------ */
    const findItem = (uid) => items.find((it) => it.uid === uid);
    function touch() { dirty = true; autofillMsg = null; }
    function nextFree(after) {
        const r = L.rows.find((x) => x.s <= after && x.e > after);
        return r ? r.e : after;
    }
    // Autofill items are disposable: whatever you place on top of them replaces them.
    function clearFillUnder(it) {
        const s = it.start, e = it.start + it.duration, n = items.length;
        items = items.filter((x) => !(x.fill && x.uid !== it.uid && x.start < e && x.start + x.duration > s));
        return n - items.length;
    }
    const replacedMsg = (n) => (n ? ' It replaces ' + n + ' autofill ' + (n === 1 ? 'item' : 'items') + '; Autofill again to fill around it.' : '');
    const replacedNote = (it, n) => { if (n) autofillMsg = '<strong>' + esc(it.title) + '</strong> replaced ' + n + ' autofill ' + (n === 1 ? 'item' : 'items') + '. Use <em>Autofill gaps</em> again to fill around it.'; };
    function addItem(src, start) {
        const it = mk(Object.assign(fieldsOf(src), { start, duration: +src.duration, src_dur: +src.src_dur || +src.duration, fill: '' }));
        items.push(it);
        const n = clearFillUnder(it);
        selected = it.uid;
        touch();
        replacedNote(it, n);
        if (start + it.duration < DAY) insertAt = start + it.duration;
        render();
        announce('Added ' + it.title + ' at ' + clock(start) + '.' + replacedMsg(n));
        return it;
    }
    function moveItem(uid, start) {
        const it = findItem(uid);
        if (!it) return;
        it.start = Math.max(0, Math.min(DAY - 1, Math.round(start)));
        it.fill = '';
        const n = clearFillUnder(it);
        selected = uid;
        touch();
        replacedNote(it, n);
        render();
        announce(it.title + ' now starts at ' + clock(it.start, true) + '.' + replacedMsg(n));
    }
    function removeItem(uid) {
        const i = items.findIndex((it) => it.uid === uid);
        if (i < 0) return;
        const [it] = items.splice(i, 1);
        if (selected === uid) selected = null;
        touch();
        render();
        announce('Removed ' + it.title + '.');
    }
    function selectItem(uid, focus) {
        selected = uid;
        el.track.querySelectorAll('.tm-dblk.is-selected').forEach((b) => b.classList.remove('is-selected'));
        const b = uid ? el.track.querySelector('[data-uid="' + uid + '"]') : null;
        if (b) { b.classList.add('is-selected'); if (focus) b.focus({ preventScroll: true }); }
        renderInspector();
    }
    function scrollToSecs(secs, block) {
        const top = y(secs) - (block === 'center' ? el.scroll.clientHeight / 2 : 40);
        el.scroll.scrollTo({ top: Math.max(0, top), behavior: 'auto' });
    }

    /* ------------------------------------------------------------------ *
     * Snapping
     * ------------------------------------------------------------------ */
    function edgesFor(excludeUid) {
        const lay = layout(items, { exclude: excludeUid });
        const ends = lay.rows.map((r) => r.e), starts = lay.rows.map((r) => r.s);
        if (lay.carryEnd > 0) ends.push(lay.carryEnd);
        ends.push(0);
        return { ends, starts, rows: lay.rows, carryEnd: lay.carryEnd };
    }
    function snapStart(raw, dur, edges) {
        const tol = 10 / scale();     // 10px
        let best = null, bestD = tol;
        const consider = (t) => { const d = Math.abs(raw - t); if (d < bestD) { bestD = d; best = t; } };
        edges.ends.forEach(consider);                         // right after an item
        edges.starts.forEach((s) => consider(s - dur));       // ending where an item starts
        let s = best !== null ? best : (snap > 1 ? Math.round(raw / snap) * snap : Math.round(raw));
        return Math.max(0, Math.min(DAY - 1, s));
    }
    function clashes(s, dur, edges) {
        const e = s + dur;
        const mine = edges.rows.filter((r) => !r.it.fill);
        const before = mine.find((r) => r.s < s && r.e > s);
        const after = mine.find((r) => r.s >= s && r.s < e);
        const fill = edges.rows.filter((r) => r.it.fill && r.s < e && r.e > s).length;
        return { cuts: before ? before.it : null, cutBy: after ? after.it : null, fill };
    }

    /* ------------------------------------------------------------------ *
     * Drag and drop (pointer events: mouse, pen and touch via the grips)
     * ------------------------------------------------------------------ */
    let drag = null, suppressClick = false;
    const avatar = document.createElement('div');
    avatar.className = 'tm-davatar';
    avatar.hidden = true;
    document.body.appendChild(avatar);
    const ghost = document.createElement('div');
    ghost.className = 'tm-dghost';

    function startPending(e, payload) {
        if (e.button !== 0 || e.target.closest('button, input, select, a')) return;
        if (e.pointerType === 'touch' && !e.target.closest('.tm-dblk-grip, .tm-fcard-grip')) return;   // let touch scroll
        drag = Object.assign({ id: e.pointerId, x0: e.clientX, y0: e.clientY, x: e.clientX, y: e.clientY, active: false, at: null }, payload);
        document.addEventListener('pointermove', onMove, { passive: false });
        document.addEventListener('pointerup', onUp);
        document.addEventListener('pointercancel', cancelDrag);
        document.addEventListener('keydown', onDragKey, true);
    }
    function activate() {
        drag.active = true;
        // A press that started a text selection would otherwise keep extending it while dragging.
        try { const sel = window.getSelection(); if (sel) sel.removeAllRanges(); } catch (e) {}
        drag.edges = edgesFor(drag.mode === 'move' ? drag.uid : null);
        avatar.innerHTML = '<strong>' + esc(drag.item.title) + '</strong><span>' + esc(human(drag.item.duration)) + '</span>';
        avatar.dataset.cat = catOf(drag.item.category);
        avatar.hidden = false;
        document.body.classList.add('tm-day-dragging');
        if (drag.el) drag.el.classList.add('is-dragging');
        el.track.appendChild(ghost);
        const ins = byId('tm-dinsert');
        if (ins) ins.hidden = true;
        autoScroll();
    }
    function onMove(e) {
        if (!drag || e.pointerId !== drag.id) return;
        drag.x = e.clientX; drag.y = e.clientY;
        if (!drag.active) {
            if (Math.hypot(drag.x - drag.x0, drag.y - drag.y0) < 4) return;
            activate();
        }
        e.preventDefault();
        avatar.style.transform = 'translate(' + (drag.x + 14) + 'px,' + (drag.y + 10) + 'px)';
        updateGhost();
    }
    function updateGhost() {
        const sr = el.scroll.getBoundingClientRect();
        const inside = drag.x >= sr.left && drag.x <= sr.right && drag.y >= sr.top && drag.y <= sr.bottom;
        if (!inside) { ghost.hidden = true; drag.at = null; avatar.classList.remove('is-over'); return; }
        const tr = el.track.getBoundingClientRect();
        const raw = (drag.y - tr.top) / scale() - drag.grab;
        const s = snapStart(raw, drag.item.duration, drag.edges);
        drag.at = s;
        const c = clashes(s, drag.item.duration, drag.edges);
        ghost.hidden = false;
        ghost.style.top = y(s) + 'px';
        ghost.style.height = Math.max(4, y(drag.item.duration)) + 'px';
        ghost.classList.toggle('is-warn', !!(c.cuts || c.cutBy));
        ghost.innerHTML = '<span>' + esc(clock(s, true) + ' – ' + clock(s + drag.item.duration, true)) + (c.cuts ? ' · cuts ' + esc(c.cuts.title) : '') + (c.cutBy ? ' · cut by ' + esc(c.cutBy.title) : '') + (c.fill ? ' · replaces autofill' : '') + '</span>';
        avatar.classList.add('is-over');
    }
    function autoScroll() {
        if (!drag || !drag.active) return;
        const sr = el.scroll.getBoundingClientRect();
        const zone = 56;
        let dy = 0;
        if (drag.x >= sr.left - 40 && drag.x <= sr.right + 40) {
            if (drag.y < sr.top + zone) dy = -Math.ceil((sr.top + zone - drag.y) / 4);
            else if (drag.y > sr.bottom - zone) dy = Math.ceil((drag.y - (sr.bottom - zone)) / 4);
        }
        if (dy) { el.scroll.scrollTop += Math.max(-30, Math.min(30, dy)); updateGhost(); }
        requestAnimationFrame(autoScroll);
    }
    function endDrag() {
        document.removeEventListener('pointermove', onMove);
        document.removeEventListener('pointerup', onUp);
        document.removeEventListener('pointercancel', cancelDrag);
        document.removeEventListener('keydown', onDragKey, true);
        avatar.hidden = true;
        avatar.classList.remove('is-over');
        ghost.remove();
        document.body.classList.remove('tm-day-dragging');
        if (drag && drag.el) drag.el.classList.remove('is-dragging');
        const ins = byId('tm-dinsert');
        if (ins) ins.hidden = false;
        if (drag && drag.active) { suppressClick = true; setTimeout(() => { suppressClick = false; }, 0); }
        drag = null;
    }
    function onUp(e) {
        if (!drag || e.pointerId !== drag.id) return;
        const d = drag;
        endDrag();
        if (!d.active || d.at === null) return;
        if (d.mode === 'move') moveItem(d.uid, d.at);
        else addItem(d.item, d.at);
    }
    function cancelDrag() { if (drag) { const was = drag.active; endDrag(); if (was) announce('Move cancelled.'); } }
    function onDragKey(e) { if (e.key === 'Escape' && drag) { e.preventDefault(); e.stopPropagation(); cancelDrag(); } }

    /* ------------------------------------------------------------------ *
     * Timeline events
     * ------------------------------------------------------------------ */
    el.track.addEventListener('pointerdown', (e) => {
        const b = e.target.closest('.tm-dblk[data-uid]');
        if (!b) return;
        const it = findItem(b.dataset.uid);
        if (!it) return;
        const rect = b.getBoundingClientRect();
        startPending(e, { mode: 'move', uid: it.uid, item: it, el: b, grab: (e.clientY - rect.top) / scale() });
    });
    el.ref.addEventListener('pointerdown', (e) => {
        const b = e.target.closest('.tm-dblk[data-ref]');
        if (!b) return;
        const r = (D.regular || [])[+b.dataset.ref];
        if (!r || r.kind === 'gap') return;
        const rect = b.getBoundingClientRect();
        startPending(e, { mode: 'add', item: Object.assign(fieldsOf(r), { duration: r.duration, src_dur: r.src_dur }), el: b, grab: (e.clientY - rect.top) / scale() });
    });
    el.track.addEventListener('click', (e) => {
        if (suppressClick) return;
        const x = e.target.closest('.tm-dblk-x');
        if (x) {
            const blk = x.closest('.tm-dblk');
            if (blk.dataset.members) {
                const set = new Set(blk.dataset.members.split(' '));
                items = items.filter((it) => !set.has(it.uid));
                touch(); render();
                announce('Removed ' + set.size + ' B-roll clips.');
            } else removeItem(blk.dataset.uid);
            return;
        }
        const b = e.target.closest('.tm-dblk[data-uid]');
        if (b) { selectItem(b.dataset.uid, true); return; }
        // Empty time: choose where Add puts things.
        const tr = el.track.getBoundingClientRect();
        const raw = (e.clientY - tr.top) / scale();
        insertAt = snapStart(raw, 0, edgesFor(null));
        selectItem(null);
        const ins = byId('tm-dinsert');
        if (ins) { ins.style.top = y(insertAt) + 'px'; ins.classList.toggle('is-top', y(insertAt) < 14); ins.querySelector('span').textContent = 'Add here · ' + clock(insertAt, true); }
        renderInsert();
        // Add content starts collapsed; choosing a spot on the timeline is the cue to open it.
        const finderBox = byId('tm-day-finder');
        if (finderBox && finderBox.classList.contains('is-collapsed') && window.telemetrySetPanel) window.telemetrySetPanel(finderBox, false);
        announce('Add will place items at ' + clock(insertAt, true) + '.');
    });
    el.track.addEventListener('keydown', (e) => {
        const b = e.target.closest('.tm-dblk[data-uid]');
        if (!b) return;
        const it = findItem(b.dataset.uid);
        if (!it) return;
        if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
            e.preventDefault();
            const step = e.shiftKey ? 10 : Math.max(60, snap);
            const base = e.shiftKey ? it.start : Math.round(it.start / step) * step;
            let next = e.key === 'ArrowUp' ? (base < it.start ? base : base - step) : (base > it.start ? base : base + step);
            moveItem(it.uid, next);
            const nb = el.track.querySelector('[data-uid="' + it.uid + '"]');
            if (nb) { nb.focus({ preventScroll: true }); nb.scrollIntoView({ block: 'nearest' }); }
        } else if (e.key === 'Delete' || e.key === 'Backspace') {
            e.preventDefault();
            // Keep the keyboard in the timeline: focus the next block that's drawn (grouped
            // filler isn't focusable), else the one before.
            const top = parseFloat(b.style.top) || 0;
            removeItem(it.uid);
            const drawn = Array.from(el.track.querySelectorAll('.tm-dblk[data-uid]'));
            const nb = drawn.find((x) => (parseFloat(x.style.top) || 0) >= top) || drawn[drawn.length - 1];
            if (nb) { nb.focus({ preventScroll: true }); nb.scrollIntoView({ block: 'nearest' }); }
        } else if (e.key === 'Enter') {
            e.preventDefault();
            selectItem(it.uid);
            byId('tm-insp-start').focus();
        } else if (e.key === 'Escape') {
            selectItem(null);
        }
    });
    el.track.addEventListener('focusin', (e) => {
        const b = e.target.closest('.tm-dblk[data-uid]');
        if (b && b.dataset.uid !== selected) selectItem(b.dataset.uid);
    });
    el.notes.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-show]');
        if (!btn) return;
        const it = findItem(btn.dataset.show);
        if (!it) return;
        scrollToSecs(it.start, 'center');
        selectItem(it.uid, true);
    });

    /* ------------------------------------------------------------------ *
     * Inspector
     * ------------------------------------------------------------------ */
    const insp = { name: byId('tm-insp-name'), start: byId('tm-insp-start'), dur: byId('tm-insp-dur'), url: byId('tm-insp-url'), cat: byId('tm-insp-cat'), info: byId('tm-insp-info') };
    function renderInspector() {
        const it = selected ? findItem(selected) : null;
        el.insp.hidden = !it;
        if (!it) return;
        const row = L.rows.find((r) => r.it.uid === it.uid);
        const hid = L.hidden.find((h) => h.it.uid === it.uid);
        if (document.activeElement !== insp.name) insp.name.value = it.title;
        if (document.activeElement !== insp.start) insp.start.value = clock24(it.start);
        if (document.activeElement !== insp.dur) insp.dur.value = tc(it.duration);
        if (document.activeElement !== insp.url) insp.url.value = it.url || it.vod_source || '';
        insp.cat.value = catOf(it.category);
        const bits = [];
        if (row) bits.push(esc(clock(row.s, true) + ' – ' + clock(row.e, true)) + (row.e > DAY ? ' (next day)' : ''));
        if (row && row.cutBy) bits.push('Cut ' + esc(human(it.duration - (row.e - row.s))) + ' short: <strong>' + esc(row.cutBy.title) + '</strong> starts at ' + esc(clock(row.e)) + '.');
        if (hid) bits.push('Never airs: <strong>' + esc(hid.by.title) + '</strong> starts at the same time.');
        if (it.src_dur > it.duration) bits.push('The video is ' + esc(human(it.src_dur)) + '; the first ' + esc(human(it.duration)) + ' plays.');
        if (it.fill) bits.push('Added by Autofill. Autofill replaces it next time; change or move it to keep it.');
        insp.info.innerHTML = bits.join('<br>');
    }
    function editSelected(fn) {
        const it = selected ? findItem(selected) : null;
        if (!it) return;
        fn(it);
        it.fill = '';
        const n = clearFillUnder(it);
        touch();
        replacedNote(it, n);
        render();
    }
    insp.name.addEventListener('change', () => editSelected((it) => { it.title = insp.name.value.trim() || it.title; }));
    insp.start.addEventListener('change', () => {
        const w = parseClock(insp.start.value);
        if (w === null) { insp.start.value = clock24(findItem(selected).start); announce('Use a time like 14:30 or 2:30 PM.'); return; }
        editSelected((it) => { it.start = Math.max(0, Math.min(DAY - 1, fromWall(w))); });
    });
    insp.dur.addEventListener('change', () => {
        const d = parseDur(insp.dur.value);
        if (!d || d < 1) { insp.dur.value = tc(findItem(selected).duration); announce('Use a length like 01:30:00.'); return; }
        editSelected((it) => { it.duration = d; });
    });
    insp.cat.addEventListener('change', () => editSelected((it) => { it.category = insp.cat.value; }));
    insp.url.addEventListener('change', () => {
        const v = insp.url.value.trim();
        // The same rule the server applies: a web address or a path on this site.
        if (v !== '' && !/^(https?:\/\/|\/(?!\/))/i.test(v)) { insp.url.value = (findItem(selected) || {}).url || ''; announce('Use a web address that starts with https://'); return; }
        editSelected((it) => { it.url = v; });
    });
    byId('tm-insp-remove').addEventListener('click', () => { if (selected) removeItem(selected); });
    byId('tm-insp-close').addEventListener('click', () => selectItem(null));
    byId('tm-insp-snap').addEventListener('click', () => {
        const it = selected ? findItem(selected) : null;
        if (!it) return;
        const ed = edgesFor(it.uid);
        const before = ed.rows.filter((r) => r.s < it.start);
        moveItem(it.uid, before.length ? before[before.length - 1].e : Math.max(ed.carryEnd, D.floor));
    });

    /* ------------------------------------------------------------------ *
     * Finder (right column)
     * ------------------------------------------------------------------ */
    const finder = { list: byId('tm-finder-list'), q: byId('tm-finder-q'), more: byId('tm-finder-more'), status: byId('tm-finder-status') };
    let src = getStore('tm_day_src', 'library');
    let libPage = 1, libReq = 0, libItems = [], libMore = false;
    const cardItems = new Map();
    const fixedAt = (time) => { const w = parseClock(time); return w === null ? insertAt : Math.min(DAY - 1, fromWall(w)); };

    // Suggested tab: why this asset is suggested here, and how it fits the gap.
    function whyHtml(it) {
        const w = it._why;
        if (!w) return '';
        const bits = [];
        if (w.fit) bits.push('<b>' + esc(w.fit) + '</b>');
        (w.reasons || []).forEach((r) => bits.push(esc(r)));
        return bits.length ? '<span class="tm-fcard-why">' + bits.join(' · ') + '</span>' : '';
    }
    let sugItems = [], sugReq = 0, sugSent = '', sugTimer = null, sugLoaded = false;
    function sugContext() {
        const real = items.filter((x) => !x.fill).sort((a, b) => a.start - b.start);
        let prev = null, next = null;
        real.forEach((x) => { if (x.start <= insertAt) prev = x; else if (!next) next = x; });
        const from = prev && prev.start + prev.duration > insertAt ? prev.start + prev.duration : insertAt;
        const pick = (x) => (x ? { title: x.title || '', url: x.url || '', series: x.series || '', episode_num: x.episode_num || '', category: x.category || '', rating: x.rating || '', date: x.date || '' } : {});
        return {
            list: 'main',
            remaining: Math.max(0, (next ? next.start : DAY) - from),
            last: pick(prev),
            used: real.map((x) => ({ title: x.title || '', url: x.url || '' })),
            q: finder.q.value.trim(),
        };
    }
    function queueSuggest() {
        if (src !== 'suggest') return;
        clearTimeout(sugTimer);
        sugTimer = setTimeout(loadSuggest, 250);
    }
    async function loadSuggest() {
        const ctx = sugContext();
        const body = JSON.stringify(ctx);
        if (body === sugSent) return;
        sugSent = body;
        const req = ++sugReq;
        const fd = new FormData();
        fd.append('action', 'telemetry_suggest');
        fd.append('nonce', cfg.libraryNonce || '');
        fd.append('context', body);
        try {
            const res = await fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
            const json = await res.json();
            if (req !== sugReq) return;
            sugItems = json && json.success ? (json.data.suggestions || []) : [];
        } catch (err) {
            if (req !== sugReq) return;
            sugItems = [];
        }
        sugLoaded = true;
        if (src === 'suggest') renderFinder();
    }

    function cardHtml(key, it) {
        const cat = catOf(it.category);
        const fixed = src === 'fixed' && it.time ? String(it.time).slice(0, 8) : '';
        return '<li class="tm-fcard' + (it._why && it._why.fits === false ? ' is-over' : '') + '" data-key="' + esc(key) + '" data-cat="' + cat + '" data-title="' + esc(it.title) + '">'
            + '<span class="tm-fcard-grip" aria-hidden="true"><span class="dashicons dashicons-move"></span></span>'
            + '<span class="tm-fcard-text"><strong>' + esc(it.title) + '</strong><span class="tm-muted"><span class="tm-tc">' + esc(tc(+it.duration || 0)) + '</span> · ' + esc(CATS[cat]) + (fixed ? ' · airs ' + esc(clock(fixedAt(fixed))) : '') + '</span>' + whyHtml(it) + '</span>'
            + '<button type="button" class="tm-icon tm-fcard-add" data-fixed="' + esc(fixed) + '"><span class="dashicons dashicons-plus-alt2"></span></button>'
            + '</li>';
    }
    function renderFinder() {
        document.querySelectorAll('.tm-finder-src [role="tab"]').forEach((t) => t.setAttribute('aria-selected', t.dataset.src === src ? 'true' : 'false'));
        cardItems.clear();
        let list = [];
        const q = finder.q.value.trim().toLowerCase();
        if (src === 'library') {
            list = libItems.map((r) => ['lib:' + r.id, r.item]);
        } else if (src === 'suggest') {
            list = sugItems.map((r, i) => ['sug:' + i, Object.assign({}, r.item, { _why: r })]);
        } else {
            list = ((D.lists || {})[src] || []).map((it, i) => [src + ':' + i, it]).filter(([, it]) => !q || String(it.title).toLowerCase().includes(q));
        }
        list = list.filter(([, it]) => +it.duration > 0);
        list.forEach(([k, it]) => cardItems.set(k, it));
        // The four channel tabs list what is saved in the tab of the same name on the
        // Schedule screen. Say so when one is empty, and don't call a list empty when it
        // is only the search box (shared by all the tabs) that hides its items.
        const tabName = { programs: 'Sequence', interstitials: 'Breaks', broll: 'B-roll', fixed: 'Fixed events' }[src];
        const inTab = src === 'library' || src === 'suggest' ? 0 : ((D.lists || {})[src] || []).length;
        const ch = D.channel && D.channel.name ? D.channel.name : 'this channel';
        const empty = {};
        empty.library = q ? 'No library assets match.' : 'The library is empty. Add assets on the Library screen.';
        empty.suggest = !sugLoaded ? 'Finding suggestions…' : 'Nothing in the library stands out for ' + clock(insertAt) + '. Suggestions look at the item before this time (its series, title, rating) and at how much time is free after it. Try the Library tab.';
        if (tabName) {
            empty[src] = q && inTab
                ? 'Nothing in ' + tabName + ' matches "' + finder.q.value.trim() + '". Clear the search box to see all ' + inTab + '.'
                : (inTab
                    ? 'The items in ' + tabName + ' have no length yet, so they can\'t be placed. Set their durations on the Schedule screen.'
                    : ch + ' has nothing saved in the ' + tabName + ' tab of the Schedule screen. Items added there appear here after Save changes.');
        }
        finder.list.innerHTML = list.length ? list.map(([k, it]) => cardHtml(k, it)).join('') : '<li class="tm-finder-empty">' + esc(empty[src]) + '</li>';
        finder.more.hidden = !(src === 'library' && libMore);
        finder.status.textContent = src === 'library' ? '' : (src === 'suggest' ? (list.length ? 'For ' + clock(insertAt) + ', ' + human(sugContext().remaining) + ' free' : '') : (list.length + ' ' + (list.length === 1 ? 'item' : 'items')));
        renderInsert();
    }
    async function searchLibrary(reset) {
        if (reset) { libPage = 1; libItems = []; }
        const req = ++libReq;
        finder.list.setAttribute('aria-busy', 'true');
        finder.status.textContent = 'Searching…';
        const fd = new FormData();
        fd.append('action', 'telemetry_library_search');
        fd.append('nonce', cfg.libraryNonce || '');
        fd.append('q', finder.q.value.trim());
        fd.append('page', String(libPage));
        try {
            const res = await fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
            const json = await res.json();
            if (req !== libReq) return;
            if (!json || !json.success) throw new Error('search failed');
            libItems = libItems.concat(json.data.results || []);
            libMore = !!json.data.more;
            if (src === 'library') renderFinder();
            finder.status.textContent = libItems.length ? libItems.length + (libMore ? '+' : '') + ' assets' : '';
        } catch (err) {
            if (req !== libReq) return;
            finder.status.textContent = 'The library couldn\'t be searched. Reload the page and try again.';
        } finally {
            if (req === libReq) finder.list.setAttribute('aria-busy', 'false');
        }
    }
    let qTimer = null;
    finder.q.addEventListener('input', () => {
        clearTimeout(qTimer);
        qTimer = setTimeout(() => { if (src === 'library') searchLibrary(true); else if (src === 'suggest') queueSuggest(); else renderFinder(); }, 200);
    });
    finder.more.addEventListener('click', () => { libPage++; searchLibrary(false); });
    document.querySelector('.tm-finder-src').addEventListener('click', (e) => {
        const t = e.target.closest('[data-src]');
        if (!t) return;
        src = t.dataset.src;
        setStore('tm_day_src', src);
        renderFinder();
        if (src === 'library' && !libItems.length) searchLibrary(true);
        if (src === 'suggest') { sugSent = ''; queueSuggest(); }
    });
    document.querySelector('.tm-finder-src').addEventListener('keydown', (e) => {
        if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
        const tabs = Array.from(document.querySelectorAll('.tm-finder-src [role="tab"]'));
        const i = tabs.findIndex((t) => t.dataset.src === src);
        const n = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
        n.click(); n.focus();
    });
    finder.list.addEventListener('pointerdown', (e) => {
        const c = e.target.closest('.tm-fcard');
        if (!c) return;
        const it = cardItems.get(c.dataset.key);
        if (it) startPending(e, { mode: 'add', item: Object.assign({}, it, { duration: +it.duration, src_dur: +it.duration }), el: c, grab: 0 });
    });
    finder.list.addEventListener('click', (e) => {
        const b = e.target.closest('.tm-fcard-add');
        if (!b) return;
        const it = cardItems.get(b.closest('.tm-fcard').dataset.key);
        if (!it) return;
        const at = b.dataset.fixed ? fixedAt(b.dataset.fixed) : insertAt;
        addItem(Object.assign({}, it, { duration: +it.duration, src_dur: +it.duration }), at);
        scrollToSecs(at, 'center');
    });
    el.insert.addEventListener('change', () => {
        const w = parseClock(el.insert.value);
        if (w === null) { el.insert.value = clock24(insertAt); announce('Use a time like 14:30 or 2:30 PM.'); return; }
        insertAt = Math.min(DAY - 1, fromWall(w));
        const ins = byId('tm-dinsert');
        if (ins) { ins.style.top = y(insertAt) + 'px'; ins.classList.toggle('is-top', y(insertAt) < 14); ins.querySelector('span').textContent = 'Add here · ' + clock(insertAt, true); }
        renderInsert();
        scrollToSecs(insertAt, 'center');
    });

    /* ------------------------------------------------------------------ *
     * Day tools
     * ------------------------------------------------------------------ */
    byId('tm-day-copy').addEventListener('click', async () => {
        if (items.length && !(await ask('Replace this day\'s layout with what the regular schedule airs on this date?', { ok: 'Replace' }))) return;
        items = (D.regular || []).filter((r) => r.start >= 0 && r.start < DAY && r.kind !== 'gap').map((r) => mk(Object.assign(fieldsOf(r), { start: r.start, duration: r.duration, src_dur: r.src_dur, fill: r.fill })));
        selected = null;
        touch();
        render();
        announce('Copied ' + items.length + ' items from the regular schedule.');
    });
    byId('tm-day-clear-fill').addEventListener('click', (e) => {
        e.target.closest('details').open = false;
        const n = items.length;
        items = items.filter((it) => !it.fill);
        if (selected && !findItem(selected)) selected = null;
        touch();
        render();
        announce('Removed ' + (n - items.length) + ' autofill items.');
    });
    byId('tm-day-clear').addEventListener('click', async (e) => {
        e.target.closest('details').open = false;
        if (items.length && !(await ask('Remove everything from this day\'s layout?', { ok: 'Clear the day', danger: true }))) return;
        items = [];
        selected = null;
        touch();
        render();
        announce('The day is empty.');
    });
    el.autofill.addEventListener('click', async () => {
        if (el.autofill.disabled) return;
        if (items.length > D.maxItems) { announce('Remove some items first: a day can hold at most ' + D.maxItems + '.'); return; }
        el.autofill.disabled = true;
        el.autofill.querySelector('.dashicons').classList.add('tm-spin');
        const fd = new FormData();
        fd.append('action', 'telemetry_day_autofill');
        fd.append('nonce', cfg.dayNonce || '');
        fd.append('channel', D.channel.key);
        fd.append('date', D.date);
        fd.append('items', JSON.stringify(serialize()));
        try {
            const res = await fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
            const json = await res.json();
            if (!json || !json.success) throw new Error(json && json.data ? String(json.data) : 'failed');
            const r = json.data;
            const keepSel = selected ? findItem(selected) : null;
            items = (r.items || []).map(mk);
            selected = keepSel ? (items.find((it) => it.start === keepSel.start && it.title === keepSel.title) || {}).uid || null : null;
            dirty = true;
            const parts = [];
            parts.push(r.breaks ? r.breaks + (r.breaks === 1 ? ' break' : ' breaks') : 'no breaks');
            parts.push(r.broll ? human(r.broll_secs) + ' of B-roll (' + r.broll + (r.broll === 1 ? ' clip' : ' clips') + ')' : 'no B-roll');
            autofillMsg = '<strong>Autofill added ' + esc(parts.join(' and ')) + '.</strong> ' + (r.empty_secs ? esc(human(r.empty_secs)) + ' is still off air.' : 'Nothing is left off air.')
                + (r.notes && r.notes.length ? ' ' + r.notes.map(esc).join(' ') : '') + ' Save the day to keep it.';
            render();
            announce('Autofill added ' + parts.join(' and ') + '.');
        } catch (err) {
            autofillMsg = '<strong>Autofill didn\'t work.</strong> Reload the page and try again. Your layout hasn\'t changed.';
            renderNotes();
        } finally {
            el.autofill.disabled = false;
            el.autofill.querySelector('.dashicons').classList.remove('tm-spin');
        }
    });

    /* ------------------------------------------------------------------ *
     * Import from a spreadsheet: paste rows (tab- or comma-separated) of start
     * time, length and title, optionally category and stream URL. A header row
     * names the columns in any order; without one they are taken in that order.
     * ------------------------------------------------------------------ */
    function splitRow(line, delim) {
        const out = []; let cur = '', q = false;
        for (let i = 0; i < line.length; i++) {
            const ch = line[i];
            if (q) { if (ch === '"') { if (line[i + 1] === '"') { cur += '"'; i++; } else q = false; } else cur += ch; }
            else if (ch === '"') q = true;
            else if (ch === delim) { out.push(cur); cur = ''; }
            else cur += ch;
        }
        out.push(cur);
        return out.map((c) => c.trim());
    }
    function parseSheet(text, startAt) {
        const lines = String(text || '').split(/\r\n|\r|\n/).filter((l) => l.trim() !== '');
        if (!lines.length) return { rows: [], skipped: 0 };
        const delim = lines.some((l) => l.includes('\t')) ? '\t' : (lines[0].includes(';') && !lines[0].includes(',') ? ';' : ',');
        let cols = { start: 0, duration: 1, title: 2, category: 3, url: 4 };
        const head = splitRow(lines[0], delim).map((c) => c.toLowerCase());
        if (head.some((c) => /^(title|name|program|programme)$/.test(c))) {
            cols = { start: -1, duration: -1, title: -1, category: -1, url: -1 };
            head.forEach((c, i) => {
                if (/^(title|name|program|programme)$/.test(c)) cols.title = i;
                else if (/^(start|start time|time|airs|airs at)/.test(c)) cols.start = i;
                else if (/^(duration|length|runtime|run time)/.test(c)) cols.duration = i;
                else if (/^(category|type|kind)$/.test(c)) cols.category = i;
                else if (/^(url|stream|stream url|link|url\/source)$/.test(c)) cols.url = i;
            });
            lines.shift();
        }
        const catMap = { ad: 'commercial', ads: 'commercial', commercial: 'commercial', promo: 'promo', 'b-roll': 'broll', broll: 'broll', live: 'live', feature: 'feature' };
        const rows = []; let skipped = 0, cursor = startAt;
        lines.forEach((l) => {
            const c = splitRow(l, delim), cell = (k) => (cols[k] >= 0 ? (c[cols[k]] || '') : '');
            const title = cell('title'), dur = parseDur(cell('duration'));
            if (!title || !dur || dur < 1) { skipped++; return; }
            const w = cell('start') === '' ? null : parseClock(cell('start'));
            const start = w === null ? cursor : Math.min(DAY - 1, fromWall(w));
            if (start >= DAY) { skipped++; return; }
            const rawCat = cell('category').toLowerCase(), u = cell('url');
            rows.push({ title, duration: dur, src_dur: dur, start, category: catMap[rawCat] || rawCat || 'feature', url: /^(https?:\/\/|\/(?!\/))/i.test(u) ? u : '', fill: '' });
            cursor = start + dur;
        });
        return { rows, skipped };
    }
    const importBtn = byId('tm-day-import');
    if (importBtn) importBtn.addEventListener('click', () => {
        const menu = importBtn.closest('details');
        if (menu) menu.open = false;
        const ov = document.createElement('div');
        ov.className = 'xmltv-modal-overlay';
        ov.style.display = 'flex';
        ov.innerHTML = '<div class="tm-import" role="dialog" aria-modal="true" aria-labelledby="tm-import-title">'
            + '<h2 id="tm-import-title">Import from a spreadsheet</h2>'
            + '<p class="tm-muted" style="margin:0">Copy rows from a spreadsheet and paste them here. Columns: <strong>start time</strong>, <strong>length</strong>, <strong>title</strong>, then optionally category and stream URL. Or use a header row (Start, Duration, Title, Category, URL) with the columns in any order. Length is HH:MM:SS, MM:SS or seconds. A row with no start time follows the row before it.</p>'
            + '<textarea id="tm-import-text" spellcheck="false" placeholder="09:00\t01:30:00\tMorning Show\tfeature\thttps://…/index.m3u8"></textarea>'
            + '<div class="tm-import-foot"><span class="tm-muted" id="tm-import-count">Nothing pasted yet.</span><button type="button" class="tm-btn" data-import="cancel">Cancel</button><button type="button" class="tm-btn" data-import="add">Add to this day</button><button type="button" class="tm-btn is-primary" data-import="replace">Replace this day</button></div></div>';
        document.body.appendChild(ov);
        const ta = ov.querySelector('textarea'), count = ov.querySelector('#tm-import-count');
        const preview = () => { const r = parseSheet(ta.value, insertAt); count.textContent = ta.value.trim() === '' ? 'Nothing pasted yet.' : r.rows.length + (r.rows.length === 1 ? ' item' : ' items') + ' found' + (r.skipped ? ', ' + r.skipped + (r.skipped === 1 ? ' row' : ' rows') + ' skipped (no title or length)' : '') + '.'; return r; };
        ta.addEventListener('input', preview);
        const close = () => { ov.remove(); document.removeEventListener('keydown', onEsc); importBtn.focus(); };
        const onEsc = (e) => { if (e.key === 'Escape') close(); };
        document.addEventListener('keydown', onEsc);
        ov.addEventListener('click', async (e) => {
            if (e.target === ov) return close();
            const b = e.target.closest('[data-import]');
            if (!b) return;
            if (b.dataset.import === 'cancel') return close();
            const r = preview();
            if (!r.rows.length) { count.textContent = 'No rows with a title and a length were found. Check the columns.'; return; }
            if (b.dataset.import === 'replace') { if (items.length && !(await ask('Replace this day\'s ' + items.length + ' items with the ' + r.rows.length + ' imported?', { ok: 'Replace' }))) return; items = []; }
            r.rows.forEach((row) => items.push(mk(Object.assign(fieldsOf(row), row))));
            selected = null;
            touch();
            autofillMsg = '<strong>Imported ' + r.rows.length + (r.rows.length === 1 ? ' item' : ' items') + '.</strong>' + (r.skipped ? ' ' + r.skipped + (r.skipped === 1 ? ' row was skipped because it' : ' rows were skipped because they') + ' had no title or length.' : '') + ' Save day to keep them.';
            close();
            render();
            scrollToSecs(Math.max(0, r.rows[0].start - 1800));
            announce('Imported ' + r.rows.length + ' items.');
        });
        ta.focus();
    });

    // Load a saved template onto this day (it isn't saved until Save day).
    document.querySelectorAll('[data-load-template]').forEach((b) => b.addEventListener('click', async () => {
        const t = (D.templates || []).find((x) => x.id === b.dataset.loadTemplate);
        const menu = b.closest('details');
        if (menu) menu.open = false;
        if (!t) return;
        if (items.length && !(await ask('Replace this day\'s layout with the template "' + t.name + '"?', { ok: 'Load template' }))) return;
        items = (t.items || []).filter((it) => +it.duration > 0 && +it.start < DAY).map(mk);
        selected = null;
        touch();
        autofillMsg = 'Loaded the template <strong>' + esc(t.name) + '</strong> (' + items.length + (items.length === 1 ? ' item' : ' items') + '). Save day to use it on this date.';
        render();
        announce('Loaded the template ' + t.name + '.');
    }));

    // View controls.
    document.querySelectorAll('.tm-day-zoom [data-zoom]').forEach((b) => {
        b.setAttribute('aria-pressed', +b.dataset.zoom === pxPerMin ? 'true' : 'false');
        b.addEventListener('click', () => {
            const mid = (el.scroll.scrollTop + el.scroll.clientHeight / 2) / scale();
            pxPerMin = +b.dataset.zoom;
            setStore('tm_day_zoom', String(pxPerMin));
            document.querySelectorAll('.tm-day-zoom [data-zoom]').forEach((x) => x.setAttribute('aria-pressed', x === b ? 'true' : 'false'));
            render();
            el.scroll.scrollTop = Math.max(0, mid * scale() - el.scroll.clientHeight / 2);
        });
    });
    const snapSel = byId('tm-day-snap');
    snapSel.value = String(snap);
    snapSel.addEventListener('change', () => { snap = +snapSel.value; setStore('tm_day_snap', String(snap)); });
    const refToggle = byId('tm-day-ref-toggle');
    refToggle.checked = showRef;
    refToggle.addEventListener('change', () => { showRef = refToggle.checked; setStore('tm_day_ref', showRef ? '1' : '0'); render(); });

    /* ------------------------------------------------------------------ *
     * Save
     * ------------------------------------------------------------------ */
    function serialize() {
        return items.map((it, i) => ({ it, i })).sort((a, b) => a.it.start - b.it.start || a.i - b.i).map(({ it }) => {
            const o = fieldsOf(it);
            o.start = it.start; o.duration = it.duration; o.src_dur = it.src_dur; o.fill = it.fill;
            return o;
        });
    }
    let submitter = null;
    document.querySelectorAll('[form="tm-day-form"]').forEach((b) => b.addEventListener('click', () => { submitter = b; }));
    // Every way of submitting the day form asks its question in the page first. decide()
    // answers whether to go ahead (and prepares the form); then the same button submits.
    async function decide(sub) {
        const name = sub ? sub.name : '';
        if (name === 'telemetry_day_revert') {
            return ask('Go back to the regular schedule on this date? This day\'s own layout is deleted.', { ok: 'Use regular schedule', danger: true });
        }
        if (name === 'telemetry_day_clear_weekly') {
            return ask('Remove the weekly ' + D.weekly.weekday + ' layout? ' + D.weekly.weekday + 's go back to the regular schedule, except dates with a layout of their own.', { ok: 'Remove', danger: true });
        }
        if (name === 'telemetry_day_delete_template') {
            const t = (D.templates || []).find((x) => x.id === sub.dataset.deleteTemplate);
            if (!t || !(await ask('Delete the template "' + t.name + '"? Days made from it are unchanged.', { ok: 'Delete', danger: true }))) return false;
            byId('tm-day-template-id').value = t.id;
            return true;
        }
        if (name === 'telemetry_day_save_weekly' || name === 'telemetry_day_save_template') {
            if (!items.length) { await tell('Put something on the day first: an empty layout can\'t be reused.'); return false; }
            if (name === 'telemetry_day_save_weekly') {
                if (!(await ask('Use this layout for every ' + D.weekly.weekday + '? It replaces the regular schedule on each ' + D.weekly.weekday + ' that has no layout of its own' + (D.weekly.has ? ', and replaces the current weekly ' + D.weekly.weekday + ' layout' : '') + '.', { ok: 'Save for every ' + D.weekly.weekday }))) return false;
            } else {
                const tplName = ((await askText('Name this template (for example "Holiday marathon"):', { ok: 'Save template' })) || '').trim();
                if (!tplName) return false;
                byId('tm-day-template-name').value = tplName;
            }
            el.payload.value = JSON.stringify(serialize());
            return true;
        }
        // Save day
        if (!D.hasCustom && !dirty) { announce('Nothing to save yet: this day follows the regular schedule.'); autofillMsg = 'Nothing to save yet: this day still follows the regular schedule. Drag something onto it, or start from the regular schedule.'; renderNotes(); return false; }
        if (!items.length && !(await ask('This day is empty, so the channel will be off air all day. Save it anyway?', { ok: 'Save empty day', danger: true }))) return false;
        el.payload.value = JSON.stringify(serialize());
        return true;
    }
    let cleared = false;   // decide() said yes: let the next submit through
    el.form.addEventListener('submit', (e) => {
        if (cleared) { cleared = false; dirty = false; return; }
        e.preventDefault();
        const sub = e.submitter || submitter;
        decide(sub).then((go) => {
            if (!go) return;
            // Not from inside this submit event: when decide() needed no dialog it answers at
            // once, and a form ignores a new submit while it is still handling the last one.
            setTimeout(() => {
                cleared = true;
                if (el.form.requestSubmit) el.form.requestSubmit(sub || undefined);
                else { dirty = false; if (sub) { const h = document.createElement('input'); h.type = 'hidden'; h.name = sub.name; h.value = sub.value || '1'; el.form.appendChild(h); } el.form.submit(); }
            }, 0);
        });
    });
    window.addEventListener('beforeunload', (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

    /* ------------------------------------------------------------------ *
     * Preview player (first box in the right-hand column)
     *
     * Plays what is on this page: the day's own layout, unsaved changes included,
     * or the regular schedule when the day isn't customised. It works by schedule
     * time: the playhead is a moment of the day, the video is the item airing at
     * that moment, opened at the right offset. Items with no stream URL, and
     * off-air time, are skipped. An item cut short on the timeline stops where the
     * timeline cuts it. Because it looks items up by time each time it moves on,
     * edits made while it plays are picked up at the next item.
     * ------------------------------------------------------------------ */
    let player = null;
    (function () {
        const video = byId('tm-day-video');
        const ui = { now: byId('tm-dplayer-now'), play: byId('tm-dplayer-play'), prev: byId('tm-dplayer-prev'), next: byId('tm-dplayer-next'), time: byId('tm-dplayer-time'), go: byId('tm-dplayer-go'), head: byId('tm-dplayer-head') };
        if (!video || !ui.play) return;

        const head = document.createElement('div');
        head.className = 'tm-dplay';
        head.hidden = true;
        head.innerHTML = '<span></span>';
        el.canvas.appendChild(head);

        let active = false;      // a session is running (playing or paused)
        let cur = null;          // the entry on air: {title, url, s, e, uid}
        let at = 0;              // playhead, seconds after midnight
        let hls = null;
        let note = '';
        let token = 0;           // guards against events from a video that was replaced

        // What airs on this page, in order: [{title, url, s, e, uid, cat}].
        function entries() {
            const own = customised();
            const list = own
                ? layout(items).rows.map((r) => ({ title: r.it.title, url: r.it.url || r.it.vod_source || '', s: r.s, e: r.e, uid: r.it.uid, cat: catOf(r.it.category) }))
                : (D.regular || []).filter((r) => r.kind !== 'gap' && r.start >= 0 && r.start < DAY).map((r) => ({ title: r.title, url: r.url || r.vod_source || '', s: r.start, e: r.end, uid: null, cat: catOf(r.category) }));
            return list.filter((x) => x.e > x.s).sort((a, b) => a.s - b.s);
        }
        const playable = (x) => /^(https?:\/\/|\/(?!\/))/i.test(String(x.url || '').trim());

        function setNow(html) { ui.now.innerHTML = html + (note ? '<span class="is-note">' + esc(note) + '</span>' : ''); }
        function setPlayBtn() {
            const playing = active && !video.paused;
            ui.play.querySelector('.dashicons').className = 'dashicons ' + (playing ? 'dashicons-controls-pause' : 'dashicons-controls-play');
            ui.play.querySelector('.tm-dplayer-play-label').textContent = playing ? 'Pause' : (active ? 'Resume' : 'Play');
        }
        function unload() {
            token++;
            if (hls) { try { hls.destroy(); } catch (e) {} hls = null; }
            video.pause();
            video.removeAttribute('src');
            try { video.load(); } catch (e) {}
        }
        function stop(message) {
            unload();
            active = false; cur = null;
            head.hidden = true;
            el.track.querySelectorAll('.tm-dblk.is-playing').forEach((b) => b.classList.remove('is-playing'));
            setNow(esc(message || 'Nothing is playing.'));
            note = '';
            setPlayBtn();
        }

        // Draws the playhead and marks the item on air. Called on every time update and after render().
        function paint(follow) {
            if (!active) { head.hidden = true; return; }
            head.hidden = false;
            head.style.top = y(at) + 'px';
            head.firstChild.textContent = clock(Math.floor(at), true);
            el.track.querySelectorAll('.tm-dblk.is-playing').forEach((b) => b.classList.remove('is-playing'));
            if (cur && cur.uid) {
                const blk = el.track.querySelector('[data-uid="' + cur.uid + '"]') || Array.from(el.track.querySelectorAll('[data-members]')).find((g) => g.dataset.members.split(' ').includes(cur.uid));
                if (blk) blk.classList.add('is-playing');
            }
            // Follow along: keep the playhead in view, unless the user is dragging something.
            if (!drag) {
                const top = y(at), view = el.scroll.scrollTop, h = el.scroll.clientHeight;
                if (follow || top < view + 30 || top > view + h - 50) el.scroll.scrollTo({ top: Math.max(0, top - h / 3), behavior: follow ? 'smooth' : 'auto' });
            }
        }
        function describe() {
            if (!cur) return;
            const list = entries();
            const nx = list.find((x) => x.s >= cur.e && playable(x));
            setNow('<strong>' + esc(cur.title) + '</strong><span class="tm-dplayer-line">' + esc(clock(cur.s) + ' – ' + clock(cur.e) + ' · ' + tc(Math.max(0, at - cur.s)) + ' of ' + tc(cur.e - cur.s)) + '</span>'
                + '<span class="tm-dplayer-line">' + (nx ? 'Next: ' + esc(nx.title) + ' at ' + esc(clock(nx.s)) : 'Last item of the day') + '</span>');
        }

        // Starts the entry airing at (or first after) `t`, opened at the matching offset.
        function playAt(t, opts) {
            opts = opts || {};
            const list = entries();
            if (!list.length) { stop('There is nothing on this day to play.'); return; }
            t = Math.max(0, Math.round(t));
            let skipped = 0;
            let entry = list.find((x) => x.s <= t && x.e > t) || list.find((x) => x.s >= t);
            while (entry && !playable(entry)) { skipped++; const after = entry.e; entry = list.find((x) => x.s >= after); t = entry ? entry.s : t; }
            if (!entry) { note = opts.note || ''; stop(skipped ? 'Nothing after ' + clock(t) + ' has a stream URL to play.' : 'Reached the end of the day.'); return; }
            note = skipped ? 'Skipped ' + skipped + (skipped === 1 ? ' item' : ' items') + ' with no stream URL.' : (opts.note || '');
            const offset = Math.max(0, t - entry.s);
            unload();
            const mine = ++token;
            active = true; cur = entry; at = entry.s + offset;
            const url = String(entry.url).trim();
            const begin = () => {
                if (mine !== token) return;
                if (offset > 0) { try { video.currentTime = offset; } catch (e) {} }
                const p = video.play();
                if (p && p.catch) p.catch(() => { if (mine === token) setPlayBtn(); });   // autoplay blocked: Resume starts it
            };
            const failed = () => { if (mine === token) playAt(entry.e, { note: '"' + entry.title + '" couldn\'t be played, so it was skipped.' }); };
            if (/\.m3u8(\?|#|$)/i.test(url) && window.Hls && window.Hls.isSupported()) {
                hls = new window.Hls({ startPosition: offset > 0 ? offset : -1 });
                hls.on(window.Hls.Events.MANIFEST_PARSED, begin);
                hls.on(window.Hls.Events.ERROR, (ev, data) => { if (data && data.fatal) failed(); });
                hls.loadSource(url);
                hls.attachMedia(video);
            } else {
                video.onerror = failed;
                video.addEventListener('loadedmetadata', begin, { once: true });
                video.src = url;
            }
            describe(); paint(true); setPlayBtn();
        }
        const advance = () => { if (cur) playAt(cur.e); };

        video.addEventListener('timeupdate', () => {
            if (!active || !cur) return;
            at = Math.min(cur.e, cur.s + (video.currentTime || 0));
            if (at >= cur.e - 0.25) { advance(); return; }   // the timeline cuts it here
            describe(); paint();
        });
        video.addEventListener('ended', () => { if (active) advance(); });
        video.addEventListener('play', setPlayBtn);
        video.addEventListener('pause', setPlayBtn);

        function startPoint() {
            const list = entries();
            const sel = selected ? findItem(selected) : null;
            if (sel) return sel.start;
            if (D.now !== null && D.now !== undefined && D.now >= 0 && D.now < DAY) return D.now;
            return list.length ? list[0].s : 0;
        }
        ui.play.addEventListener('click', () => {
            if (!active) { playAt(startPoint()); return; }
            if (video.paused) { const p = video.play(); if (p && p.catch) p.catch(() => {}); } else video.pause();
        });
        ui.next.addEventListener('click', () => {
            if (active && cur) { playAt(cur.e); return; }
            const list = entries(), from = startPoint();
            const here = list.find((x) => x.s <= from && x.e > from);
            playAt(here ? here.e : from);
        });
        ui.prev.addEventListener('click', () => {
            const list = entries();
            const ref = active && cur ? cur.s : startPoint();
            // More than 3 s into an item: back to its start. Otherwise the playable item before it.
            if (active && cur && at - cur.s > 3) { playAt(cur.s); return; }
            const before = list.filter((x) => x.s < ref && playable(x));
            playAt(before.length ? before[before.length - 1].s : (list.length ? list[0].s : 0));
        });
        function goTo() {
            const w = parseClock(ui.time.value);
            if (w === null) { announce('Use a time like 14:30 or 2:30 PM.'); ui.time.focus(); return; }
            playAt(Math.min(DAY - 1, fromWall(w)));
        }
        ui.go.addEventListener('click', goTo);
        ui.time.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); goTo(); } });

        player = { paint: () => { paint(); if (ui.head) ui.head.textContent = customised() ? (dirty ? 'Plays this page, unsaved changes included' : 'Plays this day\'s layout') : 'Plays the regular schedule for this date'; }, playAt, stop, state: () => ({ active, at, cur }) };
        window.telemetryDayPlayer = player;
    })();

    /* ------------------------------------------------------------------ *
     * Pre-flight (assets/js/telemetry-preflight.js runs the window; this
     * says what to check on this day)
     * ------------------------------------------------------------------ */
    const customised = () => items.length > 0 || D.hasCustom || dirty;
    function showItem(uid) {
        const it = findItem(uid);
        if (!it) return;
        scrollToSecs(it.start, 'center');
        selectItem(uid, true);
    }
    window.telemetryPreflightSource = {
        collect() {
            // What airs on this day: its own layout, or the regular schedule for the date.
            const own = customised();
            const list = own ? layout(items).rows.map((r) => r.it) : (D.regular || []).filter((r) => r.kind !== 'gap' && r.start >= 0 && r.start < DAY);
            const out = [], byUrl = new Map();
            list.forEach((it, i) => {
                const url = String(it.url || it.vod_source || '').trim();
                if (!url) { out.push({ id: 'nourl-' + i, title: it.title, url: '', duration: it.src_dur || it.duration, sub: 'At ' + clock(it.start) + ' · ' + CATS[catOf(it.category)], refs: [it], readonly: !own }); return; }
                // Grouped by video and title, so an item keeps its own name in the list (the
                // video itself is still checked once).
                const key = url + '\u0000' + it.title;
                let g = byUrl.get(key);
                if (!g) { g = { id: 'u' + byUrl.size, title: it.title, url, duration: it.src_dur || it.duration, refs: [], readonly: !own }; byUrl.set(key, g); out.push(g); }
                g.refs.push(it);
            });
            // One row per video and title, however often it airs (Autofill can use a clip dozens of times).
            byUrl.forEach((g) => {
                const n = g.refs.length;
                g.sub = (n === 1 ? 'At ' + clock(g.refs[0].start) : 'Airs ' + n + ' times, first at ' + clock(g.refs[0].start)) + ' · ' + CATS[catOf(g.refs[0].category)] + (g.refs.every((r) => r.fill) ? ' · autofill' : '');
            });
            return out;
        },
        checks() {
            const out = [];
            if (!customised()) {
                out.push({ level: 'ok', text: 'This day follows the regular schedule, so these are the videos it airs. To change their lengths, run pre-flight on the Schedule screen.' });
                return out;
            }
            if (!items.length) { out.push({ level: 'error', text: 'This day is empty, so the channel is off air all day.' }); return out; }
            const lay = layout(items);
            const canFill = D.policy.broll && D.policy.brollCount > 0;
            const autofill = { label: 'Autofill gaps', action: () => el.autofill.click() };
            let empty = 0, gaps = 0, firstGap = null;
            lay.gaps.forEach((g) => { const s = Math.max(g.s, D.floor), e = Math.min(g.e, DAY); if (e > s) { empty += e - s; gaps++; if (firstGap === null) firstGap = s; } });
            if (empty) out.push({ level: 'warn', text: human(empty) + ' of this day is off air (' + gaps + (gaps === 1 ? ' gap' : ' gaps') + '). MediaTailor plays the filler slate then.', fix: canFill ? autofill : null, show: () => scrollToSecs(firstGap, 'center') });
            else out.push({ level: 'ok', text: 'Every minute of the day has something scheduled.' });
            lay.rows.forEach((r) => { if (r.cutBy && !r.it.fill) out.push({ level: 'warn', text: r.it.title + ' is cut ' + human(r.it.duration - (r.e - r.s)) + ' short because ' + r.cutBy.title + ' starts at ' + clock(r.e) + '.', show: () => showItem(r.it.uid) }); });
            lay.hidden.forEach((h) => out.push({ level: 'error', text: h.it.title + ' never airs: ' + h.by.title + ' starts at the same time.', show: () => showItem(h.it.uid) }));
            lay.rows.filter((r) => r.s < D.floor).forEach((r) => out.push({ level: 'error', text: r.it.title + ' is before the channel starts at ' + clock(D.floor) + ', so it won\'t air.', show: () => showItem(r.it.uid) }));
            if (items.length > D.maxItems) out.push({ level: 'error', text: 'This day has ' + items.length + ' items; only the first ' + D.maxItems + ' are saved.' });
            const cats = items.map((it) => catOf(it.category));
            if (D.policy.breaks && D.policy.breakCount && cats.some((c) => c === 'feature' || c === 'live') && !cats.some((c) => c === 'commercial' || c === 'promo')) {
                out.push({ level: 'warn', text: 'Breaks are on for this channel, but this day has no ads or promos. Autofill adds them where there\'s room after a program.', fix: autofill });
            }
            // The same program again within the channel's repeat window (set on the Schedule screen).
            const rh = +D.policy.repeatHours || 0;
            if (rh > 0) {
                const seen = new Map(); let reps = 0;
                lay.rows.forEach((r) => {
                    const c = catOf(r.it.category);
                    if (r.it.fill || c === 'broll' || c === 'commercial' || c === 'promo') return;
                    const k = String(r.it.title).trim().toLowerCase();
                    const prev = seen.get(k);
                    if (prev !== undefined && r.s - prev < rh * 3600) { reps++; if (reps <= 4) out.push({ level: 'warn', text: r.it.title + ' airs again at ' + clock(r.s) + ', ' + human(Math.max(0, r.s - prev)) + ' after it last ended; the repeat warning is set to ' + rh + (rh === 1 ? ' hour.' : ' hours.'), show: () => showItem(r.it.uid) }); }
                    seen.set(k, r.e);
                });
                if (reps > 4) out.push({ level: 'warn', text: (reps - 4) + ' more repeats within ' + rh + (rh === 1 ? ' hour.' : ' hours.') });
            }
            if (lay.carry && lay.carry.cut) out.push({ level: 'ok', text: lay.carry.c.title + ', still playing from the day before, is cut at ' + clock(lay.carry.end) + '.' });
            if (lay.end > DAY && !D.nextCustom && lay.resume) out.push({ level: 'ok', text: 'The last item runs ' + human(lay.end - DAY) + ' past midnight. The regular schedule resumes at ' + clock(lay.resume.at) + ' the next day.' });
            if (dirty) out.push({ level: 'warn', text: 'You have unsaved changes. The feeds and MediaTailor use the saved layout until you save the day.', fix: { label: 'Save day', action: () => { const b = byId('tm-day-save'); if (b) b.click(); } } });
            return out;
        },
        missingUrl() {
            return { level: 'error', text: 'No stream URL. MediaTailor plays the filler slate in its place, and the M3U8 playlist leaves it out.' };
        },
        apply(g, media) {
            // The real video length: every use of this video gets it. An item set to play in
            // full plays the new length; one that's shorter than the video stays as set.
            g.refs.forEach((it) => {
                const was = it.src_dur || it.duration;
                it.src_dur = media;
                if (it.duration >= was || it.duration > media) it.duration = media;
            });
            touch();
            render();
            return true;
        },
        applied(g, media) { return 'Length set to the video\'s (' + tc(media) + ')' + (g.refs.length > 1 ? ' for all ' + g.refs.length + ' uses' : '') + '. Save the day to keep it.'; },
        afterApply() { return this.checks(); },
        jump(g) {
            const it = g.refs[0];
            if (!it || !it.uid) { scrollToSecs(it ? it.start : 0, 'center'); return; }
            showItem(it.uid);
            if (!g.url) setTimeout(() => insp.url.focus(), 50);
        },
        subline() {
            if (!customised()) return 'Checked against the regular schedule for this date.';
            return dirty ? 'These results include changes you haven\'t saved. Save the day to update the feeds.' : 'Checked against this day\'s saved layout.';
        },
    };

    /* ------------------------------------------------------------------ *
     * Start
     * ------------------------------------------------------------------ */
    L = layout(items);
    if (L.rows.length) {
        const last = L.rows[L.rows.length - 1];
        insertAt = last.e < DAY ? last.e : Math.max(L.carryEnd, D.floor);
    } else {
        insertAt = Math.min(DAY - 1, Math.max(L.carryEnd, D.floor));
    }
    render();
    renderFinder();
    if (src === 'library') searchLibrary(true);
    if (src === 'suggest') queueSuggest();
    // Arriving from the guide grid (…#at=<seconds after midnight>): open at that time, with
    // the item airing then selected, or "Add at" set there when it's empty time.
    const atHash = /[#&]at=(\d+)/.exec(window.location.hash || '');
    const openAt = atHash ? Math.min(DAY - 1, parseInt(atHash[1], 10)) : null;
    document.addEventListener('DOMContentLoaded', () => {
        // Nothing on the day yet: adding is the only thing to do, so Add content opens by itself.
        const finderBox = byId('tm-day-finder');
        if (finderBox && window.telemetrySetPanel && (!items.length || (openAt !== null && !L.rows.some((r) => r.s <= openAt && r.e > openAt)))) window.telemetrySetPanel(finderBox, false);
    });
    if (openAt !== null) {
        const hit = L.rows.find((r) => r.s <= openAt && r.e > openAt);
        if (hit) selectItem(hit.it.uid); else { insertAt = openAt; render(); }
        scrollToSecs(Math.max(0, openAt - 1800));
    } else
    if (D.now !== null && D.now !== undefined && D.now < DAY) scrollToSecs(Math.max(0, D.now - 3600));
    else if (L.rows.length) scrollToSecs(Math.max(0, L.rows[0].s - 1800));
    if (D.now !== null && D.now !== undefined) {
        setInterval(() => { D.now += 60; const n = el.canvas.querySelector('.tm-dnow'); if (n) n.style.top = y(D.now) + 'px'; }, 60000);
    }
})();
