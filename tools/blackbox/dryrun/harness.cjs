'use strict';

const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { toTeammateId, toDefenseId } = require('./teammate_map.cjs');

const ROOT = path.resolve(__dirname, '../../..');
const { chromium } = require(path.join(ROOT, 'writable/widget-test-tools/node_modules/playwright'));

const BASE_URL = (process.env.SYNAPSE_LIVE_BASE_URL || 'http://localhost:8080').replace(/\/+$/, '');
const FFMPEG = fs.existsSync('C:/ffmpeg/bin/ffmpeg.exe') ? 'C:/ffmpeg/bin/ffmpeg.exe' : 'ffmpeg';
const PHP_BIN = process.env.PHP_BIN
  || (fs.existsSync('C:/Users/udtoh_lmtzs7k/php83/php.exe') ? 'C:/Users/udtoh_lmtzs7k/php83/php.exe' : 'php');

const DEFAULT_EVIDENCE_DIR = path.join(ROOT, 'papers/blackbox/evidence/dryrun-2026-12-17');
const EVIDENCE_ROOT = process.env.DRYRUN_EVIDENCE_DIR
  ? path.resolve(ROOT, process.env.DRYRUN_EVIDENCE_DIR)
  : DEFAULT_EVIDENCE_DIR;
const VIDEOS_DIR = path.join(EVIDENCE_ROOT, 'videos');
const SCREENSHOTS_DIR = path.join(EVIDENCE_ROOT, 'screenshots');
const TMP_WEBM_DIR = path.join(EVIDENCE_ROOT, 'tmp-webm');

for (const dir of [EVIDENCE_ROOT, VIDEOS_DIR, SCREENSHOTS_DIR, TMP_WEBM_DIR]) {
  fs.mkdirSync(dir, { recursive: true });
}

const HUMAN_PACE = process.env.DRYRUN_FAST !== '1';

/**
 * Injected into every recorded page before any app script runs.
 * Renders a crisp OS-style SVG pointer cursor with subtle click-press scale and ripple ring,
 * tracking real mousemove/mousedown/mouseup events across page navigations.
 */
const CURSOR_INIT_SCRIPT = () => {
  if (window.__bbCursorInstalled) return;
  window.__bbCursorInstalled = true;

  const STORAGE_KEY = '__bb_cursor_xy_v1';
  let pos = { x: 240, y: 190 };
  try {
    const saved = window.sessionStorage.getItem(STORAGE_KEY);
    if (saved) {
      const parsed = JSON.parse(saved);
      if (typeof parsed.x === 'number' && typeof parsed.y === 'number') {
        pos = parsed;
      }
    }
  } catch (_) {}

  let layer = null;
  let pointer = null;
  let ring = null;

  function ensureMounted() {
    const host = document.documentElement;
    if (!host) return false;
    if (layer && layer.isConnected) return true;

    layer = document.createElement('div');
    layer.id = '__bb_cursor_layer';
    layer.setAttribute('aria-hidden', 'true');
    layer.style.cssText = [
      'position:fixed',
      'inset:0',
      'z-index:2147483647',
      'pointer-events:none',
      'overflow:hidden',
      'contain:layout style',
    ].join(';');

    ring = document.createElement('div');
    ring.style.cssText = [
      'position:fixed',
      'left:0',
      'top:0',
      'width:30px',
      'height:30px',
      'margin-left:-15px',
      'margin-top:-15px',
      'border-radius:50%',
      'border:2.5px solid rgba(128, 0, 0, 0.72)',
      'background:rgba(128, 0, 0, 0.14)',
      'opacity:0',
      'transform:translate3d(-100px,-100px,0) scale(0.35)',
      'pointer-events:none',
      'will-change:transform,opacity',
    ].join(';');

    pointer = document.createElement('div');
    pointer.style.cssText = [
      'position:fixed',
      'left:0',
      'top:0',
      'width:24px',
      'height:24px',
      'pointer-events:none',
      'transform-origin:1px 1px',
      'filter:drop-shadow(0 1.5px 2.5px rgba(0,0,0,0.42))',
      'transition:transform 65ms ease-out',
      'will-change:transform',
    ].join(';');
    pointer.innerHTML =
      '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24">' +
      '<path d="M2 1.5 L2 19.2 L6.8 14.8 L10.2 21.8 L13.1 20.4 L9.7 13.5 L16.2 13.5 Z" ' +
      'fill="#ffffff" stroke="#111111" stroke-width="1.5" stroke-linejoin="round"/>' +
      '</svg>';

    layer.appendChild(ring);
    layer.appendChild(pointer);
    host.appendChild(layer);
    renderPosition(pos.x, pos.y, false);
    return true;
  }

  let pressed = false;
  function renderPosition(x, y, isDown) {
    pos = { x, y };
    try {
      window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(pos));
    } catch (_) {}
    if (!ensureMounted()) return;
    const scale = isDown ? 0.86 : 1;
    pointer.style.transform = `translate3d(${x}px, ${y}px, 0) scale(${scale})`;
  }

  function pulseClick(x, y) {
    if (!ensureMounted()) return;
    ring.style.transition = 'none';
    ring.style.opacity = '0.85';
    ring.style.transform = `translate3d(${x}px, ${y}px, 0) scale(0.35)`;
    void ring.offsetWidth;
    ring.style.transition = 'transform 340ms cubic-bezier(0.22, 1, 0.36, 1), opacity 340ms ease-out';
    ring.style.opacity = '0';
    ring.style.transform = `translate3d(${x}px, ${y}px, 0) scale(1.45)`;
  }

  window.__bbSetCursor = (x, y) => renderPosition(x, y, pressed);

  window.addEventListener('mousemove', (e) => {
    renderPosition(e.clientX, e.clientY, pressed);
  }, true);

  window.addEventListener('mousedown', (e) => {
    pressed = true;
    renderPosition(e.clientX, e.clientY, true);
    pulseClick(e.clientX, e.clientY);
  }, true);

  window.addEventListener('mouseup', (e) => {
    pressed = false;
    renderPosition(e.clientX, e.clientY, false);
  }, true);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => ensureMounted(), { once: true });
  } else {
    ensureMounted();
  }
  window.addEventListener('load', () => ensureMounted());
};

function findChromiumExecutable() {
  if (process.env.PLAYWRIGHT_CHROME_PATH && fs.existsSync(process.env.PLAYWRIGHT_CHROME_PATH)) {
    return process.env.PLAYWRIGHT_CHROME_PATH;
  }
  const bundled = chromium.executablePath();
  if (bundled && fs.existsSync(bundled)) {
    return bundled;
  }
  const dir = path.join(os.homedir(), 'AppData/Local/ms-playwright');
  if (fs.existsSync(dir)) {
    const found = fs.readdirSync(dir)
      .filter((n) => /^chromium-\d+$/.test(n))
      .sort((a, b) => Number(b.split('-')[1]) - Number(a.split('-')[1]))
      .map((n) => path.join(dir, n, 'chrome-win64/chrome.exe'))
      .find((p) => fs.existsSync(p));
    if (found) return found;
  }
  const systemFallbacks = [
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
  ];
  const sys = systemFallbacks.find((p) => fs.existsSync(p));
  if (sys) return sys;
  throw new Error('Playwright Chromium/Chrome executable not found.');
}

async function launchBrowser() {
  return chromium.launch({
    executablePath: findChromiumExecutable(),
    headless: true,
  });
}

function loadDefenseCatalog() {
  return JSON.parse(
    fs.readFileSync(path.join(ROOT, 'papers/blackbox/defense-sheet.json'), 'utf8')
  );
}

function clamp(v, lo, hi) {
  return Math.max(lo, Math.min(hi, v));
}

function jitter(base, spread = 0.14) {
  const factor = 1 + (Math.random() * 2 - 1) * spread;
  return Math.max(12, Math.round(base * factor));
}

async function safeWait(page, ms) {
  if (!ms || ms <= 0) return;
  try {
    if (!page.isClosed()) {
      await page.waitForTimeout(ms);
    }
  } catch (_) {}
}

/**
 * Move the mouse smoothly along a natural slightly-curved cubic Bezier arc to (tx, ty).
 * Dispatches real page.mouse.move events so CSS :hover states and our visible cursor overlay track together.
 */
async function humanMoveTo(page, tx, ty) {
  if (!HUMAN_PACE || !page._bbHumanized || page.isClosed()) return;
  page._bbMoved = true;
  const start = page._bbCursor || { x: 240, y: 190 };
  const sx = start.x;
  const sy = start.y;
  const dx = tx - sx;
  const dy = ty - sy;
  const dist = Math.hypot(dx, dy);

  if (dist < 4) {
    await page.mouse.move(tx, ty).catch(() => {});
    page._bbCursor = { x: tx, y: ty };
    return;
  }

  // Gentle natural wrist arc perpendicular to travel vector
  const nx = -dy / dist;
  const ny = dx / dist;
  const arcSign = ((Math.round(tx + ty) % 2) === 0 ? 1 : -1);
  const arcMag = clamp(dist * 0.11, 10, 48) * arcSign;

  const c1x = sx + dx * 0.32 + nx * arcMag;
  const c1y = sy + dy * 0.32 + ny * arcMag;
  const c2x = sx + dx * 0.72 + nx * arcMag * 0.55;
  const c2y = sy + dy * 0.72 + ny * arcMag * 0.55;

  const steps = clamp(Math.round(dist / 24), 14, 32);
  const totalMs = jitter(clamp(300 + dist * 0.52, 360, 820), 0.1);
  const stepMs = Math.max(12, Math.round(totalMs / steps));

  for (let i = 1; i <= steps; i++) {
    const rawT = i / steps;
    // Ease-in-out cubic: slow lift-off, smooth glide, steady precision settle
    const t = rawT < 0.5
      ? 4 * rawT * rawT * rawT
      : 1 - Math.pow(-2 * rawT + 2, 3) / 2;
    const u = 1 - t;
    const x = u * u * u * sx + 3 * u * u * t * c1x + 3 * u * t * t * c2x + t * t * t * tx;
    const y = u * u * u * sy + 3 * u * u * t * c1y + 3 * u * t * t * c2y + t * t * t * ty;
    await page.mouse.move(x, y).catch(() => {});
    await safeWait(page, stepMs);
  }
  page._bbCursor = { x: tx, y: ty };
}

/**
 * Sync the visual cursor overlay on the current document after a navigation so it never disappears.
 */
async function syncVisibleCursor(page) {
  if (!HUMAN_PACE || !page._bbHumanized || page.isClosed()) return;
  const pos = page._bbCursor || { x: 240, y: 190 };
  await page.evaluate(({ x, y }) => {
    if (typeof window.__bbSetCursor === 'function') {
      window.__bbSetCursor(x, y);
    }
  }, pos).catch(() => {});
}

/**
 * Smoothly scroll a page down and optionally back up like a human reviewing content.
 */
async function humanScroll(page, { steps = 3, stepPx = 280, pauseMs = 550, returnToTop = false } = {}) {
  if (!HUMAN_PACE || !page._bbHumanized || page.isClosed()) return;
  page._bbMoved = true;
  for (let i = 0; i < steps; i++) {
    const atBottom = await page.evaluate((dy) => {
      const before = window.scrollY;
      window.scrollBy({ top: dy, behavior: 'smooth' });
      return window.innerHeight + before >= document.documentElement.scrollHeight - 10;
    }, stepPx).catch(() => true);
    await safeWait(page, jitter(pauseMs, 0.12));
    if (atBottom) break;
  }
  if (returnToTop) {
    await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'smooth' })).catch(() => {});
    await safeWait(page, 600);
  }
}

let locatorPatched = false;
function installHumanLocatorPatch(samplePage) {
  if (locatorPatched || !HUMAN_PACE) return;
  const sampleLoc = samplePage.locator('body');
  const proto = Object.getPrototypeOf(sampleLoc);
  if (!proto || proto.__bbPatched) {
    locatorPatched = true;
    return;
  }

  const origClick = proto.click;
  const origFill = proto.fill;
  const origSelectOption = proto.selectOption;
  const origCheck = proto.check;
  const origUncheck = proto.uncheck;

  async function glideToLocator(locator) {
    const page = locator.page();
    await locator.scrollIntoViewIfNeeded({ timeout: 4000 }).catch(() => {});
    await safeWait(page, 140);
    const box = await locator.boundingBox().catch(() => null);
    if (!box || box.width <= 0 || box.height <= 0) {
      return null;
    }
    const ox = clamp(box.width * 0.08, -3, 3) * (Math.random() * 2 - 1);
    const oy = clamp(box.height * 0.08, -2, 2) * (Math.random() * 2 - 1);
    const tx = clamp(box.x + box.width / 2 + ox, 4, 1274);
    const ty = clamp(box.y + box.height / 2 + oy, 4, 714);
    await humanMoveTo(page, tx, ty);
    return { tx, ty };
  }

  proto.click = async function humanClick(options) {
    const page = this.page();
    if (!page || !page._bbHumanized || (options && options._raw)) {
      return origClick.call(this, options);
    }
    const target = await glideToLocator(this);
    if (target) {
      await safeWait(page, jitter(220, 0.15));
    }
    const result = await origClick.call(this, options);
    await safeWait(page, jitter(420, 0.12));
    return result;
  };

  proto.fill = async function humanFill(value, options) {
    const page = this.page();
    if (!page || !page._bbHumanized || (options && options._raw)) {
      return origFill.call(this, value, options);
    }
    const str = String(value ?? '');
    const meta = await this.evaluate((el) => ({
      tag: (el.tagName || '').toLowerCase(),
      type: (el.type || '').toLowerCase(),
    })).catch(() => null);

    const typableTypes = new Set(['', 'text', 'email', 'password', 'search', 'tel', 'url']);
    const isTypable = meta && (meta.tag === 'textarea' || (meta.tag === 'input' && typableTypes.has(meta.type)));

    await glideToLocator(this);
    await safeWait(page, jitter(170, 0.15));

    if (isTypable && str.length > 0 && str.length <= 240) {
      await origClick.call(this, { timeout: 5000 }).catch(() => {});
      await origFill.call(this, '', options);
      const delay = str.length <= 24 ? 62 : (str.length <= 65 ? 38 : 22);
      await this.pressSequentially(str, { delay });
      const actual = await this.inputValue().catch(() => null);
      if (actual !== str) {
        await origFill.call(this, str, options);
      }
      await safeWait(page, jitter(280, 0.12));
      return;
    }

    // Date, time, number, or empty clear: focus visibly then fill natively so value parsing never breaks.
    await origClick.call(this, { timeout: 3000 }).catch(() => {});
    await safeWait(page, 180);
    const res = await origFill.call(this, str, options);
    await safeWait(page, jitter(280, 0.12));
    return res;
  };

  proto.selectOption = async function humanSelectOption(values, options) {
    const page = this.page();
    if (!page || !page._bbHumanized) {
      return origSelectOption.call(this, values, options);
    }
    await glideToLocator(this);
    await safeWait(page, jitter(220, 0.12));
    const res = await origSelectOption.call(this, values, options);
    await safeWait(page, jitter(340, 0.12));
    return res;
  };

  proto.check = async function humanCheck(options) {
    const page = this.page();
    if (!page || !page._bbHumanized) {
      return origCheck.call(this, options);
    }
    await glideToLocator(this);
    await safeWait(page, jitter(200, 0.12));
    const res = await origCheck.call(this, options);
    await safeWait(page, jitter(300, 0.12));
    return res;
  };

  proto.uncheck = async function humanUncheck(options) {
    const page = this.page();
    if (!page || !page._bbHumanized) {
      return origUncheck.call(this, options);
    }
    await glideToLocator(this);
    await safeWait(page, jitter(200, 0.12));
    const res = await origUncheck.call(this, options);
    await safeWait(page, jitter(300, 0.12));
    return res;
  };

  proto.__bbPatched = true;
  locatorPatched = true;
}

async function pause(page, ms = 900) {
  const effective = HUMAN_PACE && page?._bbHumanized
    ? Math.max(ms, Math.round(ms * 1.9), 750)
    : ms;
  await safeWait(page, jitter(effective, 0.1));
}

async function loginAs(page, username, password = 'password123', baseUrl = BASE_URL) {
  const res = await page.goto(`${baseUrl}/auth/login`, { waitUntil: 'domcontentloaded' });
  assert.equal(res.status(), 200, `Login page HTTP ${res.status()} for ${username}`);
  await syncVisibleCursor(page);
  if (HUMAN_PACE && page._bbHumanized) {
    await safeWait(page, 800);
  }
  await page.locator('#identifier').fill(username);
  await page.locator('#password').fill(password);
  const privacyBox = page.locator('#privacyPolicyAccepted');
  if (await privacyBox.count() > 0 && !(await privacyBox.isChecked())) {
    await privacyBox.check();
  }
  await pause(page, 350);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.includes('/auth/login'), { timeout: 20000 }),
    page.getByRole('button', { name: 'Sign in', exact: true }).click(),
  ]);
  await page.waitForLoadState('domcontentloaded').catch(() => {});
  await syncVisibleCursor(page);
  await pause(page, 650);
  assert.ok(!page.url().includes('/auth/login'), `Login stayed on /auth/login for ${username} (at ${page.url()})`);
}

async function confirmModalIfVisible(page) {
  const modal = page.locator('#synapseConfirmModal');
  const visible = await modal.waitFor({ state: 'visible', timeout: 1600 }).then(() => true).catch(() => false);
  if (visible) {
    const reasonBox = modal.locator('textarea, input[type="text"]').first();
    if (await reasonBox.count() > 0 && await reasonBox.isVisible()) {
      await reasonBox.fill('Schedule conflict during dry run');
    }
    await pause(page, 400);
    await modal.locator('[data-confirm-accept]').click();
  }
}

async function submitAndExpect(page, triggerLocator, urlSubstr) {
  const [res] = await Promise.all([
    page.waitForResponse(
      (r) => r.request().method() === 'POST' && r.url().includes(urlSubstr),
      { timeout: 25000 }
    ),
    (async () => {
      await triggerLocator.click();
      await confirmModalIfVisible(page);
    })(),
  ]);
  const ct = (res.headers()['content-type'] || '').toLowerCase();
  const text = await res.text().catch(() => '');
  assert.ok(res.status() < 400, `POST ${urlSubstr} returned HTTP ${res.status()}: ${text.slice(0, 250)}`);
  if (ct.includes('application/json') && text.trim()) {
    const data = JSON.parse(text);
    if (Object.prototype.hasOwnProperty.call(data, 'success')) {
      assert.equal(data.success, true, `POST ${urlSubstr} JSON failed: ${text.slice(0, 250)}`);
    }
  }
  await page.waitForLoadState('load', { timeout: 15000 }).catch(() => {});
  await syncVisibleCursor(page);
  await pause(page, 650);
  const toastWarning = await page.locator('body').innerText().catch(() => '');
  assert.ok(
    !/Saved, but the page could not be refreshed/i.test(toastWarning),
    `Post-save refresh warning toast appeared after POST ${urlSubstr}`
  );
  return { res, text };
}

async function assertCleanPage(page, urlPath, expectedText = null, baseUrl = BASE_URL) {
  const target = urlPath.startsWith('http') ? urlPath : `${baseUrl}${urlPath}`;
  const res = await page.goto(target, { waitUntil: 'load', timeout: 25000 });
  assert.equal(res.status(), 200, `Expected HTTP 200 on ${target}, got ${res.status()}`);
  await syncVisibleCursor(page);
  if (expectedText) {
    const body = await page.locator('body').innerText();
    assert.ok(
      body.toLowerCase().includes(expectedText.toLowerCase()),
      `Expected text '${expectedText}' on ${target}`
    );
  }
  await pause(page, 650);
  return res;
}

function transcodeWebmToMp4(webmPath, mp4Path) {
  execFileSync(
    FFMPEG,
    [
      '-y',
      '-i', webmPath,
      '-c:v', 'libx264',
      '-preset', 'veryfast',
      '-crf', '22',
      '-pix_fmt', 'yuv420p',
      '-movflags', '+faststart',
      mp4Path,
    ],
    { stdio: 'pipe' }
  );
  const stat = fs.statSync(mp4Path);
  if (stat.size < 1024) {
    throw new Error(`Transcoded MP4 too small (${stat.size} bytes): ${mp4Path}`);
  }
  fs.unlinkSync(webmPath);
}

const sessionCache = new Map();

const SESSION_TTL_MS = 90 * 1000;

async function getStorageState(browser, username, password = 'password123', baseUrl = BASE_URL) {
  const key = `${baseUrl}::${username}`;
  const cached = sessionCache.get(key);
  if (cached && (Date.now() - cached.cachedAt) < SESSION_TTL_MS) {
    return cached.state;
  }
  // Pre-auth cache runs silently without human pacing so cached sessions stay fast.
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 720 } });
  const page = await ctx.newPage();
  page._bbHumanized = false;
  try {
    await loginAs(page, username, password, baseUrl);
    const state = await ctx.storageState();
    sessionCache.set(key, { state, cachedAt: Date.now() });
    return state;
  } finally {
    await ctx.close();
  }
}

function isIncludedByFilter(defenseId) {
  const onlyRaw = (process.env.DRYRUN_ONLY_IDS || '').trim();
  if (!onlyRaw) return true;
  const onlySet = new Set(onlyRaw.split(',').map((s) => s.trim()).filter(Boolean));
  const teammateId = toTeammateId(defenseId);
  return onlySet.has(defenseId) || onlySet.has(teammateId);
}

/**
 * Execute one black-box case inside a fresh isolated BrowserContext with 1280x720 MP4 recording,
 * visible OS-style animated cursor, Bezier glides, and human typing/reading cadence.
 */
async function runCase(browser, trackName, meta, fn, { allowHttpError = false, authUser = null, baseUrl = BASE_URL } = {}) {
  if (!isIncludedByFilter(meta.id)) {
    return null;
  }

  const displayId = toTeammateId(meta.id);
  const start = Date.now();
  const contextOptions = {
    viewport: { width: 1280, height: 720 },
    recordVideo: { dir: TMP_WEBM_DIR, size: { width: 1280, height: 720 } },
  };
  let preLoginError = null;
  if (authUser) {
    try {
      contextOptions.storageState = await getStorageState(browser, authUser, 'password123', baseUrl);
    } catch (err) {
      preLoginError = err;
    }
  }
  const context = await browser.newContext(contextOptions);
  if (HUMAN_PACE) {
    await context.addInitScript(CURSOR_INIT_SCRIPT);
  }
  const page = await context.newPage();
  page._bbHumanized = HUMAN_PACE;
  page._bbCursor = { x: 240, y: 190 };
  page._bbMoved = false;
  installHumanLocatorPatch(page);

  // Re-sync visible cursor overlay automatically on every full navigation inside the case.
  page.on('load', () => {
    void syncVisibleCursor(page);
  });

  const videoObj = page.video();

  const consoleErrors = [];
  const pageErrors = [];
  const http5xx = [];

  page.on('console', (msg) => {
    if (msg.type() === 'error') {
      const txt = msg.text();
      if (allowHttpError && /Failed to load resource: the server responded with a status of (401|403|404|422|429)/.test(txt)) {
        return;
      }
      consoleErrors.push(txt);
    }
  });
  page.on('pageerror', (err) => {
    pageErrors.push(`[${page.url()}] ${err?.message || String(err)}`);
  });
  page.on('response', (res) => {
    if (res.status() >= 500) {
      http5xx.push(`${res.status()} ${res.url()}`);
    }
  });

  let status = 'PASS';
  let observed = '';
  let errorMsg = '';
  let screenshotRel = null;

  try {
    if (preLoginError) {
      throw preLoginError;
    }
    observed = (await fn(page)) || 'Verified cleanly in browser.';
    if (http5xx.length > 0) {
      throw new Error(`HTTP 5xx observed: ${http5xx.join('; ')}`);
    }
    if (pageErrors.length > 0) {
      throw new Error(`Uncaught JS pageerror: ${pageErrors.join('; ')}`);
    }
    if (!allowHttpError && consoleErrors.length > 0) {
      throw new Error(`Browser console errors: ${consoleErrors.join('; ')}`);
    }
    // For read-only/inspection cases that didn't click or scroll, perform a gentle natural review
    // glide & scroll so every evidence video has visible cursor motion and believable human pacing.
    if (HUMAN_PACE && !page.isClosed() && (!page._bbMoved || (Date.now() - start) < 6000)) {
      await humanMoveTo(page, 620, 290);
      await safeWait(page, 450);
      await humanScroll(page, { steps: 2, stepPx: 260, pauseMs: 650, returnToTop: false });
      await humanMoveTo(page, 480, 410);
      await safeWait(page, 400);
    }
  } catch (err) {
    status = 'FAIL';
    errorMsg = err?.stack ? err.message : String(err);
    const shotPath = path.join(SCREENSHOTS_DIR, `${displayId}-fail.png`);
    await page.screenshot({ path: shotPath, fullPage: true }).catch(() => {});
    if (fs.existsSync(shotPath)) {
      screenshotRel = path.relative(ROOT, shotPath).replace(/\\/g, '/');
    }
  } finally {
    // Hold cleanly on the final verified state so viewers can read the outcome.
    await safeWait(page, HUMAN_PACE ? 1800 : 300);
    await page.close().catch(() => {});
    await context.close().catch(() => {});
  }

  let videoRel = null;
  if (videoObj) {
    const rawWebm = await videoObj.path().catch(() => null);
    if (rawWebm && fs.existsSync(rawWebm)) {
      const mp4Path = path.join(VIDEOS_DIR, `${displayId}.mp4`);
      transcodeWebmToMp4(rawWebm, mp4Path);
      videoRel = path.relative(ROOT, mp4Path).replace(/\\/g, '/');
    }
  }

  const record = {
    id: displayId,
    defense_id: meta.id,
    track: trackName,
    role: meta.role,
    module: meta.module,
    use_cases: meta.use_cases,
    scenario: meta.scenario,
    status,
    duration_ms: Date.now() - start,
    observed,
    error: errorMsg,
    console_errors: consoleErrors,
    page_errors: pageErrors,
    http_5xx: http5xx,
    video: videoRel,
    screenshot: screenshotRel,
  };
  const tag = status === 'PASS' ? 'PASS' : 'FAIL';
  console.log(`[${trackName}] ${displayId} (${meta.id} / ${meta.role}) -> ${tag} (${record.duration_ms}ms)${errorMsg ? ' :: ' + errorMsg.slice(0, 140) : ''}`);
  return record;
}

module.exports = {
  ROOT,
  BASE_URL,
  PHP_BIN,
  EVIDENCE_ROOT,
  launchBrowser,
  loadDefenseCatalog,
  runCase,
  loginAs,
  confirmModalIfVisible,
  submitAndExpect,
  assertCleanPage,
  pause,
  humanMoveTo,
  humanScroll,
  syncVisibleCursor,
  isIncludedByFilter,
  toTeammateId,
  toDefenseId,
};
