import {labels,compile} from './programs.js?v=1.1.0-rc.2';
import {copyProgram} from './scenarios.js?v=1.1.0-rc.2';
import {clone} from './algorithms.js?v=1.1.0-rc.2';
export function shellTokens(line){
    const tokens=[];let current='',quote=null,started=false;
    for(let i=0;i<line.length;i++){
        const ch=line[i];if(quote){if(ch===quote)quote=null;else if(ch==='\\'&&quote==='"'&&i+1<line.length)current+=line[++i];else current+=ch;started=true;continue;}
        if(ch==='"'||ch==="'"){quote=ch;started=true;continue;}
        if(/\s/.test(ch)){if(started){tokens.push(current);current='';started=false;}continue;}
        if('|>&'.includes(ch)){if(started){tokens.push(current);current='';started=false;}if(ch==='>'&&line[i+1]==='>'){tokens.push('>>');i++;}else tokens.push(ch);continue;}
        if('`;'.includes(ch)||ch==='$'&&line[i+1]==='(')throw new Error('명령 치환·외부 셸 문법은 지원하지 않습니다.');current+=ch;started=true;
    }
    if(quote)throw new Error('따옴표를 닫아 주세요.');if(started)tokens.push(current);return tokens;
}
function cat(path){return labels([
    ...(path?[{op:'open',path,result:'input'}]:[{op:'set',variable:'input',value:0}]),
    {op:'label',name:'read'},{op:'read',fd:'$input',length:64,result:'chunk'},{op:'branch',left:'$chunk',compare:'==',right:-1,target:'error'},{op:'length',value:'$chunk',variable:'n'},{op:'branch',left:'$n',compare:'==',right:0,target:'done'},{op:'set',variable:'offset',value:0},
    {op:'label',name:'write'},{op:'slice',value:'$chunk',start:'$offset',variable:'part'},{op:'write',fd:1,data:'$part',result:'written'},{op:'branch',left:'$written',compare:'<=',right:0,target:'error'},{op:'add',variable:'offset',value:'$written'},{op:'branch',left:'$offset',compare:'<',right:'$n',target:'write'},{op:'jump',target:'read'},
    {op:'label',name:'done'},...(path?[{op:'close',fd:'$input'}]:[]),{op:'exit',code:0},{op:'label',name:'error'},{op:'exit',code:1}
]);}
function echo(data){return labels([{op:'set',variable:'chunk',value:data},{op:'length',value:'$chunk',variable:'n'},{op:'set',variable:'offset',value:0},{op:'label',name:'write'},{op:'slice',value:'$chunk',start:'$offset',variable:'part'},{op:'write',fd:1,data:'$part',result:'written'},{op:'branch',left:'$written',compare:'<=',right:0,target:'done'},{op:'add',variable:'offset',value:'$written'},{op:'branch',left:'$offset',compare:'<',right:'$n',target:'write'},{op:'label',name:'done'},{op:'exit',code:0}]);}
function commandCode(args){const [cmd,...a]=args;
    if(cmd==='cat')return cat(a[0]);
    if(cmd==='echo')return echo(a.join(' ')+'\n');
    if(cmd==='cp'){if(a.length!==2)throw new Error('cp 원본 목적지 형식으로 입력하세요.');const code=clone(copyProgram);code[0].path=a[0];code[1].path=a[1];return code;}
    if(cmd==='ls')return [{op:'list',path:a[0]??'.'}];
    if(cmd==='cd')return [{op:'cd',path:a[0]??'/home/student'}];
    if(cmd==='mkdir')return [{op:'mkdir',path:a[0]}];
    if(cmd==='rm')return [{op:'unlink',path:a[0]}];
    if(cmd==='chmod')return [{op:'chmod',path:a[1],mode:parseInt(a[0],8)}];
    if(cmd==='touch')return [{op:'open',path:a[0],mode:'append',result:'fd'},{op:'close',fd:'$fd'}];
    if(['ps','jobs','pwd'].includes(cmd))return [{op:cmd}];
    return compile(args.join(' '));
}
export function parseShell(line){
    const tokens=shellTokens(line);let background=false;if(tokens.at(-1)==='&'){tokens.pop();background=true;}if(tokens.includes('&'))throw new Error('&는 명령 끝에서만 사용합니다.');
    const parts=[[]];for(const token of tokens){if(token==='|'){if(!parts.at(-1).length)throw new Error('파이프 양쪽 명령이 필요합니다.');parts.push([]);}else parts.at(-1).push(token);}
    if(parts.length>8)throw new Error('파이프는 최대 8개 작업입니다.');
    const commands=parts.map(args=>{
        if(!args.length)throw new Error('빈 명령입니다.');let redirect=null;
        const i=args.findIndex(a=>a==='>'||a==='>>');if(i>=0){if(i!==args.length-2)throw new Error('리다이렉션 뒤에 파일 경로를 입력하세요.');redirect={path:args[i+1],mode:args[i]==='>>'?'append':'write'};args=args.slice(0,i);}
        let code=commandCode(args);
        if(redirect){const prelude=[{op:'open',path:redirect.path,mode:redirect.mode,result:'redirect'},{op:'dup2',fd:'$redirect',targetFd:1},{op:'close',fd:'$redirect'}];code=[...prelude,...code.map(op=>['branch','jump'].includes(op.op)?{...op,target:op.target+prelude.length}:op)];}
        return {name:args.join(' ').slice(0,60),code};
    });return {commands,background};
}
