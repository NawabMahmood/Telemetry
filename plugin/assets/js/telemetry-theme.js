/**
 * Telemetry — color theme switch (top bar, every Telemetry screen)
 *
 * The server renders the saved choice as body.tm-theme-{light|dark|system}, so
 * the right theme is there before anything paints. This script only handles a
 * change: it swaps the body class at once (the stylesheet does the rest through
 * color-scheme and light-dark() tokens) and saves the choice for the user.
 * Without JavaScript the saved theme still applies; it just can't be changed.
 *
 * Data: `telemetryTheme` = {ajaxUrl, nonce} (localized by Telemetry_Admin).
 */
(function () {
    'use strict';
    const box = document.querySelector('.tm-theme');
    if (!box) return;
    const cfg = window.telemetryTheme || {};
    const status = document.getElementById('tm-theme-status');
    const say = (msg) => { if (status) { status.textContent = ''; setTimeout(() => { status.textContent = msg; }, 30); } };
    const names = { light: 'Light theme', dark: 'Dark theme', system: 'Matching your system' };
    const read = () => { const m = document.body.className.match(/\btm-theme-(light|dark|system)\b/); return m ? m[1] : 'system'; };
    let saved = read();
    let req = 0;

    // The theme list under the switch (Standard plus the themes from StreamScope).
    const skins = document.querySelector('.tm-skins');
    let skinReq = 0;
    if (skins) skins.addEventListener('change', async (e) => {
        const input = e.target.closest('input[name="tm-skin"]');
        if (!input) return;
        const next = input.value;
        Array.from(document.body.classList).forEach((c) => { if (c.indexOf('tm-skin-') === 0) document.body.classList.remove(c); });
        if (next !== 'standard') document.body.classList.add('tm-skin-' + next);
        const label = (input.closest('label').querySelector('.tm-skin-name') || {}).textContent || next;
        const mine = ++skinReq;
        try {
            const fd = new FormData();
            fd.append('action', 'telemetry_set_theme');
            fd.append('nonce', cfg.nonce || '');
            fd.append('skin', next);
            const res = await fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
            const json = await res.json();
            if (!json || !json.success) throw new Error('not saved');
            if (mine === skinReq) say(label + ' theme saved.');
        } catch (err) {
            if (mine === skinReq) say(label + ' is on for this page, but it couldn\'t be saved. Reload the page and try again.');
        }
    });

    box.addEventListener('change', async (e) => {
        const input = e.target.closest('input[name="tm-theme"]');
        if (!input) return;
        const next = input.value;
        document.body.classList.remove('tm-theme-light', 'tm-theme-dark', 'tm-theme-system');
        document.body.classList.add('tm-theme-' + next);
        const mine = ++req;
        try {
            const fd = new FormData();
            fd.append('action', 'telemetry_set_theme');
            fd.append('nonce', cfg.nonce || '');
            fd.append('theme', next);
            const res = await fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
            const json = await res.json();
            if (!json || !json.success) throw new Error('not saved');
            if (mine !== req) return;
            saved = next;
            say(names[next] + ' saved.');
        } catch (err) {
            if (mine !== req) return;
            // Keep what the user picked on this page, but say it won't stick.
            say(names[next] + ' is on for this page, but it couldn\'t be saved. Reload the page and try again.');
            box.title = 'Your theme choice couldn\'t be saved (still ' + saved + ' next time).';
        }
    });
})();
