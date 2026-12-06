// Run via class-workspace.cjs <evidence-dir> --blocks against its isolated PHP/SQLite fixture.
const assert=require('node:assert/strict');
const path=require('node:path');

module.exports=async ({ctx,page,site,out,profile,act})=>{
  const edit=site+'/oj-console/classes/205/edit', student=site+'/classes/205';
  await page.goto(edit);
  const root=page.locator('[data-class-blocks]'), dialog=root.locator('dialog');
  const btn=(node,name)=>node.getByRole('button',{name,exact:true});
  const blocks=root.locator('[data-block-list] > li');
  const click=async(node,name)=>act(btn(node,name));
  assert.equal(await blocks.count(),0);
  await click(root,'차시 구분 추가');
  await dialog.getByLabel('차시 제목').fill('1차시 · 관측');
  await click(dialog,'구성에 반영');
  await click(root,'문제 묶음 만들기');
  await dialog.getByLabel('묶음 이름').fill('조건 읽기');
  await act(dialog.getByRole('checkbox',{name:/문제 301/}));
  await act(dialog.getByRole('checkbox',{name:/문제 303/}));
  await click(dialog,'구성에 반영');
  await click(root,'활동 추가');
  await click(dialog,'활동 실습실');
  await act(dialog.locator('input[data-ref="r1"]'));
  await act(dialog.locator('input[data-ref="r2"]'));
  await dialog.getByLabel('활동 제목 (선택)').fill('그룹별 관측');
  await click(dialog,'선택한 원본 연결');
  await click(root,'활동 추가');
  await click(dialog,'결과 확인');
  await click(dialog,'구성에 반영');
  await act(blocks.nth(2).getByRole('button',{name:/위로 이동$/}));
  const expected=['1차시 · 관측','그룹별 관측','조건 읽기','영역별 풀이 결과'];
  const ordered=p=>p.locator('[data-block-list] > li .ojp-block-main > strong').allTextContents();
  assert.deepEqual(await ordered(page),expected);
  const before=JSON.parse(await root.locator('[name=class_blocks]').inputValue());
  assert.deepEqual(before.map(b=>b.type),['unit','activity','problems','results']);
  const posts=[];
  page.on('request',r=>{if(r.method()==='POST') posts.push(r.url());});
  const [reply]=await Promise.all([
    page.waitForResponse(r=>r.url()===site+'/action' && r.request().method()==='POST'),
    click(page,'수업 저장')
  ]);
  assert.equal(reply.status(),303); assert.deepEqual(posts,[site+'/action']);
  const fields=new URLSearchParams(reply.request().postData());
  assert.equal(fields.get('workspace_revision'),'0'); assert.deepEqual(JSON.parse(fields.get('class_blocks')),before);
  await page.locator('input[name="workspace_revision"][value="1"]').waitFor({state:'attached'});
  assert.equal(page.url(),edit);

  const reopened=await ctx.newPage();
  const errors=[];
  reopened.on('pageerror',e=>errors.push(e.message));
  try {
    await reopened.goto(edit);
    await reopened.locator('[data-block-tools]:visible').waitFor();
    assert.deepEqual(await ordered(reopened),expected);
    assert.deepEqual(JSON.parse(await reopened.locator('[name=class_blocks]').inputValue()),before);
    assert.equal(await reopened.locator('[name=workspace_revision]').inputValue(),'1');
    const measure=()=>reopened.evaluate(()=>({viewport:innerWidth,content:document.documentElement.scrollWidth}));
    const editorDimensions=await measure();
    assert(editorDimensions.content<=editorDimensions.viewport+1,JSON.stringify(editorDimensions));
    await reopened.locator('[data-class-blocks]').screenshot({path:path.join(out,profile.name+'-reopened.png'),animations:'disabled'});
    await reopened.goto(student);
    const main=reopened.locator('.ojp-class-workspace');
    assert.deepEqual(await main.locator('a[href^="/one/"]').evaluateAll(a=>a.map(n=>n.pathname)),['/one/studio/r1']);
    assert.equal(await main.getByText('나반 전용 실험 기록').count(),0);
    await act(main.locator('summary').filter({hasText:'조건 읽기'}));
    assert(await main.locator('a[href="/submit/301?class_id=205"]').isVisible());
    assert.equal(await main.locator('a[href="/submit/303?class_id=205"]').count(),0);
    assert.equal(await main.getByRole('heading',{name:'그 밖의 수업 문제'}).count(),0);
    assert.equal(await main.locator('a[href="/submit/304?class_id=205"]').count(),0);
    await act(main.locator('summary').filter({hasText:'내 풀이 결과'}));
    assert.match(await main.innerText(),/조건 읽기 · \d+\/1 해결/);
    const studentDimensions=await measure();
    assert(studentDimensions.content<=studentDimensions.viewport+1,JSON.stringify(studentDimensions));
    await reopened.screenshot({path:path.join(out,profile.name+'-student.png'),fullPage:true,animations:'disabled'});
    assert.deepEqual(errors,[]);
    return {...profile,postStatus:reply.status(),postCount:posts.length,revision:1,order:expected,
      studentRefs:['/one/studio/r1'],editorDimensions,studentDimensions};
  } finally {await reopened.close();}
};
