import { useId, useState } from 'react';
import { ChevronDownIcon, ShieldIcon, SignOutIcon } from './icons';
import { useFlyout } from './useFlyout';

export interface AccountMenuProps {
  name: string;
  email: string;
  /** Opens the page about signing in, two-step verification and devices. */
  onSecurity: () => void;
  onSignOut: () => void;
}

/** The person's own menu behind their picture in the top bar: who is signed in, their security page, and signing out. */
export function AccountMenu({ name, email, onSecurity, onSignOut }: AccountMenuProps) {
  const [open, setOpen] = useState(false);
  const panelId = useId();
  const root = useFlyout(open, () => setOpen(false));
  const choose = (action: () => void) => () => {
    setOpen(false);
    action();
  };

  return (
    <div className="pc-account" ref={root}>
      <button type="button" className="pc-account__button" aria-label={`Account menu, ${name}`} aria-expanded={open} aria-controls={panelId} onClick={() => setOpen((o) => !o)}>
        <span className="pc-avatar" aria-hidden="true">
          {name.slice(0, 1).toUpperCase()}
        </span>
        <span className="pc-topbar__name">{name}</span>
        <span className="pc-account__chevron" aria-hidden="true">
          <ChevronDownIcon />
        </span>
      </button>
      {open && (
        <div id={panelId} className="pc-cart__panel pc-account__panel" role="group" aria-label="Your account">
          <div className="pc-account__who">
            <strong>{name}</strong>
            <span className="pc-small pc-muted">{email}</span>
          </div>
          <button type="button" className="pc-account__item" onClick={choose(onSecurity)}>
            <ShieldIcon />
            Sign-in and security
          </button>
          <button type="button" className="pc-account__item pc-account__item--out" onClick={choose(onSignOut)}>
            <SignOutIcon />
            Sign out
          </button>
        </div>
      )}
    </div>
  );
}
