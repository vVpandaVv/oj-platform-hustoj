import { createHash } from 'node:crypto';
import { compileProject, runtimeVersion } from './compiler.mjs';
import { simulate } from './simulator.mjs';
import { evaluateAssertion, evaluateI2CAssertions, evaluateOutputSequence } from './assertions.mjs';
import { validateRequest } from './validation.mjs';
import { compileUno, unoProject } from './arduino/compiler.mjs';
import { evaluateLab } from './lab.mjs';
import { simulateUno } from './arduino/simulate.mjs';
import {unoRuntimeVersion} from './version.mjs';

export async function grade(payload) {
  validateRequest(payload);
  // Match PHP SORT_STRING for all accepted UTF-8 names, including non-BMP letters.
  const uno=payload.project.board==='arduino-uno';
  const project = uno ? unoProject(payload.project) : { name: payload.project.name, files: Object.fromEntries(Object.entries(payload.project.files).sort(([a], [b]) => Buffer.compare(Buffer.from(a, 'utf8'), Buffer.from(b, 'utf8')))) };
  const projectHash = createHash('sha256').update(JSON.stringify(project)).digest('hex');
  const base = { runtimeVersion, projectHash, trace: [], i2cTrace: [], traceScenarioId: null, ...(uno?{boardRuntime:unoRuntimeVersion}:{}), ...(payload.exercise.lab ? {labTrace:[]} : {}) };
  const compiled = uno ? await compileUno(project) : await compileProject(project);
  if (!compiled.success) return { ...base, status: 'compile_error', passed: false, score: 0, scenarios: [], diagnostics: compiled.diagnostics };
  const scenarios = [];
  let points = 0, total = 0;
  for (const scenario of payload.exercise.scenarios) {
    const simulated = uno ? simulateUno(compiled.hex,payload.exercise.connections,scenario,payload.exercise.i2cDevices||[],payload.exercise.lab) : simulate(compiled.js, payload.exercise.connections, scenario, payload.exercise.i2cDevices || [], payload.exercise.lab);
    const assertions = scenario.assertions.map(assertion => evaluateAssertion(simulated.trace, assertion));
    const i2cAssertions = evaluateI2CAssertions(simulated.i2cTrace, scenario.i2cAssertions || []);
    const outputSequences = (scenario.outputSequences || []).map(sequence => evaluateOutputSequence(simulated.trace, sequence));
    if (simulated.error) {
      for (const sequence of outputSequences) {
        sequence.passed = false;
        for (const step of sequence.steps) Object.assign(step, { passed: false, matchedAtMs: null, completedAtMs: null, observed: null });
      }
    }
    const labAssertions=evaluateLab(simulated.labTrace,scenario.labAssertions,simulated.error);
    const allAssertions = [...labAssertions, ...assertions, ...i2cAssertions, ...outputSequences.flatMap(sequence => sequence.steps)];
    if (simulated.error) for (const assertion of allAssertions) assertion.passed = false;
    const passed = allAssertions.length ? !simulated.error && allAssertions.every(assertion => assertion.passed) : null;
    points += allAssertions.filter(assertion => assertion.passed).length;
    total += allAssertions.length;
    scenarios.push({ id: scenario.id, name: scenario.name || scenario.id, passed, error: simulated.error, assertions, i2cAssertions, outputSequences, ...(payload.exercise.lab?{labAssertions}:{}) });
    if (base.traceScenarioId === null && scenario.visible !== false) {
      base.trace = simulated.trace;
      base.i2cTrace = simulated.i2cTrace;
      if(payload.exercise.lab)base.labTrace=simulated.labTrace||[];
      base.traceScenarioId = scenario.id;
    }
  }
  const hasErrors = scenarios.some(scenario => scenario.error);
  return {
    ...base,
    status: hasErrors ? 'runtime_error' : total ? 'graded' : 'preview',
    passed: total ? !hasErrors && points === total : null,
    score: total ? Math.round(points * 10000 / total) / 100 : null,
    scenarios,
    diagnostics: [],
  };
}
