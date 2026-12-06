'use strict';
// Match the host dependency: the add-on owns topology layout, the platform skins controls.
const fs=require('node:fs'),path=require('node:path');
const ui=path.resolve(__dirname,'../../oj-integration-rebuild/oj-platform/resources/ui');
function platformAsset(req,res){
    const pathname=new URL(req.url,'http://fixture.test').pathname;
    let file;
    if(pathname==='/platform.css')file=path.join(ui,'css/oj-ui-system.css');
    else if(pathname.startsWith('/fonts/pretendard/')&&pathname.endsWith('.woff2')){
        file=path.resolve(ui,'.'+pathname);
        if(!file.startsWith(path.join(ui,'fonts/pretendard')+path.sep))return false;
    }else return false;
    res.setHeader('Content-Type',file.endsWith('.css')?'text/css; charset=utf-8':'font/woff2');res.end(fs.readFileSync(file));return true;
}
module.exports={platformAsset};
