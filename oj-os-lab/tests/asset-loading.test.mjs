import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync,readdirSync,existsSync} from 'node:fs';
import {fileURLToPath} from 'node:url';
import {spawnSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import * as nodeModule from 'node:module';

const base=new URL('../resources/js/',import.meta.url);
const read=url=>readFileSync(url,'utf8');
const pluginVersion=read(new URL('../oj-os-lab.php',import.meta.url)).match(/^\s*\* Version:\s*(\S+)/m)[1];
const version=read(new URL('../src/Addon/Registration.php',import.meta.url)).match(/const ASSET_VERSION = '([^']+)'/)[1];
const imports=source=>[...source.matchAll(/\b(?:from\s*|import\s*\(\s*|import\s*)(['"])(\.{1,2}\/[^'"]+\.js(?:\?[^'"]*)?)\1/g)].map(match=>match[2]);
const workers=source=>[...source.matchAll(/new\s+URL\(\s*(['"])(\.{1,2}\/[^'"]+\.js(?:\?[^'"]*)?)\1\s*,\s*import\.meta\.url\s*\)/g)].map(match=>match[2]);

test('a PHP-only release may reuse the cache key only for the unchanged released assets',()=>{
    if(version===pluginVersion)return;
    const known={'1.0.0-rc.26':'769e3b3780fe9c5d9bb8301ba17f3dd2a52d318f466a10bca68506ac9b2a867c','1.1.0-rc.2':'a407657abb42b8e122f42c08be295c6bd7881f993fe1715b2b0e2f2c2b57e2ef'};
    const dir=new URL('../resources/',import.meta.url),hash=createHash('sha256');
    const list=(prefix='')=>readdirSync(new URL(prefix,dir),{withFileTypes:true}).flatMap(entry=>
        entry.isDirectory()?list(prefix+entry.name+'/'):[prefix+entry.name]);
    for(const name of list().sort())hash.update(name+'\0').update(readFileSync(new URL(name,dir))).update('\0');
    assert.equal(hash.digest('hex'),known[version],'asset contents changed: bump the cache key and module graph together');
});

test('entrypoint, relative dependencies and Worker use the current bundle asset version',()=>{
    const bootstrap=read(new URL('bootstrap.js',base));
    assert.equal(bootstrap.match(/searchParams\.set\(\s*['"]v['"]\s*,\s*['"]([^'"]+)['"]\s*\)/)[1],version);
    const preview=read(new URL('../index.html',import.meta.url));
    const previewAssets=[...preview.matchAll(/\b(?:src|href)=["'](resources\/(?:js|css)\/[^"']+)["']/g)].map(match=>match[1]);
    assert.equal(previewAssets.length,5,'preview entry and all four styles use the same cache boundary');
    for(const asset of previewAssets)assert.equal(new URL(asset,'https://preview.invalid/').searchParams.get('v'),version,asset);
    let edges=0,workerCount=0;
    for(const name of readdirSync(base).filter(name=>name.endsWith('.js'))){
        const source=read(new URL(name,base));
        const workerUrls=workers(source);workerCount+=workerUrls.length;
        for(const specifier of [...imports(source),...workerUrls]){
            const target=new URL(specifier,new URL(name+'?v='+version,base));
            assert.equal(target.searchParams.get('v'),version,name+' → '+specifier);
            assert.ok(existsSync(fileURLToPath(target)),specifier+' exists');
            edges++;
        }
    }
    assert.ok(edges>=25,'checks the complete module graph');
    assert.equal(workerCount,1,'checks the actual Worker constructor URL');
});

test('a parent asset query is not inherited by relative module URLs',()=>{
    const parent=new URL('app.js?v='+version,base);
    assert.equal(new URL('./visuals.js',parent).search,'');
    assert.equal(new URL('./visuals.js?v='+version,parent).searchParams.get('v'),version);
});

test('a versioned app graph bypasses a retained older bare module cache',{
    skip:typeof nodeModule.registerHooks!=='function'?'Node registerHooks is unavailable; URL graph checks still run':false,
},()=>{
    const script=String.raw`
        import assert from 'node:assert/strict';
        import {registerHooks} from 'node:module';
        const base=${JSON.stringify(base.href)},version=${JSON.stringify(version)};
        const bare=new URL('visuals.js',base).href;
        const legacy=new URL('app.js?v='+version+'&legacy-import=1',base).href;
        const seen=new Set();let oldLoads=0;
        globalThis.document={querySelectorAll(){return [];}};
        globalThis.self={postMessage(){}};
        registerHooks({load(url,context,nextLoad){
            if(url.startsWith(base)&&new URL(url).pathname.endsWith('.js'))seen.add(url);
            if(url===bare){
                oldLoads++;
                return {format:'module',shortCircuit:true,source:'export const renderSystem=()=>""; export const renderDevice=()=>""; export const deviceInfo=()=>({}); export const flowModel=()=>({});'};
            }
            const result=nextLoad(url,context);
            if(url===legacy){
                const source=String(result.source);
                const replaced=source.replace(/from\s*(['"])\.\/visuals\.js\?[^'"]+\1/g,(_,quote)=>'from '+quote+'./visuals.js'+quote);
                assert.notEqual(replaced,source,'the control uses an unversioned visuals import');
                return {...result,source:replaced};
            }
            return result;
        }});
        const old=await import(bare);
        assert.equal(old.renderCpuTimeline,undefined);
        await import(new URL('app.js?v='+version,base).href);
        const fresh=await import(new URL('visuals.js?v='+version,base).href);
        assert.equal(typeof fresh.renderCpuTimeline,'function');
        assert.equal((await import(bare)).renderCpuTimeline,undefined);
        assert.equal(oldLoads,1,'the old bare module remains cached');
        await import(new URL('worker.js?v='+version,base).href);
        assert.equal(typeof self.onmessage,'function');
        let controlFailed=false;
        try{await import(legacy);}catch(error){
            const missing=/does not provide an export named '([^']+)'/.exec(error.message)?.[1];
            controlFailed=error instanceof SyntaxError && Boolean(missing) && !Object.hasOwn(old,missing) && Object.hasOwn(fresh,missing);
        }
        assert.ok(controlFailed,'the unversioned control fails against the older cached export set');
        for(const url of seen)if(url!==bare)assert.equal(new URL(url).searchParams.get('v'),version,url);
        process.stdout.write(JSON.stringify({versionedAppLoaded:true,workerLoaded:true,oldBareCacheRetained:true,unversionedControlFailed:true,versionedModules:seen.size-1}));
    `;
    const child=spawnSync(process.execPath,['--input-type=module','-e',script],{encoding:'utf8',timeout:20000});
    assert.equal(child.status,0,child.stderr||String(child.error||child.signal));
    const result=JSON.parse(child.stdout);
    assert.equal(result.versionedAppLoaded,true);
    assert.equal(result.workerLoaded,true);
    assert.equal(result.oldBareCacheRetained,true);
    assert.equal(result.unversionedControlFailed,true);
    assert.ok(result.versionedModules>=15,'the transitive app and Worker graph was loaded');
});
