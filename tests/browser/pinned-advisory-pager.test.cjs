'use strict';
// Verifies pinned advisory per-department pager cycling, active-slide dismissal, mark-as-read sync, and reload promotion.
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const { chromium } = require('./resolve-playwright.cjs').loadPlaywright();

let server;
let browser;
let origin;

const fixtureHtml = `<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <link rel="icon" href="data:,">
  <style>
    .portal-advisory-link[hidden], .portal-advisory-pager[hidden] { display: none !important; }
    .portal-advisory-banner { display: flex; align-items: center; }
    .portal-advisory-slides { flex: 1 1 auto; }
    .portal-advisory-link { display: flex; align-items: center; gap: 8px; }
  </style>
</head>
<body data-user-id="77" data-tenant-id="1">
  <main id="main">
    <div class="portal-advisory-stack" data-pinned-advisories>
      <div class="alert portal-advisory-banner portal-advisory-banner--clinic"
           role="region" aria-label="Clinic advisory"
           data-advisory-group="clinic" data-advisory-index="0" data-banner-dismiss="off">
        <div class="portal-advisory-slides">
          <a href="#c1" class="portal-advisory-link" data-advisory-slide data-banner-id="pinned-advisory-101">Clinic Notice 1</a>
          <a href="#c2" class="portal-advisory-link" data-advisory-slide data-banner-id="pinned-advisory-102" hidden>Clinic Notice 2</a>
          <a href="#c3" class="portal-advisory-link" data-advisory-slide data-banner-id="pinned-advisory-103" hidden>Clinic Notice 3</a>
        </div>
        <div class="portal-advisory-controls">
          <div class="portal-advisory-pager" data-advisory-pager>
            <button type="button" data-advisory-prev aria-label="Previous Clinic advisory">&lt;</button>
            <span data-advisory-counter>1/3</span>
            <button type="button" data-advisory-next aria-label="Next Clinic advisory">&gt;</button>
          </div>
          <button type="button" class="btn-close" data-advisory-dismiss-active aria-label="Dismiss Clinic advisory"></button>
        </div>
      </div>

      <div class="alert portal-advisory-banner portal-advisory-banner--guidance"
           role="region" aria-label="Guidance advisory"
           data-advisory-group="guidance" data-advisory-index="0" data-banner-dismiss="off">
        <div class="portal-advisory-slides">
          <a href="#g1" class="portal-advisory-link" data-advisory-slide data-banner-id="pinned-advisory-201">Guidance Notice 1</a>
          <a href="#g2" class="portal-advisory-link" data-advisory-slide data-banner-id="pinned-advisory-202" hidden>Guidance Notice 2</a>
        </div>
        <div class="portal-advisory-controls">
          <div class="portal-advisory-pager" data-advisory-pager>
            <button type="button" data-advisory-prev aria-label="Previous Guidance advisory">&lt;</button>
            <span data-advisory-counter>1/2</span>
            <button type="button" data-advisory-next aria-label="Next Guidance advisory">&gt;</button>
          </div>
          <button type="button" class="btn-close" data-advisory-dismiss-active aria-label="Dismiss Guidance advisory"></button>
        </div>
      </div>
    </div>

    <form id="readForm" data-advisory-read-id="201" action="#read">
      <button type="submit">Mark Guidance 1 Read</button>
    </form>
  </main>
  <script src="/assets/js/banner-dismiss.js"></script>
</body>
</html>`;

before(async () => {
  server = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://localhost');
    if (url.pathname === '/fixture') {
      res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
      return res.end(fixtureHtml);
    }
    const file = path.join(root, 'public', url.pathname);
    if (file.startsWith(path.join(root, 'public')) && fs.existsSync(file) && fs.statSync(file).isFile()) {
      res.writeHead(200, { 'Content-Type': 'text/javascript; charset=utf-8' });
      return fs.createReadStream(file).pipe(res);
    }
    res.writeHead(404).end();
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  origin = `http://127.0.0.1:${server.address().port}`;
  let executablePath = chromium.executablePath();
  if (!fs.existsSync(executablePath)) executablePath = undefined;
  browser = await chromium.launch({ headless: true, ...(executablePath ? { executablePath } : {}) });
});

after(async () => {
  if (browser) await browser.close();
  if (server) await new Promise(resolve => server.close(resolve));
});

test('per-department advisory pager cycles, promotes on dismiss/read, and persists across reload', async () => {
  const context = await browser.newContext();
  const page = await context.newPage();
  await page.goto(`${origin}/fixture`, { waitUntil: 'networkidle' });

  // Prevent real form navigation while still letting capture-phase submit listener run.
  await page.evaluate(() => {
    document.getElementById('readForm').addEventListener('submit', e => e.preventDefault());
  });

  const clinic = page.locator('[data-advisory-group="clinic"]');
  const guidance = page.locator('[data-advisory-group="guidance"]');

  assert.equal(await page.locator('[data-advisory-group]').count(), 2);
  assert.equal((await clinic.locator('[data-advisory-slide]:not([hidden])').innerText()).trim(), 'Clinic Notice 1');
  assert.equal((await clinic.locator('[data-advisory-counter]').innerText()).trim(), '1/3');

  // Cycle forward and wrap around.
  await clinic.locator('[data-advisory-next]').click();
  assert.equal((await clinic.locator('[data-advisory-slide]:not([hidden])').innerText()).trim(), 'Clinic Notice 2');
  assert.equal((await clinic.locator('[data-advisory-counter]').innerText()).trim(), '2/3');

  await clinic.locator('[data-advisory-next]').click();
  assert.equal((await clinic.locator('[data-advisory-slide]:not([hidden])').innerText()).trim(), 'Clinic Notice 3');
  assert.equal((await clinic.locator('[data-advisory-counter]').innerText()).trim(), '3/3');

  await clinic.locator('[data-advisory-next]').click();
  assert.equal((await clinic.locator('[data-advisory-slide]:not([hidden])').innerText()).trim(), 'Clinic Notice 1');

  // Cycle backward wraps to last slide.
  await clinic.locator('[data-advisory-prev]').click();
  assert.equal((await clinic.locator('[data-advisory-slide]:not([hidden])').innerText()).trim(), 'Clinic Notice 3');

  // Dismiss Clinic Notice 3 -> wraps to Clinic Notice 1, counter becomes 1/2.
  await clinic.locator('[data-advisory-dismiss-active]').click();
  assert.equal((await clinic.locator('[data-advisory-slide]:not([hidden])').innerText()).trim(), 'Clinic Notice 1');
  assert.equal((await clinic.locator('[data-advisory-counter]').innerText()).trim(), '1/2');
  assert.equal(await clinic.locator('[data-advisory-pager]').isVisible(), true);

  // Dismiss Clinic Notice 1 -> promotes Clinic Notice 2 and hides pager (only 1 left).
  await clinic.locator('[data-advisory-dismiss-active]').click();
  assert.equal((await clinic.locator('[data-advisory-slide]:not([hidden])').innerText()).trim(), 'Clinic Notice 2');
  assert.equal(await clinic.locator('[data-advisory-pager]').isVisible(), false);

  // Mark Guidance Notice 1 as read via form submit -> promotes Guidance Notice 2 and hides Guidance pager.
  await page.locator('#readForm button[type="submit"]').click();
  assert.equal((await guidance.locator('[data-advisory-slide]:not([hidden])').innerText()).trim(), 'Guidance Notice 2');
  assert.equal(await guidance.locator('[data-advisory-pager]').isVisible(), false);

  // Reload page -> localStorage prunes dismissed/read slides and immediately promotes Clinic Notice 2 & Guidance Notice 2.
  await page.reload({ waitUntil: 'networkidle' });
  assert.equal(await page.locator('[data-advisory-group]').count(), 2);
  assert.equal((await clinic.locator('[data-advisory-slide]:not([hidden])').innerText()).trim(), 'Clinic Notice 2');
  assert.equal(await clinic.locator('[data-advisory-pager]').isVisible(), false);
  assert.equal((await guidance.locator('[data-advisory-slide]:not([hidden])').innerText()).trim(), 'Guidance Notice 2');
  assert.equal(await guidance.locator('[data-advisory-pager]').isVisible(), false);

  // Dismiss remaining Clinic slide -> removes Clinic row, keeps Guidance row.
  await clinic.locator('[data-advisory-dismiss-active]').click();
  assert.equal(await page.locator('[data-advisory-group="clinic"]').count(), 0);
  assert.equal(await page.locator('[data-advisory-group="guidance"]').count(), 1);

  // Dismiss remaining Guidance slide -> removes entire [data-pinned-advisories] stack.
  await guidance.locator('[data-advisory-dismiss-active]').click();
  assert.equal(await page.locator('[data-pinned-advisories]').count(), 0);

  await context.close();
});
