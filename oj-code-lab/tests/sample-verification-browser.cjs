// Runs the bundled sample templates' execution checks in real Pyodide through the
// shipped verify runner (window.OclVerifyRun) on the local projects fixture page.
// Confirms setup code that replaces input()/print()/random works in the Worker.
const path = require('node:path'), fs = require('node:fs'), crypto = require('node:crypto');
const { spawn, execFileSync } = require('node:child_process');
const playwright = require(process.env.OCL_PLAYWRIGHT || 'playwright');
const root = path.resolve(__dirname, '..');
const port = Number(process.env.OCL_PROJECTS_PORT || 33447);
const origin = 'http://127.0.0.1:' + port;
const php = process.env.OCL_PHP || 'php';
const report = { status: 'running', engine: 'chromium', scope: 'Sample template execution checks with real Pyodide via OclVerifyRun; in-memory fixture only.', checks: [], errors: [], sourceSha256: {} };
for (const file of ['src/Projects/Sample_Projects.php', 'resources/js/project-verify.js', 'resources/js/pyodide-worker.js', 'resources/js/worker-runtime.js']) {
    report.sourceSha256[file] = crypto.createHash('sha256').update(fs.readFileSync(path.join(root, file))).digest('hex');
}
const pass = label => { report.checks.push(label); console.log('PASS ' + label); };
const defs = JSON.parse(execFileSync(php, ['-r', 'require $argv[1]; echo json_encode(OjCodeLab\\Projects\\Sample_Projects::definitions(), JSON_UNESCAPED_UNICODE);', path.join(root, 'src/Projects/Sample_Projects.php')], { encoding: 'utf8' }));
const codeCells = (key, part) => defs[key][part].filter(c => c.type === 'code').map(c => ({ type: 'code', code: c.code }));
const server = spawn(process.execPath, [path.join(__dirname, 'projects-browser-server.cjs')], { cwd: root, env: { ...process.env, OCL_PROJECTS_PORT: String(port) }, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
let browser;
(async () => {
    try {
        await new Promise((resolve, reject) => { server.stdout.on('data', d => { if (String(d).includes('fixture')) resolve(); }); server.on('exit', () => reject(new Error('fixture exited'))); setTimeout(() => reject(new Error('fixture timeout')), 30000); });
        browser = await playwright.chromium.launch({executablePath:process.env.OCL_BROWSER_EXECUTABLE||process.env.PLAYWRIGHT_EXECUTABLE_PATH});
        const page = await browser.newPage();
        page.on('pageerror', error => report.errors.push(String(error)));
        await page.goto(origin + '/verify?project=00000000-0000-4000-8000-000000000001');
        if (!(await page.evaluate(() => window.crossOriginIsolated && typeof window.OclVerifyRun === 'function'))) throw new Error('verify runner is not available');
        const verify = (config, cells, datasets) => page.evaluate(({ config, cells, datasets }) => window.OclVerifyRun({
            workerUrl: '?oj_code_lab_worker=1&v=test', cells, datasets, setup: config.setup || '', checks: config.checks,
        }), { config, cells, datasets: datasets || [] });
        const rate = result => {
            const tests = result.result.tests;
            const max = tests.reduce((s, t) => s + t.points, 0), got = tests.filter(t => t.passed).reduce((s, t) => s + t.points, 0);
            return max ? Math.round(got / max * 1000) / 10 : null;
        };

        for (const key of ['number-guess-v1', 'quiz-app-v1']) {
            const config = defs[key].verification;
            const solution = codeCells(key, 'solution');
            if (key === 'quiz-app-v1') { solution.splice(1, 0, { type: 'code', code: defs[key].starter.find(c => c.role === 'check').code }); }
            const good = await verify(config, solution);
            if (good.status !== 'done' || rate(good) !== 100 || good.result.error) throw new Error(key + ' solution: ' + JSON.stringify(good.result));
            const starter = await verify(config, codeCells(key, 'starter'));
            if (starter.status !== 'done' || rate(starter) !== 16.7) throw new Error(key + ' starter: ' + JSON.stringify(starter.result));
            pass(key + ': sample solution passes every check (' + good.result.tests.length + ') and the starter scores ' + rate(starter) + '%');
        }
        // An endless guessing loop ends when the prepared inputs run out instead of timing out.
        const loop = await verify(defs['number-guess-v1'].verification, [{ type: 'code', code: "import random\nanswer = random.randint(1, 100)\nwhile True:\n    g = int(input())\n    print('down' if g > answer else 'up')\n" }]);
        if (loop.status !== 'done' || rate(loop) !== 50 || !/EOFError/.test(loop.result.outputs[0].error)) throw new Error('loop: ' + JSON.stringify(loop.result));
        pass('number guess: a loop that never ends stops at EOFError and scores 50%');

        const penguins = fs.readFileSync(path.join(root, 'resources/sample-datasets/penguins.csv'), 'utf8');
        const read = "import pandas as pd\ndf = pd.read_csv('/home/pyodide/ocl-datasets/penguins.csv')\n";
        const full = await verify(defs['penguin-summary-v1'].verification, [{ type: 'code', code: read }, { type: 'code', code: "df = df.dropna(subset=['bill_length_mm', 'body_mass_g'])\nsummary = df.groupby('species')[['bill_length_mm', 'body_mass_g']].mean()\n" }], [{ fileName: 'penguins.csv', content: penguins }]);
        if (full.status !== 'done' || rate(full) !== 100) throw new Error('penguin: ' + JSON.stringify(full.result));
        const partial = await verify(defs['penguin-summary-v1'].verification, [{ type: 'code', code: read }], [{ fileName: 'penguins.csv', content: penguins }]);
        if (rate(partial) !== 25) throw new Error('penguin partial: ' + JSON.stringify(partial.result.tests));
        pass('penguin: pandas checks pass on a cleaned summary and give 25% for reading only');
        if (report.errors.length) throw new Error('page errors: ' + report.errors.join('; '));
        report.status = 'passed';
    } catch (error) {
        report.status = 'failed'; report.failure = String(error && error.stack || error); process.exitCode = 1;
    } finally {
        if (browser) await browser.close();
        server.kill();
        report.checkedAt = new Date().toISOString();
        console.log(JSON.stringify(report));
    }
})();
