'use strict';

// Actual queue view and shared scripts; synthetic records only, no application writes.
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { createHarness } = require('../_support/guidance-browser-harness.cjs');
const previewDir = path.resolve(__dirname, '../../writable/guidance-cosign-preview');

let harness;
before(async () => {
  harness = createHarness(async ({ req, res, url, renderScreen }) => {
    if (req.method !== 'GET') return false;
    if (url.pathname === '/guidance/clinical/cosign-queue') {
      const params = Object.fromEntries(['empty', 'readonly', 'mixed', 'long', 'fallbacks', 'assignedOnly']
        .map(name => [name, url.searchParams.get(name) === '1']));
      res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'private, no-store' });
      res.end(renderScreen('guidance/clinical/cosign_queue', params, url.pathname + url.search));
      return true;
    }
    if (url.pathname === '/guidance/clinical/forms/77') {
      res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'private, no-store' });
      res.end(renderScreen('guidance/clinical/form_editor', {}, url.pathname));
      return true;
    }
    return false;
  });
  await harness.start();
}, { timeout: 45000 });
after(async () => { await harness?.stop(); });

async function open(t, query = '', theme = 'light', width = 1440) {
  const page = await harness.openPage(t, '/guidance/clinical/cosign-queue' + query, { theme, mobile: width < 768 });
  await page.setViewportSize({ width, height: width < 768 ? 844 : 1000 });
  return page;
}

async function noClippedContent(page) {
  await harness.assertNoHorizontalOverflow(page, 'Supervisor Co-Sign Queue');
  const clipped = await page.locator('.guidance-cosign-queue .gcq-table td, .guidance-cosign-queue .gcq-row-actions .btn')
    .evaluateAll(elements => elements.filter(el => el.scrollWidth > el.clientWidth + 2)
      .map(el => ({ text: el.textContent.trim().slice(0, 80), width: el.clientWidth, scroll: el.scrollWidth })));
  assert.deepEqual(clipped, [], 'Queue text and actions must fit their containers');
}

for (const theme of ['light', 'dark']) {
  for (const width of [1440, 1024, 768, 390, 320]) {
    test(`${theme} ${width}px: queue hierarchy, original destinations and responsive rows`, { timeout: 45000 }, async t => {
      const page = await open(t, '?mixed=1', theme, width);
      const queue = page.locator('.guidance-cosign-queue');
      assert.equal(await queue.locator('[data-queue-count="pending"]').innerText(), '2');
      assert.equal(await queue.locator('[data-queue-count="assigned"]').innerText(), '1');
      assert.equal(await queue.getByText('Qualified Co-Signer', { exact: true }).count(), 1);
      const assigned = queue.locator('tr[data-form-id="77"]');
      const other = queue.locator('tr[data-form-id="78"]');
      assert.equal(await assigned.getByText('Assigned to You', { exact: true }).count(), 1);
      const review = assigned.getByRole('link', { name: 'Review & Co-Sign PIF-2026-0077', exact: true });
      assert.equal(await review.getAttribute('href'), harness.getOrigin() + '/guidance/clinical/forms/77');
      assert.equal(await review.evaluate(el => getComputedStyle(el).backgroundColor), 'rgb(128, 0, 0)');
      assert.equal(await other.getByRole('link', { name: 'Inspect CCF-2026-0078', exact: true }).count(), 1);
      assert.equal(await other.getByText('No notes', { exact: true }).count(), 1);
      const preview = assigned.getByRole('link', { name: 'Preview PIF-2026-0077 (opens in new tab)', exact: true });
      assert.equal(await preview.getAttribute('href'), harness.getOrigin() + '/guidance/clinical/forms/77/pdf?mode=preview');
      assert.equal(await preview.getAttribute('target'), '_blank');
      assert.equal(await preview.getAttribute('rel'), 'noopener');
      assert.equal(await assigned.getByRole('link', { name: 'Case #10', exact: true }).getAttribute('href'), harness.getOrigin() + '/guidance/cases/10');
      assert.deepEqual(await queue.locator('tbody tr').evaluateAll(rows => rows.map(row => row.dataset.formId)), ['77', '78']);
      assert.equal(await assigned.locator('time').getAttribute('datetime') !== null, true);
      assert.equal(await queue.locator('form[method="post" i]').count(), 0, 'Queue must not offer inline clinical writes');
      assert.equal(await page.locator('link[href$="guidance-cosign-queue.css"]').count(), 1);
      const mode = await queue.evaluate(el => ({ width: el.clientWidth, row: getComputedStyle(el.querySelector('tbody tr')).display }));
      assert.equal(mode.row, mode.width <= 980 ? 'grid' : 'table-row');
      if (width < 768) assert.ok((await review.boundingBox()).height >= 40);
      await noClippedContent(page);
      if ([1440, 768, 390].includes(width)) {
        fs.mkdirSync(previewDir, { recursive: true });
        await page.screenshot({ path: path.join(previewDir, `${theme}-${width}.png`), fullPage: true });
      }
    });
  }
  test(`${theme}: empty queues and oversight-only access`, { timeout: 45000 }, async t => {
    const empty = await open(t, '?empty=1', theme, 390);
    assert.equal(await empty.locator('[data-queue-count="pending"]').innerText(), '0');
    assert.equal(await empty.locator('[data-queue-count="assigned"]').innerText(), '0');
    assert.equal(await empty.getByRole('heading', { name: 'No forms awaiting co-signature', exact: true }).count(), 1);
    assert.equal(await empty.locator('.gcq-table').count(), 0);
    await harness.assertNoHorizontalOverflow(empty, 'empty co-sign queue');
    const readonly = await open(t, '?readonly=1&mixed=1', theme, 390);
    assert.equal(await readonly.getByText('Read / Oversight View', { exact: true }).count(), 1);
    assert.equal(await readonly.getByText('Oversight Enabled', { exact: true }).count(), 1);
    assert.equal(await readonly.locator('.gcq-table').getByRole('link', { name: /^Inspect / }).count(), 2);
    assert.equal(await readonly.locator('.gcq-table').getByRole('link', { name: /^Review & Co-Sign / }).count(), 0);
    await noClippedContent(readonly);
  });
  for (const width of [1440, 768, 320]) {
    test(`${theme} ${width}px: long identifiers and notes wrap without executing markup`, { timeout: 45000 }, async t => {
      const page = await open(t, '?long=1', theme, width);
      const notes = page.locator('.gcq-notes');
      assert.ok((await notes.innerText()).includes('<script>window.queueInjected = true</script>'));
      assert.equal(await page.evaluate(() => typeof window.queueInjected), 'undefined');
      assert.equal(await notes.evaluate(el => getComputedStyle(el).overflow), 'visible');
      assert.equal(await notes.evaluate(el => getComputedStyle(el).webkitLineClamp), 'none');
      await noClippedContent(page);
    });
  }
}

test('Missing names and metadata retain safe fallbacks; assignment-only view is explicit', { timeout: 45000 }, async t => {
  const page = await open(t, '?fallbacks=1&assignedOnly=1');
  const queue = page.locator('.guidance-cosign-queue');
  assert.equal(await queue.getByText('Person #102', { exact: true }).count(), 1);
  assert.equal(await queue.getByText('User #15', { exact: true }).count(), 1);
  assert.equal(await queue.getByText('User #7', { exact: true }).count(), 1);
  assert.equal(await queue.getByText('#77', { exact: true }).count(), 1);
  assert.equal(await queue.getByText('Oversight Enabled', { exact: true }).count(), 0);
  assert.equal(await queue.getByText(/Submissions assigned to you/).count(), 1);
  assert.equal(await queue.locator('.gcq-case-link, time').count(), 0);
  await noClippedContent(page);
});

test('Review navigation preserves the shared shell and opens the existing confirmation workflow', { timeout: 90000 }, async t => {
  const page = await open(t);
  const shell = await page.evaluateHandle(() => ({ header: document.querySelector('#header'), sidebar: document.querySelector('#sidebar') }));
  await page.getByRole('link', { name: 'Review & Co-Sign PIF-2026-0077', exact: true }).click({ timeout: 30000 });
  try {
    await page.locator('form[action$="/guidance/clinical/forms/77/cosign"]').waitFor({ state: 'visible', timeout: 30000 });
  } catch (error) {
    fs.mkdirSync(previewDir, { recursive: true });
    await page.screenshot({ path: path.join(previewDir, 'navigation-error.png'), fullPage: true });
    console.log('Queue navigation state:', await page.evaluate(() => ({
      url: location.href,
      heading: document.querySelector('#main h1')?.textContent,
      status: document.querySelector('#navigation-status')?.textContent,
      forms: Array.from(document.querySelectorAll('#main form')).map(form => ({ action: form.action, visible: form.getBoundingClientRect().height > 0 })),
    })));
    throw error;
  }
  assert.equal(await page.evaluate(nodes => nodes.header === document.querySelector('#header') && nodes.sidebar === document.querySelector('#sidebar'), shell), true);
  assert.equal(await page.locator('link[href$="guidance-cosign-queue.css"]').count(), 0);
  await page.goBack();
  await page.locator('.guidance-cosign-queue').waitFor({ state: 'visible' });
  assert.equal(await page.locator('link[href$="guidance-cosign-queue.css"]').count(), 1);
  const review = page.getByRole('link', { name: 'Review & Co-Sign PIF-2026-0077', exact: true });
  await page.getByRole('link', { name: 'Preview PIF-2026-0077 (opens in new tab)', exact: true }).focus();
  await page.keyboard.press('Tab');
  assert.equal(await review.evaluate(el => document.activeElement === el), true);
  assert.equal(await review.evaluate(el => getComputedStyle(el).outlineStyle), 'solid');
});
