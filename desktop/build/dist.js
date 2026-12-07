// Builds the desktop apps into ./dist. Usage: node build/dist.js [win32-x64 darwin-arm64 darwin-x64 linux-x64]
const path = require('path'), fs = require('fs');
const { packager } = require('@electron/packager');
const root = path.join(__dirname, '..');
const targets = process.argv.slice(2).length ? process.argv.slice(2) : ['win32-x64', 'darwin-arm64', 'darwin-x64'];
(async () => {
  for (const t of targets) {
    const [platform, arch] = t.split('-');
    const phpDir = path.join(root, 'php', t);
    if (!fs.existsSync(phpDir)) throw new Error('Missing ' + phpDir + ' - run "npm run fetch-php" first.');
    const icon = path.join(root, 'build', 'icon');
    const out = await packager({
      dir: root, out: path.join(root, 'dist'), overwrite: true, platform, arch,
      name: 'Telemetry', appBundleId: 'app.telemetry.desktop', appCategoryType: 'public.app-category.video',
      icon: fs.existsSync(icon + '.png') ? icon : undefined, asar: true, prune: true,
      ignore: [/^\/app($|\/)/, /^\/php($|\/)/, /^\/php-dl($|\/)/, /^\/dist($|\/)/, /^\/build($|\/)/, /^\/tools($|\/)/, /^\/README/],
      extraResource: [path.join(root, 'app'), phpDir],
      // Mac signing and notarizing: only on a Mac, and only when the Apple details are in the environment
      // (see docs/Signing.md). Without them the app is built unsigned, as before.
      ...(platform === 'darwin' && process.platform === 'darwin' && process.env.APPLE_TEAM_ID ? {
        osxSign: { identity: process.env.APPLE_SIGN_IDENTITY || undefined, optionsForFile: () => ({ hardenedRuntime: true, entitlements: path.join(root, 'build', 'entitlements.mac.plist') }) },
        osxNotarize: process.env.APPLE_API_KEY
          ? { appleApiKey: process.env.APPLE_API_KEY, appleApiKeyId: process.env.APPLE_API_KEY_ID, appleApiIssuer: process.env.APPLE_API_ISSUER }
          : (process.env.APPLE_ID ? { appleId: process.env.APPLE_ID, appleIdPassword: process.env.APPLE_APP_PASSWORD, teamId: process.env.APPLE_TEAM_ID } : undefined),
      } : {}),
      afterCopyExtraResources: [(buildPath, v, p, a, done) => {
        // extraResource copies the folder under its own name (e.g. "win32-x64"); the app expects "php".
        const walk = (d) => { for (const f of fs.readdirSync(d)) { const full = path.join(d, f); if (f === t && fs.statSync(full).isDirectory()) { fs.renameSync(full, path.join(d, 'php')); return true; } if (fs.statSync(full).isDirectory() && walk(full)) return true; } return false; };
        walk(buildPath); done();
      }],
    });
    console.log('Built ' + out.join(', '));
  }
})().catch((e) => { console.error(e); process.exit(1); });
