import { Children, isValidElement, type ReactNode } from 'react';
import { Alert } from '../../components';
import { PageHero, PublicLayout } from '../PublicLayout';
import { LEGAL_PAGES, LEGAL_TEXT_APPROVED, type LegalPath } from '../legalInfo';

/** "3. Domain names" becomes "domain-names": the address of a section. */
function sectionId(title: string): string {
  return title.toLowerCase().replace(/^\d+\.\s*/, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
}

/** The titles of the sections directly inside a legal page, for its contents list. */
function sectionTitles(children: ReactNode): string[] {
  return Children.toArray(children).flatMap((child) => (isValidElement<{ title: string }>(child) && child.type === Section ? [child.props.title] : []));
}

/**
 * The frame of every legal page (PW-8): the title, its version and, until
 * counsel approves the texts, a visible draft notice. Text only (PW-5).
 * The contents list repeats the section titles; it adds no legal wording.
 */
export function LegalPage({ path, title, version, children }: { path: LegalPath; title: string; version: string; children: ReactNode }) {
  return (
    <PublicLayout current={path} wide>
      <div className="pc-publicpage">
        <PageHero title={title}>
          <p>Version {version}</p>
          <nav aria-label="Policies" className="pc-policies">
            {LEGAL_PAGES.map((page) => (
              <a key={page.path} href={page.path} aria-current={page.path === path ? 'page' : undefined}>
                {page.title}
              </a>
            ))}
          </nav>
        </PageHero>
        <div className="pc-legalgrid">
          <nav aria-label="On this page" className="pc-toc">
            <h2>On this page</h2>
            <ul>
              {sectionTitles(children).map((t) => (
                <li key={t}>
                  <a href={`#${sectionId(t)}`}>{t}</a>
                </li>
              ))}
            </ul>
          </nav>
          <article className="pc-legal">
            {!LEGAL_TEXT_APPROVED && (
              <Alert tone="warning">
                Draft: under legal review. This text describes how PaxofiCloud works today, but it is not final and may change before launch.
              </Alert>
            )}
            {children}
          </article>
        </div>
      </div>
    </PublicLayout>
  );
}

/** A numbered section of a legal page. */
export function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section id={sectionId(title)}>
      <h2>{title}</h2>
      {children}
    </section>
  );
}
