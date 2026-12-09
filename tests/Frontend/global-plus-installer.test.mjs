import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
import { applyInstallerSuggestion, normalizeInstallerSiren } from '../../resources/js/global-plus-installer-lookup.js';

test('normalizes only nine digit SIRENs, including spaced input', () => {
    assert.equal(normalizeInstallerSiren('123 456 789'), '123456789');
    assert.equal(normalizeInstallerSiren('12345678900012'), '');
    assert.equal(normalizeInstallerSiren('SIREN123456789'), '');
});

test('public lookup fills missing coordinates without replacing manual data or injecting a phone', () => {
    const fields = { address: { value: '' }, city: { value: '' }, phone: { value: '01 23 45 67 89' } };
    const saved = new Map();
    applyInstallerSuggestion(fields, { address: '12 rue Test', city: 'Paris', phone: null }, saved);
    assert.equal(fields.address.value, '12 rue Test');
    assert.equal(fields.city.value, 'Paris');
    assert.equal(fields.phone.value, '01 23 45 67 89');
    fields.city.value = 'Ville corrigée';
    applyInstallerSuggestion(fields, { address: '14 rue Test', city: 'Paris' }, saved);
    assert.equal(fields.address.value, '14 rue Test');
    assert.equal(fields.city.value, 'Ville corrigée');
});

const forms = [
    ['manager', 'resources/views/manager/lots/show.blade.php', 'physicalGlobalPlus', 'currentGlobalPlusReferences',
        'function populateGlobalPlusReferences(', 'function selectedGlobalPlusInstaller()', 'populateGlobalPlusReferences', 'option'],
    ['planner', 'resources/views/planner/book.blade.php', 'confirmationGlobalPlus', 'confirmationGlobalPlusReferences',
        'const populateConfirmationGlobalPlusReferences =', 'const loadConfirmationGlobalPlusReferences =', 'populateConfirmationGlobalPlusReferences', 'bookingGlobalPlusOption'],
];

for (const [name, file, prefix, references, start, end, populate, option] of forms) {
    const source = readFileSync(new URL(`../../${file}`, import.meta.url), 'utf8');
    const body = source.slice(source.indexOf(start), source.indexOf(end));
    for (const addressId of [901, 0]) {
        for (const inDirectory of [true, false]) {
            test(`${name}: restores ${addressId ? 'selected' : 'manual'} installer, directory present=${inDirectory}`, () => {
                const elements = {};
                const context = {
                    document: { getElementById: () => ({ textContent: '' }) },
                    Event,
                    [prefix + 'Form']: new EventTarget(),
                    [references]: null,
                    [option]: (label, value = '', selected = false) => `<option value="${value}"${selected ? ' selected' : ''}>${label}</option>`,
                };
                for (const field of ['Client', 'Submit', 'Version', 'Installer', 'Controller', 'ControllerSummary',
                    'InstallerName', 'InstallerSiren', 'InstallerAddress', 'InstallerPostalCode', 'InstallerCity',
                    'InstallerPhone', 'Title', 'SubTitle', 'Precariousness', 'SendDocuments']) {
                    const label = { hidden: false };
                    const element = { value: '', disabled: false, readOnly: false, closest: () => label };
                    Object.defineProperty(element, 'innerHTML', {
                        set(html) { this.value = html.match(/value="([^"]*)" selected/)?.[1] || ''; },
                    });
                    elements[field] = element;
                    context[prefix + field] = element;
                }
                const suffix = name === 'manager' ? 'GlobalPlus' : 'ConfirmationGlobalPlus';
                context[`update${suffix}ClientSelection`] = () => {};
                context[`fill${suffix}InstallerFieldsFromSelection`] = () => {
                    throw new Error('A saved snapshot must not be overwritten by the live directory');
                };
                context.appointment = { global_plus_demand_id: '5655', installer_name: 'Wrong suggestion' };
                context.savedReferences = {
                    existing_installer: {
                        address_id: addressId, name: 'Saved installer', siren: '123456789',
                        address: '12 Rue Test', postal_code: '75002', city: 'Paris', phone: '0600000000',
                    },
                    suggested_installer_address_id: 999,
                    installers: inDirectory ? [{ address_id: 901, name: 'Changed directory entry' }] : [],
                };
                runInNewContext(`${body}; ${populate}(appointment, savedReferences);`, context);
                assert.equal(elements.Installer.value, addressId ? '901' : '');
                assert.equal(elements.Installer.disabled, true);
                assert.equal(elements.InstallerName.value, 'Saved installer');
                assert.equal(elements.InstallerSiren.value, '123456789');
                assert.equal(elements.InstallerAddress.value, '12 Rue Test');
                assert.equal(elements.InstallerPostalCode.value, '75002');
                assert.equal(elements.InstallerCity.value, 'Paris');
                assert.equal(elements.InstallerPhone.value, '0600000000');
                assert.equal(elements.InstallerName.readOnly, true);
                assert.equal(elements.Title.closest('label').hidden, true);
                assert.equal(elements.SubTitle.closest('label').hidden, true);
                // Opening another dossier must not retain the prior dossier's installer or readonly state.
                context.appointment = { installer_name: 'New installer' };
                context.savedReferences = {
                    installers: [], existing_installer: null,
                    default_title: 'Référence Interne', default_sub_title: 'REF-INTERNE-01',
                };
                context[`fill${suffix}InstallerFieldsFromSelection`] = () => {};
                runInNewContext(`${populate}(appointment, savedReferences);`, context);
                assert.equal(elements.Installer.value, '');
                assert.equal(elements.Installer.disabled, false);
                assert.equal(elements.InstallerName.value, 'New installer');
                assert.equal(elements.InstallerName.readOnly, false);
                assert.equal(elements.InstallerCity.value, '');
                assert.equal(elements.Title.value, 'Référence Interne');
                assert.equal(elements.SubTitle.value, 'REF-INTERNE-01');
                assert.equal(elements.Title.closest('label').hidden, false);
                assert.equal(elements.SubTitle.closest('label').hidden, false);
            });
        }
    }
}
