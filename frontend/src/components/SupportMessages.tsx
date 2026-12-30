import { formatWhen } from '../lib/activity';
import type { SupportMessage } from '../lib/support';
import { RichText } from './RichText';

/** What was written in a ticket, oldest first, with bold, italic and lists but no links or pictures (THREAT-MODEL-SUPPORT.md SU-2). */
export function SupportMessages({ messages, label }: { messages: readonly SupportMessage[]; label: string }) {
  return (
    <ol className="pc-lines pc-messages" aria-label={label}>
      {messages.map((m, i) => (
        <li key={i} className={`pc-messages__item pc-messages__item--${m.from === 'staff' ? 'staff' : m.from === 'note' ? 'note' : 'customer'}`}>
          <p className="pc-small">
            <strong>{m.name}</strong> <span className="pc-muted">{formatWhen(m.createdAt)}</span>
          </p>
          <RichText body={m.body} />
        </li>
      ))}
    </ol>
  );
}
