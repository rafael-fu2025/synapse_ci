'use strict';

// Real PHP views and production assets; only the HTTP transport is synthetic.
// Profile & Settings is strictly read-only and managed by MIS (no self-service photo/contact forms).
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const http = require('node:http');
const crypto = require('node:crypto');
const { once } = require('node:events');
const { spawnSync } = require('node:child_process');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '../..');
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aJ1sAAAAASUVORK5CYII=', 'base64');
const sessions = new Map(), rendered = new Map(), serverErrors = [];
let browser, server, origin;

function render(requestPath, state) {
  const fixture = {
    origin,
    path: requestPath,
    kind: state.kind,
    hasPhoto: false,
    contact: { emergency_contact_name: null, emergency_contact_phone: null, emergency_contact_relationship: null },
    csrfHash: state.csrfHash,
    successMessage: ''
  };
  const key = JSON.stringify(fixture);
  if (!rendered.has(key)) {
    const result = spawnSync('php', [path.join(root, 'tests/_support/render-profile-settings-fixture.php')], {
      cwd: root, input: key, encoding: 'utf8', timeout: 20000
    });
    assert.equal(result.status, 0, result.stderr || result.stdout);
    assert.doesNotMatch(result.stdout, /Fatal error|Warning:|Parse error|"code":\s*500/);
    assert.match(result.stdout, /<!doctype html>/i, 'The real fixture must render a complete app document');
    rendered.set(key, result.stdout);
  }
  return rendered.get(key);
}

function cookiesOf(req) {
  return Object.fromEntries((req.headers.cookie || '').split(';').filter(Boolean).map(item => {
    const index = item.indexOf('=');
    return [item.slice(0, index).trim(), item.slice(index + 1)];
  }));
}

before(async () => {
  let executablePath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || chromium.executablePath();
  if (!fs.existsSync(executablePath) && !process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH) {
    const cache = process.env.PLAYWRIGHT_BROWSERS_PATH || (process.platform === 'win32'
      ? path.join(process.env.LOCALAPPDATA || path.join(os.homedir(), 'AppData/Local'), 'ms-playwright')
      : process.platform === 'darwin' ? path.join(os.homedir(), 'Library/Caches/ms-playwright')
        : path.join(process.env.XDG_CACHE_HOME || path.join(os.homedir(), '.cache'), 'ms-playwright'));
    if (fs.existsSync(cache)) executablePath = fs.readdirSync(cache).filter(name => /^chromium-\d+$/.test(name))
      .sort((a, b) => Number(b.split('-')[1]) - Number(a.split('-')[1]))
      .flatMap(name => ['chrome-win64/chrome.exe', 'chrome-win/chrome.exe', 'chrome-linux/chrome', 'chrome-linux64/chrome', 'chrome-mac/Chromium.app/Contents/MacOS/Chromium', 'chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing']
        .map(relative => path.join(cache, name, relative))).find(file => fs.existsSync(file));
  }
  assert.ok(executablePath && fs.existsSync(executablePath), 'An installed Playwright Chromium runtime is required; set PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH if necessary');

  server = http.createServer(async (req, res) => {
    try {
      const url = new URL(req.url, origin);
      const state = sessions.get(cookiesOf(req).fixtureSession);
      if (['/portal/settings', '/portal/announcements', '/portal'].includes(url.pathname)) {
        assert.ok(state, 'A per-context synthetic session is required');
        state.reads.push({ path: url.pathname, search: url.search, headers: req.headers });
        if (!res.destroyed) {
          res.writeHead(200, { 'Content-Type': 'text/html', 'Cache-Control': 'no-store' }).end(render(url.pathname + url.search, state));
        }
        return;
      }
      if (['/portal/settings/photo', '/account/photo'].includes(url.pathname)) {
        res.writeHead(200, { 'Content-Type': 'image/png', 'Cache-Control': 'private, no-store', 'X-Content-Type-Options': 'nosniff' }).end(png);
        return;
      }
      if (url.pathname === '/notifications') {
        res.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify({ success: true, notifications: [], unread_count: 0 }));
        return;
      }
      if (url.pathname === '/portal/queue') {
        res.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify({ success: true, active: false, tickets: [] }));
        return;
      }
      if (url.pathname.startsWith('/favicon')) {
        res.writeHead(204).end();
        return;
      }
      if (!url.pathname.startsWith('/assets/')) { res.writeHead(404).end(); return; }
      const file = path.resolve(root, 'public', '.' + decodeURIComponent(url.pathname));
      if (!file.startsWith(path.join(root, 'public/assets') + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile()) { res.writeHead(404).end(); return; }
      const type = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff' }[path.extname(file)] || 'application/octet-stream';
      res.writeHead(200, { 'Content-Type': type }).end(fs.readFileSync(file));
    } catch (error) {
      serverErrors.push(error.message);
      if (!res.headersSent) res.writeHead(500);
      res.end(String(error.stack));
    }
  });
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  origin = `http://127.0.0.1:${server.address().port}`;
  browser = await chromium.launch({ headless: true, executablePath, timeout: 20000 });
}, { timeout: 40000 });

after(async () => {
  try { await browser?.close(); }
  finally {
    if (server?.listening) {
      server.closeAllConnections();
      await new Promise(resolve => server.close(resolve));
    }
  }
  assert.deepEqual(serverErrors, [], 'No PHP fixture or synthetic receiver errors');
});

async function withSession(t, { kind = 'student', theme = 'light', viewport = { width: 1280, height: 900 }, start = '/portal' } = {}, callback) {
  const id = crypto.randomBytes(12).toString('hex');
  const state = { id, kind, csrfHash: crypto.randomBytes(16).toString('hex'), reads: [] };
  sessions.set(id, state);
  const context = await browser.newContext({ viewport });
  await context.addCookies([{ name: 'fixtureSession', value: id, url: origin }]);
  await context.addInitScript(mode => {
    window.localStorage.setItem('synapse.theme', mode);
    if (document.documentElement) document.documentElement.dataset.theme = mode;
  }, theme);
  const page = await context.newPage();
  page.setDefaultTimeout(6000);
  const errors = [], documents = [];
  page.on('pageerror', error => errors.push(`pageerror: ${error.message}`));
  page.on('console', msg => { if (msg.type() === 'error') errors.push(`console: ${msg.text()}`); });
  page.on('request', req => { if (req.isNavigationRequest() && req.frame() === page.mainFrame()) documents.push(req.url()); });
  try {
    await page.goto(origin + start, { waitUntil: 'load' });
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    await callback({ page, state, documents });
    assert.deepEqual(errors, [], 'Zero console or runtime errors during profile settings flows');
  } finally {
    await context.close();
    sessions.delete(id);
  }
}

async function assertNoProfileModal(page) {
  assert.equal(await page.locator('#appFormModal').count(), 0);
  assert.equal(await page.locator('#main [data-app-modal-close], #main [data-modal-error]').count(), 0);
  assert.equal(await page.locator('.modal-backdrop').count(), 0);
  assert.equal(await page.locator('body').evaluate(body => body.classList.contains('modal-open')), false);
}

async function assertSettingsPage(page, { kind = 'student' } = {}) {
  assert.equal(new URL(page.url()).pathname, '/portal/settings');
  assert.equal(await page.locator('#main h1').count(), 1);
  assert.match(await page.locator('#main h1').innerText(), /^(Student|Employee) Health Portal$/);
  assert.equal(await page.locator('#portal-workspace-pane[data-active-pane="settings"]').count(), 1);
  assert.equal(await page.locator('#portal-workspace-pane .portal-workspace-title').innerText(), 'Profile & Settings');
  assert.equal(await page.locator('#main [data-profile-settings]').count(), 1);

  const panelOk = await page.locator('[data-profile-settings]').evaluate(panel => {
    const title = panel.querySelector('#profileAccountTitle');
    const avatar = panel.querySelector('img.ps-avatar-img');
    const scope = panel.querySelector('.ps-band-scope');
    return Boolean(
      title &&
      avatar &&
      avatar.getAttribute('src')?.startsWith('data:image/svg+xml') &&
      scope && scope.textContent.includes('Managed by MIS') &&
      !panel.closest('[role="dialog"], .modal') &&
      panel.querySelectorAll('form').length === 0
    );
  });
  assert.equal(panelOk, true, 'Settings panel renders strictly read-only MIS-managed profile without edit forms or modal wrappers');

  const expectedHeading = kind === 'employee' ? 'Employee information' : 'Student information';
  assert.equal(await page.locator('#profileAccountTitle').innerText(), expectedHeading);

  const back = page.locator('#portal-workspace-pane .portal-workspace-actions')
    .getByRole('link', { name: 'Back to Dashboard', exact: true });
  assert.equal(new URL(await back.getAttribute('href'), origin).href, origin + '/portal');
  assert.equal(await back.getAttribute('data-app-modal-close'), null);
  await assertNoProfileModal(page);
}

async function rememberShell(page) {
  await page.evaluate(() => {
    window.fixtureShell = {
      main: document.getElementById('main'),
      header: document.querySelector('header.header'),
      sidebar: document.querySelector('.sidebar'),
      pane: document.getElementById('portal-workspace-pane'),
      profile: document.querySelector('.portal-profile-card'),
      dock: document.querySelector('.portal-app-dock'),
      content: document.getElementById('portal-workspace-pane')?.firstElementChild,
    };
  });
}

async function assertSoftSwap(page, documents, documentCount) {
  assert.equal(documents.length, documentCount, 'Eligible entry must not request a new browser document');
  assert.equal(await page.evaluate(() => Boolean(
    window.fixtureShell &&
    window.fixtureShell.main === document.getElementById('main') &&
    window.fixtureShell.pane === document.getElementById('portal-workspace-pane') &&
    window.fixtureShell.profile === document.querySelector('.portal-profile-card') &&
    window.fixtureShell.dock === document.querySelector('.portal-app-dock') &&
    window.fixtureShell.content !== document.getElementById('portal-workspace-pane')?.firstElementChild &&
    window.fixtureShell.header === document.querySelector('header.header') &&
    window.fixtureShell.sidebar === document.querySelector('.sidebar')
  )), true, 'Only pane children are replaced; the unified shell stays alive');
  assert.equal(await page.evaluate(() => document.getElementById('portal-workspace-pane')?.contains(document.activeElement)), true,
    'Pane navigation focuses its incoming heading, not the persistent Portal H1');
}

async function entryLink(page, source) {
  if (source === 'account') await page.locator('.user-trigger').click();
  const link = source === 'account'
    ? page.locator('.user-menu a[href$="/portal/settings"]')
    : page.locator('.sidebar-nav a[href$="/portal/settings"]');
  assert.equal(await link.count(), 1);
  if (source === 'sidebar' && (await link.boundingBox())?.x < 0) await page.locator('.sidebar-toggle').click();
  for (const attribute of ['data-app-modal-open', 'data-app-modal-close', 'data-bs-toggle', 'data-bs-target']) {
    assert.equal(await link.getAttribute(attribute), null, `${source} entry is an ordinary link`);
  }
  if (source === 'account') assert.notEqual(await link.getAttribute('data-navigation'), null);
  return link;
}

for (const kind of ['student', 'employee']) {
  for (const [label, start] of [['direct GET', '/portal/settings'], ['direct fragment=1 GET', '/portal/settings?fragment=1']]) {
    test(`${kind} ${label} hydrates one read-only MIS settings pane with a fixed portal action`, async t => {
      await withSession(t, { kind, start }, async ({ page }) => {
        await assertSettingsPage(page, { kind });
        const ledgerText = await page.locator('[data-profile-settings] .ps-ledger').innerText();
        assert.match(ledgerText, /University ID/);
        assert.match(ledgerText, /University email/);
        if (kind === 'employee') {
          assert.match(ledgerText, /Department/);
          assert.match(ledgerText, /Position/);
        } else {
          assert.match(ledgerText, /Program \/ Course/);
          assert.match(ledgerText, /Year level/);
        }
      });
    });
  }
}

for (const source of ['account', 'sidebar']) {
  test(`${source} entry replaces the pane, changes URL/history and focuses its title without a profile modal`, async t => {
    await withSession(t, { start: '/portal' }, async ({ page, documents }) => {
      const initialDocuments = documents.length;
      await rememberShell(page);
      const link = await entryLink(page, source);
      const response = page.waitForResponse(res => new URL(res.url()).pathname === '/portal/settings' && res.request().method() === 'GET');
      await link.click();
      await response;
      await page.locator('#portal-workspace-pane [data-profile-settings]').waitFor();
      await assertSettingsPage(page, { kind: 'student' });
      await assertSoftSwap(page, documents, initialDocuments);

      if (source === 'account') await page.locator('.user-trigger').click();
      const backResponse = page.waitForResponse(res => new URL(res.url()).pathname === '/portal' && res.request().method() === 'GET');
      await page.locator('#portal-workspace-pane .portal-workspace-actions').getByRole('link', { name: 'Back to Dashboard', exact: true }).click();
      await backResponse;
      await page.locator('#portal-workspace-pane[data-active-pane="dashboard"]').waitFor();
      assert.equal(await page.locator('[data-profile-settings]').count(), 0);
      assert.equal(documents.length, initialDocuments);
    });
  });
}

for (const [kind, theme, viewport] of [
  ['student', 'light', { width: 1280, height: 900 }],
  ['student', 'dark', { width: 390, height: 844 }],
  ['employee', 'light', { width: 1280, height: 900 }],
  ['employee', 'dark', { width: 390, height: 844 }],
]) {
  test(`${kind} ${theme} ${viewport.width < 500 ? 'narrow' : 'desktop'} settings keeps accessible MIS sections and safe initials avatar`, async t => {
    await withSession(t, { kind, theme, viewport, start: '/portal/settings' }, async ({ page }) => {
      await assertSettingsPage(page, { kind });
      const avatarOk = await page.locator('[data-profile-settings] img.ps-avatar-img').evaluate(img =>
        img.complete && img.naturalWidth > 0 && img.naturalHeight > 0
      );
      assert.equal(avatarOk, true, 'Initials SVG avatar renders with non-zero intrinsic dimensions');
    });
  });
}
