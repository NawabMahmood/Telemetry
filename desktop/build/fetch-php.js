// Downloads the PHP runtimes (static builds published by the NativePHP project) into ./php/<platform>-<arch>/.
const fs = require('fs'), path = require('path'), https = require('https');
const extract = require('extract-zip');
const VER = process.env.PHP_VERSION || '8.3';
const TARGETS = { 'win32-x64': 'win/x64', 'darwin-arm64': 'mac/arm64', 'darwin-x64': 'mac/x64', 'linux-x64': 'linux/x64' };
const want = process.argv.slice(2).length ? process.argv.slice(2) : Object.keys(TARGETS);
function get(url, file) {
  return new Promise((resolve, reject) => {
    https.get(url, (r) => {
      if (r.statusCode >= 300 && r.statusCode < 400 && r.headers.location) return resolve(get(r.headers.location, file));
      if (r.statusCode !== 200) return reject(new Error(url + ' -> HTTP ' + r.statusCode));
      const out = fs.createWriteStream(file); r.pipe(out); out.on('finish', () => out.close(resolve));
    }).on('error', reject);
  });
}
(async () => {
  for (const t of want) {
    if (!TARGETS[t]) throw new Error('Unknown target ' + t);
    const dir = path.join(__dirname, '..', 'php', t); fs.mkdirSync(dir, { recursive: true });
    const zip = path.join(dir, 'php.zip');
    await get('https://raw.githubusercontent.com/NativePHP/php-bin/main/bin/' + TARGETS[t] + '/php-' + VER + '.zip', zip);
    await extract(zip, { dir }); fs.unlinkSync(zip);
    if (!t.startsWith('win32')) fs.chmodSync(path.join(dir, 'php'), 0o755);
    console.log(t + ': ' + fs.readdirSync(dir).join(', '));
  }
})().catch((e) => { console.error(e.message); process.exit(1); });
