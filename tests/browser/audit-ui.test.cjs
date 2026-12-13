'use strict';

const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const { once } = require('node:events');
const { spawnSync } = require('node:child_process');

const root = path.resolve(__dirname, '../..');
const { chromium } = require('./resolve-playwright.cjs').loadPlaywright('test');
const artifactsDir = 'C:/Users/udtoh_lmtzs7k/.gemini/antigravity/brain/0a1e1b51-7db8-4bbd-b601-2dd12f030ef2';

let server, browser, origin;

function renderView(scenario = 'default') {
  const rendered = spawnSync('php', [], {
    cwd: root, encoding: 'utf8', timeout: 10000,
    input: `<?php
      function esc($value, $context = null) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
      function site_url($path = '') { return '/' . ltrim($path, '/'); }
      function csrf_field() { return '<input type="hidden" name="csrf_test_name" value="mock-token">'; }
      function current_url($returnObject = false) { return '/admin/audit'; }
      class MockView {
        private $sections = [];
        private $currentSection = null;
        function extend($name) { return ''; }
        function section($name) {
          $this->currentSection = $name;
          ob_start();
          return '';
        }
        function endSection() {
          if ($this->currentSection !== null) {
            $this->sections[$this->currentSection] = ob_get_clean();
            $this->currentSection = null;
          }
          return '';
        }
        function getSection($name) {
          return $this->sections[$name] ?? '';
        }
        function render() {
          $filters = ['event_type' => '', 'action' => '', 'entity_type' => '', 'entity_id' => '', 'actor_user_id' => '', 'per_page' => '50', 'from' => '', 'to' => ''];
          $filterErrors = [];
          $pagination = [
            'first_url' => '/admin/audit',
            'older_url' => '/admin/audit?cursor=102',
            'newer_url' => null,
          ];
          $events = [
            [
              'id' => '104',
              'event_type' => 'access.role_changed',
              'action' => 'assign_role',
              'entity_type' => 'user',
              'entity_id' => '42',
              'actor_name' => 'Maria Santos (Admin)',
              'actor_ip' => '192.168.1.105',
              'prev_hash' => '8f4c2e1b9a7d6c5e3f2b1a0d9e8c7b6a5f4e3d2c1b0a9f8e7d6c5b4a3f2e1d0c',
              'curr_hash' => '9a8b7c6d5e4f3a2b1c0d9e8f7a6b5c4d3e2f1a0b9c8d7e6f5a4b3c2d1e0f9a8b',
              'occurred_at' => '2026-11-21 11:45:00',
              'payload_json' => json_encode([
                'previous_role' => 'clinic_staff',
                'new_role' => 'clinic_admin',
                'reason' => 'Designation upgraded following campus board review.'
              ])
            ],
            [
              'id' => '103',
              'event_type' => 'mis.sync',
              'action' => 'sync_departments',
              'entity_type' => 'mis_reference',
              'entity_id' => 'dept_catalog',
              'actor_name' => 'Automated Ledger Sync',
              'actor_ip' => '127.0.0.1',
              'prev_hash' => '7e6d5c4b3a2f1e0d9c8b7a6f5e4d3c2b1a0f9e8d7c6b5a4f3e2d1c0b9a8f7e6d',
              'curr_hash' => '8f4c2e1b9a7d6c5e3f2b1a0d9e8c7b6a5f4e3d2c1b0a9f8e7d6c5b4a3f2e1d0c',
              'occurred_at' => '2026-11-21 08:30:12',
              'payload_json' => '{}'
            ],
            [
              'id' => '102',
              'event_type' => 'facility.maintenance',
              'action' => 'update_status',
              'entity_type' => 'facility_unit',
              'entity_id' => 'BMG-102',
              'actor_name' => 'John Operator',
              'actor_ip' => '10.0.4.15',
              'prev_hash' => '6d5c4b3a2f1e0d9c8b7a6f5e4d3c2b1a0f9e8d7c6b5a4f3e2d1c0b9a8f7e6d5c',
              'curr_hash' => '7e6d5c4b3a2f1e0d9c8b7a6f5e4d3c2b1a0f9e8d7c6b5a4f3e2d1c0b9a8f7e6d',
              'occurred_at' => '2026-11-20 16:15:22',
              'payload_json' => '{}'
            ]
          ];
          ob_start();
          include 'app/Views/admin/audit.php';
          $content = ob_get_clean();
          echo json_encode([
            'page_actions' => $this->getSection('page_actions'),
            'content' => $this->getSection('content') ?: $content,
          ]);
        }
      }
      (new MockView())->render();`
  });
  assert.equal(rendered.status, 0, `PHP View error: ${rendered.error || rendered.stderr || rendered.stdout}`);
  const sections = JSON.parse(rendered.stdout);
  return `<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="stylesheet" href="/assets/vendor/bootstrap/css/bootstrap.min.css">
  <link rel="stylesheet" href="/assets/vendor/bootstrap-icons/bootstrap-icons.css">
  <link rel="stylesheet" href="/assets/css/style.css">
  <style>
    body { margin: 0; padding: 24px; background: #f3f4f6; }
    html[data-theme="dark"] body { background: #121212; color: #f3f4f6; }
  </style>
</head>
<body>
  <div style="max-width: 1280px; margin: 0 auto;">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem;">
      <h1 style="font-size: 1.35rem; font-weight: 700; margin: 0;">Audit Ledger</h1>
      <div>${sections.page_actions}</div>
    </div>
    ${sections.content}
  </div>
</body>
</html>`;
}

before(async () => {
  const assets = new Map([
    ['/assets/vendor/bootstrap/css/bootstrap.min.css', ['text/css', path.join(root, 'public/assets/vendor/bootstrap/css/bootstrap.min.css')]],
    ['/assets/vendor/bootstrap-icons/bootstrap-icons.css', ['text/css', path.join(root, 'public/assets/vendor/bootstrap-icons/bootstrap-icons.css')]],
    ['/assets/vendor/bootstrap-icons/fonts/bootstrap-icons.woff2', ['font/woff2', path.join(root, 'public/assets/vendor/bootstrap-icons/fonts/bootstrap-icons.woff2')]],
    ['/assets/css/style.css', ['text/css', path.join(root, 'public/assets/css/style.css')]],
    ['/assets/css/pages/admin-workspace.css', ['text/css', path.join(root, 'public/assets/css/pages/admin-workspace.css')]],
    ['/assets/css/core/synapse-theme.css', ['text/css', path.join(root, 'public/assets/css/core/synapse-theme.css')]],
    ['/assets/css/core/layout.css', ['text/css', path.join(root, 'public/assets/css/core/layout.css')]],
    ['/assets/css/core/synapse-widgets.css', ['text/css', path.join(root, 'public/assets/css/core/synapse-widgets.css')]],
    ['/assets/css/toast.css', ['text/css', path.join(root, 'public/assets/css/toast.css')]],
    ['/assets/css/navigation.css', ['text/css', path.join(root, 'public/assets/css/navigation.css')]],
    ['/assets/css/global-search.css', ['text/css', path.join(root, 'public/assets/css/global-search.css')]],
  ]);

  server = http.createServer((req, res) => {
    const url = req.url.split('?')[0];
    if (url === '/admin/audit') {
      res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
      res.end(renderView());
      return;
    }
    const asset = assets.get(url);
    if (asset && fs.existsSync(asset[1])) {
      res.writeHead(200, { 'Content-Type': asset[0] });
      res.end(fs.readFileSync(asset[1]));
      return;
    }
    // Also resolve relative imports from public/assets/css/
    const relativePath = path.join(root, 'public', url);
    if (fs.existsSync(relativePath) && fs.statSync(relativePath).isFile()) {
      const ext = path.extname(relativePath);
      const mime = ext === '.css' ? 'text/css' : ext === '.woff2' ? 'font/woff2' : 'application/octet-stream';
      res.writeHead(200, { 'Content-Type': mime });
      res.end(fs.readFileSync(relativePath));
      return;
    }
    res.writeHead(404);
    res.end();
  });

  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  origin = `http://127.0.0.1:${server.address().port}`;
  browser = await chromium.launch({ headless: true });
});

after(async () => {
  if (browser) await browser.close();
  if (server) server.close();
});

test('Audit log renders calm editorial workspace in desktop light mode and captures screenshot', async () => {
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const page = await context.newPage();
  await page.goto(`${origin}/admin/audit`, { waitUntil: 'networkidle' });

  // Open role change details
  const details = page.locator('details[data-role-change-details]');
  if (await details.count() > 0) {
    await details.first().click();
  }

  // Assertions
  assert.equal(await page.locator('.adm-workspace').count(), 1, 'Workspace container exists');
  assert.equal(await page.locator('.adm-sheet').count(), 1, 'Unified sheet exists');
  assert.ok(await page.locator('.adm-audit-intro-band').isVisible(), 'Intro band is visible');
  assert.ok(await page.locator('.adm-audit-filters-band').isVisible(), 'Filter band is visible');
  assert.ok(await page.locator('table.adm-table').isVisible(), 'Table ledger is visible');

  // Verify monospace blocks and hashes
  assert.ok(await page.locator('.adm-audit-block-id').count() >= 3, 'Block IDs rendered');
  assert.ok(await page.locator('.adm-audit-hashes').count() >= 3, 'Cryptographic hash pairs rendered');

  // Capture desktop light screenshot
  const shotPath = path.join(artifactsDir, 'audit_light.png');
  await page.screenshot({ path: shotPath, fullPage: true });
  assert.ok(fs.existsSync(shotPath), 'Light screenshot captured');
  await context.close();
});

test('Audit log renders in desktop dark mode and captures screenshot', async () => {
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const page = await context.newPage();
  await page.goto(`${origin}/admin/audit`, { waitUntil: 'networkidle' });

  // Switch to dark mode
  await page.evaluate(() => {
    document.documentElement.setAttribute('data-theme', 'dark');
    document.body.classList.add('dark-mode');
  });

  // Open role change details
  const details = page.locator('details[data-role-change-details]');
  if (await details.count() > 0) {
    await details.first().click();
  }

  // Capture desktop dark screenshot
  const shotPath = path.join(artifactsDir, 'audit_dark.png');
  await page.screenshot({ path: shotPath, fullPage: true });
  assert.ok(fs.existsSync(shotPath), 'Dark screenshot captured');
  await context.close();
});

test('Audit log renders responsive layout in mobile viewport and captures screenshot', async () => {
  const context = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true });
  const page = await context.newPage();
  await page.goto(`${origin}/admin/audit`, { waitUntil: 'networkidle' });

  // Open role change details
  const details = page.locator('details[data-role-change-details]');
  if (await details.count() > 0) {
    await details.first().click();
  }

  // Capture mobile screenshot
  const shotPath = path.join(artifactsDir, 'audit_mobile.png');
  await page.screenshot({ path: shotPath, fullPage: true });
  assert.ok(fs.existsSync(shotPath), 'Mobile screenshot captured');
  await context.close();
});
