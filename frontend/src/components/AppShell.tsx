import { Fragment, useEffect, useRef, useState, type ReactNode } from 'react';
import { AccountMenu } from './AccountMenu';
import { ChevronDownIcon, CloseIcon, MenuIcon } from './icons';
import { Logo } from './Logo';

export interface NavItem {
  id: string;
  label: string;
  icon: ReactNode;
  /** Shown instead of navigating when the area is not built yet. */
  comingIn?: string;
  /** Pages listed under this heading, shown as a collapsible group; the heading itself is not a page. */
  children?: readonly NavItem[];
  /** A label shown above this item when the item before it has a different one. It is text, not a control. */
  section?: string;
  /**
   * How much waits on this page, shown as a count beside its name and read out
   * with `label` ("3 tickets waiting for an answer"). Left out, or 0, shows
   * nothing. Only pages carry one; a group heading shows none.
   */
  badge?: { count: number; label: string };
}

export interface AppShellProps {
  nav: readonly NavItem[];
  current: string;
  onNavigate: (id: string) => void;
  userName: string;
  userEmail: string;
  /** The id of the page about the person's own sign-in, opened from their menu. */
  securityPage: string;
  onSignOut: () => void;
  /** Optional label at the top of the page, such as "Staff console". */
  envLabel?: string;
  /** Extra controls in the top bar before the user's name, e.g. the cart. */
  topbarActions?: ReactNode;
  children: ReactNode;
}

/**
 * Left sidebar on wide screens. On phones (860px and narrower) the sidebar is
 * a drawer opened by the menu button in the top bar; it closes on choosing a
 * page, on the close button, on tapping outside it, and on Escape.
 *
 * A menu heading with child pages is a collapsible group (an accordion):
 * clicking it opens or closes its pages, and opening one group closes any
 * other. The open group follows navigation: landing on a page inside a group
 * opens it, and choosing a page outside it closes it. Opening and closing
 * slide and fade; a closed group is inert, so its pages cannot be reached by
 * keyboard or screen reader while hidden.
 */
export function AppShell({ nav, current, onNavigate, userName, userEmail, securityPage, onSignOut, envLabel, topbarActions, children }: AppShellProps) {
  const [menuOpen, setMenuOpen] = useState(false);
  const [openGroups, setOpenGroups] = useState<ReadonlySet<string>>(() => new Set(groupsHolding(nav, current)));
  const [shownPage, setShownPage] = useState(current);
  // On navigation (a menu choice, the back button, a link) only the group holding the
  // new page stays open. Adjusted while rendering, not in an effect, so the menu never
  // draws a stale state first.
  if (shownPage !== current) {
    setShownPage(current);
    setOpenGroups(new Set(groupsHolding(nav, current)));
  }
  const menuButton = useRef<HTMLButtonElement>(null);
  const closeButton = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    if (!menuOpen) return;
    closeButton.current?.focus();
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setMenuOpen(false);
        menuButton.current?.focus();
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [menuOpen]);

  function toggleGroup(id: string) {
    setOpenGroups((open) => (open.has(id) ? new Set() : new Set([id])));
  }

  function choose(id: string) {
    setMenuOpen(false);
    onNavigate(id);
  }

  return (
    <div className={`pc-shell${menuOpen ? ' pc-shell--menu-open' : ''}`}>
      <a className="pc-skip-link" href="#main">
        Skip to content
      </a>
      <aside id="pc-sidebar" className="pc-shell__sidebar" aria-label="Menu">
        <div className="pc-shell__brand">
          <Logo inverse />
          <button
            ref={closeButton}
            type="button"
            className="pc-shell__close"
            aria-label="Close menu"
            onClick={() => {
              setMenuOpen(false);
              menuButton.current?.focus();
            }}
          >
            <CloseIcon />
          </button>
        </div>
        <nav aria-label="Main">
          <ul className="pc-nav">
            {nav.map((item, i) => (
              <Fragment key={item.id}>
                {item.section !== undefined && item.section !== nav[i - 1]?.section && <li className="pc-nav__section">{item.section}</li>}
                {item.children ? (
                  <li>
                    <button
                      type="button"
                      id={`pc-nav-group-${item.id}`}
                      className={`pc-nav__item pc-nav__group${!openGroups.has(item.id) && item.children.some((c) => c.id === current) ? ' pc-nav__item--within' : ''}`}
                      aria-expanded={openGroups.has(item.id)}
                      aria-controls={`pc-nav-group-${item.id}-pages`}
                      onClick={() => toggleGroup(item.id)}
                    >
                      <span className="pc-nav__icon" aria-hidden="true">
                        {item.icon}
                      </span>
                      <span>{item.label}</span>
                      <span className="pc-nav__chevron" aria-hidden="true">
                        <ChevronDownIcon />
                      </span>
                    </button>
                    <div className="pc-nav__panel" data-open={openGroups.has(item.id)} inert={!openGroups.has(item.id)}>
                      <ul
                        id={`pc-nav-group-${item.id}-pages`}
                        className="pc-nav pc-nav--sub"
                        aria-labelledby={`pc-nav-group-${item.id}`}
                        aria-hidden={!openGroups.has(item.id) || undefined}
                      >
                        {item.children.map((child) => (
                          <NavEntry key={child.id} item={child} current={current} onChoose={choose} />
                        ))}
                      </ul>
                    </div>
                  </li>
                ) : (
                  <NavEntry item={item} current={current} onChoose={choose} />
                )}
              </Fragment>
            ))}
          </ul>
        </nav>
      </aside>
      {menuOpen && <div className="pc-shell__backdrop" aria-hidden="true" onClick={() => setMenuOpen(false)} />}
      <div className="pc-shell__main">
        <header className="pc-topbar">
          <div className="pc-topbar__start">
            <button
              ref={menuButton}
              type="button"
              className="pc-topbar__menu"
              aria-label="Open menu"
              aria-controls="pc-sidebar"
              aria-expanded={menuOpen}
              onClick={() => setMenuOpen(true)}
            >
              <MenuIcon />
            </button>
            {envLabel && <span className="pc-topbar__env">{envLabel}</span>}
          </div>
          <div className="pc-topbar__user">
            {topbarActions}
            <AccountMenu name={userName} email={userEmail} onSecurity={() => choose(securityPage)} onSignOut={onSignOut} />
          </div>
        </header>
        <main id="main" className="pc-content" tabIndex={-1}>
          {children}
        </main>
      </div>
    </div>
  );
}

function NavEntry({ item, current, onChoose }: { item: NavItem; current: string; onChoose: (id: string) => void }) {
  const active = item.id === current;
  const disabled = item.comingIn !== undefined;
  return (
    <li>
      <button
        type="button"
        className={`pc-nav__item${active ? ' pc-nav__item--active' : ''}`}
        aria-current={active ? 'page' : undefined}
        aria-disabled={disabled || undefined}
        onClick={() => {
          if (!disabled) onChoose(item.id);
        }}
      >
        <span className="pc-nav__icon" aria-hidden="true">
          {item.icon}
        </span>
        <span>{item.label}</span>
        {item.badge !== undefined && item.badge.count > 0 && (
          <>
            {/* The number is for the eye; the whole sentence is part of the button's name for a screen reader. */}
            <span className="pc-nav__badge" aria-hidden="true" title={item.badge.label}>
              {item.badge.count > 99 ? '99+' : item.badge.count}
            </span>
            <span className="pc-visually-hidden">, {item.badge.label}</span>
          </>
        )}
        {disabled && <span className="pc-nav__soon">{item.comingIn}</span>}
      </button>
    </li>
  );
}

/** The menu groups whose pages include the current page. */
function groupsHolding(nav: readonly NavItem[], current: string): string[] {
  return nav.filter((item) => item.children?.some((child) => child.id === current)).map((item) => item.id);
}
