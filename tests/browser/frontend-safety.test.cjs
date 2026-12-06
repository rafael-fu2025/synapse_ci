'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const mainSource = fs.readFileSync(path.join(root, 'public/assets/js/core/main.js'), 'utf8');
const adminDashSource = fs.readFileSync(path.join(root, 'public/assets/js/admin-dashboard.js'), 'utf8');

function createMainHarness({ throwOnStorage = false } = {}) {
  const tooltipConfigs = [];
  const docListeners = new Map();

  function fakeElement(attrs = {}) {
    const classes = new Set();
    const elListeners = new Map();
    return {
      attributes: Object.assign({}, attrs),
      dataset: {},
      style: { setProperty() {}, removeProperty() {} },
      classList: {
        add(c) { classes.add(c); },
        remove(c) { classes.delete(c); },
        contains(c) { return classes.has(c); },
        toggle(c) { if (classes.has(c)) { classes.delete(c); return false; } classes.add(c); return true; },
      },
      matches(sel) { return sel === '[data-bs-toggle="tooltip"]'; },
      closest() { return null; },
      hasAttribute(k) { return k in this.attributes; },
      getAttribute(k) { return k in this.attributes ? this.attributes[k] : null; },
      setAttribute(k, v) { this.attributes[k] = String(v); },
      removeAttribute(k) { delete this.attributes[k]; },
      querySelector() { return null; },
      querySelectorAll() { return []; },
      addEventListener(type, fn) {
        if (!elListeners.has(type)) elListeners.set(type, []);
        elListeners.get(type).push(fn);
      },
    };
  }

  const themeRoot = fakeElement({ 'data-theme': 'light' });
  const body = fakeElement();
  const tooltipEl = fakeElement({ 'data-bs-toggle': 'tooltip', title: 'Help' });

  const document = {
    documentElement: themeRoot,
    body,
    readyState: 'complete',
    querySelector(sel) {
      if (sel === '.sidebar') return null;
      return null;
    },
    querySelectorAll(sel) {
      if (sel.includes('[data-bs-toggle="tooltip"]')) return [tooltipEl];
      return [];
    },
    addEventListener(type, fn) {
      if (!docListeners.has(type)) docListeners.set(type, []);
      docListeners.get(type).push(fn);
    },
    dispatchEvent() {},
  };

  class FakeTooltip {
    constructor(el, config) {
      this.el = el;
      this.config = config;
      tooltipConfigs.push(config);
    }
    hide() {}
    disable() {}
    enable() {}
    setContent() {}
    static getInstance() { return null; }
  }

  class FakeMutationObserver {
    observe() {}
    disconnect() {}
  }

  const localStorage = {
    getItem() {
      if (throwOnStorage) throw new Error('SecurityError: storage disabled');
      return null;
    },
    setItem() {
      if (throwOnStorage) throw new Error('SecurityError: storage disabled');
    },
  };

  const windowObj = {
    document,
    localStorage,
    bootstrap: { Tooltip: FakeTooltip },
    matchMedia() {
      return { matches: false, addEventListener() {} };
    },
    addEventListener() {},
    requestAnimationFrame(cb) { return setTimeout(() => cb(0), 0); },
  };
  windowObj.window = windowObj;

  const context = vm.createContext({
    window: windowObj,
    document,
    localStorage,
    bootstrap: windowObj.bootstrap,
    MutationObserver: FakeMutationObserver,
    matchMedia: windowObj.matchMedia,
    setTimeout,
    clearTimeout,
    URL,
  });

  vm.runInContext(mainSource, context, { filename: 'public/assets/js/core/main.js' });
  return { window: windowObj, tooltipConfigs };
}

test('core/main.js boots when localStorage throws, exposes SynapseEscapeHtml (with single quotes), and sets hover focus tooltips', () => {
  const { window: win, tooltipConfigs } = createMainHarness({ throwOnStorage: true });

  assert.equal(typeof win.SynapseEscapeHtml, 'function', 'main.js must publish window.SynapseEscapeHtml');
  assert.equal(
    win.SynapseEscapeHtml(`A & B <tag> "dq" 'sq'`),
    'A &amp; B &lt;tag&gt; &quot;dq&quot; &#39;sq&#39;'
  );
  assert.equal(win.SynapseEscapeHtml(null), '');
  assert.equal(win.SynapseEscapeHtml(42), '42');

  assert.ok(tooltipConfigs.length >= 1, 'Expected at least one Bootstrap tooltip to initialize');
  for (const cfg of tooltipConfigs) {
    assert.equal(cfg.trigger, 'hover focus', 'Tooltips must activate on focus for keyboard accessibility');
  }
});

test('admin-dashboard.js disconnects MutationObserver/theme listener after detach, preserves history.state, and escapes single quotes', () => {
  const docListeners = new Map();
  let moDisconnects = 0;
  let roDisconnects = 0;
  const replacedStates = [];
  const existingHistoryState = { pageKey: 'admin-dashboard-v1' };

  function makeEl(tag = 'div') {
    const attrs = {};
    const listeners = new Map();
    return {
      tagName: tag,
      dataset: {},
      attributes: attrs,
      style: {},
      isConnected: true,
      clientWidth: 400,
      innerHTML: '',
      children: [],
      classList: { add() {}, remove() {}, toggle() {} },
      hasAttribute(k) { return k in attrs; },
      getAttribute(k) { return k in attrs ? attrs[k] : null; },
      setAttribute(k, v) { attrs[k] = String(v); },
      removeAttribute(k) { delete attrs[k]; },
      closest() { return null; },
      querySelector() { return null; },
      querySelectorAll() { return []; },
      appendChild(c) { this.children.push(c); return c; },
      addEventListener(type, fn) {
        if (!listeners.has(type)) listeners.set(type, []);
        listeners.get(type).push(fn);
      },
      dispatch(type, ev = {}) {
        for (const fn of listeners.get(type) || []) fn(ev);
      },
    };
  }

  const opsStage = makeEl('div');
  const waffleGrid = makeEl('div');
  const rangeBtn = makeEl('button');
  rangeBtn.setAttribute('data-ops-range', '30d');
  const cfgScript = makeEl('script');
  cfgScript.textContent = JSON.stringify({
    rangeKey: '7d',
    opsWindows: {
      '7d': { days: ["O'Neil"], clinic: [1], guidance: [0], bmg: [0], priorTotal: 0 },
      '30d': { days: ["O'Neil"], clinic: [2], guidance: [1], bmg: [0], priorTotal: 1 },
    },
    directoryShare: [],
    privilegedRoles: [],
  });

  const documentElement = makeEl('html');
  documentElement.setAttribute('data-theme', 'light');

  const document = {
    documentElement,
    readyState: 'complete',
    getElementById(id) {
      if (id === 'adminOpsViz') return opsStage;
      if (id === 'adminPopulationWaffle') return waffleGrid;
      if (id === 'adminDashboardConfig') return cfgScript;
      return null;
    },
    querySelector() { return null; },
    querySelectorAll(sel) {
      if (sel === '[data-ops-range]') return [rangeBtn];
      return [];
    },
    addEventListener(type, fn) {
      if (!docListeners.has(type)) docListeners.set(type, new Set());
      docListeners.get(type).add(fn);
    },
    removeEventListener(type, fn) {
      if (docListeners.has(type)) docListeners.get(type).delete(fn);
    },
  };

  class FakeMutationObserver {
    constructor(cb) { this.cb = cb; }
    observe() {}
    disconnect() { moDisconnects++; }
  }
  class FakeResizeObserver {
    constructor(cb) { this.cb = cb; }
    observe() {}
    disconnect() { roDisconnects++; }
  }

  const windowObj = {
    document,
    location: { href: 'https://synapse.test/dashboard?range=7d' },
    history: {
      state: existingHistoryState,
      replaceState(state, title, url) {
        replacedStates.push({ state, title, url });
      },
    },
    SynapseEscapeHtml(value) {
      return String(value == null ? '' : value)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    },
  };
  windowObj.window = windowObj;

  const context = vm.createContext({
    window: windowObj,
    document,
    MutationObserver: FakeMutationObserver,
    ResizeObserver: FakeResizeObserver,
    URL,
    getComputedStyle() { return { getPropertyValue() { return '#123456'; } }; },
  });

  vm.runInContext(adminDashSource, context, { filename: 'public/assets/js/admin-dashboard.js' });

  assert.equal(docListeners.get('synapse:theme-change')?.size, 1, 'Expected 1 theme listener after init');
  assert.match(opsStage.innerHTML, /O&#39;Neil/, 'Single quote must be escaped in rendered SVG/HTML');

  rangeBtn.dispatch('click');
  assert.equal(replacedStates.length, 1);
  assert.equal(replacedStates[0].state, existingHistoryState, 'replaceState must preserve window.history.state');
  assert.equal(replacedStates[0].url, '/dashboard?range=30d');

  // Simulate SPA navigation detaching opsStage, then firing synapse:theme-change.
  opsStage.isConnected = false;
  for (const fn of Array.from(docListeners.get('synapse:theme-change') || [])) {
    fn();
  }
  assert.equal(docListeners.get('synapse:theme-change')?.size, 0, 'Detached theme listener must unsubscribe itself');
  assert.equal(moDisconnects, 1, 'Detached MutationObserver must disconnect itself');
});

test('shared unit dashboard module and facilities dashboard reuse window.SynapseEscapeHtml with single-quote-safe fallback', () => {
  for (const file of [
    'public/assets/js/unit-dashboard-charts.js',
    'app/Views/facilities/dashboard.php',
  ]) {
    const src = fs.readFileSync(path.join(root, file), 'utf8');
    assert.match(src, /window\.SynapseEscapeHtml/, `${file} must reuse window.SynapseEscapeHtml`);
    assert.match(src, /&#39;/, `${file} fallback escapeHtml must also escape single quotes`);
  }
  for (const view of [
    'app/Views/clinic/dashboard.php',
    'app/Views/guidance/dashboard.php',
  ]) {
    const src = fs.readFileSync(path.join(root, view), 'utf8');
    assert.match(src, /unit-dashboard-charts\.js/, `${view} must reuse the shared unit-dashboard-charts.js module`);
    assert.match(src, /SynapseUnitDashboard\.mount/, `${view} must mount charts via SynapseUnitDashboard.mount`);
  }
});

test('unit-dashboard-charts.js executes mount, escapes tooltips, handles before-swap cleanup, and computes nice axis bounds', () => {
  const unitDashSource = fs.readFileSync(path.join(root, 'public/assets/js/unit-dashboard-charts.js'), 'utf8');
  const docListeners = new Map();
  const createdCharts = [];
  let onBootCalled = 0;

  function makeNode() {
    const listeners = new Map();
    return {
      dataset: {},
      isConnected: true,
      classList: { contains() { return false; }, add() {}, remove() {}, toggle() {} },
      closest() { return null; },
      querySelector() { return null; },
      querySelectorAll() { return []; },
      getAttribute() { return null; },
      setAttribute() {},
      removeAttribute() {},
      contains(other) { return other === this; },
      addEventListener(type, fn) {
        if (!listeners.has(type)) listeners.set(type, []);
        listeners.get(type).push(fn);
      },
    };
  }

  const activityEl = makeNode();
  const donutEl = makeNode();
  const rootEl = {
    contains(target) { return target === activityEl || target === donutEl; },
    querySelector(sel) {
      if (sel === '#clinicActivityChart') return activityEl;
      if (sel === '#clinicTriageChart') return donutEl;
      return null;
    },
  };

  const document = {
    body: makeNode(),
    readyState: 'complete',
    querySelector(sel) { return rootEl.querySelector(sel); },
    addEventListener(type, fn, opts) {
      if (!docListeners.has(type)) docListeners.set(type, new Set());
      const entry = { fn, signal: opts && opts.signal };
      docListeners.get(type).add(entry);
      if (entry.signal) {
        entry.signal.addEventListener('abort', () => docListeners.get(type).delete(entry));
      }
    },
    removeEventListener(type, fn) {
      for (const entry of Array.from(docListeners.get(type) || [])) {
        if (entry.fn === fn) docListeners.get(type).delete(entry);
      }
    },
  };

  const ChartTheme = {
    isDark() { return false; },
    base(_t, opts) { return opts; },
    donut(_t, opts) { return opts; },
    statusPalette() { return ['#dc2626', '#d97706', '#2563eb']; },
    themedSlices(_t, arr) { return arr; },
    create(target, builder) {
      createdCharts.push({ target, options: builder({}) });
    },
    initialize() {},
    refresh() {},
  };

  const windowObj = {
    document,
    matchMedia() { return { matches: true }; },
  };
  windowObj.window = windowObj;

  const context = vm.createContext({
    window: windowObj,
    document,
    ApexCharts: {},
    ChartTheme,
    AbortController,
    getComputedStyle() { return { getPropertyValue() { return '"Nunito Sans", sans-serif'; } }; },
    URL,
  });

  vm.runInContext(unitDashSource, context, { filename: 'public/assets/js/unit-dashboard-charts.js' });

  const mod = windowObj.SynapseUnitDashboard;
  assert.equal(typeof mod.mount, 'function');
  assert.equal(mod.calcNiceMax(0), 10);
  assert.equal(mod.calcNiceMax(12), 15);
  assert.equal(mod.escapeHtml(`O'Neil <x>`), 'O&#39;Neil &lt;x&gt;');

  mod.mount({
    activitySelector: '#clinicActivityChart',
    donutSelector: '#clinicTriageChart',
    boundKey: 'clinicDashboardBound',
    activityChartId: 'clinicActivityIntake',
    seriesName: 'Encounters',
    donutLabels: ['Emergency', 'Urgent', 'Routine'],
    donutTotalLabel: 'ACTIVE',
    donutTooltipTitle: 'Triage Acuity',
    donutColors(t) { return ChartTheme.themedSlices(t, ChartTheme.statusPalette(t).slice(0, 3)); },
    donutEmptyFallback: [0, 0, 1],
    donutData: [2, 3, 5],
    initialState: {
      rangeKey: '7d',
      days: ["Mon '1", 'Tue'],
      series: [4, 12],
      subtitle: 'Last 7 days',
      avgLabel: 'Daily Average',
      avgUnit: '/ day',
      total: 16,
      average: 8.0,
      peakValue: 12,
      peakLabel: 'Tue',
    },
    onBoot() { onBootCalled++; },
  });

  assert.equal(onBootCalled, 1);
  assert.equal(activityEl.dataset.clinicDashboardBound, 'true');
  assert.equal(createdCharts.length, 2, 'Must initialize both area and donut charts');
  const tipHtml = createdCharts[0].options.tooltip.custom({ series: [[4, 12]], dataPointIndex: 0 });
  assert.match(tipHtml, /Mon &#39;1/, 'Area tooltip must escape single quotes');

  // Fire synapse:before-swap to verify listener abort + dataset cleanup
  for (const entry of Array.from(docListeners.get('synapse:before-swap') || [])) {
    entry.fn({ detail: { root: rootEl } });
  }
  assert.equal(activityEl.dataset.clinicDashboardBound, undefined, 'before-swap must clear bound marker');
  assert.equal(docListeners.get('synapse:before-swap')?.size || 0, 0, 'before-swap must abort listeners');
});

test('browser tests resolve locked Playwright via tests/browser/resolve-playwright.cjs (no widget-test-tools version skew)', () => {
  const helperPath = path.join(__dirname, 'resolve-playwright.cjs');
  const helperSrc = fs.readFileSync(helperPath, 'utf8');
  assert.ok(
    helperSrc.indexOf("'node_modules', 'playwright'") < helperSrc.indexOf("'widget-test-tools'"),
    'resolve-playwright.cjs must prioritize tests/browser/node_modules/playwright ahead of writable/widget-test-tools.'
  );

  const lockedDir = path.join(__dirname, 'node_modules', 'playwright');
  if (fs.existsSync(path.join(lockedDir, 'package.json'))) {
    const { resolvePlaywrightPath } = require('./resolve-playwright.cjs');
    const resolved = resolvePlaywrightPath();
    const browserPkg = JSON.parse(fs.readFileSync(path.join(__dirname, 'package.json'), 'utf8'));
    const installedPkg = JSON.parse(fs.readFileSync(path.join(resolved, 'package.json'), 'utf8'));
    assert.equal(path.normalize(resolved), path.normalize(lockedDir));
    assert.equal(installedPkg.version, browserPkg.devDependencies.playwright);
  }

  const directSkew = [];
  for (const name of fs.readdirSync(__dirname)) {
    if (!name.endsWith('.test.cjs')) continue;
    const src = fs.readFileSync(path.join(__dirname, name), 'utf8');
    if (/require\(\s*path\.join\([^)]*writable\/widget-test-tools/.test(src)) {
      directSkew.push(name);
    }
  }
  assert.deepEqual(directSkew, [], 'No browser test may directly require writable/widget-test-tools Playwright.');
});
