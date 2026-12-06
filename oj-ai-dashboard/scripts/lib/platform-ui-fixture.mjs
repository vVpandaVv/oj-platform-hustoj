/** Serve the real host UI assets in addon-owned render fixtures; no copied design tokens. */
import path from 'node:path';
import {readFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../../..','oj-integration-rebuild/oj-platform/resources/ui');
const prefix='/__platform_ui/';
export const platformUiHead=()=>'<link rel="stylesheet" href="/__platform_ui/css/oj-ui-system.css"><script defer src="/__platform_ui/js/oj-ui.js"></script>';
export async function servePlatformUi(url,response){
  const matched=[prefix,'/oj-integration-rebuild/oj-platform/resources/ui/'].find(value=>url.pathname.startsWith(value));
  if(!matched)return false;
  const file=path.resolve(root,decodeURIComponent(url.pathname.slice(matched.length)));
  if(!file.startsWith(root+path.sep)){response.writeHead(403).end();return true;}
  try{
    const bytes=await readFile(file);
    response.setHeader('Content-Type',({'.css':'text/css','.js':'text/javascript','.woff2':'font/woff2','.woff':'font/woff','.ttf':'font/ttf','.svg':'image/svg+xml'}[path.extname(file)]||'application/octet-stream'));
    response.end(bytes);
  }catch{response.writeHead(404).end();}
  return true;
}

/** A fixture that supplies its own host must not load the shared runtime twice. */
export const stripPlatformUi=html=>html.replace(/<link\b[^>]*href=["'][^"']*resources\/ui\/css\/oj-ui-system\.css[^>]*>/g,'').replace(/<script\b[^>]*src=["'][^"']*resources\/ui\/js\/oj-ui\.js[^>]*><\/script>/g,'');
