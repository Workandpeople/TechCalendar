import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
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

for (const [name, path, titleStart, titleEnd, subEnd, lotData, row] of [
    ['lot', '../../resources/views/manager/lots/show.blade.php', 'function defaultGlobalPlusTitle(', 'function defaultGlobalPlusSubTitle(', 'let globalPlusPollTimer;',
        { name: 'LOT 320' }, { id: 1, internal_reference: 'OP-123' }],
    ['planning', '../../resources/views/planner/book.blade.php', 'const defaultConfirmationGlobalPlusTitle =', 'const defaultConfirmationGlobalPlusSubTitle =',
        'const selectedConfirmationGlobalPlusInstaller =', {}, { id: 1, internal_reference: 'OP-123', lot_name: 'LOT 320' }],
]) {
    test(`the ${name} screen sends the internal reference as title and the lot name as subtitle`, () => {
        const source = readFileSync(new URL(path, import.meta.url), 'utf8');
        const block = source.slice(source.indexOf(titleStart), source.indexOf(subEnd));
        assert.ok(block.includes(titleEnd));
        const functions = name === 'lot' ? ['defaultGlobalPlusTitle', 'defaultGlobalPlusSubTitle']
            : ['defaultConfirmationGlobalPlusTitle', 'defaultConfirmationGlobalPlusSubTitle'];
        const helpers = runInNewContext(`${block}; [${functions.join(',')}];`, { lotDetailCurrentLot: lotData });
        assert.equal(helpers[0](row), 'OP-123');
        assert.equal(helpers[1](row), 'LOT 320');
    });
}
