#!/usr/bin/env python3
"""Builds plugin/assets/css/telemetry-skin-si.css: Telemetry's own "Streaming Idiot" theme.

  python3 desktop/tools/make-si-skin.py plugin

Colours, type and shapes come from the Streaming Idiot style guide (v1, Dec 2026): a dark navy
stage with one bright signal. The theme has the guide's dark and light halves and follows the
Light / Dark / System switch. Derived colours (tints, readable text on tints) are worked out
here so every pairing keeps its contrast.
"""
import os, sys
OUT = sys.argv[1]

def rgb(h): h = h.lstrip('#'); return tuple(int(h[i:i + 2], 16) for i in (0, 2, 4))
def hexs(c): return '#%02x%02x%02x' % tuple(int(round(v)) for v in c[:3])
def mix(a, b, t): return tuple(a[i] * t + b[i] * (1 - t) for i in range(3))
def lum(c):
    f = lambda v: (v / 255) / 12.92 if v / 255 <= 0.03928 else ((v / 255 + 0.055) / 1.055) ** 2.4
    return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2])
def contrast(a, b):
    la, lb = lum(a), lum(b); return (max(la, lb) + 0.05) / (min(la, lb) + 0.05)
def readable(fg, bg, want):
    if contrast(fg, bg) >= want: return fg
    target = (255, 255, 255) if lum(bg) < 0.4 else (0, 0, 0)
    for i in range(1, 41):
        c = mix(target, fg, i / 40)
        if contrast(c, bg) >= want: return c
    return target

# ---- the guide's tokens ----
G = dict(orange='#fd8338', amber='#fbbf2a', pink='#db3aa1', purple='#8c2ce9', violet='#a877ef', cyan='#25e0ef',
         signal='#fb923c', navy950='#0e1030', navy900='#14183c', navy800='#191d4a', navy700='#3b3f60')
DARK = dict(scheme='dark', surface='#0e1030', alt='#14183c', raised='#191d4a', line='#2a2e58', ink='#ffffff', body='#d4d1e6', muted='#9591ac',
            action='#fb923c', on_action='#14183c', ok='#7ee36a', warn='#fbbf2a', bad='#ff6b7d')
LIGHT = dict(scheme='light', surface='#ffffff', alt='#f4f5fa', raised='#ffffff', line='#e3e4ee', ink='#0e0c19', body='#3c3a47', muted='#6b6880',
             action='#c2410c', on_action='#ffffff', ok='#15803d', warn='#b45309', bad='#c81e4a')

def tokens(t):
    page = rgb(t['alt']) if t['scheme'] == 'light' else rgb(t['surface'])     # the ground behind the cards
    card = rgb(t['raised'])                                                    # cards and panels
    sunk = rgb(t['alt']) if t['scheme'] == 'dark' else mix((0, 0, 0), card, 0.035)
    line = rgb(t['line']); strong = mix(rgb(t['ink']), line, 0.22) if t['scheme'] == 'dark' else mix((0, 0, 0), line, 0.2)
    ink = rgb(t['ink']); body = readable(rgb(t['body']), sunk, 7); muted = readable(rgb(t['muted']), sunk, 4.6); muted = readable(muted, card, 4.6)
    act = readable(rgb(t['action']), sunk, 4.6); act = readable(act, card, 4.6); act = readable(act, page, 4.6)
    on = rgb(t['on_action']);
    if contrast(on, act) < 4.5: on = (0, 0, 0) if contrast((0, 0, 0), act) > contrast((255, 255, 255), act) else (255, 255, 255)
    tint, tint2 = mix(act, card, 0.14), mix(act, card, 0.24)
    act_ink = readable(act, tint2, 4.8)
    def sem(name):
        c = readable(rgb(t[name]), card, 3.2); tn = mix(c, card, 0.15)
        i = readable(readable(readable(c, tn, 4.7), sunk, 4.7), card, 4.7); i = readable(i, page, 4.6)
        return c, tn, i
    ok, okt, oki = sem('ok'); wn, wnt, wni = sem('warn'); bd, bdt, bdi = sem('bad')
    console = rgb(G['navy950']); cink = (255, 255, 255); cmuted = readable(mix(cink, console, 0.62), rgb(G['navy800']), 4.6)
    rows = [
        ('--tm-canvas', hexs(page)), ('--tm-surface', hexs(card)), ('--tm-sunken', hexs(sunk)), ('--tm-line', hexs(line)), ('--tm-line-strong', hexs(strong)), ('--tm-line-soft', hexs(mix(line, card, 0.6))),
        ('--tm-ink', hexs(ink)), ('--tm-muted', hexs(body)), ('--tm-faint', hexs(muted)),
        ('--tm-accent', hexs(act)), ('--tm-accent-ink', hexs(act_ink)), ('--tm-on-accent', hexs(on)), ('--tm-accent-tint', hexs(tint)), ('--tm-accent-tint-2', hexs(tint2)), ('--tm-accent-line', hexs(mix(act, card, 0.55))),
        ('--tm-ok', hexs(ok)), ('--tm-warn', hexs(wn)), ('--tm-bad', hexs(bd)), ('--tm-ok-tint', hexs(okt)), ('--tm-warn-tint', hexs(wnt)), ('--tm-bad-tint', hexs(bdt)),
        ('--tm-ok-ink', hexs(oki)), ('--tm-warn-ink', hexs(wni)), ('--tm-bad-ink', hexs(bdi)), ('--tm-warn-text', hexs(readable(wn, wnt, 5.5))),
        ('--tm-ok-line', hexs(mix(ok, card, 0.5))), ('--tm-warn-line', hexs(mix(wn, card, 0.5))), ('--tm-bad-line', hexs(mix(bd, card, 0.5))),
        ('--tm-console', G['navy950']), ('--tm-console-2', G['navy900']), ('--tm-console-3', G['navy800']), ('--tm-console-line', '#2a2e58'), ('--tm-console-ink', '#ffffff'), ('--tm-console-muted', hexs(cmuted)),
        ('--tm-hatch-1', hexs(mix(ink, card, 0.05))), ('--tm-hatch-2', hexs(card)), ('--tm-carry-1', hexs(mix(ink, card, 0.10))), ('--tm-carry-2', hexs(mix(ink, card, 0.04))),
        ('--tm-warn-hatch-1', hexs(mix(wn, card, 0.14))), ('--tm-warn-hatch-2', hexs(mix(wn, card, 0.05))),
        ('--tm-wash-promo', hexs(mix(rgb(G['pink']), card, 0.08))), ('--tm-wash-commercial', hexs(mix(rgb(G['amber']), card, 0.08))), ('--tm-wash-broll', hexs(mix(ink, card, 0.03))),
        ('--tm-handle', hexs(mix(ink, card, 0.35))), ('--tm-sep', hexs(card)),
    ]
    checks = [('ink on card', ink, card, 7), ('body on rows', body, sunk, 7), ('muted on rows', muted, sunk, 4.5), ('action on rows', act, sunk, 4.5), ('action on page', act, page, 4.5), ('text on action', on, act, 4.5),
              ('action ink on tint', act_ink, tint2, 4.5), ('ok ink', oki, okt, 4.5), ('warn ink', wni, wnt, 4.5), ('bad ink', bdi, sunk, 4.5), ('ink on page', ink, page, 7), ('muted on page', muted, page, 4.5), ('frame text', cmuted, rgb(G['navy800']), 4.5)]
    for name, a, b, want in checks:
        r = contrast(a, b); assert r >= want, '%s %s: %.2f < %s' % (t['scheme'], name, r, want)
    return rows, min(contrast(a, b) for _, a, b, _ in checks)

SEL = 'body.tm-skin-streamingidiot'
dark, dmin = tokens(DARK); light, lmin = tokens(LIGHT)
block = lambda rows: ' '.join('%s: %s;' % kv for kv in rows)
BRAND = 'linear-gradient(90deg, %s, %s 52%%, %s)' % (G['orange'], G['pink'], G['purple'])
css = ['''/* ==========================================================================
   The Streaming Idiot theme (Telemetry's default look).
   GENERATED by desktop/tools/make-si-skin.py from the Streaming Idiot style guide, v1.
   One dark navy stage with one bright signal: orange for actions, the orange-pink-purple
   gradient once per screen, Syne for headlines and Inter for everything else.
   On when <body> has class tm-skin-streamingidiot. It follows the Light / Dark / System switch:
   dark is the guide's dark theme, light is its light theme (navy frame, white reading areas).
   ========================================================================== */
@font-face { font-family: "Syne"; font-weight: 700; font-style: normal; font-display: swap; src: url("../vendor/syne/syne-latin-700-normal.woff2") format("woff2"); }
@font-face { font-family: "Syne"; font-weight: 800; font-style: normal; font-display: swap; src: url("../vendor/syne/syne-latin-800-normal.woff2") format("woff2"); }
''']
for w in (400, 500, 600, 700, 800):
    css.append('@font-face { font-family: "Inter"; font-weight: %d; font-style: normal; font-display: swap; src: url("../vendor/inter/inter-latin-%d-normal.woff2") format("woff2"); }' % (w, w))
css.append('')
css.append('/* dark (the guide\'s left half) */')
css.append('%s.tm-theme-dark { %s }' % (SEL, block(dark)))
css.append('@media (prefers-color-scheme: dark) { %s.tm-theme-system { %s } }' % (SEL, block(dark)))
css.append('/* light (the guide\'s right half) */')
css.append('%s.tm-theme-light { %s }' % (SEL, block(light)))
css.append('@media (prefers-color-scheme: light) { %s.tm-theme-system { %s } }' % (SEL, block(light)))
css.append('''
/* ---- shared by both halves ---- */
%(S)s {
    --tm-font: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    --tm-display: "Syne", "Inter", "Segoe UI", sans-serif;
    --tm-radius-sm: 8px; --tm-radius: 10px; --tm-radius-lg: 14px;
    /* the one gradient: the brand's orange to pink to purple */
    --tm-bars: %(BRAND)s;
    --tm-bar-yellow: %(amber)s; --tm-bar-cyan: %(orange)s; --tm-bar-magenta: %(pink)s;
    --tm-si-brand: %(BRAND)s;
}
/* The frame (side rail and top bar) is the navy header gradient in both halves. */
%(S)s .tm-topbar { background: linear-gradient(90deg, %(navy950)s, %(navy800)s); border-bottom-color: #2a2e58; }
%(S)s .tm-rail { background: %(navy950)s; }
%(S)s .tm-brand-mark i:nth-child(3) { background: %(purple)s; }
/* The page ground: navy with the faint lift the guide's pages have (dark); the light band colour (light). */
%(S)s.tm-theme-dark { background: radial-gradient(ellipse 110%% 70%% at 85%% -10%%, #1b2052, %(navy950)s 62%%) fixed; }
@media (prefers-color-scheme: dark) { %(S)s.tm-theme-system { background: radial-gradient(ellipse 110%% 70%% at 85%% -10%%, #1b2052, %(navy950)s 62%%) fixed; } }
html:has(> %(S)s) { background: var(--tm-canvas); }

/* Type. Syne is for headlines only; its oddness is the brand's wink. */
%(S)s .tm h1, %(S)s .tm-wordmark, %(S)s .tm .tm-coach-title, %(S)s .tm .tm-home-next h2, %(S)s .tm .tm-publish-head h2, %(S)s .tm .tm-set-channelbar h2 { font-family: var(--tm-display); font-weight: 800; letter-spacing: -0.02em; }
%(S)s .tm-toolbar h1, %(S)s .tm-sched-head h1 { font-size: 30px; line-height: 1.1; }
%(S)s .tm-wordmark { font-size: 18px; letter-spacing: -0.01em; position: relative; padding-bottom: 9px; }
%(S)s .tm-wordmark::after { content: "BY STREAMING IDIOT"; position: absolute; left: 0; bottom: -2px; font: 700 7.5px/1 "Inter", sans-serif; letter-spacing: .2em; color: #9591ac; white-space: nowrap; }
%(S)s .tm-box-head h3, %(S)s .tm-table th { font-weight: 700; }
/* Eyebrows: small orange capitals. */
%(S)s .tm-coach-kicker, %(S)s .tm-settings-nav-h, %(S)s .tm-skins legend, %(S)s .tm .tm-publish-h, %(S)s .tm .tm-home-h, %(S)s .tm-search-type { color: var(--tm-accent); font-weight: 700; letter-spacing: .12em; }

/* Buttons are pills: sentence case, Inter bold. Primary is the solid action fill; the rest are outlines. */
%(S)s .tm .tm-btn, %(S)s .tm .button-primary { border-radius: 999px; font-weight: 700; padding-left: 14px; padding-right: 14px; }
%(S)s .tm .tm-btn.is-small { padding-left: 11px; padding-right: 11px; }
%(S)s .tm-topbar .tm-btn { padding-left: 11px; padding-right: 11px; }
%(S)s .tm .tm-undo-btn:first-child { border-radius: 999px 0 0 999px; } %(S)s .tm .tm-undo-btn:last-child { border-radius: 0 999px 999px 0; }
%(S)s .tm .tm-btn.is-primary, %(S)s .tm .button-primary { box-shadow: none; border-color: transparent; }
%(S)s .tm .tm-btn.is-accent { background: transparent; border: 2px solid var(--tm-accent); color: var(--tm-ink); }
%(S)s .tm .tm-btn.is-accent:hover { background: var(--tm-accent-tint); color: var(--tm-ink); }
%(S)s .tm input:focus, %(S)s .tm select:focus, %(S)s .tm textarea:focus { border-color: var(--tm-accent); }
/* In the frame, buttons are the guide's dark-ground pills: outlined, white text; Save is the solid orange one. */
%(S)s .tm-topbar .tm-btn { background: rgba(255, 255, 255, .06); border-color: #3b3f60; color: #fff; }
%(S)s .tm-topbar .tm-btn:hover { border-color: %(signal)s; background: rgba(251, 146, 60, .12); color: #fff; }
%(S)s .tm-topbar .tm-btn.is-primary { background: %(signal)s; border-color: %(signal)s; color: %(navy900)s; }
%(S)s .tm-topbar .tm-btn.is-primary:hover { background: #fdba74; border-color: #fdba74; color: %(navy900)s; }
%(S)s .tm-rail-link[aria-current="page"] { box-shadow: inset 3px 0 0 %(signal)s; }
%(S)s .tm-rail-link[aria-current="page"] .dashicons { color: %(signal)s; }
/* Light half: the solid button is the navy pill, as on the website. */
%(S)s.tm-theme-light .tm-app-main > :not(.tm-topbar) .tm-btn.is-primary, %(S)s.tm-theme-light .tm-overlay .tm-btn.is-primary, %(S)s.tm-theme-light .tm-coach .tm-btn.is-primary { background: %(navy900)s; border-color: %(navy900)s; color: #fff; }
%(S)s.tm-theme-light .tm-app-main > :not(.tm-topbar) .tm-btn.is-primary:hover { background: %(navy800)s; }
@media (prefers-color-scheme: light) {
    %(S)s.tm-theme-system .tm-app-main > :not(.tm-topbar) .tm-btn.is-primary, %(S)s.tm-theme-system .tm-overlay .tm-btn.is-primary, %(S)s.tm-theme-system .tm-coach .tm-btn.is-primary { background: %(navy900)s; border-color: %(navy900)s; color: #fff; }
    %(S)s.tm-theme-system .tm-app-main > :not(.tm-topbar) .tm-btn.is-primary:hover { background: %(navy800)s; }
}

/* Cards: raised surface, 1px line. The gradient is kept to one place per screen (the strip along the top),
   so featured cards and the progress bar use the plain action colour. */
%(S)s .tm-home-next, %(S)s .tm-coach-card { border-left: 3px solid var(--tm-accent); }
%(S)s .tm-coach-bar span { background: var(--tm-accent); }
%(S)s .tm-skin-opt:has(input:checked), %(S)s .tm-wizard-choices label:has(input:checked) { border-color: var(--tm-accent); }
/* The Light / Dark / System switch works with this theme, so it is not dimmed. */
%(S)s .tm-theme { opacity: 1; }
''' % dict(G, S=SEL, BRAND=BRAND))
open(os.path.join(OUT, 'assets/css/telemetry-skin-si.css'), 'w', encoding='utf-8').write('\n'.join(css))
print('written; lowest text contrast: dark %.1f, light %.1f' % (dmin, lmin))
