import { test } from 'node:test';
import assert from 'node:assert/strict';
import { validDossierFacetOptions, replaceDossierFacetOptions, applyDossierCounts } from '../../resources/js/dossier-list.js';

test('refreshes counts without stacking suffixes and restores the original label on failure', () => {
    const option = { textContent: 'SAV (interne)', value: 'sav', dataset: {}, selected: true };
    const form = { elements: { namedItem: () => ({ options: [option] }) } };
    applyDossierCounts(form, 'section', { sav: 8 });
    assert.equal(option.textContent, 'SAV (interne) (8)');
    applyDossierCounts(form, 'section', {});
    assert.equal(option.textContent, 'SAV (interne) (0)');
    applyDossierCounts(form, 'section', null);
    assert.equal(option.textContent, 'SAV (interne)');
    assert.ok(option.selected);
});

test('dynamic facet payloads are bounded to valid identifiers and text labels', () => {
    assert.equal(validDossierFacetOptions({ services: [{ id: 1, name: '<literal>' }], delegataires: [] }), true);
    for (const value of [null, {}, { services: [], delegataires: [null] }, { services: [{ id: '1', name: 'bad' }], delegataires: [] }])
        assert.ok(!validDossierFacetOptions(value));
});

test('replaces native options without injecting labels as markup or losing company groups', () => {
    const selects = Object.fromEntries(['service_ids[]', 'company_ids[]'].map(key => [key, { replaceChildren(...nodes) { this.nodes = nodes; } }]));
    const form = { elements: { namedItem: key => selects[key] } };
    const root = { createElement(tag) { return { tag, children: [], append(item) { this.children.push(item); } }; } };
    replaceDossierFacetOptions(form, { services: [{ id: 3, name: '<script>literal</script>' }],
        delegataires: [{ id: 4, name: 'Client démo', kind: 'client' }, { id: 5, name: 'Délégataire', kind: 'delegataire' }] }, root);
    assert.equal(selects['service_ids[]'].nodes[0].textContent, '<script>literal</script>');
    assert.equal(selects['company_ids[]'].nodes[0].label, 'Clients');
    assert.equal(selects['company_ids[]'].nodes[1].label, 'Délégataires');
});
