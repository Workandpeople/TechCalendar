import assert from 'node:assert/strict';
import { test } from 'node:test';
import { bindMapboxAddress, searchMapbox } from '../../resources/js/mapbox-address.js';

const address = { id: 'address.1', place_name: '5 Avenue Anatole France, Paris', center: [2.29, 48.86] };
const other = { ...address, id: 'address.2', center: [4, 45] };
const response = features => ({ ok: true, json: async () => ({ features }) });

test('only the selected address is requested permanently, by ID rather than rank', async t => {
    const calls = [];
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        assert.equal(url.pathname, '/search/geocode/v6/forward');
        assert.equal(url.searchParams.get('q'), '5 Av & Paris');
        assert.equal(url.searchParams.get('format'), 'v5');
        assert.equal(options.cache, 'no-store');
        calls.push(url.searchParams.get('permanent'));
        return response(calls.length === 1 ? [address, other] : [other, { ...address, center: [2.3, 48.9] }]);
    });
    const args = ['5 Av & Paris', 'public-test', new AbortController().signal];
    const [suggestion] = await searchMapbox(...args);
    const result = await searchMapbox(...args, suggestion.id);
    assert.deepEqual(result.center, [2.3, 48.9]);
    assert.deepEqual(calls, ['false', 'true']);
});

test('never saves temporary coordinates if the permanent lookup fails or returns a different address', async t => {
    const replies = [{ ok: false }, response([other]), response([{ ...address, center: [0, 0] }])];
    t.mock.method(globalThis, 'fetch', async () => replies.shift());
    for (let i = 0; i < 3; i++) {
        await assert.rejects(searchMapbox('Paris', 'public-test', new AbortController().signal, address.id));
    }
    assert.equal(replies.length, 0);
});

test('a late selection cannot populate the next address or a reopened modal', async t => {
    const originalDocument = globalThis.document;
    t.after(() => { globalThis.document = originalDocument; });
    let choose, finish, input, timer;
    globalThis.document = { createElement: () => ({ addEventListener: (_, fn) => { choose = fn; } }) };
    const list = { parentElement: {}, classList: { add() {}, remove() {} }, setAttribute() {}, replaceChildren() {}, appendChild() {} };
    const addressInput = { value: 'Paris', parentElement: { querySelector: () => list }, setCustomValidity() {},
        addEventListener: (_, fn) => { input = fn; }, removeEventListener() {} };
    const fields = { addressInput, latInput: {}, lngInput: {}, token: 'public-test' };
    t.mock.method(globalThis, 'setTimeout', fn => { timer = fn; });
    t.mock.method(globalThis, 'fetch', async url => url.searchParams.get('permanent') === 'true'
        ? new Promise(resolve => { finish = resolve; }) : response([address]));
    bindMapboxAddress(fields);
    for (const reset of [() => input(), () => bindMapboxAddress(fields)]) {
        input();
        await timer();
        const request = choose();
        reset();
        finish(response([address]));
        await request;
        assert.equal(addressInput.value, 'Paris');
        assert.equal(fields.latInput.value, '');
        assert.equal(fields.lngInput.value, '');
    }
});
