/**
 * The "next step" popup (markup from Telemetry_Coach::render()).
 *
 * Handles minimizing, skipping a step, turning the tips off, and "Show me where",
 * which scrolls to the control a step is about and rings it. On the Schedule screen
 * and the Day editor it also steps in while there are unsaved changes, because the
 * next thing to do then is always to save.
 */
(function () {
    'use strict';
    function store(k, v) { try { if (v === undefined) return window.localStorage.getItem(k); window.localStorage.setItem(k, v); } catch (e) { return null; } }
    function post(el, what, id, then) {
        var fd = new FormData();
        fd.append('action', 'telemetry_coach');
        fd.append('nonce', el.getAttribute('data-nonce') || '');
        fd.append('do', what);
        if (id) fd.append('id', id);
        return fetch(el.getAttribute('data-ajax'), { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function () { if (then) then(); })
            .catch(function () { if (then) then(); });
    }

    // Help screen: turn the tips on or off, or start over.
    var help = document.querySelector('.tm-coach-help');
    if (help) help.addEventListener('click', function (e) {
        var b = e.target.closest('[data-coach]');
        if (b) post(help, b.getAttribute('data-coach'), '', function () { window.location.reload(); });
    });

    var box = document.getElementById('tm-coach');
    if (!box) return;
    var card = document.getElementById('tm-coach-card'), pill = document.getElementById('tm-coach-pill');
    var title = document.getElementById('tm-coach-title'), text = document.getElementById('tm-coach-text'), kicker = document.getElementById('tm-coach-kicker');
    var go = document.getElementById('tm-coach-go'), skip = document.getElementById('tm-coach-skip'), pillText = document.getElementById('tm-coach-pill-t');
    var base = { title: title.textContent, text: text.textContent, kicker: kicker.textContent, label: go.textContent, href: go.getAttribute('href'), target: go.getAttribute('data-target'), panel: go.getAttribute('data-panel') };
    var override = null;

    function setMin(min, remember) {
        card.hidden = min;
        pill.hidden = !min;
        pill.setAttribute('aria-expanded', min ? 'false' : 'true');
        box.classList.toggle('is-min', min);
        if (remember) { if (box.classList.contains('is-optional')) store('tm_coach_more', min ? '0' : '1'); else store('tm_coach_min', min ? '1' : '0'); }
    }
    // A step you haven't seen yet opens the card, even if you had minimized the last one.
    var step = box.getAttribute('data-step'), lastStep = store('tm_coach_step');
    var isNew = lastStep !== null && lastStep !== step;
    // Setup steps open by themselves. The extras offered once setup is done wait as a small button unless you open them.
    var optional = box.classList.contains('is-optional');
    if (optional) setMin(store('tm_coach_more') !== '1', false);
    else { setMin(store('tm_coach_min') === '1' && !isNew, false); if (isNew) store('tm_coach_min', '0'); }
    if (isNew) box.classList.add('is-new');
    // In the Day editor the card would sit on top of the Add content list, so it waits as a button there.
    if (box.getAttribute('data-screen') === 'day') setMin(true, false);
    store('tm_coach_step', step);

    function ring(el) {
        if (!el) return;
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        el.classList.add('tm-coach-ring');
        setTimeout(function () { el.classList.remove('tm-coach-ring'); }, 3200);
        var f = el.matches('input, select, textarea, button, a, summary') ? el : el.querySelector('input:not([type="hidden"]), select, textarea, button, a');
        if (f) setTimeout(function () { try { f.focus({ preventScroll: true }); } catch (e) {} }, 350);
    }
    function showTarget(sel, panel) {
        if (panel && window.telemetryShowPanel) window.telemetryShowPanel(panel);
        var el = null;
        String(sel || '').split(',').some(function (s) { el = document.querySelector(s.trim()); return !!el; });
        // A control inside a folded panel or a closed menu can't be scrolled to: open what holds it.
        if (el) { var d = el.closest('details:not([open])'); if (d && el.tagName !== 'SUMMARY') d.open = true; }
        setTimeout(function () { ring(el); }, panel ? 200 : 0);
        return !!el;
    }

    function paint() {
        var o = override || base;
        title.textContent = o.title; text.textContent = o.text; go.textContent = o.label;
        kicker.textContent = override ? 'Do this now' : base.kicker;
        pillText.textContent = o.title;
        skip.hidden = !!override;
        box.classList.toggle('is-now', !!override);
        if (override) go.setAttribute('href', '#'); else go.setAttribute('href', base.href);
    }
    go.addEventListener('click', function (e) {
        if (override) { e.preventDefault(); override.run(); return; }
        if (base.target && showTarget(base.target, base.panel)) e.preventDefault();
    });
    box.addEventListener('click', function (e) {
        var b = e.target.closest('[data-coach]');
        if (!b) return;
        var what = b.getAttribute('data-coach');
        if (what === 'min') { setMin(true, true); pill.focus(); }
        else if (what === 'skip') post(box, 'skip', b.getAttribute('data-id'), function () { window.location.reload(); });
        else if (what === 'off') post(box, 'off', '', function () { box.remove(); if (window.tmToast) window.tmToast('Tips are off. Turn them back on from the Help screen.'); });
    });
    pill.addEventListener('click', function () { setMin(false, true); go.focus(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !card.hidden && card.contains(document.activeElement)) { setMin(true, true); pill.focus(); } });

    // Arriving from another screen's step button: point at the thing straight away.
    if (base.target && window.location.hash && document.querySelector(window.location.hash) && !card.hidden) setTimeout(function () { showTarget(base.target, base.panel); }, 500);

    // Unsaved changes come first.
    function watch(el, isDirty, make) {
        if (!el || !window.MutationObserver) return;
        var check = function () {
            var d = isDirty();
            if (d && !override) { override = make(); if (card.hidden) box.classList.add('is-new'); paint(); }
            else if (d && override) { var m = make(); override.text = m.text; paint(); }
            else if (!d && override) { override = null; paint(); }
        };
        new MutationObserver(check).observe(el, { childList: true, characterData: true, subtree: true, attributes: true });
        check();
    }
    var changes = document.getElementById('tm-changes-btn'), saveBtn = document.querySelector('button[name="xmltv_save_settings"]');
    if (changes && saveBtn) watch(changes, function () { return /\d/.test(changes.textContent) && !/^\s*No /i.test(changes.textContent); }, function () {
        return { title: 'Save your changes', text: 'You have ' + changes.textContent.trim().toLowerCase() + '. The guide, the feeds and MediaTailor keep using the last saved schedule until you save.', label: 'Save changes', run: function () { saveBtn.click(); } };
    });
    var dayState = document.getElementById('tm-day-state'), daySave = document.getElementById('tm-day-save');
    if (dayState && daySave) watch(dayState, function () { return dayState.getAttribute('data-status') === 'dirty'; }, function () {
        return { title: 'Save this day', text: 'This day has changes that are not saved yet. Run Autofill gaps first if you want breaks and B-roll added around what you placed.', label: 'Save day', run: function () { daySave.click(); } };
    });

    // Opening Export counts as having found how to publish.
    var exp = document.querySelector('.tm-topbar details > summary.tm-btn');
    if (exp && /export/i.test(exp.textContent)) exp.addEventListener('click', function () { post(box, 'seen', 'export'); }, { once: true });
})();
