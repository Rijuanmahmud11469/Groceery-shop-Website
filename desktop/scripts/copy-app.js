'use strict';
/** Copies the PHP app (without shop data, tests or the desktop folder) into desktop/php-app for packaging. */
const fs = require('fs');
const path = require('path');

const repo = path.resolve(__dirname, '..', '..');
const dest = path.resolve(__dirname, '..', 'php-app');
const include = ['index.php', 'router.php', 'automation.php', 'includes', 'pages', 'assets', 'docs'];

fs.rmSync(dest, { recursive: true, force: true });
fs.mkdirSync(dest, { recursive: true });
for (const item of include) {
  const src = path.join(repo, item);
  if (!fs.existsSync(src)) { console.error('Missing ' + item); process.exit(1); }
  fs.cpSync(src, path.join(dest, item), { recursive: true, filter: (f) => !/\.(sqlite|db|log)$/i.test(f) && !f.includes(path.sep + 'storage') });
}
console.log('PHP app copied to ' + dest);
