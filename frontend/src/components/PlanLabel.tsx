/** Labels staff can put on a hosting plan (HO-98), in the colours of the extension labels. */
export const PLAN_LABELS: Record<string, string> = { popular: 'POPULAR', recommended: 'RECOMMENDED', best_value: 'BEST VALUE', new: 'NEW' };
const COLOURS: Record<string, string> = { popular: 'hot', recommended: 'sale', best_value: 'new', new: 'new' };

export function PlanLabel({ label, className }: { label: string; className?: string }) {
  const text = PLAN_LABELS[label];
  if (!text) return null;
  return <span className={`pc-promo pc-promo--${COLOURS[label]}${className ? ` ${className}` : ''}`}>{text}</span>;
}
