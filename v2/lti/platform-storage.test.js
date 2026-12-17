// Run with: node v2/lti/platform-storage.test.js
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');

const source = fs.readFileSync(__dirname + '/platform-storage.js', 'utf8');
const verifyUrl = 'https://tool.example/fluencybuilder/v2/lti/launch.php';

async function run(config, reply, fetchReply) {
    let listener;
    let destination = '';
    let fetchBody = null;
    const status = { textContent: '' };
    const frame = {
        postMessage(message, origin) {
            assert.equal(origin, 'https://sso.canvaslms.com');
            setImmediate(() => listener({
                origin: reply.origin ?? origin,
                source: frame,
                data: {
                    subject: `${message.subject}.response`,
                    message_id: message.message_id,
                    key: message.key,
                    value: reply.value ?? message.value,
                    ...(reply.error ? { error: reply.error } : {}),
                },
            }));
        },
    };
    const window = {
        parent: { frames: { post_message_forwarding: frame } },
        opener: null,
        location: {
            href: verifyUrl, origin: 'https://tool.example',
            replace(url) { destination = url; },
        },
        addEventListener(name, fn) { assert.equal(name, 'message'); listener = fn; },
        removeEventListener() { listener = null; },
    };
    const document = {
        getElementById(id) {
            return id === 'fbv2-lti-config' ? { textContent: JSON.stringify(config) } : status;
        },
    };
    const fetch = async (_url, options) => {
        fetchBody = options.body;
        return { ok: fetchReply.ok, json: async () => fetchReply.body };
    };
    vm.runInNewContext(source, {
        window, document, fetch, crypto: webcrypto, URL, URLSearchParams,
        Uint8Array, setTimeout: (fn, ms) => setTimeout(fn, Math.min(ms, 40)), clearTimeout,
    });
    await new Promise((resolve) => setTimeout(resolve, 60));
    return { destination, status: status.textContent, fetchBody };
}

(async () => {
    const base = { target: 'post_message_forwarding', origin: 'https://sso.canvaslms.com', key: 'fbv2_lti_state_abc' };
    const put = await run({ ...base, mode: 'put', value: 'browser-proof', authorizationUrl: 'https://sso.canvaslms.com/auth' }, {}, {});
    assert.equal(put.destination, 'https://sso.canvaslms.com/auth');

    const get = await run({ ...base, mode: 'get', state: 'abc', idToken: 'jwt', verifyUrl }, { value: 'browser-proof' }, { ok: true, body: { redirect: 'https://tool.example/fluencybuilder/v2/assignment.php?id=2' } });
    assert.equal(get.destination, 'https://tool.example/fluencybuilder/v2/assignment.php?id=2');
    assert.equal(get.fetchBody.get('binding_proof'), 'browser-proof');

    const rejected = await run({ ...base, mode: 'get', state: 'abc', idToken: 'jwt', verifyUrl }, { value: 'wrong-proof' }, { ok: false, body: { error: 'Canvas browser storage did not match this launch.' } });
    assert.equal(rejected.destination, '');
    assert.match(rejected.status, /did not match/);

    const foreign = await run({ ...base, mode: 'get', state: 'abc', idToken: 'jwt', verifyUrl }, { origin: 'https://evil.example', value: 'browser-proof' }, { ok: true, body: { redirect: 'https://tool.example/fluencybuilder/v2/assignment.php?id=2' } });
    assert.equal(foreign.destination, '');
    assert.equal(foreign.fetchBody, null);
    assert.match(foreign.status, /did not respond/);
    process.stdout.write('Platform Storage handoff passed\n');
})().catch((error) => {
    process.stderr.write(`${error.stack}\n`);
    process.exitCode = 1;
});
