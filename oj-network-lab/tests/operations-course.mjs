import assert from 'node:assert/strict';
import {OPERATIONS_COURSES,courseProject} from '../resources/js/operations-course.js';
import {Engine} from '../resources/js/engine.js';
import {validateProject,VERSION} from '../resources/js/model.js';
let commands=0,steps=0;const failures=[];
assert.equal(new Set(OPERATIONS_COURSES.map(c=>c.id)).size,12);
for(const course of OPERATIONS_COURSES){
 const p=courseProject(course.id),e=new Engine(p);assert.deepEqual(validateProject(JSON.parse(JSON.stringify(p))),p);assert.ok(Buffer.byteLength(JSON.stringify(p))<250000);
 try{
  for(const step of course.steps){
   assert.ok(step.goal&&step.check&&step.hint);steps++;
   for(const c of step.commands){
    assert.ok(e.project.nodes.some(n=>n.id===c.node));assert.ok(c.line.length<=2048&&!/[\r\n]/.test(c.line));
    if(c.secret)assert.equal(e.consolePrompt(c.node),'Password:',`${course.id}: ${c.line} requires a password prompt`);
    if(c.remote)assert.equal(e.remoteClients.get(c.node)?.target,c.remote,`${course.id}: ${c.line} target`);
    const before=e.sequence;e.execute(c.node,c.line);e.run();const output=e.drain().map(m=>m.text).join('\n');commands++;
    if(c.expect)assert.ok(output.includes(c.expect),`${course.id} / ${step.title} / ${c.node}: ${c.secret?'[password]':c.line}\nExpected: ${c.expect}\nActual: ${output}`);
    if(course.id==='ssh'&&c.secret)assert.equal(e.consolePrompt(c.node),'R1#','admin SSH uses privileged EXEC prompt');
    if(course.id==='access'&&c.secret)assert.equal(e.consolePrompt(c.node),c.line==='demo-read'?'R1>':'R1#','observer and admin SSH prompts reflect their roles');
    if(course.id==='switching'&&c.line==='ping 192.0.2.20'){
     const links=new Set(e.trace.filter(t=>t.id>before&&t.action==='tx'&&t.protocol==='ICMP').map(t=>t.link));
     if(step.title==='전체 묶음 단절과 우회'){assert.ok(links.has('l3')&&links.has('l4'));assert.ok(!links.has('l1')&&!links.has('l2'));}
     else{assert.ok(links.has('l1')||links.has('l2'));if(step.title==='멤버 하나 단절'){assert.ok(links.has('l2'));assert.ok(!links.has('l1'));}}
    }
    assert.equal(e.pausedReason,'');
   }
   if(course.id==='addressing'&&step.title==='DHCP 중지와 임대 만료')assert.equal(e.node('n1').interfaces[0].address,'');
   if(course.id==='qos'&&step.title==='가중 큐와 속도 제한 설정')assert.ok(e.trace.some(t=>t.detail.includes('policing 토큰 부족')));
  }
  if(course.id==='transport')assert.ok([...e.jobs.values()].some(j=>j.type==='bulk'&&j.retransmissions>0));
  assert.ok(e.processed<10000);console.log(`OK ${course.id}: ${course.steps.length} steps, ${e.processed} events`);
 }catch(error){failures.push(error.message);console.error('FAIL '+error.message);}
}
const one=courseProject('monitoring'),two=courseProject('monitoring');one.nodes[0].name='CHANGED';assert.notEqual(one.nodes[0].name,two.nodes[0].name);assert.throws(()=>courseProject('missing'));
assert.match(OPERATIONS_COURSES.find(c=>c.id==='ssh').steps[1].check,/admin.*R1#.*observer.*R1>/,'SSH guide states both actual role prompts');
for(const version of ['2.0.0-rc.1','2.0.0-rc.2','2.0.0-rc.3']){const legacy=courseProject('ssh');legacy.engine=version;const expected=structuredClone(legacy);expected.engine=VERSION;assert.deepEqual(validateProject(legacy),expected);}
if(failures.length)throw Error(failures.length+' course failures');
console.log(`Course checks passed: ${OPERATIONS_COURSES.length} courses, ${steps} steps, ${commands} commands; real engine output, auth prompts, target scope, drops, expiry, bounded replay and fresh scenarios.`);
