import { COOKIES, COOKIE_NOTICE_KEY, LEGAL_VERSION } from '../legalInfo';
import { LegalPage, Section } from './LegalPage';
import { REGISTRARS } from '../../lib/registrars';

/*
 * Draft legal texts (THREAT-MODEL-PUBLIC-WEBSITE.md PW-8). They describe only
 * what the platform does today, and counsel reviews them before launch.
 * Company registration details are not written here: they are on every invoice.
 */

const INVOICE_DETAILS = 'Our legal name, registered address and tax number are printed on every invoice we issue.';

export function TermsPage() {
  return (
    <LegalPage path="/legal/terms" title="Terms of Service" version={LEGAL_VERSION}>
      <Section title="1. Who we are">
        <p>
          PaxofiCloud is a service of Paxofi Technologies (&ldquo;we&rdquo;, &ldquo;us&rdquo;). These terms apply when you create an account or buy anything
          from PaxofiCloud. {INVOICE_DETAILS}
        </p>
      </Section>
      <Section title="2. Your account">
        <p>
          You must give true details, keep your password private and keep your contact email working, because we send security notices and domain reminders
          there. You are responsible for what is done through your account, including by people you add to it. Tell us at once if you think someone else has
          used it.
        </p>
      </Section>
      <Section title="3. Domain names">
        <p>
          We register domains for you through accredited registrars. Each registration is also governed by the rules of the registry for that extension and of
          the registrar, including ICANN policies for generic extensions and NiRA policies for .ng names. You are the registrant and must give accurate contact
          details for the domain. A name shown as available is confirmed with the registry again before it is registered, and is not yours until registration
          succeeds.
        </p>
        <p>
          Domains are registered for the period you pay for. You must renew before expiry to keep a domain. We send reminders before expiry, but keeping a
          domain renewed is your responsibility. After expiry a domain may go through grace and redemption periods, with their own prices, before the registry
          releases it.
        </p>
      </Section>
      <Section title="4. Web hosting">
        <p>
          Each hosting plan has limits, such as storage, traffic, mailboxes, databases and processing power. They are shown before you order. You are
          responsible for what you put on your hosting. We make backups, but they are for emergencies and we cannot promise that every file can be restored,
          so keep your own copy.
        </p>
        <p>
          You pay for each period in advance, monthly or yearly. We email you a renewal invoice 14 days before the period ends, at the renewal price then in
          force, and we send reminders. You can turn renewal off in your account at any time before the period ends. The hosting then ends on that day and
          nothing more is charged.
        </p>
        <p>If a renewal is not paid:</p>
        <ul>
          <li>
            <strong>3 days after the due date</strong> we may suspend the hosting. The website and mailboxes stop working, but nothing is deleted. Once you
            pay, we bring it back, normally within minutes, and add the days it was suspended to your new period.
          </li>
          <li>
            <strong>30 days after the due date</strong> the hosting ends and the invoice can no longer be paid. We keep the files for at least 14 more days.
            After that we may delete them for good, including mailboxes, databases and backups.
          </li>
        </ul>
        <p>
          The same 14 days apply when you turn renewal off. Contact us within that time if you need a copy of your files. Hosting suspended for another reason,
          such as breaking our <a href="/legal/acceptable-use">Acceptable Use Policy</a>, does not come back when an invoice is paid.
        </p>
        <p>
          <strong>Getting ended hosting back.</strong> Within those 14 days you can ask once, in your account, to get the hosting back. We make an invoice at
          the renewal price then in force, with no late fee, and you have 3 days to pay it. Once you pay, we bring the hosting back, and the new period starts
          that day: you do not pay for the days it was off. If you do not pay in time, the files may be deleted as described above. This is not possible while
          we have suspended the hosting for another reason.
        </p>
        <p>
          <strong>Virtual and dedicated servers.</strong> Where we offer these, no extra days apply: a server whose renewal is not paid is suspended on the due
          date.
        </p>
      </Section>
      <Section title="5. Prices and payment">
        <p>
          Prices are shown in naira and US dollars. Checkout shows the final amount, including VAT, before you pay. Payments are taken by our payment providers;
          we never see or store your full card number. An order is processed once payment is confirmed.
        </p>
        <p>
          <strong>Account credit.</strong> Where we offer it, you can top up your account credit in advance, within the limits shown before you pay. Credit can
          only pay PaxofiCloud invoices of the same account. It earns no interest, does not expire, and cannot be sent to another account or taken out as cash.
          VAT is charged on each invoice, not on the top-up. If a bank takes a top-up back, we may put the credit on hold while we look into it.
        </p>
      </Section>
      <Section title="6. Refunds">
        <p>
          Refunds follow our <a href="/legal/refunds">Refund Policy</a>.
        </p>
      </Section>
      <Section title="7. Acceptable use">
        <p>
          You must follow our <a href="/legal/acceptable-use">Acceptable Use Policy</a>. We may suspend a service that breaks it, or that a registry, registrar
          or court requires us to act on.
        </p>
      </Section>
      <Section title="8. Availability and liability">
        <p>
          We work to keep PaxofiCloud available and secure, but we depend on registries, registrars and other providers and cannot promise the service will
          never be interrupted. To the extent the law allows, our liability for any claim is limited to the amount you paid us for the service concerned in the
          twelve months before the claim. Nothing in these terms limits rights you have under Nigerian consumer protection law.
        </p>
      </Section>
      <Section title="9. Ending your account">
        <p>
          You may stop using PaxofiCloud at any time. Domains you hold stay registered until they expire; you can transfer them away first. We may close an
          account that breaks these terms, after telling you why where the law allows.
        </p>
      </Section>
      <Section title="10. Changes and law">
        <p>
          When we change these terms we show the new version here with its date, and ask you to accept it where the change matters to you. These terms are
          governed by the laws of the Federal Republic of Nigeria.
        </p>
      </Section>
    </LegalPage>
  );
}

export function PrivacyPage() {
  return (
    <LegalPage path="/legal/privacy" title="Privacy Policy" version={LEGAL_VERSION}>
      <Section title="1. Who is responsible">
        <p>
          Paxofi Technologies is the data controller for personal data processed through PaxofiCloud, under the Nigeria Data Protection Act 2023. {INVOICE_DETAILS}
        </p>
      </Section>
      <Section title="2. What we collect">
        <ul>
          <li>Account details: your name, email address, phone number and password (stored only as a one-way hash).</li>
          <li>Billing details you give for invoices, and the payments you make. Card details are handled by the payment provider, not by us.</li>
          <li>Domain registrant contact details, which registries and registrars require.</li>
          <li>Security records: sign-in times, the device and browser used, and your IP address. Full IP addresses and browser details are deleted after 180 days.</li>
          <li>Support messages: what you write to us in a support ticket and our replies. We keep them for 3 years after the ticket is closed.</li>
        </ul>
      </Section>
      <Section title="3. Why we use it">
        <ul>
          <li>To provide the services you order, including registering and renewing domains (contract).</li>
          <li>To keep accounts secure and prevent fraud (legitimate interest).</li>
          <li>To issue invoices and keep financial records (legal obligation).</li>
          <li>To send service emails: security notices, receipts and expiry reminders. We do not send marketing email.</li>
        </ul>
      </Section>
      <Section title="4. Who we share it with">
        <p>Only with the providers needed to run the service, each for its own task:</p>
        <ul>
          <li>
            Domain registrars ({REGISTRARS.map((r) => r.name).join(', ')}) and the registry of each extension, to register, renew, transfer and manage your
            domains. Section 5 says where they are.
          </li>
          <li>Payment providers (Paystack and Flutterwave), to take payments and refunds.</li>
          <li>Email delivery providers (Brevo, Postmark and Resend), to send you service emails.</li>
          <li>Cloudflare, which protects and delivers our website and runs the bot check on our forms.</li>
          <li>Our server hosting provider, where our systems run.</li>
        </ul>
        <p>
          When you choose a new password we check it against known breached passwords using a method that sends only the first characters of a hash of it,
          never the password. Some of these providers are outside Nigeria; we use them only with safeguards the law requires. We do not sell personal data.
        </p>
      </Section>
      <Section title="5. Registrant details sent outside Nigeria">
        <p>
          Registering, renewing, transferring or changing a domain needs the registrant&apos;s contact details: name, organisation if any, postal address,
          email address and phone number. We send them to the registrar that holds the domain, which passes them to the registry for the extension. We
          cannot register or manage a domain without doing so.
        </p>
        <ul>
          {REGISTRARS.map((r) => (
            <li key={r.id}>
              {r.name}: {r.country}
            </li>
          ))}
        </ul>
        <p>
          We choose the registrar for each domain, and if one is unavailable we may register it with another on this list. Each registry is in the country
          that runs its extension. ICANN, which sets the rules for many extensions, and its data escrow providers may also receive the details. We send these details only for your domains and nothing else, under data-processing terms with each registrar, and
          otherwise because the transfer is necessary to provide the domain you asked for, as the Nigeria Data Protection Act 2023 allows. WHOIS privacy
          (section 6) hides the details from public lookups, but the registrar and the registry still receive them.
        </p>
        <p>
          We ask for your agreement to this before you order or transfer a domain or change its owner contact. You can withdraw it at any time by writing to
          us, but a domain cannot stay registered without these details, so we would then have to stop managing it for you.
        </p>
      </Section>
      <Section title="6. Public WHOIS data">
        <p>
          Registries may publish registrant details for a domain. Where the registrar offers WHOIS privacy, you can turn it on from your account to hide your
          details from public lookups.
        </p>
      </Section>
      <Section title="7. How long we keep it">
        <p>
          We keep account data while your account is open. Invoices and payment records are kept for as long as tax and accounting law requires. Security
          context such as full IP addresses is deleted after 180 days.
        </p>
      </Section>
      <Section title="8. Your rights">
        <p>
          You can ask to see, correct or delete your personal data, to object to or restrict its use, and to receive a copy of it. Some data we must keep by
          law, such as invoices. You can also complain to the Nigeria Data Protection Commission.
        </p>
      </Section>
      <Section title="9. Security">
        <p>
          Data is encrypted in transit. Passwords are hashed, two-step verification protects accounts, and staff access is limited by role and recorded.
        </p>
      </Section>
    </LegalPage>
  );
}

export function AcceptableUsePage() {
  return (
    <LegalPage path="/legal/acceptable-use" title="Acceptable Use Policy" version={LEGAL_VERSION}>
      <Section title="You must not use PaxofiCloud to">
        <ul>
          <li>break any law, or infringe anyone&rsquo;s trademark, copyright or other rights;</li>
          <li>run phishing, malware, spam, fraud or scams, or impersonate another person or business;</li>
          <li>host or link to child sexual abuse material, or promote violence or terrorism;</li>
          <li>register a domain in bad faith, for example to sell it to a trademark holder or to mislead their customers;</li>
          <li>attack, probe or overload PaxofiCloud or anyone else&rsquo;s systems, except security research reported to us as described in our security.txt;</li>
          <li>give false registrant details, or use someone else&rsquo;s details without permission.</li>
        </ul>
      </Section>
      <Section title="What we do">
        <p>
          We investigate reports of abuse. We may suspend a domain or account that breaks this policy, and we act on instructions from registries, registrars,
          law enforcement and courts. Where it is safe and lawful, we tell you first.
        </p>
      </Section>
      <Section title="Reporting abuse">
        <p>
          Report abuse of a domain registered through us using the contact details on our invoices, or through the registrar&rsquo;s abuse contact shown in
          WHOIS.
        </p>
      </Section>
    </LegalPage>
  );
}

export function RefundsPage() {
  return (
    <LegalPage path="/legal/refunds" title="Refund Policy" version={LEGAL_VERSION}>
      <Section title="If we cannot deliver">
        <p>
          If we cannot register, renew or otherwise deliver something you paid for, we refund that part of your order automatically. A payment by card or bank
          goes back to the card or account that paid. A payment from account credit goes back to your account credit, and we issue a credit note.
        </p>
      </Section>
      <Section title="Domains that were registered or renewed">
        <p>
          Once a domain has been registered or renewed, the registry has charged for it and it cannot be undone, so the payment is not refundable. Please check
          the spelling of a name before you pay.
        </p>
      </Section>
      <Section title="Web hosting">
        <p>
          If you cancel within 7 days of your first purchase of a hosting plan, we refund what you paid for the hosting in full, including VAT. Contact us
          within those 7 days to ask for it. A domain bought in the same order is not included.
        </p>
        <p>
          After that, and for renewals, payments for hosting are not refundable, even if you stop using it, turn renewal off or let it end before the period
          is over. If you move to a smaller plan, the price difference for the time left goes to your account credit. We do not refund hosting that we
          suspended or ended because it broke our <a href="/legal/acceptable-use">Acceptable Use Policy</a>.
        </p>
      </Section>
      <Section title="Account credit">
        <p>
          You can ask us to refund money you topped up and have not spent. We send it only to the card or bank account that paid the top-up, and only as long
          as the payment provider still allows a refund of that payment. A payment processing fee shown when you paid is not refunded. Credit you did not pay
          for yourself, such as a goodwill credit, is not paid out.
        </p>
      </Section>
      <Section title="Payments made in error">
        <p>
          If you paid twice or paid without an order being placed, contact us with the payment reference. After checking, we refund it to the original payment
          method or, if you prefer, to your account credit.
        </p>
      </Section>
      <Section title="How long it takes">
        <p>
          Refunds are sent as soon as they are approved. Your bank or card issuer may take several working days to show them. Your Billing page shows each
          refund and its status.
        </p>
      </Section>
      <Section title="Your legal rights">
        <p>
          Nothing in this policy limits rights you have under Nigerian consumer protection law, for example when a service is not what you paid for or when we
          made a mistake.
        </p>
      </Section>
    </LegalPage>
  );
}

export function CookiesPage() {
  return (
    <LegalPage path="/legal/cookies" title="Cookie Policy" version={LEGAL_VERSION}>
      <Section title="Only the cookies we need">
        <p>
          PaxofiCloud uses only cookies that are strictly necessary to sign you in and keep your account secure. We use no advertising, analytics or tracking
          cookies, so we do not ask for consent. If that ever changes, we will ask you first and nothing will be set until you agree.
        </p>
      </Section>
      <Section title="Our cookies">
        <ul className="pc-cookie-list">
          {COOKIES.map((c) => (
            <li key={c.name}>
              <code>{c.name}</code>
              <p>{c.purpose}</p>
              <p className="pc-small pc-muted">Lifetime: {c.lifetime}</p>
            </li>
          ))}
        </ul>
      </Section>
      <Section title="Cloudflare">
        <p>
          Cloudflare, which protects our website, may set its own security cookies, for example to tell people from bots on our sign-up and sign-in forms.
          These are needed to keep the service safe and contain no advertising identifiers.
        </p>
      </Section>
      <Section title="Stored in your browser">
        <p>
          When you close the cookie notice, your browser remembers it under the name <code>{COOKIE_NOTICE_KEY}</code>. It stays in your browser and is never
          sent to us.
        </p>
      </Section>
    </LegalPage>
  );
}
