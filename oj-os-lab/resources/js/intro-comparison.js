import {IntroSession} from './intro-model.js?v=1.1.0-rc.2';

const clone=value=>structuredClone(value);
const settings=value=>{
    if(!value||typeof value!=='object'||Array.isArray(value)||Object.keys(value).some(key=>!['values','operations','cursor','groupings','expressions','selected','variables'].includes(key)))throw new Error('수식 비교 저장 형식이 올바르지 않습니다.');
    return value;
};
const integer=(value,max)=>{if(!Number.isSafeInteger(value)||value<0||value>max)throw new Error('비교 학습 단계 범위가 올바르지 않습니다.');return value;};
function comparisonGroupings(value){
    if(!Array.isArray(value)||value.length!==2||![0,1].every(index=>Object.hasOwn(value,index)&&typeof value[index]==='string')||!['left/right','none/left','none/right'].includes(value.join('/')))throw new Error('괄호 비교의 두 식이 올바르지 않습니다.');
    return clone(value);
}
export function sameIntroVariables(left,right){
    if(Object.hasOwn(left,'variables')!==Object.hasOwn(right,'variables'))return false;
    const entries=value=>Object.keys(value.variables).sort().map(key=>[key,value.variables[key]]);
    return !Object.hasOwn(left,'variables')||JSON.stringify(entries(left))===JSON.stringify(entries(right));
}

/** Two independent reducers observed at the same conceptual stage. */
export class IntroComparison {
    #left;#right;#cursor=0;#end;#config;#stepLimit=256;
    constructor(options={}){
        const value=settings(options);
        if(Object.hasOwn(value,'expressions')){
            if(['values','operations','groupings'].some(key=>Object.hasOwn(value,key))||!Array.isArray(value.expressions)||value.expressions.length!==2||![0,1].every(index=>Object.hasOwn(value.expressions,index)&&typeof value.expressions[index]==='string'))throw new Error('비교할 수식 두 개를 입력하세요.');
            const selected=Object.hasOwn(value,'selected')?value.selected:'left';if(!['left','right'].includes(selected))throw new Error('선택한 수식이 올바르지 않습니다.');
            const variables=Object.hasOwn(value,'variables')?{variables:value.variables}:{};
            this.#left=new IntroSession({example:'flow',expression:value.expressions[0],...variables});this.#right=new IntroSession({example:'flow',expression:value.expressions[1],...variables});
            const normalized=this.#left.export();this.#config={expressions:[normalized.expression,this.#right.export().expression],selected,...(Object.hasOwn(normalized,'variables')?{variables:normalized.variables}:{})};
        }else{
            if(Object.hasOwn(value,'selected')||Object.hasOwn(value,'variables'))throw new Error('변수와 선택 패널은 자유 수식 비교에서만 저장합니다.');
            const config={example:'flow',...(Object.hasOwn(value,'values')?{values:value.values}:{}),...(Object.hasOwn(value,'operations')?{operations:value.operations}:{})},groupings=comparisonGroupings(Object.hasOwn(value,'groupings')?value.groupings:['left','right']);
            this.#left=new IntroSession({...config,grouping:groupings[0]});this.#right=new IntroSession({...config,grouping:groupings[1]});
            const normalized=this.#left.export();this.#config={values:normalized.values,operations:normalized.operations,...(Object.hasOwn(value,'groupings')?{groupings}:{})};
        }
        const left=this.#left.view(),right=this.#right.view();this.#stepLimit=left.definition.extendedMode||right.definition.extendedMode?2048:256;this.#end=Math.max(left.end,right.end);this.goto(Object.hasOwn(value,'cursor')?value.cursor:0);
    }
    view(){return {left:this.#left.view(),right:this.#right.view(),cursor:this.#cursor,end:this.#end,...(this.#config.expressions?{selected:this.#config.selected}:{})};}
    select(branch){if(!['left','right'].includes(branch))throw new Error('선택한 수식이 올바르지 않습니다.');if(this.#config.expressions)this.#config.selected=branch;return this.view();}
    goto(cursor){
        integer(cursor,this.#end);this.#cursor=cursor;
        this.#left.goto(Math.min(cursor,this.#left.view().end));this.#right.goto(Math.min(cursor,this.#right.view().end));
        return this.view();
    }
    previous(){return this.goto(Math.max(0,this.#cursor-1));}
    step(count=1){integer(count,this.#stepLimit);return this.goto(Math.min(this.#end,this.#cursor+count));}
    export(){return clone({...this.#config,cursor:this.#cursor});}
    static load(value){settings(value);const required=Object.hasOwn(value,'expressions')?['expressions','cursor','selected']:['values','operations','cursor'];if(!required.every(key=>Object.hasOwn(value,key)))throw new Error('수식 비교 저장 형식이 올바르지 않습니다.');return new IntroComparison(value);}
}

export function loadIntroState(project,currentIntro,currentComparison=null){
    if(!project)return {intro:currentIntro,comparison:currentComparison};
    const intro=project.intro?IntroSession.load(project.intro):currentIntro;
    if(!Object.hasOwn(project,'introComparison'))return {intro,comparison:null};
    if(project.intro?.example!=='flow')throw new Error('괄호 비교에는 전체 흐름 설정이 필요합니다.');
    const comparison=IntroComparison.load(project.introComparison),single=intro.export(),config=comparison.export(),views=comparison.view();
    if(config.expressions){const chosen=views[config.selected];if(single.expression!==chosen.definition.expression||single.cursor!==chosen.cursor||!sameIntroVariables(single,config))throw new Error('비교할 수식·변수·선택 패널·단계가 일치하지 않습니다.');return {intro,comparison};}
    const chosen=[views.left,views.right].find(view=>view.definition.grouping===single.grouping);
    if(!chosen||JSON.stringify(single.values)!==JSON.stringify(config.values)||JSON.stringify(single.operations)!==JSON.stringify(config.operations)||single.cursor!==chosen.cursor)throw new Error('괄호 비교의 입력·연산·단계가 일치하지 않습니다.');
    return {intro,comparison};
}
