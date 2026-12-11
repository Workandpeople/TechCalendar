import test from 'node:test';
import assert from 'node:assert/strict';
import { measurePage } from '../../resources/js/admin-performance.js';

test('measures a read-only request from the browser without following redirects', async () => {
    const times = [100, 145, 180];
    const result = await measurePage(async (url, options) => {
        assert.equal(url, '/v2/dossiers?status=report');
        assert.equal(options.method, 'GET');
        assert.equal(options.redirect, 'manual');
        assert.equal(options.credentials, 'same-origin');
        assert.deepEqual(options.headers, { Accept: 'application/json' });
        return new Response('test');
    }, '/v2/dossiers?status=report', true, { now: () => times.shift() });

    assert.deepEqual(result, { text: 'HTTP 200 · en-têtes 45 ms · réponse complète 80 ms', stop: false });
});

test('stops the suite if a probe is redirected or exceeds its budget', async () => {
    const redirect = await measurePage(async () => ({ type: 'opaqueredirect', status: 0 }), '/', false);
    const timeout = await measurePage((_url, { signal }) => new Promise((_resolve, reject) => {
        signal.addEventListener('abort', reject, { once: true });
    }), '/', false, { timeout: 1 });
    assert.deepEqual(redirect, { text: 'Redirection non suivie', stop: true });
    assert.deepEqual(timeout, { text: 'Délai dépassé', stop: true });
});
