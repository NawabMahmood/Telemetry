/**
 * Telemetry Engine - Core Logic & UI Router (Complete Fully Operational Script)
 */
(function($) {
    'use strict';

    const telemetryAjaxUrl = (typeof telemetryData !== 'undefined' && telemetryData.ajaxUrl) ? telemetryData.ajaxUrl : ajaxurl;
    const telemetryNonce = (typeof telemetryData !== 'undefined') ? telemetryData.probeNonce : '';
    let targetBlockSeconds = 14400;

    function escapeHtml(t) { return (t||"").toString().replace(/&/g,"&amp;").replace(/</g,"&lt;").replace(/>/g,"&gt;").replace(/"/g,"&quot;").replace(/'/g,"&#039;"); }
    function parseTimeStr(str) { if(!str) return 0; let p = str.split(':'); return (parseInt(p[0])||0)*3600 + (parseInt(p[1])||0)*60 + (parseInt(p[2])||0); }
    function formatTimeStr(totalSecs) { let safeSecs = totalSecs % 86400; if (safeSecs < 0) safeSecs += 86400; let h = Math.floor(safeSecs / 3600); let m = Math.floor((safeSecs % 3600) / 60); let s = safeSecs % 60; return String(h).padStart(2, '0') + ':' + String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0'); }
    function parseDuration(str) { if(!str) return 0; str = String(str); if(str.includes(':')) { let p = str.split(':'); if(p.length === 3) return (parseInt(p[0])||0)*3600 + (parseInt(p[1])||0)*60 + (parseInt(p[2])||0); if(p.length === 2) return (parseInt(p[0])||0)*60 + (parseInt(p[1])||0); } return parseInt(str) || 0; }
    function formatDuration(totalSecs) { if(isNaN(totalSecs) || totalSecs < 0) totalSecs = 0; let h = Math.floor(totalSecs / 3600); let m = Math.floor((totalSecs % 3600) / 60); let s = totalSecs % 60; return String(h).padStart(2, '0') + ':' + String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0'); }
    
    function format12HourTime(totalSecs) {
        let safeSecs = totalSecs % 86400; 
        if (safeSecs < 0) safeSecs += 86400; 
        let h = Math.floor(safeSecs / 3600); 
        let m = Math.floor((safeSecs % 3600) / 60); 
        let ampm = h >= 12 ? 'PM' : 'AM';
        let h12 = h % 12;
        if (h12 === 0) h12 = 12;
        return h12 + ':' + String(m).padStart(2, '0') + ' ' + ampm;
    }

    // ------------------------------------------------------------------
    // In-page dialogs and brief messages, used on every Telemetry screen in place of
    // the browser's own confirm / alert / prompt:
    //   tmConfirm(text, {ok, cancel, danger}) → Promise<boolean>
    //   tmAlert(text)                         → Promise<void>
    //   tmPrompt(text, {value, ok})           → Promise<string|null>   (null = cancelled)
    //   tmToast(text)                         a message that fades by itself
    // Enter confirms, Escape cancels, and focus returns to where it was.
    // ------------------------------------------------------------------
    function tmDialog(text, opts) {
        opts = opts || {};
        return new Promise((resolve) => {
            const back = document.activeElement;
            const ov = document.createElement('div');
            ov.className = 'xmltv-modal-overlay tm-dialog-overlay';
            ov.style.display = 'flex';
            ov.innerHTML = '<div class="tm-dialog" role="' + (opts.kind === 'alert' ? 'alertdialog' : 'dialog') + '" aria-modal="true" aria-describedby="tm-dialog-text"><p id="tm-dialog-text"></p>'
                + (opts.kind === 'prompt' ? '<input type="text" id="tm-dialog-input" autocomplete="off">' : '')
                + '<div class="tm-dialog-foot">' + (opts.kind === 'alert' ? '' : '<button type="button" data-d="cancel"></button>') + '<button type="button" data-d="ok" class="' + (opts.danger ? 'is-danger' : 'is-primary') + '"></button></div></div>';
            ov.querySelector('p').textContent = String(text == null ? '' : text);
            const okBtn = ov.querySelector('[data-d="ok"]'), cancelBtn = ov.querySelector('[data-d="cancel"]'), input = ov.querySelector('input');
            okBtn.textContent = opts.ok || 'OK';
            if (cancelBtn) cancelBtn.textContent = opts.cancel || 'Cancel';
            if (input) input.value = opts.value || '';
            const done = (yes) => {
                document.removeEventListener('keydown', onKey, true);
                ov.remove();
                if (back && back.focus && document.contains(back)) { try { back.focus({ preventScroll: true }); } catch (e) {} }
                resolve(opts.kind === 'prompt' ? (yes ? input.value : null) : (opts.kind === 'alert' ? undefined : yes));
            };
            const onKey = (e) => {
                if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); done(false); }
                else if (e.key === 'Enter' && (e.target === input || e.target === okBtn || !ov.contains(e.target))) { e.preventDefault(); e.stopPropagation(); done(true); }
                else if (e.key === 'Tab') {   // keep focus inside the dialog
                    const f = Array.from(ov.querySelectorAll('button, input'));
                    const i = f.indexOf(document.activeElement);
                    e.preventDefault();
                    f[(i + (e.shiftKey ? f.length - 1 : 1)) % f.length].focus();
                }
            };
            document.addEventListener('keydown', onKey, true);
            ov.addEventListener('click', (e) => {
                const b = e.target.closest('[data-d]');
                if (b) done(b.dataset.d === 'ok');
                else if (e.target === ov && opts.kind !== 'alert') done(false);
            });
            (document.querySelector('.tm') || document.body).appendChild(ov);
            (input || okBtn).focus();
        });
    }
    window.tmConfirm = (text, opts) => tmDialog(text, Object.assign({ kind: 'confirm' }, opts));
    window.tmAlert = (text, opts) => tmDialog(text, Object.assign({ kind: 'alert' }, opts));
    window.tmPrompt = (text, opts) => tmDialog(text, Object.assign({ kind: 'prompt' }, opts));
    let toastTimer = null;
    // tmToast(text, {action: 'Undo', run: fn}) adds one button to the message.
    window.tmToast = function(text, opts) {
        let t = document.querySelector('.tm-toast');
        if (!t) { t = document.createElement('div'); t.className = 'tm-toast'; t.setAttribute('role', 'status'); document.body.appendChild(t); }
        t.textContent = String(text);
        if (opts && opts.action && typeof opts.run === 'function') {
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'tm-toast-act'; b.textContent = opts.action;
            b.addEventListener('click', () => { t.classList.remove('is-on'); opts.run(); });
            t.appendChild(b);
        }
        t.classList.toggle('has-action', !!(opts && opts.action));
        t.classList.add('is-on');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => t.classList.remove('is-on'), opts && opts.action ? 8000 : 4500);
    };
    const tmConfirm = window.tmConfirm, tmAlert = window.tmAlert;

    window.parseTimeStr = parseTimeStr;
    window.formatTimeStr = formatTimeStr;
    window.parseDuration = parseDuration;
    window.formatDuration = formatDuration;
    window.format12HourTime = format12HourTime;
    window.escapeHtml = escapeHtml;

    window.flashRow = function(row) {
        if (!row) return; 
        row.style.boxShadow = '0 0 0 3px rgba(16, 185, 129, 0.3)';
        setTimeout(() => { row.style.boxShadow = ''; }, 500);
    };

    window.resetPreflightDots = function() {
        document.querySelectorAll('.preflight-dot').forEach(dot => {
            dot.classList.remove('status-success', 'status-error', 'status-warn');
        });
    };

    window.updateSimpleCalculations = function(containerEl) {
        if (!containerEl) return;
        Array.from(containerEl.querySelectorAll('.xmltv-row')).forEach((row, index) => {
            row.querySelectorAll('input, select').forEach(inp => { 
                let name = inp.getAttribute('name');
                if (name) {
                    let newName = name.replace(/\[\d+\]/, "[" + index + "]");
                    if (name !== newName) inp.setAttribute('name', newName);
                }
            });
        });
    };

    // ------------------------------------------------------------------
    // Live schedule preview.
    // The browser no longer computes the schedule itself: it sends the
    // workspace's unsaved state to the server, which runs the same
    // Telemetry_Scheduler the exports use, and renders the result.
    // ------------------------------------------------------------------
    const telemetryPreviewNonce = (typeof telemetryData !== 'undefined') ? telemetryData.previewNonce : '';
    let previewTimer = null;
    let previewController = null;
    let previewInflight = null;
    window.telemetryLastPreview = null;

    window.isRowLocked = function(row) {
        let el = row ? row.querySelector('.row-locked') : null;
        return !!(el && el.value === 'true');
    };

    // Reads every workspace list in DOM order. Shared by save and preview.
    window.collectWorkspaceLists = function() {
        let payload = { programs: [], broll: [], interstitials: [], fixed: [] };
        let lists = {
            programs: '#xmltv-programs-container .xmltv-row',
            broll: '#xmltv-broll-container .xmltv-row',
            interstitials: '#xmltv-interstitial-container .xmltv-row',
            fixed: '#xmltv-fixed-container .xmltv-row'
        };
        for (const [key, selector] of Object.entries(lists)) {
            document.querySelectorAll(selector).forEach(row => {
                let item = {};
                row.querySelectorAll('input, select').forEach(inp => {
                    let nameAttr = inp.getAttribute('name');
                    if (!nameAttr) return;
                    let startIdx = nameAttr.lastIndexOf('[');
                    let endIdx = nameAttr.lastIndexOf(']');
                    if (startIdx !== -1 && endIdx !== -1) {
                        let keyName = nameAttr.substring(startIdx + 1, endIdx);
                        item[keyName] = (inp.type === 'checkbox') ? (inp.checked ? inp.value : '') : inp.value;
                    }
                });
                payload[key].push(item);
            });
        }
        return payload;
    };

    window.collectWorkspaceSettings = function() {
        let val = (sel, dflt) => { let el = document.querySelector(sel); return el ? el.value : dflt; };
        return {
            start_date: val('input[name="xmltv_start_date"]', ''),
            start_time: val('#xmltv-anchor-time', '00:00:00'),
            block_duration_hours: val('#xmltv-block-duration', '4'),
            broll_enable: val('select[name="xmltv_broll_enable"]', 'no'),
            interstitials_enable: val('select[name="xmltv_interstitials_enable"]', 'no'),
            promo_interval: val('input[name="xmltv_promo_interval"]', '30'),
            commercial_interval: val('input[name="xmltv_commercial_interval"]', '15')
        };
    };

    // Keeps field names indexed in DOM order (used by the no-JS form fallback).
    function reindexRows(containerEl) {
        if (!containerEl) return;
        Array.from(containerEl.querySelectorAll('.xmltv-row')).forEach((row, index) => {
            row.querySelectorAll('input, select').forEach(inp => {
                let name = inp.getAttribute('name');
                if (name) {
                    let newName = name.replace(/\[\d+\]/, "[" + index + "]");
                    if (name !== newName) inp.setAttribute('name', newName);
                }
            });
        });
    }

    // Cheap, synchronous part + a debounced server round-trip.
    window.updateLiveCalculations = function() {
        reindexRows(document.getElementById('xmltv-programs-container'));
        const sDiv = document.getElementById('block-status');
        if (sDiv && !sDiv.classList.contains('is-updating')) sDiv.classList.add('is-updating');
        clearTimeout(previewTimer);
        previewTimer = setTimeout(() => { window.refreshSchedulePreview(); }, 250);
    };

    // Fetches a fresh preview now. Resolves to the preview data (or null on error).
    window.refreshSchedulePreview = function() {
        clearTimeout(previewTimer);
        if (previewController) previewController.abort();
        const controller = new AbortController();
        previewController = controller;

        const fd = new FormData();
        fd.append('action', 'telemetry_preview_schedule');
        fd.append('nonce', telemetryPreviewNonce);
        fd.append('payload', JSON.stringify(Object.assign(window.collectWorkspaceLists(), { settings: window.collectWorkspaceSettings() })));

        const p = fetch(telemetryAjaxUrl, { method: 'POST', body: fd, credentials: 'same-origin', signal: controller.signal })
            .then(r => r.json())
            .then(json => {
                if (!json || !json.success) throw new Error((json && json.data) || 'Preview failed');
                window.telemetryLastPreview = json.data;
                renderSchedulePreview(json.data);
                return json.data;
            })
            .catch(err => {
                // A newer request replaced this one: hand back its result instead.
                if (err && err.name === 'AbortError') return previewInflight !== p ? previewInflight : null;
                renderPreviewError(err);
                return null;
            })
            .finally(() => { if (previewController === controller) previewController = null; });
        previewInflight = p;
        return p;
    };

    function renderPreviewError(err) {
        const sDiv = document.getElementById('block-status');
        if (!sDiv) return;
        sDiv.classList.remove('is-updating');
        sDiv.dataset.status = 'error';
        sDiv.innerHTML = '<span class="dashicons dashicons-warning"></span> Schedule unavailable';
        sDiv.title = (err && err.message) ? err.message : 'The schedule preview request failed.';
    }

    // "09:00" when the seconds are zero, else "09:00:30".
    function shortClock(totalSecs) { const t = formatTimeStr(totalSecs); return t.endsWith(':00') ? t.slice(0, 5) : t; }
    // A row's start time shows seconds only when they aren't zero (a time input shows
    // them whenever its step is under a minute). A locked row gets them back on focus.
    function setRowTime(input, hms) {
        const v = String(hms || '').length === 5 ? hms + ':00' : String(hms || '00:00:00');
        const whole = v.endsWith(':00');
        const step = whole ? '60' : '1', val = whole ? v.slice(0, 5) : v;
        if (input.getAttribute('step') !== step) input.setAttribute('step', step);
        if (input.value !== val) input.value = val;
    }

    function makeTimeMark(clockTime) {
        let markEl = document.createElement('div');
        markEl.className = 'xmltv-time-mark-row';
        markEl.innerHTML = `<div class="tel-time-mark-label"><span class="dashicons dashicons-clock"></span> ${clockTime}</div><div class="tel-time-mark-line"></div>`;
        return markEl;
    }

    function renderSchedulePreview(data) {
        const cMain = document.getElementById('xmltv-programs-container');
        if (!cMain || !data) return;
        targetBlockSeconds = data.target_secs;

        cMain.querySelectorAll('.xmltv-gap-row, .xmltv-time-mark-row, .xmltv-break-row').forEach(el => el.remove());

        // Breaks the scheduler adds by itself (not rows in the list) are shown where they air,
        // so the times in the list add up.
        const autoBreaks = (data.events || []).filter(e => e.kind === 'interstitial' && (e.source_index === null || e.source_index === undefined));
        let nextBreak = 0;
        const breakRow = (e) => {
            const el = document.createElement('div');
            el.className = 'xmltv-break-row';
            el.title = 'An automatic break: the schedule adds it here by the Gaps and breaks settings. "Fill to the hour" puts it in the list as a row you can move or remove.';
            el.innerHTML = `<span class="dashicons dashicons-megaphone"></span><span class="tm-tc">${shortClock(data.anchor_secs + e.offset)}</span><strong>${escapeHtml(e.title)}</strong><span class="tm-tc">${formatDuration(e.duration)}</span><span class="tm-break-auto">Automatic</span>`;
            return el;
        };

        const rows = Array.from(cMain.querySelectorAll('.xmltv-row'));
        const info = data.rows || {};
        const anchor = data.anchor_secs;
        let nextMark = 1;
        const hour = 3600;

        rows.forEach((row, idx) => {
            const r = info[idx];
            const timeInput = row.querySelector('.row-time');
            const locked = window.isRowLocked(row);

            row.classList.toggle('has-overlap', !!(r && (r.truncated || r.cuts_previous)));
            row.classList.toggle('is-unscheduled', !r);
            if (!r) return;

            while (nextBreak < autoBreaks.length && autoBreaks[nextBreak].offset < r.start) {
                cMain.insertBefore(breakRow(autoBreaks[nextBreak]), row);
                nextBreak++;
            }

            while (r.start >= nextMark * hour && nextMark * hour <= data.target_secs) {
                cMain.insertBefore(makeTimeMark(format12HourTime(anchor + nextMark * hour)), row);
                nextMark++;
            }

            if (r.gap_before > 0) {
                let gapEl = document.createElement('div');
                gapEl.className = 'xmltv-gap-row';
                if (data.fill === 'broll') {
                    gapEl.innerHTML = `<span class="dashicons dashicons-format-video"></span> ${formatDuration(r.gap_before)} of B-roll before this locked item`;
                    gapEl.classList.add('is-filled');
                } else {
                    gapEl.innerHTML = `<span class="dashicons dashicons-warning"></span> ${formatDuration(r.gap_before)} off air before this locked item <button type="button" class="button button-small gap-pad-btn" data-gap="${r.gap_before}">Fill with B-roll</button>`;
                }
                cMain.insertBefore(gapEl, row);
            }

            if (timeInput && !locked) {
                let t = formatTimeStr(anchor + r.start);
                setRowTime(timeInput, t);
            } else if (timeInput && document.activeElement !== timeInput) {
                setRowTime(timeInput, timeInput.value);
            }
        });

        while (nextBreak < autoBreaks.length) { cMain.appendChild(breakRow(autoBreaks[nextBreak])); nextBreak++; }

        while (data.run_secs >= nextMark * hour && nextMark * hour <= data.target_secs) {
            cMain.appendChild(makeTimeMark(format12HourTime(anchor + nextMark * hour)));
            nextMark++;
        }

        const sDiv = document.getElementById('block-status');
        if (sDiv) {
            sDiv.classList.remove('is-updating');
            const run = data.run_secs, target = data.target_secs;
            let status, icon, text;
            if (run === target) { status = 'full'; icon = 'yes-alt'; text = `Block full (${formatDuration(target)})`; }
            else if (run < target) { status = 'under'; icon = 'clock'; text = `${formatDuration(target - run)} left to fill`; }
            else { status = 'over'; icon = 'warning'; text = `${formatDuration(run - target)} over the block`; }
            sDiv.dataset.status = status;
            sDiv.innerHTML = `<span class="dashicons dashicons-${icon}"></span> ${text}`;
            sDiv.title = run < target ? `The sequence runs ${formatDuration(run)} of the ${formatDuration(target)} block. Add programs, or turn on B-roll fill, to cover the rest.` : (run > target ? `The sequence runs ${formatDuration(run)}, longer than the ${formatDuration(target)} block. The last items are cut off when the block repeats.` : `The sequence fills the ${formatDuration(target)} block exactly.`);
            // Lets other parts of the screen (the suggestions block) follow the block as it fills.
            document.dispatchEvent(new CustomEvent('telemetry:block', { detail: { run: run, target: target } }));
        }

        const wDiv = document.getElementById('schedule-warnings');
        if (wDiv) {
            let w = data.warnings || [];
            wDiv.innerHTML = w.map(t => `<div class="schedule-warning"><span class="dashicons dashicons-flag"></span> ${escapeHtml(t)}</div>`).join('');
            wDiv.style.display = w.length ? 'block' : 'none';
        }

        if (window.telemetryRenderSeqTimeline) window.telemetryRenderSeqTimeline(data);
    }

    // Library items seen in search results, by id, so the "Add" buttons can insert them.
    window.telemetryLibraryCache = {};

    $(document).ready(function() {
        if (!$.fn.select2) return;
        // The library is searched on the server (25 per page) instead of being
        // embedded in the page, so large libraries don't slow the workspace down.
        $('.xmltv-searchable-select').select2({
            placeholder: "-- Search Asset Library --",
            allowClear: true,
            width: 'resolve',
            ajax: {
                url: telemetryAjaxUrl,
                type: 'POST',
                dataType: 'json',
                delay: 200,
                data: function(params) {
                    return { action: 'telemetry_library_search', nonce: (typeof telemetryData !== 'undefined') ? telemetryData.libraryNonce : '', q: params.term || '', page: params.page || 1 };
                },
                processResults: function(json) {
                    const data = (json && json.success && json.data) ? json.data : { results: [], more: false };
                    const results = data.results.map(function(r) {
                        window.telemetryLibraryCache[r.id] = r.item;
                        return { id: r.id, text: r.item.title + ' (' + formatDuration(parseInt(r.item.duration, 10) || 0) + ')' };
                    });
                    return { results: results, pagination: { more: !!data.more } };
                }
            }
        });
    });

    // Bring WordPress notices printed above the app into its work area.
    document.addEventListener('DOMContentLoaded', function() {
        const app = document.querySelector('.tm-app');
        const body = app && app.querySelector('.tm-app-body');
        if (!body) return;
        const notices = [];
        for (let el = app.previousElementSibling; el; el = el.previousElementSibling) {
            if (el.matches('.notice, .updated, .error')) notices.unshift(el);
        }
        notices.reverse().forEach(n => body.insertBefore(n, body.firstChild));
    });

    // ------------------------------------------------------------------
    // Shared by the Schedule screen and the Day editor: the boxes in the
    // right-hand column, and the preview player.
    // ------------------------------------------------------------------
    document.addEventListener('DOMContentLoaded', function() {
        // Boxes in the right-hand column open and close from their header. They start
        // collapsed on every visit (the server renders them that way), so nothing is
        // remembered between pages.
        const setPanel = (panel, collapsed) => {
            panel.classList.toggle('is-collapsed', collapsed);
            const btn = panel.querySelector('.xmltv-panel-toggle');
            if (btn) btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            const icon = btn && btn.querySelector('.dashicons');
            if (icon) icon.className = 'dashicons ' + (collapsed ? 'dashicons-arrow-down-alt2' : 'dashicons-arrow-up-alt2');
        };
        document.querySelectorAll('.xmltv-panel-header').forEach(header => {
            header.addEventListener('click', function(e) {
                if (e.target.closest('button, a, input, select') && !e.target.closest('.xmltv-panel-toggle')) return;
                const panel = this.closest('.xmltv-panel');
                if (panel) setPanel(panel, !panel.classList.contains('is-collapsed'));
            });
        });
        window.telemetrySetPanel = setPanel;

        // A submit button with data-confirm asks first, in the page. On "yes" the same
        // button submits its form, so the server sees exactly what a plain click sends.
        document.addEventListener('click', function(e) {
            const b = e.target.closest('button[data-confirm], input[data-confirm]');
            if (!b) return;
            if (b.dataset.confirmed === '1') { delete b.dataset.confirmed; return; }
            e.preventDefault();
            e.stopPropagation();
            tmConfirm(b.dataset.confirm, { ok: b.dataset.confirmOk || 'OK', danger: b.hasAttribute('data-danger') }).then(ok => {
                if (!ok) return;
                const form = b.form;
                if (form && form.requestSubmit) form.requestSubmit(b);          // submits as this button, with no second click
                else { b.dataset.confirmed = '1'; b.click(); }                  // older browsers: let the next click through once
            });
        }, true);

        // Library: the bulk-edit bar shows while assets are ticked (or after "Bulk edit").
        const bulk = document.getElementById('tm-lib-bulk-form');
        if (bulk) {
            const picks = () => Array.from(document.querySelectorAll('.tm-lib-pick'));
            const total = parseInt(bulk.dataset.total, 10) || 0;
            let forced = false, passed = false;
            const sync = () => {
                const n = picks().filter(c => c.checked).length;
                bulk.hidden = !(n || forced);
                document.getElementById('tm-bulk-count').textContent = n + ' selected';
                if (n) bulk.bulk_scope.value = 'selected';
            };
            document.addEventListener('change', e => { if (e.target.closest('.tm-lib-pick, #tm-lib-all')) setTimeout(sync, 0); });
            const openBtn = document.getElementById('tm-bulk-open'), closeBtn = document.getElementById('tm-bulk-close');
            if (openBtn) openBtn.addEventListener('click', () => { forced = true; if (!picks().some(c => c.checked)) bulk.bulk_scope.value = 'all'; sync(); bulk.bulk_what.focus(); });
            if (closeBtn) closeBtn.addEventListener('click', () => { forced = false; picks().forEach(c => { c.checked = false; }); const all = document.getElementById('tm-lib-all'); if (all) all.checked = false; sync(); });
            bulk.addEventListener('submit', e => {
                if (passed) { passed = false; return; }
                e.preventDefault();
                const what = bulk.bulk_what.value, all = bulk.bulk_scope.value === 'all';
                const n = all ? total : picks().filter(c => c.checked).length;
                if (!what) { tmAlert('Choose what to change.'); return; }
                if (!n) { tmAlert('Tick at least one asset first, or choose "all" in the first list.'); return; }
                tmConfirm((what === 'delete' ? 'Delete ' : 'Change ') + n + (n === 1 ? ' asset' : ' assets') + '? This can\'t be undone.', { ok: what === 'delete' ? 'Delete' : 'Apply', danger: what === 'delete' }).then(ok => {
                    if (!ok) return;
                    passed = true;
                    if (bulk.requestSubmit) bulk.requestSubmit(); else bulk.submit();
                });
            });
        }

        // --- M3U8 FULL TIMELINE PREVIEW PLAYER ---
        const testPlaylistBtn = document.getElementById('test-playlist-btn');
        const playLabel = () => '<span class="dashicons dashicons-controls-play"></span> ' + escapeHtml((testPlaylistBtn && testPlaylistBtn.dataset.label) || 'Play saved schedule');
        const videoEl = document.getElementById('telemetry-live-player');
        const metaDiv = document.getElementById('telemetry-live-meta');
        
        let playlistQueue = [];
        let currentQueueIndex = 0;
        let isTransitioning = false;
        let playlistTotalDuration = 0;
        let playlistElapsedDuration = 0;

        function highlightActiveRow(title, url) {
            document.querySelectorAll('.xmltv-row').forEach(row => {
                row.style.boxShadow = '';
                row.style.backgroundColor = '';
                row.style.borderColor = '';
                row.style.transform = '';
            });

            if (!title && !url) return; 

            let rows = document.querySelectorAll('.xmltv-row');
            let matchedRow = null;

            for (let i = 0; i < rows.length; i++) {
                let r = rows[i];
                let titleInput = r.querySelector('input[name$="[title]"]');
                let urlInput = r.querySelector('.row-url');
                let vodInput = r.querySelector('.row-vod');

                let rTitle = titleInput ? titleInput.value.trim() : '';
                let rUrl = (urlInput && urlInput.value.trim() !== '') ? urlInput.value.trim() : ((vodInput && vodInput.value.trim() !== '') ? vodInput.value.trim() : '');
                let cleanUrl = (url || '').trim();
                
                if ((rUrl && rUrl === cleanUrl) || (rTitle && title.includes(rTitle))) {
                    matchedRow = r;
                    if (rTitle === title && rUrl === cleanUrl) break;
                }
            }

            if (matchedRow) {
                let panel = matchedRow.closest('.xmltv-panel');
                if (panel && panel.classList.contains('tm-tabpanel') && window.telemetryShowPanel) window.telemetryShowPanel(panel.id);

                matchedRow.style.transition = 'var(--tel-transition)';
                matchedRow.style.boxShadow = '0 0 0 4px var(--tel-primary) inset';
                matchedRow.style.backgroundColor = 'var(--tel-bg)';
                matchedRow.style.borderColor = 'var(--tel-primary)';
            }
        }

        function advanceQueue() {
            if (isTransitioning) return;
            isTransitioning = true;
            currentQueueIndex++;
            setTimeout(() => {
                isTransitioning = false;
                playQueueItem(currentQueueIndex);
            }, 250);
        }

        function playQueueItem(index) {
            if (index >= playlistQueue.length) {
                if (testPlaylistBtn) { testPlaylistBtn.innerHTML = playLabel(); }
                if (metaDiv) metaDiv.style.display = 'none';
                highlightActiveRow(null, null); 
                tmAlert("The preview has played to the end.");
                return;
            }

            let item = playlistQueue[index];
            let url = item.url;
            let title = item.title || 'Untitled Asset';
            let duration = item.duration || 0;

            if (!url) { advanceQueue(); return; }

            highlightActiveRow(title, url);

            playlistElapsedDuration = 0;
            for (let i = 0; i < index; i++) {
                playlistElapsedDuration += playlistQueue[i].duration;
            }

            if (metaDiv) {
                metaDiv.style.display = 'block';
                metaDiv.innerHTML = `
                    <div style="font-size: 11px; font-weight: 700; color: var(--tel-text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px;">Now Playing (Item ${index + 1} of ${playlistQueue.length})</div>
                    <div style="font-size: 14px; font-weight: 700; color: var(--tel-text-main); margin-bottom: 6px; line-height: 1.3; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="${escapeHtml(title)}">${escapeHtml(title)}</div>
                    <div style="display: flex; justify-content: space-between; align-items: center; border-top: 1px solid var(--tel-border); padding-top: 8px; margin-top: 8px;">
                        <div class="tm-live-num" style="font-size: 11px; font-weight: 600; color: var(--tel-primary);">Item ${window.formatDuration(duration)}</div>
                        <div class="tm-live-num" style="font-size: 11px; font-weight: 700; color: var(--tel-danger);" id="telemetry-live-countdown">Remaining ${window.formatDuration(playlistTotalDuration - playlistElapsedDuration)}</div>
                    </div>
                `;
            }

            if (window.telemetryInlineHls) {
                window.telemetryInlineHls.destroy();
                window.telemetryInlineHls = null;
            }

            if (url.toLowerCase().includes('.m3u8')) {
                if (typeof Hls !== 'undefined' && Hls.isSupported()) {
                    const hls = new Hls({ debug: false });
                    window.telemetryInlineHls = hls;
                    hls.loadSource(url);
                    hls.attachMedia(videoEl);
                    hls.on(Hls.Events.MANIFEST_PARSED, function() { videoEl.play().catch(err => { advanceQueue(); }); });
                    hls.on(Hls.Events.ERROR, function(event, data) { if (data.fatal) { advanceQueue(); } });
                } else if (videoEl.canPlayType('application/vnd.apple.mpegurl')) {
                    videoEl.src = url;
                    videoEl.play().catch(err => { advanceQueue(); });
                } else {
                    advanceQueue();   // this browser can't play HLS: skip it instead of stopping here
                }
            } else {
                videoEl.src = url;
                videoEl.play().catch(err => { advanceQueue(); });
            }
        }

        if (videoEl) {
            videoEl.onended = function() { advanceQueue(); };
            videoEl.onerror = function() { advanceQueue(); };
            
            videoEl.addEventListener('timeupdate', function() {
                const countdownEl = document.getElementById('telemetry-live-countdown');
                if (countdownEl && playlistTotalDuration > 0) {
                    let currentVideoTime = videoEl.currentTime || 0;
                    let totalPlayed = playlistElapsedDuration + currentVideoTime;
                    let remaining = Math.max(0, playlistTotalDuration - totalPlayed);
                    countdownEl.innerHTML = 'Remaining ' + window.formatDuration(Math.floor(remaining));
                }
            });
        }

        if (testPlaylistBtn) {
            testPlaylistBtn.addEventListener('click', function(e) {
                e.preventDefault();
                let m3u8FileUrl = this.getAttribute('data-m3u8-file');
                if (!m3u8FileUrl) { tmAlert("Playlist URL missing. Save the channel first."); return; }

                this.innerHTML = '<span class="dashicons dashicons-update dashicons-update-spin" style="margin: 0; line-height: 1;"></span> Loading playlist...';

                fetch(m3u8FileUrl + (m3u8FileUrl.indexOf('?') === -1 ? '?' : '&') + 't=' + Date.now(), { credentials: 'same-origin' })
                    .then(response => { if (!response.ok) throw new Error('HTTP ' + response.status); return response.text(); })
                    .then(text => {
                        let lines = text.split('\n');
                        playlistQueue = [];
                        playlistTotalDuration = 0;
                        let currentTitle = 'Untitled Asset';
                        let currentDur = 0;

                        for (let i = 0; i < lines.length; i++) {
                            let line = lines[i].trim();
                            if (line.startsWith('#EXTINF:')) {
                                let commaIdx = line.indexOf(',');
                                if (commaIdx !== -1) {
                                    let durStr = line.substring(8, commaIdx);
                                    currentDur = Math.round(parseFloat(durStr) || 0);
                                    currentTitle = line.substring(commaIdx + 1);
                                }
                            } else if (line && !line.startsWith('#')) {
                                playlistQueue.push({ url: line, title: currentTitle, duration: currentDur });
                                playlistTotalDuration += currentDur;
                            }
                        }

                        if (playlistQueue.length === 0) {
                            tmAlert("The playlist file is empty or contains no valid URLs.");
                            testPlaylistBtn.innerHTML = playLabel();
                            return;
                        }

                        this.innerHTML = '<span class="dashicons dashicons-controls-update dashicons-update-spin" style="margin: 0; line-height: 1;"></span> Playing playlist...';
                        currentQueueIndex = 0;
                        isTransitioning = false;
                        playQueueItem(0);
                    })
                    .catch(err => {
                        console.error("Failed to read M3U8 file:", err);
                        tmAlert("The saved schedule couldn't be loaded. Save changes, reload the page and try again.");
                        testPlaylistBtn.innerHTML = playLabel();
                    });
            });
        }

    });

    document.addEventListener('DOMContentLoaded', function() {
        window.resetPreflightDots();

        const cMain = document.getElementById('xmltv-programs-container');
        const cBroll = document.getElementById('xmltv-broll-container');
        const cInterstitial = document.getElementById('xmltv-interstitial-container');
        const cFixed = document.getElementById('xmltv-fixed-container');
        const anchorSelect = document.getElementById('xmltv-anchor-time');
        if (!cMain || !anchorSelect) return;

        let getStore = (key) => { try { return localStorage.getItem(key); } catch(e) { return null; } };
        let setStore = (key, val) => { try { localStorage.setItem(key, val); } catch(e) {} };

        // ---- List tabs (Sequence / Breaks / B-roll / Fixed events) ----
        const tabs = Array.from(document.querySelectorAll('.tm-tab[data-panel]'));
        window.telemetryShowPanel = function(panelId) {
            const panel = document.getElementById(panelId);
            if (!panel) return null;
            if (panel.classList.contains('tm-tabpanel')) {
                tabs.forEach(t => {
                    const on = t.dataset.panel === panelId;
                    t.setAttribute('aria-selected', on ? 'true' : 'false');
                    t.tabIndex = on ? 0 : -1;
                    const p = document.getElementById(t.dataset.panel);
                    if (p) p.hidden = !on;
                });
                setStore('tm_active_tab', panelId);
            } else if (panel.classList.contains('is-collapsed')) {
                const head = panel.querySelector('.xmltv-panel-header');
                if (head) head.click(); else panel.classList.remove('is-collapsed');
            }
            return panel;
        };
        tabs.forEach((t, i) => {
            t.addEventListener('click', () => window.telemetryShowPanel(t.dataset.panel));
            t.addEventListener('keydown', (e) => {
                if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
                const next = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
                window.telemetryShowPanel(next.dataset.panel); next.focus();
            });
        });
        const savedTab = getStore('tm_active_tab');
        if (savedTab && document.getElementById(savedTab)) window.telemetryShowPanel(savedTab);

        let clickedSubmitter = null;
        document.querySelectorAll('input[type="submit"], button[type="submit"]').forEach(btn => {
            btn.addEventListener('click', function() { clickedSubmitter = this; });
        });

        const settingsForm = document.getElementById('xmltv-settings-form');
        if (settingsForm) {
            settingsForm.addEventListener('submit', function(e) {
                let submitter = e.submitter || clickedSubmitter;
                if (!submitter || !submitter.name) return;

                if (submitter.name === 'xmltv_save_preset') {
                    const nameEl = document.getElementById('xmltv_preset_name_input');
                    if (nameEl && nameEl.value.trim() === '') {
                        // Submitting would reload the page and drop every unsaved edit, for nothing.
                        e.preventDefault();
                        window.telemetryShowPanel('xmltv-panel-presets');
                        nameEl.focus();
                        window.tmToast('Give the preset a name first.');
                        return;
                    }
                }

                if (submitter.name !== 'xmltv_save_settings' && submitter.name !== 'xmltv_save_preset') {
                    // Loading or deleting a preset, new links, deleting the channel: the rows aren't
                    // used, so don't send them. Their fields come before these buttons in the form,
                    // and with a long schedule they used up PHP's max_input_vars (1000 by default),
                    // so the button's own field never arrived and nothing happened.
                    this.querySelectorAll('.xmltv-row input, .xmltv-row select').forEach(inp => { inp.removeAttribute('name'); });
                    return;
                }

                {
                    e.preventDefault();
                    if (submitter.tagName === 'INPUT') submitter.value = "Saving…"; else submitter.textContent = "Saving…";
                    submitter.disabled = true;

                    let payload = window.collectWorkspaceLists();

                    let hidden = document.createElement('input');
                    hidden.type = 'hidden'; hidden.name = 'telemetry_json_payload'; hidden.value = JSON.stringify(payload);
                    this.appendChild(hidden);

                    let subHidden = document.createElement('input');
                    subHidden.type = 'hidden'; subHidden.name = submitter.name; subHidden.value = submitter.value || '1';
                    this.appendChild(subHidden);

                    this.querySelectorAll('.xmltv-row input, .xmltv-row select').forEach(inp => { inp.removeAttribute('name'); });
                    this.submit();
                }
            });
        }

        // ------------------------------------------------------------------
        // Sequence tab: Timeline view. Draws the first block to scale from the same
        // server preview the list uses (window.telemetryLastPreview), with the day
        // editor's look: items by category, automatic breaks, B-roll fill, off-air
        // gaps, and guides at :15, :30 and :45. The list stays the place to edit;
        // clicking an item here opens its row there.
        // ------------------------------------------------------------------
        const seq = {
            panel: document.getElementById('xmltv-panel-main'), box: document.getElementById('tm-seq-timeline'),
            scroll: document.getElementById('tm-seq-scroll'), canvas: document.getElementById('tm-seq-canvas'),
            gutter: document.getElementById('tm-seq-gutter'), track: document.getElementById('tm-seq-track'),
            zoom: document.getElementById('tm-seq-zoom'), note: document.getElementById('tm-seq-note'),
        };
        if (seq.panel && seq.box && seq.track) {
            const CAT_LABELS = { feature: 'Feature', live: 'Live', promo: 'Promo', commercial: 'Ad', broll: 'B-roll' };
            let seqView = getStore('tm_seq_view') === 'timeline' ? 'timeline' : 'list';
            let seqZoom = [1.5, 3, 6, 12].includes(+getStore('tm_seq_zoom')) ? +getStore('tm_seq_zoom') : 3;   // px per minute
            const py = (secs) => Math.round(secs * seqZoom / 60 * 100) / 100;
            const span = (s) => {
                s = Math.max(0, Math.round(s));
                const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), sec = s % 60;
                if (h) return h + 'h ' + String(m).padStart(2, '0') + 'm';
                if (m) return m + 'm' + (sec ? ' ' + String(sec).padStart(2, '0') + 's' : '');
                return sec + 's';
            };
            const clockSecs = (secs) => { const t = ((secs % 86400) + 86400) % 86400; return format12HourTime(t).replace(/ (AM|PM)$/, (t % 60 ? ':' + String(t % 60).padStart(2, '0') : '') + ' $1'); };

            window.telemetryRenderSeqTimeline = function(data) {
                if (seqView !== 'timeline' || !data) return;
                const anchor = data.anchor_secs, target = data.target_secs;
                const rows = Array.from(cMain.querySelectorAll('.xmltv-row'));
                const events = (data.events || []).filter(e => e.duration > 0);
                const lastEnd = events.length ? events[events.length - 1].offset + events[events.length - 1].duration : 0;
                const total = Math.max(target, lastEnd);

                // Back-to-back automatic B-roll reads as one stretch of fill.
                const blocks = [];
                events.forEach(e => {
                    const own = e.source_index !== null && e.source_index !== undefined;
                    const last = blocks[blocks.length - 1];
                    if (e.kind === 'broll' && !own && last && last.group && last.end === e.offset) { last.end = e.offset + e.duration; last.clips++; return; }
                    blocks.push(e.kind === 'broll' && !own ? { group: true, start: e.offset, end: e.offset + e.duration, clips: 1 } : { e, own, start: e.offset, end: e.offset + e.duration });
                });

                let html = '';
                blocks.forEach(b => {
                    const h = py(b.end - b.start), top = py(b.start);
                    const size = h < 16 ? ' is-tiny' : (h < 42 ? ' is-short' : '');
                    const when = clockSecs(anchor + b.start);
                    if (b.group) {
                        html += `<div class="tm-dblk is-fill is-group is-auto${size}" data-cat="broll" style="top:${top}px;height:${Math.max(3, h)}px" title="${escapeHtml('B-roll fill, ' + when + ' to ' + clockSecs(anchor + b.end) + ', ' + b.clips + (b.clips === 1 ? ' clip' : ' clips'))}"><span class="tm-dblk-time">${escapeHtml(when)}</span><span class="tm-dblk-title">B-roll fill</span><span class="tm-dblk-meta">${escapeHtml(span(b.end - b.start) + ' · ' + b.clips + (b.clips === 1 ? ' clip' : ' clips'))}</span></div>`;
                        return;
                    }
                    const e = b.e;
                    if (e.kind === 'gap') {
                        html += `<div class="tm-dgap" style="top:${top}px;height:${h}px" title="${escapeHtml('Off air, ' + when + ' to ' + clockSecs(anchor + b.end))}">${h >= 18 ? '<span>Off air · ' + escapeHtml(span(b.end - b.start)) + '</span>' : ''}</div>`;
                        return;
                    }
                    const row = b.own ? rows[e.source_index] : null;
                    let cat = String(e.category || (row ? row.dataset.category : '') || '').toLowerCase();
                    if (e.kind === 'broll') cat = 'broll';
                    if (!CAT_LABELS[cat]) cat = e.kind === 'interstitial' ? 'promo' : 'feature';
                    const locked = row ? window.isRowLocked(row) : false;
                    const meta = span(e.duration) + ' · ' + CAT_LABELS[cat] + (locked ? ' · locked' : '') + (e.truncated ? ' · cut short' : '') + (b.own ? '' : ' · automatic break');
                    const label = when + ', ' + e.title + ', ' + meta.replace(/ · /g, ', ');
                    html += `<div class="tm-dblk${size}${b.own ? '' : ' is-fill is-auto'}${e.truncated ? ' is-cut' : ''}${locked ? ' is-locked' : ''}" role="listitem" data-cat="${cat}" ${b.own ? 'tabindex="0" data-seq-row="' + e.source_index + '"' : ''} style="top:${top}px;height:${Math.max(3, h)}px" aria-label="${escapeHtml(label)}" title="${escapeHtml(when + ' to ' + clockSecs(anchor + b.end) + '\n' + e.title + '\n' + meta + (b.own ? '\nClick to edit in the list' : ''))}"><span class="tm-dblk-time">${escapeHtml(when)}</span><span class="tm-dblk-title">${escapeHtml(e.title)}</span><span class="tm-dblk-meta">${escapeHtml(meta)}</span></div>`;
                });
                // Where the block ends and the sequence starts again.
                const over = lastEnd - target;
                html += `<div class="tm-dresume" style="top:${py(target)}px"><span>${escapeHtml(over > 0 ? 'The block ends at ' + clockSecs(anchor + target) + '. The sequence runs ' + span(over) + ' longer, so the next block starts late.' : 'The block ends at ' + clockSecs(anchor + target) + ', then the sequence plays again from the top.')}</span></div>`;
                seq.track.innerHTML = html;

                // Hour lines and labels, and the :15 / :30 / :45 guides (drawn over the items).
                let grid = '', marks = `<div class="tm-dmark">${escapeHtml(anchor % 3600 === 0 ? format12HourTime(anchor).replace(':00', '') : clockSecs(anchor))}</div>`, ticks = '';
                for (let t = (900 - anchor % 900) % 900; t <= total; t += 900) {
                    const m = (((anchor + t) % 3600) + 3600) % 3600;
                    const clear = py(t) >= 16;   // room below the label at the top
                    if (m === 0) {
                        grid += `<div class="tm-dline" style="top:${py(t)}px"></div>`;
                        ticks += `<div class="tm-dtick is-hour" style="top:${py(t)}px"></div>`;
                        if (t > 0 && clear) marks += `<div class="tm-dmark" style="top:${py(t)}px">${escapeHtml(format12HourTime(anchor + t).replace(':00', ''))}</div>`;
                    } else {
                        const half = m === 1800;
                        ticks += `<div class="tm-dtick ${half ? 'is-half' : 'is-quarter'}" style="top:${py(t)}px"></div>`;
                        if ((half || seqZoom >= 3) && t > 0 && clear) marks += `<div class="tm-dmark is-minor${half ? ' is-half' : ''}" style="top:${py(t)}px">:${String(m / 60).padStart(2, '0')}</div>`;
                    }
                }
                seq.gutter.innerHTML = marks;
                seq.canvas.querySelectorAll('.tm-dgrid, .tm-dticks').forEach(n => n.remove());
                seq.canvas.insertAdjacentHTML('afterbegin', `<div class="tm-dgrid" aria-hidden="true">${grid}</div>`);
                seq.canvas.insertAdjacentHTML('beforeend', `<div class="tm-dticks" aria-hidden="true">${ticks}</div>`);
                seq.canvas.style.height = (py(total) + 34) + 'px';   // room for the end-of-block note
            };

            const setSeqView = function(view) {
                seqView = view === 'timeline' ? 'timeline' : 'list';
                setStore('tm_seq_view', seqView);
                const on = seqView === 'timeline';
                seq.panel.classList.toggle('is-timeline', on);
                seq.box.hidden = !on;
                if (seq.zoom) seq.zoom.hidden = !on;
                if (seq.note) seq.note.hidden = !on;
                document.querySelectorAll('[data-seq-view]').forEach(b => b.setAttribute('aria-pressed', b.dataset.seqView === seqView ? 'true' : 'false'));
                if (on) { if (window.telemetryLastPreview) window.telemetryRenderSeqTimeline(window.telemetryLastPreview); else window.updateLiveCalculations(); }
            };
            window.telemetrySetSeqView = setSeqView;
            document.querySelectorAll('[data-seq-view]').forEach(b => b.addEventListener('click', () => setSeqView(b.dataset.seqView)));
            document.querySelectorAll('[data-seq-zoom]').forEach(b => {
                b.setAttribute('aria-pressed', +b.dataset.seqZoom === seqZoom ? 'true' : 'false');
                b.addEventListener('click', () => {
                    const mid = (seq.scroll.scrollTop + seq.scroll.clientHeight / 2) / (seqZoom / 60);
                    seqZoom = +b.dataset.seqZoom;
                    setStore('tm_seq_zoom', String(seqZoom));
                    document.querySelectorAll('[data-seq-zoom]').forEach(x => x.setAttribute('aria-pressed', x === b ? 'true' : 'false'));
                    window.telemetryRenderSeqTimeline(window.telemetryLastPreview);
                    seq.scroll.scrollTop = Math.max(0, mid * seqZoom / 60 - seq.scroll.clientHeight / 2);
                });
            });
            // An item on the timeline opens its row in the list.
            const openSeqRow = function(blk) {
                const row = cMain.querySelectorAll('.xmltv-row')[+blk.dataset.seqRow];
                if (!row) return;
                setSeqView('list');
                row.scrollIntoView({ block: 'center' });
                window.flashRow(row);
                const t = row.querySelector('.row-title');
                if (t) t.focus({ preventScroll: true });
            };
            seq.track.addEventListener('click', e => { const b = e.target.closest('[data-seq-row]'); if (b) openSeqRow(b); });
            seq.track.addEventListener('keydown', e => { const b = e.target.closest('[data-seq-row]'); if (b && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); openSeqRow(b); } });
            setSeqView(seqView);
        }

        // A field the browser rejects (an empty title, a number out of range) can sit in a
        // tab that isn't showing, a collapsed panel or a collapsed row. The browser can't
        // focus it there, so Save did nothing at all. Bring the field into view first.
        if (settingsForm) {
            settingsForm.addEventListener('invalid', function(e) {
                const f = e.target;
                if (!f || !f.closest) return;
                const tab = f.closest('.tm-tabpanel');
                if (tab && tab.hidden) window.telemetryShowPanel(tab.id);
                if (f.closest('#xmltv-programs-container') && window.telemetrySetSeqView) window.telemetrySetSeqView('list');   // rows are hidden in the Timeline view
                const box = f.closest('.xmltv-panel.is-collapsed');
                if (box && box.id) window.telemetryShowPanel(box.id);
                const row = f.closest('.xmltv-row.is-collapsed');
                if (row && f.closest('.row-expanded')) {
                    row.classList.remove('is-collapsed');
                    const t = row.querySelector('.col-toggle');
                    if (t) t.setAttribute('aria-expanded', 'true');
                }
            }, true);
        }

        anchorSelect.addEventListener('change', window.updateLiveCalculations);
        const blockDurationEl = document.getElementById('xmltv-block-duration');
        if (blockDurationEl) {
            blockDurationEl.addEventListener('input', e => { 
                targetBlockSeconds = Math.max(1, Math.floor((parseFloat(e.target.value) || 0) * 3600)); 
                window.updateLiveCalculations(); 
            });
        }

        const interstitialsEnableEl = document.querySelector('select[name="xmltv_interstitials_enable"]');
        const promoIntervalEl = document.querySelector('input[name="xmltv_promo_interval"]');
        const commercialIntervalEl = document.querySelector('input[name="xmltv_commercial_interval"]');

        if (interstitialsEnableEl) interstitialsEnableEl.addEventListener('change', window.updateLiveCalculations);
        const brollEnableEl = document.querySelector('select[name="xmltv_broll_enable"]');
        const startDateEl = document.querySelector('input[name="xmltv_start_date"]');
        if (brollEnableEl) brollEnableEl.addEventListener('change', window.updateLiveCalculations);
        if (startDateEl) startDateEl.addEventListener('change', window.updateLiveCalculations);
        if (promoIntervalEl) promoIntervalEl.addEventListener('input', window.updateLiveCalculations);
        if (commercialIntervalEl) commercialIntervalEl.addEventListener('input', window.updateLiveCalculations);

        $(document).on('input change', '#xmltv-programs-container input, #xmltv-programs-container select, #xmltv-interstitial-container input, #xmltv-interstitial-container select, #xmltv-broll-container input, #xmltv-broll-container select', function() {
            window.resetPreflightDots();
            window.updateLiveCalculations();
        });

        let draggedRow = null;
        function setupDragAndDrop(row) {
            if (row.classList.contains('no-drag')) return;
            row.addEventListener('dragstart', function(e) { draggedRow = this; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', 'dragged'); setTimeout(() => this.classList.add('dragging'), 0); });
            row.addEventListener('dragover', function(e) { if (!draggedRow) return; e.preventDefault(); if (draggedRow.dataset.type !== this.dataset.type) return false; e.dataTransfer.dropEffect = 'move'; this.style.boxShadow = (e.clientY - (this.getBoundingClientRect().y + (this.getBoundingClientRect().height / 2)) > 0) ? '0 2px 0 0 var(--tel-primary)' : '0 -2px 0 0 var(--tel-primary)'; return false; });
            row.addEventListener('dragleave', function() { this.style.boxShadow = ''; });
            row.addEventListener('drop', function(e) { if (!draggedRow) return; e.preventDefault(); e.stopPropagation(); this.style.boxShadow = ''; if (draggedRow !== this && draggedRow.dataset.type === this.dataset.type) { if (e.clientY - (this.getBoundingClientRect().y + (this.getBoundingClientRect().height / 2)) > 0) this.after(draggedRow); else this.before(draggedRow); } return false; });
            row.addEventListener('dragend', function() { 
                draggedRow = null;
                this.classList.remove('dragging'); 
                document.querySelectorAll('.xmltv-row').forEach(r => r.style.boxShadow = ''); 
                window.resetPreflightDots();
                if (this.dataset.type === 'main') {
                    window.updateLiveCalculations(); 
                } else { 
                    window.updateSimpleCalculations(this.parentElement); 
                    window.updateLiveCalculations(); 
                } 
            });
        }
        document.querySelectorAll('.xmltv-row').forEach(setupDragAndDrop);

        document.addEventListener('change', function(e) {
            if (e.target.classList.contains('row-category')) { 
                let row = e.target.closest('.xmltv-row'); 
                if (row) {
                    row.dataset.category = e.target.value;
                    window.updateLiveCalculations();
                } 
            }
        });

        // A locked start time can be typed to the second: show the seconds while it has focus.
        document.addEventListener('focusin', function(e) {
            if (e.target && e.target.classList && e.target.classList.contains('row-time') && !e.target.readOnly) {
                const v = e.target.value;
                e.target.setAttribute('step', '1');
                e.target.value = v.length === 5 ? v + ':00' : v;
            }
        });
        document.addEventListener('focusout', function(e) {
            if (e.target && e.target.classList && e.target.classList.contains('row-time')) setRowTime(e.target, e.target.value);
        });
        document.addEventListener('focusout', function(e) {
            if (e.target && e.target.classList.contains('row-duration')) {
                let formatted = window.formatDuration(window.parseDuration(e.target.value));
                if (e.target.value !== formatted) e.target.value = formatted;
                window.updateLiveCalculations(); 
            }
        });

        // ------------------------------------------------------------------
        // Rows: created from the <template> the server renders for each list,
        // so new rows always match saved ones.
        // ------------------------------------------------------------------
        const containers = { main: cMain, broll: cBroll, interstitial: cInterstitial, fixed: cFixed };
        const fieldEl = (row, key) => row.querySelector(`[name$="[${key}]"]`);

        // Reads a row into a plain item (duration in seconds).
        window.readRow = function(row) {
            const val = (key) => { const el = fieldEl(row, key); return el ? (el.type === 'checkbox' ? (el.checked ? '1' : '') : el.value) : ''; };
            return {
                title: val('title'), duration: parseDuration(val('duration')), desc: val('desc'), url: val('url'),
                url_status: val('url_status'), vod_source: val('vod_source'), category: val('category') || row.dataset.category,
                sub_title: val('sub_title'), episode_num: val('episode_num'), icon_url: val('icon_url'), rating: val('rating'),
                date: val('date'), is_new: val('is_new'), is_live: val('is_live'), time: val('time'),
                locked: window.isRowLocked(row)
            };
        };

        // createRow(listType, item, { insertBefore, skipUpdate })
        window.createRow = function(listType, item = {}, opts = {}) {
            const tpl = document.getElementById('tm-row-template-' + listType);
            const container = containers[listType];
            if (!tpl || !container) return null;
            const uid = Date.now().toString(36) + Math.floor(Math.random() * 1e6).toString(36);
            const row = tpl.content.firstElementChild.cloneNode(true);
            row.querySelectorAll('[name]').forEach(el => el.setAttribute('name', el.getAttribute('name').replace('[__i__]', '[' + uid + ']')));

            const set = (key, v) => {
                const el = fieldEl(row, key);
                if (!el || v === undefined || v === null) return;
                if (el.type === 'checkbox') { el.checked = (v === '1' || v === true || v === 1); return; }
                // A category, rating or year that isn't one of the listed options (library and
                // CSV categories are free text) gets its own option; otherwise the select went
                // blank and the row was saved as "feature".
                if (el.tagName === 'SELECT' && String(v) !== '' && !Array.from(el.options).some(o => o.value === String(v))) {
                    const o = document.createElement('option');
                    o.value = String(v);
                    o.textContent = String(v).charAt(0).toUpperCase() + String(v).slice(1);
                    el.appendChild(o);
                }
                el.value = v;
            };
            ['title', 'desc', 'url', 'url_status', 'vod_source', 'sub_title', 'episode_num', 'icon_url', 'rating', 'date', 'is_new', 'is_live'].forEach(k => set(k, item[k]));
            set('duration', formatDuration(parseInt(item.duration, 10) || 0));
            const cat = item.category || row.dataset.category;
            set('category', cat);
            row.dataset.category = cat;
            if (item.time) set('time', item.time.length === 5 ? item.time + ':00' : item.time);
            if (listType === 'main') setRowLocked(row, !!item.locked);
            const prv = row.querySelector('.preview-asset-btn');
            if (prv) prv.dataset.url = item.url || item.vod_source || '';
            const verify = row.querySelector('.verify-url-btn');
            if (verify && item.url_status === 'verified') verify.classList.add('status-verified');

            if (opts.insertBefore) container.insertBefore(row, opts.insertBefore); else container.appendChild(row);
            setupDragAndDrop(row);
            window.updateSimpleCalculations(container);
            updateCounts();
            if (!opts.skipUpdate) window.updateLiveCalculations();
            return row;
        };

        function setRowLocked(row, locked) {
            const hidden = row.querySelector('.row-locked');
            const timeInput = row.querySelector('.row-time');
            const btn = row.querySelector('.lock-time-btn');
            if (!hidden) return;
            hidden.value = locked ? 'true' : 'false';
            row.classList.toggle('is-locked', locked);
            if (btn) {
                btn.classList.toggle('is-locked', locked);
                btn.setAttribute('aria-pressed', locked ? 'true' : 'false');
                btn.title = locked ? 'Unlock (play in sequence)' : 'Lock to this time';
                const icon = btn.querySelector('.dashicons');
                if (icon) icon.className = 'dashicons ' + (locked ? 'dashicons-lock' : 'dashicons-unlock');
            }
            if (timeInput) {
                if (locked) timeInput.removeAttribute('readonly'); else timeInput.setAttribute('readonly', '');
                timeInput.title = locked ? 'Locked: airs at this time' : 'Calculated start time. Click the lock to pin it.';
            }
        }

        function updateCounts() {
            document.querySelectorAll('[data-count-for]').forEach(el => {
                const c = document.getElementById(el.dataset.countFor);
                if (c) el.textContent = String(c.querySelectorAll('.xmltv-row').length);
            });
        }

        const libraryItem = (selectId) => {
            const val = jQuery('#' + selectId).val();
            return val ? (window.telemetryLibraryCache[val] || null) : null;
        };
        const clearSelect = (selectId) => jQuery('#' + selectId).val(null).trigger('change');

        const bindInsertBtn = (btnId, selectId, type, defaultTime = "") => {
            const btn = document.getElementById(btnId);
            if (!btn) return;
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                const item = libraryItem(selectId);
                if (!item) { jQuery('#' + selectId).select2 && jQuery('#' + selectId).select2('open'); return; }
                const row = window.createRow(type, Object.assign({}, item, { time: defaultTime || item.time || '', locked: false, category: item.category || (type === 'interstitial' ? 'promo' : (type === 'broll' ? 'broll' : 'feature')) }));
                window.flashRow(row);
                clearSelect(selectId);
                window.resetPreflightDots();
            });
        };

        bindInsertBtn('add-history-btn', 'xmltv-history-select', 'main');
        bindInsertBtn('add-broll-history-btn', 'xmltv-broll-history-select', 'broll');
        bindInsertBtn('add-interstitial-history-btn', 'xmltv-interstitial-history-select', 'interstitial');
        bindInsertBtn('add-fixed-history-btn', 'xmltv-fixed-history-select', 'fixed', '12:00:00');

        const fixedToPlayoutBtn = document.getElementById('add-fixed-to-playout-btn');
        if (fixedToPlayoutBtn) {
            fixedToPlayoutBtn.addEventListener('click', function(e) {
                e.preventDefault();
                const item = libraryItem('xmltv-fixed-history-select');
                if (!item) { jQuery('#xmltv-fixed-history-select').select2 && jQuery('#xmltv-fixed-history-select').select2('open'); return; }
                window.flashRow(window.createRow('main', Object.assign({}, item, { time: '12:00:00', locked: true })));
                clearSelect('xmltv-fixed-history-select');
                window.resetPreflightDots();
            });
        }

        const clearMainBtn = document.getElementById('clear-program-btn');
        if (clearMainBtn) {
            clearMainBtn.addEventListener('click', function(e) {
                e.preventDefault();
                tmConfirm('Remove every item from the sequence? Nothing is saved until you press Save changes.', { ok: 'Clear sequence', danger: true }).then(ok => {
                    if (ok) { cMain.innerHTML = ''; updateCounts(); window.updateLiveCalculations(); }
                });
            });
        }

        // Adds B-roll rows (unlocked, in rotation) totalling `seconds`.
        // Adds B-roll rows (unlocked, in rotation) totalling `seconds`. Returns the new rows.
        function padWithBroll(seconds, insertBefore) {
            const brollRows = Array.from(cBroll.querySelectorAll('.xmltv-row'));
            const added = [];
            let i = 0;
            while (seconds > 0 && i < 150) {
                const src = window.readRow(brollRows[i % brollRows.length]);
                const len = Math.min(seconds, Math.max(1, src.duration || 60));
                // Category "broll" marks it as filler: the scheduler never puts a break inside or before it.
                const row = window.createRow('main', Object.assign(src, { duration: len, time: '', locked: false, category: 'broll' }), { insertBefore: insertBefore, skipUpdate: true });
                if (row) { row.dataset.autofill = '1'; added.push(row); }
                seconds -= len; i++;
            }
            return added;
        }

        // Shortens the given filler rows by `seconds` in total, from the last one back.
        function trimFill(rows, seconds) {
            for (let k = rows.length - 1; k >= 0 && seconds > 0; k--) {
                const el = rows[k].querySelector('.row-duration');
                const len = parseDuration(el.value);
                if (len > seconds) { el.value = formatDuration(len - seconds); seconds = 0; }
                else { seconds -= len; rows[k].remove(); rows.splice(k, 1); }
            }
            window.updateSimpleCalculations(cMain);
            updateCounts();
        }

        /*
         * Fill to the hour: inserts B-roll so that every program that would start
         * partway through an hour and run past the next hour mark starts at the top
         * of that hour instead, then fills the rest of the block. Locked rows and
         * rows that already start on the hour are left alone. Positions come from the
         * server preview, so breaks are counted; if a break lands between the fill
         * and the program, the fill is shortened until the program is on the hour.
         */
        const rowCat = (row) => ((row.querySelector('select.row-category') || {}).value || row.dataset.category || '').toLowerCase();
        const isBreakRow = (row) => { const c = rowCat(row); return c === 'commercial' || c === 'promo'; };
        const isFillerRow = (row) => row.dataset.autofill === '1' || rowCat(row) === 'broll';

        /*
         * Puts the breaks into the sequence as real rows, straight after each program,
         * so they show in the list and their time is counted. Uses the same rules the
         * scheduler uses for automatic breaks (Gaps and breaks settings: a due ad, then
         * a due promo, counted in minutes of programs), rotating through the Breaks list.
         * A program that already has ad or promo rows right after it is left as it is.
         * Returns the number of rows added.
         */
        function placeBreaks() {
            const settings = window.collectWorkspaceSettings();
            if (settings.interstitials_enable !== 'yes') return 0;
            const pool = Array.from(cInterstitial.querySelectorAll('.xmltv-row')).map(r => window.readRow(r)).filter(it => it.duration > 0);
            const ads = pool.filter(it => (it.category || '').toLowerCase() === 'commercial');
            const promos = pool.filter(it => (it.category || '').toLowerCase() !== 'commercial');
            if (!ads.length && !promos.length) return 0;
            const adEvery = Math.max(0, parseInt(settings.commercial_interval, 10) || 0) * 60;
            const promoEvery = Math.max(0, parseInt(settings.promo_interval, 10) || 0) * 60;
            let sinceAd = 0, sincePromo = 0, adI = 0, promoI = 0, added = 0;
            const rows = Array.from(cMain.querySelectorAll('.xmltv-row'));
            rows.forEach((row, i) => {
                const dur = parseDuration((row.querySelector('.row-duration') || {}).value);
                if (dur <= 0 || isFillerRow(row)) return;
                if (isBreakRow(row)) { if (rowCat(row) === 'commercial') sinceAd = 0; else sincePromo = 0; return; }
                sinceAd += dur; sincePromo += dur;
                const next = rows[i + 1];
                if (next && isBreakRow(next)) return;                     // already has its own break rows
                const before = next || null;
                const add = (src) => {
                    const r = window.createRow('main', Object.assign({}, src, { time: '', locked: false }), { insertBefore: before, skipUpdate: true });
                    if (r) { r.dataset.autofill = 'break'; added++; }
                };
                if (adEvery > 0 && sinceAd >= adEvery) { add(ads.length ? ads[adI % ads.length] : promos[adI % promos.length]); adI++; sinceAd = 0; }
                if (promoEvery > 0 && sincePromo >= promoEvery) { add(promos.length ? promos[promoI % promos.length] : ads[promoI % ads.length]); promoI++; sincePromo = 0; }
            });
            return added;
        }

        async function fillToTheHour() {
            if (cBroll.querySelectorAll('.xmltv-row').length === 0) { tmAlert('Add at least one item to B-roll first.'); return; }
            const HOUR = 3600;
            const report = { fills: 0, secs: 0, gaps: 0, gapSecs: 0, breaks: 0 };
            // 1. Ads and promos go straight after each program, as rows in the sequence.
            report.breaks = placeBreaks();
            let preview = await window.refreshSchedulePreview();
            if (!preview) { tmAlert('Could not calculate the schedule. Try again.'); return; }

            let last = null;        // { row, fill: [rows], trims }
            for (let guard = 0; guard < 120; guard++) {
                const rows = Array.from(cMain.querySelectorAll('.xmltv-row'));
                let acted = false;
                for (let i = 0; i < rows.length; i++) {
                    const row = rows[i], r = preview.rows[i];
                    if (!r || isFillerRow(row) || isBreakRow(row)) continue;
                    if (window.isRowLocked(row)) {
                        // Off-air time before a locked item: fill it, as its own "Fill with B-roll" button does.
                        if (r.gap_before > 0 && preview.fill !== 'broll' && !(last && last.row === row)) {
                            const fill = padWithBroll(r.gap_before, row);
                            if (fill.length) { report.gaps++; report.gapSecs += r.gap_before; last = { row, fill, trims: 0, gap: true }; acted = true; break; }
                        }
                        // Our fill ran past the locked time (a break landed in it): shorten the fill.
                        if (last && last.row === row && last.trims < 3 && r.cuts_previous && i > 0 && rows[i - 1].dataset.autofill === '1' && preview.rows[i - 1]) {
                            const prevEnd = preview.rows[i - 1].start + parseDuration(rows[i - 1].querySelector('.row-duration').value);
                            const over = prevEnd - r.start;
                            if (over > 0) { trimFill(last.fill, over); report.gapSecs -= over; last.trims++; acted = true; break; }
                        }
                        continue;
                    }
                    const dur = parseDuration((row.querySelector('.row-duration') || {}).value);
                    if (dur <= 0) continue;
                    const pos = ((preview.anchor_secs + r.start) % HOUR + HOUR) % HOUR;
                    if (pos === 0) continue;

                    // A break placed between our fill and this program pushed it off the hour: shorten the fill.
                    if (last && last.row === row && last.trims < 3 && last.fill.length && pos < HOUR / 2) {
                        const before = last.fill.reduce((t, f) => t + parseDuration(f.querySelector('.row-duration').value), 0);
                        trimFill(last.fill, pos);
                        report.secs -= Math.min(pos, before);
                        last.trims++;
                        acted = true; break;
                    }
                    if (pos + dur <= HOUR) continue;                       // ends by the next hour mark
                    const need = HOUR - pos;
                    if (r.start + need >= preview.target_secs) continue;   // past the block end: the end fill covers it
                    const fill = padWithBroll(need, row);
                    if (!fill.length) continue;
                    report.fills++; report.secs += need;
                    last = { row, fill, trims: 0 };
                    acted = true; break;
                }
                if (!acted) break;
                preview = await window.refreshSchedulePreview();
                if (!preview) break;
            }

            // Then fill whatever is left of the block. Filler counts as content, so breaks may
            // land inside it; adjust until the block ends exactly on time.
            let end = 0;
            const endFill = [];
            for (let k = 0; preview && k < 5; k++) {
                const diff = preview.target_secs - preview.run_secs;
                if (diff === 0) break;
                if (diff > 0) { endFill.push(...padWithBroll(diff, null)); end += diff; }
                else if (endFill.length) { trimFill(endFill, -diff); end += diff; }
                else break;   // the sequence itself runs past the block
                preview = await window.refreshSchedulePreview();
            }
            window.resetPreflightDots();
            window.updateLiveCalculations();
            const parts = [];
            if (report.breaks) parts.push(`${report.breaks} ${report.breaks === 1 ? 'ad/promo' : 'ads and promos'} straight after the programs`);
            if (report.fills) parts.push(`${report.fills} ${report.fills === 1 ? 'fill' : 'fills'} (${formatDuration(report.secs)}) so programs start on the hour`);
            if (report.gaps) parts.push(`${formatDuration(report.gapSecs)} in ${report.gaps === 1 ? 'the off-air gap' : report.gaps + ' off-air gaps'} before locked items`);
            if (end) parts.push(`${formatDuration(end)} to the end of the block`);
            const over = preview ? preview.run_secs - preview.target_secs : 0;
            tmAlert((parts.length ? 'Added B-roll: ' + parts.join(', ') + '. Save changes to keep it.' : 'Nothing to fill: every program already starts on the hour or fits before the next one, and the block is full.')
                + (over > 0 ? '\n\nThe sequence runs ' + formatDuration(over) + ' past the end of the block, so some programs no longer fit. Remove an item or lengthen the block.' : ''));
        }

        const autoPadBtn = document.getElementById('auto-pad-btn');
        if (autoPadBtn) {
            autoPadBtn.addEventListener('click', function(e) {
                e.preventDefault();
                autoPadBtn.disabled = true;
                fillToTheHour().finally(() => { autoPadBtn.disabled = false; });
            });
        }

        // --- GLOBAL EVENT DELEGATION ---
        document.addEventListener('click', function(e) {
            const rmv = e.target.closest('.remove-program-btn');
            if (rmv) {
                e.preventDefault();
                const row = rmv.closest('.xmltv-row');
                const title = (fieldEl(row, 'title') || {}).value || 'this item';
                // With undo available there is nothing to confirm: remove it and offer Undo.
                (window.tmUndo ? Promise.resolve(true) : tmConfirm('Remove "' + title + '"?', { ok: 'Remove', danger: true })).then(ok => {
                    if (!ok) return;
                    if (window.tmUndo) setTimeout(() => window.tmToast('Removed "' + title + '".', { action: 'Undo', run: window.tmUndo }), 60);
                    const parent = row.parentElement;
                    row.remove();
                    if (parent) window.updateSimpleCalculations(parent);
                    updateCounts();
                    window.updateLiveCalculations();
                    document.dispatchEvent(new Event('tm:edited'));
                });
                return;
            }

            const mv = e.target.closest('.move-row-btn');
            if (mv) {
                e.preventDefault();
                const row = mv.closest('.xmltv-row'), parent = row.parentElement;
                const rows = Array.from(parent.querySelectorAll('.xmltv-row'));
                const i = rows.indexOf(row), j = i + (mv.dataset.move === 'up' ? -1 : 1);
                if (j < 0 || j >= rows.length) return;
                if (mv.dataset.move === 'up') rows[j].before(row); else rows[j].after(row);
                window.updateSimpleCalculations(parent);
                window.resetPreflightDots();
                window.updateLiveCalculations();
                mv.focus();
                window.flashRow(row);
                return;
            }

            const lockBtn = e.target.closest('.lock-time-btn');
            if (lockBtn) {
                e.preventDefault();
                const row = lockBtn.closest('.xmltv-row');
                const nowLocked = !window.isRowLocked(row);
                setRowLocked(row, nowLocked);
                if (nowLocked) { const t = row.querySelector('.row-time'); if (t) t.focus(); }
                window.resetPreflightDots();
                window.updateLiveCalculations();
                return;
            }

            const copyBtn = e.target.closest('.tm-copy');
            if (copyBtn) {
                e.preventDefault();
                const src = document.getElementById(copyBtn.dataset.copy);
                if (!src) return;
                const done = () => { const t = copyBtn.textContent; copyBtn.textContent = 'Copied'; setTimeout(() => { copyBtn.textContent = t; }, 1500); };
                if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(src.value).then(done, () => { src.select(); document.execCommand('copy'); done(); });
                else { src.select(); document.execCommand('copy'); done(); }
                return;
            }

            const tgl = e.target.closest('.col-toggle');
            if (tgl) {
                e.preventDefault();
                const r = tgl.closest('.xmltv-row');
                if (r) { r.classList.toggle('is-collapsed'); tgl.setAttribute('aria-expanded', r.classList.contains('is-collapsed') ? 'false' : 'true'); }
                return;
            }

            const copy = e.target.closest('.copy-to-main-btn');
            if (copy) {
                e.preventDefault();
                const src = window.readRow(copy.closest('.xmltv-row'));
                window.flashRow(window.createRow('main', Object.assign(src, { locked: true })));
                window.resetPreflightDots();
                return;
            }

            const gapPad = e.target.closest('.gap-pad-btn');
            if (gapPad) {
                e.preventDefault();
                if (cBroll.querySelectorAll('.xmltv-row').length === 0) { tmAlert('Add at least one item to B-roll first.'); return; }
                padWithBroll(parseInt(gapPad.dataset.gap, 10) || 0, gapPad.closest('.xmltv-gap-row').nextElementSibling);
                window.resetPreflightDots();
                window.updateLiveCalculations();
                return;
            }

            const verify = e.target.closest('.verify-url-btn');
            if (verify) {
                e.preventDefault();
                const row = verify.closest('.xmltv-row');
                const urlEl = row.querySelector('.row-url');
                const statusEl = row.querySelector('.url-status-input');
                const url = urlEl ? urlEl.value.trim() : '';
                if (!url) { urlEl && urlEl.focus(); return; }
                verify.classList.remove('status-verified', 'status-error');
                verify.textContent = 'Checking…'; verify.disabled = true;
                const fd = new FormData();
                const durEl = row.querySelector('.row-duration');
                fd.append('action', 'telemetry_probe_url'); fd.append('nonce', telemetryNonce); fd.append('url', url); fd.append('expected', durEl ? parseDuration(durEl.value) : 0);
                fetch(telemetryAjaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(r => r.json())
                    .then(json => {
                        const d = (json && json.success && json.data) ? json.data : { status: 'error', message: 'The check failed on the server.' };
                        const ok = d.status === 'ok' || d.status === 'warn';
                        verify.classList.add(d.status === 'ok' ? 'status-verified' : (d.status === 'warn' ? 'status-warn' : 'status-error'));
                        verify.textContent = d.status === 'ok' ? 'Plays' : (d.status === 'warn' ? 'Plays, see note' : 'Problem');
                        verify.title = d.message || '';
                        if (statusEl) statusEl.value = ok ? 'verified' : 'error';
                        const dot = row.querySelector('.preflight-dot');
                        if (dot) { dot.classList.remove('status-success', 'status-error', 'status-warn'); dot.classList.add(d.status === 'ok' ? 'status-success' : (d.status === 'warn' ? 'status-warn' : 'status-error')); dot.title = d.message || ''; }
                    })
                    .catch(() => { verify.classList.add('status-error'); verify.textContent = 'Problem'; verify.title = 'The check didn\'t complete.'; })
                    .finally(() => { verify.disabled = false; });
                return;
            }

            let prv = e.target.closest('.preview-asset-btn');
            if (prv) {
                e.preventDefault(); let r = prv.closest('.xmltv-row');
                let uInput = r ? r.querySelector('.row-url') : null; let vInput = r ? r.querySelector('.row-vod') : null;
                let url = (uInput && uInput.value.trim() !== '') ? uInput.value.trim() : ((vInput && vInput.value.trim() !== '') ? vInput.value.trim() : prv.dataset.url);
                if (!url) { tmAlert("Enter a URL to preview."); return; }
                // Only web addresses or site paths: a javascript: or data: URL in an iframe would run in wp-admin.
                if (!/^(https?:\/\/|\/(?!\/))/i.test(url)) { tmAlert("Only http://, https:// or site addresses (starting with /) can be previewed."); return; }
                let con = document.getElementById('xmltv-modal-player-container');
                if (url.toLowerCase().includes('.m3u8')) {
                    con.innerHTML = `<video id="xmltv-hls-player" controls autoplay style="width:100%;max-height:80vh;background:#000;outline:none;"></video>`;
                    let v = document.getElementById('xmltv-hls-player');
                    if (typeof Hls !== 'undefined' && Hls.isSupported()) { let hls = new Hls(); hls.loadSource(url); hls.attachMedia(v); hls.on(Hls.Events.MANIFEST_PARSED, ()=>v.play()); } 
                    else if (v.canPlayType('application/vnd.apple.mpegurl')) { v.src = url; v.addEventListener('loadedmetadata', ()=>v.play()); }
                } else if (url.toLowerCase().match(/\.(mp4|webm|ogg|mov)$/i)) {
                    con.innerHTML = `<video controls autoplay style="width:100%;max-height:80vh;background:#000;"><source src="${window.escapeHtml(url)}"></video>`;
                } else { con.innerHTML = `<iframe src="${window.escapeHtml(url)}" style="width:100%;height:80vh;border:none;"></iframe>`; }
                document.getElementById('xmltv-video-modal').style.display = 'flex';
                return;
            }

            if (e.target.closest('#close-video-modal') || e.target.id === 'xmltv-video-modal') {
                document.getElementById('xmltv-video-modal').style.display = 'none'; document.getElementById('xmltv-modal-player-container').innerHTML = '';
                return;
            }
        });

        // ------------------------------------------------------------------
        // Unsaved changes: what Save changes will write, compared with the page as it
        // loaded. Shown beside the Save button, and the page asks before it is left
        // with changes that would be lost.
        // ------------------------------------------------------------------
        const changesBtn = document.getElementById('tm-changes-btn');
        const changesPop = document.getElementById('tm-changes-list');
        if (settingsForm && changesBtn && changesPop) {
            const LIST_NAMES = { programs: 'Sequence', interstitials: 'Breaks', broll: 'B-roll', fixed: 'Fixed events' };
            // An item as it will be saved. Calculated start times and check results aren't edits.
            const canon = (list, it) => {
                const o = Object.assign({}, it);
                delete o.url_status;
                o.duration = String(parseDuration(o.duration));
                if (list === 'programs' && o.locked !== 'true') delete o.time;
                else if (typeof o.time === 'string' && o.time.length === 5) o.time += ':00';
                return o;
            };
            const readLists = () => {
                const raw = window.collectWorkspaceLists(), out = {};
                Object.keys(LIST_NAMES).forEach(k => { out[k] = (raw[k] || []).map(it => canon(k, it)); });
                return out;
            };
            const readSettings = () => {
                const out = {};
                Array.from(settingsForm.elements).forEach(f => {
                    if (!f.name || f.closest('.xmltv-row') || f.type === 'submit' || f.type === 'button') return;
                    if (/^(xmltv_nonce|_wp_http_referer|xmltv_preset_name|xmltv_preset_select|telemetry_json_payload)$/.test(f.name)) return;
                    if (f.type === 'hidden' && settingsForm.querySelector('input[type="checkbox"][name="' + f.name + '"]')) return;   // the "no" behind a checkbox
                    const lab = f.id ? settingsForm.querySelector('label[for="' + f.id + '"]') : f.closest('label');
                    out[f.name] = { v: f.type === 'checkbox' ? (f.checked ? 'yes' : 'no') : f.value, label: lab ? lab.textContent.trim() : f.name };
                });
                return out;
            };
            const base = { lists: readLists(), settings: readSettings() };
            let changeCount = 0, leaving = false, changesTimer = null;

            function diffList(before, after) {
                const res = [];
                const left = before.map(it => ({ it, full: JSON.stringify(it), used: false }));
                const rest = [];
                after.forEach(it => { const full = JSON.stringify(it); const m = left.find(x => !x.used && x.full === full); if (m) m.used = true; else rest.push(it); });
                rest.forEach(it => {
                    // The same item, edited: same title and stream, else same title, else same stream (a rename).
                    const m = left.find(x => !x.used && x.it.title === it.title && (x.it.url || '') === (it.url || '')) || left.find(x => !x.used && x.it.title === it.title) || (it.url ? left.find(x => !x.used && x.it.url === it.url) : null);
                    if (m) { m.used = true; res.push({ cls: 'is-chg', tag: 'Changed', text: (it.title || 'Untitled') + (m.it.title !== it.title ? ' (was ' + (m.it.title || 'Untitled') + ')' : '') }); }
                    else res.push({ cls: 'is-add', tag: 'Added', text: (it.title || 'Untitled') + ' (' + formatDuration(parseInt(it.duration, 10) || 0) + ')' });
                });
                left.filter(x => !x.used).forEach(x => res.push({ cls: 'is-del', tag: 'Removed', text: x.it.title || 'Untitled' }));
                if (!res.length && JSON.stringify(before) !== JSON.stringify(after)) res.push({ cls: 'is-chg', tag: 'Reordered', text: 'The same items in a different order' });
                return res;
            }
            function refreshChanges() {
                const now = { lists: readLists(), settings: readSettings() };
                let html = '', n = 0;
                Object.keys(LIST_NAMES).forEach(k => {
                    const d = diffList(base.lists[k], now.lists[k]);
                    if (!d.length) return;
                    n += d.length;
                    html += '<h4>' + LIST_NAMES[k] + '</h4><ul>' + d.slice(0, 40).map(x => `<li class="${x.cls}" title="${escapeHtml(x.text)}"><b>${x.tag}</b>${escapeHtml(x.text)}</li>`).join('') + (d.length > 40 ? '<li class="tm-muted">and ' + (d.length - 40) + ' more</li>' : '') + '</ul>';
                });
                const set = Object.keys(now.settings).filter(k => base.settings[k] && base.settings[k].v !== now.settings[k].v);
                if (set.length) {
                    n += set.length;
                    html += '<h4>Settings</h4><ul>' + set.map(k => `<li class="is-chg"><b>Changed</b>${escapeHtml(now.settings[k].label + ': ' + (base.settings[k].v || 'empty') + ' → ' + (now.settings[k].v || 'empty'))}</li>`).join('') + '</ul>';
                }
                changeCount = n;
                changesBtn.textContent = n ? n + (n === 1 ? ' unsaved change' : ' unsaved changes') : 'No changes';
                changesBtn.classList.toggle('is-dirty', n > 0);
                changesPop.innerHTML = n ? html : '<p class="tm-menu-note">Nothing has changed since this page loaded.</p>';
            }
            const queueChanges = () => { clearTimeout(changesTimer); changesTimer = setTimeout(refreshChanges, 300); };
            ['input', 'change'].forEach(ev => settingsForm.addEventListener(ev, queueChanges));
            document.addEventListener('click', e => { if (e.target.closest('.tm-app')) queueChanges(); });
            document.addEventListener('dragend', queueChanges);
            document.addEventListener('tm:edited', queueChanges);
            settingsForm.addEventListener('submit', () => { leaving = true; setTimeout(() => { leaving = false; }, 4000); });   // a cancelled submit re-arms the guard
            window.addEventListener('beforeunload', e => { if (changeCount > 0 && !leaving) { e.preventDefault(); e.returnValue = ''; } });
            window.telemetryUnsavedChanges = () => changeCount;
        }

        window.updateLiveCalculations();
    });
})(jQuery);