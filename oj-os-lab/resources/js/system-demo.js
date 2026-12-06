export function systemDemo(input=21){
    if(!Number.isInteger(input)||input<0||input>9999)throw new Error('입력값은 0~9999 정수입니다.');
    return {id:'computer-flow',title:'입력에서 출력까지',category:'컴퓨터 전체',goal:'입력한 수가 메모리·CPU·통신·저장장치를 거쳐 두 배의 결과로 출력됩니다.',objective:'complete',config:{scheduler:'RR',quantum:3,contextCost:1,frames:6,ioLatency:3},mailboxes:{messages:{capacity:4}},files:[{path:'/home/student/input.txt',content:String(input)}],processes:[
        {name:'입력 전달',code:[{op:'set',variable:'input',value:input},{op:'mem',address:0,write:true,value:'$input'},{op:'send',name:'messages',data:'$input'},{op:'exit'}]},
        {name:'계산·저장·출력',code:[{op:'receive',name:'messages',result:'received'},{op:'mem',address:0,write:true,value:'$received'},{op:'set',variable:'result',value:'$received'},{op:'cpu',ticks:3},{op:'add',variable:'result',value:'$received'},{op:'mem',address:256,write:true,value:'$result'},{op:'open',path:'/home/student/result.txt',mode:'write',result:'fd'},{op:'write',fd:'$fd',data:'$result'},{op:'fsync',fd:'$fd'},{op:'close',fd:'$fd'},{op:'print',value:'$result'},{op:'exit'}]},
        {name:'자료 읽기',code:[{op:'open',path:'/home/student/input.txt',result:'fd'},{op:'read',fd:'$fd',length:64,result:'data'},{op:'cpu',ticks:2},{op:'close',fd:'$fd'},{op:'exit'}]}
    ],checks:[{type:'file',path:'/home/student/result.txt',value:String(input*2)},{type:'finished',name:'계산·저장·출력'},{type:'no-deadlock'}]};
}
