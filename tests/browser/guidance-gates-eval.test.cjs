'use strict';

// Playwright verification for Governance Gates, Practitioners, Pseudonymous Evaluations, Moderation, and Public Verify screens.
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const { createHarness } = require('../_support/guidance-browser-harness.cjs');

let harness;

before(async () => {
  harness = createHarness(async ({ req, res, url, origin, renderScreen }) => {
    if (req.method === 'POST' && url.pathname === '/portal/evaluations/submit') {
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({
        success: true,
        redirect: origin + '/portal',
        csrf: { name: 'csrf_test_name', hash: 'eval-csrf-next' },
      }));
      return true;
    }

    if (req.method !== 'GET') return false;

    const routes = {
      '/guidance/governance/gates': () => renderScreen('guidance/governance/gates', {}, url.pathname),
      '/guidance/governance/practitioners': () => renderScreen('guidance/governance/practitioners', {}, url.pathname),
      '/portal/evaluations/redeem/eval-token-fixture-1234': () => renderScreen('portal/evaluations/submit', {
        tokenState: url.searchParams.get('state') || 'valid',
      }, url.pathname),
      '/guidance/evaluations/dashboard': () => renderScreen('guidance/evaluations/dashboard', {
        cohortMet: url.searchParams.get('cohort') === '1',
      }, url.pathname),
      '/guidance/evaluations/moderate': () => renderScreen('guidance/evaluations/moderate', {}, url.pathname),
      '/guidance/verify/OGC-VERIFY-2026-9911': () => renderScreen('guidance/verify', {
        found: url.searchParams.get('found') !== '0',
      }, url.pathname),
      '/portal': () => renderScreen('portal/index', {}, '/portal'),
    };

    if (Object.hasOwn(routes, url.pathname)) {
      res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
      res.end(routes[url.pathname]());
      return true;
    }
    return false;
  });
  await harness.start();
}, { timeout: 45000 });

after(async () => {
  await harness?.stop();
});

for (const theme of ['light', 'dark']) {
  for (const mobile of [false, true]) {
    const mode = `${theme} ${mobile ? 'mobile' : 'desktop'}`;

    test(`guidance/governance/gates & practitioners (${mode}): sign-off confirmation & practitioner registry`, { timeout: 90000 }, async t => {
      const gatesPage = await harness.openPage(t, '/guidance/governance/gates', {
        theme,
        mobile,
        waitReady: () => Boolean(window.SynapseConfirm),
      });
      await harness.assertNoHorizontalOverflow(gatesPage, `guidance/governance/gates ${mode}`);
      await gatesPage.getByText('canonical_forms_signoff').waitFor({ state: 'visible' });
      await gatesPage.getByText('mi_reproduction_signoff').waitFor({ state: 'visible' });

      // Interactive sign-off confirmation modal on pending gate.
      const miGateForm = gatesPage.locator('form[action$="/guidance/governance/gates/mi_reproduction_signoff/signoff"]');
      await miGateForm.locator('select[name="authority_role"]').selectOption('qa_office');
      await miGateForm.locator('input[name="notes"]').fill('QA-2026-MEMO');
      await miGateForm.getByRole('button', { name: /Record Sign-Off/i }).click();
      await gatesPage.locator('#synapseConfirmModal.show').waitFor({ state: 'visible' });
      await gatesPage.locator('[data-confirm-accept]').click();
      await gatesPage.waitForFunction(() => window.fixtureSubmissions.length === 1);
      assert.equal(await gatesPage.evaluate(() => window.fixtureSubmissions[0].action), '/guidance/governance/gates/mi_reproduction_signoff/signoff');

      const pracPage = await harness.openPage(t, '/guidance/governance/practitioners', { theme, mobile });
      await harness.assertNoHorizontalOverflow(pracPage, `guidance/governance/practitioners ${mode}`);
      await pracPage.getByText('Registered Practitioner Credentials').waitFor({ state: 'visible' });
      await pracPage.getByText('PRC-RGC-00412').waitFor({ state: 'visible' });
      await pracPage.getByText('Active Supervision Assignments').waitFor({ state: 'visible' });
      await pracPage.locator('#prac-user-id').waitFor({ state: 'visible' });
      await pracPage.locator('#sup-associate').waitFor({ state: 'visible' });
    });

    test(`portal/evaluations/submit & guidance/evaluations/dashboard & moderate (${mode}): unlinkability, cohort suppression, moderation`, { timeout: 90000 }, async t => {
      const evalPage = await harness.openPage(t, '/portal/evaluations/redeem/eval-token-fixture-1234', { theme, mobile });
      await harness.assertNoHorizontalOverflow(evalPage, `portal/evaluations/submit ${mode}`);
      await evalPage.getByText(/RA 10173 Privacy & Cryptographic Unlinkability Notice/i).waitFor({ state: 'visible' });
      await evalPage.locator('#guidance-evaluation-form').waitFor({ state: 'visible' });

      const dashSuppressed = await harness.openPage(t, '/guidance/evaluations/dashboard', { theme, mobile });
      await harness.assertNoHorizontalOverflow(dashSuppressed, `guidance/evaluations/dashboard suppressed ${mode}`);
      await dashSuppressed.getByText('Cohort Threshold Suppression Active').first().waitFor({ state: 'visible' });
      await dashSuppressed.getByText(/Minimum 5 responses required; currently 3\/5\./).waitFor({ state: 'visible' });

      const dashCohortMet = await harness.openPage(t, '/guidance/evaluations/dashboard?cohort=1', { theme, mobile });
      await harness.assertNoHorizontalOverflow(dashCohortMet, `guidance/evaluations/dashboard cohort met ${mode}`);
      await dashCohortMet.getByText('4.65', { exact: true }).waitFor({ state: 'visible' });
      await dashCohortMet.getByText('Very welcoming space and clear guidance on next steps.').waitFor({ state: 'visible' });

      const modPage = await harness.openPage(t, '/guidance/evaluations/moderate', { theme, mobile });
      await harness.assertNoHorizontalOverflow(modPage, `guidance/evaluations/moderate ${mode}`);
      await modPage.getByText('Unlinked Qualitative Comment Moderation').waitFor({ state: 'visible' });
      await modPage.getByRole('button', { name: /Approve for Aggregate/i }).waitFor({ state: 'visible' });
      await modPage.getByRole('button', { name: /Redact/i }).waitFor({ state: 'visible' });
    });

    test(`guidance/verify (${mode}): public non-PII verification and not-found state`, { timeout: 90000 }, async t => {
      const verifyPage = await harness.openPage(t, '/guidance/verify/OGC-VERIFY-2026-9911', { theme, mobile });
      await harness.assertNoHorizontalOverflow(verifyPage, `guidance/verify active ${mode}`);
      await verifyPage.getByText('OGC-VERIFY-2026-9911').waitFor({ state: 'visible' });
      await verifyPage.getByText('F-OGC-GCS-CS-007-00').waitFor({ state: 'visible' });
      await verifyPage.getByText(/Privacy Notice \(RA 10173\)/i).waitFor({ state: 'visible' });

      const notFoundPage = await harness.openPage(t, '/guidance/verify/OGC-VERIFY-2026-9911?found=0', { theme, mobile });
      await harness.assertNoHorizontalOverflow(notFoundPage, `guidance/verify not_found ${mode}`);
      await notFoundPage.getByText(/Verification Code Not Found/i).waitFor({ state: 'visible' });
    });
  }
}
