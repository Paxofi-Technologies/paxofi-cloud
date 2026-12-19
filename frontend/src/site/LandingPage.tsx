import { useState, type FormEvent } from 'react';
import { Button, Card, TextField } from '../components';
import { SearchIcon } from '../components/icons';
import { PublicLayout } from './PublicLayout';

/**
 * The page visitors see at / (PW-4). A search goes to /search?name=…, where
 * the name is only put into the search box as text (PW-6).
 */
export function LandingPage({ onSearch }: { onSearch: (name: string) => void }) {
  const [name, setName] = useState('');
  function submit(event: FormEvent) {
    event.preventDefault();
    onSearch(name.trim().toLowerCase());
  }
  return (
    <PublicLayout current="/">
      <section className="pc-site__hero">
        <h1>Your business name, online today</h1>
        <p className="pc-site__lead">
          Register .ng, .com.ng, .com and more. Pay in naira or dollars, manage your domains in one place, and keep every account protected with two-step
          verification.
        </p>
        <form onSubmit={submit} role="search" noValidate className="pc-site__search">
          <TextField
            label="Find your domain"
            placeholder="yourbusiness.ng"
            autoComplete="off"
            spellCheck={false}
            value={name}
            onChange={(e) => setName(e.target.value)}
            trailing={
              <Button type="submit">
                <SearchIcon />
                Search
              </Button>
            }
          />
        </form>
      </section>

      <section className="pc-site__features" aria-label="Why PaxofiCloud">
        <Card title="Nigerian and global names">
          <p>.ng and .com.ng next to .com and other extensions, each name checked with the registry before you pay.</p>
        </Card>
        <Card title="Clear prices">
          <p>
            Prices in naira and dollars, with the renewal price shown up front. <a href="/prices">See all prices</a>.
          </p>
        </Card>
        <Card title="Your domain, your control">
          <p>Renew, change name servers and turn WHOIS privacy on from your account. Reminders reach you before anything expires.</p>
        </Card>
        <Card title="Secure by default">
          <p>Two-step verification for every account, a warning when someone signs in from a new browser, and no tracking cookies.</p>
        </Card>
      </section>

      <section className="pc-site__cta">
        <h2>Ready when you are</h2>
        <p>Create your account in a minute. You only pay when you register a domain.</p>
        <a href="/register" className="pc-button pc-button--primary pc-button--md">
          Create account
        </a>
      </section>
    </PublicLayout>
  );
}
