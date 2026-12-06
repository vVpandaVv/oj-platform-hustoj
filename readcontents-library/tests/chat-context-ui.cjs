const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '../..');
const assets = {
  '/reader.js': path.join(root, 'readcontents-library/assets/chat-context.js'),
  '/platform.js': path.join(root, 'oj-integration-rebuild/oj-platform/resources/ui/js/oj-ui.js'),
};
(async () => {
  const browser = await chromium.launch({channel: 'chrome', headless: true});
  try {
    for (const order of [['reader', 'platform'], ['platform', 'reader']]) {
      const page = await browser.newPage();
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.route('https://lesson.test/**', route => {
        const name = new URL(route.request().url()).pathname;
        if (assets[name]) return route.fulfill({path: assets[name], contentType: 'text/javascript'});
        const lesson = '<section data-rcis-reader><article data-lesson-id="2793"><p data-rcis-chat-block="0">Intro</p><div style="height:110vh"></div><pre id="example" data-rcis-chat-block="1">print(2)</pre><table data-rcis-chat-block="2"><tr><td>Total</td></tr></table><div style="height:100vh"></div></article></section>';
        return route.fulfill({contentType: 'text/html', body: '<!doctype html>' + (name === '/lesson' ? lesson : '') + order.map(s => '<script defer src="/'+s+'.js"></script>').join('')});
      });
      await page.goto('https://lesson.test/lesson?id=2793');
      const marker = page.locator('[data-ojp-chat-context]');
      const resource = async () => JSON.parse(await marker.getAttribute('data-ojp-chat-context')).resource_id;
      assert.equal(await resource(), '2793.0');
      await page.locator('pre').click();
      assert.equal(await resource(), '2793.1');
      await page.locator('td').click();
      assert.equal(await resource(), '2793.2');
      await page.evaluate(() => {
        location.hash = 'example';
        document.querySelector('pre').scrollIntoView();
        window.scrollBy(0, -120);
        document.dispatchEvent(new Event('ojp:chat-context-selecting'));
      });
      assert.equal(await resource(), '2793.1');
      await page.evaluate(() => {
        history.pushState({}, '', '/other');
        document.querySelector('td').click();
        document.dispatchEvent(new Event('ojp:chat-context-selecting'));
      });
      assert.equal(await resource(), '2793.1', 'Stale DOM must not reconnect to another route');
      await page.goto('https://lesson.test/list');
      assert.equal(await marker.count(), 0);
      assert.deepEqual(errors, []);
      await page.close();
      console.log('Pass:', order.join(' -> '), 'paragraph, code, table, hash, stale route and list');
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
