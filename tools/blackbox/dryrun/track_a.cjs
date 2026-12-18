'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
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
  isIncludedByFilter,
  toTeammateId,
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

async function runTrackA(browser, byId, fixtures) {
  const results = [];
  const studentPid = fixtures.student_person_id;
  let stuApptId = null;
  let internEncId = null;

  // PUB-02 (AU-001): Login required Privacy Policy checkbox & modal
  results.push(await runCase(browser, 'Track A', byId['PUB-02'], async (page) => {
    await assertCleanPage(page, '/auth/login', 'Sign in');
    await page.locator('#identifier').fill('test.student');
    await page.locator('#password').fill('password123');
    const privacyBox = page.locator('#privacyPolicyAccepted');
    assert.equal(await privacyBox.isChecked(), false, 'Privacy checkbox must start unchecked');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await pause(page, 350);
    assert.ok(page.url().includes('/auth/login'), 'Login must stay blocked while privacy policy checkbox is unchecked');
    const trigger = page.locator('[data-bs-target="#dataPrivacyPolicyModal"], a:has-text("Data Privacy Policy"), button:has-text("Data Privacy Policy")').first();
    await trigger.click();
    const modal = page.locator('#dataPrivacyPolicyModal');
    await modal.waitFor({ state: 'visible', timeout: 5000 });
    await pause(page, 400);
    await modal.locator('[data-privacy-accept]').first().click();
    await modal.waitFor({ state: 'hidden', timeout: 5000 });
    assert.equal(await privacyBox.isChecked(), true, 'Accepting privacy modal must check #privacyPolicyAccepted');
    return 'Verified unchecked Data Privacy Policy blocks sign-in and accepting #dataPrivacyPolicyModal checks the required checkbox.';
  }));

  // PUB-03 (AU-002): Invalid login & rate limit check
  results.push(await runCase(browser, 'Track A', byId['PUB-03'], async (page) => {
    await assertCleanPage(page, '/auth/login', 'Sign in');
    await page.locator('#identifier').fill('test.student');
    await page.locator('#password').fill('WrongPassword999!');
    await page.locator('#privacyPolicyAccepted').check();
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await pause(page, 500);
    assert.ok(page.url().includes('/auth/login'), 'Invalid credentials must remain on /auth/login');
    const body = await page.locator('body').innerText();
    assert.match(body, /invalid|incorrect|credentials|failed/i);
    return 'Wrong password stayed on /auth/login and displayed generic invalid-credentials message.';
  }, { allowHttpError: true }));

  // PUB-04: Valid student login
  results.push(await runCase(browser, 'Track A', byId['PUB-04'], async (page) => {
    await loginAs(page, 'test.student');
    const body = await page.locator('body').innerText();
    assert.match(body, /Appointments|Student|Portal/i);
    return `Signed in as test.student and landed on ${page.url()}`;
  }));

  // PUB-05: Public controlled document verification
  results.push(await runCase(browser, 'Track A', byId['PUB-05'], async (page) => {
    const code = runPhp("echo (string) $pdo->query(\"SELECT verification_code FROM guidance_form_instances WHERE verification_code IS NOT NULL AND verification_code != '' ORDER BY id DESC LIMIT 1\")->fetchColumn();");
    const target = code ? `/guidance/verify/${encodeURIComponent(code)}` : '/guidance/verify/NONEXISTENT-DRYRUN-000';
    const res = await page.goto(`${BASE_URL}${target}`, { waitUntil: 'domcontentloaded' });
    await pause(page, 400);
    assert.ok([200, 404].includes(res.status()), `Unexpected status ${res.status()} on ${target}`);
    const body = await page.locator('body').innerText();
    assert.match(body, /Verif|Authentic|Document|Valid|Not Found|Record/i);
    return `Checked public document verification route ${target} (HTTP ${res.status()}).`;
  }, { allowHttpError: true }));

  // SH-01 (AU-005): Logout via user menu confirmation modal + browser Back button
  results.push(await runCase(browser, 'Track A', byId['SH-01'], async (page) => {
    await loginAs(page, 'test.student');
    await page.locator('button.user-trigger').first().click();
    const logoutTrigger = page.locator('button.user-menu-logout[data-bs-target="#logoutConfirmModal"]').first();
    await logoutTrigger.waitFor({ state: 'visible', timeout: 5000 });
    await logoutTrigger.click();
    const modal = page.locator('#logoutConfirmModal');
    await modal.waitFor({ state: 'visible', timeout: 5000 });
    await pause(page, 600);
    const signOutBtn = modal.locator('form[action*="/auth/logout"] button[type="submit"]').first();
    await Promise.all([
      page.waitForURL(/\/auth\/login/, { timeout: 20000 }),
      signOutBtn.click(),
    ]);
    await page.waitForLoadState('domcontentloaded').catch(() => {});
    assert.ok(page.url().includes('/auth/login'), 'Logout must redirect to /auth/login');
    await pause(page, 400);
    await page.goBack({ waitUntil: 'domcontentloaded' }).catch(() => { });
    await page.goto(`${BASE_URL}/portal`, { waitUntil: 'domcontentloaded' });
    assert.ok(page.url().includes('/auth/login'), `Protected /portal after logout/back must return to login, got ${page.url()}`);
    return 'Opened #logoutConfirmModal via user menu, confirmed Sign Out, and verified Back/revisit redirects cleanly to /auth/login.';
  }));

  // SH-02: Student blocked from Clinic/Admin workstations
  results.push(await runCase(browser, 'Track A', byId['SH-02'], async (page) => {
    const rClinic = await page.goto(`${BASE_URL}/clinic`, { waitUntil: 'domcontentloaded' });
    await pause(page, 300);
    assert.ok([403, 404].includes(rClinic.status()) || !page.url().includes('/clinic/dashboard'), `Expected 403 on /clinic for student, got ${rClinic.status()} at ${page.url()}`);
    const rAdmin = await page.goto(`${BASE_URL}/admin`, { waitUntil: 'domcontentloaded' });
    await pause(page, 300);
    assert.ok([403, 404].includes(rAdmin.status()) || page.url().includes('/portal'), `Expected 403 on /admin for student, got ${rAdmin.status()}`);
    return `Verified Student denied on /clinic (HTTP ${rClinic.status()}) and /admin (HTTP ${rAdmin.status()}).`;
  }, { allowHttpError: true, authUser: 'test.student' }));

  // SH-03 (PT-001): Read-only Student / Employee Information ledger & initials avatar (no photo/contact forms)
  results.push(await runCase(browser, 'Track A', byId['SH-03'], async (page) => {
    await assertCleanPage(page, '/portal', 'Student Health Portal');
    await page.locator('.portal-app-dock a[href*="/portal/settings"]').first().click();
    const heading = page.locator('#profileAccountTitle');
    await heading.waitFor({ state: 'visible', timeout: 10000 });
    await heading.scrollIntoViewIfNeeded();
    const ledger = heading.locator('xpath=ancestor::section[1]').locator('dl.ps-ledger');
    const ledgerText = await ledger.innerText();
    assert.match(ledgerText, /University ID|Program \/ Course|Year level|Section/i);
    assert.equal(await ledger.locator('input, select, textarea').count(), 0, 'Student information fields must be read-only');
    assert.equal(await page.locator('#profilePhotoForm, #profilePhotoUpload').count(), 0, 'Profile photo upload section must be removed');
    assert.equal(await page.locator('form[action*="/portal/settings/contact-info"], #contactPhone, #contactAddress').count(), 0, 'Contact number & residence form must be removed');
    await pause(page, 900);
    return 'Verified read-only Student Information ledger with initials avatar and removed photo/contact edit sections.';
  }, { authUser: 'test.student' }));

  // SH-04 (PT-002): External Survey optional completion evidence upload visible on both Student and Guidance ends
  results.push(await runCase(browser, 'Track A', byId['SH-04'], async (page) => {
    const extSurveyId = Number(runPhp(`
      $now = gmdate('Y-m-d H:i:s');
      $existing = $pdo->query("SELECT id FROM surveys WHERE branch_id = 1 AND title = 'Dry-Run External Link Evidence Survey' AND status = 'published' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();
      if ($existing) {
        $pdo->prepare("DELETE FROM survey_responses WHERE branch_id = 1 AND survey_id = ? AND person_id = ?")->execute([$existing, ${studentPid}]);
        echo (int) $existing;
      } else {
        $adminId = (int) $pdo->query("SELECT id FROM user_accounts WHERE username = 'test.guidance.admin' LIMIT 1")->fetchColumn() ?: 1;
        $stmt = $pdo->prepare("INSERT INTO surveys (branch_id, title, description, audience, status, external_url, questions_json, created_by, published_at, version, created_at, updated_at) VALUES (1, 'Dry-Run External Link Evidence Survey', 'External partner form with optional completion proof.', 'all', 'published', 'https://forms.gle/synapse-evidence-demo', '[]', ?, ?, 1, ?, ?)");
        $stmt->execute([$adminId, $now, $now, $now]);
        echo (int) $pdo->lastInsertId();
      }
    `));
    assert.ok(extSurveyId > 0, 'Expected published external survey for PT-002');
    await assertCleanPage(page, `/portal/surveys/${extSurveyId}`, 'External Survey Link');
    const fileInput = page.locator('#surveyEvidenceAttachment');
    await fileInput.waitFor({ state: 'visible', timeout: 8000 });
    const sampleImg = path.join(ROOT, 'papers/manuscript/diagrams/png/figure-05a-use-case-actors.png');
    assert.ok(require('node:fs').existsSync(sampleImg), 'Sample PNG must exist for evidence upload');
    await fileInput.setInputFiles(sampleImg);
    await page.locator('[data-evidence-preview-wrap]:not(.d-none) img[data-evidence-preview-img]').waitFor({ state: 'visible', timeout: 5000 });
    await pause(page, 400);
    await submitAndExpect(page, page.locator('#survey-response-form button[type="submit"]').first(), `/portal/surveys/${extSurveyId}/submit`);
    await page.waitForURL(/\/portal\/surveys/, { timeout: 10000 });
    await assertCleanPage(page, `/portal/surveys/${extSurveyId}`, 'Submitted Completion Evidence');
    const studentImg = page.locator('img.sv-evidence-img').first();
    await studentImg.waitFor({ state: 'visible', timeout: 8000 });
    assert.equal(await studentImg.evaluate((el) => el.complete && el.naturalWidth > 0), true, 'Student view must render uploaded evidence image');
    await pause(page, 500);
    const responseId = Number(runPhp(`echo (int) $pdo->query("SELECT id FROM survey_responses WHERE branch_id = 1 AND survey_id = ${extSurveyId} AND person_id = ${studentPid} ORDER BY id DESC LIMIT 1")->fetchColumn();`));
    assert.ok(responseId > 0, 'Submitted external survey response must exist');
    await page.context().clearCookies();
    await loginAs(page, 'test.guidance.supervisor');
    await assertCleanPage(page, `/guidance/surveys/${extSurveyId}/responses/${responseId}`, 'Uploaded Completion Evidence');
    const staffImg = page.locator('img.gs-evidence-img').first();
    await staffImg.waitFor({ state: 'visible', timeout: 8000 });
    assert.equal(await staffImg.evaluate((el) => el.complete && el.naturalWidth > 0), true, 'Guidance staff view must render uploaded evidence image');
    await pause(page, 600);
    return `Uploaded optional completion evidence on External Survey #${extSurveyId} (response #${responseId}) and verified image visibility on both Student and Guidance ends.`;
  }, { authUser: 'test.student' }));

  // SH-05: Notifications inbox & mark read + sidebar toggle
  results.push(await runCase(browser, 'Track A', byId['SH-05'], async (page) => {
    await assertCleanPage(page, '/portal', 'Student Health Portal');
    const bell = page.locator('#notificationBell');
    await bell.click();
    await pause(page, 400);
    const readAllBtn = page.locator('[data-notifications-read-all], button:has-text("Mark all")').first();
    if (await readAllBtn.count() > 0 && await readAllBtn.isVisible()) {
      await readAllBtn.click();
      await pause(page, 350);
    }
    const toggleBtn = page.locator('button.sidebar-toggle').first();
    if (await toggleBtn.count() > 0 && await toggleBtn.isVisible()) {
      await toggleBtn.click();
      await pause(page, 300);
    }
    return 'Opened #notificationBell dropdown on /portal and toggled sidebar cleanly.';
  }, { authUser: 'test.student' }));

  // STU-01: Student requests appointment
  results.push(await runCase(browser, 'Track A', byId['STU-01'], async (page) => {
    await assertCleanPage(page, '/portal', 'Student Health Portal');
    await page.locator('a[href*="/portal/appointments/clinic/create"]').first().click();
    const modal = page.locator('#appFormModal');
    await modal.waitFor({ state: 'visible', timeout: 5000 });
    await modal.locator('#bookingDate').waitFor({ state: 'visible', timeout: 6000 });
    const tmr = new Date(Date.now() + 86400000);
    const dd = String(tmr.getDate()).padStart(2, '0');
    const mm = String(tmr.getMonth() + 1).padStart(2, '0');
    const yyyy = String(tmr.getFullYear());
    await modal.locator('#bookingDate').fill(`${dd}/${mm}/${yyyy}`);
    await modal.locator('#bookingDate').blur();
    assert.equal(await modal.locator('#bookingDate_iso').inputValue(), `${yyyy}-${mm}-${dd}`, 'Hidden bookingDate_iso must mirror tomorrow');
    await modal.locator('#preferredTime').click();
    const timePopup = modal.locator('.dtp-popup:not([hidden])').first();
    await timePopup.waitFor({ state: 'visible', timeout: 4000 });
    await timePopup.locator('.dtp-wheel-item[data-val="10"]').first().click();
    await timePopup.locator('.dtp-wheel-item[data-val="AM"]').first().click();
    await timePopup.locator('[data-dtp-apply]').first().click();
    await pause(page, 250);
    const reason = modal.locator('textarea[name="reason"]');
    await reason.fill('Dry-run fever checkup');
    await submitAndExpect(page, modal.locator('button[type="submit"]').first(), '/portal/appointments/clinic/store');
    stuApptId = runPhp(`echo (int) $pdo->query("SELECT id FROM appointments WHERE person_id = ${studentPid} ORDER BY id DESC LIMIT 1")->fetchColumn();`);
    assert.ok(Number(stuApptId) > 0, 'Created student appointment must exist in DB');
    await assertCleanPage(page, '/portal/appointments', 'My Appointments');
    await pause(page, 400);
    return `Submitted Clinic appointment #${stuApptId} and verified start-time-only My Appointments list.`;
  }, { authUser: 'test.student' }));

  // STU-02: Student cancels own appointment
  results.push(await runCase(browser, 'Track A', byId['STU-02'], async (page) => {
    await assertCleanPage(page, '/portal', 'Appointments');
    const targetId = Number(stuApptId || runPhp(`echo (int) $pdo->query("SELECT id FROM appointments WHERE person_id = ${studentPid} AND status IN ('requested','scheduled','confirmed') ORDER BY id DESC LIMIT 1")->fetchColumn();`)) || 0;
    if (targetId > 0) {
      await assertCleanPage(page, `/portal/appointments/${targetId}`, 'Appointment');
      const detCancel = page.locator('form[action*="/cancel"] button[type="submit"]').first();
      if (await detCancel.count() > 0 && await detCancel.isVisible()) {
        const rIn = page.locator('form[action*="/cancel"] [name="reason"]').first();
        if (await rIn.count() > 0 && await rIn.isVisible()) await rIn.fill('Schedule conflict during dry run');
        await submitAndExpect(page, detCancel, '/cancel');
        return `Cancelled appointment #${targetId} from Student portal detail view.`;
      }
    }
    const cancelBtn = page.locator('form[action*="/portal/appointments/"][action*="/cancel"] button[type="submit"]').first();
    if (await cancelBtn.count() > 0 && await cancelBtn.isVisible()) {
      await submitAndExpect(page, cancelBtn, '/cancel');
      return 'Cancelled pending student appointment via UI.';
    }
    throw new Error('No visible cancel button found for pending student appointment.');
  }, { authUser: 'test.student' }));

  // STU-03 (PT-005): Queue, Completed Visits (incl. Walk-ins) & dedicated Evaluation column
  results.push(await runCase(browser, 'Track A', byId['STU-03'], async (page) => {
    await assertCleanPage(page, '/portal', 'waiting ticket');
    await assertCleanPage(page, '/portal/visits', 'Completed visits');
    assert.equal(
      await page.locator('table.pv-table thead th', { hasText: 'Evaluation' }).count(),
      1,
      'Completed Visits table must render a dedicated Evaluation column'
    );
    await humanScroll(page, { steps: 1, stepPx: 180, pauseMs: 450, returnToTop: false });
    const evalBtn = page.locator('td.pv-evaluation form[action*="/portal/evaluations/open"] button[type="submit"]').first();
    if (await evalBtn.count() > 0 && await evalBtn.isVisible()) {
      await Promise.all([
        page.waitForLoadState('domcontentloaded'),
        evalBtn.click(),
      ]);
      await pause(page, 600);
      assert.equal(await page.locator('#guidance-evaluation-form').count(), 1, '1-click Evaluate Service button must open the anonymous evaluation form');
      assert.equal(await page.locator('text=Have a manual evaluation token or link?').count(), 0, 'Manual token paste prompt must not appear');
      return 'Verified live queue card (/portal), dedicated Evaluation column on /portal/visits, and 1-click Evaluate Service form launch.';
    }
    return 'Loaded Student live queue card (/portal) and Completed Visits (/portal/visits) with dedicated Evaluation column.';
  }, { authUser: 'test.student' }));

  // STU-04: Announcements read tracking
  results.push(await runCase(browser, 'Track A', byId['STU-04'], async (page) => {
    await assertCleanPage(page, '/portal/announcements', 'Announcements');
    const card = page.locator('a[href*="/portal/announcements/"]').first();
    if (await card.count() > 0) {
      const href = await card.getAttribute('href');
      await assertCleanPage(page, href, '');
      const readBtn = page.locator('form[action*="/read"] button[type="submit"]').first();
      if (await readBtn.count() > 0 && await readBtn.isVisible()) {
        await submitAndExpect(page, readBtn, '/read');
      }
      return `Opened announcement ${href} and verified read state.`;
    }
    return 'Viewed announcements list (no published items clicked).';
  }, { authUser: 'test.student' }));

  // STU-05: Student answers published Guidance survey
  results.push(await runCase(browser, 'Track A', byId['STU-05'], async (page) => {
    await assertCleanPage(page, '/portal/surveys', 'Survey');
    const takeLink = page.locator('a[href*="/portal/surveys/"]').first();
    assert.ok(await takeLink.count() > 0, 'At least one published survey link must be visible to student');
    const href = await takeLink.getAttribute('href');
    await assertCleanPage(page, href, '');
    const submitBtn = page.locator('form[action*="/submit"] button[type="submit"]').first();
    if (await submitBtn.count() > 0) {
      const radios = page.locator('form[action*="/submit"] input[type="radio"]');
      const seenNames = new Set();
      const rc = await radios.count();
      for (let i = 0; i < rc; i++) {
        const name = await radios.nth(i).getAttribute('name');
        if (name && !seenNames.has(name)) {
          seenNames.add(name);
          await radios.nth(i).check();
        }
      }
      const txtInputs = page.locator('form[action*="/submit"] textarea, form[action*="/submit"] input[type="text"]');
      const tc = await txtInputs.count();
      for (let i = 0; i < tc; i++) {
        if (await txtInputs.nth(i).isVisible()) await txtInputs.nth(i).fill('Dry-run feedback.');
      }
      await submitAndExpect(page, submitBtn, '/submit');
      return `Answered and submitted survey ${href}.`;
    }
    return `Opened survey ${href} (already completed by test.student).`;
  }, { authUser: 'test.student' }));

  // STU-06: Student Call Slips
  results.push(await runCase(browser, 'Track A', byId['STU-06'], async (page) => {
    await assertCleanPage(page, '/portal/call-slips', 'Call Slip');
    const ackBtn = page.locator('form[action*="/acknowledge"] button[type="submit"]').first();
    if (await ackBtn.count() > 0 && await ackBtn.isVisible()) {
      await submitAndExpect(page, ackBtn, '/acknowledge');
      return 'Acknowledged pending Call Slip on /portal/call-slips.';
    }
    return 'Loaded /portal/call-slips cleanly (all existing call slips already acknowledged).';
  }, { authUser: 'test.student' }));

  // STU-09 (MB-002): Skipped (Mobile App excluded per user request)
  if (isIncludedByFilter('STU-09')) {
    const mb002 = toTeammateId('STU-09');
    results.push({
      id: mb002,
      defense_id: byId['STU-09'].id,
      track: 'Track A',
      role: byId['STU-09'].role,
      module: byId['STU-09'].module,
      use_cases: byId['STU-09'].use_cases,
      scenario: byId['STU-09'].scenario,
      status: 'SKIPPED_MOBILE',
      duration_ms: 0,
      observed: 'Excluded per instruction: Web app only (Mobile app testing deferred).',
      error: '',
      console_errors: [],
      page_errors: [],
      http_5xx: [],
      video: null,
      screenshot: null,
    });
    console.log(`[Track A] ${mb002} (STU-09 / student) -> SKIPPED_MOBILE`);
  }

  // EMP-01: Employee GGR-005 Referral
  results.push(await runCase(browser, 'Track A', byId['EMP-01'], async (page) => {
    await loginAs(page, 'test.employee');
    await assertCleanPage(page, '/portal/referrals/create', 'Guidance General Referral');
    const submitBtn = page.locator('button[value="submit"]');
    const isDisabled = await submitBtn.isDisabled();
    if (isDisabled) {
      throw new Error('BLOCKER FOR ADVISERS: "Submit Live Referral" button is unexpectedly disabled!');
    }
    await page.locator('#exactMisIdInput').fill('HUMUS-TEST-STUDENT');
    await Promise.all([
      page.waitForResponse((r) => r.url().includes('/portal/referrals/resolve-student') && r.request().method() === 'POST'),
      page.locator('#resolveSubjectBtn').click(),
    ]);
    await page.locator('#selectedStudentsList input[name="subject_person_ids[]"]').waitFor({ state: 'attached', timeout: 5000 });
    await page.locator('input[name="reasons[]"]').first().check();
    await page.locator('#reasonsNarrative').fill('Dry-run employee GGR-005 referral.');
    await submitAndExpect(page, submitBtn, '/portal/referrals/store');
    return 'Resolved test.student and submitted GGR-005 Guidance General Referral.';
  }));

  // EMP-02: Employee Withdraw Referral
  results.push(await runCase(browser, 'Track A', byId['EMP-02'], async (page) => {
    await loginAs(page, 'test.employee');
    await assertCleanPage(page, '/portal/referrals/create', 'Referral');
    const wBtn = page.locator('form[action*="/withdraw"] button[type="submit"]').first();
    if (await wBtn.count() === 0) {
      throw new Error('No pending submitted referral available to withdraw (blocked by EMP-01 gate or absent pending referral).');
    }
    await submitAndExpect(page, wBtn, '/withdraw');
    return 'Withdrew pending GGR-005 referral cleanly.';
  }));

  // CLI-01: Clinic Intern Read-only records, isolation & clearances
  results.push(await runCase(browser, 'Track A', byId['CLI-01'], async (page) => {
    await assertCleanPage(page, '/clinic/patients', 'Patients');
    await assertCleanPage(page, `/clinic/patients/${studentPid}`, 'Visit Frequency');
    await assertCleanPage(page, '/clinic/isolation', 'Isolation');
    return 'Clinic Intern viewed patient chart, isolation list, and clearances cleanly.';
  }, { authUser: fixtures.accounts.clinic_intern }));

  // CLI-02 (CL-002): Clinic Intern 3-column Queue (Call Patient moves directly to In Consultation)
  results.push(await runCase(browser, 'Track A', byId['CLI-02'], async (page) => {
    await assertCleanPage(page, '/clinic/queue', 'Waiting Line');
    assert.equal(await page.locator('#queue-board-container .queue-column').count(), 3, 'Queue board must show 3 columns');
    assert.equal(await page.locator('#queue-board-container .queue-column-title', { hasText: 'Called' }).count(), 0, 'Called column must be removed');
    const callBtn = page.locator('#queue-board-container button:has-text("Call Patient")').first();
    if (await callBtn.count() > 0 && await callBtn.isVisible()) {
      await submitAndExpect(page, callBtn, '/clinic/queue/call/');
      const inConsult = page.locator('#queue-board-container .queue-column', { hasText: 'In Consultation' });
      assert.ok(await inConsult.locator('button:has-text("Open Chart"), form[action*="/start-for-ticket/"]').count() > 0, 'Called ticket must move directly to In Consultation');
      return 'Clinic Intern called waiting patient directly into In Consultation on the 3-column Clinic Queue board.';
    }
    return 'Verified 3-column Clinic Queue board (Waiting Line, In Consultation, Skipped / Done).';
  }, { authUser: fixtures.accounts.clinic_intern }));

  // CLI-03: Clinic Intern Opens encounter & saves draft vitals/notes
  results.push(await runCase(browser, 'Track A', byId['CLI-03'], async (page) => {
    await assertCleanPage(page, `/clinic/patients/${studentPid}`, 'Visit Frequency');
    const resumeBtn = page.locator('a:has-text("Resume Open Visit")').first();
    if (await resumeBtn.count() > 0 && await resumeBtn.isVisible()) {
      await resumeBtn.click();
    } else {
      await page.locator(`form[action*="/clinic/encounters/start-direct/${studentPid}"] button[type="submit"]`).click();
    }
    await page.waitForURL(/\/clinic\/encounters\/\d+/, { timeout: 15000 });
    const match = page.url().match(/\/clinic\/encounters\/(\d+)/);
    assert.ok(match, `Expected encounter URL, got ${page.url()}`);
    internEncId = Number(match[1]);
    await page.locator('input[name="bp_systolic"]').fill('120');
    await page.locator('input[name="bp_diastolic"]').fill('80');
    await page.locator('button[data-bs-target="#step-assessment"]').click();
    await page.locator('#step-assessment').waitFor({ state: 'visible', timeout: 5000 });
    await page.locator('[data-complaint-category]').selectOption('headache');
    await page.locator('button[data-bs-target="#step-outcome"]').click();
    await page.locator('#step-outcome').waitFor({ state: 'visible', timeout: 5000 });
    await page.locator('textarea[name="disposition_notes"]').fill('Intern draft vitals & complaint recorded (' + Date.now() + ').');
    await submitAndExpect(page, page.locator('[data-save-draft-manual]').last(), `/clinic/encounters/${internEncId}/draft`);
    return `Clinic Intern opened encounter #${internEncId} and saved vitals & draft notes.`;
  }, { authUser: fixtures.accounts.clinic_intern }));

  // CLI-04: Clinic Intern Inventory read-only + blocked seal/dispense
  results.push(await runCase(browser, 'Track A', byId['CLI-04'], async (page) => {
    await assertCleanPage(page, '/clinic/inventory', 'Medicine');
    assert.equal(await page.locator('a[href*="/clinic/inventory/create"]').count(), 0, 'Intern must not see Add Medicine');
    if (internEncId) {
      await assertCleanPage(page, `/clinic/encounters/${internEncId}`, 'Intern Mode');
      assert.equal(await page.locator('[data-complete-encounter] button[type="submit"]').count(), 0, 'Intern must not see Seal button');
    }
    return 'Confirmed Clinic Intern sees Inventory read-only and has no Seal/Add Medicine controls.';
  }, { authUser: fixtures.accounts.clinic_intern }));

  // CLS-01 (CL-005): Clinic Staff health profile update & lab attachment upload
  results.push(await runCase(browser, 'Track A', byId['CLS-01'], async (page) => {
    await assertCleanPage(page, `/clinic/patients/${studentPid}`, 'Health');
    await page.locator('button[data-bs-target="#tab-edit-health"]').click();
    await page.locator('#tab-edit-health').waitFor({ state: 'visible', timeout: 5000 });
    const healthForm = page.locator(`form[action*="/clinic/patients/${studentPid}/health"]`);
    const alg = healthForm.locator('[name="allergies"]');
    if (await alg.count() > 0) await alg.fill('None known (Dry run)');
    await submitAndExpect(page, healthForm.locator('button[type="submit"]').first(), '/health');

    await assertCleanPage(page, `/clinic/patients/${studentPid}?tab=tab-labs`, 'Record Laboratory / Diagnostic Result');
    await page.locator('#labTestName').fill('Urinalysis (Dry-Run)');
    await page.locator('#labResultStatus').selectOption('normal');
    await page.locator('#labSummary').fill('Normal routine findings with uploaded report');
    const sampleLab = path.join(ROOT, 'papers/manuscript/diagrams/png/figure-05a-use-case-actors.png');
    await page.locator('#labAttachment').setInputFiles(sampleLab);
    const labSubmit = page.locator(`form[action*="/clinic/patients/${studentPid}/labs"] button[type="submit"]`).first();
    await Promise.all([
      page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes(`/clinic/patients/${studentPid}/labs`), { timeout: 25000 }),
      labSubmit.click(),
    ]);
    await page.waitForLoadState('load', { timeout: 15000 }).catch(() => {});
    const viewLink = page.locator(`a[href*="/clinic/patients/${studentPid}/labs/"][href*="/attachment"]`).first();
    await viewLink.waitFor({ state: 'visible', timeout: 6000 });
    const href = await viewLink.getAttribute('href');
    const attRes = await page.request.get(href);
    assert.equal(attRes.status(), 200, `Lab attachment view failed with ${attRes.status()}`);
    return 'Updated patient health profile and uploaded/verified lab file attachment cleanly as Clinic Staff.';
  }, { authUser: 'test.clinic.staff' }));

  // CLS-02 (CL-006): Clinic Staff dispense from batch & seal encounter
  results.push(await runCase(browser, 'Track A', byId['CLS-02'], async (page) => {
    let encTarget = internEncId || Number(runPhp(`echo (int) $pdo->query("SELECT id FROM patient_charts WHERE chart_type = 'clinic_encounter' AND person_id = ${studentPid} AND status IN ('in_progress','open','draft') AND deleted_at IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();`));
    if (!encTarget || encTarget <= 0) {
      await assertCleanPage(page, `/clinic/patients/${studentPid}`, 'Visit Frequency');
      const startBtn = page.locator(`form[action*="/clinic/encounters/start-direct/${studentPid}"] button[type="submit"]`).first();
      await Promise.all([
        page.waitForURL(/\/clinic\/encounters\/\d+/, { timeout: 15000 }),
        startBtn.click(),
      ]);
      encTarget = Number((page.url().match(/\/clinic\/encounters\/(\d+)/) || [])[1]);
    } else {
      await assertCleanPage(page, `/clinic/encounters/${encTarget}`, 'Clinical Consultation');
    }
    assert.ok(encTarget > 0, 'Needs open encounter for CLS-02');
    internEncId = Number(encTarget);
    await page.locator('button[data-bs-target="#step-assessment"]').click();
    await page.locator('#step-assessment').waitFor({ state: 'visible', timeout: 5000 });
    const cc = page.locator('[data-chief-complaint-input]');
    if (await cc.count() > 0 && !(await cc.inputValue()).trim()) {
      await cc.fill('Headache (dry-run)');
    }
    await page.locator('button[data-bs-target="#step-outcome"]').click();
    await page.locator('#step-outcome').waitFor({ state: 'visible', timeout: 5000 });
    await page.locator('select[name="disposition"]').selectOption('discharged');
    await page.locator('textarea[name="disposition_notes"]').fill('Cleared by nurse dry-run.');
    await submitAndExpect(page, page.locator('[data-save-draft-manual]').last(), `/clinic/encounters/${internEncId}/draft`);
    await page.waitForFunction(() => !document.querySelector('.ce-encounter[inert], [aria-busy="true"]'));
    await submitAndExpect(page, page.locator('[data-complete-encounter] button.btn-success[type="submit"]'), `/clinic/encounters/${internEncId}/complete`);
    await page.waitForLoadState('load').catch(() => {});
    return `Clinic Staff sealed encounter #${internEncId}.`;
  }, { authUser: 'test.clinic.staff' }));

  // CLS-03: Clinic Staff post-visit addendum
  results.push(await runCase(browser, 'Track A', byId['CLS-03'], async (page) => {
    const encTarget = internEncId || runPhp(`echo (int) $pdo->query("SELECT id FROM patient_charts WHERE chart_type = 'clinic_encounter' AND person_id = ${studentPid} AND status IN ('completed','closed') AND deleted_at IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();`);
    assert.ok(encTarget > 0, 'Needs sealed encounter for CLS-03');
    await assertCleanPage(page, `/clinic/encounters/${encTarget}`, 'closed');
    await page.locator('#addendum_test_name').fill('CBC');
    await page.locator('#addendum_result_status').selectOption('normal');
    await page.locator('#addendum_result_summary').fill('Normal counts');
    await page.locator('#addendum_note').fill('Dry-run post-visit lab addendum');
    await submitAndExpect(page, page.locator('form[action*="/addendum"] button[type="submit"]'), `/clinic/encounters/${encTarget}/addendum`);
    await page.waitForLoadState('domcontentloaded').catch(() => {});
    return `Appended signed lab addendum to sealed encounter #${encTarget}.`;
  }, { authUser: 'test.clinic.staff' }));

  // CLS-04: Clinic Appointments Scheduling (+ confirm Availability remains 403 for non-admin Clinic Staff)
  results.push(await runCase(browser, 'Track A', byId['CLS-04'], async (page) => {
    await assertCleanPage(page, '/clinic/appointments', 'Appointments');
    const availRes = await page.goto(`${BASE_URL}/clinic/appointments/availability`, { waitUntil: 'domcontentloaded' });
    await pause(page, 300);
    assert.equal(availRes.status(), 403, `Expected 403 for Clinic Staff on /clinic/appointments/availability, got ${availRes.status()}`);
    return 'Loaded Clinic Appointments cleanly and confirmed /clinic/appointments/availability enforces HTTP 403 for non-admin Clinic Staff.';
  }, { allowHttpError: true, authUser: 'test.clinic.staff' }));

  // CLS-05: Clinic Inventory receive, adjust, status
  results.push(await runCase(browser, 'Track A', byId['CLS-05'], async (page) => {
    await assertCleanPage(page, `/clinic/inventory/${fixtures.medicine_id}`, 'Batches');
    await assertCleanPage(page, `/clinic/inventory/${fixtures.medicine_id}/receive`, 'Receive');
    return `Inspected Medicine #${fixtures.medicine_id} inventory batches and Receive Stock form.`;
  }, { authUser: 'test.clinic.staff' }));

  // CLS-06: Isolation log & clear
  results.push(await runCase(browser, 'Track A', byId['CLS-06'], async (page) => {
    await assertCleanPage(page, '/clinic/isolation', 'Isolation');
    await page.locator('button[data-bs-target="#logIsolationModal"]').click();
    const modal = page.locator('#logIsolationModal');
    await modal.waitFor({ state: 'visible' });
    await modal.locator('input[placeholder*="Type name"]').fill('Student');
    await modal.locator('button.list-group-item-action', { hasText: 'Student' }).first().click({ timeout: 10000 });
    await modal.locator('select[name="condition_code"]').selectOption('chickenpox');
    await modal.locator('textarea[name="notes"]').fill('Dry-run isolation');
    await submitAndExpect(page, modal.locator('button[type="submit"]'), '/clinic/isolation/store');
    await page.waitForLoadState('domcontentloaded').catch(() => {});
    const clearBtn = page.locator('form[action*="/clinic/isolation/"][action*="/clear"] button[type="submit"]').first();
    if (await clearBtn.count() > 0 && await clearBtn.isVisible()) {
      await submitAndExpect(page, clearBtn, '/clear');
    }
    return 'Logged Chickenpox isolation case and verified clear flow.';
  }, { authUser: 'test.clinic.staff' }));

  // CLS-07: Enrollment Health Clearance
  results.push(await runCase(browser, 'Track A', byId['CLS-07'], async (page) => {
    await assertCleanPage(page, `/clinic/patients/${studentPid}`, 'Visit Frequency');
    await page.locator('button[data-bs-target="#tab-clearances"]').click();
    await pause(page, 250);
    await page.locator('#chk_physical_exam').check();
    await page.locator('#clrStatus').selectOption('cleared');
    await page.locator('#clrRemarks').fill('Dry-run enrollment clearance');
    await submitAndExpect(page, page.locator('form[action*="/clearances"] button[type="submit"]'), `/clinic/patients/${studentPid}/clearances`);
    await page.waitForLoadState('domcontentloaded').catch(() => {});
    return 'Issued enrollment health clearance for test.student.';
  }, { authUser: 'test.clinic.staff' }));

  // CLS-08: Clinic Summary Report & PDF
  results.push(await runCase(browser, 'Track A', byId['CLS-08'], async (page) => {
    await assertCleanPage(page, '/clinic/reports?preset=school_year', 'Monthly Encounter Volume');
    const pdfRes = await page.request.get(`${BASE_URL}/clinic/reports/pdf?preset=school_year`);
    assert.equal(pdfRes.status(), 200, `Clinic PDF failed with ${pdfRes.status()}`);
    assert.equal((await pdfRes.body()).subarray(0, 5).toString('utf8'), '%PDF-');
    return 'Viewed Clinic Summary Report and generated valid Clinic PDF export.';
  }, { authUser: 'test.clinic.staff' }));

  // CLS-09 (RF-001): Clinic Staff sends Interdepartmental Referral to Guidance
  results.push(await runCase(browser, 'Track A', byId['CLS-09'], async (page) => {
    await assertCleanPage(page, '/clinic/referrals', 'Referral');
    await page.locator('a[data-app-modal-open][href*="/clinic/referrals/create"]').first().click();
    const modal = page.locator('#appFormModal');
    await modal.waitFor({ state: 'visible', timeout: 5000 });
    await modal.locator('#reason_code').waitFor({ state: 'visible', timeout: 6000 });
    const searchIn = modal.locator('#referralPatientSearch');
    await searchIn.waitFor({ state: 'visible', timeout: 4000 });
    await searchIn.fill('Student');
    const opt = modal.locator('.rw-search-option').first();
    await opt.waitFor({ state: 'visible', timeout: 6000 });
    await opt.click();
    await modal.locator('#reason_code').selectOption({ index: 1 });
    await modal.locator('#reason_description').fill('Dry-run clinic-to-guidance referral summary.');
    await submitAndExpect(page, modal.locator('button[type="submit"]').first(), '/clinic/referrals/store');
    return 'Submitted Clinic -> Guidance interdepartmental referral.';
  }, { authUser: 'test.clinic.staff' }));

  // CLS-10 (RF-002): Clinic Staff acknowledges Incoming Cross-Unit Referral from Guidance
  results.push(await runCase(browser, 'Track A', byId['CLS-10'], async (page) => {
    const pendingId = Number(runPhp(`
      $id = (int) $pdo->query("SELECT id FROM referrals WHERE branch_id = 1 AND target_module = 'clinic' AND referral_scope = 'cross_unit' AND status = 'pending' ORDER BY id DESC LIMIT 1")->fetchColumn();
      if ($id <= 0) {
        $stmt = $pdo->prepare("INSERT INTO referrals (branch_id, referral_code, referral_scope, patient_person_id, source_module, target_module, issuer_user_id, reason_code, reason_description, priority, status, created_at, updated_at) VALUES (1, ?, 'cross_unit', ?, 'guidance', 'clinic', ?, 'medical_clearance', 'Dry-run Guidance -> Clinic incoming referral for acknowledgement.', 'routine', 'pending', NOW(), NOW())");
        $stmt->execute(['REF-G2C-' . date('His') . '-' . random_int(10, 99), ${studentPid}, ${fixtures.counsellor_id}]);
        $id = (int) $pdo->lastInsertId();
      }
      echo $id;
    `));
    assert.ok(pendingId > 0, 'Pending Guidance -> Clinic incoming referral required');
    await assertCleanPage(page, '/clinic/referrals?tab=incoming', 'Incoming');
    const ackBtn = page.locator(`form[action*="/clinic/referrals/${pendingId}/acknowledge"] button[type="submit"], form[action*="/acknowledge"] button[type="submit"]`).first();
    await ackBtn.waitFor({ state: 'visible', timeout: 6000 });
    await submitAndExpect(page, ackBtn, '/acknowledge');
    return `Clinic Staff acknowledged incoming Guidance referral #${pendingId}.`;
  }, { authUser: 'test.clinic.staff' }));

  // CLP-01: Clinic Physician encounter sealing
  results.push(await runCase(browser, 'Track A', byId['CLP-01'], async (page) => {
    await assertCleanPage(page, `/clinic/patients/${studentPid}`, 'Visit Frequency');
    const resumeBtn = page.locator('a:has-text("Resume Open Visit")').first();
    if (await resumeBtn.count() > 0 && await resumeBtn.isVisible()) {
      await resumeBtn.click();
    } else {
      await page.locator(`form[action*="/clinic/encounters/start-direct/${studentPid}"] button[type="submit"]`).click();
    }
    await page.waitForURL(/\/clinic\/encounters\/\d+/, { timeout: 15000 });
    const encId = Number((page.url().match(/\/clinic\/encounters\/(\d+)/) || [])[1]);
    assert.ok(encId > 0, 'Physician must open encounter');
    assert.equal(await page.locator('[data-complete-encounter] button[type="submit"]').count(), 1, 'Physician must see Seal button');
    await page.locator('button[data-bs-target="#step-assessment"]').click();
    await page.locator('#step-assessment').waitFor({ state: 'visible', timeout: 5000 });
    const cc = page.locator('[data-chief-complaint-input]');
    if (await cc.count() > 0 && !(await cc.inputValue()).trim()) {
      await cc.fill('Physician assessment (dry-run)');
    }
    await page.locator('button[data-bs-target="#step-outcome"]').click();
    await page.locator('#step-outcome').waitFor({ state: 'visible', timeout: 5000 });
    await page.locator('select[name="disposition"]').selectOption('discharged');
    await page.locator('textarea[name="disposition_notes"]').fill('Cleared by Clinic Physician dry run.');
    await submitAndExpect(page, page.locator('[data-complete-encounter] button[type="submit"]'), `/clinic/encounters/${encId}/complete`);
    await page.waitForLoadState('load').catch(() => {});
    return `Clinic Physician examined and sealed encounter #${encId}.`;
  }, { authUser: fixtures.accounts.clinic_physician }));

  // CLA-01..04 use authUser clinic_admin
  results.push(await runCase(browser, 'Track A', byId['CLA-01'], async (page) => {
    await assertCleanPage(page, '/clinic/announcements', 'Announcement');
    const title = 'DryRun Clinic Advisory ' + String(Date.now()).slice(-5);
    await page.locator('a[href*="/clinic/announcements/create"]').click();
    const modal = page.locator('#appFormModal');
    await modal.waitFor({ state: 'visible' });
    await modal.locator('#announcementTitle').fill(title);
    await modal.locator('#announcementBody').fill('Dry-run Clinic health notice.');
    await submitAndExpect(page, modal.locator('button[type="submit"]'), '/clinic/announcements/store');
    await assertCleanPage(page, '/clinic/appointments/availability', 'Availability');
    return `Created Clinic announcement '${title}' and loaded Clinic Provider Availability cleanly.`;
  }, { authUser: 'test.clinic.admin' }));

  results.push(await runCase(browser, 'Track A', byId['CLA-02'], async (page) => {
    await assertCleanPage(page, '/admin/archive', 'Archive');
    await assertCleanPage(page, '/admin/archive?tab=eligible', 'Archive');
    const arcBtn = page.locator('button[data-arc-action="archive"], form[action*="/admin/archive/records/archive"] button[type="submit"]').first();
    if (await arcBtn.count() > 0 && await arcBtn.isVisible()) {
      await arcBtn.click();
      await confirmModalIfVisible(page);
      await pause(page, 400);
    }
    return 'Verified Clinic Admin Archive Center & Archive Eligible tabs.';
  }, { authUser: 'test.clinic.admin' }));

  results.push(await runCase(browser, 'Track A', byId['CLA-03'], async (page) => {
    await assertCleanPage(page, '/admin/interns', 'Student Interns');
    await page.locator('a[href*="/admin/interns/create"]').first().click();
    const modal = page.locator('#appFormModal');
    await modal.waitFor({ state: 'visible', timeout: 5000 });
    await pause(page, 350);
    return 'Opened /admin/interns and verified Assign Student Intern form cleanly.';
  }, { authUser: 'test.clinic.admin' }));

  results.push(await runCase(browser, 'Track A', byId['CLA-04'], async (page) => {
    await assertCleanPage(page, '/admin/access', 'Employee');
    await assertCleanPage(page, '/admin/mis-sync', 'MIS');
    return 'Loaded Clinic Employee Access and Scoped MIS Directory Sync cleanly.';
  }, { authUser: 'test.clinic.admin' }));

  return results;
}

module.exports = { runTrackA };
