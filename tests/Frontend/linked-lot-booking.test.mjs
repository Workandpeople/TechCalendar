import assert from 'node:assert/strict';
import { test } from 'node:test';
import { offerLinkedLotBooking } from '../../resources/js/linked-lot-booking.js';

function harness() {
    const calls = [];
    const events = [];
    let activeDialog;
    const createElement = tag => {
        const listeners = new Map();
        return {
            tag, children: [],
            append(...items) { this.children.push(...items); },
            setAttribute() {},
            addEventListener(event, callback) { listeners.set(event, callback); },
            emit(event) { return listeners.get(event)?.(); },
            showModal() { activeDialog = this; },
            close() { activeDialog = null; },
            remove() {},
        };
    };
    const root = { createElement, querySelector: () => ({ content: 'csrf-fixture' }), body: createElement('body'),
        dispatchEvent: event => events.push(event.type) };
    const browser = {
        location: { href: 'https://crm.test/planner/book', origin: 'https://crm.test' },
        setTimeout, clearTimeout, CustomEvent,
        fetch: async (url, options) => {
            calls.push([url, options.method, JSON.parse(options.body), options.headers['X-CSRF-TOKEN']]);
            return Response.json({ appointment_id: 24 });
        },
    };
    const dialog = () => activeDialog;
    const buttons = () => activeDialog.children[1].children.at(-1).children;
    return { root, browser, dialog, buttons, calls, events };
}

const offer = { customer: 'Camille Laurent 2', address: '12 rue Test, 75012 Paris', start: '2026-12-07T10:00:00+01:00',
    technician: 'Technicien test', url: '/planner/book/lots/pair', token: 'fixture-token' };

test('opens the offer but sends no write if the user keeps only the first appointment', async () => {
    const ui = harness();
    const result = offerLinkedLotBooking({ ...offer, location_warning: 'Centre de la commune.' }, ui.root, ui.browser);
    assert.ok(ui.dialog());
    assert.equal(ui.dialog().children[0].children[0].textContent, 'Placer aussi le dossier voisin ?');
    assert.ok(ui.dialog().children[1].children.some(element => element.textContent === 'Centre de la commune.'));
    ui.buttons()[0].emit('click');
    assert.equal(await result, null);
    assert.deepEqual(ui.calls, []);
});

test('confirms the second appointment once and indicates that it is being moved when already booked', async () => {
    const ui = harness();
    const result = offerLinkedLotBooking({ ...offer, move: true }, ui.root, ui.browser);
    const confirm = ui.buttons()[1];
    assert.equal(confirm.textContent, 'Replacer le second RDV');
    await Promise.all([confirm.emit('click'), confirm.emit('click')]);
    assert.deepEqual(await result, { appointment_id: 24 });
    assert.deepEqual(ui.calls, [['https://crm.test/planner/book/lots/pair', 'POST', { token: 'fixture-token' }, 'csrf-fixture']]);
    assert.deepEqual(ui.events, ['techcalendar:booking-pending-changed']);
});

test('offers to replan a problem appointment without calling its old slot current', async () => {
    const ui = harness();
    const result = offerLinkedLotBooking({ ...offer, move: true, rebook_problem: true, previous_start: offer.start }, ui.root, ui.browser);
    assert.equal(ui.dialog().children[0].children[0].textContent, 'Replanifier aussi le dossier voisin ?');
    assert.ok(ui.dialog().children[1].children.some(element => element.textContent?.startsWith('Ancien créneau')));
    assert.equal(ui.buttons()[1].textContent, 'Replanifier le second RDV');
    ui.buttons()[0].emit('click');
    assert.equal(await result, null);
    assert.deepEqual(ui.calls, []);
});
