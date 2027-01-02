import { useEffect, useState, type FormEvent } from 'react';
import { AbuseReportFields, Alert, Button, Card, Turnstile } from '../components';
import { CheckIcon, FlagIcon, MailIcon } from '../components/icons';
import { ABUSE_EMAIL, abuseFormOpen, EMPTY_REPORT, sendAbuseReport, type AbuseFailure } from '../lib/abuseReports';
import { useChallengeSiteKey } from '../lib/challenge';
import { PageHero, PublicLayout } from './PublicLayout';

/** Reporting abuse without an account (THREAT-MODEL-ABUSE-REPORTS.md). While the form is off or cannot be asked about, the page gives the email address (AB-1). */
export function ReportAbusePage({ fetchImpl }: { fetchImpl?: typeof fetch | undefined }) {
  const [open, setOpen] = useState<boolean | null>(null);
  const [reference, setReference] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    void abuseFormOpen(fetchImpl).then((answer) => {
      if (active) setOpen(answer);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  return (
    <PublicLayout current="/report-abuse" wide>
      <div className="pc-publicpage">
        <PageHero title="Report abuse">
          <p>Tell us about a fake website, harmful software, spam or other abuse that uses a domain or hosting from us. You do not need an account.</p>
        </PageHero>
        <div className="pc-abuse" aria-live="polite">
          {open === false && (
            <Card title="Write to us" icon={<MailIcon />}>
              <p>
                Send an email to <a href={`mailto:${ABUSE_EMAIL}`}>{ABUSE_EMAIL}</a> with the web address, domain or email address, what you saw and when. A person reads every report.
              </p>
            </Card>
          )}
          {open === true && reference === null && <ReportForm fetchImpl={fetchImpl} onSent={setReference} />}
          {reference !== null && (
            <Card title="Thank you, we have your report" icon={<CheckIcon />}>
              <p>
                Your reference is <strong>{reference}</strong>. A person will look into it. We do not always write back, and we cannot always say what we did.
              </p>
            </Card>
          )}
        </div>
      </div>
    </PublicLayout>
  );
}

function ReportForm({ fetchImpl, onSent }: { fetchImpl?: typeof fetch | undefined; onSent: (reference: string) => void }) {
  const [report, setReport] = useState(EMPTY_REPORT);
  const [problem, setProblem] = useState<AbuseFailure | null>(null);
  const [busy, setBusy] = useState(false);
  const siteKey = useChallengeSiteKey(fetchImpl);
  const [token, setToken] = useState<string | null>(null);
  const [resetSignal, setResetSignal] = useState(0);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (typeof siteKey === 'string' && token === null) {
      setProblem({ message: 'Please complete the security check.', fields: {} });
      return;
    }
    setProblem(null);
    setBusy(true);
    const sent = await sendAbuseReport(report, token, fetchImpl);
    setBusy(false);
    if (sent.kind === 'ok') {
      onSent(sent.reference);
      return;
    }
    // Each token can be verified only once.
    setToken(null);
    setResetSignal((n) => n + 1);
    setProblem(sent.failure);
  }

  return (
    <Card title="Your report" icon={<FlagIcon />} subtitle="We look at reports of fake websites, harmful software and children at risk first.">
      <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate>
        <AbuseReportFields value={report} errors={problem?.fields ?? {}} onChange={setReport} />
        <p className="pc-small pc-muted">We use your name and email address only to handle this report. We do not give them to the person you report.</p>
        {typeof siteKey === 'string' && <Turnstile siteKey={siteKey} action="abuse_report" onToken={setToken} resetSignal={resetSignal} />}
        {problem && <Alert tone="danger">{problem.message}</Alert>}
        <div>
          <Button type="submit" loading={busy}>
            Send report
          </Button>
        </div>
      </form>
    </Card>
  );
}
