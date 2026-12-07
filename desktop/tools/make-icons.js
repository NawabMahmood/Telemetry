// Renders desktop/build/icon.svg and icon-small.svg into icon.png, icon.ico and icon.icns.
//   node desktop/tools/make-icons.js          (needs Playwright with Chromium, used only to draw the SVGs)
// Sizes up to 32 px use the simplified drawing, as StreamScope does, so the icon stays clear on a taskbar.
const { chromium } = require('playwright'); const fs = require('fs'); const path = require('path');
const dir = path.join(__dirname, '..', 'build');
const big = fs.readFileSync(path.join(dir, 'icon.svg'), 'utf8'), small = fs.readFileSync(path.join(dir, 'icon-small.svg'), 'utf8');
(async () => {
  const b = await chromium.launch(); const png = {};
  for (const n of [16, 24, 32, 48, 64, 128, 256, 512, 1024]) {
    const p = await b.newPage({ viewport: { width: n, height: n } });
    await p.setContent(`<body style="margin:0;background:transparent"><div style="width:${n}px;height:${n}px">${(n <= 32 ? small : big).replace('<svg ', `<svg width="${n}" height="${n}" `)}</div></body>`);
    png[n] = await p.screenshot({ omitBackground: true }); await p.close();
  }
  await b.close();
  fs.writeFileSync(path.join(dir, 'icon.png'), png[1024]);
  const ico = [16, 24, 32, 48, 64, 128, 256]; const head = Buffer.alloc(6 + 16 * ico.length); head.writeUInt16LE(1, 2); head.writeUInt16LE(ico.length, 4); let off = head.length;
  ico.forEach((n, i) => { const e = 6 + 16 * i; head[e] = n % 256; head[e + 1] = n % 256; head.writeUInt16LE(1, e + 4); head.writeUInt16LE(32, e + 6); head.writeUInt32LE(png[n].length, e + 8); head.writeUInt32LE(off, e + 12); off += png[n].length; });
  fs.writeFileSync(path.join(dir, 'icon.ico'), Buffer.concat([head, ...ico.map((n) => png[n])]));
  const types = { ic07: 128, ic08: 256, ic09: 512, ic10: 1024, ic11: 32, ic12: 64, ic13: 256, ic14: 512 }; const parts = [];
  for (const [t, n] of Object.entries(types)) { const h = Buffer.alloc(8); h.write(t, 0, 'ascii'); h.writeUInt32BE(png[n].length + 8, 4); parts.push(h, png[n]); }
  const body = Buffer.concat(parts); const h = Buffer.alloc(8); h.write('icns', 0, 'ascii'); h.writeUInt32BE(body.length + 8, 4); fs.writeFileSync(path.join(dir, 'icon.icns'), Buffer.concat([h, body]));
  // A side-by-side preview at real sizes, to judge it by eye.
  const pv = await (await chromium.launch()).newPage({ viewport: { width: 760, height: 330 } });
  const uri = (buf) => 'data:image/png;base64,' + buf.toString('base64');
  await pv.setContent(`<body style="margin:0;font:13px system-ui;color:#fff"><div style="display:flex"><div style="background:#f3f3f3;color:#111;padding:20px;flex:1">${[256, 64, 48, 32, 24, 16].map((n) => `<img src="${uri(png[n])}" width="${n}" height="${n}" style="margin-right:14px;vertical-align:bottom">`).join('')}<p>on a light desktop</p></div></div><div style="background:#1c1c1e;padding:20px">${[64, 48, 32, 24, 16].map((n) => `<img src="${uri(png[n])}" width="${n}" height="${n}" style="margin-right:14px;vertical-align:bottom">`).join('')}<span style="margin-left:10px">on a dark taskbar</span></div></body>`);
  await pv.screenshot({ path: process.argv[2] || path.join(dir, 'icon-preview.png') }); await pv.context().browser().close();
  console.log('icons written');
})();
