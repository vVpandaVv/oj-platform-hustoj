import {spawn} from 'node:child_process';
import {mkdtemp,writeFile,readFile,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve,dirname,basename} from 'node:path';
import {createHash} from 'node:crypto';
import {loadUnoHex} from './runtime.mjs';

export function unoProject(value) {
  if(!value||value.board!=='arduino-uno'||typeof value.name!=='string'||!value.name.trim()||value.name.length>120||!value.files||Object.keys(value.files).join()!=='sketch.ino'||typeof value.files['sketch.ino']!=='string'||Buffer.byteLength(value.files['sketch.ino'])>131072||value.files['sketch.ino'].includes('\0'))throw new TypeError('Invalid Uno project.');
  return {name:value.name,board:'arduino-uno',files:{'sketch.ino':value.files['sketch.ino']}};
}
export const unoHash = project => createHash('sha256').update(JSON.stringify(unoProject(project))).digest('hex');
export async function compileUno(raw,options={}) {
  const project=unoProject(raw),folder=await mkdtemp(join(tmpdir(),'oj-uno-')),sketch=join(folder,'sketch');
  const cli=options.cli||process.env.ARDUINO_CLI||'/opt/arduino/arduino-cli';
  const config=options.config||process.env.ARDUINO_CONFIG||'/opt/arduino/arduino-cli.yaml';
  // Windows development hosts need extra time for cold SDK scans; production Linux stays bounded at 25 seconds.
  const timeoutMs=options.timeoutMs||(process.platform==='win32'?60000:25000);
  try {
    const {mkdir}=await import('node:fs/promises');await mkdir(sketch);await writeFile(join(sketch,'sketch.ino'),project.files['sketch.ino'],'utf8');
    const args=['compile','--fqbn','arduino:avr:uno','--config-file',config,'--build-path',join(folder,'build'),'--output-dir',join(folder,'output'),'--jobs','1',sketch];
    const result=await new Promise((accept,reject)=>{const child=spawn(cli,args,{shell:false,windowsHide:true,stdio:['ignore','pipe','pipe']}),chunks=[];let size=0,killed=false;const timer=setTimeout(()=>{killed=true;child.kill('SIGKILL');},timeoutMs);for(const pipe of [child.stdout,child.stderr])pipe.on('data',b=>{size+=b.length;if(size>262144){killed=true;child.kill('SIGKILL');}else chunks.push(b);});child.once('error',()=>{clearTimeout(timer);reject(Error('Arduino toolchain is not installed. Update the execution image.'));});child.once('close',code=>{clearTimeout(timer);if(killed)reject(Error('Arduino compilation exceeded its resource limit.'));else accept({code,text:Buffer.concat(chunks).toString('utf8')});});});
    if(result.code!==0)return{success:false,diagnostics:[{code:0,file:'sketch.ino',line:1,message:result.text.replaceAll(folder,'[build]').slice(-4000)}]};
    const hex=await readFile(join(folder,'output','sketch.ino.hex'),'utf8');loadUnoHex(hex);return{success:true,hex,diagnostics:[]};
  } finally {
    if(dirname(resolve(folder))!==resolve(tmpdir())||!/^oj-uno-[A-Za-z0-9]+$/.test(basename(folder)))throw Error('Refusing an unexpected compiler cleanup path.');
    await rm(folder,{recursive:true,force:true,maxRetries:10,retryDelay:100});
  }
}
