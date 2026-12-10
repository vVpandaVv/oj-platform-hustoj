import assert from 'node:assert/strict';
import fs from 'node:fs';
import {CURRICULUM, resolveLaunch} from '../resources/js/curriculum.js';
import {LESSONS, scenario} from '../resources/js/scenarios.js';
import {validateProject, VERSION} from '../resources/js/model.js';
import {OPERATIONS_COURSES, courseProject} from '../resources/js/operations-course.js';

assert.equal(CURRICULUM.length, 23);
for (const [i, exercise] of CURRICULUM.entries()) {
    assert.equal(exercise.id, `l${String(i + 1).padStart(2, '0')}`);
    assert(LESSONS.some(lesson => lesson.id === exercise.scenario), `${exercise.id}: known preset`);
    assert(exercise.title && exercise.goal);
    const launch = resolveLaunch(`?exercise=${exercise.id}&scenario=not-a-preset`);
    assert.equal(launch.exercise, exercise);
    assert.equal(launch.lesson.id, exercise.scenario);
    assert.equal(launch.invalid, false);
    const p = validateProject(scenario(exercise.scenario));
    for (const version of ['1.3.0-rc.2', '1.4.0-rc.3', '1.4.0-rc.4', '1.5.0-rc.1', '1.5.0-rc.2', '1.5.0-rc.3', '1.6.0-rc.1', '1.7.0-rc.1', '1.8.0-rc.1', '2.0.0-rc.3', '2.0.0-rc.4']) {
        const legacy = structuredClone(p);
        legacy.engine = version;
        assert.deepEqual(validateProject(legacy), p, `${exercise.id}: ${version} configuration preserved`);
    }
}
for (const lesson of LESSONS) {
    assert.deepEqual(resolveLaunch(`?scenario=${lesson.id}`).lesson, lesson);
    assert.deepEqual(resolveLaunch(`?exercise=unknown&scenario=${lesson.id}`).lesson, lesson);
}
for (const query of ['', '?exercise=', '?exercise=l00', '?exercise=l24', '?exercise=L01', '?exercise=__proto__', '?exercise=constructor', '?exercise=l01&exercise=l02', '?exercise=l02&exercise=l02', '?scenario=lan&scenario=dhcp', '?exercise=%3Cimg%20src=x%20onerror=alert(1)%3E', '?exercise=..%2Fwindows', '?scenario=unknown']) {
    const launch = resolveLaunch(query);
    assert.equal(launch.exercise, null, query);
    assert.equal(launch.lesson, null, query);
    assert.equal(launch.invalid, query !== '', query);
}
assert.equal(resolveLaunch('?exercise=l02&scenario=broken').lesson.id, 'lan');
assert.equal(resolveLaunch('?exercise=l02&scenario=broken&scenario=empty').lesson, null);
assert.equal(resolveLaunch('?exercise=l02&exercise=l03&scenario=dhcp').lesson, null);
assert.equal(resolveLaunch('?exercise=%6c02').exercise.id, 'l02');
for (const course of OPERATIONS_COURSES) {
    const launch = resolveLaunch(`?course=${course.id}&scenario=lan`);
    assert.deepEqual(launch.course, course);
    assert.equal(launch.exercise, null);
    assert.equal(launch.lesson, null);
    assert.equal(launch.invalid, false);
    assert.deepEqual(validateProject(courseProject(launch.course.id)), courseProject(course.id));
}
assert.equal(resolveLaunch('?exercise=l02&course=ha&scenario=broken').lesson.id, 'lan');
assert.equal(resolveLaunch('?exercise=l02&course=unknown').invalid, false);
assert.equal(resolveLaunch('?exercise=unknown&course=ssh').course.id, 'ssh');
assert.equal(resolveLaunch('?exercise=unknown&course=ssh').invalid, true);
assert.equal(resolveLaunch('?course=%73sh').course.id, 'ssh');
for (const query of ['?course=', '?course=SSH', '?course=__proto__', '?course=constructor', '?course=../ssh', '?course=%3Cscript%3E', '?course=ssh&course=ssh', '?course=ssh&course=ha', '?course=ssh&exercise=l02&exercise=l02', '?course=ssh&scenario=lan&scenario=lan', '?course=unknown&scenario=lan']) {
    assert.deepEqual(resolveLaunch(query), {exercise: null, course: null, lesson: null, invalid: true}, query);
}
const root = new URL('../', import.meta.url);
const release = fs.readFileSync(new URL('oj-network-lab.php', root), 'utf8').match(/Version:\s*(\S+)/)[1];
const UI_CACHE_KEY = '2.2.0-rc.1';
for (const file of ['oj-network-lab.php', 'plugin-package.php', 'tests/backend.php', 'tests/render.php']) {
    assert(fs.readFileSync(new URL(file, root), 'utf8').includes(`'${release}'`), file);
}
assert.equal(fs.readFileSync(new URL('src/Storage/ProjectValidator.php', root), 'utf8').match(/const ENGINE_VERSION = '([^']+)'/)[1], VERSION);
for (const file of fs.readdirSync(new URL('resources/js/', root)).filter(f => f.endsWith('.js'))) {
    const text = fs.readFileSync(new URL('resources/js/' + file, root), 'utf8');
    for (const match of text.matchAll(/(['"])([^'"\s]+)\?ver=([^'"\s]+)/g)) {
        // UI-only modules use the release that last changed them (2.2.0-rc.2 was
        // PHP-only, so the key and the lab fingerprint stay put); the unchanged
        // simulator/model import graph retains its independent engine version.
        assert.equal(match[3], match[2].endsWith('/hardware-ui.js') ? UI_CACHE_KEY : VERSION, file);
    }
}
console.log('Curriculum checks passed: 23 exercises, 12 course URLs, allowlist/precedence/duplicates, legacy presets, imports and asset versions.');
