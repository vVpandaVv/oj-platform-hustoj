'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { once } = require('node:events');
const WebSocket = require('ws');
const { prepare, nginxPlan, refreshData } = require('../src/prepare');
const { update } = require('../src/update');
const { createHost } = require('../src/host');
const { signature } = require('../src/protocol');

const repo = path.resolve(__dirname, '../../..');
const apps = ['oj-code-arena', 'edu-games', 'teaching-tools'];
const origin = 'https://classroom.test';
const paths = { 'oj-code-arena': '/arena', 'edu-games': '/edu-games-live', 'teaching-tools': '/classroom-live' };
const secretKeys = { 'oj-code-arena': 'ARENA_SECRET', 'edu-games': 'EDU_GAMES_SECRET', 'teaching-tools': 'REALTIME_SECRET' };
const envs = Object.fromEntries(apps.map((app, i) => [app, {
    HOST: '127.0.0.1', PORT: '3210', WS_PATH: paths[app], ALLOWED_ORIGINS: origin,
    WP_API: origin + '/wp-json/' + app + '/v1', [secretKeys[app]]: String(i + 1).repeat(48),
}]));
const setup = (app, env = envs[app]) => 'ojhub1.' + Buffer.from(JSON.stringify({ v: 1, app, env })).toString('base64url');
const manifest = (app) => JSON.parse(fs.readFileSync(path.join(repo, app, 'realtime-addon.json'), 'utf8'));
function workspace(context) {
    const parent = path.join(repo, '_notes/tmp'); fs.mkdirSync(parent, { recursive: true });
    const root = fs.mkdtempSync(path.join(parent, 'hub-three-addons-'));
    context.after(() => {
        assert.ok(path.resolve(root).startsWith(path.resolve(parent) + path.sep));
        fs.rmSync(root, { recursive: true, force: true });
    });
    return root;
}
function install(root, order) {
    let previous = path.join(root, 'absent');
    for (const [i, app] of order.entries()) {
        const stage = path.join(root, 'stage-' + i); fs.mkdirSync(stage);
        prepare(stage, previous, path.join(repo, app), setup(app)); previous = stage;
    }
    return previous;
}
function snapshot(root) {
    const result = {};
    const walk = (directory) => {
        for (const item of fs.readdirSync(directory, { withFileTypes: true })) {
            const file = path.join(directory, item.name);
            if (item.isDirectory()) walk(file);
            else result[path.relative(root, file)] = crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
        }
    };
    walk(root); return result;
}
function ticket(secret, claims, hex = false) {
    const body = Buffer.from(JSON.stringify(claims)).toString('base64url');
    return body + '.' + crypto.createHmac('sha256', secret).update(body).digest(hex ? 'hex' : 'base64url');
}
function message(socket, type) {
    return new Promise((resolve, reject) => {
        const timeout = setTimeout(() => { socket.off('message', receive); reject(new Error('Timeout: ' + type)); }, 3000);
        function receive(raw) {
            const value = JSON.parse(raw.toString());
            if (value.t !== type) return;
            clearTimeout(timeout); socket.off('message', receive); resolve(value);
        }
        socket.on('message', receive);
    });
}
async function connect(port, app) {
    const socket = new WebSocket(`ws://127.0.0.1:${port}${paths[app]}`, { origin });
    await once(socket, 'open');
    const now = Math.floor(Date.now() / 1000);
    const claims = app === 'edu-games'
        ? { purpose: 'edu-games-binary-team', id: 1, name: '학생', manage: false, admin: false, iat: now, exp: now + 90 }
        : { v: 1, uid: 1, name: '학생', role: app === 'oj-code-arena' ? 'learner' : 'host', app,
            channel: app === 'oj-code-arena' ? 'arena' : 'whiteboard', room: 'c12', sid: app === 'oj-code-arena' ? 0 : 12, free: true, iat: now, exp: now + 120 };
    const response = message(socket, app === 'oj-code-arena' ? 'ack' : 'ready');
    socket.send(JSON.stringify({ t: 'hello', rid: 1, ticket: ticket(envs[app][secretKeys[app]], claims, app === 'edu-games'), ...(app === 'edu-games' ? { code: 'ABC234', watch: 0 } : {}) }));
    return { socket, response: await response };
}
const orders = [
    [apps[0], apps[1], apps[2]], [apps[0], apps[2], apps[1]],
    [apps[1], apps[0], apps[2]], [apps[1], apps[2], apps[0]],
    [apps[2], apps[0], apps[1]], [apps[2], apps[1], apps[0]],
];

for (const order of orders) {
    test('real addon install order keeps one host and three working modules: ' + order.join(' -> '), async (context) => {
        const root = workspace(context);
        const runtime = install(root, order);
        const config = JSON.parse(fs.readFileSync(path.join(runtime, 'config.json'), 'utf8'));
        assert.equal(config.port, 3210); assert.equal(config.host, '127.0.0.1');
        assert.deepEqual(config.apps.map((app) => app.id).sort(), [...apps].sort());
        assert.deepEqual(fs.readdirSync(path.join(runtime, 'modules')).sort(), [...apps].sort());
        for (const app of apps) {
            const module = path.join(runtime, 'modules', app);
            for (const included of manifest(app).include) assert.ok(fs.existsSync(path.join(module, included)), `${app}: ${included}`);
            assert.ok(fs.existsSync(path.join(module, manifest(app).adapter)));
            assert.ok(!fs.existsSync(path.join(module, '.env')));
        }
        const actualEdu = require(path.join(runtime, 'modules/edu-games', manifest('edu-games').adapter));
        const callbacks = [];
        // Only the external WordPress callback boundary is substituted; all three
        // installed adapters and the common HTTP/WebSocket host are real.
        const host = createHost(config, { root: runtime, adapters: { 'edu-games': (options) => actualEdu.createAdapter({ ...options, fetch: async (url, request) => {
            assert.equal(url, envs['edu-games'].WP_API);
            const body = JSON.parse(request.body); callbacks.push(body);
            return { ok: true, json: async () => ({ views: Object.fromEntries(Object.keys(body.sessions).map((id) => [id, { data: { code: body.code, phase: 'waiting' } }])) }) };
        } }) } });
        try {
            host.server.listen(0, '127.0.0.1'); await once(host.server, 'listening');
            const port = host.server.address().port;
            for (const app of apps) {
                const time = String(Math.floor(Date.now() / 1000));
                const response = await fetch(`http://127.0.0.1:${port}${paths[app]}/status`, { headers: {
                    'x-oj-realtime-time': time, 'x-oj-realtime-signature': signature(envs[app][secretKeys[app]], 'GET', '/status', time),
                } });
                assert.equal(response.status, 200);
                const status = await response.json();
                assert.equal(status.service, 'oj-realtime-hub'); assert.equal(status.app, app); assert.equal(status.authenticated, true);
                const client = await connect(port, app);
                assert.ok(client.response.ok === true || client.response.t === 'ready', JSON.stringify(client.response));
            }
            assert.equal(callbacks[0].app, 'edu-games'); assert.equal(callbacks[0].channel, 'binary-team');
            assert.equal(host.rooms.channel('teaching-tools', 'whiteboard').size, 1);
            assert.equal(host.rooms.channel('edu-games', 'binary-team').size, 1);
            assert.notEqual(host.rooms.channel('teaching-tools', 'whiteboard'), host.rooms.channel('edu-games', 'binary-team'));
        } finally { await host.close(); }
        const site = path.join(root, 'nginx-site'); fs.writeFileSync(site, 'server { listen 443 ssl; server_name classroom.test; location / { try_files $uri /index.php; } }');
        const plan = nginxPlan(runtime, site, '/etc/nginx/snippets');
        assert.deepEqual(plan.snippets.map((snippet) => snippet.name).sort(), ['oj-code-arena.conf', 'oj-realtime-edu-games.conf', 'oj-realtime-hub.conf']);
        for (const app of apps) {
            const snippet = plan.snippets.find((item) => item.text.includes('module: ' + app + '\n'));
            assert.ok(snippet, app); assert.ok(snippet.text.includes('location = ' + paths[app]));
            assert.match(snippet.text, /127\.0\.0\.1:3210/);
        }
        fs.writeFileSync(site, plan.site);
        assert.equal(nginxPlan(runtime, site, '/etc/nginx/snippets').site, plan.site, 'Reinstall must not duplicate nginx includes');
    });
}

test('actual module updates preserve other credentials, private arena data and active files', (context) => {
    const root = workspace(context); const runtime = install(root, apps);
    const state = path.join(runtime, 'modules/oj-code-arena/game-server/data/pending-results.jsonl');
    fs.writeFileSync(state, 'private-pending-result\n');
    const configFile = path.join(runtime, 'config.json');
    const config = JSON.parse(fs.readFileSync(configFile, 'utf8'));
    config.port = 4321;
    for (const app of config.apps) app.env.PORT = '4321';
    fs.writeFileSync(configFile, JSON.stringify(config));
    const before = snapshot(runtime);
    for (const app of apps) {
        const stage = path.join(root, 'update-' + app); fs.mkdirSync(stage);
        const next = update(stage, runtime, path.join(repo, app));
        assert.equal(next.port, 4321);
        for (const previous of config.apps) {
            const current = next.apps.find((item) => item.id === previous.id);
            assert.equal(current.secret, previous.secret); assert.equal(current.path, previous.path);
            assert.equal(current.env.PORT, '4321');
        }
        refreshData(stage, runtime);
        assert.equal(fs.readFileSync(path.join(stage, 'modules/oj-code-arena/game-server/data/pending-results.jsonl'), 'utf8'), 'private-pending-result\n');
        assert.deepEqual(snapshot(runtime), before, 'Staging must not alter the active runtime');
    }
});

test('real registration and nginx conflicts leave the active runtime and site unchanged', (context) => {
    const root = workspace(context); const runtime = install(root, apps);
    const before = snapshot(runtime);
    for (const changed of [{ WS_PATH: '/classroom-live/subpath' }, { ALLOWED_ORIGINS: 'https://another-site.test', WP_API: 'https://another-site.test/wp-json/edu-games/v1' }]) {
        const stage = path.join(root, 'rejected-' + Object.keys(changed)[0]); fs.mkdirSync(stage);
        assert.throws(() => prepare(stage, runtime, path.join(repo, 'edu-games'), setup('edu-games', { ...envs['edu-games'], ...changed })), /collision|different site/);
        assert.deepEqual(snapshot(runtime), before);
    }
    const site = path.join(root, 'conflicting-site');
    for (const source of [
        'server { listen 443 ssl; server_name classroom.test; location /arena { proxy_pass http://old; } }',
        'server { listen 443 ssl; server_name classroom.test; include /etc/nginx/snippets/oj-realtime-hub.conf; include /etc/nginx/snippets/oj-realtime-hub.conf; }',
        'server { listen 443 ssl; server_name another.test; }',
    ]) {
        fs.writeFileSync(site, source);
        assert.throws(() => nginxPlan(runtime, site, '/etc/nginx/snippets'), /inline location|Duplicate|identify/);
        assert.equal(fs.readFileSync(site, 'utf8'), source); assert.deepEqual(snapshot(runtime), before);
    }
});

test('official builders bundle the same shared host while module wrappers keep compatibility paths', () => {
    const arena = fs.readFileSync(path.join(repo, 'oj-code-arena/tools/release/pack.ps1'), 'utf8');
    const edu = fs.readFileSync(path.join(repo, 'edu-games/scripts/build-release.ps1'), 'utf8');
    const release = JSON.parse(fs.readFileSync(path.join(repo, '_release-kit/plugins.json'), 'utf8'));
    assert.match(arena, /_shared[\\/]oj-realtime-hub/); assert.match(arena, /common-server/);
    assert.match(edu, /_shared[\\/]oj-realtime-hub/); assert.match(edu, /common-server/);
    const teaching = release.plugins.find((plugin) => plugin.id === 'teaching-tools');
    assert.ok(teaching.builder.sharedBundles.some((bundle) => JSON.stringify(bundle).includes('_shared/oj-realtime-hub') && JSON.stringify(bundle).includes('common-server')));
    for (const app of apps) {
        const relative = app === 'oj-code-arena' ? 'game-server/install.sh' : 'realtime-server/install.sh';
        const wrapper = fs.readFileSync(path.join(repo, app, relative), 'utf8');
        assert.match(wrapper, /common-server/); assert.match(wrapper, /_shared\/oj-realtime-hub/);
        assert.match(wrapper, /exec bash "\$CORE\/install.sh" "\$PLUGIN" "\$@"/);
        assert.ok(wrapper.includes('OJ Realtime Hub | module: ' + app));
    }
});
