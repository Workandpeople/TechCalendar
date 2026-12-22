import assert from 'node:assert/strict';
import test from 'node:test';
import { directions, search, style } from '../../resources/js/ign-geo.js';

test('cartography loads only the IGN raster with attribution', () => {
    const plan = style('light').sources.plan;
    assert.match(plan.attribution, /IGN/);
    assert.equal(new URL(plan.tiles[0]).hostname, 'data.geopf.fr');
    assert.match(plan.tiles[0], /TILEMATRIX=\{z\}&TILEROW=\{y\}&TILECOL=\{x\}/);
});

test('autocomplete returns the existing CRM fields and never sends the legacy token', async t => {
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        assert.equal(url.origin, 'https://data.geopf.fr');
        assert.equal(url.searchParams.get('q'), '5 avenue & Paris');
        assert.equal(url.searchParams.get('limit'), '6');
        assert.ok(!url.href.includes('private-token'));
        assert.equal(options.credentials, 'omit');
        assert.equal(options.referrerPolicy, 'no-referrer');
        return Response.json({ features: [
            { geometry: { coordinates: [2.29, 48.86] }, properties: {
                id: '75107_0306_00005', label: '5 Avenue Anatole France 75007 Paris',
                name: '5 Avenue Anatole France', postcode: '75007', city: 'Paris', type: 'housenumber',
            } },
            { geometry: { coordinates: [0, 0] }, properties: { label: 'bad', postcode: '75001' } },
        ] });
    });
    const { data } = await search('5 avenue & Paris', 'private-token', { limit: 6 });
    assert.equal(data.features.length, 1);
    const [feature] = data.features;
    assert.deepEqual(feature.center, [2.29, 48.86]);
    assert.equal(feature.text, '5 Avenue Anatole France');
    assert.deepEqual(feature.context.map(c => c.text), ['75007', 'Paris']);
});

test('car routes use longitude first and reject failures and malformed geometry', async t => {
    const line = { type: 'LineString', coordinates: [[2.3, 48.8], [2.4, 48.9]] };
    const fetch = t.mock.method(globalThis, 'fetch', async url => {
        assert.equal(url.searchParams.get('start'), '2.3,48.8');
        assert.equal(url.searchParams.get('end'), '2.4,48.9');
        assert.equal(url.searchParams.get('timeUnit'), 'second');
        assert.equal(url.searchParams.get('distanceUnit'), 'meter');
        assert.ok(!url.href.includes('private-token'));
        return Response.json({ geometry: line, distance: 5200, duration: 300 });
    });
    const get = signal => directions({ lat: 48.8, lng: 2.3 }, { lat: 48.9, lng: 2.4 }, 'private-token', signal);
    assert.deepEqual((await get()).data.routes[0].geometry, line);
    fetch.mock.mockImplementation(async () => Response.json({ geometry: { type: 'Point' } }));
    await assert.rejects(get(), /incomplet/);
    fetch.mock.mockImplementation(async () => new Response('', { status: 429 }));
    await assert.rejects(get(), /429/);
    await assert.rejects(get(AbortSignal.abort()), { name: 'AbortError' });
    assert.equal(fetch.mock.callCount(), 3);
});

test('moving away from a tooltip cancels an active IGN request', async t => {
    const hover = new AbortController();
    t.mock.method(globalThis, 'fetch', async (_url, { signal }) => {
        hover.abort();
        signal.throwIfAborted();
        throw new Error('Fetch was not aborted');
    });
    await assert.rejects(directions({ lat: 48.8, lng: 2.3 }, { lat: 48.9, lng: 2.4 }, null, hover.signal), { name: 'AbortError' });
});
