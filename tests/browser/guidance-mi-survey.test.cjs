'use strict';

// Playwright verification for Multiple Intelligence (McKenzie 1999, 80-item) portal & counselor screens.
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const { createHarness } = require('../_support/guidance-browser-harness.cjs');

let harness;

before(async () => {
  harness = createHarness(async ({ req, res, url, renderScreen }) => {
    if (req.method === 'POST' && url.pathname === '/portal/assessments/mi/10/draft') {
      const chunks = [];
      for await (const chunk of req) chunks.push(chunk);
      const payload = JSON.parse(Buffer.concat(chunks).toString('utf8') || '{}');
      const savedCount = Object.keys(payload.responses || {}).length;
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({
        success: true,
        saved_count: savedCount,
        csrf: { name: 'csrf_test_name', hash: 'mi-draft-csrf-2' },
      }));
      return true;
    }

    if (req.method !== 'GET') return false;

    const routes = {
      '/portal/assessments/mi': () => renderScreen('portal/assessments/mi_list', {
        miGateEnabled: url.searchParams.get('gate') === '1',
      }, url.pathname),
      '/portal/assessments/mi/10': () => renderScreen('portal/assessments/mi_survey', {
        miGateEnabled: url.searchParams.get('gate') !== '0',
      }, url.pathname),
      '/portal/assessments/mi/results/55': () => renderScreen('portal/assessments/mi_results', {
        mode: 'portal',
      }, url.pathname),
      '/portal': () => renderScreen('portal/assessments/mi_list', {
        miGateEnabled: false,
      }, '/portal'),
      '/guidance/assessments/mi': () => renderScreen('guidance/assessments/mi_index', {
        miGateEnabled: url.searchParams.get('gate') === '1',
      }, url.pathname),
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

const CANONICAL_DOMAINS = [
  '1. Logical-Mathematical Intelligence',
  '2. Linguistic Intelligence',
  '3. Spatial Intelligence',
  '4. Musical Intelligence',
  '5. Bodily-Kinesthetic Intelligence',
  '6. Interpersonal Intelligence',
  '7. Intrapersonal Intelligence',
  '8. Naturalist Intelligence',
];

for (const theme of ['light', 'dark']) {
  for (const mobile of [false, true]) {
    const mode = `${theme} ${mobile ? 'mobile' : 'desktop'}`;

    test(`portal/surveys MI section & mi_survey (${mode}): 80-item Likert UI, section nav, draft save & gate`, { timeout: 90000 }, async t => {
      const listPage = await harness.openPage(t, '/portal/assessments/mi', { theme, mobile });
      await harness.assertNoHorizontalOverflow(listPage, `portal/surveys multiple-intelligence ${mode}`);
      await listPage.getByRole('link', { name: /Resume Assessment/i }).waitFor({ state: 'visible' });
      await listPage.getByRole('link', { name: /View 8-Domain Profile/i }).waitFor({ state: 'visible' });

      const surveyPage = await harness.openPage(t, '/portal/assessments/mi/10', { theme, mobile });
      await harness.assertNoHorizontalOverflow(surveyPage, `portal/assessments/mi_survey ${mode}`);

      // Verify 80 items across 8 sections and 5 Likert options per item.
      assert.equal(await surveyPage.locator('#mi-survey-form fieldset').count(), 80);
      assert.equal(await surveyPage.locator('#mi-survey-form input[data-mi-item]').count(), 400);
      assert.equal(await surveyPage.locator('#mi-answered-count').textContent(), '3');

      // Select Likert option 4 for item 4 and verify live counter updates.
      await surveyPage.locator('label[for="mi-q-4-v-4"]').click();
      assert.equal(await surveyPage.locator('#mi-answered-count').textContent(), '4');
      assert.equal(await surveyPage.locator('#mi-footer-count').textContent(), '4');
      assert.equal(await surveyPage.locator('[data-section-progress="0"]').textContent(), '4 / 10');

      // Section navigation: Next Section shows Section 2 (items 11-20).
      await surveyPage.locator('.mi-section-pane[data-section-index="0"] .mi-next-btn').click();
      await surveyPage.locator('.mi-section-pane[data-section-index="1"]').waitFor({ state: 'visible' });
      assert.equal(await surveyPage.locator('.mi-section-pane[data-section-index="0"]').isVisible(), false);

      // Single Save Encrypted Draft button (no duplicate button in section nav).
      assert.equal(await surveyPage.locator('.mi-save-draft-btn').count(), 1);

      // Save encrypted draft via fetch script and verify toast feedback (top banner stays hidden).
      await surveyPage.locator('#mi-save-draft-footer').click();
      const toastMsg = surveyPage.locator('.synapse-toast .synapse-toast-message');
      await toastMsg.filter({ hasText: /Encrypted draft saved \(4 \/ 80 items\)/ }).waitFor({ state: 'visible' });
      assert.equal(await surveyPage.locator('#mi-feedback-banner').isVisible(), false);
      await harness.assertNoHorizontalOverflow(surveyPage, `portal/assessments/mi_survey interactive ${mode}`);

      // Gated state disables finalization.
      const gatedPage = await harness.openPage(t, '/portal/assessments/mi/10?gate=0', { theme, mobile });
      assert.equal(await gatedPage.locator('#mi-finalize-btn').isDisabled(), true);
      await gatedPage.getByText(/mi_reproduction_signoff/i).waitFor({ state: 'visible' });
    });

    test(`portal/assessments/mi_results & guidance/assessments/mi_index (${mode}): all 8 domains 0-40, no top-3 ranking`, { timeout: 90000 }, async t => {
      const resultsPage = await harness.openPage(t, '/portal/assessments/mi/results/55', { theme, mobile });
      await harness.assertNoHorizontalOverflow(resultsPage, `portal/assessments/mi_results ${mode}`);

      const bodyText = await resultsPage.locator('main').textContent();
      for (const domainTitle of CANONICAL_DOMAINS) {
        assert.ok(bodyText.includes(domainTitle), `Missing canonical domain: ${domainTitle}`);
      }
      assert.equal(await resultsPage.locator('.progress-bar').count(), 8);
      assert.doesNotMatch(bodyText, /Top\s*3|Top\s*Three/i);

      const indexPage = await harness.openPage(t, '/guidance/assessments/mi', { theme, mobile });
      await harness.assertNoHorizontalOverflow(indexPage, `guidance/assessments/mi_index ${mode}`);
      await indexPage.locator('#mi-student-checklist-search').waitFor({ state: 'visible' });
      await indexPage.getByRole('link', { name: /8-Domain Profile/i }).waitFor({ state: 'visible' });
    });
  }
}
