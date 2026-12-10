'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(process.env.OJ_PLATFORM_ROOT || path.join(__dirname, '../..'));
const out = path.resolve(process.argv[2] || path.join(root, 'tests/.artifacts/essay-student-menu'));
fs.mkdirSync(out, {recursive:true});
const render = spawnSync(process.env.PHP_BINARY || 'D:/php/php.exe', [path.join(root, 'tests/Unit/activity-menu-groups.php'), '--render-essay-student-menu'], {encoding:'utf8', windowsHide:true});
assert.equal(render.status, 0, render.stderr || render.stdout);
const marker = 'ESSAY_STUDENT_MENU:';
assert.ok(render.stdout.includes(marker), 'Actual contributor, resolver and shell fixture exists');
const fixtures = JSON.parse(render.stdout.slice(render.stdout.indexOf(marker) + marker.length));
const target = '/oj-addons/oj-essay-interview/learn';
const results = {passed:false, checks:0, cases:[], pageErrors:[], boundary:'Actual manifest contributor, saved menu resolver and public shell/assets. Isolated authorization and settings; no operating account, role grant or student data.'};
function check(value, message) { assert.ok(value, message); ++results.checks; }
const assets = {
  '/assets/app.css':['resources/ui/css/oj-ui-system.css', 'text/css'],
  '/assets/app.js':['resources/ui/js/oj-ui.js', 'text/javascript'],
  '/assets/icons.svg':['resources/ui/icons/lucide.svg', 'image/svg+xml'],
  '/assets/favicon.svg':['resources/ui/icons/favicon.svg', 'image/svg+xml'],
};

(async () => {
  const browser = await chromium.launch({headless:true, executablePath:process.env.CHROMIUM_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
  try {
    const context = await browser.newContext({locale:'ko-KR'});
    await context.route('**/*', async route => {
      const url = new URL(route.request().url());
      assert.equal(url.hostname, 'essay-menu.test', 'No external request');
      const asset = assets[url.pathname];
      if (asset) { return route.fulfill({path:path.join(root, asset[0]), contentType:asset[1]}); }
      if (/^\/fonts\/pretendard\/[A-Za-z0-9_.-]+\.woff2$/.test(url.pathname)) {
        return route.fulfill({path:path.join(root, 'resources/ui', url.pathname), contentType:'font/woff2'});
      }
      if (url.pathname === '/assets/mathjax-loader.js') { return route.fulfill({contentType:'text/javascript', body:''}); }
      const fixture = fixtures[url.pathname.slice(1)];
      return route.fulfill({status:fixture ? 200 : 404, contentType:'text/html; charset=utf-8', body:fixture?.html || ''});
    });
    const page = await context.newPage();
    page.setDefaultTimeout(10000);
    page.on('pageerror', error => results.pageErrors.push(error.message));
    for (const scenario of ['allowed', 'default_allowed', 'denied', 'default_denied', 'disabled']) {
      const expected = scenario.endsWith('allowed') ? 1 : 0;
      const tree = fixtures[scenario].menu;
      const classes = tree.find(item => item.key === 'classes');
      check(classes.children.filter(item => item.key === 'addon.oj_essay_interview.student_menu' && item.href === target).length === expected,
        scenario + ': one permission-filtered classes tree is used by both layouts');
      for (const width of [1440, 390, 320]) {
        for (const scheme of ['light', 'dark']) {
          await page.setViewportSize({width, height:900});
          await page.emulateMedia({colorScheme:scheme});
          await page.goto('https://essay-menu.test/' + scenario, {waitUntil:'domcontentloaded', timeout:20000});
          await page.waitForFunction(() => window.OJP?.theme);
          const navigation = page.getByRole('navigation', {name:width >= 768 ? '사용자 메뉴' : '모바일 사용자 메뉴', exact:true});
          const toggle = navigation.getByRole('button', {name:'수업', exact:true});
          await toggle.click();
          const panel = page.locator('[id="' + await toggle.getAttribute('aria-controls') + '"]');
          check(await panel.isVisible(), scenario + '/' + width + '/' + scheme + ': classes menu opens');
          const links = panel.locator('a[href="' + target + '"]');
          check(await links.count() === expected, scenario + '/' + width + '/' + scheme + ': exact essay link count and route');
          if (expected) {
            check(await links.isVisible(), 'The allowed essay link is actually visible');
            const rect = await links.boundingBox();
            check(rect && rect.x >= -1 && rect.x + rect.width <= width + 1 && rect.y >= -1 && rect.y + rect.height <= 901,
              'The essay link fits the viewport');
          }
          check(await page.locator('html').evaluate(node => node.scrollWidth <= innerWidth + 1), 'No horizontal document overflow');
          await page.screenshot({path:path.join(out, scenario + '-' + width + '-' + scheme + '.png'), fullPage:true});
          await page.keyboard.press('Escape');
          check(!await panel.isVisible(), 'Escape closes the real menu');
          check(await toggle.evaluate(node => document.activeElement === node), 'Focus returns to the classes toggle');
          results.cases.push({scenario, width, scheme, expectedLinks:expected});
        }
      }
    }
    assert.deepEqual(results.pageErrors, [], 'No production script errors');
    results.passed = true;
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(results, null, 2) + '\n');
  }
  console.log('Essay student menu: ' + results.checks + ' browser checks passed across ' + results.cases.length + ' cases.');
})().catch(error => { console.error(error); process.exitCode = 1; });
