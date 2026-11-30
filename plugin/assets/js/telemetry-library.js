/**
 * Library: "Verify all durations".
 * 1. Gets every asset and its link (telemetry_library_verify_targets).
 * 2. Measures each link with the same check pre-flight uses (telemetry_probe_url),
 *    four at a time, each distinct link once.
 * 3. Sends all results in one request (telemetry_library_verify_apply), which updates
 *    the durations that differ and saves the report, then reloads the page to show it.
 */
document.addEventListener('DOMContentLoaded', function () {
    const btn = document.getElementById('tm-lib-verify-btn');
    const box = document.getElementById('tm-lib-verify-progress');
    if (!btn || !box || typeof telemetryData === 'undefined') return;

    const CONCURRENCY = 4;
    const ajax = (data) => {
        const fd = new FormData();
        Object.keys(data).forEach(k => fd.append(k, data[k]));
        return fetch(telemetryData.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json());
    };
    const show = (html) => { box.hidden = false; box.innerHTML = html; };
    const esc = (t) => (window.escapeHtml ? window.escapeHtml(t) : String(t || ''));
    let running = false;

    btn.addEventListener('click', async function () {
        if (running) return;
        running = true;
        btn.disabled = true;
        const leaveGuard = (e) => { e.preventDefault(); e.returnValue = ''; };
        window.addEventListener('beforeunload', leaveGuard);
        try {
            show('Getting the library…');
            const list = await ajax({ action: 'telemetry_library_verify_targets', nonce: telemetryData.verifyNonce });
            if (!list || !list.success) throw new Error('The library couldn\'t be loaded.');
            const assets = list.data;

            // One check per distinct link.
            const byUrl = new Map();
            assets.forEach(a => { if (a.url) { if (!byUrl.has(a.url)) byUrl.set(a.url, []); byUrl.get(a.url).push(a); } });
            const urls = Array.from(byUrl.keys());
            const found = new Map();
            let done = 0;
            const progress = () => show(`Checking ${done} of ${urls.length} ${urls.length === 1 ? 'link' : 'links'}…<div class="tm-bar"><i style="width:${urls.length ? Math.round(done / urls.length * 100) : 100}%"></i></div>`);
            progress();

            const queue = urls.slice();
            const worker = async () => {
                while (queue.length) {
                    const url = queue.shift();
                    let res;
                    try {
                        const j = await ajax({ action: 'telemetry_probe_url', nonce: telemetryData.probeNonce, url: url, expected: '0' });
                        res = (j && j.success) ? j.data : { status: 'error', message: 'The check failed on the server.' };
                    } catch (e) {
                        res = { status: 'error', message: 'The check didn\'t complete.' };
                    }
                    found.set(url, res);
                    done++;
                    progress();
                }
            };
            await Promise.all(Array.from({ length: Math.min(CONCURRENCY, urls.length) }, worker));

            const results = assets.map(a => {
                if (!a.url) return { id: a.id, url: '', status: 'nourl' };
                const r = found.get(a.url) || { status: 'error', message: 'Not checked.' };
                return { id: a.id, url: a.url, status: r.status, media: r.media_duration, message: r.message || '' };
            });

            show('Saving the measured lengths…');
            const saved = await ajax({ action: 'telemetry_library_verify_apply', nonce: telemetryData.verifyNonce, results: JSON.stringify(results) });
            if (!saved || !saved.success) throw new Error('The results couldn\'t be saved.');
            const r = saved.data;
            show(`<strong>${r.verified} of ${r.total} ${r.total === 1 ? 'video' : 'videos'} verified</strong>, ${r.updated} updated. Refreshing…`);
            window.removeEventListener('beforeunload', leaveGuard);
            window.location.reload();
        } catch (e) {
            show(`<span style="color:var(--tm-bad-ink)">${esc(e.message || 'Something went wrong.')}</span> Nothing was changed.`);
            btn.disabled = false;
            running = false;
            window.removeEventListener('beforeunload', leaveGuard);
        }
    });
});
