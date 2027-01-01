import assert from 'node:assert/strict';
import {once} from 'node:events';
import {readFile} from 'node:fs/promises';
import {createServer as createHttpServer} from 'node:http';
import {createServer as createTcpServer} from 'node:net';
import {resolve} from 'node:path';
import {test} from 'node:test';
import {pathToFileURL} from 'node:url';

const source = resolve(process.env.VAULTER_SHEETS_SOURCE ?? '.private-vendor/vaulter-sheets');
const {createRealtimeServer} = await import(pathToFileURL(resolve(source, 'packages/realtime/dist/server.js')));
const {workbook} = JSON.parse(await readFile(resolve(source, 'packages/runtime/tests/fixtures/apply-request.json'), 'utf8'));
const channel = 'vaulter:collab:control';
const drive = '01950000-0000-7000-8000-000000000001';
const node = '01950000-0000-7000-8000-000000000002';
const room = `vaulter.documents.${drive}.${node}.2`;

const respArray = (...parts) => `*${parts.length}\r\n`
    + parts.map(part => `$${Buffer.byteLength(part)}\r\n${part}\r\n`).join('');

async function listen(server) {
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    return server.address().port;
}

test('Redis rechecks role changes and Sheets tariff downgrades before periodic polling', {timeout: 5000}, async t => {
    const subscribers = new Set();
    const subscription = Promise.withResolvers();
    const redis = createTcpServer(socket => {
        let frame = '';
        socket.on('data', chunk => {
            frame += chunk;
            if (frame !== respArray('SUBSCRIBE', channel)) return;
            subscribers.add(socket);
            socket.write(`*3\r\n$9\r\nsubscribe\r\n$${channel.length}\r\n${channel}\r\n:1\r\n`);
            subscription.resolve();
        });
        socket.on('close', () => subscribers.delete(socket));
    });
    t.after(() => {
        for (const socket of subscribers) socket.destroy();
        redis.close();
    });
    const redisPort = await listen(redis);

    const revoked = new Map();
    const owner = createHttpServer(async (request, response) => {
        for await (const _chunk of request) { /* drain the owner request */ }
        assert.equal(request.url, '/api/v1/sheets/realtime/owner/read');
        const code = revoked.get(request.headers.authorization);
        response.writeHead(code ? 403 : 200, {'Content-Type': 'application/json'}).end(JSON.stringify(code ? {code} : {
            generation: 2, head_seq: 0, checkpoint_seq: 0, etag: '"2.9"',
            checkpoint: Buffer.from(JSON.stringify({workbook, update_id: null})).toString('base64'),
            marker: {generation: 2, position: 9, sha256: 'a'.repeat(64)}, tail: [], insertions: [],
        }));
    });
    t.after(() => {
        owner.close();
        owner.closeAllConnections();
    });
    const ownerPort = await listen(owner);
    const realtime = createRealtimeServer({
        ownerUrl: `http://127.0.0.1:${ownerPort}/api/v1/sheets/realtime/owner`,
        ownerToken: 'x'.repeat(40),
        redisUrl: `redis://127.0.0.1:${redisPort}`,
        refreshMs: 30_000,
        revalidateMs: 60_000,
    });
    t.after(realtime.close);
    const realtimePort = await listen(realtime.server);
    await subscription.promise;

    async function peer(user) {
        const claims = {sub: user, sub_type: 'org_user', drive_id: drive, node_id: node, exp: Math.floor(Date.now() / 1000) + 60};
        const token = 'fixture.' + Buffer.from(JSON.stringify(claims)).toString('base64url') + '.fixture';
        const socket = new WebSocket(`ws://127.0.0.1:${realtimePort}/v1/rooms/${room}`, 'univer-sheets.v1');
        t.after(() => socket.close());
        await once(socket, 'open');
        const state = new Promise((resolveState, reject) => {
            socket.addEventListener('message', event => {
                if (JSON.parse(event.data).type === 'state') resolveState();
            });
            socket.addEventListener('close', event => reject(new Error(`Closed before admission: ${event.code}`)), {once: true});
        });
        socket.send(JSON.stringify({type: 'open', token}));
        await state;
        return {socket, authorization: `Bearer ${token}`};
    }

    async function expectEjection({socket, authorization}, code, control) {
        assert.equal(subscribers.size, 1);
        const closed = once(socket, 'close', {signal: AbortSignal.timeout(1000)});
        revoked.set(authorization, code);
        for (const subscriber of subscribers) {
            subscriber.write(respArray('message', channel, JSON.stringify({v: 1, ...control})));
        }
        const [event] = await closed;
        assert.equal(event.code, 4403);
    }

    const first = await peer('first');
    const second = await peer('second');
    await expectEjection(first, 'sheets.stale_permission_version', {
        scope: 'drive', drive_id: null, type: 'revoke_subject', subject_type: 'org_user', subject_id: 'first',
    });
    assert.equal(second.socket.readyState, WebSocket.OPEN);
    await expectEjection(second, 'sheets.tariff_feature_disabled', {scope: 'global', drive_id: null});
});
