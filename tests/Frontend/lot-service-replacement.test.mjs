import { test } from 'node:test';
import assert from 'node:assert/strict';
import { initLotServiceReplacement } from '../../resources/js/lot-service-replacement.js';

function setup(t) {
    const original = globalThis.Option;
    globalThis.Option = class {
        constructor(text, value) { this.text = text; this.value = String(value); }
    };
    t.after(() => { if (original) globalThis.Option = original; else delete globalThis.Option; });
    const input = () => ({ addEventListener(event, handler) { this[event] = handler; }, value: '' });
    const source = { ...input(), replaceChildren(option) { this.options = [option]; this.value = ''; }, add(option) { this.options.push(option); } };
    const target = { ...input(), options: [new Option('Fiche A', 1), new Option('Fiche B', 2)] };
    const confirm = { ...input(), closest: () => ({}) };
    const result = { replaceChildren() { this.lines = []; }, append(line) { this.lines.push(line.textContent); } };
    const save = {}, current = {};
    const form = { ...input(), elements: { _token: { value: 'test' } }, querySelector: () => save };
    const nodes = {
        '[name="source_service_id"]': source, 'select[name="service_id"]': target,
        '[data-original-service]': current, '[data-service-result]': result,
        '[data-target-wrap]': { querySelector: () => ({}) }, '[name="service_confirmation"]': confirm,
    };
    initLotServiceReplacement({
        createElement: () => ({}),
        querySelectorAll: () => [{ closest: () => form, querySelector: selector => nodes[selector] ?? {} }],
    });
    const open = () => form['lot:edit-service']({ detail: {
        service_id: 1, service_preview_url: '/preview', service_sources: [{ id: 1, count: 4 }, { id: 2, count: 2 }],
    } });
    open();
    return { source, target, save, confirm, current, open, result };
}

test('replacing one sheet requires explicit confirmation and opening another lot resets it', async t => {
    const { source, target, save, confirm, current, open, result } = setup(t);
    const response = { changed: 2, unchanged: 4, variants: [{ name: 'Fiche A', count: 2 }],
        excluded: {}, confirmation: 'token', without_date: 1, other: 4 };
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        assert.equal(url, '/preview');
        assert.deepEqual(JSON.parse(options.body), { source_service_id: 2, service_id: 1 });
        return { ok: true, json: async () => response };
    });
    assert.equal(current.value, 1);
    assert.equal(current.disabled, false);
    assert.equal(target.disabled, true);
    assert.equal(source.options.length, 3);
    source.value = '2';
    source.change();
    assert.equal(current.disabled, true);
    assert.equal(save.disabled, true);
    target.value = '1';
    await target.change();
    assert.equal(confirm.required, true);
    assert.equal(confirm.checked, false);
    assert.equal(confirm.value, 'token');
    assert.match(result.lines[0], /2.*4/);
    confirm.checked = true;
    open();
    assert.equal(confirm.checked, false);
    assert.equal(confirm.disabled, true);
    assert.equal(confirm.value, '');
    assert.equal(current.disabled, false);
});

test('a late response cannot confirm a different selection or overwrite an error', async t => {
    const { source, target, confirm, save, result } = setup(t);
    const calls = [];
    t.mock.method(globalThis, 'fetch', () => new Promise(resolve => calls.push(resolve)));
    source.value = '1';
    source.change();
    target.value = '2';
    const old = target.change();
    target.value = '3';
    const latest = target.change();
    calls[1]({ ok: false, status: 422, json: async () => ({ message: 'Fiche invalide' }) });
    await latest;
    calls[0]({ ok: true, json: async () => ({ confirmation: 'old', variants: [], excluded: {} }) });
    await old;
    assert.equal(result.textContent, 'Fiche invalide');
    assert.equal(confirm.disabled, true);
    assert.equal(save.disabled, true);
    source.value = '';
    source.change();
    assert.equal(save.disabled, false);
});
