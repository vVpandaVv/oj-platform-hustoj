import { createHash } from 'node:crypto';
import { compileProject, runtimeVersion } from './compiler.mjs';
import { validateCompileRequest } from './validation.mjs';
import { compileUno, unoProject } from './arduino/compiler.mjs';
import {unoRuntimeVersion} from './version.mjs';
export async function compileLive(payload) {
  validateCompileRequest(payload);
  const uno=payload.project.board==='arduino-uno';
  const project=uno?unoProject(payload.project):{name:payload.project.name,files:Object.fromEntries(Object.entries(payload.project.files).sort(([a],[b])=>Buffer.compare(Buffer.from(a),Buffer.from(b))))};
  const projectHash=createHash('sha256').update(JSON.stringify(project)).digest('hex');
  const compiled=uno?await compileUno(project):await compileProject(project);
  return {status:compiled.success?'compiled':'compile_error',runtimeVersion,...(uno?{boardRuntime:unoRuntimeVersion}:{}),liveProtocol:'oj-live/1',projectHash,diagnostics:compiled.diagnostics, ...(compiled.success?{js:uno?compiled.hex:compiled.js}:{})};
}
