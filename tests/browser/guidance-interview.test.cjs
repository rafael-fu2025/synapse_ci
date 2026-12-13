'use strict';

// Run only after the redesign owner says ready:
// node --test --test-concurrency=1 tests/browser/guidance-interview.test.cjs
// Ten focused, synthetic-only cases. No CI/Composer/bootstrap/session/database,
// dotenv, production writes, package/browser installs, or PDF downloads. Only
// selected screenshots are written; their visual review belongs to the parent.
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const { once } = require('node:events');
const { execFileSync } = require('node:child_process');
const { localPlaywright, installedChromium } = require('../_support/guidance-rollout-gates-browser-harness.cjs');
const root = path.resolve(__dirname, '../..');
const publicRoot = path.join(root, 'public');
const renderer = path.join(root, 'tests/_support/render-guidance-interview-fixture.php');
const previewDir = path.join(root, 'writable/guidance-interview-preview');
const PIF = 'psychosocial_support_interview';
const PCF = 'psychosocial_support_contact';
const CCF = 'counseling_contact_sheet';
const FORM_ID = 97077;
const queuePath = '/guidance/clinical/cosign-queue';
const editPath = `/guidance/clinical/forms/${FORM_ID}`;
const newPath = key => `/guidance/clinical/forms/new/${key}`;
const groups = ['giw-consent', 'giw-client', 'giw-concerns', 'giw-context', 'giw-goals'];
const modes = ['sample-create', 'draft-licensed', 'draft-associate', 'pending-assigned', 'pending-oversight', 'finalized'];
const limits = Object.freeze({ bodyBytes: 65536, rendererBytes: 2 * 1024 * 1024, requests: 48, posts: 6, diagnostics: 16, events: 64 });
const hostile = '<img src="https://invalid.example/synthetic" onerror="alert(1)"><script>alert("synthetic")</script> & "quoted"';
const longText = 'UnbrokenSyntheticInterviewReference'.repeat(18);
const statement = 'Synthetic attestation only: this invented record is a UI fixture, not an actual practitioner signature. <literal> & "quoted"';
const MIME = { '.js': 'text/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8', '.woff2': 'font/woff2', '.woff': 'font/woff',
  '.ttf': 'font/ttf', '.eot': 'application/vnd.ms-fontobject', '.svg': 'image/svg+xml', '.png': 'image/png', '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg', '.webp': 'image/webp', '.gif': 'image/gif', '.ico': 'image/x-icon' };
const field = (key, type, required = false, object = null, options = null) => ({
  id: object ? `field_${object}_${key}` : `field_${key}`,
  name: object ? `fields[${object}][${key}]` : `fields[${key}]`, type, required, options,
});
// Original public field contracts aligned with 8.1. F-OGC-GPS-PIF-008-00.
const contracts = {
  [PIF]: [
    field('privacy_consent_acknowledged', 'checkbox', true),
    field('client_type', 'select', true, null, ['walk_in', 'follow_up', 'referral']),
    field('interview_date', 'date', true),
    field('interview_time', 'time', false),
    field('student_name', 'text', true),
    field('student_id', 'text', false),
    field('course_year', 'text', true),
    field('presenting_concerns', 'textarea', true),
    field('concern_severity', 'select', true, null, ['very_serious', 'serious', 'not_so_serious']),
    field('problem_duration', 'textarea'),
    field('perceived_cause', 'textarea'),
    field('coping_barriers', 'textarea'),
    field('prior_coping_attempts', 'textarea'),
    field('desired_help', 'textarea'),
    field('hoped_changes', 'textarea'),
  ],
  [PCF]: [
    field('privacy_consent_acknowledged', 'checkbox', true),
    field('department', 'text', false),
    field('session_date', 'date', true),
    field('student_id', 'text', false),
    field('student_name', 'text', true),
    field('course_year', 'text', true),
    field('time_started', 'time', false),
    field('time_ended', 'time', false),
    field('referral_source', 'select', true, null, ['walk_in', 'counselor_associate_initiated', 'referral', 'follow_up']),
    field('session_type', 'select', true, null, ['intake', 'follow_up', 'crisis', 'individual', 'group']),
    field('presenting_concerns', 'textarea', true),
    field('predisposing_factors', 'textarea'),
    field('precipitating_factors', 'textarea'),
    field('perpetuating_factors', 'textarea'),
    field('protective_risk_factors', 'textarea'),
    field('intervention_plan', 'textarea', true),
    field('follow_up_plan', 'textarea'),
    field('next_session_schedule', 'datetime'),
  ],
  [CCF]: [field('session_date', 'date', true), field('session_number', 'number', true), field('time_start', 'time', true), field('time_end', 'time', true),
    field('session_type', 'select', true, null, ['intake', 'regular', 'crisis', 'follow_up', 'closure']), field('concerns_discussed', 'textarea', true),
    field('counseling_goals', 'textarea', true), field('interventions_and_responses', 'textarea', true), field('homework_and_commitments', 'textarea'), field('next_schedule', 'datetime')],
};
const topLevelCounts = { [PIF]: 15, [PCF]: 18, [CCF]: 10 };
const rootOf = page => page.locator('.guidance-interview.ce-encounter');
const editorOf = page => page.locator('#clinicalFormEditor');
const modalOf = page => page.locator('#synapseConfirmModal');
const actionOf = (page, action) => page.locator(`#main form[action$="${editPath}/${action}"]`);
const entriesSorted = entries => [...entries].sort((a, b) => a[0].localeCompare(b[0]) || a[1].localeCompare(b[1]));
let harness, browser;
const audit = { contexts: 0, posts: 0, externalAborted: 0, deniedRequests: 0, downloads: 0, screenshots: 0 };

function fixtureData(mode = 'draft-licensed', key = PIF, { long = false, consent = null } = {}) {
  assert.ok(modes.includes(mode) && Object.hasOwn(contracts, key), 'Unknown synthetic mode or form catalog');
  const create = mode === 'sample-create', associate = mode === 'draft-associate';
  const status = mode.startsWith('pending-') ? 'pending_cosign' : mode === 'finalized' ? 'finalized' : 'draft';
  const samples = {
    [PIF]: { client_type: 'walk_in', interview_date: '2030-01-31', interview_time: '09:30',
      student_name: 'Synthetic Client Sample A', student_id: 'SYNTHETIC-CLIENT-0001',
      course_year: 'Synthetic department / sample year only',
      presenting_concerns: 'Synthetic transition concern. This is invented validation text, not a clinical record.',
      concern_severity: 'serious', problem_duration: 'Synthetic two-week duration only.',
      perceived_cause: 'Synthetic workload cause only.', coping_barriers: 'Synthetic coping barriers only.',
      prior_coping_attempts: 'Synthetic coping attempt only.', desired_help: 'Synthetic desired help only.',
      hoped_changes: 'Synthetic hoped changes only.', privacy_consent_acknowledged: consent ?? (create ? 0 : 1) },
    [PCF]: { department: 'College of Arts and Sciences', session_date: '2030-01-31', student_id: 'SYNTHETIC-CLIENT-0001',
      student_name: 'Synthetic Client Sample A', course_year: 'Synthetic department / sample year only',
      time_started: '09:30', time_ended: '10:15', referral_source: 'walk_in', session_type: 'individual',
      presenting_concerns: 'Synthetic psychosocial contact presenting concerns.',
      predisposing_factors: '', precipitating_factors: '', perpetuating_factors: '', protective_risk_factors: '',
      intervention_plan: 'Synthetic intervention sample.', follow_up_plan: '', next_session_schedule: '2030-02-07 09:30:00',
      privacy_consent_acknowledged: consent ?? (create ? 0 : 1) },
    [CCF]: { session_date: '2030-01-31', session_number: 3, time_start: '09:30', time_end: '10:15', session_type: 'regular',
      concerns_discussed: 'Synthetic discussion sample.', counseling_goals: 'Synthetic goals sample.', interventions_and_responses: 'Synthetic response sample.',
      homework_and_commitments: '', next_schedule: '2030-02-07 09:30:00' },
  };
  const codes = { [PIF]: 'F-OGC-GPS-PIF-008-00', [PCF]: 'F-OGC-GPS-PCF-008-00', [CCF]: 'F-OGC-GCS-CCF-009-00' };
  const titles = { [PIF]: 'Psychosocial Support Interview Form', [PCF]: 'Psychosocial Support Contact Form', [CCF]: 'Counseling Contact Sheet' };
  const suffix = long ? ` ${hostile} ${longText}` : '';
  const attestation = statement + suffix;
  const data = {
    title: titles[key] + ' — Synthetic Fixture', pageTitle: titles[key], mode: create ? 'create' : mode === 'finalized' ? 'view' : 'edit', formKey: key,
    definition: { form_key: key, internal_key: key, form_code: codes[key], title: titles[key], canonical_title: titles[key] + suffix },
    defRevision: { version: 'synthetic-1' }, schema: { fields: {} },
    instance: create ? null : { id: FORM_ID, instance_number: 'SYNTHETIC-PIF-97077' + suffix, status, person_id: 97102, case_id: 97010,
      episode_id: 97014, created_by_user_id: 97015, assigned_supervisor_user_id: 97007, current_revision_number: 1,
      submitted_for_cosign_at: status === 'pending_cosign' ? '2030-01-31 09:40:00' : null,
      submission_notes: status === 'pending_cosign' ? 'Synthetic supervisor request.' + suffix : null },
    draft: create ? null : { submitted_for_cosign_at: '2030-01-31 09:40:00', submission_notes: 'Synthetic supervisor request.' + suffix },
    revision: null, attestations: mode === 'finalized' ? [
      { attestation_role: 'author', first_name: 'Synthetic Author', last_name: 'Sample', username: 'synthetic-author', attested_by_user_id: 97015,
        attestation_statement: attestation, attested_at: '2030-02-01 09:30:00', signature_hash: 'synthetic-author-hash-0000000000000000' },
      { attestation_role: 'supervisor', first_name: '', last_name: '', username: 'synthetic-supervisor' + suffix, attested_by_user_id: 97007,
        attestation_statement: attestation, attested_at: '2030-02-01 10:30:00', signature_hash: 'synthetic-supervisor-hash-0000000000' },
    ] : [],
    formData: samples[key], person: { id: 97102, first_name: 'Synthetic Client', last_name: 'Sample' + suffix, mis_id: 'SYNTHETIC-CLIENT-0001' + suffix },
    contextIds: { person_id: 97102, case_id: 97010, episode_id: 97014, session_id: 97021, appointment_id: 0 },
    actor: { id: associate ? 97015 : 97007, tenant_id: 97001, role: 'guidance_supervisor', permissions: [] },
    practitionerProfile: { credential_tier: associate ? 'counselor_associate' : mode === 'pending-assigned' ? 'guidance_supervisor' : 'licensed_counselor' },
    activeSupervision: { supervisor_user_id: 97007, co_sign_required: 1 }, canFinalizeDirectly: !associate,
    isAssignedSupervisor: mode === 'pending-assigned', authorInfo: { first_name: 'Synthetic Author', last_name: 'Sample' + suffix, username: 'synthetic-author' },
    supervisorInfo: { first_name: 'Synthetic Supervisor', last_name: 'Sample' + suffix, username: 'synthetic-supervisor' }, attestationStatement: attestation,
  };
  if (long && key === PIF) {
    data.formData.student_name += suffix;
    data.formData.course_year += suffix;
    for (const name of ['presenting_concerns', 'problem_duration', 'perceived_cause', 'hoped_changes']) data.formData[name] += '\n' + hostile + '\n' + longText;
  }
  return data;
}
function fieldEntries(data) {
  const result = [];
  for (const [key, value] of Object.entries(data)) {
    if (key === 'privacy_consent_acknowledged') {
      result.push([`fields[${key}]`, '0']);
      if (Number(value)) result.push([`fields[${key}]`, '1']);
    } else if (value && typeof value === 'object') {
      for (const [child, nested] of Object.entries(value)) result.push([`fields[${key}][${child}]`, String(nested)]);
    } else result.push([`fields[${key}]`, key === 'next_schedule' ? String(value).replace(' ', 'T').slice(0, 16) : String(value)]);
  }
  return result;
}
function renderFixture(options) {
  const env = Object.fromEntries(['PATH', 'Path', 'SystemRoot', 'WINDIR', 'TEMP', 'TMP', 'HOME', 'USERPROFILE']
    .filter(key => process.env[key]).map(key => [key, process.env[key]]));
  const html = execFileSync('php', ['-n', '-d', 'allow_url_fopen=0', '-d', 'session.auto_start=0', '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', renderer], {
    cwd: root, env, input: JSON.stringify(options), encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'], timeout: 8000, maxBuffer: limits.rendererBytes,
  });
  assert.match(html, /^<!doctype html>/, 'The actual editor must produce a complete synthetic shell');
  assert.doesNotMatch(html, /Fatal error|Warning:|Notice:|Deprecated:|Parse error/, 'PHP diagnostics must fail closed');
  return html;
}
function assetFile(pathname) {
  let decoded;
  try { decoded = decodeURIComponent(pathname); } catch { return null; }
  if (!decoded.startsWith('/assets/') || /[\\\0]/.test(decoded) || decoded.split('/').some(part => part === '.' || part === '..')) return null;
  const file = path.resolve(publicRoot, '.' + decoded);
  return file.startsWith(path.join(publicRoot, 'assets') + path.sep) && MIME[path.extname(file).toLowerCase()] ? file : null;
}
function editorKey(url, state) {
  if (url.pathname === editPath) {
    if ([...url.searchParams.keys()].some(key => key !== 'form_key') || url.searchParams.getAll('form_key').length > 1) return null;
    const key = url.searchParams.get('form_key') || state.key;
    return Object.hasOwn(contracts, key) ? key : null;
  }
  if (url.search) return null;
  return Object.keys(contracts).find(key => url.pathname === newPath(key)) || null;
}
function allowedRequest(origin, state, method, value) {
  let url;
  try { url = new URL(value, origin); } catch { return false; }
  if (url.origin !== origin || url.username || url.password) return false;
  if (method === 'GET') return !!assetFile(url.pathname) || url.pathname === queuePath && !url.search || !!editorKey(url, state);
  if (method !== 'POST' || url.search) return false;
  if (url.pathname === '/guidance/clinical/forms/create') return state.mode === 'sample-create';
  const action = url.pathname.startsWith(editPath + '/') ? url.pathname.slice(editPath.length + 1) : '';
  return action === 'save' && state.mode.startsWith('draft-') || action === 'submit-cosign' && state.mode === 'draft-associate'
    || action === 'finalize' && state.mode === 'draft-licensed' || action === 'cosign' && state.mode === 'pending-assigned';
}
async function readFields(req, origin) {
  let size = 0; const chunks = [];
  for await (const chunk of req) { size += chunk.length; if (size > limits.bodyBytes) throw new Error('Synthetic POST body exceeds its bound'); chunks.push(chunk); }
  const data = await new Request(origin + req.url, { method: 'POST', headers: { 'Content-Type': req.headers['content-type'] || '' }, body: Buffer.concat(chunks) }).formData();
  const fields = [...data.entries()];
  assert.ok(fields.every(([, value]) => typeof value === 'string'), 'The interview fixture never accepts file uploads');
  return { data, fields };
}
function applyFields(model, fields) {
  for (const [name, value] of fields) {
    const match = /^fields\[([^\]]+)\](?:\[([^\]]+)\])?$/.exec(name);
    if (!match) continue;
    if (match[2]) { model[match[1]] ||= {}; model[match[1]][match[2]] = value; }
    else model[match[1]] = value;
  }
}
async function startServer() {
  const scenarios = new Map(), violations = [];
  const counts = { views: 0, assets: 0, posts: 0, rejected: 0 };
  let origin, sequence = 0;
  function createScenario({ mode = 'draft-licensed', key = PIF, theme = 'light', long = false, consent = null, postStatuses = [] } = {}) {
    const state = { id: String(++sequence), mode, key, activeKey: key, theme, long, csrf: 'interview-token-0', token: 0,
      records: new Map(Object.keys(contracts).map(key => [key, fixtureData(mode, key, { long, consent }).formData])), requests: [], posts: [], postStatuses: [...postStatuses] };
    scenarios.set(state.id, state); return state;
  }
  const server = http.createServer(async (req, res) => {
    try {
      const url = new URL(req.url, origin || 'http://127.0.0.1');
      const id = /(?:^|;\s*)synthetic_guidance_interview=(\d+)(?:;|$)/.exec(req.headers.cookie || '')?.[1];
      const state = scenarios.get(id);
      if (!state || req.headers.host !== new URL(origin).host || !allowedRequest(origin, state, req.method, url.href)) {
        counts.rejected++; if (violations.length < limits.diagnostics) violations.push(`${req.method} ${req.url}`);
        res.writeHead(403, { 'Content-Type': 'text/plain', 'Cache-Control': 'no-store' }).end('Only the synthetic interview fixture and local assets are permitted'); return;
      }
      if (req.method === 'GET' && assetFile(url.pathname)) {
        const file = assetFile(url.pathname), real = await fs.promises.realpath(file);
        assert.ok(real.startsWith(path.join(publicRoot, 'assets') + path.sep), 'A local asset must not escape public/assets');
        const bytes = await fs.promises.readFile(real);
        counts.assets++;
        res.writeHead(200, { 'Content-Type': MIME[path.extname(file).toLowerCase()], 'Cache-Control': 'no-store' }).end(bytes); return;
      }
      assert.ok(state.requests.length < limits.requests, 'Bounded synthetic request ledger exceeded');
      const request = { method: req.method, path: url.pathname + url.search, headers: req.headers };
      state.requests.push(request);
      if (req.method === 'POST') {
        assert.ok(state.posts.length < limits.posts, 'Bounded synthetic mutation ledger exceeded');
        const { data, fields } = await readFields(req, origin);
        Object.assign(request, { fields }); state.posts.push(request); counts.posts++; audit.posts++;
        assert.equal(data.getAll('fixture_csrf').length, 1, 'One current synthetic CSRF field is required');
        assert.equal(data.get('fixture_csrf'), state.csrf, 'The posted token must use the real CSRF owner');
        assert.equal(req.headers['x-fixture-csrf'], state.csrf, 'Background actions must send the matching CSRF header');
        const action = url.pathname === '/guidance/clinical/forms/create' ? 'create' : url.pathname.slice(editPath.length + 1);
        const key = action === 'create' ? data.get('form_key') : state.activeKey;
        assert.ok(Object.hasOwn(contracts, key), 'Only the known synthetic catalogs can be posted');
        const extras = action === 'create' ? ['form_key', 'person_id', 'case_id', 'episode_id', 'session_id']
          : action === 'submit-cosign' ? ['submission_notes'] : action === 'finalize' ? ['attestation_statement', 'attestation_confirmed']
            : action === 'cosign' ? ['supervisor_notes', 'attestation_statement', 'attestation_confirmed'] : [];
        const names = new Set(['fixture_csrf', ...extras, ...(action === 'cosign' ? [] : contracts[key].map(row => row.name))]);
        assert.ok(fields.every(([name]) => names.has(name)), `Unexpected synthetic ${action} payload field`);
        const status = state.postStatuses.shift() || 200;
        request.status = status;
        const submittedToken = state.csrf;
        state.csrf = `interview-token-${++state.token}`;
        if (status === 200) {
          applyFields(state.records.get(key), fields);
          if (action === 'create') { state.mode = 'draft-licensed'; state.key = state.activeKey = key; }
          else if (action === 'submit-cosign') state.mode = 'pending-oversight';
          else if (action === 'finalize' || action === 'cosign') state.mode = 'finalized';
        }
        const payload = { success: status === 200, message: status === 200 ? `Synthetic ${action} payload captured in RAM.` : 'Synthetic validation rejected this explicit unchecked-consent attempt.',
          csrf: { name: 'fixture_csrf', hash: state.csrf }, redirect: origin + editPath };
        if (action === 'create' && status === 200) payload.refresh = { mode: 'navigate', url: origin + editPath };
        request.token = submittedToken;
        res.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store', 'X-CSRF-NAME': 'fixture_csrf', 'X-CSRF-TOKEN': state.csrf }).end(JSON.stringify(payload)); return;
      }
      counts.views++;
      const screen = url.pathname === queuePath ? 'queue' : 'editor';
      const key = screen === 'queue' ? state.key : editorKey(url, state);
      if (screen === 'editor') state.activeKey = key;
      const mode = url.pathname.startsWith('/guidance/clinical/forms/new/') ? 'sample-create' : state.mode;
      const data = fixtureData(mode, key, { long: state.long });
      data.formData = structuredClone(state.records.get(key));
      res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-CSRF-NAME': 'fixture_csrf', 'X-CSRF-TOKEN': state.csrf })
        .end(renderFixture({ origin, path: url.pathname + url.search, theme: state.theme, csrf: state.csrf, screen, data }));
    } catch (error) {
      counts.rejected++; if (violations.length < limits.diagnostics) violations.push(error.stack || error.message);
      if (!res.headersSent) res.writeHead(500, { 'Content-Type': 'text/plain; charset=utf-8', 'Cache-Control': 'no-store' });
      res.end(error.message);
    }
  });
  server.requestTimeout = 10000; server.headersTimeout = 10000;
  server.listen(0, '127.0.0.1'); await once(server, 'listening');
  origin = `http://127.0.0.1:${server.address().port}`;
  return { origin, server, counts, violations, createScenario,
    close: async () => { if (server.listening) { server.closeAllConnections(); await new Promise(resolve => server.close(resolve)); } } };
}

before(async () => {
  // Existing helpers discover installed Playwright/Chromium; no download fallback.
  const { chromium } = localPlaywright();
  const executablePath = installedChromium(chromium);
  harness = await startServer();
  browser = await chromium.launch({ headless: true, executablePath, timeout: 20000,
    args: ['--disable-background-networking', '--disable-component-update', '--disable-sync', '--no-first-run'] });
  console.log(`Synthetic interview origin: ${harness.origin}; installed Chromium: ${executablePath}`);
}, { timeout: 30000 });
after(async () => {
  try { await browser?.close(); } finally { await harness?.close(); }
  console.log(`Synthetic interview counts: ${JSON.stringify(harness?.counts)}; audit: ${JSON.stringify(audit)}; bounds: ${JSON.stringify(limits)}`);
  console.log(`Selected screenshots require parent visual review: ${previewDir}`);
  assert.deepEqual(harness?.violations, [], 'Only allowlisted synthetic views, RAM mutations, and local static assets may be requested');
  assert.equal(harness?.counts.rejected, 0);
}, { timeout: 20000 });
async function capture(page, name) {
  assert.match(name, /^[a-z0-9-]{1,120}$/);
  fs.mkdirSync(previewDir, { recursive: true });
  const file = path.join(previewDir, name + '.png');
  await page.screenshot({ path: file, fullPage: true, animations: 'disabled', timeout: 10000 });
  audit.screenshots++; console.log(`Parent-review screenshot: ${file}`);
}
async function captureFinal(page, name) {
  // This is called only after the test point is complete, not to recover a GUI
  // action. Full-page evidence should show the persistent header at the top.
  await page.locator('#header .header-left > span').click();
  await page.keyboard.press('Control+Home');
  await page.waitForFunction(() => window.scrollY === 0);
  await capture(page, name);
}
async function open(t, { mode = 'draft-licensed', key = PIF, theme = 'light', width = 1440, pathname = null, diagnostic = false, ...options } = {}) {
  const state = harness.createScenario({ mode, key, theme, ...options });
  const context = await browser.newContext({ viewport: { width, height: width < 768 ? 844 : 1000 }, colorScheme: theme,
    reducedMotion: 'reduce', serviceWorkers: 'block', acceptDownloads: false });
  audit.contexts++;
  const diagnostics = { denied: [], page: [], console: [], responses: [], downloads: [] };
  const append = (list, value) => { if (list.length < limits.diagnostics) list.push(value); else if (list.length === limits.diagnostics) list.push('Diagnostic limit exceeded'); };
  const expectedFailures = new Set((options.postStatuses || []).filter(status => status >= 400));
  let closed = false, page;
  async function checkDiagnostics() {
    assert.equal(await page.evaluate(() => window.fixtureInterviewEventOverflow || 0), 0, 'Native-change observation must stay bounded');
    for (const [name, errors] of Object.entries(diagnostics)) assert.deepEqual(errors, [], `Unexpected synthetic browser ${name} diagnostics`);
  }
  async function close() {
    if (closed) return;
    closed = true;
    try { await checkDiagnostics(); }
    catch (error) {
      if (page && !page.isClosed()) await capture(page, `diagnostic-${state.id}-${mode}-${theme}-${width}`).catch(() => {});
      throw error;
    } finally { await context.close(); }
  }
  t.after(close);
  await context.addCookies([{ name: 'synthetic_guidance_interview', value: state.id, url: harness.origin, httpOnly: true, sameSite: 'Strict' }]);
  await context.route('**/*', route => {
    const request = route.request(), url = new URL(request.url());
    if (url.origin !== harness.origin) audit.externalAborted++;
    if (!allowedRequest(harness.origin, state, request.method(), request.url())) {
      audit.deniedRequests++; append(diagnostics.denied, `${request.method()} ${request.url()}`); return route.abort('blockedbyclient');
    }
    return route.continue();
  });
  await context.routeWebSocket('**/*', socket => { append(diagnostics.denied, `Unexpected WebSocket ${socket.url()}`); socket.close(); });
  page = await context.newPage();
  page.setDefaultTimeout(8000); page.setDefaultNavigationTimeout(10000);
  if (diagnostic) {
    let networkLogs = 0;
    const relevant = value => {
      const url = new URL(value);
      return url.origin === harness.origin && (url.pathname.startsWith('/guidance/clinical/') || /guidance-interview\.(?:css|js)$/.test(url.pathname));
    };
    const log = (phase, request, extra = {}) => {
      if (!relevant(request.url()) || networkLogs++ >= 48) return;
      console.log(`Navigation network ${phase}: ${JSON.stringify({ method: request.method(), path: new URL(request.url()).pathname,
        navigation: request.headers()['x-synapse-navigation'] || null, ...extra })}`);
    };
    page.on('request', request => log('request', request));
    page.on('response', response => log('response', response.request(), { status: response.status() }));
    page.on('requestfailed', request => log('failed', request, { error: request.failure()?.errorText }));
    console.log(`Navigation opening queue: ${harness.origin}${pathname}; waits=8000ms, navigation=10000ms; no retry`);
  }
  page.on('pageerror', error => append(diagnostics.page, error.message));
  page.on('console', message => {
    if (message.type() !== 'error') return;
    const status = Number(/Failed to load resource: the server responded with a status of (\d+)/.exec(message.text())?.[1]);
    if (!expectedFailures.has(status)) append(diagnostics.console, message.text());
  });
  page.on('response', response => {
    if (response.status() >= 400 && !(response.request().method() === 'POST' && expectedFailures.has(response.status())))
      append(diagnostics.responses, `${response.status()} ${response.request().method()} ${response.url()}`);
  });
  page.on('dialog', dialog => { append(diagnostics.denied, `Unexpected native ${dialog.type()}: ${dialog.message()}`); void dialog.dismiss(); });
  page.on('download', download => { audit.downloads++; append(diagnostics.downloads, 'Unexpected download'); void download.cancel(); });
  page.on('popup', popup => { append(diagnostics.denied, 'Unexpected popup'); void popup.close(); });
  await page.goto(harness.origin + (pathname || (mode === 'sample-create' ? newPath(key) : editPath)), { waitUntil: 'load' });
  await ready(page, pathname === queuePath ? null : key);
  assert.equal(await page.locator('html').getAttribute('data-theme'), theme);
  return { page, context, state, close };
}
async function withPage(t, options, action) {
  const fixture = await open(t, options);
  try { await action(fixture); }
  catch (error) { await capture(fixture.page, `failure-${fixture.state.id}-${fixture.state.mode}-${options.theme || 'light'}-${options.width || 1440}`).catch(() => {}); throw error; }
  finally { await fixture.close(); }
}
async function ready(page, key = PIF) {
  await page.waitForFunction(() => document.readyState === 'complete' && window.SynapseNavigation && window.SynapsePageLifecycle &&
    window.SynapseBackgroundActions && window.SynapseMutations && window.SynapseCsrf && window.BalaySelect && window.BalayDatepicker &&
    !document.body.classList.contains('is-navigating'));
  if (!key) { await page.locator('#guidanceInterviewFixtureQueue').waitFor({ state: 'visible' }); return; }
  await editorOf(page).waitFor({ state: 'visible' });
  await page.waitForFunction(() => [...document.querySelectorAll('#clinicalFormEditor select[name^="fields["]')].every(select => select.closest('.bd-select')) &&
    [...document.querySelectorAll('#clinicalFormEditor input[data-datepicker]')].every(input => input.closest('.dp-wrap')) &&
    [...document.querySelectorAll('#clinicalFormEditor input[data-timepicker],#clinicalFormEditor input[data-datetimepicker]')].every(input => input.closest('.dtp-wrap')));
}
async function waitPosts(page, state, count, click) {
  // Attach both rejections before acting: a failed GUI locator must not leave
  // an orphan response promise that obscures the primary failure on teardown.
  await Promise.all([
    page.waitForResponse(response => response.request().method() === 'POST' && response.url().startsWith(harness.origin), { timeout: 10000 }),
    click(),
  ]);
  assert.equal(state.posts.length, count, 'Each approved GUI action must make exactly one RAM-only POST');
  await page.waitForFunction(() => !document.getElementById('main').inert && !document.querySelector('#main form[aria-busy="true"]'));
}
async function choose(page, id, value) {
  const select = page.locator(`[id="${id}"]`);
  const text = await select.locator('option').evaluateAll((options, value) => options.find(option => option.value === value)?.textContent.trim(), value);
  assert.ok(text, `Expected actual rendered option ${value}`);
  const button = select.locator('..').getByRole('combobox');
  const menuId = await button.getAttribute('aria-controls');
  await button.scrollIntoViewIfNeeded();
  await page.waitForTimeout(60); // Normal scroll settlement before the real scroll-dismiss handler.
  await button.click();
  const menu = page.locator(`[id="${menuId}"]`);
  await menu.waitFor({ state: 'visible' });
  await menu.getByRole('option', { name: text, exact: true }).click();
  if (await button.getAttribute('aria-expanded') === 'true') await page.keyboard.press('Escape');
  assert.equal(await select.inputValue(), value);
}
async function dateText(page, id, value) {
  const visible = page.locator(`[id="${id}_display"]`);
  await visible.fill(value);
  await visible.press('Escape');
  await editorOf(page).locator('textarea').first().click(); // Ordinary blur commits the visible widget, never a hidden-value injection.
}
async function ask(page, form) {
  const title = await form.getAttribute('data-confirm-title'), message = await form.getAttribute('data-confirm');
  assert.ok(title && message, 'Original per-form confirmation contract is required');
  await form.locator('button[type="submit"]').click();
  await modalOf(page).waitFor({ state: 'visible' });
  assert.equal(await modalOf(page).locator('[data-confirm-title-text]').textContent(), title);
  assert.equal(await modalOf(page).locator('[data-confirm-message]').textContent(), message);
  assert.equal(await modalOf(page).locator('[data-confirm-accept]').textContent(), await form.getAttribute('data-confirm-label'));
}
async function cancel(page) {
  await modalOf(page).getByRole('button', { name: 'Cancel', exact: true }).click();
  await modalOf(page).waitFor({ state: 'hidden' });
  assert.equal(await page.locator('#main').evaluate(main => main.inert), false);
}
async function accept(page, state, count) {
  await waitPosts(page, state, count, () => modalOf(page).locator('[data-confirm-accept]').click());
  await modalOf(page).waitFor({ state: 'hidden' });
}
function assertPost(post, action, values, extras = [], token = 'interview-token-0') {
  assert.equal(post.path, action === 'create' ? '/guidance/clinical/forms/create' : `${editPath}/${action}`);
  assert.deepEqual(entriesSorted(post.fields), entriesSorted([['fixture_csrf', token], ...extras, ...values]), 'Original field names, duplicate checkbox 0/1 ordering, and separate action fields must be preserved');
  assert.equal(post.headers['x-fixture-csrf'], token);
  assert.equal(post.headers['x-requested-with'], 'XMLHttpRequest');
  assert.equal(post.headers['x-synapse-feedback'], 'toast');
  assert.match(post.headers.accept, /application\/json/);
  const consent = post.fields.filter(([name]) => name === 'fields[privacy_consent_acknowledged]').map(([, value]) => value);
  if (values.some(([name]) => name === 'fields[privacy_consent_acknowledged]'))
    assert.deepEqual(consent, values.filter(([name]) => name === 'fields[privacy_consent_acknowledged]').map(([, value]) => value), 'Unchecked/checked consent must remain 0 or ordered 0,1, never stale copies');
}
async function assertContracts(page, key, editable = true) {
  const editor = editorOf(page);
  assert.equal(await editor.count(), 1);
  assert.equal((await editor.getAttribute('method')).toLowerCase(), 'post');
  assert.notEqual(await editor.getAttribute('data-background-submit'), null);
  assert.equal(await editor.locator('form').count(), 0, 'The editor must never contain a nested workflow form');
  for (const row of contracts[key]) {
    const native = editor.locator(`[id="${row.id}"]`);
    assert.equal(await native.count(), 1, `${row.id} must remain unique`);
    assert.equal(await native.getAttribute('name'), row.name);
    const picker = ['date', 'time', 'datetime'].includes(row.type);
    const control = picker ? editor.locator(`[id="${row.id}_display"]`) : native;
    assert.equal(await control.evaluate(el => el.tagName === 'SELECT' ? 'select' : el.tagName === 'TEXTAREA' ? 'textarea' : el.type), picker ? 'text' : row.type);
    assert.equal(await control.evaluate(el => el.required), row.required, `${row.id} required flag`);
    assert.equal(await control.isDisabled(), !editable, `${row.id} readonly state`);
    assert.equal(await editor.locator(`label[for="${row.id}${picker ? '_display' : ''}"]`).count(), 1);
    if (picker) {
      assert.equal(await native.getAttribute('type'), 'hidden');
      assert.equal(await native.isDisabled(), !editable, `${row.id} hidden mirror follows disabled display`);
      assert.equal(await control.getAttribute('data-target'), `#${row.id}`);
      assert.notEqual(await control.getAttribute(row.type === 'date' ? 'data-datepicker' : row.type === 'time' ? 'data-timepicker' : 'data-datetimepicker'), null);
    }
    if (row.options) assert.deepEqual(await native.locator('option').evaluateAll(options => options.map(option => option.value)), row.options);
  }
  assert.equal(await editor.locator('.bd-select .bd-select,.dp-wrap .dp-wrap,.dtp-wrap .dtp-wrap').count(), 0, 'Real field widgets must upgrade exactly once');
  const count = Number(await page.locator('#page-styles [data-fixture-field-partials]').getAttribute('data-fixture-field-partials'));
  assert.ok(count >= topLevelCounts[key], 'Every catalog field must render through the actual shared partial');
  if (key === PIF) {
    assert.equal(await editor.locator('input[type="hidden"][name="fields[privacy_consent_acknowledged]"]').inputValue(), '0');
    for (const id of groups) {
      assert.equal(await editor.locator(`[id="${id}"]`).count(), 1);
      assert.equal(await editor.locator(`[id="${id}"]`).isVisible(), true, 'All five sections remain visible simultaneously, not tab/wizard panes');
    }
    assert.equal(await rootOf(page).count(), 1);
    assert.equal(await rootOf(page).locator('[data-bs-toggle="tab"]').count(), 0);
    assert.equal(await page.locator('#page-styles link[href*="/assets/css/pages/guidance-interview.css"]').count(), 1);
    assert.equal(await page.locator('#page-scripts script[src*="/assets/js/pages/guidance-interview.js"]').count() <= 1, true);
  } else {
    assert.equal(await rootOf(page).count(), 0);
    assert.equal(await page.locator('#page-styles link[href*="guidance-interview.css"]').count(), 0);
    assert.equal(await page.locator('#page-scripts script[src*="guidance-interview.js"]').count(), 0);
    assert.equal(await page.evaluate(() => [...document.styleSheets].some(sheet => /guidance-interview\.css/.test(sheet.href || ''))), false);
  }
}
async function noOverflow(page) {
  const metrics = await page.evaluate(() => {
    const root = document.querySelector('.guidance-interview'), editor = document.getElementById('clinicalFormEditor');
    const viewport = document.documentElement.clientWidth, boundary = root.getBoundingClientRect();
    const offenders = [...root.querySelectorAll('form,[id^="giw-"],h1,h2,h3,h4,h5,h6,p,label,.btn,.badge,td,th,textarea,.form-control,.bd-select-toggle')]
      .filter(el => {
        const style = getComputedStyle(el), rect = el.getBoundingClientRect();
        if (!rect.width || !rect.height || style.display === 'none' || style.visibility === 'hidden' || el.closest('[hidden]')) return false;
        const isEditableText = el.matches('input,textarea'); // Long edit values may scroll within a real control.
        const cellInScroller = el.matches('td,th') && el.closest('.table-responsive');
        return rect.left < boundary.left - 2 || rect.right > boundary.right + 2 || (!isEditableText && !cellInScroller && el.scrollWidth > el.clientWidth + 2);
      }).map(el => ({ tag: el.tagName, id: el.id, className: el.className, client: el.clientWidth, scroll: el.scrollWidth }));
    return { viewport, document: document.documentElement.scrollWidth, body: document.body.scrollWidth,
      root: root.clientWidth, rootScroll: root.scrollWidth, editor: editor.clientWidth, editorScroll: editor.scrollWidth, offenders };
  });
  assert.ok(metrics.document <= metrics.viewport + 1 && metrics.body <= metrics.viewport + 1 && metrics.rootScroll <= metrics.root + 1 && metrics.editorScroll <= metrics.editor + 1,
    `Horizontal overflow (must not be hidden by shell clipping): ${JSON.stringify(metrics)}`);
  assert.deepEqual(metrics.offenders, [], 'Sections, workflow forms, long literal text, and buttons must not clip or escape the PIF');
}
async function assertSeparateAction(page, action, sync) {
  const form = actionOf(page, action);
  assert.equal(await form.count(), 1);
  assert.equal(await form.isVisible(), true);
  assert.equal(await form.evaluate(el => el !== document.getElementById('clinicalFormEditor') && !el.contains(document.getElementById('clinicalFormEditor'))
    && !document.getElementById('clinicalFormEditor').contains(el)), true, 'Side-panel action must have a separate, non-nested form owner');
  assert.equal(await form.evaluate(el => el.classList.contains('js-sync-clinical-fields')), sync);
  return form;
}
async function noDuplicateSubmitListeners(page, context) {
  // Read-only Chromium inspection; never calls a handler or alters page state.
  const cdp = await context.newCDPSession(page);
  try {
    const { result } = await cdp.send('Runtime.evaluate', { expression: 'document.querySelector("form.js-sync-clinical-fields")', returnByValue: false });
    assert.ok(result.objectId && result.subtype !== 'null', 'Expected a real workflow form');
    const { listeners } = await cdp.send('DOMDebugger.getEventListeners', { objectId: result.objectId });
    assert.ok(listeners.filter(listener => listener.type === 'submit' && listener.useCapture).length <= 1, 'Cold/page-load initialization must not bind duplicate field-sync submit listeners');
  } finally { await cdp.detach(); }
}

// Run this focused suite only after the redesign owner signals readiness.
test('Strict CLI fixture renders the real editor/partial/confirmation and rejects foreign helpers or routes', { timeout: 25000 }, () => {
  const options = { origin: 'http://127.0.0.1:12345', path: editPath, data: fixtureData('draft-licensed') };
  const html = renderFixture(options);
  assert.match(html, /class="[^"]*guidance-interview[^\"]*ce-encounter/);
  assert.match(html, /id="clinicalFormEditor"/);
  assert.match(html, /id="page-styles" hidden>[\s\S]*assets\/css\/pages\/guidance-interview\.css/);
  assert.match(html, /id="page-scripts" hidden>[\s\S]*assets\/js\/pages\/guidance-interview\.js/);
  assert.match(html, /id="synapseConfirmModal"[\s\S]*data-confirm-message[\s\S]*data-confirm-accept/);
  assert.match(html, /data-navigation-scope="synthetic-guidance-interview-only"/);
  for (const id of groups) assert.ok(html.includes(`id="${id}"`), `Missing preserved PIF group ${id}`);
  assert.throws(() => renderFixture({ ...options, origin: 'https://example.com' }));
  assert.throws(() => renderFixture({ ...options, path: '/guidance/cases/1' }));
  assert.throws(() => renderFixture({ ...options, screen: 'partials/header' }));
  assert.throws(() => renderFixture({ ...options, extraHelper: 'session' }));
  const source = fs.readFileSync(renderer, 'utf8');
  assert.match(source, /PHP_SAPI !== 'cli'/);
  assert.match(source, /Unexpected view\/helper dependency/);
  assert.doesNotMatch(source, /require\s+[^;]*(?:vendor\/autoload|bootstrap|Controllers\/|Models\/)|session_start\s*\(|Database::|DotEnv|\.env['"]/);
  assert.doesNotMatch(fs.readFileSync(path.join(publicRoot, 'assets/css/style.css'), 'utf8'), /guidance-interview\.css/, 'PIF CSS must not be a global import');
  for (const key of [PCF, CCF]) {
    const legacy = renderFixture({ ...options, data: fixtureData('draft-licensed', key) });
    assert.doesNotMatch(legacy, /guidance-interview\.css|guidance-interview\.js|class="[^"]*guidance-interview/);
  }
});

test('Six role/status modes preserve the full editor, anchors, preview/issue conditions, and separate workflow form owners', { timeout: 60000 }, async t => {
  for (const mode of modes) await withPage(t, { mode }, async ({ page, state }) => {
    const editable = mode === 'sample-create' || mode.startsWith('draft-');
    await assertContracts(page, PIF, editable);
    assert.equal(await editorOf(page).getAttribute('action'), harness.origin + (mode === 'sample-create' ? '/guidance/clinical/forms/create' : editPath + '/save'));
    const preview = page.locator(`#main a[href$="${editPath}/pdf?mode=preview"]`), issue = page.locator(`#main a[href$="${editPath}/pdf?mode=issue"]`);
    assert.equal(await preview.count(), mode === 'sample-create' ? 0 : 1);
    assert.equal(await issue.count(), mode === 'finalized' ? 1 : 0);
    if (mode !== 'sample-create') assert.equal(await preview.getAttribute('target'), '_blank');
    if (mode === 'finalized') {
      assert.equal(await issue.getAttribute('target'), '_blank');
      assert.equal(await rootOf(page).getByText(statement, { exact: true }).count(), 2, 'Synthetic author/supervisor attestations must both render');
      assert.match(await rootOf(page).innerText(), /Synthetic Author Sample/);
      assert.match(await rootOf(page).innerText(), /synthetic-supervisor/);
    }
    assert.equal(await editorOf(page).locator('button[type="submit"]').count(), editable ? 1 : 0);
    if (editable) assert.equal((await editorOf(page).locator('button[type="submit"]').textContent()).trim(), mode === 'sample-create' ? 'Create Encrypted Draft' : 'Save Encrypted Draft');
    const expected = mode === 'draft-associate' ? 'submit-cosign' : mode === 'draft-licensed' ? 'finalize' : mode === 'pending-assigned' ? 'cosign' : null;
    for (const action of ['submit-cosign', 'finalize', 'cosign']) assert.equal(await actionOf(page, action).count(), action === expected ? 1 : 0);
    if (expected) await assertSeparateAction(page, expected, expected !== 'cosign');
    assert.equal(await page.locator(`#main a[href$="${queuePath}"]`).count() >= 1, true);
    assert.equal(state.posts.length, 0);
    await captureFinal(page, `mode-${mode}-light-1440`);
  });
});

test('Create requires consent and a valid visible date, then posts all original fields and nonzero context IDs once', { timeout: 30000 }, async t => {
  await withPage(t, { mode: 'sample-create' }, async ({ page, state }) => {
    const editor = editorOf(page), save = editor.locator('button[type="submit"]');
    await save.click();
    assert.equal(await page.locator('#field_privacy_consent_acknowledged').evaluate(el => el.validity.valueMissing), true);
    assert.equal(state.posts.length, 0); assert.equal(await modalOf(page).isVisible(), false);
    await page.locator('#field_privacy_consent_acknowledged').check();
    await dateText(page, 'field_interview_date', ''); await save.click();
    assert.equal(await page.locator('#field_interview_date_display').evaluate(el => el.validity.valueMissing), true);
    assert.equal(state.posts.length, 0);
    await dateText(page, 'field_interview_date', '31/02/2030'); await save.click();
    assert.equal(await page.locator('#field_interview_date_display').evaluate(el => el.validity.valid), false);
    assert.equal(await page.locator('#field_interview_date').inputValue(), '', 'Invalid visible text must not post a stale ISO date');
    assert.equal(state.posts.length, 0);
    await dateText(page, 'field_interview_date', '01/02/2030');
    assert.equal(await page.locator('#field_interview_date').inputValue(), '2030-02-01');
    const expected = structuredClone(state.records.get(PIF)); expected.interview_date = '2030-02-01'; expected.privacy_consent_acknowledged = 1;
    await waitPosts(page, state, 1, () => save.click());
    assertPost(state.posts[0], 'create', fieldEntries(expected), [['form_key', PIF], ['person_id', '97102'], ['case_id', '97010'], ['episode_id', '97014'], ['session_id', '97021']]);
    assert.equal(state.posts[0].status, 200);
    await page.waitForURL(harness.origin + editPath); await ready(page);
    assert.equal(await page.locator('#field_interview_date').inputValue(), expected.interview_date);
    assert.equal(await page.locator('#field_privacy_consent_acknowledged').isChecked(), true);
    assert.equal(await editorOf(page).locator('input[name="form_key"],input[name="appointment_id"]').count(), 0);
    await captureFinal(page, 'created-draft-light-1440');
  });
});

test('Cold draft save preserves empty optional text, current enum/date, and ordered checkbox 0/1', { timeout: 25000 }, async t => {
  await withPage(t, { mode: 'draft-licensed' }, async ({ page, state, context }) => {
    await noDuplicateSubmitListeners(page, context);
    await page.locator('#field_problem_duration').fill('');
    await page.locator('#field_presenting_concerns').fill('Synthetic updated concerns <literal> & "quoted".');
    await choose(page, 'field_concern_severity', 'very_serious');
    await dateText(page, 'field_interview_date', '02/02/2030');
    const expected = structuredClone(state.records.get(PIF));
    expected.concern_severity = 'very_serious';
    expected.problem_duration = ''; expected.presenting_concerns = 'Synthetic updated concerns <literal> & "quoted".'; expected.interview_date = '2030-02-02';
    await waitPosts(page, state, 1, () => editorOf(page).locator('button[type="submit"]').click());
    assertPost(state.posts[0], 'save', fieldEntries(expected));
    await ready(page); await page.waitForFunction(() => document.querySelector('#field_interview_date').value === '2030-02-02' && !document.querySelector('#clinicalFormEditor button[type="submit"]').disabled);
    assert.equal(await page.locator('#field_problem_duration').inputValue(), '');
    assert.equal(await page.locator('#field_presenting_concerns').inputValue(), expected.presenting_concerns);
    await assertContracts(page, PIF); await noDuplicateSubmitListeners(page, context);
  });
});

test('Associate review cancels without POST; an explicit rejected 0 consent attempt then changed 0/1 consent resyncs without stale duplicates', { timeout: 30000 }, async t => {
  await withPage(t, { mode: 'draft-associate', postStatuses: [422, 200] }, async ({ page, state, context }) => {
    let form = await assertSeparateAction(page, 'submit-cosign', true);
    assert.equal(await form.locator('#submissionNotes').getAttribute('name'), 'submission_notes');
    await page.locator('#field_hoped_changes').fill('Synthetic edited hoped changes for supervisor.');
    await form.locator('#submissionNotes').fill('Synthetic supervision question <literal> & "quoted".');
    await ask(page, form); await cancel(page); assert.equal(state.posts.length, 0);
    assert.equal(await form.locator('input[data-synced-field="1"]').count(), 0, 'Cancellation must not run the approved field sync');
    await page.locator('#field_privacy_consent_acknowledged').uncheck();
    await ask(page, form); await accept(page, state, 1);
    const expected = structuredClone(state.records.get(PIF)); expected.hoped_changes = 'Synthetic edited hoped changes for supervisor.'; expected.privacy_consent_acknowledged = 0;
    const extras = [['submission_notes', 'Synthetic supervision question <literal> & "quoted".']];
    assertPost(state.posts[0], 'submit-cosign', fieldEntries(expected), extras);
    assert.equal(state.posts[0].status, 422);
    await page.locator('.synapse-toast-message').filter({ hasText: 'Synthetic validation rejected' }).waitFor({ state: 'visible' });
    assert.equal(await page.locator('#field_hoped_changes').inputValue(), expected.hoped_changes);
    await page.locator('#field_privacy_consent_acknowledged').check(); expected.privacy_consent_acknowledged = 1;
    form = actionOf(page, 'submit-cosign'); await ask(page, form); await accept(page, state, 2);
    assertPost(state.posts[1], 'submit-cosign', fieldEntries(expected), extras, 'interview-token-1');
    assert.equal(state.posts[1].status, 200);
    assert.equal(state.posts[1].fields.filter(([name]) => name.startsWith('fields[')).length, fieldEntries(expected).length);
    if (await actionOf(page, 'submit-cosign').count()) await noDuplicateSubmitListeners(page, context);
    assert.equal(await editorOf(page).locator('#submissionNotes,[name="submission_notes"]').count(), 0);
  });
});

test('Licensed finalization keeps its own required attestation and original confirmation, cancel, statement, and edited field payload', { timeout: 25000 }, async t => {
  await withPage(t, { mode: 'draft-licensed' }, async ({ page, state }) => {
    const form = await assertSeparateAction(page, 'finalize', true);
    assert.equal(await form.locator('#directAttestConfirm').getAttribute('name'), 'attestation_confirmed');
    assert.equal(await form.locator('#directAttestConfirm').evaluate(el => el.required), true);
    await form.locator('button[type="submit"]').click();
    assert.equal(state.posts.length, 0); assert.equal(await modalOf(page).isVisible(), false);
    await form.locator('#directAttestConfirm').check();
    await page.locator('#field_desired_help').fill('Synthetic edited desired help.');
    await ask(page, form); await capture(page, 'finalize-confirmation-light-1440'); await cancel(page);
    assert.equal(state.posts.length, 0);
    assert.equal(await editorOf(page).locator('[name="attestation_statement"],[name="attestation_confirmed"]').count(), 0);
    const expected = structuredClone(state.records.get(PIF)); expected.desired_help = 'Synthetic edited desired help.';
    await ask(page, form); await accept(page, state, 1);
    assertPost(state.posts[0], 'finalize', fieldEntries(expected), [['attestation_statement', statement], ['attestation_confirmed', '1']]);
    assert.equal(state.mode, 'finalized');
  });
});

test('Assigned supervisor cosign preserves disabled readonly controls and sends only its separate notes/attestation, never editor fields', { timeout: 25000 }, async t => {
  await withPage(t, { mode: 'pending-assigned', theme: 'dark', width: 390 }, async ({ page, state }) => {
    await assertContracts(page, PIF, false);
    const form = await assertSeparateAction(page, 'cosign', false);
    assert.equal(await form.locator('#supervisorNotes').getAttribute('name'), 'supervisor_notes');
    assert.equal(await form.locator('#coSignConfirm').getAttribute('name'), 'attestation_confirmed');
    assert.equal(await form.locator('#coSignConfirm').evaluate(el => el.required), true);
    await form.locator('button[type="submit"]').click();
    assert.equal(await modalOf(page).isVisible(), false); assert.equal(state.posts.length, 0);
    await form.locator('#supervisorNotes').fill('Synthetic supervisor review <literal> & "quoted".');
    await form.locator('#coSignConfirm').check();
    await ask(page, form); await capture(page, 'cosign-confirmation-dark-390'); await cancel(page);
    assert.equal(state.posts.length, 0);
    await ask(page, form); await accept(page, state, 1);
    assertPost(state.posts[0], 'cosign', [], [['supervisor_notes', 'Synthetic supervisor review <literal> & "quoted".'], ['attestation_statement', statement], ['attestation_confirmed', '1']]);
    assert.equal(state.posts[0].fields.some(([name]) => name.startsWith('fields[')), false);
    await page.locator(`#main a[href$="${editPath}/pdf?mode=issue"]`).waitFor({ state: 'visible' });
    await ready(page); await assertContracts(page, PIF, false); await noOverflow(page);
    await captureFinal(page, 'cosigned-finalized-dark-390');
  });
});

test('Same-shell queue navigation and repeated navigation-in initialize fresh fields once, keep PIF CSS scoped, and refresh the latest review payload to readonly pending co-sign', { timeout: 120000 }, async t => {
  await withPage(t, { mode: 'draft-associate', pathname: queuePath, diagnostic: true, postStatuses: [200, 200, 422, 200] }, async ({ page, state, context }) => {
    const start = Date.now();
    let stepNumber = 0;
    async function logState(label, phase) {
      const snapshot = await page.locator('html').evaluate(() => {
        const editor = document.getElementById('clinicalFormEditor');
        return { path: location.pathname + location.search, ready: document.readyState, navigating: document.body.classList.contains('is-navigating'),
          mainInert: document.getElementById('main')?.inert, status: document.getElementById('navigation-status')?.textContent,
          queue: !!document.getElementById('guidanceInterviewFixtureQueue'), pif: !!document.querySelector('.guidance-interview'),
          editor: !!editor, editorDirty: !!(editor && window.SynapseNavigation?.hasUnsavedChanges(null, { within: [editor] })),
          pendingCosign: !!document.querySelector('.guidance-interview .ce-notice-amber'),
          toastMessages: [...document.querySelectorAll('.synapse-toast-message')].map(message => message.textContent),
          date: document.getElementById('field_interview_date')?.value,
          severity: document.getElementById('field_concern_severity')?.value,
          consent: document.getElementById('field_privacy_consent_acknowledged')?.checked,
          forms: [...document.querySelectorAll('#main form')].map(form => ({ action: new URL(form.action).pathname,
            busy: form.getAttribute('aria-busy'), syncedFields: form.querySelectorAll('[data-synced-field="1"]').length })),
          pifStyles: document.querySelectorAll('#page-styles link[href*="guidance-interview.css"]').length,
          pifScripts: document.querySelectorAll('#page-scripts script[src*="guidance-interview.js"]').length,
          events: window.fixtureInterviewEvents?.length };
      }, null, { timeout: 10000 });
      console.log(`Navigation step ${stepNumber} ${phase} ${label}: ${JSON.stringify({ elapsedMs: Date.now() - start,
        posts: state.posts.length, requests: state.requests.length, ...snapshot })}`);
    }
    async function step(label, action) {
      stepNumber++;
      console.log(`Navigation step ${stepNumber} begin ${label} at ${Date.now() - start}ms`);
      try { await action(); await logState(label, 'complete'); }
      catch (error) {
        console.log(`Navigation step ${stepNumber} failure ${label}: ${error.message}`);
        await logState(label, 'failure').catch(observation => console.log(`Navigation read-only observation failed: ${observation.message}`));
        throw error;
      }
    }
    await logState('initial synthetic queue', 'ready');
    const header = await page.locator('#header').elementHandle(), sidebar = await page.locator('#app-sidebar').elementHandle();
    const initialDocument = await page.locator('html').elementHandle();
    async function enter(label) {
      await step(label + ' click entry', () => page.getByRole('link', { name: 'Open synthetic interview', exact: true }).click());
      await step(label + ' navigation ready', () => ready(page));
      await step(label + ' field contracts/listeners/shell identity', async () => {
        await assertContracts(page, PIF); await noDuplicateSubmitListeners(page, context);
        assert.equal(await header.evaluate(el => el === document.getElementById('header')), true);
        assert.equal(await sidebar.evaluate(el => el === document.getElementById('app-sidebar')), true);
        assert.equal(await initialDocument.evaluate(el => el === document.documentElement), true, 'Navigation must swap #main, not cold reload the page');
      });
    }
    for (let round = 0; round < 2; round++) {
      const label = `round ${round + 1}`;
      await enter(label);
      const before = await page.evaluate(() => window.fixtureInterviewEvents.filter(event => event.id === 'field_interview_date').length);
      await step(label + ' visible date edit', () => dateText(page, 'field_interview_date', `${String(round + 3).padStart(2, '0')}/02/2030`));
      assert.equal(await page.evaluate(() => window.fixtureInterviewEvents.filter(event => event.id === 'field_interview_date').length), before + 1, 'One visible date edit makes one hidden-mirror commit');
      await step(label + ' real enum selection', () => choose(page, 'field_concern_severity', round ? 'not_so_serious' : 'very_serious'));
      await step(label + ' consent unchecked then checked', async () => {
        await page.locator('#field_privacy_consent_acknowledged').uncheck(); await page.locator('#field_privacy_consent_acknowledged').check();
      });
      const expected = structuredClone(state.records.get(PIF)); expected.interview_date = `2030-02-0${round + 3}`;
      expected.concern_severity = round ? 'not_so_serious' : 'very_serious'; expected.privacy_consent_acknowledged = 1;
      await step(label + ' save and exact payload', async () => {
        await waitPosts(page, state, round + 1, () => editorOf(page).locator('button[type="submit"]').click());
        assertPost(state.posts[round], 'save', fieldEntries(expected), [], `interview-token-${round}`);
        await ready(page); await page.waitForFunction(() => !document.querySelector('#clinicalFormEditor button[type="submit"]').disabled);
      });
      await step(label + ' return queue and remove PIF CSS', async () => {
        await page.locator(`#main a[href$="${queuePath}"]`).first().click(); await ready(page, null);
        assert.equal(await page.locator('#page-styles link[href*="guidance-interview.css"]').count(), 0);
        assert.equal(await page.evaluate(() => [...document.styleSheets].some(sheet => /guidance-interview\.css/.test(sheet.href || ''))), false);
      });
    }
    await step('legacy navigation-in and field contracts', async () => {
      await page.getByRole('link', { name: 'Open synthetic psychosocial contact', exact: true }).click(); await ready(page, PCF); await assertContracts(page, PCF);
    });
    await step('return from legacy to queue', async () => {
      await page.locator(`#main a[href$="${queuePath}"]`).first().click(); await ready(page, null);
    });
    await enter('after legacy');
    await step('latest narrative and separate review note', async () => {
      await page.locator('#field_presenting_concerns').fill('Synthetic latest navigation-in concerns.');
      const form = await assertSeparateAction(page, 'submit-cosign', true);
      await form.locator('#submissionNotes').fill('Synthetic navigation-in supervision note.');
    });
    const beforeReviewRecord = structuredClone(state.records.get(PIF));
    const expected = structuredClone(beforeReviewRecord); expected.presenting_concerns = 'Synthetic latest navigation-in concerns.';
    const form = actionOf(page, 'submit-cosign');
    const outgoingEditor = await editorOf(page).elementHandle();
    const reviewNotes = 'Synthetic navigation-in supervision note.';
    const editorDirty = () => editorOf(page).evaluate(editor => window.SynapseNavigation.hasUnsavedChanges(null, { within: [editor] }));
    const viewCount = () => state.requests.filter(request => request.method === 'GET').length;
    const beforeReviewViews = viewCount();
    await step('review cancellation preserves editor dirty and makes zero new POST/GET', async () => {
      assert.equal(await editorDirty(), true, 'Editing the documentation must mark the actual editor dirty');
      await ask(page, form);
      assert.equal(await editorDirty(), true, 'Opening confirmation must not mark the editor saved before approval');
      assert.equal(state.posts.length, 2);
      await cancel(page);
      assert.equal(state.posts.length, 2); assert.equal(viewCount(), beforeReviewViews);
      assert.equal(await editorDirty(), true, 'Cancellation must preserve unsaved editor changes');
      assert.equal(await outgoingEditor.evaluate(editor => editor === document.getElementById('clinicalFormEditor') && editor.isConnected), true);
      assert.equal(await page.locator('#field_presenting_concerns').inputValue(), expected.presenting_concerns);
      assert.equal(await form.locator('#submissionNotes').inputValue(), reviewNotes);
      assert.equal(await editorOf(page).locator('button[type="submit"]').isEnabled(), true);
      assert.equal(await form.locator('input[data-synced-field="1"]').count(), 0, 'Cancellation must not run approved field-sync logic');
      assert.deepEqual(state.records.get(PIF), beforeReviewRecord);
    });
    await step('rejected review preserves dirty editor, unsaved values, and original draft screen', async () => {
      await ask(page, form);
      assert.equal(await editorDirty(), true, 'Confirmation still must not clear editor dirty before a successful response');
      await accept(page, state, 3);
      assertPost(state.posts[2], 'submit-cosign', fieldEntries(expected), [['submission_notes', reviewNotes]], 'interview-token-2');
      assert.equal(state.posts[2].status, 422);
      await page.locator('.synapse-toast-message').filter({ hasText: 'Synthetic validation rejected' }).waitFor({ state: 'visible' });
      assert.equal(await editorDirty(), true, 'A known rejected submission must not mark the copied documentation saved');
      assert.equal(viewCount(), beforeReviewViews, 'A rejected review must not navigate or discard the current editor');
      assert.equal(state.mode, 'draft-associate'); assert.deepEqual(state.records.get(PIF), beforeReviewRecord);
      assert.equal(await outgoingEditor.evaluate(editor => editor === document.getElementById('clinicalFormEditor') && editor.isConnected), true);
      assert.equal(await page.locator('#field_presenting_concerns').inputValue(), expected.presenting_concerns);
      assert.equal(await form.locator('#submissionNotes').inputValue(), reviewNotes);
      assert.equal(await editorOf(page).locator('button[type="submit"]').isEnabled(), true);
      assert.equal(await form.locator('button[type="submit"]').isEnabled(), true);
      assert.equal(await page.locator('meta[name="csrf-token"]').getAttribute('content'), 'interview-token-3');
    });
    await step('new explicit corrected review accepts the current field payload once', async () => {
      expected.presenting_concerns = 'Synthetic corrected navigation-in concerns after rejection.';
      await page.locator('#field_presenting_concerns').fill(expected.presenting_concerns);
      assert.equal(await editorDirty(), true);
      await ask(page, form); assert.equal(await editorDirty(), true);
      await accept(page, state, 4);
      assertPost(state.posts[3], 'submit-cosign', fieldEntries(expected), [['submission_notes', reviewNotes]], 'interview-token-3');
      assert.equal(state.posts[3].status, 200);
    });
    await step('successful review authoritatively refreshes to pending co-sign readonly without dirty-blocked warning', async () => {
      // Payload success alone is insufficient: the actual navigation owner must
      // GET the pending screen, replace the dirty editor, and finish reconciliation.
      await rootOf(page).getByText('Awaiting Supervisor Co-Sign', { exact: true }).waitFor({ state: 'visible', timeout: 10000 });
      await ready(page); await assertContracts(page, PIF, false);
      assert.equal(await outgoingEditor.evaluate(editor => !editor.isConnected), true, 'A known successful review must replace the outgoing editor through a real GET');
      assert.equal(state.mode, 'pending-oversight'); assert.equal(viewCount(), beforeReviewViews + 1);
      assert.equal(state.requests.at(-1).method, 'GET'); assert.equal(state.requests.at(-1).path, editPath);
      assert.equal(state.requests.at(-1).headers['x-synapse-navigation'], '1');
      assert.equal(await rootOf(page).getByText('Pending Supervisor Co-Sign', { exact: true }).count() >= 1, true);
      assert.equal(await editorOf(page).locator('button[type="submit"]').count(), 0);
      assert.equal(await actionOf(page, 'submit-cosign').count(), 0);
      assert.equal(await actionOf(page, 'finalize').count(), 0); assert.equal(await actionOf(page, 'cosign').count(), 0);
      assert.equal(await page.locator('#field_presenting_concerns').inputValue(), expected.presenting_concerns);
      assert.equal(await editorDirty(), false, 'Successfully saved copied fields must not leave a stale dirty editor blocking reconciliation');
      assert.equal(await page.evaluate(() => window.SynapseNavigation.hasUnsavedChanges()), false);
      await page.locator('.synapse-toast-message').filter({ hasText: 'Synthetic submit-cosign payload captured in RAM.' }).waitFor({ state: 'visible' });
      assert.equal(await page.locator('.synapse-toast-message').filter({ hasText: /Saved, but|could not be refreshed|Finish any affected edits/i }).count(), 0,
        'A successful copied-field review must not produce a saved-but-dirty-refresh-blocked warning');
      assert.equal(await page.locator('.synapse-toast-action').filter({ hasText: 'Retry refresh' }).count(), 0);
      assert.equal(state.posts.length, 4, 'Refreshing the pending screen must never replay the accepted mutation');
    });
    await step('real navigation traffic and one installed page script', async () => {
      assert.ok(state.requests.filter(request => request.method === 'GET' && request.path.startsWith(editPath)).every(request => request.headers['x-synapse-navigation'] === '1'), 'All editor entries must use the real navigation owner');
      const scriptLoads = await page.evaluate(() => performance.getEntriesByType('resource').filter(entry => /\/assets\/js\/pages\/guidance-interview\.js(?:\?|$)/.test(entry.name)).length);
      assert.equal(scriptLoads, 1, 'A PIF-only external page script must be installed once across repeated navigation');
    });
    await captureFinal(page, 'navigation-pending-readonly-light-1440');
  });
});

test('Other two clinical forms retain shared field IDs, encrypted narratives, select/date/time/datetime behavior and no PIF stylesheet', { timeout: 40000 }, async t => {
  for (const key of [PCF, CCF]) await withPage(t, { mode: 'sample-create', key, theme: 'dark', width: 390 }, async ({ page, state }) => {
    await assertContracts(page, key);
    assert.equal(await editorOf(page).locator('.row.g-3').count() >= 1, true, 'Other forms retain the legacy field-grid layout');
    const expected = structuredClone(state.records.get(key));
    await dateText(page, 'field_session_date', '05/02/2030'); expected.session_date = '2030-02-05';
    if (key === PCF) { await choose(page, 'field_modality', 'phone'); expected.modality = 'phone'; }
    else {
      await choose(page, 'field_session_type', 'follow_up'); expected.session_type = 'follow_up';
      await dateText(page, 'field_time_start', '10:45 AM'); expected.time_start = '10:45';
      await dateText(page, 'field_next_schedule', '08/02/2030 11:30 AM'); expected.next_schedule = '2030-02-08T11:30';
    }
    const requiredNarrative = key === PCF ? 'client_state' : 'concerns_discussed';
    await page.locator(`#field_${requiredNarrative}`).fill('Synthetic legacy narrative <literal> & "quoted".'); expected[requiredNarrative] = 'Synthetic legacy narrative <literal> & "quoted".';
    assert.match(await editorOf(page).locator(`label[for="field_${requiredNarrative}"]`).innerText(), /Encrypted/);
    await waitPosts(page, state, 1, () => editorOf(page).locator('button[type="submit"]').click());
    assertPost(state.posts[0], 'create', fieldEntries(expected), [['form_key', key], ['person_id', '97102'], ['case_id', '97010'], ['episode_id', '97014'], ['session_id', '97021']]);
    await page.waitForURL(harness.origin + editPath); await ready(page, key); await assertContracts(page, key);
    assert.equal(await page.locator('#field_session_date').inputValue(), expected.session_date);
    if (key === CCF) { assert.equal(await page.locator('#field_time_start').inputValue(), '10:45'); assert.equal(await page.locator('#field_next_schedule').inputValue(), '2030-02-08T11:30'); }
    await captureFinal(page, `legacy-${key === PCF ? 'pcf' : 'ccf'}-dark-390`);
  });
});

test('Light/dark 1440/768/390/320 layouts keep five sections and long literal metadata/narratives/attestations within the PIF', { timeout: 80000 }, async t => {
  for (const theme of ['light', 'dark']) for (const width of [1440, 768, 390, 320]) {
    const mode = width >= 768 ? 'sample-create' : 'finalized';
    await withPage(t, { mode, theme, width, long: true }, async ({ page, state }) => {
      await assertContracts(page, PIF, mode === 'sample-create');
      assert.equal(await rootOf(page).locator('img,script,[onerror]').count(), 0, 'Hostile synthetic text must stay literal, never execute or fetch');
      assert.ok((await page.locator('#field_presenting_concerns').inputValue()).includes(hostile));
      for (const id of groups) {
        const links = rootOf(page).locator(`a[href="#${id}"]`);
        assert.ok(await links.count() >= 1, `All five preserved anchor destinations must be navigable: ${id}`);
      }
      if (mode === 'finalized') assert.ok((await rootOf(page).innerText()).includes(longText), 'Readonly ledger/metadata must not lose long evidence');
      await captureFinal(page, `long-${mode}-${theme}-${width}`);
      await noOverflow(page);
      assert.equal(state.posts.length, 0);
    });
  }
});
