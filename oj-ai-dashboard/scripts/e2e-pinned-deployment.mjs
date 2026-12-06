import assert from 'node:assert/strict';
import { browserLaunchOptions, loadPlaywright } from './lib/playwright-runtime.mjs';

const { chromium } = await loadPlaywright();
const browser = await chromium.launch(browserLaunchOptions());
try {
  for (const stage of ['assessment', 'report', 'release']) {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const url = new URL('../tests/fixtures/submission-evaluation-review-workbench-visual.html', import.meta.url);
    url.search = new URLSearchParams({
      stage, assignment_id: '01K5A000000000000000000003', context_type: 'class',
      context_id: 'class-5-2', context_revision: 'membership-17',
    });
    await page.goto(url.href);
    const selected = page.locator('[data-selected-deployment]');
    await selected.waitFor();
    assert.match(await selected.innerText(), /5학년 2반/);
    assert.equal(await page.locator('[data-review-field=context]').isVisible(), false);
    assert.equal(await page.locator('[data-review-field=assignment]').isVisible(), false);
    const back = new URL(await selected.locator('a').getAttribute('href'));
    assert.equal(back.searchParams.has('assignment_id'), false);
    assert.equal(back.searchParams.has('context_id'), false);
    url.searchParams.set('context_revision', 'no-longer-authorized');
    await page.goto(url.href);
    await page.getByText('이 배포를 열 수 없습니다.', {exact:false}).waitFor();
    assert.equal(await selected.count(), 0);
    assert.equal(await page.locator('[data-review-role=content]').isVisible(), false);
    assert.deepEqual(errors, []);
    await page.close();
  }
  console.log('PASS: deployment scope survives assessment, report and release; stale context does not fall back to other records.');
} finally {
  await browser.close();
}
