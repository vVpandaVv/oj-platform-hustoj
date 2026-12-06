const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
const assets = {
  '/assets/app.css': ['resources/ui/css/oj-ui-system.css', 'text/css'],
  '/assets/app.js': ['resources/ui/js/oj-ui.js', 'text/javascript'],
  '/assets/icons.svg': ['resources/ui/icons/lucide.svg', 'image/svg+xml'],
  '/assets/favicon.svg': ['resources/ui/icons/favicon.svg', 'image/svg+xml'],
};
const games = ['에듀 게임', '코드 아레나', '개념 체험'];
const labs = ['코드 실습실', 'ML 실습', 'PRIMM 활동', '네트워크 실습', '논리회로 실습', '운영체제 실습'];
let checks = 0;
function check(value, message) { assert.ok(value, message); ++checks; }

async function fits(locator, message) {
  check(await locator.evaluateAll(elements => elements.every(element =>
    element.scrollWidth <= element.clientWidth + 1)), message);
}

async function publicNavigation(page) {
  const desktop = page.getByRole('navigation', { name: '사용자 메뉴', exact: true });
  const mobile = page.getByRole('navigation', { name: '모바일 사용자 메뉴', exact: true });
  const nav = await desktop.isVisible() ? desktop : mobile;
  const gamesButton = nav.getByRole('button', { name: '에듀플레이', exact: true });
  await gamesButton.click();
  const gamesPanel = page.locator(`[id="${await gamesButton.getAttribute('aria-controls')}"]`);
  check(await gamesPanel.isVisible(), 'Eduplay opens');
  for (const label of games) {
    check(await gamesPanel.getByRole('link', { name: label }).isVisible(), `${label} in Eduplay`);
  }
  check(await gamesPanel.getByRole('link').count() === 3, 'Eduplay contains only games and experiences');
  await page.keyboard.press('Escape');
  check(!await gamesPanel.isVisible(), 'Escape closes Eduplay');
  check(await gamesButton.evaluate(element => document.activeElement === element), 'Focus returns to Eduplay');

  const practiceButton = await desktop.isVisible()
    ? desktop.getByRole('button', { name: '실습', exact: true })
    : mobile.getByRole('button', { name: '더보기', exact: true });
  await practiceButton.click();
  const practicePanel = page.locator(`[id="${await practiceButton.getAttribute('aria-controls')}"]`);
  for (const label of labs) {
    check(await practicePanel.getByRole('link', { name: label }).isVisible(), `${label} in Practice`);
  }
  if (await desktop.isVisible()) {
    check(await practicePanel.getByRole('link').count() === 6, 'Practice contains six labs');
    check(await desktop.getByRole('button', { name: '피지컬 컴퓨팅', exact: true }).isVisible(), 'Physical Computing remains separate');
    await fits(desktop.locator('.ojp-nav-item > button, .ojp-nav-item > a'), 'Desktop primary labels fit');
  } else {
    check(await practicePanel.getByRole('heading', { name: '실습', exact: true }).isVisible(), 'Mobile More has a Practice heading');
    check(await practicePanel.locator(':scope > a[aria-current="page"]').count() === 1, 'Only current lab is selected');
    await fits(practicePanel.locator(':scope > a'), 'Mobile links fit');
  }
  check(await practicePanel.getByRole('link', { name: '읽기자료' }).count() === 0, 'Reading is not a lab');
  if (process.env.OJ_ACTIVITY_ARTIFACTS && [1366, 390].includes(page.viewportSize().width)) {
    const scheme = await page.locator('html').getAttribute('data-ojp-scheme');
    fs.mkdirSync(process.env.OJ_ACTIVITY_ARTIFACTS, { recursive: true });
    await page.screenshot({ path: path.join(process.env.OJ_ACTIVITY_ARTIFACTS, `public-practice-${page.viewportSize().width}-${scheme}.png`) });
  }
  await page.keyboard.press('Escape');
  check(!await practicePanel.isVisible(), 'Escape closes Practice');
  const classesButton = nav.getByRole('button', { name: '수업', exact: true });
  await classesButton.click();
  const classesPanel = page.locator(`[id="${await classesButton.getAttribute('aria-controls')}"]`);
  check(await classesPanel.getByRole('link', { name: '읽기자료' }).isVisible(), 'Reading is accessible from Classes');
  await page.keyboard.press('Escape');
  await gamesButton.click();
}

async function consoleNavigation(page) {
  const sidebar = page.getByRole('complementary', { name: '관리자 메뉴', exact: true });
  const isDesktop = await sidebar.isVisible();
  if (!isDesktop) {
    await page.getByRole('button', { name: '관리 메뉴 열기', exact: true }).click();
    check(await page.getByRole('button', { name: '관리 메뉴 닫기', exact: true }).evaluate(element => document.activeElement === element), 'Drawer receives focus');
  }
  const surface = isDesktop ? sidebar : page.getByRole('complementary', { name: '모바일 관리자 메뉴', exact: true });
  const practice = surface.locator('.ojp-console-nav__group').filter({
    has: page.locator('.ojp-console-nav__root', { hasText: '실습' }),
  });
  const eduplay = surface.locator('.ojp-console-nav__group').filter({
    has: page.locator('.ojp-console-nav__root', { hasText: '에듀플레이' }),
  });
  check(await practice.locator('.ojp-console-nav__root.is-current').count() === 1, 'Current lab expands Practice');
  for (const label of labs) {
    check(await practice.locator('.ojp-console-nav__children').getByRole('link', { name: label, exact: true }).isVisible(), `${label} in console Practice`);
  }
  const toggle = eduplay.getByRole('button', { name: /^에듀플레이 하위 메뉴/ });
  await toggle.click();
  for (const label of games) {
    check(await eduplay.locator('.ojp-console-nav__children').getByRole('link', { name: label, exact: true }).isVisible(), `${label} in console Eduplay`);
  }
  check(await eduplay.locator('.ojp-console-nav__children a').count() === 3, 'Console Eduplay contains only three tools');
  await fits(surface.locator('.ojp-console-nav__children a:visible'), 'Console child labels fit');
  await toggle.click();
  check(await eduplay.locator('.ojp-console-nav__children').isHidden(), 'Console group collapses');
  await toggle.click();
  if (!isDesktop) {
    await page.keyboard.press('Escape');
    check(await surface.getAttribute('data-open') === 'false', 'Escape closes console drawer');
    check(await surface.evaluate(element => element.inert), 'Closed drawer is inert');
    check(await page.getByRole('button', { name: '관리 메뉴 열기', exact: true }).evaluate(element => document.activeElement === element), 'Drawer focus returns');
    await page.getByRole('button', { name: '관리 메뉴 열기', exact: true }).click();
  }
}

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.CHROME_PATH });
  try {
    for (const surface of ['public', 'console']) {
      const output = execFileSync(process.env.PHP_BINARY || 'php', [
        path.join(root, 'tests/Unit/activity-menu-groups.php'), `--render-activity-${surface}`,
      ], { encoding: 'utf8' });
      const html = output.slice(output.indexOf('<!doctype html>'), output.lastIndexOf('</html>') + 7);
      check(html.startsWith('<!doctype html>'), `${surface} real shell renders`);
      for (const width of [1366, 1024, 768, 390]) {
        for (const scheme of ['light', 'dark']) {
          const page = await browser.newPage({ viewport: { width, height: 900 } });
          const errors = [];
          page.on('pageerror', error => errors.push(error.message));
          await page.route('https://ojp.test/**', async route => {
            const requestPath = new URL(route.request().url()).pathname;
            const asset = assets[requestPath];
            if (asset) {
              await route.fulfill({ body: fs.readFileSync(path.join(root, asset[0])), contentType: asset[1] });
            } else if (requestPath === '/fixture') {
              await route.fulfill({ body: html, contentType: 'text/html; charset=utf-8' });
            } else {
              await route.fulfill({ status: 404, body: '' });
            }
          });
          await page.goto('https://ojp.test/fixture');
          await page.locator('html').evaluate((element, value) => element.dataset.ojpScheme = value, scheme);
          try {
            if (surface === 'public') { await publicNavigation(page); }
            else { await consoleNavigation(page); }
          } catch (error) {
            if (process.env.OJ_ACTIVITY_ARTIFACTS) {
              fs.mkdirSync(process.env.OJ_ACTIVITY_ARTIFACTS, { recursive: true });
              await page.screenshot({ path: path.join(process.env.OJ_ACTIVITY_ARTIFACTS, `failed-${surface}-${width}-${scheme}.png`) });
            }
            throw new Error(`${surface} ${width} ${scheme}: ${error.message}`, { cause: error });
          }
          check(await page.locator('html').evaluate(element => element.scrollWidth <= innerWidth + 1), `${surface} ${width} ${scheme}: no horizontal overflow`);
          check(errors.length === 0, `${surface}: no script errors: ${errors.join('; ')}`);
          if (process.env.OJ_ACTIVITY_ARTIFACTS && [1366, 390].includes(width)) {
            fs.mkdirSync(process.env.OJ_ACTIVITY_ARTIFACTS, { recursive: true });
            await page.screenshot({ path: path.join(process.env.OJ_ACTIVITY_ARTIFACTS, `${surface}-${width}-${scheme}.png`) });
          }
          await page.close();
        }
      }
    }
    console.log(`Activity menu UI: ${checks} checks passed.`);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
