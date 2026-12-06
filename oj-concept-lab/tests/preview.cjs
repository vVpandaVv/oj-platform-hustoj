const fs=require('node:fs'),path=require('node:path'),http=require('node:http'),{spawnSync}=require('node:child_process');
const {platformAsset}=require('../../oj-network-lab/tests/platform-fixture.cjs');
const root=path.resolve(__dirname,'..'),mime={'.js':'application/javascript','.css':'text/css','.svg':'image/svg+xml'};
function createServer(){return http.createServer((req,res)=>{
 if(platformAsset(req,res))return;
 const url=new URL(req.url,'http://localhost');
 if(url.pathname.startsWith('/assets/')){
  const file=path.resolve(root,decodeURIComponent(url.pathname.slice(8)));if(!file.startsWith(root+path.sep)||!mime[path.extname(file)]||!fs.existsSync(file)){res.writeHead(404);return res.end();}
  res.writeHead(200,{'content-type':mime[path.extname(file)]});return res.end(fs.readFileSync(file));
 }
 const id=url.searchParams.get('activity')||url.pathname.split('/activities/')[1]||'';
 const result=spawnSync(process.env.PHP_BINARY||'D:/php/php.exe',[path.join(__dirname,'preview-fixture.php'),id,url.pathname==='/manage'?'teacher':'student'],{encoding:'utf8'});
 if(result.status){res.writeHead(500);return res.end(result.stderr);}
 const dark=url.searchParams.get('theme')==='dark';
 res.writeHead(200,{'content-type':'text/html; charset=utf-8','cache-control':'no-store'});
 res.end(`<!doctype html><html class="ojp-app" lang="ko" data-theme="${dark?'dark':'light'}"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>정보 개념 체험</title><style>html{color-scheme:light}html[data-theme=dark]{color-scheme:dark;--ojp-color-ink:#f5f5f7;--ojp-color-muted:#acacb3;--ojp-color-line:#45454a;--ojp-color-surface:#1d1d1f;--ojp-color-subtle:#2c2c30;--ojp-color-primary:#5aa5ff;--ojp-color-accent-bg:#183652;--ojp-color-success:#72d295;--ojp-color-danger:#ff929e;--ojp-color-success-bg:#193629;--ojp-color-danger-bg:#48232d;--ojp-color-warning-bg:#41351b;--ojp-color-warning:#ffc46e}body{margin:0;padding:20px 16px;background:var(--ojp-color-surface,#fff);color:var(--ojp-color-ink,#1d1d1f)}main{max-width:1440px;margin:auto}</style><link rel="stylesheet" href="/platform.css"><link rel="stylesheet" href="/assets/resources/css/lab.css"><main>${result.stdout}</main><script src="/assets/resources/vendor/chartjs/chart.umd.min.js"></script><script src="/assets/resources/js/concepts.js"></script><script src="/assets/resources/js/lab.js"></script></html>`);
});}
module.exports={createServer};
if(require.main===module)createServer().listen(Number(process.env.PORT||0),'127.0.0.1',function(){console.log('http://127.0.0.1:'+this.address().port);});
