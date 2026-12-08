'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');

function localPlaywright() {
  const candidates = [
    path.join(root, 'tests/browser/node_modules/playwright'),
    require('../browser/resolve-playwright.cjs').resolvePlaywrightPath(),
  ];
  const installed = candidates.find(candidate => fs.existsSync(path.join(candidate, 'package.json')));
  assert.ok(installed, 'Installed local Playwright is required; no packages are installed');
  return require(installed);
}

function installedChromium(chromium) {
  if (fs.existsSync(chromium.executablePath())) return chromium.executablePath();
  const cache = process.env.PLAYWRIGHT_BROWSERS_PATH || (process.platform === 'win32'
    ? path.join(os.homedir(), 'AppData/Local/ms-playwright')
    : path.join(os.homedir(), '.cache/ms-playwright'));
  const installed = fs.existsSync(cache)
    ? fs.readdirSync(cache)
      .filter(name => /^chromium-\d+$/.test(name))
      .sort((a, b) => Number(b.split('-')[1]) - Number(a.split('-')[1]))
      .flatMap(name => [
        'chrome-win64/chrome.exe',
        'chrome-win/chrome.exe',
        'chrome-linux/chrome',
        'chrome-linux64/chrome',
        'chrome-mac/Chromium.app/Contents/MacOS/Chromium',
      ].map(file => path.join(cache, name, file)))
      .find(file => fs.existsSync(file))
    : null;
  assert.ok(installed, `Existing Chromium required at ${cache}; this harness never downloads browsers`);
  return installed;
}

module.exports = { localPlaywright, installedChromium };
