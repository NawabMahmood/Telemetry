/**
 * Telemetry pre-flight check.
 *
 * Checks the schedule and every stream URL, then lists what needs fixing with a
 * link to each item. The core here (the window, probing, length comparison,
 * "Use video length") is shared; what to check comes from a *source*:
 *   - the Schedule screen's rows (workspaceSource below, the default), or
 *   - window.telemetryPreflightSource, which the Day editor sets.
 *
 * A source provides:
 *   collect()        → [{id, title, url, duration, sub, readonly?}]  (duration = seconds to compare with the video)
 *   checks(items)    → [{level, text, fix?: {label, action}, show?: fn}]  (may return a Promise)
 *   missingUrl(item) → {level, text}
 *   apply(item, media) → true if it changed the item's length (not called for readonly items)
 *   applied(item, media) → the message shown after "Use video length"
 *   afterApply()     → new checks after lengths changed (optional; may return a Promise)
 *   jump(item)       → reveal the item after the window closes
 *   mark(item)       → show the item's result outside the window (optional)
 *   subline()        → the line under the summary
 */
document.addEventListener('DOMContentLoaded', function () {
    const openBtn = document.getElementById('telemetry-preflight-btn');
    const modal = document.getElementById('telemetry-preflight-modal');
    const content = document.getElementById('telemetry-preflight-content');
    if (!openBtn || !modal || !content) return;

    const ajaxUrl = (typeof telemetryData !== 'undefined' && telemetryData.ajaxUrl) ? telemetryData.ajaxUrl : window.ajaxurl;
    const probeNonce = (typeof telemetryData !== 'undefined') ? telemetryData.probeNonce : '';
    const esc = (t) => (window.escapeHtml ? window.escapeHtml(t) : String(t || ''));
    const fmt = (s) => (window.formatDuration ? window.formatDuration(s) : String(s));
    const parseDur = (v) => (window.parseDuration ? window.parseDuration(v) : 0);
    const CONCURRENCY = 4;

    const src = window.telemetryPreflightSource || workspaceSource();
    let runId = 0;
    let state = null;

    // ------------------------------------------------------------ Schedule screen
    function workspaceSource() {
        const LISTS = [
            { type: 'main', label: 'Sequence', container: 'xmltv-programs-container', panel: 'xmltv-panel-main', aired: true },
            { type: 'interstitial', label: 'Breaks', container: 'xmltv-interstitial-container', panel: 'xmltv-panel-interstitial', aired: true },
            { type: 'broll', label: 'B-roll', container: 'xmltv-broll-container', panel: 'xmltv-panel-broll', aired: true },
            { type: 'fixed', label: 'Fixed events', container: 'xmltv-fixed-container', panel: 'xmltv-panel-fixed', aired: false }
        ];

        // Track unsaved edits so results can say whether they're live yet.
        let dirty = false;
        const form = document.getElementById('xmltv-settings-form');
        if (form) ['input', 'change'].forEach(ev => form.addEventListener(ev, () => { dirty = true; }));
        document.addEventListener('click', (e) => { if (e.target.closest('.remove-program-btn, .move-row-btn, .lock-time-btn, #add-history-btn, #add-broll-history-btn, #add-interstitial-history-btn, #add-fixed-history-btn, #add-fixed-to-playout-btn, #auto-pad-btn, .gap-pad-btn, .copy-to-main-btn, #clear-program-btn')) dirty = true; });
        document.addEventListener('dragend', (e) => { if (e.target && e.target.closest && e.target.closest('.xmltv-row')) dirty = true; });   // reordering

        function showPanel(panelId) {
            if (window.telemetryShowPanel) return window.telemetryShowPanel(panelId);
            const panel = document.getElementById(panelId);
            if (!panel) return null;
            if (panel.classList.contains('is-collapsed')) {
                const head = panel.querySelector('.xmltv-panel-header');
                if (head) head.click(); else panel.classList.remove('is-collapsed');
            }
            return panel;
        }
        const showPanelAction = (panelId) => () => { const p = showPanel(panelId); if (p) p.scrollIntoView({ block: 'start', behavior: 'smooth' }); };

        function scheduleChecks(preview, items) {
            const checks = [];
            const setting = (sel) => { const el = document.querySelector(sel); return el ? el.value : ''; };
            const count = (type) => items.filter(i => i.list.type === type).length;

            if (!preview) {
                checks.push({ level: 'error', text: 'The schedule couldn\'t be calculated. Reload the page and try again.' });
                return checks;
            }
            if (count('main') === 0) checks.push({ level: 'error', text: 'The sequence is empty, so the channel is off air.', show: showPanelAction('xmltv-panel-main') });

            const run = preview.run_secs, target = preview.target_secs;
            const fillsWithBroll = preview.fill === 'broll';
            if (run === target) checks.push({ level: 'ok', text: `The block is full (${fmt(target)}).` });
            else if (run < target) checks.push({
                level: fillsWithBroll ? 'ok' : 'warn',
                text: fillsWithBroll ? `The sequence is ${fmt(target - run)} short of the ${fmt(target)} block; B-roll fills the rest.` : `The sequence is ${fmt(target - run)} short of the ${fmt(target)} block, so that time is off air.`,
                fix: fillsWithBroll ? null : { label: 'Fill to the hour', action: () => { const b = document.getElementById('auto-pad-btn'); if (b) b.click(); } }
            });
            else checks.push({ level: 'warn', text: `The sequence runs ${fmt(run - target)} over the ${fmt(target)} block, so each block starts later than the last.` });

            (preview.warnings || []).forEach(w => { if (!/runs .* longer than the/.test(w)) checks.push({ level: 'warn', text: w }); });

            // Repeats: the same program airing again within the channel's repeat window. The block
            // repeats, so the last airing in a block is also compared with the first in the next.
            const repeatHours = parseInt(setting('input[name="rules[repeat_hours]"]'), 10) || 0;
            if (repeatHours > 0) {
                const blockLen = Math.max(target, run);
                const byTitle = new Map();
                (preview.events || []).forEach(e => {
                    if (e.kind !== 'program' || String(e.category || '').toLowerCase() === 'broll') return;
                    const k = String(e.title || '').trim().toLowerCase();
                    if (!k) return;
                    if (!byTitle.has(k)) byTitle.set(k, []);
                    byTitle.get(k).push({ title: e.title, s: e.offset, e: e.offset + e.duration });
                });
                const repeats = [];
                byTitle.forEach(list => {
                    list.sort((a, b) => a.s - b.s);
                    let worst = null;
                    list.forEach((o, i) => {
                        const nx = list[i + 1] || { s: list[0].s + blockLen };
                        const gap = nx.s - o.e;
                        if (gap < repeatHours * 3600 && (worst === null || gap < worst)) worst = gap;
                    });
                    if (worst !== null) repeats.push({ title: list[0].title, gap: Math.max(0, worst) });
                });
                if (repeats.length > 4) checks.push({ level: 'warn', text: `${repeats.length} programs air again within ${repeatHours} ${repeatHours === 1 ? 'hour' : 'hours'} of ending (the block is ${fmt(blockLen)} long, and it repeats). Lengthen the block, add programs, or lower the repeat warning.` });
                else repeats.forEach(r => checks.push({ level: 'warn', text: `"${r.title}" airs again ${fmt(r.gap)} after it ends; the repeat warning is set to ${repeatHours} ${repeatHours === 1 ? 'hour' : 'hours'}.` }));
                if (!repeats.length) checks.push({ level: 'ok', text: `No program repeats within ${repeatHours} ${repeatHours === 1 ? 'hour' : 'hours'}.` });
            }

            if (setting('select[name="xmltv_interstitials_enable"]') === 'yes' && count('interstitial') === 0)
                checks.push({ level: 'warn', text: 'Breaks are turned on, but the Breaks list is empty.', show: showPanelAction('xmltv-panel-interstitial') });
            if (setting('select[name="xmltv_broll_enable"]') === 'yes' && count('broll') === 0)
                checks.push({ level: 'warn', text: 'Gaps are set to fill with B-roll, but the B-roll list is empty, so gaps go off air.', show: showPanelAction('xmltv-panel-broll') });
            return checks;
        }

        return {
            collect() {
                const items = [];
                LISTS.forEach(list => {
                    const c = document.getElementById(list.container);
                    if (!c) return;
                    c.querySelectorAll('.xmltv-row').forEach((row, i) => {
                        const val = (k) => { const el = row.querySelector(`[name$="[${k}]"]`); return el ? el.value.trim() : ''; };
                        items.push({ id: list.type + '-' + i, row, list, title: val('title'), url: val('url') || val('vod_source'), duration: parseDur(val('duration')), sub: list.label + (list.aired ? '' : ' (template, not aired)') });
                    });
                });
                return items;
            },
            async checks(items) {
                const preview = window.refreshSchedulePreview ? await window.refreshSchedulePreview() : null;
                return scheduleChecks(preview, items);
            },
            missingUrl(it) {
                return it.list.aired
                    ? { level: 'error', text: 'No stream URL. This item is left out of the playlist, so playout runs ahead of the guide.' }
                    : { level: 'warn', text: 'No stream URL yet.' };
            },
            apply(it, media) {
                const durEl = it.row.querySelector('.row-duration');
                if (!durEl) return false;
                durEl.value = fmt(media);
                durEl.dispatchEvent(new Event('input', { bubbles: true }));
                dirty = true;
                return true;
            },
            applied(it, media) { return 'Duration set to the video length (' + fmt(media) + '). Save changes to keep it.'; },
            async afterApply() {
                const p = window.refreshSchedulePreview ? await window.refreshSchedulePreview() : null;
                return p ? scheduleChecks(p, state.items) : null;
            },
            jump(it) {
                showPanel(it.list.panel);
                const row = it.row;
                if (row.classList.contains('is-collapsed')) { const t = row.querySelector('.col-toggle'); if (t) t.click(); }
                row.scrollIntoView({ block: 'center', behavior: 'smooth' });
                const target = !it.title ? row.querySelector('[name$="[title]"]') : row.querySelector('.row-url');
                if (target) setTimeout(() => target.focus({ preventScroll: true }), 300);
                if (window.flashRow) window.flashRow(row);
            },
            mark(it) {
                const dot = it.row.querySelector('.preflight-dot');
                if (!dot) return;
                dot.classList.remove('status-success', 'status-error', 'status-warn');
                if (it.result) dot.classList.add(it.result.level === 'ok' ? 'status-success' : it.result.level === 'warn' ? 'status-warn' : 'status-error');
                dot.title = it.result ? it.result.text : 'Pre-flight status';
            },
            subline() { return dirty ? 'These results include changes you haven\'t saved. Save changes to update the exports.' : 'Checked against the saved schedule.'; },
        };
    }

    const mark = (it) => { if (src.mark) src.mark(it); };

    // ---------------------------------------------------------------- render
    const ICON = { ok: 'yes-alt', warn: 'warning', error: 'dismiss', pending: 'update' };
    const chip = (level, text) => `<span class="tm-pf-chip is-${level}"><span class="dashicons dashicons-${ICON[level]}"></span>${esc(text)}</span>`;

    function summary() {
        const all = state.checks.concat(state.items.map(i => i.result).filter(Boolean));
        const errors = all.filter(r => r.level === 'error').length;
        const warns = all.filter(r => r.level === 'warn').length;
        const pending = state.items.filter(i => !i.result).length + state.checks.filter(c => c.level === 'pending').length;
        let level, title;
        if (pending) { level = 'pending'; title = `Checking ${state.items.filter(i => i.result).length} of ${state.items.length} items…`; }
        else if (errors) { level = 'error'; title = `${errors} ${errors === 1 ? 'problem' : 'problems'} to fix` + (warns ? `, ${warns} ${warns === 1 ? 'warning' : 'warnings'}` : ''); }
        else if (warns) { level = 'warn'; title = `Ready to air with ${warns} ${warns === 1 ? 'warning' : 'warnings'}`; }
        else { level = 'ok'; title = 'Ready to air'; }
        return `<div class="tm-pf-summary is-${level}"><span class="dashicons dashicons-${ICON[level]}${level === 'pending' ? ' tm-spin' : ''}"></span><div><strong>${esc(title)}</strong><p>${esc(src.subline())}</p></div></div>`;
    }

    function itemRow(it) {
        const r = it.result || { level: 'pending', text: 'Checking…' };
        const fix = r.media && !it.readonly ? `<button type="button" class="button button-small" data-pf-usedur="${esc(it.id)}">Use video length (${fmt(r.media)})</button>` : '';
        const edit = r.level !== 'ok' && r.level !== 'pending' && !it.readonly ? `<button type="button" class="button-link" data-pf-jump="${esc(it.id)}">Edit</button>` : '';
        return `<tr class="is-${r.level}">
            <td><button type="button" class="button-link tm-pf-title" data-pf-jump="${esc(it.id)}">${esc(it.title || 'Untitled')}</button><span class="tm-muted">${esc(it.sub || '')}</span></td>
            <td class="tm-pf-dur">${fmt(it.duration)}</td>
            <td>${chip(r.level, r.level === 'pending' ? 'Checking' : (r.level === 'ok' ? 'OK' : r.level === 'warn' ? 'Warning' : 'Problem'))}<div class="tm-pf-msg">${esc(r.text)}</div>${fix || edit ? `<div class="tm-pf-actions">${fix}${edit}</div>` : ''}</td>
        </tr>`;
    }

    function render() {
        const checks = state.checks.map((c, i) => `<li class="is-${c.level}"><span class="dashicons dashicons-${ICON[c.level]}"></span><span>${esc(c.text)}</span>${c.fix ? `<button type="button" class="button button-small" data-pf-fix="${i}">${esc(c.fix.label)}</button>` : ''}${c.show ? `<button type="button" class="button-link" data-pf-show="${i}">Show</button>` : ''}</li>`).join('');
        // Problems first, then warnings, then OK; list order kept within each group.
        const rank = { error: 0, warn: 1, pending: 2, ok: 3 };
        const items = state.items.slice().sort((a, b) => rank[(a.result || { level: 'pending' }).level] - rank[(b.result || { level: 'pending' }).level]);
        content.innerHTML = `
            <div class="tm-pf">
                <div class="tm-pf-head"><h2 id="tm-pf-title">Pre-flight check</h2><button type="button" class="tm-icon" data-pf-close aria-label="Close"><span class="dashicons dashicons-no-alt"></span></button></div>
                <div class="tm-pf-body">
                    ${summary()}
                    <h3>Schedule</h3>
                    <ul class="tm-pf-checks">${checks}</ul>
                    <div class="tm-pf-media-head"><h3>Media <span class="tm-muted">(${state.items.length})</span></h3>${mismatched().length ? `<button type="button" class="button button-small" data-pf-useall>Use all video lengths (${mismatched().length})</button>` : ''}</div>
                    ${state.items.length ? `<table class="tm-pf-table"><thead><tr><th>Item</th><th class="tm-pf-dur">Duration</th><th>Result</th></tr></thead><tbody>${items.map(itemRow).join('')}</tbody></table>` : '<p class="tm-muted">No items to check.</p>'}
                </div>
                <div class="tm-pf-foot"><button type="button" class="button" data-pf-rerun ${state.items.some(i => !i.result) ? 'disabled' : ''}>Check again</button><button type="button" class="button button-primary" data-pf-close>Close</button></div>
            </div>`;
    }

    // Items whose real video length differs from the scheduled one, and can be changed here.
    const mismatched = () => state.items.filter(i => i.result && i.result.media && !i.readonly);

    /** Puts the measured length on an item. Returns true if it changed. */
    function applyLength(it) {
        if (!it || it.readonly || !it.result || !it.result.media) return false;
        const media = it.result.media;
        if (!src.apply(it, media)) return false;
        it.duration = media;
        it.result = { level: 'ok', text: src.applied(it, media) };
        mark(it);
        return true;
    }

    function afterLengthChange() {
        render();
        if (!src.afterApply) return;
        Promise.resolve(src.afterApply()).then(c => { if (c && modal.style.display === 'flex') { state.checks = c; render(); } });
    }

    // ---------------------------------------------------------------- run
    function probe(url, expected) {
        const fd = new FormData();
        fd.append('action', 'telemetry_probe_url');
        fd.append('nonce', probeNonce);
        fd.append('url', url);
        fd.append('expected', String(expected || 0));
        return fetch(ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(r => r.json())
            .then(j => (j && j.success ? j.data : { status: 'error', message: 'The check failed on the server.' }))
            .catch(() => ({ status: 'error', message: 'The check didn\'t complete. Check your connection and try again.' }));
    }

    const TOLERANCE = 2; // seconds, same as the server
    function compareLength(res, scheduled) {
        const level = res.status === 'ok' ? 'ok' : (res.status === 'warn' ? 'warn' : 'error');
        const media = res.media_duration;
        if (level === 'ok' && media && scheduled > 0) {
            const diff = media - scheduled;
            if (Math.abs(diff) > TOLERANCE) {
                return { level: 'warn', media, text: `The video is ${fmt(media)}, but the schedule says ${fmt(scheduled)} (${fmt(Math.abs(diff))} ${diff > 0 ? 'longer' : 'shorter'}). Playout and the guide will drift apart by that much.` };
            }
            // Within tolerance, but a 1-2 s difference still airs as slate on MediaTailor, so keep
            // the measured length so "Use video length" / "Use all video lengths" can fix it too.
            return { level: 'ok', media: diff !== 0 ? media : undefined, text: diff === 0 ? `Plays. Length ${fmt(media)} matches the schedule.` : `Plays. Length ${fmt(media)}, ${Math.abs(diff)} s ${diff > 0 ? 'longer' : 'shorter'} than the schedule.` };
        }
        return { level, text: res.message || '' };
    }

    async function run() {
        const myRun = ++runId;
        const items = src.collect().map(it => Object.assign(it, { result: null }));
        state = { checks: [{ level: 'pending', text: 'Calculating the schedule…' }], items };
        render();

        const checks = await Promise.resolve(src.checks(items));
        if (myRun !== runId) return;
        state.checks = checks;

        // Problems found without a network request; group the rest by URL so each is checked once.
        const toProbe = new Map();
        items.forEach(it => {
            if (!it.title) it.result = { level: 'error', text: 'Missing a title.' };
            else if (!it.url) it.result = src.missingUrl(it);
            else {
                if (!toProbe.has(it.url)) toProbe.set(it.url, []);
                toProbe.get(it.url).push(it);
            }
            if (it.result) mark(it);
        });
        render();

        const queue = Array.from(toProbe.values());
        const worker = async () => {
            while (queue.length) {
                const group = queue.shift();
                // One request per URL; each item's scheduled length is compared with the real one here.
                const res = await probe(group[0].url, 0);
                if (myRun !== runId) return;
                group.forEach(it => { it.result = compareLength(res, it.duration); it.renditions = res.renditions || []; mark(it); });
                render();
            }
        };
        await Promise.all(Array.from({ length: Math.min(CONCURRENCY, queue.length) }, worker));
        if (myRun !== runId) return;
        renditionCheck();
        render();
    }

    /*
     * MediaTailor needs every video in a channel to have the same set of renditions
     * (the same picture sizes): a video with a different set can stall playback when
     * the channel switches to it. Flags the videos that differ from the most common set.
     */
    function renditionCheck() {
        const withR = state.items.filter(i => i.renditions && i.renditions.length && i.result && i.result.level !== 'error');
        const counts = new Map();
        withR.forEach(i => { const k = i.renditions.join(', '); counts.set(k, (counts.get(k) || 0) + 1); });
        if (counts.size < 2) return;
        const usual = Array.from(counts.entries()).sort((a, b) => b[1] - a[1])[0][0];
        const name = (k) => (k === 'single' ? 'one rendition only' : k);
        const odd = withR.filter(i => i.renditions.join(', ') !== usual);
        odd.forEach(i => {
            i.result = Object.assign({}, i.result, { level: i.result.level === 'ok' ? 'warn' : i.result.level, text: i.result.text + ' Its renditions (' + name(i.renditions.join(', ')) + ') differ from most videos here (' + name(usual) + ').' });
            mark(i);
        });
        state.checks.push({ level: 'warn', text: `${odd.length} ${odd.length === 1 ? 'video has' : 'videos have'} different renditions from the rest (most have ${name(usual)}). MediaTailor needs every video in a channel to have the same set, or playback can stall when it switches. They are marked in the list below.` });
    }

    // ---------------------------------------------------------------- actions
    function open() {
        modal.style.display = 'flex';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', 'tm-pf-title');
        document.addEventListener('keydown', onKey);
        run().then(() => { const f = content.querySelector('.button-primary[data-pf-close]'); if (f) f.focus(); });
    }
    function close(refocus) {
        runId++; // stop updating
        modal.style.display = 'none';
        document.removeEventListener('keydown', onKey);
        if (refocus !== false) openBtn.focus();
    }
    function onKey(e) { if (e.key === 'Escape') close(); }

    content.addEventListener('click', function (e) {
        const t = e.target.closest('button');
        if (!t) return;
        if (t.hasAttribute('data-pf-close')) return close();
        if (t.hasAttribute('data-pf-rerun')) return run();
        const find = (id) => state.items.find(i => i.id === id);
        if (t.dataset.pfJump) { const it = find(t.dataset.pfJump); if (it) { close(false); src.jump(it); } return; }
        if (t.dataset.pfShow !== undefined) { const c = state.checks[+t.dataset.pfShow]; if (c && c.show) { close(false); c.show(); } return; }
        if (t.dataset.pfFix !== undefined) { const c = state.checks[+t.dataset.pfFix]; if (c && c.fix) { close(false); c.fix.action(); } return; }
        if (t.dataset.pfUsedur) {
            if (applyLength(find(t.dataset.pfUsedur))) afterLengthChange();
            return;
        }
        if (t.hasAttribute('data-pf-useall')) {
            const changed = mismatched().filter(applyLength).length;
            if (changed) afterLengthChange();
        }
    });

    openBtn.addEventListener('click', function (e) { e.preventDefault(); open(); });
    modal.addEventListener('click', function (e) { if (e.target === modal) close(); });
});
