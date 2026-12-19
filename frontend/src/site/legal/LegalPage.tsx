import type { ReactNode } from 'react';
import { Alert } from '../../components';
import { PublicLayout } from '../PublicLayout';
import { LEGAL_TEXT_APPROVED, type LegalPath } from '../legalInfo';

/**
 * The frame of every legal page (PW-8): the title, its version and, until
 * counsel approves the texts, a visible draft notice. Text only (PW-5).
 */
export function LegalPage({ path, title, version, children }: { path: LegalPath; title: string; version: string; children: ReactNode }) {
  return (
    <PublicLayout current={path}>
      <article className="pc-legal">
        <h1>{title}</h1>
        <p className="pc-muted pc-small">Version {version}</p>
        {!LEGAL_TEXT_APPROVED && (
          <Alert tone="warning">
            Draft: under legal review. This text describes how PaxofiCloud works today, but it is not final and may change before launch.
          </Alert>
        )}
        {children}
      </article>
    </PublicLayout>
  );
}

/** A numbered section of a legal page. */
export function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section>
      <h2>{title}</h2>
      {children}
    </section>
  );
}
