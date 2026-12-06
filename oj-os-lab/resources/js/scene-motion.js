import {playbackTiming} from './playback.js?v=1.1.0-rc.2';
// Presentation-only motion. No kernel commands, clocks, or saved state are changed here.
export function sceneTiming(speed=1){
    return playbackTiming(speed);
}

const nodes=(root,selector)=>Array.from(root.querySelectorAll(selector));
const visible=element=>element.isConnected!==false&&element.getClientRects().length>0;

export class BeginnerMotion {
    constructor(root){
        this.root=root;this.generation=0;this.active=[];this.lastKeys=new Map();this.finished=Promise.resolve();
        this.media=typeof matchMedia==='function'?matchMedia('(prefers-reduced-motion: reduce)'):null;
        this.onResize=()=>this.cancel();this.onPreference=()=>{if(this.media?.matches)this.cancel();};
        globalThis.addEventListener?.('resize',this.onResize);
        this.media?.addEventListener?.('change',this.onPreference);
    }
    settle(scene,state='finished'){
        for(const element of nodes(scene,'[data-scene-hidden]'))element.removeAttribute('data-scene-hidden');
        for(const token of nodes(scene,'[data-scene-token]'))token.setAttribute('data-scene-departed','');
        scene.dataset.motionState=state;
    }
    cancel(){
        this.generation++;
        for(const run of this.active){for(const animation of run.animations)animation.cancel();run.overlay.remove();this.settle(run.scene,'cancelled');}
        this.active=[];
    }
    reset(){this.cancel();this.lastKeys.clear();}
    destroy(){this.reset();globalThis.removeEventListener?.('resize',this.onResize);this.media?.removeEventListener?.('change',this.onPreference);}
    show(workspace,{animate=false,force=false,speed=1,branch=null}={}){
        this.cancel();const generation=this.generation,scenes=nodes(workspace,'[data-beginner-scene]');
        const work=[];
        for(const scene of scenes){
            const sceneBranch=scene.closest('[data-branch]')?.dataset.branch??'a',key=scene.dataset.sceneKey;
            const changed=this.lastKeys.get(sceneBranch)!==key;
            this.lastKeys.set(sceneBranch,key);
            const eligible=(animate&&changed||force)&&(branch===null||branch===sceneBranch)&&visible(scene);
            if(!eligible||this.media?.matches){this.settle(scene,this.media?.matches?'reduced':'static');continue;}
            work.push(this.play(scene,generation,sceneTiming(speed).duration));
        }
        this.finished=Promise.all(work).then(()=>undefined);
        return this.finished;
    }
    async play(scene,generation,duration){
        const tokens=nodes(scene,'[data-scene-token]');
        const sources=nodes(scene,'[data-scene-source]'),targets=nodes(scene,'[data-scene-target]');
        const plans=tokens.map(token=>({token,source:sources.find(node=>node.dataset.sceneSource===token.dataset.from),target:targets.find(node=>node.dataset.sceneTarget===token.dataset.to),order:Number(token.dataset.motionOrder)||0})).filter(plan=>plan.source&&plan.target&&visible(plan.source)&&visible(plan.target));
        if(!plans.length){this.settle(scene,'static');return;}
        const overlay=scene.ownerDocument.createElement('div');overlay.className='osv-motion-overlay';overlay.setAttribute('aria-hidden','true');overlay.setAttribute('inert','');scene.append(overlay);
        const run={scene,overlay,animations:[]};this.active.push(run);scene.dataset.motionState='running';
        for(const token of tokens)token.removeAttribute('data-scene-departed');
        const finals=nodes(scene,'[data-scene-final]');
        for(const final of finals)if(plans.some(plan=>plan.token.dataset.sceneToken===final.dataset.sceneFinal))final.setAttribute('data-scene-hidden','');
        const orders=[...new Set(plans.map(plan=>plan.order))].sort((a,b)=>a-b);
        try{
            for(const order of orders){
                if(generation!==this.generation)return;
                await Promise.all(plans.filter(plan=>plan.order===order).map(async plan=>{
                    const source=plan.source.getBoundingClientRect(),target=plan.target.getBoundingClientRect(),base=overlay.getBoundingClientRect();
                    const tokenBox=plan.token.getBoundingClientRect(),width=tokenBox.width||Math.min(source.width,target.width),height=tokenBox.height||Math.min(source.height,target.height);
                    const flight=plan.token.cloneNode(true);flight.classList.remove('is-motion-hidden');flight.removeAttribute('data-scene-hidden');flight.removeAttribute('data-scene-departed');flight.removeAttribute('data-scene-token');
                    for(const item of nodes(flight,'[data-scene-hidden]'))item.removeAttribute('data-scene-hidden');
                    for(const mark of nodes(flight,'.osv-scene-mark'))mark.textContent=({dispatch:'CPU로 이동',evict:'RAM 밖으로 이동','zero-fill':'빈 프레임에 준비','swap-in':'프레임으로 반입',load:'프레임으로 반입'})[plan.token.dataset.motion]??'이동 중';
                    flight.classList.add('osv-motion-flight');flight.setAttribute('aria-hidden','true');flight.setAttribute('inert','');flight.tabIndex=-1;
                    Object.assign(flight.style,{left:`${source.left+source.width/2-base.left-width/2}px`,top:`${source.top+source.height/2-base.top-height/2}px`,width:`${width}px`,height:`${height}px`});
                    overlay.append(flight);plan.token.setAttribute('data-scene-hidden','');
                    const dx=target.left+target.width/2-source.left-source.width/2,dy=target.top+target.height/2-source.top-source.height/2;
                    if(typeof flight.animate!=='function'){flight.remove();return;}
                    const animation=flight.animate([{transform:'translate(0px, 0px)',opacity:1},{transform:`translate(${dx}px, ${dy}px)`,opacity:1}],{duration,easing:'cubic-bezier(.25,.1,.25,1)',fill:'forwards'});
                    run.animations.push(animation);
                    await animation.finished.catch(()=>undefined);
                    if(generation!==this.generation)return;
                    plan.token.removeAttribute('data-scene-hidden');plan.token.setAttribute('data-scene-departed','');
                    for(const final of finals)if(final.dataset.sceneFinal===plan.token.dataset.sceneToken)final.removeAttribute('data-scene-hidden');
                    flight.remove();
                }));
            }
        } finally {
            overlay.remove();this.active=this.active.filter(item=>item!==run);
            if(generation===this.generation)this.settle(scene,'finished');
        }
    }
}
