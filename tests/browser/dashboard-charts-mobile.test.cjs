'use strict';

// Real ApexCharts + ChartTheme + production CSS, served locally; no DB/controllers.
// Run with: node --test tests/browser/dashboard-charts-mobile.test.cjs
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const http = require('node:http');
const { once } = require('node:events');
const root = path.resolve(__dirname, '../..');
const { chromium } = require('./resolve-playwright.cjs').loadPlaywright();
const fixturePath = '/dashboard-charts';
const widths = [320, 390, 768, 1440];
let server, browser, origin;

function fixture() {
  return `<!doctype html><html lang="en" data-theme="light"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mobile dashboard charts</title>
    <link rel="stylesheet" href="/assets/vendor/bootstrap/css/bootstrap.min.css">
    <link rel="stylesheet" href="/assets/css/style.css">
    <script src="/assets/vendor/apexcharts/apexcharts.min.js"></script>
    <script src="/assets/js/chart-theme.js"></script>
    </head><body class="app-shell"><main id="main" class="main"><div class="main-content">
      <section class="nd-dashboard"><div class="row g-3"><div class="col-xl-8">
        <div class="card"><div class="card-body">
          <div class="nd-chart-summary">
            <div><span>Completed Visits</span><strong>128</strong></div>
            <div><span>Today's Active Queue</span><strong>7</strong></div>
            <div><span>Appointments</span><strong>14</strong></div>
          </div>
          <div id="activityChart" class="nd-chart-canvas"></div>
        </div></div>
      </div><div class="col-xl-4"><div class="card"><div class="card-body">
        <div id="statusChart" class="nd-donut-canvas"></div>
      </div></div></div></div></section>
    </div></main>
    <script>
      (function () {
        var activity = document.getElementById('activityChart');
        var status = document.getElementById('statusChart');
        ChartTheme.create(activity, function (tokens) {
          return ChartTheme.base(tokens, {
            chart: { type: 'area', height: 300 },
            series: [{ name: 'Visits', data: [2, 4, 3, 8, 6, 10, 7] }],
            colors: [tokens['series-1']],
            stroke: { width: 3 },
            fill: { type: 'gradient', gradient: { shadeIntensity: 1, opacityFrom: 0.35, opacityTo: 0.05, stops: [0, 100] } },
            xaxis: { categories: ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] }
          });
        });
        ChartTheme.create(status, function (tokens) {
          return ChartTheme.donut(tokens, {
            series: [3, 2, 1], labels: ['Active', 'Maintenance', 'Idle'],
            colors: ChartTheme.themedSlices(tokens, ChartTheme.statusPalette(tokens).slice(0, 3)),
            plotOptions: { pie: { donut: { labels: { total: { show: true, label: 'Total', formatter: function () { return 6; } } } } } }
          });
        });
        ChartTheme.initialize();
      })();
    </script></body></html>`;
}

before(async () => {
  server = http.createServer((req, res) => {
    try {
      if (req.method !== 'GET') { res.writeHead(405); res.end('Read-only chart fixture'); return; }
      const url = new URL(req.url, origin);
      if (url.pathname === fixturePath) {
        res.setHeader('Content-Type', 'text/html; charset=utf-8');
        res.end(fixture()); return;
      }
      if (!url.pathname.startsWith('/assets/')) { res.writeHead(404); res.end(); return; }
      const file = path.resolve(root, 'public', '.' + decodeURIComponent(url.pathname));
      const assets = path.join(root, 'public', 'assets') + path.sep;
      if (!file.startsWith(assets) || !fs.existsSync(file) || !fs.statSync(file).isFile()) {
        res.writeHead(404); res.end(); return;
      }
      const types = { '.css': 'text/css', '.js': 'text/javascript', '.svg': 'image/svg+xml', '.png': 'image/png', '.woff2': 'font/woff2' };
      res.setHeader('Content-Type', types[path.extname(file)] || 'application/octet-stream');
      res.end(fs.readFileSync(file));
    } catch (error) { res.writeHead(500); res.end(String(error.stack)); }
  });
  server.listen(0, '127.0.0.1'); await once(server, 'listening');
  origin = `http://127.0.0.1:${server.address().port}`;
  let executablePath = chromium.executablePath();
  if (!fs.existsSync(executablePath)) {
    const dir = path.join(os.homedir(), 'AppData/Local/ms-playwright');
    executablePath = fs.existsSync(dir) && fs.readdirSync(dir).filter(name => /^chromium-\d+$/.test(name))
      .sort((a, b) => Number(b.split('-')[1]) - Number(a.split('-')[1]))
      .map(name => path.join(dir, name, 'chrome-win64/chrome.exe')).find(file => fs.existsSync(file));
  }
  assert.ok(executablePath, 'Install Chromium in writable/widget-test-tools before running dashboard chart tests');
  browser = await chromium.launch({ headless: true, executablePath, timeout: 20000 });
}, { timeout: 30000 });
after(async () => {
  await browser?.close();
  if (server) { server.closeAllConnections(); await new Promise(resolve => server.close(resolve)); }
});

async function open(t, width, theme) {
  const context = await browser.newContext({
    viewport: { width, height: 900 }, colorScheme: theme,
    reducedMotion: 'reduce', serviceWorkers: 'block'
  });
  t.after(() => context.close());
  await context.addInitScript(theme => {
    localStorage.setItem('na-dark-mode', theme === 'dark' ? '1' : '0');
    document.documentElement?.setAttribute('data-theme', theme);
    document.addEventListener('DOMContentLoaded', () => {
      document.documentElement.setAttribute('data-theme', theme);
      document.body.classList.toggle('dark-mode', theme === 'dark');
    });
  }, theme);
  await context.route('**/*', route => {
    const req = route.request(), url = new URL(req.url());
    if (url.origin !== origin) return route.fulfill({ status: 200, body: '' });
    if (req.method() !== 'GET' || (!url.pathname.startsWith('/assets/') && url.pathname !== fixturePath)) {
      return route.fulfill({ status: 404, body: 'No application endpoints in dashboard chart fixtures' });
    }
    return route.continue();
  });
  const page = await context.newPage();
  const problems = [];
  page.on('console', message => {
    if (message.type() === 'error') problems.push(message.text());
  });
  page.on('pageerror', error => problems.push(error.message));
  page.setDefaultTimeout(8000);
  page.setDefaultNavigationTimeout(20000);
  const response = await page.goto(origin + fixturePath, { waitUntil: 'load' });
  assert.equal(response.status(), 200);
  await page.addStyleTag({ content: '* { transition: none !important; }' });
  await page.waitForSelector('#activityChart .apexcharts-canvas');
  await page.waitForSelector('#statusChart .apexcharts-canvas');
  await page.evaluate(() => document.fonts.ready);
  return { page, problems };
}

function assertConsoleClean(problems) {
  const relevant = problems.filter(text => /NaN|negative|height|transform|apexcharts/i.test(text));
  assert.deepEqual(relevant, [], `ApexCharts must not report malformed geometry: ${relevant.join(' | ')}`);
}

function geometryProblems() {
  return [...document.querySelectorAll('.nd-chart-canvas, .nd-donut-canvas')].flatMap(target => {
    const issues = [];
    const canvas = target.querySelector('.apexcharts-canvas');
    const card = target.closest('.card');
    if (!canvas) return [`${target.id}: missing canvas`];
    if (!card) return [`${target.id}: missing card`];
    const canvasBox = canvas.getBoundingClientRect();
    const cardBox = card.getBoundingClientRect();
    if (canvasBox.width <= 0 || canvasBox.height <= 0) issues.push(`${target.id}: collapsed canvas`);
    if (canvasBox.left < cardBox.left - 1 || canvasBox.right > cardBox.right + 1) {
      issues.push(`${target.id}: canvas escapes viewport horizontally`);
    }
    for (const node of canvas.querySelectorAll('svg, foreignObject')) {
      const value = Number(node.getAttribute('height'));
      if (!Number.isFinite(value) || value <= 0) issues.push(`${target.id}: invalid ${node.tagName} height ${node.getAttribute('height')}`);
    }
    for (const node of canvas.querySelectorAll('[transform]')) {
      const transform = node.getAttribute('transform') || '';
      if (/NaN|Infinity/.test(transform)) issues.push(`${target.id}: invalid transform ${transform}`);
    }
    return issues;
  });
}

async function assertGeometry(page) {
  await page.waitForFunction(() => {
    const ids = ['activityChart', 'statusChart'];
    return ids.every(id => document.querySelector('#' + id + ' .apexcharts-canvas svg'));
  });
  await page.waitForTimeout(250);
  assert.deepEqual(await page.evaluate(geometryProblems), []);
}

for (const theme of ['light', 'dark']) for (const width of widths) {
  test(`${width}px ${theme}: dashboard charts keep finite SVG geometry`, { timeout: 30000 }, async t => {
    const { page, problems } = await open(t, width, theme);
    await assertGeometry(page);
    assert.equal(await page.locator('#activityChart .apexcharts-canvas').count(), 1);
    assert.equal(await page.locator('#statusChart .apexcharts-canvas').count(), 1);
    assert.equal(await page.locator('html').getAttribute('data-theme'), theme);
    assertConsoleClean(problems);
  });
}

test('desktop-to-mobile resize and theme refresh keep charts valid', { timeout: 35000 }, async t => {
  const { page, problems } = await open(t, 1440, 'light');
  await assertGeometry(page);
  await page.setViewportSize({ width: 320, height: 900 });
  await page.waitForTimeout(350);
  await assertGeometry(page);
  await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
  await page.waitForTimeout(350);
  await assertGeometry(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.waitForTimeout(350);
  await assertGeometry(page);
  assert.equal(await page.locator('.apexcharts-canvas').count(), 2, 'resize/theme refresh must not duplicate canvases');
  assertConsoleClean(problems);
});

test('hidden charts render once when revealed and survive a later reveal', { timeout: 30000 }, async t => {
  const { page, problems } = await open(t, 390, 'light');
  await page.evaluate(() => {
    const host = document.createElement('div');
    host.id = 'hidden-host';
    host.style.display = 'none';
    host.innerHTML = '<div id="hidden-chart" class="nd-donut-canvas"></div>';
    document.querySelector('.main-content').append(host);
    const target = host.firstChild;
    const build = tokens => ChartTheme.donut(tokens, {
      series: [2, 1], labels: ['A', 'B'], chart: { animations: { enabled: false } }
    });
    ChartTheme.create(target, build);
    ChartTheme.create(target, build);
    ChartTheme.initialize();
  });
  assert.equal(await page.locator('#hidden-chart .apexcharts-canvas').count(), 0);
  await page.locator('#hidden-host').evaluate(host => { host.style.display = ''; });
  await page.waitForSelector('#hidden-chart .apexcharts-donut-slice-0');
  assert.equal(await page.locator('#hidden-chart .apexcharts-canvas').count(), 1);
  await page.locator('#hidden-host').evaluate(host => { host.style.display = 'none'; });
  await page.evaluate(() => {
    document.documentElement.setAttribute('data-theme', 'dark');
    ChartTheme.refresh();
  });
  await page.locator('#hidden-host').evaluate(host => { host.style.display = ''; });
  await page.waitForSelector('#hidden-chart .apexcharts-donut-slice-0');
  assert.equal(await page.locator('#hidden-chart .apexcharts-canvas').count(), 1);
  assertConsoleClean(problems);
});

test('progressive navigation destroys chart instances before page swap', { timeout: 30000 }, async t => {
  const { page, problems } = await open(t, 390, 'light');
  await assertGeometry(page);
  const destroyed = await page.evaluate(() => {
    const root = document.querySelector('#main');
    document.dispatchEvent(new CustomEvent('synapse:before-swap', { detail: { root } }));
    const remaining = root.querySelectorAll('.apexcharts-canvas').length;
    root.remove();
    document.documentElement.setAttribute('data-theme', 'dark');
    window.dispatchEvent(new Event('resize'));
    return remaining;
  });
  assert.equal(destroyed, 0, 'cleanup must destroy chart DOM before the swap');
  await page.waitForTimeout(250);
  assertConsoleClean(problems);
});
