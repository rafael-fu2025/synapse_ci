'use strict';

// Shared offline Playwright + HTTP fixture harness for Guidance browser tests.
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { once } = require('node:events');
const { spawnSync } = require('node:child_process');

const root = path.resolve(__dirname, '../..');
const { chromium } = require('../browser/resolve-playwright.cjs').loadPlaywright();

const MIME_TYPES = {
  '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.svg': 'image/svg+xml',
  '.ico': 'image/x-icon',
  '.woff2': 'font/woff2',
  '.woff': 'font/woff',
  '.ttf': 'font/ttf',
  '.json': 'application/json; charset=utf-8',
};

function resolveChromiumPath() {
  let executablePath = chromium.executablePath();
  if (fs.existsSync(executablePath)) return executablePath;
  const dir = path.join(os.homedir(), 'AppData/Local/ms-playwright');
  const found = fs.readdirSync(dir)
    .filter(n => /^chromium-\d+$/.test(n))
    .sort((a, b) => Number(b.split('-')[1]) - Number(a.split('-')[1]))
    .map(n => path.join(dir, n, 'chrome-win64/chrome.exe'))
    .find(p => fs.existsSync(p));
  assert.ok(found, 'Playwright Chromium executable not found');
  return found;
}

function createHarness(routeHandler) {
  let browser, server, origin;
  const renderCache = new Map();
  const assetCache = new Map();

  function renderScreen(screen, params = {}, reqPath = '/' + screen) {
    const cacheKey = JSON.stringify([screen, params, reqPath]);
    if (renderCache.has(cacheKey)) return renderCache.get(cacheKey);
    const result = spawnSync('php', ['tests/_support/render-guidance-screens-fixture.php'], {
      cwd: root,
      input: JSON.stringify({ origin, screen, params, path: reqPath }),
      encoding: 'utf8',
      timeout: 15000,
    });
    assert.equal(result.status, 0, result.stderr || `Fixture render failed for ${screen}`);
    assert.doesNotMatch(
      result.stdout,
      /Fatal error|Warning:|Notice:|Deprecated:|Parse error|"code": 500/,
      `PHP error detected while rendering ${screen}`
    );
    const capture = `<script>window.fixtureSubmissions=window.fixtureSubmissions||[];document.addEventListener('submit',event=>{if(event.target.dataset&&event.target.dataset.allowSubmit==='1')return;event.preventDefault();window.fixtureSubmissions.push({action:new URL(event.target.action,window.location.origin).pathname,fields:Array.from(new FormData(event.target,event.submitter).entries())});},true);</script>`;
    const html = result.stdout.includes('</body>')
      ? result.stdout.replace('</body>', capture + '</body>')
      : result.stdout + capture;
    renderCache.set(cacheKey, html);
    return html;
  }

  async function start() {
    server = http.createServer(async (req, res) => {
      try {
        const url = new URL(req.url, 'http://localhost');
        if (req.method === 'POST' && url.pathname === '/realtime/ticket') {
          res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
          res.end(JSON.stringify({ enabled: false }));
          return;
        }
        if (req.method === 'GET' && url.pathname === '/notifications') {
          res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
          res.end(JSON.stringify({ items: [], unread_count: 0 }));
          return;
        }
        if (req.method === 'GET' && url.pathname === '/portal/queue') {
          res.writeHead(200, {
            'Content-Type': 'application/json; charset=utf-8',
            'Cache-Control': 'private, no-store',
          });
          res.end(JSON.stringify({ date: '2026-11-20', tickets: [] }));
          return;
        }
        if (routeHandler) {
          const handled = await routeHandler({ req, res, url, origin, renderScreen });
          if (handled || res.writableEnded) return;
        }
        if (req.method !== 'GET') {
          if (!res.headersSent && !res.writableEnded) {
            res.writeHead(405).end();
          }
          return;
        }
        if (url.pathname === '/guidance/cases/10/photo') {
          res.writeHead(200, { 'Content-Type': 'image/svg+xml' });
          res.end('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128"><text x="32" y="72">MC</text></svg>');
          return;
        }
        const dir = path.join(root, 'public');
        const file = path.resolve(dir, '.' + decodeURIComponent(url.pathname));
        if (!file.startsWith(dir + path.sep)) {
          res.writeHead(403).end();
          return;
        }
        const type = MIME_TYPES[path.extname(file).toLowerCase()] || 'application/octet-stream';
        const cached = assetCache.get(file);
        if (cached) {
          res.writeHead(200, { 'Content-Type': type, 'Cache-Control': 'public, max-age=3600' }).end(cached);
          return;
        }
        fs.readFile(file, (error, data) => {
          if (res.headersSent || res.writableEnded) return;
          if (error) {
            res.writeHead(404).end();
            return;
          }
          assetCache.set(file, data);
          res.writeHead(200, { 'Content-Type': type, 'Cache-Control': 'public, max-age=3600' }).end(data);
        });
      } catch (err) {
        if (!res.headersSent && !res.writableEnded) {
          res.writeHead(500).end(err.message);
        }
      }
    });
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({
      headless: true,
      executablePath: resolveChromiumPath(),
      timeout: 25000,
    });
  }

  async function stop() {
    try {
      await browser?.close();
    } finally {
      if (server?.listening) {
        server.closeAllConnections();
        await new Promise(resolve => server.close(resolve));
      }
    }
  }

  async function openPage(t, routePath, { theme = 'light', mobile = false, waitReady = null } = {}) {
    const viewport = mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 };
    const context = await browser.newContext({ viewport });
    await context.addInitScript(mode => {
      localStorage.setItem('na-dark-mode', mode === 'dark' ? '1' : '0');
    }, theme);
    await context.route('**/*', route => {
      const reqUrl = new URL(route.request().url());
      if (reqUrl.origin === origin) return route.continue();
      if (reqUrl.hostname === 'fonts.googleapis.com') {
        return route.fulfill({ status: 200, contentType: 'text/css', body: '' });
      }
      if (reqUrl.hostname === 'fonts.gstatic.com') {
        return route.fulfill({ status: 204, body: '' });
      }
      return route.abort();
    });

    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    page.setDefaultNavigationTimeout(30000);

    const pageErrors = [];
    const consoleErrors = [];
    const failedOriginAssets = [];
    page.on('pageerror', err => pageErrors.push(err.message));
    page.on('console', msg => {
      if (msg.type() === 'error') {
        consoleErrors.push(msg.text());
      }
    });
    page.on('response', response => {
      const resUrl = response.url();
      if (resUrl.startsWith(origin) && response.status() >= 400) {
        const url = new URL(resUrl);
        failedOriginAssets.push(`${response.status()} ${url.pathname}${url.search}`);
      }
    });

    t.after(async () => {
      await context.close();
      assert.deepEqual(pageErrors, [], `Unexpected pageerror(s) on ${routePath} (${theme} ${mobile ? 'mobile' : 'desktop'})`);
      assert.deepEqual(failedOriginAssets, [], `Failed local request(s) on ${routePath} (${theme} ${mobile ? 'mobile' : 'desktop'})`);
      assert.deepEqual(consoleErrors, [], `Unexpected console.error(s) on ${routePath} (${theme} ${mobile ? 'mobile' : 'desktop'})`);
    });

    await page.goto(origin + routePath, { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() => document.readyState === 'complete');
    if (waitReady) {
      await page.waitForFunction(waitReady);
    }
    const appliedTheme = await page.locator('html').getAttribute('data-theme');
    assert.equal(appliedTheme, theme, `Expected data-theme="${theme}" on ${routePath}`);
    return page;
  }

  async function assertNoHorizontalOverflow(page, label = '') {
    const metrics = await page.evaluate(() => ({
      clientWidth: document.documentElement.clientWidth,
      scrollWidth: document.documentElement.scrollWidth,
    }));
    assert.ok(
      metrics.scrollWidth <= metrics.clientWidth + 1,
      `Horizontal overflow on ${label}: scrollWidth=${metrics.scrollWidth} > clientWidth=${metrics.clientWidth}`
    );
  }

  return {
    start,
    stop,
    openPage,
    assertNoHorizontalOverflow,
    getOrigin: () => origin,
  };
}

module.exports = { createHarness };
