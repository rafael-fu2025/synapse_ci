'use strict';

// Playwright verification for Portal Referral, Guidance Intake/Safety, and Episodes screens.
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const { createHarness } = require('../_support/guidance-browser-harness.cjs');

let harness;

before(async () => {
  harness = createHarness(async ({ req, res, url, renderScreen }) => {
    if (req.method === 'POST' && url.pathname === '/portal/referrals/resolve-student') {
      const chunks = [];
      for await (const chunk of req) chunks.push(chunk);
      const body = Buffer.concat(chunks).toString('utf8');
      let requestedMisId = '';
      try {
        const decoded = decodeURIComponent(body);
        if (decoded.includes('2025-00457')) requestedMisId = '2025-00457';
        else if (decoded.includes('2025-00456')) requestedMisId = '2025-00456';
      } catch (_) {
        requestedMisId = '';
      }
      const matched = requestedMisId !== '';
      const second = requestedMisId === '2025-00457';
      res.writeHead(matched ? 200 : 404, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify(matched
        ? {
            success: true,
            person: {
              id: second ? 103 : 102,
              person_id: second ? 103 : 102,
              mis_id: second ? '2025-00457' : '2025-00456',
              first_name: second ? 'Andrea' : 'Mateo',
              last_name: second ? 'Santos' : 'Cruz',
              kind: 'student',
              program: 'BSCS',
              year_level: 2,
            },
            csrf: { name: 'csrf_test_name', hash: 'resolved-csrf-hash' },
          }
        : { success: false, message: 'Subject not found for that exact MIS ID.' }));
      return true;
    }

    if (req.method !== 'GET') return false;

    const routes = {
      '/portal/referrals/create': () => renderScreen('portal/referrals/create', {
        canonicalFormsOpen: url.searchParams.get('open') === '1',
      }, url.pathname),
      '/portal': () => renderScreen('portal/referrals/create', {
        canonicalFormsOpen: false,
      }, '/portal'),
      '/guidance/intake': () => renderScreen('guidance/intake/index', {}, url.pathname),
      '/guidance/intake/12': () => renderScreen('guidance/intake/view', {
        safetyGateOpen: url.searchParams.get('gate') !== '0',
      }, url.pathname),
      '/guidance/episodes': () => renderScreen('guidance/episodes/index', {}, url.pathname),
      '/guidance/episodes/14': () => renderScreen('guidance/episodes/view', {}, url.pathname),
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

    test(`portal/referrals/create (${mode}): exact-ID lookup, concern checklist, no directory search`, { timeout: 90000 }, async t => {
      const page = await harness.openPage(t, '/portal/referrals/create', { theme, mobile });
      await harness.assertNoHorizontalOverflow(page, `portal/referrals/create ${mode}`);

      // Narrow exact-ID lookup UI only; no broad directory search input.
      assert.equal(await page.locator('.portal-referral-workspace [data-directory-search], .portal-referral-workspace input[placeholder*="Search by name"]').count(), 0);
      await page.locator('#exactMisIdInput').waitFor({ state: 'visible' });
      await page.locator('#resolveSubjectBtn').waitFor({ state: 'visible' });
      assert.match(await page.locator('#misLookupPanel').textContent(), /Directory browsing and wildcard queries/i);

      // Concern checklist categories rendered (12 catalog items).
      const concernCount = await page.locator('#portalReferralForm input[name="reasons[]"]').count();
      assert.equal(concernCount, 12);

      // Gate banner & disabled live submit when gate is closed.
      const submitBtn = page.locator('#portalReferralForm button[value="submit"]');
      assert.equal(await submitBtn.isDisabled(), true);

      // Interactive exact-ID lookup.
      await page.locator('#exactMisIdInput').fill('2025-00456');
      await page.locator('#resolveSubjectBtn').click();
      await page.locator('#selectedStudentsList input[name="subject_person_ids[]"][value="102"]').waitFor({ state: 'attached' });
      assert.match(await page.locator('#selectedStudentsList').textContent(), /Cruz, Mateo/);
      assert.match(await page.locator('#selectedStudentsCount').textContent(), /1 selected/);

      // Add another exact student ID to prove that one form supports multiple students.
      await page.locator('#exactMisIdInput').fill('2025-00457');
      await page.locator('#resolveSubjectBtn').click();
      await page.locator('#selectedStudentsList input[name="subject_person_ids[]"][value="103"]').waitFor({ state: 'attached' });
      assert.match(await page.locator('#selectedStudentsList').textContent(), /Santos, Andrea/);
      assert.match(await page.locator('#selectedStudentsCount').textContent(), /2 selected/);
      assert.equal(await page.locator('#referralSourceType option[value="self"]').count(), 0);
      await harness.assertNoHorizontalOverflow(page, `portal/referrals/create selected ${mode}`);
    });

    test(`guidance/intake/index & view (${mode}): queue, concern tags, safety triage & escalation`, { timeout: 90000 }, async t => {
      const indexPage = await harness.openPage(t, '/guidance/intake', { theme, mobile });
      await harness.assertNoHorizontalOverflow(indexPage, `guidance/intake/index ${mode}`);
      await indexPage.getByText('REF-2026-0012').waitFor({ state: 'visible' });
      await indexPage.getByText('CREF-2026-0090').waitFor({ state: 'visible' });

      const viewPage = await harness.openPage(t, '/guidance/intake/12', { theme, mobile });
      await harness.assertNoHorizontalOverflow(viewPage, `guidance/intake/view ${mode}`);

      // Concern badges and decrypted narrative.
      await viewPage.getByText('Emotional Distress').waitFor({ state: 'visible' });
      await viewPage.getByText('Academic Deficiency').waitFor({ state: 'visible' });

      // Safety assessment and crisis escalation panels.
      const assessForm = viewPage.locator('form[action$="/guidance/safety/assess"]');
      const escalateForm = viewPage.locator('form[action$="/guidance/safety/escalate"]');
      await assessForm.waitFor({ state: 'visible' });
      await escalateForm.waitFor({ state: 'visible' });
      await viewPage.getByText('Subject Safety History').waitFor({ state: 'visible' });

      // Interactive accordion & form submission capture.
      await viewPage.getByRole('button', { name: 'Decline Referral' }).click();
      await viewPage.locator('#collapseDecline.show').waitFor({ state: 'visible' });

      await assessForm.locator('#safetyRiskLevel').selectOption('high');
      await assessForm.locator('#immediateActions').fill('Immediate protective stabilization.');
      await assessForm.locator('button[type="submit"]').click();
      assert.equal(await viewPage.evaluate(() => window.fixtureSubmissions.at(-1).action), '/guidance/safety/assess');
      await harness.assertNoHorizontalOverflow(viewPage, `guidance/intake/view interactive ${mode}`);
    });

    test(`guidance/episodes/index & view (${mode}): list, timeline, modals`, { timeout: 90000 }, async t => {
      const listPage = await harness.openPage(t, '/guidance/episodes', { theme, mobile });
      await harness.assertNoHorizontalOverflow(listPage, `guidance/episodes/index ${mode}`);
      await listPage.getByText('EP-00014').waitFor({ state: 'visible' });
      await listPage.getByRole('button', { name: /Open Episode/i }).click();
      await listPage.locator('#openEpisodeModal.show').waitFor({ state: 'visible' });
      await harness.assertNoHorizontalOverflow(listPage, `guidance/episodes/index modal ${mode}`);
      await listPage.locator('#openEpisodeModal .btn-close').click();

      const viewPage = await harness.openPage(t, '/guidance/episodes/14', { theme, mobile });
      await harness.assertNoHorizontalOverflow(viewPage, `guidance/episodes/view ${mode}`);
      await viewPage.getByText('Unified Longitudinal Timeline').waitFor({ state: 'visible' });
      await viewPage.getByText('Call Slip CS-2026-0041').waitFor({ state: 'visible' });
      await viewPage.getByRole('button', { name: /Transfer Episode/i }).click();
      await viewPage.locator('#transferEpisodeModal.show').waitFor({ state: 'visible' });
      await harness.assertNoHorizontalOverflow(viewPage, `guidance/episodes/view modal ${mode}`);
    });
  }
}
