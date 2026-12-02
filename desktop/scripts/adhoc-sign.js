'use strict';
/**
 * electron-builder afterPack hook (macOS only). There is no Apple Developer certificate, so the app is
 * signed "ad hoc": Apple Silicon Macs refuse to run code with no signature at all. The bundled PHP
 * binary is signed first (codesign --deep does not reach files in Resources), then the whole app.
 */
const { execFileSync } = require('child_process');
const path = require('path');
const fs = require('fs');

exports.default = async function (context) {
  if (context.electronPlatformName !== 'darwin') return;
  const appPath = path.join(context.appOutDir, context.packager.appInfo.productFilename + '.app');
  const php = path.join(appPath, 'Contents', 'Resources', 'runtime', 'php', 'php');
  const sign = (target, deep) => {
    const args = ['--force', '--sign', '-', '--timestamp=none'];
    if (deep) args.push('--deep');
    args.push(target);
    console.log('  • ad-hoc signing ' + path.basename(target));
    execFileSync('codesign', args, { stdio: 'inherit' });
  };
  if (fs.existsSync(php)) { fs.chmodSync(php, 0o755); sign(php, false); }
  else throw new Error('Bundled PHP missing at ' + php);
  sign(appPath, true);
  execFileSync('codesign', ['--verify', '--deep', '--strict', '--verbose=2', appPath], { stdio: 'inherit' });
};
