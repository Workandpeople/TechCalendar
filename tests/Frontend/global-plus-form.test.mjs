import assert from 'node:assert/strict';
import { test } from 'node:test';
import { updateGlobalPlusSubmit } from '../../resources/js/global-plus-form.js';

function select(value, { disabled = false, optionDisabled = false } = {}) {
    return {
        value,
        matches: () => disabled,
        selectedOptions: [{ value, matches: () => optionDisabled }],
    };
}

function setup() {
    const hint = { hidden: true, textContent: '' };
    const submit = { disabled: true };
    const form = { checkValidity: () => true, querySelector: () => hint };
    const context = {
        available: true, references: { matching_client_address_ids: [1] }, retry: false,
        client: select('1'), version: select('2'), controller: select('3'),
        clientConfirmed: { checked: false }, installer: select('4'), installerName: { value: '' },
    };
    function expectAvailability(available, message = '') {
        assert.equal(updateGlobalPlusSubmit(form, submit, context), available);
        assert.equal(submit.disabled, !available);
        assert.equal(hint.hidden, !message);
        assert.match(hint.textContent, new RegExp(message));
    }

    return { context, form, expectAvailability };
}

test('requires loaded references and prevents submission while unavailable', () => {
    const { context, expectAvailability } = setup();
    const references = context.references;
    context.references = null;
    expectAvailability(false);
    context.references = references;
    expectAvailability(true);
    context.available = false;
    expectAvailability(false);
});

test('requires a valid client, prestation and active technician to create', () => {
    const { context, expectAvailability } = setup();
    context.client = select('');
    expectAvailability(false, 'client ou délégataire');
    context.client = select('5');
    expectAvailability(false, 'client ou délégataire');
    context.client = select('1');
    context.version = select('');
    expectAvailability(false, 'prestation');
    context.version = select('2');
    context.controller = select('3', { optionDisabled: true });
    expectAvailability(false, 'technicien');
    context.controller = select('3');
    expectAvailability(true);
});

test('requires confirmation only if the client does not match automatically', () => {
    const { context, expectAvailability } = setup();
    context.references.matching_client_address_ids = [];
    expectAvailability(false, 'Confirme');
    context.clientConfirmed.checked = true;
    expectAvailability(true);
});

test('accepts a selected installer or a non-blank manual name, not a blocked installer', () => {
    const { context, expectAvailability } = setup();
    context.installer = select('');
    context.installerName.value = '   ';
    expectAvailability(false, 'installateur');
    context.installerName.value = ' Atelier ';
    expectAvailability(true);
    context.installer = select('4', { optionDisabled: true });
    expectAvailability(false, 'installateur');
});

test('keeps native validation and rechecks when a field becomes invalid', () => {
    const { form, expectAvailability } = setup();
    expectAvailability(true);
    form.checkValidity = () => false;
    expectAvailability(false, 'Vérifie');
    form.checkValidity = () => true;
    expectAvailability(true);
});

test('requires only an active technician when resuming an existing assignment', () => {
    const { context, expectAvailability } = setup();
    Object.assign(context, { retry: true, client: select('', { disabled: true }), version: select('', { disabled: true }), installer: select('') });
    expectAvailability(true);
    context.controller = select('');
    expectAvailability(false, 'technicien');
});
