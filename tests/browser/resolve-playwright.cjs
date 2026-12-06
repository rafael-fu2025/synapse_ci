'use strict';

const fs = require('node:fs');
const path = require('node:path');

const browserDir = __dirname;
const repoRoot = path.resolve(browserDir, '../..');

/**
 * Resolves the single locked Playwright package (`tests/browser/package-lock.json`, v1.58.2)
 * first, falling back to `writable/widget-test-tools` only when `tests/browser/node_modules`
 * has not been installed locally. Eliminates Playwright version skew (Appendix A).
 */
function resolvePlaywrightPath(subpath = '') {
  const candidates = [
    path.join(browserDir, 'node_modules', 'playwright'),
    path.join(repoRoot, 'writable', 'widget-test-tools', 'node_modules', 'playwright'),
  ];
  for (const base of candidates) {
    if (fs.existsSync(path.join(base, 'package.json'))) {
      return subpath ? path.join(base, subpath) : base;
    }
  }
  throw new Error('Playwright is not installed. Run `npm ci --prefix tests/browser`.');
}

function loadPlaywright(subpath = '') {
  return require(resolvePlaywrightPath(subpath));
}

module.exports = {
  resolvePlaywrightPath,
  loadPlaywright,
};
