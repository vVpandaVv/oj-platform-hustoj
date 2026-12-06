import test from 'node:test';
import assert from 'node:assert/strict';
import {BeginnerMotion} from '../resources/js/scene-motion.js';

const nextTurn=()=>new Promise(resolve=>setImmediate(resolve));
const box=(left=0,top=0,width=40,height=24)=>({left,top,width,height,right:left+width,bottom:top+height});
const dataName=name=>name.slice(5).replace(/-([a-z])/g,(_,letter)=>letter.toUpperCase());

// Only the DOM surface consumed by the controller is implemented. Animations
// stay pending until the test completes them, including after cancellation.
class Element {
    constructor(document,tag='div',attrs={},rect=box()){
        this.ownerDocument=document;this.tagName=tag;this.attrs=new Map();this.dataset={};this.children=[];this.parentElement=null;this.rect=rect;this.style={};this.className='';this.hidden=false;
        this.classList={add:(...names)=>{this.className=[...new Set([...this.className.split(' ').filter(Boolean),...names])].join(' ');},remove:(...names)=>{this.className=this.className.split(' ').filter(name=>!names.includes(name)).join(' ');}};
        for(const [name,value] of Object.entries(attrs))this.setAttribute(name,value);
        if(document.animationAPI)this.animate=(frames,options)=>document.animate(this,frames,options);
    }
    get isConnected(){return Boolean(this.connectedRoot||this.parentElement?.isConnected);}
    setAttribute(name,value){this.attrs.set(name,String(value));if(name.startsWith('data-'))this.dataset[dataName(name)]=String(value);}
    getAttribute(name){return this.attrs.get(name)??null;}
    hasAttribute(name){return this.attrs.has(name);}
    removeAttribute(name){this.attrs.delete(name);if(name.startsWith('data-'))delete this.dataset[dataName(name)];}
    matches(selector){return selector.startsWith('.')?this.className.split(' ').includes(selector.slice(1)):this.attrs.has(selector.slice(1,-1));}
    querySelectorAll(selector){return this.children.flatMap(child=>[...(child.matches(selector)?[child]:[]),...child.querySelectorAll(selector)]);}
    closest(selector){for(let node=this;node;node=node.parentElement)if(node.matches(selector))return node;return null;}
    append(child){child.remove();child.parentElement=this;this.children.push(child);}
    remove(){if(this.parentElement){this.parentElement.children=this.parentElement.children.filter(child=>child!==this);this.parentElement=null;}}
    getBoundingClientRect(){return this.rect;}
    getClientRects(){for(let node=this;node;node=node.parentElement)if(node.hidden)return [];return this.isConnected?[this.rect]:[];}
    cloneNode(deep){const copy=new Element(this.ownerDocument,this.tagName,Object.fromEntries(this.attrs),{...this.rect});copy.className=this.className;copy.style={...this.style};if(deep)for(const child of this.children)copy.append(child.cloneNode(true));return copy;}
}

function harness(t,{reduced=false,animationAPI=true}={}){
    const calls=[],listeners=new Set(),media={matches:reduced,addEventListener:(_,listener)=>listeners.add(listener),removeEventListener:(_,listener)=>listeners.delete(listener)};
    const previous=Object.getOwnPropertyDescriptor(globalThis,'matchMedia');
    Object.defineProperty(globalThis,'matchMedia',{configurable:true,value:()=>media});
    const document={animationAPI,createElement:tag=>new Element(document,tag,{},box(20,30,500,300)),animate(flight,frames,options){
        let resolve,reject;const finished=new Promise((yes,no)=>{resolve=yes;reject=no;});
        const record={flight,frames,options,resolve,reject,cancelled:0};
        const animation={finished,cancel(){record.cancelled++;}};record.animation=animation;calls.push(record);return animation;
    }};
    const workspace=new Element(document);workspace.connectedRoot=true;
    const makeScene=({key='cpu:4',branch='a',hidden=false,specs=[{id:'task',from:'ready',to:'cpu',order:0}]}={})=>{
        const branchElement=new Element(document,'section',{'data-branch':branch});branchElement.hidden=hidden;workspace.append(branchElement);
        const scene=new Element(document,'section',{'data-beginner-scene':'','data-scene-key':key});branchElement.append(scene);
        const plans=specs.map(spec=>{
            const source=new Element(document,'div',{'data-scene-source':spec.from},spec.source??box(40,60,120,80));
            const target=new Element(document,'div',{'data-scene-target':spec.to},spec.target??box(280,180,80,60));
            const token=new Element(document,'div',{'data-scene-token':spec.id,'data-from':spec.from,'data-to':spec.to,'data-motion-order':spec.order??0},spec.token??box(0,0,28,18));
            const final=new Element(document,'div',{'data-scene-final':spec.id});
            for(const element of [source,target,token,final])scene.append(element);
            return {source,target,token,final};
        });
        return {scene,branchElement,plans};
    };
    const motion=new BeginnerMotion(workspace);
    t.after(async()=>{motion.destroy();for(const call of calls)call.resolve();await nextTurn();if(previous)Object.defineProperty(globalThis,'matchMedia',previous);else delete globalThis.matchMedia;});
    return {workspace,makeScene,motion,calls,media,listeners};
}

const visibleFinal=plan=>!plan.final.hasAttribute('data-scene-hidden');
const overlays=scene=>scene.querySelectorAll('.osv-motion-overlay');

test('a flight starts at the measured source center and ends at the measured target center',async t=>{
    const h=harness(t),{scene,plans:[plan]}=h.makeScene();
    const done=h.motion.show(h.workspace,{animate:true});
    assert.equal(h.calls.length,1);const {flight,frames}=h.calls[0];
    assert.deepEqual(frames,[{transform:'translate(0px, 0px)',opacity:1},{transform:'translate(220px, 110px)',opacity:1}]);
    assert.equal(Number.parseFloat(flight.style.left)+20+Number.parseFloat(flight.style.width)/2,100);
    assert.equal(Number.parseFloat(flight.style.top)+30+Number.parseFloat(flight.style.height)/2,100);
    assert.equal(flight.getAttribute('aria-hidden'),'true');assert.ok(flight.hasAttribute('inert'));assert.equal(flight.tabIndex,-1);
    assert.ok(plan.token.hasAttribute('data-scene-hidden'));assert.equal(visibleFinal(plan),false);
    h.calls[0].resolve();await done;
    assert.equal(scene.dataset.motionState,'finished');assert.equal(overlays(scene).length,0);assert.equal(flight.isConnected,false);
    assert.equal(visibleFinal(plan),true);assert.ok(plan.token.hasAttribute('data-scene-departed'));assert.equal(plan.token.hasAttribute('data-scene-hidden'),false);
});

test('eviction finishes before a later load begins, regardless of token DOM order',async t=>{
    const h=harness(t),{scene,plans:[load,evict]}=h.makeScene({key:'memory:9',specs:[{id:'load',from:'incoming',to:'frame',order:1},{id:'evict',from:'old-frame',to:'disk',order:0}]});
    const done=h.motion.show(h.workspace,{animate:true});
    assert.equal(h.calls.length,1);assert.equal(h.calls[0].flight.dataset.from,'old-frame');
    assert.equal(visibleFinal(load),false);assert.equal(visibleFinal(evict),false);
    h.calls[0].resolve();await nextTurn();
    assert.equal(h.calls.length,2);assert.equal(h.calls[1].flight.dataset.from,'incoming');
    assert.equal(h.calls[0].flight.isConnected,false);assert.equal(visibleFinal(evict),true);assert.equal(visibleFinal(load),false);
    h.calls[1].resolve();await done;
    assert.equal(visibleFinal(load),true);assert.equal(overlays(scene).length,0);
});

test('the same scene key survives a DOM rerender without restarting and supports explicit replay',async t=>{
    const h=harness(t),first=h.makeScene();
    const original=h.motion.show(h.workspace,{animate:true});h.calls[0].resolve();await original;
    first.branchElement.remove();const rerendered=h.makeScene();
    await h.motion.show(h.workspace,{animate:true});
    assert.equal(h.calls.length,1);assert.equal(rerendered.scene.dataset.motionState,'static');assert.equal(visibleFinal(rerendered.plans[0]),true);
    const replay=h.motion.show(h.workspace,{force:true});
    assert.equal(h.calls.length,2);assert.equal(rerendered.scene.dataset.motionState,'running');
    h.calls[1].resolve();await replay;assert.equal(rerendered.scene.dataset.motionState,'finished');
});

test('cancel restores final content immediately and a late old promise cannot damage a new run',async t=>{
    const h=harness(t),{scene,plans:[plan]}=h.makeScene();
    const oldDone=h.motion.show(h.workspace,{animate:true}),old=h.calls[0];
    h.motion.cancel();
    assert.equal(old.cancelled,1);assert.equal(scene.dataset.motionState,'cancelled');assert.equal(overlays(scene).length,0);
    assert.equal(visibleFinal(plan),true);assert.equal(plan.token.hasAttribute('data-scene-hidden'),false);
    const newDone=h.motion.show(h.workspace,{force:true}),current=h.calls[1];
    assert.equal(scene.dataset.motionState,'running');assert.equal(visibleFinal(plan),false);
    old.resolve();await oldDone;
    assert.equal(scene.dataset.motionState,'running');assert.equal(overlays(scene).length,1);assert.equal(h.motion.active.length,1);
    assert.equal(current.flight.isConnected,true);assert.equal(visibleFinal(plan),false);
    current.resolve();await newDone;
    assert.equal(overlays(scene).length,0);assert.equal(h.motion.active.length,0);assert.equal(visibleFinal(plan),true);
});

test('reduced motion exposes static final content and changing the preference cancels active movement',async t=>{
    const h=harness(t,{reduced:true}),{scene,plans:[plan]}=h.makeScene();
    await h.motion.show(h.workspace,{animate:true,force:true});
    assert.equal(h.calls.length,0);assert.equal(scene.dataset.motionState,'reduced');assert.equal(visibleFinal(plan),true);
    h.media.matches=false;const done=h.motion.show(h.workspace,{force:true});
    assert.equal(h.calls.length,1);h.media.matches=true;for(const listener of h.listeners)listener({matches:true});
    assert.equal(h.calls[0].cancelled,1);assert.equal(overlays(scene).length,0);assert.equal(visibleFinal(plan),true);
    h.calls[0].resolve();await done;assert.equal(scene.dataset.motionState,'cancelled');
});

test('hidden comparison branches never animate and explicit branch replay does not animate its visible peer',async t=>{
    const h=harness(t),a=h.makeScene({branch:'a'}),b=h.makeScene({branch:'b',hidden:true});
    const done=h.motion.show(h.workspace,{animate:true});
    assert.equal(h.calls.length,1);assert.equal(a.scene.dataset.motionState,'running');assert.equal(b.scene.dataset.motionState,'static');
    assert.equal(overlays(b.scene).length,0);assert.equal(visibleFinal(b.plans[0]),true);
    h.calls[0].resolve();await done;
    await h.motion.show(h.workspace,{force:true,branch:'b'});
    assert.equal(h.calls.length,1);assert.equal(a.scene.dataset.motionState,'static');assert.equal(b.scene.dataset.motionState,'static');
});

test('without the Web Animations API all steps settle visibly and leave no overlays or hidden tokens',async t=>{
    const h=harness(t,{animationAPI:false}),{scene,plans}=h.makeScene({specs:[{id:'evict',from:'frame',to:'disk',order:0},{id:'load',from:'input',to:'ram',order:1}]});
    await h.motion.show(h.workspace,{animate:true});
    assert.equal(h.calls.length,0);assert.equal(h.motion.active.length,0);assert.equal(overlays(scene).length,0);assert.equal(scene.dataset.motionState,'finished');
    for(const plan of plans){assert.equal(visibleFinal(plan),true);assert.ok(plan.token.hasAttribute('data-scene-departed'));assert.equal(plan.token.hasAttribute('data-scene-hidden'),false);}
});

test('missing or invisible endpoints produce static content instead of fabricated movement',async t=>{
    const h=harness(t),{scene,plans:[plan]}=h.makeScene();plan.target.remove();
    await h.motion.show(h.workspace,{animate:true});
    assert.equal(h.calls.length,0);assert.equal(scene.dataset.motionState,'static');assert.equal(visibleFinal(plan),true);
    scene.dataset.sceneKey='cpu:5';scene.append(plan.target);plan.source.hidden=true;
    await h.motion.show(h.workspace,{animate:true});
    assert.equal(h.calls.length,0);assert.equal(overlays(scene).length,0);assert.equal(visibleFinal(plan),true);
});
