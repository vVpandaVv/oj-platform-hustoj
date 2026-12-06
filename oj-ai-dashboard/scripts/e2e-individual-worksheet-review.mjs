import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { browserLaunchOptions, loadPlaywright } from './lib/playwright-runtime.mjs';

const root = path.resolve(import.meta.dirname, '..');
const sheet = '01HZY3M4N5P6Q7R8S9T0V1W2X3', revision = '01HZY3M4N5P6Q7R8S9T0V1W2X4';
const project = {project_id:'01HZY3M4N5P6Q7R8S9T0V1W2XV', title:'활동지 검토 시험', state:'confirmed',
  revision_no:1, configuration:{learning_goals:[],achievement_standards:[],criteria:[],total_points:'0'},
  worksheets:[{worksheet_id:'01HZY3M4N5P6Q7R8S9T0V1W2XT',title:'첫 번째 활동지',criteria_revision_no:1},
    {worksheet_id:sheet,title:'우리 동네 환경 조사',criteria_revision_no:1,revision_id:revision}]};
const url = new URL('http://127.0.0.1/oj-console/addons/oj-ai-dashboard/projects');
url.search = new URLSearchParams({project_id:project.project_id, stage:'review', worksheet_id:sheet, review_view:'run', review_history:'1', history:'1'});
const mockScript = async name => {
  const html = await readFile(path.join(root, 'tests/fixtures', name + '-visual.html'), 'utf8');
  const scripts = [...html.matchAll(/<script>([\s\S]*?)<\/script>/g)];
  assert.equal(scripts.length, 1);
  return scripts[0][1];
};
const author = await mockScript('worksheet-workbench'), evaluation = await mockScript('worksheet-evaluation-workbench');
const {chromium} = await loadPlaywright();
const browser = await chromium.launch(browserLaunchOptions());
try {
  for (const width of [1440, 390]) {
    const page = await browser.newPage({viewport:{width,height:900}});
    page.setDefaultTimeout(10000);
    const errors = [];
    let emptyCurrent = true;
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
      const target = new URL(route.request().url());
      if (target.origin !== url.origin) return route.abort();
      if (target.pathname.startsWith('/resources/')) {
        const file = path.resolve(root, '.' + target.pathname);
        assert.ok(file.startsWith(root + path.sep));
        return route.fulfill({path:file});
      }
      if (target.pathname !== url.pathname) return route.fulfill({status:404,body:''});
      const records = emptyCurrent ? [] : [{worksheet_id:sheet,revision_id:revision,state:'review_required'}];
      const markup = execFileSync(process.env.OJAI_PHP || 'php', ['tests/fixtures/render-workflow-page.php','projects',
        JSON.stringify(Object.fromEntries(target.searchParams)),JSON.stringify({...project,current_checks:records})], {cwd:root, encoding:'utf8'});
      const html = `<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
        ${['worksheet-authoring-workbench','worksheet-evaluation-workbench','worksheet-workflow','assessment-projects'].map(x=>'<link rel="stylesheet" href="/resources/css/'+x+'.css">').join('')}
        ${markup}<script>${author}; const authorFetch = window.fetch;
        ${evaluation}; const evaluationFetch = window.fetch;
        window.calls=[]; window.noCurrent=${emptyCurrent};
        window.fetch=async(input,opts={})=>{
          const u=new URL(input, location.origin), method=opts.method || 'GET';
          calls.push({path:u.pathname,query:Object.fromEntries(u.searchParams),method,body:opts.body?JSON.parse(opts.body):null});
          const reply=data=>({ok:true,status:200,json:async()=>({data})});
          if(u.pathname.endsWith('/assessment-projects/${project.project_id}'))return reply({project:${JSON.stringify(project)}});
          if(u.pathname.endsWith('/worksheet-evaluations') && u.searchParams.get('view')==='latest' && window.noCurrent)return reply({items:[]});
          if(u.searchParams.has('revision_id') && !location.search.includes('review_history=1'))return authorFetch(u.href,opts);
          if(/worksheet-evaluations|external-ai-consent|commands\\/evaluate/.test(u.pathname))return evaluationFetch(u.href,opts);
          return authorFetch(u.href,opts);
        };</script>
        ${['worksheet-workflow','assessment-projects','worksheet-evaluation-workbench','worksheet-authoring-workbench'].map(x=>'<script src="/resources/js/'+x+'.js"></script>').join('')}</html>`;
      return route.fulfill({contentType:'text/html; charset=utf-8',body:html});
    });
    const list = new URL(url);
    list.search = new URLSearchParams({project_id:project.project_id, stage:'review', review_view:'list'});
    await page.goto(list.href);
    const row = page.locator('[data-review-worksheet="'+sheet+'"]');
    const individual = new URL(await row.getByRole('link',{name:'개별 화면'}).getAttribute('href'), list);
    assert.equal(individual.searchParams.get('worksheet_id'),sheet);
    await row.getByRole('button',{name:'점검 실행'}).click();
    await page.locator('tr[data-review-confirmation]').waitFor();
    assert.deepEqual(await page.evaluate(()=>calls.filter(c=>c.method!=='GET')), []);
    // Previously bookmarked individual review links still open the scoped dialog.
    individual.searchParams.set('review_view','run');
    await page.goto(individual.href);
    const confirm = page.locator('[data-role="new-evaluation-dialog"]');
    await confirm.waitFor();
    assert.equal(new URL(page.url()).searchParams.get('review_view'), 'worksheet');
    await page.waitForFunction(s=>document.querySelector('[data-field="worksheet"]').value===s,sheet);
    assert.equal(await confirm.locator('[data-action="enqueue"]').isDisabled(), true);
    const writes = () => page.evaluate(()=>calls.filter(c=>c.method!=='GET'));
    assert.deepEqual(await writes(), []);
    await confirm.getByRole('button',{name:'취소',exact:true}).click();
    await page.reload();
    const summary = page.locator('[data-role="current-check-summary"]');
    await summary.getByText('현재 버전의 AI 점검 기록이 없습니다.').waitFor();
    assert.equal(await confirm.isVisible(), false);
    emptyCurrent = false;
    await page.goto(list.href);
    await row.getByRole('button',{name:'점검 결과'}).click();
    await page.locator('[data-project-dialog][open]').waitFor();
    assert.deepEqual(await writes(),[]);
    individual.searchParams.set('review_view','result');
    await page.goto(individual.href);
    await summary.getByText('검토 필요 · 지적 2개',{exact:true}).waitFor();
    assert.equal(new URL(page.url()).searchParams.get('worksheet_id'),sheet);
    assert.ok(await page.locator('#oj-ai-current-check-title').evaluate(el=>el===document.activeElement));
    assert.equal(await confirm.isVisible(),false);
    assert.deepEqual(await writes(),[]);
    await page.goto(url.href);
    await summary.getByText('점검 완료 · 지적 2개', {exact:true}).waitFor();
    assert.equal(await confirm.isVisible(), false);
    const question = page.locator('[data-role="review-questions"] button').first();
    await question.click();
    const dialog = page.locator('[data-role="question-dialog"]');
    await dialog.locator('textarea').waitFor();
    assert.ok(await dialog.locator('textarea').isDisabled());
    assert.equal(await page.evaluate(()=>window.__lastPreviewKind), 'student');
    await page.keyboard.press('Escape');
    assert.ok(await question.evaluate(b=>b===document.activeElement));

    const history = page.locator('[data-role="evaluation-history"]');
    assert.equal(await history.getAttribute('open'), null);
    await history.locator('summary').click();
    await history.getByRole('button',{name:'이력 더 보기'}).click();
    await history.getByRole('button').filter({hasText:'이전 점검'}).first().click();
    await history.locator('[data-action="select-history"][aria-current="true"]').filter({hasText:'이전 점검'}).waitFor();
    assert.equal(await summary.textContent(),'점검 완료 · 지적 2개');
    const issue = page.locator('.oj-ai-evaluation__issue-list button[aria-haspopup="dialog"]').first();
    await issue.click();
    await page.locator('dialog.oj-ai-evaluation__issue[open]').getByText('관찰과 비교를 두 단계로 나누어 안내하세요.').waitFor();
    await page.keyboard.press('Escape');
    await page.evaluate(()=>{ window.noCurrent=true; });
    await page.locator('[data-action="refresh-current-check"]').click();
    await summary.getByText('현재 버전의 AI 점검 기록이 없습니다.').waitFor();
    assert.deepEqual(await writes(), []);

    await page.locator('[data-action="review-validate"]').click();
    await page.locator('[data-role="validation-result"]').waitFor();
    assert.equal((await writes()).length,1);
    assert.ok((await writes())[0].path.endsWith('/'+revision+'/commands/validate'));
    await page.locator('#oj-ai-worksheet-evaluation-app [data-action="refresh"]').click();
    await page.locator('[data-action="new-evaluation"]').click();
    await confirm.locator('[data-field="external-processing-ack"]').check();
    await confirm.locator('[data-action="enqueue"]').click();
    await confirm.waitFor({state:'hidden'});
    const commands = await writes();
    assert.equal(commands.length,2);
    assert.ok(commands[1].path.endsWith('/'+revision+'/commands/evaluate'));
    assert.deepEqual(commands[1].body.expected,{expected_revision_id:revision,expected_source_hash:'a'.repeat(64)});
    assert.deepEqual(commands[1].body.payload,{});
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('PASS individual worksheet review '+width+': one-shot consent entry, manual validation, pinned summary, student projection, issue dialog, actual history contracts, explicit enqueue only');
  }
} finally { await browser.close(); }
