'use strict';

const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const h = require('./harness.cjs');

const ROOT = h.ROOT;
const { chromium } = require(path.join(ROOT, 'writable/widget-test-tools/node_modules/playwright'));
const BASE_URL = h.BASE_URL;
const FFMPEG = fs.existsSync('C:/ffmpeg/bin/ffmpeg.exe') ? 'C:/ffmpeg/bin/ffmpeg.exe' : 'ffmpeg';
const VIDEOS_DIR = path.join(ROOT, 'papers/blackbox/evidence/dryrun-2026-12-17/videos');
const TMP_DIR = path.join(ROOT, 'papers/blackbox/evidence/dryrun-2026-12-17/tmp-referral-rec');

// Exact 16:9 1:1 DPI viewport (no Windows DPI zoom cropping)
const VIEWPORT = { width: 1440, height: 810 };

fs.mkdirSync(VIDEOS_DIR, { recursive: true });
fs.mkdirSync(TMP_DIR, { recursive: true });

function findChromium() {
  const candidates = [
    process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
    'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
  ].filter(Boolean);
  for (const p of candidates) {
    if (fs.existsSync(p)) return p;
  }
  return undefined;
}

const CURSOR_SCRIPT = () => {
  if (window.__bbCursorInstalled) return;
  window.__bbCursorInstalled = true;
  const KEY = '__bb_rec_cursor_v2';
  let pos = { x: 320, y: 220 };
  try {
    const saved = window.sessionStorage.getItem(KEY);
    if (saved) {
      const p = JSON.parse(saved);
      if (typeof p.x === 'number' && typeof p.y === 'number') pos = p;
    }
  } catch (_) {}

  let layer, pointer, ring;
  function mount() {
    if (!document.documentElement) return false;
    if (layer && layer.isConnected) return true;
    layer = document.createElement('div');
    layer.id = '__bb_cursor_layer';
    layer.style.cssText = 'position:fixed;inset:0;z-index:2147483647;pointer-events:none;overflow:hidden;';
    ring = document.createElement('div');
    ring.style.cssText = 'position:fixed;left:0;top:0;width:36px;height:36px;margin-left:-18px;margin-top:-18px;border-radius:50%;border:2.5px solid rgba(128,0,0,0.85);background:rgba(128,0,0,0.16);opacity:0;transform:translate3d(-100px,-100px,0) scale(0.35);pointer-events:none;';
    pointer = document.createElement('div');
    pointer.style.cssText = `position:fixed;left:0;top:0;width:26px;height:26px;margin-left:-2px;margin-top:-2px;transform:translate3d(${pos.x}px,${pos.y}px,0);filter:drop-shadow(0 2px 4px rgba(0,0,0,0.45));pointer-events:none;`;
    pointer.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="26" height="26" viewBox="0 0 24 24"><path d="M3 2 L3 19 L7.8 14.6 L11.1 21.5 L13.8 20.2 L10.5 13.4 L17.2 13.4 Z" fill="#111827" stroke="#ffffff" stroke-width="1.6" stroke-linejoin="round"/></svg>';
    layer.append(ring, pointer);
    document.documentElement.appendChild(layer);
    return true;
  }
  function move(x, y) {
    pos = { x, y };
    try { window.sessionStorage.setItem(KEY, JSON.stringify(pos)); } catch (_) {}
    if (!mount()) return;
    pointer.style.transform = `translate3d(${x}px,${y}px,0)`;
  }
  document.addEventListener('mousemove', (e) => move(e.clientX, e.clientY), true);
  document.addEventListener('mousedown', (e) => {
    move(e.clientX, e.clientY);
    if (!mount()) return;
    ring.style.transition = 'none';
    ring.style.opacity = '0.95';
    ring.style.transform = `translate3d(${e.clientX}px,${e.clientY}px,0) scale(0.45)`;
    requestAnimationFrame(() => {
      ring.style.transition = 'transform 420ms ease-out, opacity 420ms ease-out';
      ring.style.opacity = '0';
      ring.style.transform = `translate3d(${e.clientX}px,${e.clientY}px,0) scale(1.35)`;
    });
  }, true);
  document.addEventListener('DOMContentLoaded', () => move(pos.x, pos.y));
  window.addEventListener('load', () => move(pos.x, pos.y));
};

async function syncCursor(page) {
  const c = page._cursor || { x: 320, y: 220 };
  await page.mouse.move(c.x, c.y).catch(() => {});
}

async function settlePage(page, extraMs = 900) {
  await page.waitForLoadState('domcontentloaded', { timeout: 20000 }).catch(() => {});
  await page.waitForLoadState('networkidle', { timeout: 20000 }).catch(() => {});
  await page.waitForFunction(() => document.readyState === 'complete', { timeout: 15000 }).catch(() => {});
  await page.evaluate(async () => {
    if (document.fonts && document.fonts.ready) {
      try { await document.fonts.ready; } catch (_) {}
    }
  }).catch(() => {});
  await page.waitForFunction(() => {
    const main = document.querySelector('#main .main-content') || document.querySelector('#main');
    if (!main) return false;
    const style = window.getComputedStyle(main);
    return style.visibility !== 'hidden' && parseFloat(style.opacity || '1') > 0.5 && main.getBoundingClientRect().height > 80;
  }, { timeout: 15000 }).catch(() => {});
  await syncCursor(page);
  await page.waitForTimeout(extraMs);
}

async function assertNoErrorToast(page, stepLabel) {
  const errTexts = await page.evaluate(() => {
    const out = [];
    document.querySelectorAll('.toast, .synapse-toast, .alert-danger').forEach((el) => {
      const style = window.getComputedStyle(el);
      if (style.display === 'none' || style.visibility === 'hidden' || el.classList.contains('d-none')) return;
      const cls = (el.className || '').toLowerCase();
      const txt = (el.textContent || '').replace(/\s+/g, ' ').trim();
      if (!txt) return;
      if (cls.includes('danger') || cls.includes('error') || /not authorized|unable to|failed|invalid/i.test(txt)) {
        out.push(txt);
      }
    });
    return out;
  });
  assert.equal(errTexts.length, 0, `[${stepLabel}] Unexpected error toast/alert visible: ${errTexts.join(' | ')}`);
}

async function assertMutationOk(resp, stepLabel) {
  const status = resp.status();
  const body = await resp.text();
  assert.equal(status, 200, `[${stepLabel}] Expected HTTP 200, got ${status}: ${body.slice(0, 300)}`);
  let json = null;
  try { json = JSON.parse(body); } catch (_) {}
  if (json && Object.prototype.hasOwnProperty.call(json, 'success')) {
    assert.equal(json.success, true, `[${stepLabel}] Expected success=true, got: ${body.slice(0, 300)}`);
  }
  return json || { raw: body };
}

async function showChapterBanner(page, title, subtitle) {
  await page.evaluate(({ t, s }) => {
    const existing = document.getElementById('__rec_banner');
    if (existing) existing.remove();
    const el = document.createElement('div');
    el.id = '__rec_banner';
    el.style.cssText = [
      'position:fixed', 'bottom:18px', 'left:50%', 'transform:translateX(-50%)',
      'z-index:2147483646', 'background:rgba(17,24,39,0.94)', 'color:#fff',
      'padding:10px 20px', 'border-radius:999px', 'border:2px solid #800000',
      'box-shadow:0 8px 24px rgba(0,0,0,0.34)', 'font-family:system-ui,sans-serif',
      'display:flex', 'align-items:center', 'gap:10px', 'pointer-events:none',
      'font-size:13px', 'font-weight:600', 'white-space:nowrap',
    ].join(';');
    el.innerHTML = `<span style="background:#800000;color:#fff;padding:2px 10px;border-radius:999px;font-size:11px;text-transform:uppercase;letter-spacing:.05em;">${t}</span><span style="opacity:.94;font-weight:500;">${s}</span>`;
    document.body.appendChild(el);
  }, { t: title, s: subtitle });
  await page.waitForTimeout(1600);
}

// Smooth human-like curved mouse glide with ease-in-out pacing
async function glideTo(page, locator, { durationMs = 900, steps = 32 } = {}) {
  await locator.waitFor({ state: 'visible', timeout: 12000 });
  await locator.scrollIntoViewIfNeeded();
  await page.waitForTimeout(320);
  const box = await locator.boundingBox();
  if (!box) return null;
  const tx = Math.max(8, Math.min(VIEWPORT.width - 8, box.x + box.width / 2));
  const ty = Math.max(8, Math.min(VIEWPORT.height - 8, box.y + box.height / 2));
  const cur = page._cursor || { x: 320, y: 220 };
  const sx = cur.x;
  const sy = cur.y;
  const dx = tx - sx;
  const dy = ty - sy;
  const dist = Math.hypot(dx, dy);
  const totalMs = Math.max(650, Math.min(1500, durationMs + dist * 0.36));
  const stepMs = Math.max(14, Math.round(totalMs / steps));
  const arcMag = Math.min(54, Math.max(14, dist * 0.09)) * (((Math.round(tx + ty) % 2) === 0) ? 1 : -1);
  const nx = dist > 1 ? -dy / dist : 0;
  const ny = dist > 1 ? dx / dist : 0;
  const c1x = sx + dx * 0.33 + nx * arcMag;
  const c1y = sy + dy * 0.33 + ny * arcMag;
  const c2x = sx + dx * 0.72 + nx * arcMag * 0.55;
  const c2y = sy + dy * 0.72 + ny * arcMag * 0.55;

  for (let i = 1; i <= steps; i++) {
    const r = i / steps;
    const t = r < 0.5 ? 4 * r * r * r : 1 - Math.pow(-2 * r + 2, 3) / 2;
    const u = 1 - t;
    const x = u * u * u * sx + 3 * u * u * t * c1x + 3 * u * t * t * c2x + t * t * t * tx;
    const y = u * u * u * sy + 3 * u * u * t * c1y + 3 * u * t * t * c2y + t * t * t * ty;
    await page.mouse.move(x, y);
    await page.waitForTimeout(stepMs);
  }
  page._cursor = { x: tx, y: ty };
  await page.waitForTimeout(350);
  return { tx, ty };
}

async function moveAndClick(page, locator, opts = {}) {
  await glideTo(page, locator, opts);
  await locator.click();
  await page.waitForTimeout(opts.afterMs ?? 650);
}

async function moveAndFill(page, locator, text) {
  await glideTo(page, locator, { durationMs: 850 });
  await locator.click();
  await page.waitForTimeout(220);
  await locator.fill('');
  await locator.pressSequentially(text, { delay: text.length > 65 ? 18 : 32 });
  await page.waitForTimeout(420);
}

async function smoothScroll(page, dy, pauseMs = 900) {
  await page.evaluate((delta) => window.scrollBy({ top: delta, behavior: 'smooth' }), dy);
  await page.waitForTimeout(pauseMs);
}

async function smoothScrollTop(page, pauseMs = 700) {
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'smooth' }));
  await page.waitForTimeout(pauseMs);
}

// Click a visible navigation link (Portal App Dock tile or #app-sidebar link, expanding submenu if needed).
async function clickSidebarLink(page, hrefSubstr, groupText = null) {
  const dockLink = page.locator(`.portal-app-dock a[href*="${hrefSubstr}"]`).first();
  if (await dockLink.count() > 0 && await dockLink.isVisible()) {
    await moveAndClick(page, dockLink, { durationMs: 900, afterMs: 450 });
    await page.waitForFunction((s) => window.location.pathname.includes(s), hrefSubstr, { timeout: 15000 });
    await settlePage(page, 900);
    return;
  }

  const sidebar = page.locator('#app-sidebar, aside.sidebar').first();
  const link = sidebar.locator(`a[href*="${hrefSubstr}"]`).first();
  if (groupText) {
    const groupBtn = sidebar.locator(`button.nav-link:has-text("${groupText}")`).first();
    if (await groupBtn.count() > 0) {
      const expanded = await groupBtn.getAttribute('aria-expanded');
      if (expanded !== 'true') {
        await moveAndClick(page, groupBtn, { durationMs: 850, afterMs: 650 });
      }
    }
  }
  await link.waitFor({ state: 'visible', timeout: 8000 });
  await moveAndClick(page, link, { durationMs: 900, afterMs: 450 });
  await page.waitForFunction((s) => window.location.pathname.includes(s), hrefSubstr, { timeout: 15000 });
  await settlePage(page, 900);
}

// Select an option on either BalaySelect custom dropdown or native select, using visible mouse glide.
async function selectVisibleOption(page, selectSelector, value) {
  const sel = page.locator(selectSelector).first();
  await sel.scrollIntoViewIfNeeded();
  await page.waitForTimeout(300);
  const info = await sel.evaluate((el, val) => {
    const opt = Array.from(el.options).find((o) => o.value === val)
      || Array.from(el.options).find((o) => o.textContent.trim().toLowerCase() === String(val).toLowerCase());
    const wrap = el.closest('.bd-select');
    const toggle = wrap ? wrap.querySelector('.bd-select-toggle') : null;
    return {
      hasCustom: Boolean(toggle),
      label: opt ? opt.textContent.trim() : '',
    };
  }, value);

  if (info.hasCustom) {
    const toggle = sel.locator('xpath=ancestor::div[contains(@class,"bd-select")][1]//button[contains(@class,"bd-select-toggle")]').first();
    await moveAndClick(page, toggle, { durationMs: 780, afterMs: 450 });
    const menu = sel.locator('xpath=ancestor::div[contains(@class,"bd-select")][1]//div[contains(@class,"bd-select-menu")]').first();
    await menu.waitFor({ state: 'visible', timeout: 5000 });
    const items = menu.locator('.dropdown-item:not(.disabled)');
    const labels = await items.evaluateAll((els) => els.map((el) => (el.textContent || '').trim()));
    const idx = labels.findIndex((t) => t === info.label) >= 0
      ? labels.findIndex((t) => t === info.label)
      : labels.findIndex((t) => t.toLowerCase().includes(info.label.toLowerCase()));
    assert.ok(idx >= 0, `Option "${info.label}" (value=${value}) not found in custom dropdown: ${JSON.stringify(labels)}`);
    await moveAndClick(page, items.nth(idx), { durationMs: 750, afterMs: 500 });
    return;
  }
  await glideTo(page, sel, { durationMs: 750 });
  await sel.selectOption(value);
  await page.waitForTimeout(450);
}

async function confirmIfVisible(page) {
  const modal = page.locator('#synapseConfirmModal');
  const visible = await modal.waitFor({ state: 'visible', timeout: 2200 }).then(() => true).catch(() => false);
  if (!visible) return;
  const reasonBox = modal.locator('textarea, input[type="text"]').first();
  if (await reasonBox.count() > 0 && await reasonBox.isVisible()) {
    await moveAndFill(page, reasonBox, 'Entered in error');
  }
  const acceptBtn = modal.locator('[data-confirm-accept]').first();
  await moveAndClick(page, acceptBtn, { durationMs: 750, afterMs: 500 });
}

async function peekBell(page) {
  const bell = page.locator('#notifBellBtn, [data-notification-bell], .notification-bell-btn').first();
  if (await bell.count() > 0 && await bell.isVisible()) {
    await moveAndClick(page, bell, { durationMs: 900, afterMs: 1600 });
    await moveAndClick(page, bell, { durationMs: 500, afterMs: 550 });
  }
}

// Pre-authenticate in a throwaway unrecorded context so the recorded segment opens directly on a fully loaded dashboard,
// and trim the initial blank/load frames with ffmpeg -ss so the video starts cleanly on the painted page!
async function getAuthStorage(browser, username) {
  const tmpCtx = await browser.newContext({ viewport: VIEWPORT, deviceScaleFactor: 1 });
  const tmpPage = await tmpCtx.newPage();
  await h.loginAs(tmpPage, username, 'password123', BASE_URL);
  await settlePage(tmpPage, 300);
  const state = await tmpCtx.storageState();
  await tmpCtx.close();
  return state;
}

async function openSegment(browser, username, startPath, segmentName) {
  const storageState = await getAuthStorage(browser, username);
  const ctx = await browser.newContext({
    viewport: VIEWPORT,
    deviceScaleFactor: 1,
    storageState,
    recordVideo: { dir: TMP_DIR, size: VIEWPORT },
  });
  await ctx.addInitScript(CURSOR_SCRIPT);
  const clipStartMs = Date.now();
  const page = await ctx.newPage();
  page._cursor = { x: 320, y: 220 };
  const errors = [];
  page.on('response', (r) => {
    if (r.status() >= 400 && !r.url().includes('favicon')) {
      errors.push(`${r.status()} ${r.request().method()} ${r.url()}`);
    }
  });
  page.on('pageerror', (e) => errors.push(`PAGEERROR: ${e.message}`));

  await page.goto(BASE_URL + startPath, { waitUntil: 'networkidle' });
  await settlePage(page, 600);
  // Record exact offset after page is 100% painted so ffmpeg trims out any pre-load blank frames.
  const trimStartSec = Math.max(0, (Date.now() - clipStartMs - 150) / 1000);
  await page.waitForTimeout(700);
  return { ctx, page, segmentName, errors, trimStartSec };
}

async function closeSegment({ ctx, page, segmentName, errors, trimStartSec }) {
  await page.waitForTimeout(1900);
  let toastErr = null;
  try {
    await assertNoErrorToast(page, segmentName);
  } catch (e) {
    toastErr = e;
  }
  const video = page.video();
  await page.close().catch(() => {});
  await ctx.close().catch(() => {});
  if (toastErr) throw toastErr;
  assert.equal(errors.length, 0, `[${segmentName}] HTTP >=400 or JS errors occurred: ${errors.join('; ')}`);
  const webmPath = await video.path();
  const mp4Path = path.join(TMP_DIR, `${segmentName}.mp4`);
  execFileSync(FFMPEG, [
    '-y',
    '-ss', trimStartSec.toFixed(2),
    '-i', webmPath,
    '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '22',
    '-pix_fmt', 'yuv420p', '-r', '25', '-an', mp4Path,
  ], { stdio: 'ignore' });
  fs.rmSync(webmPath, { force: true });
  return mp4Path;
}

function concatSegments(mp4Paths, outputFile) {
  const listPath = path.join(TMP_DIR, 'concat-' + path.basename(outputFile, '.mp4') + '.txt');
  const content = mp4Paths.map((p) => `file '${p.replace(/\\/g, '/').replace(/'/g, "'\\''")}'`).join('\n');
  fs.writeFileSync(listPath, content, 'utf8');
  execFileSync(FFMPEG, [
    '-y', '-f', 'concat', '-safe', '0', '-i', listPath,
    '-c:v', 'libx264', '-preset', 'medium', '-crf', '21',
    '-pix_fmt', 'yuv420p', '-movflags', '+faststart', '-an', outputFile,
  ], { stdio: 'ignore' });
}

async function recordGuidanceFlow(browser) {
  console.log('\n=== Recording Flow 1: Employee -> Guidance Student Referral (Full Human Nav, 1440x810 1:1 DPI) ===');
  const clips = [];
  let refCode = null;

  // Clip 1: Employee navigates via sidebar -> Student Referral -> submits Guidance referral
  {
    const seg = await openSegment(browser, 'test.employee', '/portal', 'g1_employee_submit');
    const { page } = seg;
    await showChapterBanner(page, '1 / 4 · Employee Portal', 'Navigating via Sidebar -> Student Referral (Guidance)');
    await clickSidebarLink(page, '/portal/referrals/create');

    await showChapterBanner(page, '1 / 4 · Employee Portal', 'Looking up Student by Exact MIS ID & Selecting Guidance Reason');
    await moveAndFill(page, page.locator('#exactMisIdInput'), 'HUMUS-TEST-STUDENT');
    const [resResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/portal/referrals/resolve-student')),
      moveAndClick(page, page.locator('#resolveSubjectBtn')),
    ]);
    await assertMutationOk(resResp, 'g1.resolveStudent');
    await page.waitForSelector('input[name="subject_person_ids[]"]', { state: 'attached', timeout: 8000 });
    await page.waitForTimeout(600);

    await moveAndClick(page, page.locator('input[name="reasons[]"]').first());
    await moveAndFill(page, page.locator('#reasonsNarrative'), 'Student expressed significant academic stress during class consultation and requested Guidance support.');
    await moveAndFill(page, page.locator('#priorActionsTaken'), 'Adviser held brief initial check-in and informed student of Guidance referral.');

    const [storeResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/portal/referrals/store')),
      moveAndClick(page, page.locator('button[type="submit"][value="submit"]')),
    ]);
    await assertMutationOk(storeResp, 'g1.store');
    await page.waitForTimeout(1400);

    // Stay on page (live region refresh updates My Submitted & Draft Referrals without page.goto!)
    await smoothScrollTop(page);
    const firstRow = page.locator('.rf-history-row').first();
    const topNum = (await firstRow.locator('.rf-history-num').textContent() || '').trim();
    const m = topNum.match(/(?:GIR|GGR|REF)-[A-Z0-9-]+/);
    assert.ok(m, 'Could not extract Guidance referral number from: ' + topNum);
    refCode = m[0];
    console.log('Guidance referral submitted:', refCode);
    await showChapterBanner(page, '1 / 4 · Employee Portal', `Submitted ${refCode} — Visible in My Submitted & Draft Referrals`);
    await glideTo(page, firstRow, { durationMs: 900 });
    await page.waitForTimeout(1100);
    clips.push(await closeSegment(seg));
  }

  // Clip 2: Guidance Admin checks bell -> clicks sidebar -> Employee & Intake Referrals -> opens -> Mark Received -> Accept + Case + Call Slip
  {
    const seg = await openSegment(browser, 'test.guidance.admin', '/guidance', 'g2_guidance_accept');
    const { page } = seg;
    await showChapterBanner(page, '2 / 4 · Guidance Admin', 'Checking Alert Bell & Navigating via Sidebar -> Employee & Intake Referrals');
    await peekBell(page);
    await clickSidebarLink(page, '/guidance/intake', 'Front Desk');

    const row = page.locator('tr', { hasText: refCode }).first();
    assert.ok((await row.count()) > 0, `Referral ${refCode} not found in /guidance/intake`);
    await showChapterBanner(page, '2 / 4 · Guidance Admin', `Opening Employee Referral ${refCode}`);
    await moveAndClick(page, row.locator('a[href*="/guidance/intake/"]').first());
    await page.waitForFunction(() => /\/guidance\/intake\/\d+/.test(window.location.pathname), { timeout: 15000 });
    await settlePage(page, 800);

    const receiveBtn = page.locator('button:has-text("Mark Received")');
    assert.ok((await receiveBtn.count()) > 0, 'Mark Received button missing');
    await showChapterBanner(page, '2 / 4 · Guidance Admin', 'Step 1: Marking Referral Received');
    const [recvResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/receive')),
      moveAndClick(page, receiveBtn),
    ]);
    await assertMutationOk(recvResp, 'g2.receive');
    await page.waitForTimeout(1100);

    await showChapterBanner(page, '2 / 4 · Guidance Admin', 'Step 2: Enabling Call Slip & Clicking Accept & Process');
    const callSlipCheck = page.locator('input[name="auto_issue_call_slip"]');
    await callSlipCheck.scrollIntoViewIfNeeded();
    if (!(await callSlipCheck.isChecked())) {
      await moveAndClick(page, callSlipCheck);
    }
    await page.waitForTimeout(600);

    await selectVisibleOption(page, '#acceptCallPurpose', 'personal_counseling');

    const acceptBtn = page.locator('button:has-text("Accept & Process")');
    const [accResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/accept')),
      moveAndClick(page, acceptBtn),
    ]);
    const accJson = await assertMutationOk(accResp, 'g2.accept');
    console.log('Guidance accept response:', accJson.message);
    assert.match(String(accJson.message || ''), /Counseling Case #\d+/i, 'Expected auto-linked Counseling Case');
    assert.match(String(accJson.message || ''), /Call Slip/i, 'Expected auto-issued Call Slip');

    await page.waitForTimeout(1400);
    await showChapterBanner(page, '2 / 4 · Guidance Admin', accJson.message);
    await smoothScroll(page, 280, 1200);
    clips.push(await closeSegment(seg));
  }

  // Clip 3: Student checks bell -> scrolls Care Coordination -> clicks Call Slips tile/sidebar
  {
    const seg = await openSegment(browser, 'test.student', '/portal', 'g3_student_portal');
    const { page } = seg;
    await showChapterBanner(page, '3 / 4 · Student Portal', 'Checking Notification Bell & Care Coordination Updates');
    await peekBell(page);
    await smoothScroll(page, 340, 1300);
    await smoothScrollTop(page);

    await showChapterBanner(page, '3 / 4 · Student Portal', 'Opening Call Slips Notice via Portal Navigation');
    const dockCallSlips = page.locator('.portal-app-dock a[href*="/portal/call-slips"]').first();
    if (await dockCallSlips.count() > 0 && await dockCallSlips.isVisible()) {
      await moveAndClick(page, dockCallSlips);
      await settlePage(page, 900);
    } else {
      await clickSidebarLink(page, '/portal/call-slips');
    }
    assert.equal(await page.locator('button:has-text("Acknowledge")').count(), 0, 'Acknowledge button should not exist');
    await showChapterBanner(page, '3 / 4 · Student Portal', 'Read-Only Call Slip Schedule Notice (No Acknowledge Button)');
    await smoothScroll(page, 200, 1200);
    clips.push(await closeSegment(seg));
  }

  // Clip 4: Employee checks bell -> navigates via sidebar to Student Referral -> verifies Case Linked
  {
    const seg = await openSegment(browser, 'test.employee', '/portal', 'g4_employee_status');
    const { page } = seg;
    await showChapterBanner(page, '4 / 4 · Employee Portal', 'Checking Two-Way Notification Bell & Referral Status');
    await peekBell(page);
    await clickSidebarLink(page, '/portal/referrals/create');

    const refRow = page.locator('.rf-history-row', { hasText: refCode }).first();
    const rowText = (await refRow.textContent() || '').toLowerCase();
    assert.ok(rowText.includes('case linked'), `Expected 'case linked' for ${refCode}, got: ${rowText}`);
    await showChapterBanner(page, '4 / 4 · Employee Portal', `Verified: ${refCode} Updated to Case Linked`);
    await glideTo(page, refRow, { durationMs: 900 });
    await page.waitForTimeout(1200);
    clips.push(await closeSegment(seg));
  }

  const outMp4 = path.join(VIDEOS_DIR, 'Student-Referral-Guidance-E2E.mp4');
  concatSegments(clips, outMp4);
  console.log('Saved Guidance video:', outMp4, fs.statSync(outMp4).size, 'bytes');
}

async function recordClinicFlow(browser) {
  console.log('\n=== Recording Flow 2: Employee -> University Clinic Student Referral (Full Human Nav, 1440x810 1:1 DPI) ===');
  const clips = [];
  let refCode1 = null;
  let refCode2 = null;

  // Clip 1: Employee navigates via sidebar -> switches Target Department to Clinic -> submits referral
  {
    const seg = await openSegment(browser, 'test.employee', '/portal', 'c1_employee_submit');
    const { page } = seg;
    await showChapterBanner(page, '1 / 4 · Employee Portal', 'Navigating via Sidebar -> Student Referral (University Clinic)');
    await clickSidebarLink(page, '/portal/referrals/create');

    await showChapterBanner(page, '1 / 4 · Employee Portal', 'Switching Target Department to University Clinic');
    await selectVisibleOption(page, '#referralTargetDepartment', 'clinic');

    await moveAndFill(page, page.locator('#exactMisIdInput'), 'HUMUS-TEST-STUDENT');
    const [resResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/portal/referrals/resolve-student')),
      moveAndClick(page, page.locator('#resolveSubjectBtn')),
    ]);
    await assertMutationOk(resResp, 'c1.resolveStudent');
    await page.waitForSelector('input[name="subject_person_ids[]"]', { state: 'attached', timeout: 8000 });
    await page.waitForTimeout(600);

    await selectVisibleOption(page, '#clinicReasonCode', 'medical_followup');
    await moveAndFill(page, page.locator('#reasonsNarrative'), 'Student experienced dizziness and mild fever during laboratory session; referred to University Clinic.');
    await moveAndFill(page, page.locator('#priorActionsTaken'), 'Seated student in cool room and provided drinking water before escorting to Clinic.');

    const [storeResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/portal/referrals/store')),
      moveAndClick(page, page.locator('button[type="submit"][value="submit"]')),
    ]);
    const data = await assertMutationOk(storeResp, 'c1.store');
    const m = String(data.message || '').match(/REF-\d+-[A-F0-9]+/);
    assert.ok(m, 'Could not extract Clinic referral code: ' + JSON.stringify(data));
    refCode1 = m[0];
    console.log('Clinic referral #1 submitted:', refCode1);

    await page.waitForTimeout(1300);
    await smoothScrollTop(page);
    const refRow = page.locator('.rf-history-row', { hasText: refCode1 }).first();
    await showChapterBanner(page, '1 / 4 · Employee Portal', `Submitted ${refCode1} — Badged Clinic in My Submitted Referrals`);
    await glideTo(page, refRow, { durationMs: 900 });
    await page.waitForTimeout(1100);
    clips.push(await closeSegment(seg));
  }

  // Clip 2: Clinic Staff checks bell -> clicks sidebar Referrals -> Acknowledges -> Start/Link Visit -> Single-page Encounter -> sidebar Referrals -> Close -> Closed / History tab
  {
    const seg = await openSegment(browser, 'test.clinic.staff', '/clinic', 'c2_clinic_process');
    const { page } = seg;
    await showChapterBanner(page, '2 / 4 · Clinic Staff', 'Checking Incoming Referral Bell & Opening Referrals via Sidebar');
    await peekBell(page);
    await clickSidebarLink(page, '/clinic/referrals', 'Front Desk');

    const row = page.locator('tr', { hasText: refCode1 }).first();
    assert.ok((await row.count()) > 0, `Clinic referral ${refCode1} missing from Incoming`);
    await showChapterBanner(page, '2 / 4 · Clinic Staff', `Acknowledging Employee -> Clinic Referral ${refCode1}`);
    const [ackResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/acknowledge')),
      moveAndClick(page, row.locator('button:has-text("Acknowledge")')),
    ]);
    await assertMutationOk(ackResp, 'c2.acknowledge');
    await page.waitForTimeout(1300);

    const rowAck = page.locator('tr', { hasText: refCode1 }).first();
    await showChapterBanner(page, '2 / 4 · Clinic Staff', 'Opening Start or Link Clinic Visit Modal (Custom Dropdown)');
    await moveAndClick(page, rowAck.locator('a[href*="/handoff"]'));
    await page.waitForSelector('#appFormModal.show', { timeout: 6000 });
    await page.waitForTimeout(1000);

    const modeVal = await page.locator('#referralHandoffMode').inputValue();
    if (modeVal === 'link') {
      const toggle = page.locator('#appFormModal .bd-select-toggle').first();
      if (await toggle.count() > 0 && await toggle.isVisible()) {
        await moveAndClick(page, toggle, { durationMs: 800, afterMs: 550 });
        const firstOpt = page.locator('.bd-select-menu.show .dropdown-item:not(.disabled)').first();
        assert.ok((await firstOpt.count()) > 0, 'No linkable open clinic visit option found in handoff modal');
        await moveAndClick(page, firstOpt, { durationMs: 800, afterMs: 600 });
      } else {
        await page.locator('#referralHandoffTarget').selectOption({ index: 1 });
      }
    }

    const submitModal = page.locator('#appFormModal button[type="submit"]').first();
    const [handoffResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/handoff') && r.request().method() === 'POST'),
      moveAndClick(page, submitModal),
    ]);
    await assertMutationOk(handoffResp, 'c2.handoff');
    await settlePage(page, 1000);
    await showChapterBanner(page, '2 / 4 · Clinic Staff', 'Single-Page Clinic Encounter Opened & Linked Cleanly');
    await smoothScroll(page, 420, 1200);
    await smoothScrollTop(page);

    await showChapterBanner(page, '2 / 4 · Clinic Staff', 'Returning to Referrals via Sidebar to Close Referral');
    await clickSidebarLink(page, '/clinic/referrals', 'Front Desk');
    const rowClose = page.locator('tr', { hasText: refCode1 }).first();
    await moveAndClick(page, rowClose.locator('button:has-text("Close")'));
    const [closeResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/close')),
      confirmIfVisible(page),
    ]);
    await assertMutationOk(closeResp, 'c2.close');
    await page.waitForTimeout(1200);

    await showChapterBanner(page, '2 / 4 · Clinic Staff', 'Clicking Closed / History Tab to Verify Completed Record');
    const historyTab = page.locator('.rw-folder-tabs a[data-table-tab="history"]').first();
    await Promise.all([
      page.waitForResponse((r) => r.url().includes('tab=history') && r.status() === 200, { timeout: 15000 }).catch(() => {}),
      moveAndClick(page, historyTab, { durationMs: 850, afterMs: 600 }),
    ]);
    const histRow = page.locator('tr', { hasText: refCode1 }).first();
    await histRow.waitFor({ state: 'visible', timeout: 10000 });
    await glideTo(page, histRow, { durationMs: 850 });
    await page.waitForTimeout(1200);
    clips.push(await closeSegment(seg));
  }

  // Clip 3: Student checks notification bell & scrolls Care Coordination Updates
  {
    const seg = await openSegment(browser, 'test.student', '/portal', 'c3_student_portal');
    const { page } = seg;
    await showChapterBanner(page, '3 / 4 · Student Portal', 'Checking Notification Bell & Neutral Clinic Referral Status');
    await peekBell(page);
    await smoothScroll(page, 360, 1500);
    clips.push(await closeSegment(seg));
  }

  // Clip 4: Employee checks Clinic update bell -> sidebar Student Referral -> submits 2nd Clinic referral -> Withdraws
  {
    const seg = await openSegment(browser, 'test.employee', '/portal', 'c4_employee_update_and_withdraw');
    const { page } = seg;
    await showChapterBanner(page, '4 / 4 · Employee Portal', 'Checking Clinic Status Notification & Opening Student Referral');
    await peekBell(page);
    await clickSidebarLink(page, '/portal/referrals/create');

    const closedRow = page.locator('.rf-history-row', { hasText: refCode1 }).first();
    await glideTo(page, closedRow, { durationMs: 850 });
    await page.waitForTimeout(900);

    await showChapterBanner(page, '4 / 4 · Employee Portal', 'Submitting 2nd Clinic Referral to Demonstrate Withdraw');
    await selectVisibleOption(page, '#referralTargetDepartment', 'clinic');
    await moveAndFill(page, page.locator('#exactMisIdInput'), 'HUMUS-TEST-STUDENT');
    const [resResp2] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/portal/referrals/resolve-student')),
      moveAndClick(page, page.locator('#resolveSubjectBtn')),
    ]);
    await assertMutationOk(resResp2, 'c4.resolveStudent');
    await page.waitForSelector('input[name="subject_person_ids[]"]', { state: 'attached', timeout: 8000 });
    await selectVisibleOption(page, '#clinicReasonCode', 'medical_followup');
    await moveAndFill(page, page.locator('#reasonsNarrative'), 'Duplicate referral entered in error — testing employee withdrawal prior to Clinic acknowledgment.');
    const [resp2] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/portal/referrals/store')),
      moveAndClick(page, page.locator('button[type="submit"][value="submit"]')),
    ]);
    const d2 = await assertMutationOk(resp2, 'c4.store2');
    const m2 = String(d2.message || '').match(/REF-\d+-[A-F0-9]+/);
    assert.ok(m2, 'Could not extract Clinic referral #2 code');
    refCode2 = m2[0];
    await page.waitForTimeout(1200);

    await smoothScrollTop(page);
    const row2 = page.locator('.rf-history-row', { hasText: refCode2 }).first();
    await showChapterBanner(page, '4 / 4 · Employee Portal', `Withdrawing ${refCode2} Prior to Clinic Acknowledgment`);
    await moveAndClick(page, row2.locator('button:has-text("Withdraw")'));
    const [wdResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/withdraw')),
      confirmIfVisible(page),
    ]);
    await assertMutationOk(wdResp, 'c4.withdraw');
    await page.waitForTimeout(1300);

    const row2After = page.locator('.rf-history-row', { hasText: refCode2 }).first();
    const wdText = (await row2After.textContent() || '').toLowerCase();
    assert.ok(wdText.includes('withdrawn'), `Expected withdrawn status for ${refCode2}`);
    await showChapterBanner(page, '4 / 4 · Employee Portal', `Verified: ${refCode1} Closed & ${refCode2} Withdrawn`);
    await glideTo(page, row2After, { durationMs: 850 });
    await page.waitForTimeout(1200);
    clips.push(await closeSegment(seg));
  }

  const outMp4 = path.join(VIDEOS_DIR, 'Student-Referral-Clinic-E2E.mp4');
  concatSegments(clips, outMp4);
  console.log('Saved Clinic video:', outMp4, fs.statSync(outMp4).size, 'bytes');
}

(async () => {
  const onlyArg = process.argv.find((a) => a.startsWith('--only='));
  const only = onlyArg ? onlyArg.slice('--only='.length) : 'all';
  const browser = await chromium.launch({
    executablePath: findChromium(),
    headless: true,
    args: ['--force-device-scale-factor=1', '--high-dpi-support=1'],
  });
  try {
    if (only === 'all' || only === 'guidance') await recordGuidanceFlow(browser);
    if (only === 'all' || only === 'clinic') await recordClinicFlow(browser);
  } finally {
    await browser.close().catch(() => {});
    try {
      fs.rmSync(TMP_DIR, { recursive: true, force: true });
    } catch (_) {}
  }
})().catch((err) => {
  console.error('RECORDING FAILED:', err);
  process.exit(1);
});
