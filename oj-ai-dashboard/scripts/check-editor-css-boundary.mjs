import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import postcss from '../resources/plate/whole-editor/node_modules/postcss/lib/postcss.mjs';
import {scopeEditorCss} from '../resources/plate/whole-editor/scope-editor-css.mjs';

const sample=scopeEditorCss(':root,:host{--test:1}html,body{margin:0}a{color:inherit;text-decoration:inherit}.item::before{content:"a,b"}.x:is(.a,.b){display:flex}@keyframes pulse{0%{opacity:0}to{opacity:1}}');
const sampleTree=postcss.parse(sample),keyframes=[];
sampleTree.walkRules(rule=>{
  if(rule.parent.type==='atrule'&&rule.parent.name==='keyframes'){keyframes.push(rule.selector);return;}
  assert.ok(rule.selector.includes('.hws-editor-scope'),rule.selector);
});
assert.deepEqual(keyframes,['0%','to']);
assert.ok(sample.includes('.item:where(.hws-editor-scope, .hws-editor-scope *)::before'));
assert.ok(sample.includes('content:"a,b"'));
const output=await readFile(new URL('../resources/assets/builder/plate-template-builder.css',import.meta.url),'utf8');
let scoped=0;
const outside=[];
postcss.parse(output).walkRules(rule=>{
  for(let p=rule.parent;p;p=p.parent)if(p.type==='atrule'&&/keyframes$/i.test(p.name))return;
  for(const selector of postcss.list.comma(rule.selector))if(!selector.includes('.hws-editor-scope'))outside.push(selector);
  scoped++;
});
assert.deepEqual(outside,[],'Every generated editor selector must be scoped');
assert.ok(scoped>1000,'Check the real complete compiled editor stylesheet, not a stub');
const source=await readFile(new URL('../resources/plate/whole-editor/src/lib/editor-scope.ts',import.meta.url),'utf8');
assert.ok(source.includes('ojai-plate-portals')&&source.includes('excalidraw-modal-container'));
console.log(`Editor CSS boundary passed: ${scoped} compiled rules scoped; root resets, pseudo-elements, selector commas and keyframes preserved.`);
