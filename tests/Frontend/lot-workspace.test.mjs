import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { lotEditFields, lotFollowUpPayload } from '../../resources/js/lot-workspace.js';

test('follow-up posts both concurrency guards and never grants public visibility', () => {
    const fields = Object.fromEntries(Object.entries({ status: 'problem', comment: '  Client NRP  ', recall_date: '2026-12-02', recall_time: '10:30' })
        .map(([key, value]) => [key, { value }]));
    assert.deepEqual(lotFollowUpPayload({ row_version: 'abc', version: 12 }, fields), {
        row_version: 'abc', version: 12, status: 'problem', comment: 'Client NRP', recall_date: '2026-12-02', recall_time: '10:30',
    });
});

test('lot information editing excludes placement proof and external system identifiers', () => {
    const names = lotEditFields.map(([name]) => name);
    for (const field of ['address', 'customer_phone', 'internal_reference', 'beneficiary_address']) assert.ok(names.includes(field));
    for (const field of ['appointment_id', 'technician_id', 'starts_at', 'physical_satisfaction', 'global_plus_demand_id', 'external_reference']) {
        assert.ok(!names.includes(field));
    }
});

for (const [name, path, fieldPrefix] of [
    ['lot', '../../resources/views/manager/lots/show.blade.php', 'lot_physical_global_plus'],
    ['planning', '../../resources/views/planner/book.blade.php', 'booking_confirmation_global_plus'],
]) {
    test(`the ${name} Global+ screen displays the labels computed by the server, not editable payload values`, () => {
        const source = readFileSync(new URL(path, import.meta.url), 'utf8');
        for (const field of ['title', 'sub_title']) {
            assert.match(source, new RegExp(`id="${fieldPrefix}_${field}"[^>]+readonly`));
            assert.match(source, new RegExp(`\\.value = \\w+\\.default_${field}\\b`));
        }
        assert.doesNotMatch(source, /(?:title|sub_title): (?:physicalGlobalPlus|confirmationGlobalPlus)/);
    });
}
