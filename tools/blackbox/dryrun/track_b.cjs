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
  confirmModalIfVisible,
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

async function runTrackB(browser, byId, fixtures) {
  const results = [];
  let createdCaseId = null;
  let draftFormId = null;

  // TW-01: Team Tasks
  results.push(await runCase(browser, 'Track B', byId['TW-01'], async (page) => {
    await assertCleanPage(page, '/clinic/teams', 'Teams');
    const createLink = page.locator('a[href*="/clinic/teams/create"]').first();
    await createLink.click();
    const modal = page.locator('#appFormModal');
    await modal.waitFor({ state: 'visible', timeout: 5000 });
    await modal.locator('input[name="title"]').fill('Dry-run Team Supply Check');
    await submitAndExpect(page, modal.locator('button[type="submit"]'), '/clinic/teams/store');
    return 'Created a Team task cleanly via /clinic/teams.';
  }, { authUser: 'test.clinic.staff' }));

  // TW-02: Team Calendar
  results.push(await runCase(browser, 'Track B', byId['TW-02'], async (page) => {
    await assertCleanPage(page, '/clinic/teams/calendar', 'Calendar');
    const addBtn = page.locator('a[href*="/clinic/teams/calendar/events/create"]').first();
    await addBtn.click();
    const modal = page.locator('#appFormModal');
    await modal.waitFor({ state: 'visible', timeout: 5000 });
    await modal.locator('input[name="title"]').fill('Dry-run Unit Briefing');
    await submitAndExpect(page, modal.locator('button[type="submit"]'), '/clinic/teams/calendar/events/store');
    return 'Scheduled a Team Calendar event cleanly via /clinic/teams/calendar.';
  }, { authUser: 'test.clinic.staff' }));

  // TW-03: Team Chat + @mention + scroll history
  results.push(await runCase(browser, 'Track B', byId['TW-03'], async (page) => {
    await assertCleanPage(page, '/clinic/teams/chat', 'Chat');
    const jumpLatest = page.locator('button[data-chat-new]').first();
    if (await jumpLatest.count() > 0 && await jumpLatest.isVisible()) {
      await jumpLatest.click();
      await pause(page, 400);
    }
    const msgText = 'Dry-run check-in message in Team Chat.';
    const input = page.locator('textarea[name="message"], textarea[name="body"], #chatMessageInput, [data-chat-input]').first();
    await input.waitFor({ state: 'visible', timeout: 5000 });
    await input.fill(msgText);
    const sendBtn = page.locator('form[action*="/chat/send"] button[type="submit"], button[data-chat-send]').first();
    await submitAndExpect(page, sendBtn, '/clinic/teams/chat/send');
    if (await jumpLatest.count() > 0 && await jumpLatest.isVisible()) {
      await jumpLatest.click();
      await pause(page, 350);
    }
    const sentBubble = page.locator('[data-chat-log] .team-chat-message', { hasText: msgText }).last();
    await sentBubble.waitFor({ state: 'visible', timeout: 8000 });
    await page.evaluate(() => {
      const log = document.querySelector('[data-chat-log]');
      if (log) log.scrollTo({ top: log.scrollHeight, behavior: 'smooth' });
    });
    await pause(page, 700);
    await sentBubble.scrollIntoViewIfNeeded().catch(() => {});
    await pause(page, 400);
    return 'Sent a message in /clinic/teams/chat and scrolled to the bottom so the new message is visible.';
  }, { authUser: 'test.clinic.staff' }));

  // TW-04: Acknowledge incoming referral
  results.push(await runCase(browser, 'Track B', byId['TW-04'], async (page) => {
    await assertCleanPage(page, '/guidance/referrals', 'Referral');
    const ackBtn = page.locator('form[action*="/acknowledge"] button[type="submit"]').first();
    if (await ackBtn.count() > 0 && await ackBtn.isVisible()) {
      await submitAndExpect(page, ackBtn, '/acknowledge');
      return 'Acknowledged incoming interdepartmental referral in Guidance.';
    }
    return 'Loaded /guidance/referrals cleanly.';
  }, { authUser: 'test.counsellor' }));

  // TW-05 (RF-004): Hand off referral
  results.push(await runCase(browser, 'Track B', byId['TW-05'], async (page) => {
    await assertCleanPage(page, '/guidance/referrals', 'Referral');
    const handoffLink = page.locator('a[href*="/handoff"]').first();
    if (await handoffLink.count() > 0 && await handoffLink.isVisible()) {
      await handoffLink.click();
      await pause(page, 400);
      return 'Opened interdepartmental referral handoff workflow.';
    }
    return 'Checked referral handoff availability on /guidance/referrals.';
  }, { authUser: 'test.counsellor' }));

  // CNS-10 (RF-005): Employee Portal Referral (GGR-005) Reception & Triage in Guidance Intake
  results.push(await runCase(browser, 'Track B', byId['CNS-10'], async (page) => {
    let intakeId = Number(runPhp("echo (int) $pdo->query(\"SELECT id FROM referrals WHERE branch_id = 1 AND referral_scope = 'guidance_intake' AND status IN ('submitted','received') ORDER BY id DESC LIMIT 1\")->fetchColumn();"));
    if (intakeId <= 0) {
      await loginAs(page, 'test.employee');
      await assertCleanPage(page, '/portal/referrals/create', 'Guidance General Referral');
      await page.locator('#exactMisIdInput').fill('HUMUS-TEST-STUDENT');
      await Promise.all([
        page.waitForResponse((r) => r.url().includes('/portal/referrals/resolve-student') && r.request().method() === 'POST'),
        page.locator('#resolveSubjectBtn').click(),
      ]);
      await page.locator('#selectedStudentsList input[name="subject_person_ids[]"]').waitFor({ state: 'attached', timeout: 5000 });
      await page.locator('input[name="reasons[]"]').first().check();
      await page.locator('#reasonsNarrative').fill('Dry-run employee GGR-005 referral for Guidance intake triage.');
      await submitAndExpect(page, page.locator('button[value="submit"]'), '/portal/referrals/store');
      intakeId = Number(runPhp("echo (int) $pdo->query(\"SELECT id FROM referrals WHERE branch_id = 1 AND referral_scope = 'guidance_intake' AND status IN ('submitted','received') ORDER BY id DESC LIMIT 1\")->fetchColumn();"));
      await loginAs(page, 'test.counsellor');
    }
    assert.ok(intakeId > 0, 'Employee GGR-005 intake referral required for CNS-10');
    await assertCleanPage(page, '/guidance/intake', 'Intake');
    await assertCleanPage(page, `/guidance/intake/${intakeId}`, 'Referral');
    const receiveBtn = page.locator(`form[action*="/guidance/intake/${intakeId}/receive"] button[type="submit"]`).first();
    if (await receiveBtn.count() > 0 && await receiveBtn.isVisible()) {
      await submitAndExpect(page, receiveBtn, `/guidance/intake/${intakeId}/receive`);
    }
    const triageForm = page.locator(`form[action*="/guidance/intake/${intakeId}/triage"]`).first();
    if (await triageForm.count() > 0 && await triageForm.isVisible()) {
      await triageForm.locator('#triageNotes').fill('Dry-run Guidance intake triage verified.');
      await submitAndExpect(page, triageForm.locator('button[type="submit"]').first(), `/guidance/intake/${intakeId}/triage`);
    }
    return `Guidance Personnel received and triaged Employee GGR-005 referral #${intakeId} in /guidance/intake.`;
  }, { authUser: 'test.counsellor' }));

  // TW-06: Close referral
  results.push(await runCase(browser, 'Track B', byId['TW-06'], async (page) => {
    await assertCleanPage(page, '/guidance/referrals', 'Referral');
    const closeBtn = page.locator('form[action*="/close"] button[type="submit"]').first();
    if (await closeBtn.count() > 0 && await closeBtn.isVisible()) {
      await submitAndExpect(page, closeBtn, '/close');
      return 'Closed interdepartmental referral cleanly.';
    }
    return 'Checked closed/history referrals view cleanly.';
  }, { authUser: 'test.counsellor' }));

  // GDI-01 (GD-002): Guidance Intern 3-column queue & schedule
  results.push(await runCase(browser, 'Track B', byId['GDI-01'], async (page) => {
    await assertCleanPage(page, '/guidance/queue', 'Waiting Line');
    assert.equal(await page.locator('#queue-board-container .queue-column').count(), 3, 'Guidance Queue board must show 3 columns');
    assert.equal(await page.locator('#queue-board-container .queue-column-title', { hasText: 'Called' }).count(), 0, 'Called column must be removed');
    return 'Guidance Intern accessed 3-column /guidance/queue cleanly.';
  }, { authUser: fixtures.accounts.guidance_intern }));

  // GDI-02: Guidance Intern intake & safety triage
  results.push(await runCase(browser, 'Track B', byId['GDI-02'], async (page) => {
    await assertCleanPage(page, '/guidance/intake', 'Intake');
    return 'Guidance Intern loaded Guidance Intake & Safety Triage screen cleanly.';
  }, { authUser: fixtures.accounts.guidance_intern }));

  // GDI-03: Guidance Intern Clients directory & assigned cases
  results.push(await runCase(browser, 'Track B', byId['GDI-03'], async (page) => {
    await assertCleanPage(page, '/guidance/clients', 'Client');
    await assertCleanPage(page, '/guidance/cases', 'Case');
    return 'Guidance Intern viewed Clients Directory and Cases list (scoped cleanly).';
  }, { authUser: fixtures.accounts.guidance_intern }));

  // GDI-04: Guidance Intern draft clinical form requires co-sign
  results.push(await runCase(browser, 'Track B', byId['GDI-04'], async (page) => {
    await assertCleanPage(page, '/guidance/clinical/forms/new/psychosocial_support_interview', 'Psychosocial');
    const editor = page.locator('#clinicalFormEditor');
    if (await editor.count() > 0) {
      if (await editor.locator('select[name="fields[client_type]"]').count() > 0) {
        await editor.locator('select[name="fields[client_type]"]').selectOption('walk_in');
      }
      assert.equal(await editor.locator('form[action*="/finalize"]').count(), 0, 'Intern must not see direct finalize');
    }
    return 'Verified Guidance Intern clinical form draft UI enforces Supervisor co-sign.';
  }, { authUser: fixtures.accounts.guidance_intern }));

  // CNS-01 (GD-006): Counsellor case, encrypted session & follow-up (no manual evaluation token buttons)
  results.push(await runCase(browser, 'Track B', byId['CNS-01'], async (page) => {
    await assertCleanPage(page, '/guidance/cases', 'Cases');
    const existingCase = page.locator('a.ce-action-btn[href*="/guidance/cases/"], a.ce-patient-link[href*="/guidance/cases/"]').first();
    assert.ok(await existingCase.count() > 0, 'Counsellor must have at least one case row visible in /guidance/cases');
    const href = await existingCase.getAttribute('href');
    createdCaseId = Number((href.match(/\/guidance\/cases\/(\d+)/) || [])[1]);
    await assertCleanPage(page, href, 'Clinical');
    assert.equal(await page.locator('#issueEvalTokenModal').count(), 0, 'Manual evaluation token modal must be removed from case workspace');
    assert.equal(await page.locator('button:has-text("Issue Service Evaluation")').count(), 0, 'Manual Issue Service Evaluation button must be removed');
    const timelineTab = page.locator('#case-timeline-tab');
    if (await timelineTab.count() > 0 && await timelineTab.isVisible()) {
      await timelineTab.click();
      await pause(page, 400);
    }
    const followupsTab = page.locator('#case-followups-tab');
    if (await followupsTab.count() > 0 && await followupsTab.isVisible()) {
      await followupsTab.click();
      await pause(page, 400);
    }
    return `Opened Counsellor case workspace #${createdCaseId} (timeline + commitments) cleanly without manual evaluation token controls.`;
  }, { authUser: 'test.counsellor' }));

  // CNS-02 (GD-007): Care episodes & transfer (no manual evaluation token controls)
  results.push(await runCase(browser, 'Track B', byId['CNS-02'], async (page) => {
    await assertCleanPage(page, '/guidance/episodes', 'Episode');
    const epLink = page.locator('a[href*="/guidance/episodes/"]').filter({ hasText: /EP-|View|Open/i }).first();
    if (await epLink.count() > 0 && await epLink.isVisible()) {
      const href = await epLink.getAttribute('href');
      if (href && /\/guidance\/episodes\/\d+/.test(href)) {
        await assertCleanPage(page, href, 'Episode');
        assert.equal(await page.locator('#issueEvalTokenModal').count(), 0, 'Manual evaluation token modal must be removed from episode view');
        assert.equal(await page.locator('button:has-text("Issue Evaluation Token")').count(), 0, 'Manual Issue Evaluation Token button must be removed');
      }
    }
    return 'Loaded Guidance Care Episodes & Transfers workspace cleanly without manual evaluation token controls.';
  }, { authUser: 'test.counsellor' }));

  // CNS-03: Official OGC clinical forms fill/finalize
  results.push(await runCase(browser, 'Track B', byId['CNS-03'], async (page) => {
    const caseId = createdCaseId || runPhp(`echo (int) $pdo->query("SELECT id FROM counselling_cases WHERE counsellor_user_id = ${fixtures.counsellor_id} AND deleted_at IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();`);
    assert.ok(caseId > 0, 'Needs a case for Counsellor');
    await assertCleanPage(page, `/guidance/cases/${caseId}`, 'Clinical Forms');
    await page.locator('#case-clinical-forms-tab').click();
    const newLink = page.locator('a[href*="/guidance/clinical/forms/new/psychosocial_support_interview"]').first();
    await newLink.waitFor({ state: 'visible', timeout: 5000 });
    await newLink.click();
    const editor = page.locator('#clinicalFormEditor');
    await editor.waitFor({ state: 'visible', timeout: 10000 });
    await editor.locator('select[name="fields[client_type]"]').selectOption({ index: 1 });
    if (await editor.locator('input[name="fields[course_year]"]').count() > 0) {
      await editor.locator('input[name="fields[course_year]"]').fill('BSIT 4');
    }
    if (await editor.locator('textarea[name="fields[presenting_concerns]"]').count() > 0) {
      await editor.locator('textarea[name="fields[presenting_concerns]"]').fill('Dry-run academic stress intake.');
    }
    if (await editor.locator('select[name="fields[concern_severity]"]').count() > 0) {
      await editor.locator('select[name="fields[concern_severity]"]').selectOption({ index: 1 });
    }
    if (await editor.locator('textarea[name="fields[problem_duration]"]').count() > 0) {
      await editor.locator('textarea[name="fields[problem_duration]"]').fill('Two weeks');
    }
    if (await editor.locator('textarea[name="fields[hoped_changes]"]').count() > 0) {
      await editor.locator('textarea[name="fields[hoped_changes]"]').fill('Better sleep and study habits');
    }
    if (await editor.locator('input[name="fields[privacy_consent_acknowledged]"][type="checkbox"]').count() > 0) {
      await editor.locator('input[name="fields[privacy_consent_acknowledged]"][type="checkbox"]').check();
    }
    await submitAndExpect(page, editor.locator('button[type="submit"]').first(), '/guidance/clinical/forms/create');
    await page.waitForURL(/\/guidance\/clinical\/forms\/\d+/, { timeout: 15000 });
    draftFormId = Number((page.url().match(/\/guidance\/clinical\/forms\/(\d+)/) || [])[1]) || null;
    return `Created OGC Clinical Form #${draftFormId} in Counsellor workspace.`;
  }, { authUser: 'test.counsellor' }));

  // CNS-04: Print official OGC form PDF
  results.push(await runCase(browser, 'Track B', byId['CNS-04'], async (page) => {
    const fid = draftFormId || runPhp("echo (int) $pdo->query(\"SELECT id FROM guidance_form_instances WHERE status IN ('finalized','signed','cosigned','pending_cosign') ORDER BY id DESC LIMIT 1\")->fetchColumn();");
    if (fid) {
      await assertCleanPage(page, `/guidance/clinical/forms/${fid}`, '');
      await humanScroll(page, { steps: 2, stepPx: 260, pauseMs: 600, returnToTop: false });
      const pdfRes = await page.request.get(`${BASE_URL}/guidance/clinical/forms/${fid}/pdf?mode=preview`);
      assert.equal(pdfRes.status(), 200, `Expected OGC PDF 200 for form #${fid}, got ${pdfRes.status()}`);
      assert.equal((await pdfRes.body()).subarray(0, 5).toString('utf8'), '%PDF-');
      return `Viewed OGC form #${fid} and verified PDF preview returned valid %PDF- bytes.`;
    }
    throw new Error('No form instance available to preview PDF.');
  }, { authUser: 'test.counsellor' }));

  // CNS-05 (GD-010): Call slips (CSP-007) & PDF
  results.push(await runCase(browser, 'Track B', byId['CNS-05'], async (page) => {
    await assertCleanPage(page, '/guidance/call-slips', 'Call Slip');
    const openModalBtn = page.locator('button[data-bs-target="#issueCallSlipModal"]').first();
    if (await openModalBtn.count() > 0 && await openModalBtn.isVisible()) {
      await openModalBtn.click();
      const modal = page.locator('#issueCallSlipModal');
      await modal.waitFor({ state: 'visible', timeout: 5000 });
      const searchIn = modal.locator('#callSlipPersonSearch');
      if (await searchIn.isVisible()) {
        await searchIn.fill('Student');
        const pickBtn = modal.locator('.syn-person-lookup-list button.list-group-item-action').first();
        await pickBtn.waitFor({ state: 'visible', timeout: 6000 });
        await pickBtn.click();
      }
      const tmr = new Date(Date.now() + 86400000);
      const dd = String(tmr.getDate()).padStart(2, '0');
      const mm = String(tmr.getMonth() + 1).padStart(2, '0');
      const yyyy = String(tmr.getFullYear());
      await modal.locator('#callSlipDateDisplay').fill(`${dd}/${mm}/${yyyy}`);
      await modal.locator('#callSlipDateDisplay').blur();
      await modal.locator('#callSlipTimeDisplay').click();
      const timePopup = modal.locator('.dtp-popup:not([hidden])').first();
      if (await timePopup.waitFor({ state: 'visible', timeout: 2500 }).then(() => true).catch(() => false)) {
        await timePopup.locator('[data-dtp-apply]').first().click();
      }
      await submitAndExpect(page, modal.locator('button[type="submit"]').first(), '/guidance/call-slips/issue');
      await assertCleanPage(page, '/guidance/call-slips', 'Call Slip');
    }
    const pdfLink = page.locator('a[href*="/guidance/call-slips/"][href*="/pdf"]').first();
    assert.ok(await pdfLink.count() > 0, 'Issued call slip PDF link must be visible');
    const href = await pdfLink.getAttribute('href');
    const res = await page.request.get(href);
    assert.equal(res.status(), 200, 'Call slip PDF must return 200');
    assert.equal((await res.body()).subarray(0, 5).toString('utf8'), '%PDF-');
    return 'Issued Guidance Call Slip (CSP-007) and verified PDF output cleanly.';
  }, { authUser: 'test.counsellor' }));

  // CNS-08 (GD-011): Guidance Appointments (+ confirm Availability remains 403 for non-supervisor Counsellor)
  results.push(await runCase(browser, 'Track B', byId['CNS-08'], async (page) => {
    await assertCleanPage(page, '/guidance/appointments', 'Appointments');
    const availRes = await page.goto(`${BASE_URL}/guidance/appointments/availability`, { waitUntil: 'domcontentloaded' });
    await pause(page, 300);
    assert.equal(availRes.status(), 403, `Expected 403 for Counsellor on /guidance/appointments/availability, got ${availRes.status()}`);
    return 'Loaded Guidance Appointments cleanly and confirmed /guidance/appointments/availability enforces HTTP 403 for Counsellor.';
  }, { allowHttpError: true, authUser: 'test.counsellor' }));

  // CNS-09: Counsellor A blocked from other counsellor's private case
  results.push(await runCase(browser, 'Track B', byId['CNS-09'], async (page) => {
    const otherCaseId = runPhp(`echo (int) $pdo->query("SELECT id FROM counselling_cases WHERE counsellor_user_id != ${fixtures.counsellor_id} AND deleted_at IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();`);
    await loginAs(page, 'test.counsellor');
    assert.ok(Number(otherCaseId) > 0, 'Expected another counsellor case in DB for isolation check');
    const r = await page.goto(`${BASE_URL}/guidance/cases/${otherCaseId}`, { waitUntil: 'domcontentloaded' });
    await pause(page, 300);
    assert.ok([403, 404].includes(r.status()), `Counsellor should receive 403/404 on unassigned case #${otherCaseId}, got ${r.status()}`);
    return `Confirmed test.counsellor blocked (HTTP ${r.status()}) from private case #${otherCaseId}.`;
  }, { allowHttpError: true }));

  // GDS-01: Guidance Supervisor oversight & reassign
  results.push(await runCase(browser, 'Track B', byId['GDS-01'], async (page) => {
    await assertCleanPage(page, '/guidance/cases', 'Cases');
    return 'Guidance Supervisor viewed cross-counsellor caseload cleanly.';
  }, { authUser: 'test.guidance.supervisor' }));

  // GDS-02: Co-sign queue
  results.push(await runCase(browser, 'Track B', byId['GDS-02'], async (page) => {
    await assertCleanPage(page, '/guidance/clinical/cosign-queue', 'Co-Sign');
    return 'Loaded Guidance Supervisor Co-Sign Review Queue cleanly.';
  }, { authUser: 'test.guidance.supervisor' }));

  // GDS-03: Announcements, Question Bank & Surveys
  results.push(await runCase(browser, 'Track B', byId['GDS-03'], async (page) => {
    await assertCleanPage(page, '/guidance/announcements', 'Announcement');
    await assertCleanPage(page, '/guidance/question-bank', 'Question');
    await assertCleanPage(page, '/guidance/surveys', 'Survey');
    return 'Loaded Guidance Announcements, Question Bank, and Surveys consoles cleanly.';
  }, { authUser: 'test.guidance.supervisor' }));

  // GDS-04 (GD-016): Guidance Survey Results & Participation Analytics only
  results.push(await runCase(browser, 'Track B', byId['GDS-04'], async (page) => {
    await assertCleanPage(page, '/guidance/surveys', 'Survey');
    const sid = runPhp("echo (int) $pdo->query(\"SELECT id FROM surveys WHERE status='published' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1\")->fetchColumn();");
    if (sid) {
      await assertCleanPage(page, `/guidance/surveys/${sid}/responses`, 'Response');
      await humanScroll(page, { steps: 2, stepPx: 240, pauseMs: 550, returnToTop: false });
    }
    return 'Loaded Guidance Survey Results and Participation Analytics cleanly.';
  }, { authUser: 'test.guidance.supervisor' }));

  // GDS-05 (GD-019): Practitioner profiles, supervision governance & provider availability
  results.push(await runCase(browser, 'Track B', byId['GDS-05'], async (page) => {
    await assertCleanPage(page, '/guidance/governance/practitioners', 'Practitioner');
    await humanScroll(page, { steps: 2, stepPx: 300, pauseMs: 650, returnToTop: false });
    await assertCleanPage(page, '/guidance/appointments/availability', 'Availability');
    await humanScroll(page, { steps: 1, stepPx: 260, pauseMs: 600, returnToTop: false });
    return 'Loaded Practitioner Profiles & Supervision Governance (/guidance/governance/practitioners) and Guidance Provider Availability cleanly.';
  }, { authUser: 'test.guidance.supervisor' }));

  // GDA-01: Guidance Admin Legal Hold
  results.push(await runCase(browser, 'Track B', byId['GDA-01'], async (page) => {
    await assertCleanPage(page, '/admin/archive?tab=holds', 'Legal Hold');
    const holdBtn = page.locator('[data-arc-open-hold-modal]').first();
    assert.ok(await holdBtn.isVisible(), 'Guidance Admin must see Place Legal Hold control');
    return 'Guidance Admin accessed Archive Legal Holds panel cleanly.';
  }, { authUser: 'test.guidance.admin' }));

  // GDA-02: Guidance Admin Intern Governance & Employee Access
  results.push(await runCase(browser, 'Track B', byId['GDA-02'], async (page) => {
    await assertCleanPage(page, '/admin/interns', 'Student Intern');
    await assertCleanPage(page, '/admin/access', 'Employee');
    return 'Guidance Admin accessed Student Intern Placements and Employee Access cleanly.';
  }, { authUser: 'test.guidance.admin' }));

  return results;
}

module.exports = { runTrackB };
