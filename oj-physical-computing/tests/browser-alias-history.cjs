const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || path.join(process.env.USERPROFILE,
  '.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'));

(async () => {
  const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
  try {
    for (const teacher of [false, true]) {
      const page = await browser.newPage();
      const root = '/school/' + (teacher ? 'oj-console/addons' : 'oj-addons') + '/oj-physical-computing';
      const alias = root + (teacher ? '/problems' : '/practice');
      const query = '?exerciseId=3&assignmentId=11&mbView=history&mbBefore=99&ref=lesson%3A2#attempt';
      const attempts = '/api/' + (teacher ? 'teacher/' : '') + 'assignments/11/attempts';
      const entry = 'http://127.0.0.1/course';
      const seen = [];
      await page.route('**/*', route => {
        const url = new URL(route.request().url());
        const html = body => route.fulfill({ contentType: 'text/html; charset=utf-8', body });
        if (url.pathname === '/course') return html('<a href="' + alias + query + '">Archived lesson</a>');
        if (url.pathname === '/app.js') return route.fulfill({ path: path.join(__dirname, '../resources/js/physical-computing.js'), contentType: 'application/javascript' });
        if ([alias, root + '/lessons'].includes(url.pathname)) {
          const config = { mode: teacher ? 'teacher' : 'student', nativeNavigation: true, shellNavigation: true,
            initialSection: url.pathname === alias ? 'problems' : 'lessons', restUrl: '/api/', nonce: 'fixture',
            problemPageUrl: root, lessonPageUrl: root + '/lessons' };
          return html('<div data-oj-physical-computing data-config=\'' + JSON.stringify(config) + '\'></div><script src="/app.js"></script>');
        }
        seen.push(url.pathname + url.search);
        if (url.pathname === '/api/status') return route.fulfill({ json: { ready: true } });
        if (url.pathname === attempts.replace('/attempts','')) return route.fulfill({ json: {
          assignment: { id: 11, exerciseId: 3, title: 'Archived exercise' }, workAvailable: false, exercise: null } });
        if (url.pathname === attempts) return route.fulfill({ json: { items: [{ id: 42 }], nextBeforeId: null } });
        return route.fulfill({ status: 404, body: '' });
      });
      await page.goto(entry);
      await page.getByRole('link').click();
      const checkHistory = async () => {
        await page.locator('[data-mb-submissions]').getByText('42', { exact: true }).waitFor();
        const url = new URL(page.url());
        assert.equal(url.pathname, root + '/lessons'); assert.equal(url.hash, '#attempt');
        assert.deepEqual([...url.searchParams].sort(), [...new URL(alias + query, entry).searchParams].sort());
      };
      await checkHistory();
      assert(seen.includes(attempts + '?limit=20&beforeId=99'));
      await page.goBack(); assert.equal(page.url(), entry);
      await page.goForward(); await checkHistory();
      await page.close();
    }
    console.log('PASS: learner and teacher alias bookmarks, archived submissions, Back and Forward.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
