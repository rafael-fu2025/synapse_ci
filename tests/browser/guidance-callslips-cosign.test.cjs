'use strict';

// Playwright verification for Call Slips, Portal self-service cards, Co-Sign Queue, Clinical Form Editor, and Case Clinical/Transfers UI.
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const { createHarness } = require('../_support/guidance-browser-harness.cjs');

let harness;

before(async () => {
  harness = createHarness(async ({ req, res, url, renderScreen }) => {
    if (req.method !== 'GET') return false;

    const routes = {
      '/guidance/call-slips': () => renderScreen('guidance/call_slips/index', {}, url.pathname),
      '/portal': () => renderScreen('portal/index', {}, url.pathname),
      '/guidance/clinical/cosign-queue': () => renderScreen('guidance/clinical/cosign_queue', {}, url.pathname),
      '/guidance/clinical/forms/77': () => renderScreen('guidance/clinical/form_editor', {
        status: url.searchParams.get('status') || 'pending_cosign',
        associate: url.searchParams.get('associate') === '1',
      }, url.pathname),
      '/guidance/cases/10': () => renderScreen('guidance/cases/view', {}, url.pathname),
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

    test(`guidance/call_slips/index & portal/index (${mode}): print options, self-service cards, pending call slip ack`, { timeout: 90000 }, async t => {
      const slipPage = await harness.openPage(t, '/guidance/call-slips', { theme, mobile });
      await harness.assertNoHorizontalOverflow(slipPage, `guidance/call_slips/index ${mode}`);
      await slipPage.getByText('CS-2026-0041').waitFor({ state: 'visible' });
      await slipPage.getByText(/Single A4/i).first().waitFor({ state: 'visible' });
      await slipPage.getByText(/4-Up Tear-Off/i).first().waitFor({ state: 'visible' });

      // Table split print dropdown opens above table overflow cleanly.
      const splitBtn = slipPage.locator('button[aria-expanded][data-bs-toggle="dropdown"]').first();
      await splitBtn.click();
      await slipPage.locator('.dropdown-menu.show').first().waitFor({ state: 'visible' });
      await slipPage.keyboard.press('Escape');

      await slipPage.getByRole('button', { name: /Issue Call Slip/i }).click();
      await slipPage.locator('#issueCallSlipModal.show').waitFor({ state: 'visible' });
      assert.equal(await slipPage.locator('#issueCallSlipModal .dp-wrap #callSlipDateDisplay').count(), 1);
      assert.equal(await slipPage.locator('#issueCallSlipModal .dtp-wrap #callSlipTimeDisplay').count(), 1);
      await slipPage.locator('#callSlipPurpose').selectOption('others');
      await slipPage.locator('#callSlipPurposeOther').waitFor({ state: 'visible' });
      await harness.assertNoHorizontalOverflow(slipPage, `guidance/call_slips/index modal ${mode}`);
      await slipPage.locator('#issueCallSlipModal .btn-close').click();

      const portalPage = await harness.openPage(t, '/portal', { theme, mobile });
      await harness.assertNoHorizontalOverflow(portalPage, `portal/index ${mode}`);

      // Guidance self-service cards.
      await portalPage.getByRole('link', { name: 'Submit referral' }).waitFor({ state: 'visible' });
      await portalPage.getByRole('link', { name: 'Open MI surveys' }).waitFor({ state: 'visible' });
      await portalPage.getByRole('link', { name: 'Redeem evaluation token' }).waitFor({ state: 'visible' });

      // Active Pending Call Slip Acknowledge button.
      const ackBtn = portalPage.locator('form[action$="/portal/guidance/call-slips/41/acknowledge"] button[type="submit"]');
      await ackBtn.waitFor({ state: 'visible' });
      await ackBtn.click();
      assert.equal(await portalPage.evaluate(() => window.fixtureSubmissions.at(-1).action), '/portal/guidance/call-slips/41/acknowledge');
    });

    test(`guidance/clinical/cosign_queue & form_editor (${mode}): pending queue and supervisor co-sign`, { timeout: 90000 }, async t => {
      const queuePage = await harness.openPage(t, '/guidance/clinical/cosign-queue', { theme, mobile });
      await harness.assertNoHorizontalOverflow(queuePage, `guidance/clinical/cosign_queue ${mode}`);
      await queuePage.getByText('PIF-2026-0077').waitFor({ state: 'visible' });
      await queuePage.getByRole('link', { name: /Review & Co-Sign/i }).waitFor({ state: 'visible' });

      const editorPage = await harness.openPage(t, '/guidance/clinical/forms/77', { theme, mobile });
      await harness.assertNoHorizontalOverflow(editorPage, `guidance/clinical/form_editor supervisor ${mode}`);
      await editorPage.getByText('Awaiting Supervisor Co-Sign').waitFor({ state: 'visible' });
      const cosignForm = editorPage.locator('form[action$="/guidance/clinical/forms/77/cosign"]');
      await cosignForm.waitFor({ state: 'visible' });
      await cosignForm.locator('#supervisorNotes').fill('Reviewed and approved.');
      await cosignForm.locator('#coSignConfirm').check();
      await cosignForm.locator('button[type="submit"]').click();
      const confirmModal = editorPage.locator('#synapseConfirmModal');
      await confirmModal.waitFor({ state: 'visible' });
      assert.equal(await confirmModal.locator('[data-confirm-accept].btn-success').count(), 1);
      await confirmModal.locator('[data-confirm-accept]').click();
      await editorPage.waitForFunction(() => (window.fixtureSubmissions || []).length > 0);
      assert.equal(await editorPage.evaluate(() => window.fixtureSubmissions.at(-1).action), '/guidance/clinical/forms/77/cosign');

      // Associate draft mode shows Submit for Supervisor Co-Sign.
      const assocPage = await harness.openPage(t, '/guidance/clinical/forms/77?status=draft&associate=1', { theme, mobile });
      await harness.assertNoHorizontalOverflow(assocPage, `guidance/clinical/form_editor associate ${mode}`);
      await assocPage.locator('form[action$="/guidance/clinical/forms/77/submit-cosign"]').waitFor({ state: 'visible' });
    });

    test(`guidance/cases/view (${mode}): Clinical Forms tab & Transfers panel`, { timeout: 90000 }, async t => {
      const casePage = await harness.openPage(t, '/guidance/cases/10', { theme, mobile });
      await harness.assertNoHorizontalOverflow(casePage, `guidance/cases/view ${mode}`);

      // Open Clinical Forms & Attestations tab.
      await casePage.locator('#case-clinical-forms-tab').click();
      await casePage.locator('#tab-clinical-forms.active').waitFor({ state: 'visible' });
      await casePage.getByText('PIF-2026-0077').waitFor({ state: 'visible' });
      await casePage.getByText('CCF-2026-0075').waitFor({ state: 'visible' });
      await casePage.getByRole('link', { name: /New PIF-008/i }).waitFor({ state: 'visible' });
      await harness.assertNoHorizontalOverflow(casePage, `guidance/cases/view clinical tab ${mode}`);

      // Open Transfers & Supervision collapse panel.
      await casePage.getByRole('button', { name: /Transfers & Supervision/i }).click();
      await casePage.locator('#case-transfers-panel.show').waitFor({ state: 'visible' });
      await casePage.locator('form[action$="/guidance/clinical/transfers/9/respond"]').waitFor({ state: 'visible' });
      await casePage.locator('form[action$="/guidance/clinical/cases/10/transfer/request"]').waitFor({ state: 'visible' });
      await harness.assertNoHorizontalOverflow(casePage, `guidance/cases/view transfers panel ${mode}`);
    });
  }
}
