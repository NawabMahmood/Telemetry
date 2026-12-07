// Draws build/splash.bmp: the still picture the portable program shows while it unpacks itself,
// before the app (and its live start-up window) can run. Made from splash.html so the two match.
//   node tools/make-splash.js      (needs playwright and python3 with Pillow)
const path = require('path'), { execFileSync } = require('child_process');
const { chromium } = require('playwright');
(async () => {
  const root = path.join(__dirname, '..'), png = path.join(root, 'build', 'splash.png');
  const fonts = require('url').pathToFileURL(path.join(root, '..', 'plugin', 'assets', 'vendor')).href;
  const b = await chromium.launch(), p = await b.newPage({ viewport: { width: 520, height: 320 } });
  await p.goto(require('url').pathToFileURL(path.join(root, 'splash.html')).href + '?v=&fonts=' + encodeURIComponent(fonts));
  await p.addStyleTag({ content: '.track, #pct, #ver { visibility: hidden !important; }' });
  await p.evaluate(() => document.fonts.ready); await p.waitForTimeout(300);
  await p.evaluate(() => { document.getElementById('step').textContent = 'Getting ready…'; });
  await p.screenshot({ path: png }); await b.close();
  execFileSync('python3', ['-c', 'import sys;from PIL import Image;Image.open(sys.argv[1]).convert("RGB").save(sys.argv[2])', png, path.join(root, 'build', 'splash.bmp')]);
  require('fs').unlinkSync(png); console.log('build/splash.bmp written');
})();
