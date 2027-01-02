import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { PLAN_LABELS, PlanLabel } from './PlanLabel';

describe('PlanLabel', () => {
  it('shows each label in words', () => {
    render(
      <>
        {Object.keys(PLAN_LABELS).map((label) => (
          <PlanLabel key={label} label={label} />
        ))}
      </>,
    );
    for (const text of ['POPULAR', 'RECOMMENDED', 'BEST VALUE', 'NEW']) expect(screen.getByText(text)).toHaveClass('pc-promo');
  });

  it('shows nothing for no label or one it does not know', () => {
    const { container } = render(
      <>
        <PlanLabel label="none" />
        <PlanLabel label="<b>x</b>" />
      </>,
    );
    expect(container).toBeEmptyDOMElement();
  });
});
