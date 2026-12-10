'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const repo = path.resolve(__dirname, '../../..');
const standard = path.join(repo, 'oj-integration-rebuild/oj-platform/resources/server/install.sh');
const judge0 = path.join(repo, 'oj-platform-judge0/resources/server/install.sh');
const bash = process.env.BASH_PATH || (process.platform === 'win32' ? 'C:/Program Files/Git/bin/bash.exe' : '/bin/bash');
const php = process.env.PHP_PATH || (process.platform === 'win32' ? 'D:/php/php.exe' : '/usr/bin/php');
const supported = { 'oj-code-arena': 'game-server/install.sh', 'edu-games': 'realtime-server/install.sh', 'teaching-tools': 'realtime-server/install.sh' };
const posix = (value) => process.platform === 'win32' ? value.replace(/\\/g, '/').replace(/^([A-Za-z]):/, (_, drive) => '/' + drive.toLowerCase()) : value;
const quote = (value) => "'" + value.replace(/'/g, "'\\''") + "'";
function write(file, text) { fs.mkdirSync(path.dirname(file), { recursive: true }); fs.writeFileSync(file, text); fs.chmodSync(file, 0o700); }
function replaceOnce(source, before, after) {
    assert.equal(source.split(before).length, 2, 'Fixture boundary changed: ' + before);
    return source.replace(before, after);
}
function fixture(context) {
    const parent = path.join(repo, '_notes/tmp');
    fs.mkdirSync(parent, { recursive: true });
    const root = fs.mkdtempSync(path.join(parent, 'realtime dispatch-'));
    context.after(() => {
        assert.ok(path.resolve(root).startsWith(path.resolve(parent) + path.sep));
        fs.rmSync(root, { recursive: true, force: true });
    });
    const wp = path.join(root, 'wordpress');
    write(path.join(wp, 'wp-config.php'), '<?php // isolated test\n');
    write(path.join(wp, 'wp-settings.php'), '<?php // isolated test\n');
    const bin = path.join(root, 'bin');
    write(path.join(bin, 'id'), '#!/usr/bin/env bash\nexit 0\n');
    write(path.join(bin, 'getent'), '#!/usr/bin/env bash\nexit 0\n');
    write(path.join(bin, 'flock'), '#!/usr/bin/env bash\nexit 0\n');
    for (const name of ['chown', 'chmod']) write(path.join(bin, name), '#!/usr/bin/env bash\nprintf "%s\\n" "$0 $*" >> "$FIXTURE_MUTATIONS"\n');
    write(path.join(bin, 'php8.3'), '#!/usr/bin/env bash\nexec ' + quote(posix(php)) + ' "$@"\n');
    const marker = path.join(root, 'debian-version'); write(marker, 'fixture\n');
    const privateData = path.join(root, 'private-data'); fs.mkdirSync(privateData);
    // Only the OS/root check and fixed privileged paths are replaced in this copy.
    // The production argument, WordPress, manifest, and wrapper checks execute unchanged.
    let source = fs.readFileSync(standard, 'utf8').replace(/\r\n/g, '\n');
    source = replaceOnce(source, '[[ $(uname -s) == Linux && $EUID == 0 ]]', '[[ ${OJ_INSTALL_FIXTURE:-} == isolated ]]');
    source = replaceOnce(source, '/etc/debian_version', quote(posix(marker)));
    source = replaceOnce(source, '/run/oj-server-prepare.lock', quote(posix(path.join(root, 'capture.lock'))));
    source = replaceOnce(source, 'directory=/home/judge/data/_capture', 'directory=' + quote(posix(path.join(privateData, '_capture'))));
    const dispatcher = path.join(root, 'install.sh'); write(dispatcher, source);
    const argsFile = path.join(root, 'args');
    const stdinFile = path.join(root, 'stdin-result');
    const recorder = '#!/usr/bin/env bash\nset -euo pipefail\nprintf "%s\\n" "$@" > "$FIXTURE_ARGS"\nif [[ ${2:-} != --update ]]; then\n IFS= read -r setup\n [[ $setup == "$FIXTURE_SECRET" ]] || exit 79\n printf "stdin-verified\\n" > "$FIXTURE_STDIN"\nfi\nprintf "module-delegated\\n"\n';
    for (const [app, relative] of Object.entries(supported)) {
        const plugin = path.join(wp, 'wp-content/plugins', app);
        write(path.join(plugin, relative), fs.readFileSync(path.join(repo, app, relative), 'utf8').replace(/\r\n/g, '\n'));
        write(path.join(plugin, 'realtime-addon.json'), fs.readFileSync(path.join(repo, app, 'realtime-addon.json'), 'utf8'));
        write(path.join(plugin, 'common-server/install.sh'), recorder);
    }
    const env = { ...process.env, FIXTURE_BIN: posix(bin), OJ_INSTALL_FIXTURE: 'isolated', FIXTURE_ARGS: posix(argsFile), FIXTURE_STDIN: posix(stdinFile), FIXTURE_SECRET: 'ojhub1.private-fixture-input', FIXTURE_MUTATIONS: posix(path.join(root, 'mutations')) };
    const run = (args, input = env.FIXTURE_SECRET + '\n') => {
        for (const file of [argsFile, stdinFile]) fs.rmSync(file, { force: true });
        const result = spawnSync(bash, ['-c', 'export PATH="$FIXTURE_BIN:/usr/bin:/bin"; exec bash "$@"', 'fixture', posix(dispatcher), ...args], { env, input, encoding: 'utf8', timeout: 15000 });
        assert.ifError(result.error);
        assert.ok(!(result.stdout + result.stderr).includes(env.FIXTURE_SECRET), 'Setup code must not be printed');
        return { ...result, delegated: fs.existsSync(argsFile), forwarded: fs.existsSync(argsFile) ? fs.readFileSync(argsFile, 'utf8').trimEnd().split('\n') : [], readSecret: fs.existsSync(stdinFile) };
    };
    const command = (app, extra = []) => ['realtime', posix(wp), '8.3', '--apply', '--addon', app, ...extra];
    return { root, wp, privateData, env, run, command, recorder };
}

test('both WordPress core distributions ship the same dispatcher and every shell parses', () => {
    assert.equal(fs.readFileSync(standard, 'utf8'), fs.readFileSync(judge0, 'utf8'));
    for (const file of [standard, judge0, path.join(repo, '_shared/oj-realtime-hub/install.sh'), ...Object.entries(supported).map(([app, relative]) => path.join(repo, app, relative))]) {
        const result = spawnSync(bash, ['-n', posix(file)], { encoding: 'utf8' });
        assert.ifError(result.error); assert.equal(result.status, 0, result.stderr);
    }
});

test('central realtime command delegates all three bundled wrappers without moving secrets to argv', (context) => {
    const f = fixture(context);
    for (const app of Object.keys(supported)) {
        const plugin = posix(path.join(f.wp, 'wp-content/plugins', app));
        let result = f.run(f.command(app));
        assert.equal(result.status, 0, result.stderr);
        assert.deepEqual(result.forwarded, [plugin]); assert.equal(result.readSecret, true);
        assert.match(result.stdout, new RegExp('OJ Realtime Hub \\| module: ' + app));
        result = f.run(f.command(app, ['--update']), '');
        assert.equal(result.status, 0, result.stderr);
        assert.deepEqual(result.forwarded, [plugin, '--update']); assert.equal(result.readSecret, false);
        const site = posix(path.join(f.root, 'nginx-site.conf'));
        result = f.run(f.command(app, [site]));
        assert.equal(result.status, 0, result.stderr); assert.deepEqual(result.forwarded, [plugin, site]);
    }
});

test('invalid scope, manifest and options fail before invoking a module installer', (context) => {
    const f = fixture(context);
    for (const args of [[], f.command('unknown-addon'), f.command('edu-games', ['relative-site']), f.command('edu-games', ['--update', 'extra']), ['realtime', posix(f.wp), '8.3', '--apply', '--app', 'edu-games'], ['realtime', posix(f.wp), '7.4', '--apply', '--addon', 'edu-games'], ['realtime', 'relative-wordpress', '8.3', '--apply', '--addon', 'edu-games']]) {
        const result = f.run(args); assert.notEqual(result.status, 0); assert.equal(result.delegated, false);
    }
    const manifest = path.join(f.wp, 'wp-content/plugins/edu-games/realtime-addon.json');
    const original = fs.readFileSync(manifest);
    for (const invalid of ['{}', '{invalid-json', JSON.stringify({ protocol: 1, app: 'teaching-tools' })]) {
        fs.writeFileSync(manifest, invalid);
        const result = f.run(f.command('edu-games'));
        assert.notEqual(result.status, 0); assert.equal(result.delegated, false);
    }
    fs.writeFileSync(manifest, original);
    fs.rmSync(path.join(f.wp, 'wp-config.php'));
    const result = f.run(f.command('edu-games')); assert.notEqual(result.status, 0); assert.equal(result.delegated, false);
});

test('compatibility wrapper keeps its development fallback and rejects missing runtimes', (context) => {
    const f = fixture(context);
    const bundled = path.join(f.wp, 'wp-content/plugins/edu-games/common-server/install.sh');
    fs.rmSync(bundled);
    const fallback = path.join(f.wp, 'wp-content/plugins/_shared/oj-realtime-hub/install.sh');
    write(fallback, f.recorder);
    let result = f.run(f.command('edu-games'));
    assert.equal(result.status, 0, result.stderr); assert.equal(result.readSecret, true);
    assert.deepEqual(result.forwarded, [posix(path.join(f.wp, 'wp-content/plugins/edu-games'))]);
    fs.rmSync(fallback);
    result = f.run(f.command('edu-games'));
    assert.notEqual(result.status, 0); assert.equal(result.delegated, false);
    assert.match(result.stderr, /OJ Realtime Hub module runtime is missing/);
});

test('linked addon folders cannot redirect the central installer to another directory', (context) => {
    const f = fixture(context);
    const plugin = path.join(f.wp, 'wp-content/plugins/edu-games');
    const target = path.join(f.root, 'linked-module'); fs.renameSync(plugin, target);
    fs.symlinkSync(target, plugin, process.platform === 'win32' ? 'junction' : 'dir');
    const result = f.run(f.command('edu-games'));
    assert.notEqual(result.status, 0); assert.equal(result.delegated, false);
});

test('capture retains its four-argument contract and never starts realtime installers', (context) => {
    const f = fixture(context);
    const result = f.run(['capture', posix(f.wp), '8.3', '--apply'], '');
    assert.equal(result.status, 0, result.stderr); assert.equal(result.delegated, false);
    assert.ok(fs.statSync(path.join(f.privateData, '_capture')).isDirectory());
    const mutations = fs.readFileSync(path.join(f.root, 'mutations'), 'utf8');
    assert.match(mutations, /www-data:judge/); assert.match(mutations, /2775/);
    const extra = f.run(['capture', posix(f.wp), '8.3', '--apply', '--addon', 'edu-games']);
    assert.notEqual(extra.status, 0); assert.equal(extra.delegated, false);
});
