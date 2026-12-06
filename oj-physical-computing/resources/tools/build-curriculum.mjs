import {readFile,writeFile,readdir,mkdir} from 'node:fs/promises';
import {resolve,dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {createHash} from 'node:crypto';
const here=dirname(fileURLToPath(import.meta.url)),root=resolve(here,'../../..'),items=[];
const decode=s=>s.replaceAll('&quot;','"').replaceAll('&apos;',"'").replaceAll('&lt;','<').replaceAll('&gt;','>').replaceAll('&amp;','&');
for(const subject of ['microbit','arduino']){
 const folder=resolve(root,'readcontents-content',subject+'-physical-computing/chapters');
 for(const file of (await readdir(folder)).filter(f=>f.endsWith('.xml')).sort()){
  const xml=await readFile(resolve(folder,file),'utf8'),chapter=decode(xml.match(/<chapter[^>]*title="([^"]*)"/)[1]);
  for(const m of xml.matchAll(/<lesson\s+id="([^"]+)"\s+title="([^"]+)"[^>]*>([\s\S]*?)<\/lesson>/g)){
   const codes=[...m[3].matchAll(subject==='arduino'?/<code lang="cpp" sketch="true">([\s\S]*?)<\/code>/g:/<code lang="typescript">([\s\S]*?)<\/code>/g)].map(x=>decode(x[1].replace(/^\s*<!\[CDATA\[([\s\S]*?)\]\]>\s*$/,'$1')).trim());
   const i2cDevices=/^arduino-(16-(02|03|04)|21-03)$/.test(m[1])?[{address:72,label:'TMP102',model:'tmp102',registers:[25,0,96,160,75,0,80,0].map((value,register)=>({register,value,writable:register>=2}))}]:[];
   items.push({i2cDevices,id:m[1],board:subject==='arduino'?'arduino-uno':'microbit',chapter:Number(file.slice(0,2)),chapterTitle:chapter,title:decode(m[2]),codes,prompt:decode(m[3].replace(/<code[\s\S]*?<\/code>/g,'').replace(/<[^>]*>/g,' ').replace(/\s+/g,' ').trim()).slice(0,1800),sourceSha256:createHash('sha256').update(m[3]).digest('hex'),activity:codes.length?'code':'analysis'});
  }
 }
}
const output=JSON.stringify({schema:'oj-physical-curriculum/1',source:'읽기자료 2026-11-19',items},null,2)+'\n',target=resolve(here,'../curriculum/catalog.json');await mkdir(dirname(target),{recursive:true});
if(process.argv.includes('--check')){if(await readFile(target,'utf8')!==output)throw Error('Curriculum catalog is stale.');}else await writeFile(target,output,'utf8');
console.log('Curriculum catalog: '+items.length+' lessons, '+items.reduce((n,i)=>n+i.codes.length,0)+' code examples.');
