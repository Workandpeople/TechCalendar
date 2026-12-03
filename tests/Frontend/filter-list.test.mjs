import assert from 'node:assert/strict';
import { test } from 'node:test';
import { filterListUrl, createFilterLoader, initFilterLists } from '../../resources/js/filter-list.js';

const settle = () => new Promise(resolve => setImmediate(resolve));
const url = new URL('https://example.test/manager/users');
function fixture() {
    const requests = [], events = [], timers = new Map(); let next = 0;
    const browser = { clearTimeout: id => timers.delete(id), setTimeout(fn, ms) { timers.set(++next, { fn, ms }); return next; },
        fetch(url, options) { return new Promise((resolve, reject) => requests.push({ url, options, resolve, reject })); } };
    const loader = createFilterLoader(browser, { pending: () => events.push('pending'), success: () => events.push('success'), failure: () => events.push('failure') });
    const tick = ms => { for (const [id, timer] of [...timers]) if (timer.ms === ms) { timers.delete(id); timer.fn(); } };
    return { requests, events, loader, tick };
}
test('keeps multiple selections and resets pagination when filtering', () => {
    assert.equal(filterListUrl(url, new URLSearchParams('page=3&role=0&department[]=01&department[]=02&q=Test')).search,
        '?department%5B%5D=01&department%5B%5D=02&q=Test&role=0');
});
test('keeps delegate company and CEE selections together when building a status filter URL', () => {
    const filtered = filterListUrl(new URL('https://example.test/espace-client'), new URLSearchParams(
        'page=3&company_ids[]=12&company_ids[]=24&service_ids[]=119&status=report&lot=LOT+299'));
    assert.deepEqual(filtered.searchParams.getAll('company_ids[]'), ['12', '24']);
    assert.deepEqual(filtered.searchParams.getAll('service_ids[]'), ['119']);
    assert.equal(filtered.searchParams.get('status'), 'report');
    assert.equal(filtered.searchParams.get('lot'), 'LOT 299');
    assert.equal(filtered.searchParams.has('page'), false);
});
test('cancels older requests and debounces typing while sending same-origin credentials', async () => {
    const ui = fixture(); ui.loader.load(url); ui.loader.load(url, { delay: 350 });
    assert.equal(ui.requests[0].options.signal.aborted, true);
    ui.requests[0].resolve({ ok: true, text: async () => 'old' }); await settle();
    assert.equal(ui.events.includes('success'), false);
    ui.tick(350); ui.requests[1].resolve({ ok: true, text: async () => 'new' }); await settle();
    assert.equal(ui.events.at(-1), 'success');
    assert.equal(ui.requests[1].options.cache, 'no-store');
    assert.equal(ui.requests[1].options.credentials, 'same-origin');
});
test('rejects authentication redirects server failures and request timeouts without replacing results', async () => {
    for (const response of [{ ok: true, redirected: true }, { ok: false, status: 500 }]) {
        const ui = fixture(); ui.loader.load(url); ui.requests[0].resolve(response); await settle();
        assert.equal(ui.events.at(-1), 'failure');
    }
    const ui = fixture(); ui.loader.load(url); ui.tick(20000);
    ui.requests[0].reject(Object.assign(new Error('aborted'), { name: 'AbortError' })); await settle();
    assert.equal(ui.events.at(-1), 'failure');
});

test('paginates an implicit default filter and keeps pending search values on category changes', () => {
    const handlers = {}, requests = [];
    const fields = [{ name: 'status', value: 'active', tagName: 'SELECT', options: [{ value: 'active' }], dispatchEvent() {} },
        { name: 'q', value: '', tagName: 'INPUT' }];
    const form = { action: url.href, elements: fields, after() {}, addEventListener() {} };
    const listing = { dataset: { ajaxList: 'users' }, querySelector: () => form, setAttribute() {},
        addEventListener: (name, handler) => { handlers[name] = handler; } };
    const root = { querySelectorAll: () => [listing],
        createElement: () => ({ setAttribute() {}, hidden: false, textContent: '' }) };
    const browser = { location: url, addEventListener() {}, clearTimeout() {}, setTimeout: () => 1,
        Event: class { constructor(type) { this.type = type; } },
        FormData: class { *[Symbol.iterator]() { for (const field of fields) yield [field.name, field.value]; } },
        fetch(href) { requests.push(new URL(href)); return new Promise(() => {}); } };
    initFilterLists(root, browser);
    const click = (href, category = false) => {
        let prevented = false;
        const link = { href, target: '', hasAttribute: () => false, matches: () => category,
            closest: () => category ? null : {} };
        handlers.click({ button: 0, target: { closest: () => link }, preventDefault() { prevented = true; } });
        assert.equal(prevented, true);
        return requests.at(-1);
    };
    // The rendered default is active even when the initial URL has no status parameter.
    assert.equal(click(`${url}?page=2`).searchParams.get('page'), '2');
    fields[1].value = 'Pending search';
    const filtered = click(`${url}?page=3`);
    assert.equal(filtered.searchParams.has('page'), false);
    assert.equal(filtered.searchParams.get('q'), 'Pending search');
    const category = click(`${url}?status=disabled`, true);
    assert.equal(category.searchParams.get('status'), 'disabled');
    assert.equal(category.searchParams.get('q'), 'Pending search');
});

test('lets view switches navigate normally even when they share the filter form pathname', () => {
    const handlers = {}, requests = [];
    const action = 'https://example.test/manager/lots';
    const form = { action, elements: [], after() {}, addEventListener() {} };
    const listing = { dataset: { ajaxList: 'lots' }, querySelector: () => form, setAttribute() {},
        addEventListener: (name, handler) => { handlers[name] = handler; } };
    const root = { querySelectorAll: () => [listing], createElement: () => ({ setAttribute() {} }) };
    const browser = { location: new URL(action), addEventListener() {},
        FormData: class { *[Symbol.iterator]() {} },
        fetch(href) { requests.push(href); } };
    initFilterLists(root, browser);
    for (const href of [action + '?view=dossiers', action]) {
        const link = { href, hasAttribute: attribute => attribute === 'data-ajax-list-native' };
        handlers.click({ button: 0, target: { closest: () => link }, preventDefault() { assert.fail('Navigation intercepted'); } });
    }
    assert.deepEqual(requests, []);
});

test('keeps the CEE multiselect synchronized on category links reset and browser history without extra submissions', () => {
    const handlers = {}, browserHandlers = {}, requests = [], syncEvents = [];
    const select = { name: 'service_ids[]', tagName: 'SELECT', multiple: true,
        options: [{ value: '11', selected: true }, { value: '22', selected: true }],
        dispatchEvent: event => syncEvents.push(event.type) };
    const status = { name: 'status', tagName: 'SELECT', value: '', options: [{ value: '' }], dispatchEvent() {} };
    const form = { action: 'https://example.test/espace-client', elements: [select, status], after() {}, addEventListener() {} };
    const listing = { dataset: { ajaxList: 'client-dossiers' }, querySelector: () => form, setAttribute() {},
        addEventListener: (name, handler) => { handlers[name] = handler; } };
    const root = { querySelectorAll: () => [listing], createElement: () => ({ setAttribute() {} }) };
    const browser = { location: new URL(form.action), clearTimeout() {}, setTimeout: () => 1,
        addEventListener: (name, handler) => { browserHandlers[name] = handler; },
        Event: class { constructor(type) { this.type = type; } },
        FormData: class { *[Symbol.iterator]() {
            for (const option of select.options) if (option.selected) yield [select.name, option.value];
            yield [status.name, status.value];
        } },
        fetch(href) { requests.push(new URL(href)); return new Promise(() => {}); } };
    initFilterLists(root, browser);
    const click = (href, category = false, pagination = false) => {
        const link = { href, target: '', hasAttribute: () => false, matches: () => category, closest: () => pagination ? {} : null };
        handlers.click({ button: 0, target: { closest: () => link }, preventDefault() {} });
        return requests.at(-1);
    };
    const page = click(`${form.action}?service_ids[0]=11&service_ids[1]=22&page=2`, false, true);
    assert.equal(page.searchParams.get('page'), '2');
    assert.deepEqual(select.options.map(option => option.selected), [true, true]);
    const category = click(`${form.action}?status=report`, true);
    assert.deepEqual(category.searchParams.getAll('service_ids[]'), ['11', '22']);
    assert.equal(category.searchParams.get('status'), 'report');
    click(form.action);
    assert.equal(select.options.some(option => option.selected), false);
    browser.location = new URL(`${form.action}?service_ids[0]=22&status=pending`);
    browserHandlers.popstate();
    assert.deepEqual(select.options.map(option => option.selected), [false, true]);
    assert.equal(status.value, 'pending');
    assert.deepEqual(syncEvents, Array(4).fill('techcalendar:selection-sync'));
    assert.equal(requests.length, 4);
});

test('preserves the processing filter on Report Genius only and refreshes the current page after saving', () => {
    const handlers = {}, requests = [];
    const fields = [
        { name: 'status', value: '', tagName: 'SELECT', options: [{ value: '' }], dispatchEvent() {} },
        { name: 'processing', value: 'pending', tagName: 'SELECT', options: [{ value: '' }], dataset: { filterStatuses: 'all report' }, dispatchEvent() {} },
    ];
    const action = 'https://example.test/espace-client';
    const form = { action, elements: fields, after() {}, addEventListener() {} };
    const listing = { dataset: { ajaxList: 'client-dossiers' }, querySelector: () => form, setAttribute() {},
        addEventListener: (name, handler) => { handlers[name] = handler; } };
    const root = { querySelectorAll: () => [listing], createElement: () => ({ setAttribute() {} }) };
    const browser = { location: new URL(action + '?processing=pending&page=2'), addEventListener() {}, clearTimeout() {}, setTimeout: () => 1,
        Event, FormData: class { *[Symbol.iterator]() { for (const field of fields) yield [field.name, field.value]; } },
        fetch(href) { requests.push(new URL(href)); return new Promise(() => {}); } };
    initFilterLists(root, browser);
    handlers['techcalendar:refresh-filter-list']();
    assert.equal(requests[0].searchParams.get('page'), '2');
    const category = status => {
        const link = { href: action + '?status=' + status, target: '', hasAttribute: () => false, matches: () => true, closest: () => null };
        handlers.click({ button: 0, target: { closest: () => link }, preventDefault() {} });
        return requests.at(-1);
    };
    assert.equal(category('report').searchParams.get('processing'), 'pending');
    assert.equal(category('problem').searchParams.has('processing'), false);
    assert.equal(fields[1].value, '');
});
