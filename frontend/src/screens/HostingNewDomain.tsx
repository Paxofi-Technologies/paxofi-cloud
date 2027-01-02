import { useRef, useState, type FormEvent } from 'react';
import { Badge, Button, TextField } from '../components';
import { CheckIcon, SearchIcon } from '../components/icons';
import { formatMoney } from '../lib/money';
import { confirmWithRegistrar, mergeAnswers, searchDomains, type SearchResult } from './DomainSearchScreen';

/** Only names that can be ordered online: free, and not a premium name (CD-23). */
const buyable = (r: SearchResult) => r.status === 'available' && r.premium !== true;

/**
 * Searching for a new domain on the hosting page, with the same search and
 * prices as Find a domain. Choosing a name only remembers it; it goes into the
 * cart together with the plan.
 */
export function HostingNewDomain({ chosen, onChoose, fetchImpl }: { chosen: SearchResult | null; onChoose: (result: SearchResult | null) => void; fetchImpl?: typeof fetch | undefined }) {
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<SearchResult[] | null>(null);
  const [error, setError] = useState<string | undefined>();
  const [loading, setLoading] = useState(false);
  const [confirming, setConfirming] = useState(false);
  // A slow answer to an earlier search must not replace the newer one.
  const latest = useRef(0);
  const picked = useRef<string | null>(null);

  function choose(result: SearchResult | null) {
    picked.current = result?.domain ?? null;
    onChoose(result);
  }

  async function search(event: FormEvent) {
    event.preventDefault();
    const name = query.trim().toLowerCase();
    if (name === '') {
      setError('Type the name you want, like yourbusiness.');
      return;
    }
    const mine = ++latest.current;
    choose(null);
    setError(undefined);
    setLoading(true);
    const outcome = await searchDomains(name, fetchImpl);
    if (mine !== latest.current) return;
    setLoading(false);
    if (outcome.kind === 'error') {
      setError(outcome.message);
      setResults(null);
      return;
    }
    setResults(outcome.results);
    const open = outcome.results.filter((r) => r.status !== 'taken').map((r) => r.domain);
    if (open.length === 0) return;
    setConfirming(true);
    const answers = await confirmWithRegistrar(open, fetchImpl);
    if (mine !== latest.current) return;
    setConfirming(false);
    const merged = mergeAnswers(outcome.results, answers);
    setResults(merged);
    // Chosen before the registry answered, and not for sale after all.
    if (picked.current !== null && !merged.some((m) => m.domain === picked.current && buyable(m))) {
      setError(`${picked.current} is not available after all. Please choose another name.`);
      choose(null);
    }
  }

  // The name typed first, then the other extensions that can be bought.
  const shown = (results ?? []).filter((r, i) => i === 0 || buyable(r)).slice(0, 6);
  return (
    <div className="pc-stack">
      <form onSubmit={(e) => void search(e)} role="search" noValidate>
        <TextField
          label="Search for a name"
          placeholder="yourbusiness.ng"
          autoCapitalize="none"
          autoComplete="off"
          spellCheck={false}
          maxLength={253}
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          error={error}
          trailing={
            <Button type="submit" loading={loading}>
              <SearchIcon />
              Search
            </Button>
          }
        />
      </form>
      <div aria-live="polite">
        {results && (
          <ul className="pc-results">
            {shown.map((r, i) => {
              const isChosen = chosen?.domain === r.domain;
              return (
                <li key={r.domain} className={i === 0 ? 'pc-result pc-result--exact' : 'pc-result'}>
                  <div className="pc-result__name">
                    <span className="pc-result__domain">{r.domain}</span>
                    {buyable(r) ? <Badge tone="success">Available</Badge> : <Badge tone="neutral">{r.status === 'taken' ? 'Taken' : r.status === 'unknown' ? (confirming ? 'Checking…' : "Couldn't check") : 'Not available'}</Badge>}
                  </div>
                  {buyable(r) && (
                    <div className="pc-result__buy">
                      <span className="pc-result__price">
                        {formatMoney({ minor: r.register.ngn, currency: 'NGN' })}
                        <span className="pc-muted pc-small">/yr</span>
                        {r.renew && r.renew.ngn !== null && r.renew.ngn !== r.register.ngn && (
                          <>
                            <br />
                            <span className="pc-muted pc-small">renews at {formatMoney({ minor: r.renew.ngn, currency: 'NGN' })}</span>
                          </>
                        )}
                      </span>
                      <Button size="sm" variant={isChosen ? 'primary' : 'secondary'} aria-pressed={isChosen} aria-label={`Choose ${r.domain}`} onClick={() => choose(isChosen ? null : r)}>
                        {isChosen ? (
                          <>
                            <CheckIcon />
                            Chosen
                          </>
                        ) : (
                          'Choose'
                        )}
                      </Button>
                    </div>
                  )}
                </li>
              );
            })}
          </ul>
        )}
        {results && <p className="pc-small pc-muted">{confirming ? 'Confirming with the registry…' : 'Checked with the registry; confirmed again at checkout.'}</p>}
      </div>
    </div>
  );
}
