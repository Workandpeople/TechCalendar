import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/views/planner/book.blade.php', import.meta.url), 'utf8');
const filters = source.slice(source.indexOf('const bookingLotDefaultStatusFilter ='),
    source.indexOf('const hydrateBookingLotFilters ='));

test('lot filters compose accent-insensitive search, department, workflow and the all-states option', () => {
    const make = (name, department, status, processing) => ({
        dataset: { lotFilterSearch: name, lotFilterDepartment: department, lotFilterStatus: status, lotFilterProcessing: processing },
        classList: { toggle() {} },
    });
    const rows = [
        make('Établissements Test', '75', 'pending', 'physical'),
        make('Établissements Test', '75', 'placed', 'physical'),
        make('Établissements Test', '77', 'pending', 'contact'),
        make('Autre site', '75', 'pending', 'physical'),
        make('Établissements Test', '75', 'problem', 'physical'),
        make('Établissements Test', '75', 'cancelled', 'physical'),
    ];
    const controls = { search: { value: ' ETABLISSEMENTS ' }, department: { value: '75' },
        status: { value: 'pending' }, processing: { value: 'physical' } };
    const summary = {};
    const details = {
        dataset: { bookingLotId: '37' },
        querySelectorAll: () => rows,
        querySelector: selector => selector === '.booking-lot-filter-summary' ? summary
            : controls[selector.match(/"(\w+)"/)?.[1]] ?? null,
    };
    const apply = runInNewContext(`${filters}\n() => applyBookingLotFilters(details, { persist: false });`, { details });
    apply();
    assert.deepEqual(rows.map(row => row.hidden), [false, true, true, true, false, true]);
    assert.match(summary.textContent, /^2 dossier/);
    controls.status.value = 'all';
    apply();
    assert.deepEqual(rows.map(row => row.hidden), [false, false, true, true, false, false]);
    controls.status.value = 'problem';
    apply();
    assert.deepEqual(rows.map(row => row.hidden), [true, true, true, true, false, true]);
    controls.status.value = 'pending_only';
    apply();
    assert.deepEqual(rows.map(row => row.hidden), [false, true, true, true, true, true]);
    controls.status.value = 'cancelled';
    apply();
    assert.deepEqual(rows.map(row => row.hidden), [true, true, true, true, true, false]);
});
