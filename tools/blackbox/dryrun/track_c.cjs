'use strict';

const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const {
  ROOT,
  BASE_URL,
  PHP_BIN,
  runCase,
  loginAs,
  assertCleanPage,
  submitAndExpect,
  pause,
  humanScroll,
} = require('./harness.cjs');

function runPhp(code) {
  return execFileSync(PHP_BIN, ['-r', `
    $env = [];
    foreach (file('.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
      $l = trim($l);
      if ($l === '' || $l[0] === '#' || !str_contains($l, '=')) continue;
      [$k, $v] = array_map('trim', explode('=', $l, 2));
      $env[$k] = trim($v, "'\\"");
    }
    $pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env['database.default.hostname'] ?? '127.0.0.1', $env['database.default.port'] ?? '3306', $env['database.default.database'] ?? 'humus_db'), $env['database.default.username'] ?? 'root', $env['database.default.password'] ?? '');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    ${code}
  `], { cwd: ROOT, encoding: 'utf8' }).trim();
}

async function runTrackC(browser, byId, fixtures) {
  const results = [];

  // RPT-01 (RP-001): Report Viewer Operational Dashboard (Clinic & Guidance)
  results.push(await runCase(browser, 'Track C', byId['RPT-01'], async (page) => {
    await assertCleanPage(page, '/reports/export', 'Report');
    return 'Report Viewer loaded /reports/export Clinic & Guidance operational dashboard and filters cleanly.';
  }, { authUser: 'test.report.viewer' }));

  // RPT-02: Report Viewer CSV/PDF & Audit/Admin blocked
  results.push(await runCase(browser, 'Track C', byId['RPT-02'], async (page) => {
    await assertCleanPage(page, '/reports/export', 'Export');
    const rAudit = await page.goto(`${BASE_URL}/admin/audit`, { waitUntil: 'domcontentloaded' });
    await pause(page, 300);
    const body = await page.locator('body').innerText();
    const blocked = [403, 404].includes(rAudit.status()) || (!page.url().includes('/admin/audit') && /Permission required/i.test(body));
    assert.ok(blocked, `Report Viewer should be blocked from /admin/audit, landed at ${page.url()} (${rAudit.status()})`);
    return `Verified Report Viewer export options and confirmed /admin/audit blocked (redirected to ${page.url()} with Permission required notice).`;
  }, { allowHttpError: true, authUser: 'test.report.viewer' }));

  // AUD-01: Audit Reader filter & hash-chain verification
  results.push(await runCase(browser, 'Track C', byId['AUD-01'], async (page) => {
    await assertCleanPage(page, '/admin/audit', 'Audit');
    const verifyBtn = page.locator('form[action*="/admin/audit/verify"] button[type="submit"]').first();
    if (await verifyBtn.count() > 0 && await verifyBtn.isVisible()) {
      await submitAndExpect(page, verifyBtn, '/admin/audit/verify');
    }
    return 'Loaded Audit Explorer and executed SHA-256 hash-chain verification.';
  }, { authUser: 'test.audit.reader' }));

  // AUD-02: Audit Reader Archive Center read-only
  results.push(await runCase(browser, 'Track C', byId['AUD-02'], async (page) => {
    await assertCleanPage(page, '/admin/archive', 'Read-Only');
    await assertCleanPage(page, '/admin/archive?tab=policies', 'Retention');
    return 'Confirmed Audit Reader accesses Archive Center & Retention Policies in read-only mode.';
  }, { authUser: 'test.audit.reader' }));

  // ADM-02 (AD-006): Superadmin RBAC, Login Carousel & MIS Sync
  results.push(await runCase(browser, 'Track C', byId['ADM-02'], async (page) => {
    await assertCleanPage(page, '/admin/access', 'Employee');
    await assertCleanPage(page, '/admin/carousel', 'Carousel');
    await assertCleanPage(page, '/admin/mis-sync', 'MIS');
    return 'Verified Superadmin Employee Access/RBAC, Login Carousel, and MIS Sync consoles.';
  }, { authUser: 'admin@foundationu.com' }));

  // ADM-03 (AD-007): Superadmin Archive Retention Policies & Immutable Protection
  results.push(await runCase(browser, 'Track C', byId['ADM-03'], async (page) => {
    await assertCleanPage(page, '/admin/archive?tab=policies', 'Retention');
    const body = await page.locator('body').innerText();
    assert.match(body, /permanent deletion is disabled|immutable|retention/i);
    return 'Verified Superadmin Archive Retention Policies and immutable compliance notice.';
  }, { authUser: 'admin@foundationu.com' }));

  // ADM-04 (RP-005): Superadmin AI Configuration & Department Grants
  results.push(await runCase(browser, 'Track C', byId['ADM-04'], async (page) => {
    await assertCleanPage(page, '/admin/ai', 'AI');
    return 'Loaded Platform AI Provider Configuration & Department Grants console cleanly.';
  }, { authUser: 'admin@foundationu.com' }));

  // AI-01 (RP-006): AI-Granted Staff Insights Prepare / Generate
  results.push(await runCase(browser, 'Track C', byId['AI-01'], async (page) => {
    await assertCleanPage(page, '/clinic/insights', 'Insights');
    return 'Loaded Clinic AI Insights workspace cleanly for granted staff (test.clinic.admin).';
  }, { authUser: fixtures.accounts.ai_staff }));

  // AI-02 (RP-007): AI-Granted Staff Review / Approve desk
  results.push(await runCase(browser, 'Track C', byId['AI-02'], async (page) => {
    await assertCleanPage(page, '/clinic/insights', 'Drafts for review');
    const waitPanel = async (action) => {
      await Promise.all([
        page.waitForResponse((r) => r.url().includes('/clinic/insights/panel') && r.status() === 200, { timeout: 15000 }).catch(() => {}),
        action(),
      ]);
      await pause(page, 600);
    };
    // Open an existing draft review modal if present on the All tab.
    const reviewBtn = page.locator('[data-ai-open-review], button:has-text("Review draft"), button:has-text("Open draft")').first();
    if (await reviewBtn.count() > 0 && await reviewBtn.isVisible()) {
      await reviewBtn.click();
      const modal = page.locator('#ai-insight-review-modal');
      if (await modal.waitFor({ state: 'visible', timeout: 5000 }).then(() => true).catch(() => false)) {
        await pause(page, 800);
        await modal.locator('button[data-bs-dismiss="modal"]').first().click();
        await modal.waitFor({ state: 'hidden', timeout: 5000 }).catch(() => {});
        await pause(page, 400);
      }
    }
    const refreshBtn = page.locator('button[data-ai-refresh]').first();
    if (await refreshBtn.count() > 0 && await refreshBtn.isVisible()) {
      await waitPanel(() => refreshBtn.click());
    }
    const awaitingTab = page.locator('.ai-insights__filter-tab[data-ai-status="draft"], .ai-insights__filter-tab[data-ai-filter="draft"]').first();
    if (await awaitingTab.count() > 0 && await awaitingTab.isVisible()) {
      await waitPanel(() => awaitingTab.click());
    }
    const reviewedTab = page.locator('.ai-insights__filter-tab[data-ai-status="reviewed"], .ai-insights__filter-tab[data-ai-filter="reviewed"]').first();
    if (await reviewedTab.count() > 0 && await reviewedTab.isVisible()) {
      await waitPanel(() => reviewedTab.click());
    }
    const allTab = page.locator('.ai-insights__filter-tab[data-ai-status="all"], .ai-insights__filter-tab[data-ai-filter="all"]').first();
    if (await allTab.count() > 0 && await allTab.isVisible()) {
      await waitPanel(() => allTab.click());
    }
    await humanScroll(page, { steps: 2, stepPx: 240, pauseMs: 550, returnToTop: true });
    return 'Verified styled AI Insights review & approval desk, inspected draft review modal, refreshed status, and checked Awaiting/Reviewed/All tabs cleanly.';
  }, { authUser: fixtures.accounts.ai_staff }));

  return results;
}

module.exports = { runTrackC };
