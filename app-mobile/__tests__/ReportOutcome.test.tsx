import React from 'react';
import ReactTestRenderer from 'react-test-renderer';
import { ReportOutcome } from '../src/components/ReportOutcome';

test('labels all report outcomes and renders nothing without a verdict', async () => {
  let renderer!: ReactTestRenderer.ReactTestRenderer;
  await ReactTestRenderer.act(async () => {
    renderer = ReactTestRenderer.create(<ReportOutcome />);
  });
  expect(renderer.toJSON()).toBeNull();
  for (const [outcome, label] of [
    ['satisfactory', 'Satisfaisant'],
    ['unsatisfactory', 'Non satisfaisant'],
    ['unverifiable', 'Inaccessible / non vérifiable'],
  ] as const) {
    await ReactTestRenderer.act(async () => {
      renderer.update(<ReportOutcome outcome={outcome} />);
    });
    expect(renderer.toJSON()).toMatchObject({ props: { accessibilityLabel: label } });
  }
  await ReactTestRenderer.act(async () => renderer.unmount());
});
