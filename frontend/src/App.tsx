import { useEffect, useState, type ReactNode } from 'react';
import { Alert, AppShell, Button, CartButton, NotificationBell, type NavItem } from './components';
import { CloudIcon, GlobeIcon, HomeIcon, LifebuoyIcon, ListIcon, ReceiptIcon, ServerIcon, ShieldIcon, TagIcon } from './components/icons';
import { BillingScreen } from './screens/BillingScreen';
import { CheckoutScreen } from './screens/CheckoutScreen';
import { DashboardScreen } from './screens/DashboardScreen';
import { DnsScreen } from './screens/DnsScreen';
import { DomainSearchScreen } from './screens/DomainSearchScreen';
import { HostingScreen } from './screens/HostingScreen';
import { MyDomainsScreen } from './screens/MyDomainsScreen';
import { MyHostingScreen } from './screens/MyHostingScreen';
import { NotificationsScreen } from './screens/NotificationsScreen';
import { PaymentReturnScreen } from './screens/PaymentReturnScreen';
import { RegisterScreen } from './screens/RegisterScreen';
import { ResetPasswordScreen } from './screens/ResetPasswordScreen';
import { EmailChangeLinkScreen } from './screens/EmailChangeLinkScreen';
import { CancelMfaResetScreen } from './screens/CancelMfaResetScreen';
import { SecurityScreen } from './screens/SecurityScreen';
import { SupportScreen } from './screens/SupportScreen';
import { SignInScreen } from './screens/SignInScreen';
import { VerifyEmailScreen } from './screens/VerifyEmailScreen';
import { LandingPage } from './site/LandingPage';
import { PricesPage } from './site/PricesPage';
import { ReportAbusePage } from './site/ReportAbusePage';
import { PublicSearchPage } from './site/PublicSearchPage';
import { AcceptableUsePage, CookiesPage, PrivacyPage, RefundsPage, TermsPage } from './site/legal/LegalTexts';
import { fetchMfaStatus } from './lib/mfa';
import { useNotices, type Notice, type NoticeArea } from './lib/notifications';
import { paymentIdForPath } from './lib/payments';
import { pageInfo, SITE_DESCRIPTION, usePageInfo } from './lib/pageInfo';
import { can, fetchSession, signOut, type SessionState, type SignedIn } from './lib/session';

const NAV: readonly NavItem[] = [
  { id: 'dashboard', label: 'Dashboard', icon: <HomeIcon /> },
  { id: 'domains', label: 'Domains', icon: <GlobeIcon />, section: 'Services' },
  { id: 'my-domains', label: 'My domains', icon: <TagIcon />, section: 'Services' },
  { id: 'dns', label: 'DNS', icon: <ListIcon />, section: 'Services' },
  { id: 'hosting', label: 'Hosting', icon: <ServerIcon />, section: 'Services' },
  { id: 'my-hosting', label: 'My hosting', icon: <CloudIcon />, section: 'Services' },
  { id: 'vps', label: 'Cloud servers', icon: <CloudIcon />, comingIn: 'Soon', section: 'Services' },
  { id: 'billing', label: 'Billing', icon: <ReceiptIcon />, section: 'Account' },
  { id: 'support', label: 'Support', icon: <LifebuoyIcon />, section: 'Account' },
  { id: 'security', label: 'Security', icon: <ShieldIcon />, section: 'Account' },
];

type Screen = 'dashboard' | 'domains' | 'my-domains' | 'dns' | 'hosting' | 'my-hosting' | 'checkout' | 'billing' | 'security' | 'support' | 'notifications';

/** Where a notice leads (THREAT-MODEL-NOTIFICATIONS.md NB-7). */
const NOTICE_SCREENS: Readonly<Record<NoticeArea, Screen>> = { billing: 'billing', domains: 'my-domains', hosting: 'my-hosting', security: 'security', support: 'support' };
const NOTICE_ICONS: Readonly<Record<NoticeArea, ReactNode>> = { billing: <ReceiptIcon />, domains: <GlobeIcon />, hosting: <ServerIcon />, security: <ShieldIcon />, support: <LifebuoyIcon /> };
const isArea = (area: string): area is NoticeArea => Object.hasOwn(NOTICE_SCREENS, area);
const noticeIcon = (area: string): ReactNode => (isArea(area) ? NOTICE_ICONS[area] : null);
const NO_NOTICES = 'News about your domains, hosting, payments and security appears here.';

/** Each portal page has its own address, so refresh, links in emails and back/forward land on it. */
const SCREEN_PATHS: Readonly<Record<Screen, string>> = {
  dashboard: '/',
  domains: '/domains',
  'my-domains': '/my-domains',
  dns: '/dns',
  hosting: '/hosting',
  'my-hosting': '/my-hosting',
  checkout: '/checkout',
  billing: '/billing',
  security: '/security',
  support: '/support',
  notifications: '/notifications',
};

export function screenForPath(path: string): Screen | null {
  const match = (Object.keys(SCREEN_PATHS) as Screen[]).find((screen) => SCREEN_PATHS[screen] === path);
  return match ?? null;
}

/**
 * Where to go after signing in. Only exact portal paths are accepted, so a
 * crafted `?next=` can never send anyone off-site (open redirect).
 */
export function returnPath(search: string): string {
  const next = new URLSearchParams(search).get('next') ?? '';
  // A payment return page (PY-10): rebuilt from the 32 hex characters only.
  const paymentId = paymentIdForPath(next);
  if (paymentId !== null) return `/billing/payments/${paymentId}`;
  const screen = screenForPath(next);
  // Return our own constant, never the query value itself.
  return screen !== null ? SCREEN_PATHS[screen] : '/';
}

/** Pages the navigation does not name. */
const OTHER_TITLES: Partial<Readonly<Record<Screen, string>>> = { checkout: 'Checkout', notifications: 'Notifications' };
const screenTitle = (screen: Screen): string => NAV.find((item) => item.id === screen)?.label ?? OTHER_TITLES[screen] ?? '';

/** The page a person sees: the dashboard instead of one their role may not open. */
function shownScreen(screen: Screen, session: SignedIn): Screen {
  const canOrder = can(session, 'orders.place');
  if ((screen === 'domains' || screen === 'hosting' || screen === 'checkout') && !canOrder) return 'dashboard';
  if (screen === 'billing' && !can(session, 'billing.view')) return 'dashboard';
  if (screen === 'support' && !can(session, 'support.view')) return 'dashboard';
  return screen === 'my-hosting' && !can(session, 'hosting.view') ? 'dashboard' : screen;
}

export interface AppProps {
  path?: string;
  search?: string;
  fetchImpl?: typeof fetch | undefined;
  /** Full-page navigation; tests replace it. */
  navigate?: (path: string) => void;
}

const assign = (to: string): void => window.location.assign(to);

/** The longest name the search box accepts from the address bar (a full domain is at most 253 characters). */
const MAX_SEARCH_NAME = 253;

/** The name in /search?name=…, used only as the search box's text (PW-6). */
export function searchedName(search: string): string {
  const name = new URLSearchParams(search).get('name') ?? '';
  return name.length <= MAX_SEARCH_NAME ? name : '';
}

/** Always the same-origin search page; the name is encoded by URLSearchParams (PW-6). */
export function searchPath(name: string): string {
  return name === '' ? '/search' : `/search?${new URLSearchParams({ name }).toString()}`;
}

/**
 * Pages are chosen by path. The public website (search, prices, legal pages), sign-up, verification,
 * password reset and sign-in need no session. Everything else does: the portal asks the API who is
 * signed in and sends anyone else to /sign-in (threat model §6.11), except at /, where a visitor
 * sees the landing page.
 */
export function App({ path = window.location.pathname, search = window.location.search, fetchImpl, navigate = assign }: AppProps) {
  usePageInfo(pageInfo(path));
  // The public website (THREAT-MODEL-PUBLIC-WEBSITE.md PW-4): these pages never ask who is signed in.
  if (path === '/search') return <PublicSearchPage initialName={searchedName(search)} fetchImpl={fetchImpl} />;
  if (path === '/prices') return <PricesPage fetchImpl={fetchImpl} onPick={(tld) => navigate(searchPath(`yourname.${tld}`))} />;
  if (path === '/report-abuse') return <ReportAbusePage fetchImpl={fetchImpl} />;
  if (path === '/legal/terms') return <TermsPage />;
  if (path === '/legal/privacy') return <PrivacyPage />;
  if (path === '/legal/acceptable-use') return <AcceptableUsePage />;
  if (path === '/legal/refunds') return <RefundsPage />;
  if (path === '/legal/cookies') return <CookiesPage />;
  if (path === '/register') return <RegisterScreen fetchImpl={fetchImpl} />;
  if (path === '/verify-email') return <VerifyEmailScreen fetchImpl={fetchImpl} />;
  if (path === '/reset-password') return <ResetPasswordScreen fetchImpl={fetchImpl} />;
  if (path === '/confirm-email-change') return <EmailChangeLinkScreen mode="confirm" fetchImpl={fetchImpl} />;
  if (path === '/revert-email-change') return <EmailChangeLinkScreen mode="revert" fetchImpl={fetchImpl} />;
  if (path === '/cancel-mfa-reset') return <CancelMfaResetScreen fetchImpl={fetchImpl} />;
  if (path === '/sign-in') return <SignInScreen fetchImpl={fetchImpl} onSignedIn={() => navigate(returnPath(search))} />;

  return <Portal path={path} fetchImpl={fetchImpl} navigate={navigate} />;
}

function Portal({ path, fetchImpl, navigate }: { path: string; fetchImpl?: typeof fetch | undefined; navigate: (path: string) => void }) {
  const [state, setState] = useState<SessionState | 'loading'>('loading');
  // The gateway sends the customer back to /billing/payments/{id} (PY-10): the Billing page, showing that payment.
  const [paymentId, setPaymentId] = useState<string | null>(() => paymentIdForPath(path));
  const [screen, setScreen] = useState<Screen>(() => (paymentIdForPath(path) !== null ? 'billing' : (screenForPath(path) ?? 'dashboard')));
  const [attempt, setAttempt] = useState(0);
  const [signingOut, setSigningOut] = useState(false);
  const [mfaEnabled, setMfaEnabled] = useState<boolean | null>(null);
  // Bumped whenever a page changes the cart, so the top-bar count and other pages refresh.
  const [cartVersion, setCartVersion] = useState(0);
  const signedIn = state !== 'loading' && state.kind === 'signed_in';
  // A visitor's / is the public home page, which carries the site's own name.
  usePageInfo(state === 'loading' || state.kind === 'unavailable' ? null : { title: signedIn ? screenTitle(shownScreen(screen, state.session)) : '', description: SITE_DESCRIPTION });
  const notices = useNotices('/api/v1', signedIn, screen, signedIn ? state.session.csrfToken : '', fetchImpl);

  // Unknown addresses show the dashboard under its own address; back/forward follow the address bar.
  useEffect(() => {
    const known = (p: string) => screenForPath(p) !== null || paymentIdForPath(p) !== null;
    if (!known(window.location.pathname) && window.location.pathname === path) window.history.replaceState(null, '', '/');
    const onPop = () => {
      const id = paymentIdForPath(window.location.pathname);
      setPaymentId(id);
      setScreen(id !== null ? 'billing' : (screenForPath(window.location.pathname) ?? 'dashboard'));
    };
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, [path]);

  useEffect(() => {
    let active = true;
    void fetchSession(fetchImpl).then((next) => {
      if (!active) return;
      if (next.kind === 'signed_out') {
        // A visitor at / sees the public landing page; no other portal call is made (PW-4).
        if (path === '/') {
          setState(next);
          return;
        }
        const wanted = screenForPath(path);
        const payment = paymentIdForPath(path);
        if (payment !== null) navigate(`/sign-in?next=${encodeURIComponent(`/billing/payments/${payment}`)}`);
        else navigate(wanted !== null && wanted !== 'dashboard' ? `/sign-in?next=${encodeURIComponent(SCREEN_PATHS[wanted])}` : '/sign-in');
      }
      setState(next);
      if (next.kind === 'signed_in') {
        void fetchMfaStatus(fetchImpl).then((status) => {
          if (active && status) setMfaEnabled(status.totpEnabled);
        });
      }
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, navigate, attempt, path]);

  if (state !== 'loading' && state.kind === 'signed_out' && path === '/') {
    return <LandingPage onSearch={(name) => navigate(searchPath(name))} fetchImpl={fetchImpl} />;
  }
  if (state === 'loading' || state.kind === 'signed_out') {
    return (
      <p className="pc-loading" role="status">
        Loading…
      </p>
    );
  }
  if (state.kind === 'unavailable') {
    return (
      <div className="pc-auth">
        <div className="pc-auth__panel">
          <Alert tone="danger">We could not reach PaxofiCloud. Check your connection and try again.</Alert>
          <Button onClick={() => setAttempt((n) => n + 1)}>Try again</Button>
        </div>
      </div>
    );
  }

  const { session } = state;
  // THREAT-MODEL-IDENTITY §6.33: the server refuses what the role does not allow; the portal only hides it.
  const canOrder = can(session, 'orders.place');
  const canSeeBilling = can(session, 'billing.view');
  const canSeeHosting = can(session, 'hosting.view');
  const nav = NAV.filter((item) => (item.id === 'domains' || item.id === 'hosting' ? canOrder : item.id === 'my-hosting' ? canSeeHosting : item.id === 'billing' ? canSeeBilling : item.id === 'support' ? can(session, 'support.view') : true));
  const shown = shownScreen(screen, session);

  function go(next: Screen) {
    setPaymentId(null);
    setScreen(next);
    if (window.location.pathname !== SCREEN_PATHS[next]) window.history.pushState(null, '', SCREEN_PATHS[next]);
  }

  function openNotice(notice: Notice) {
    if (!notice.read) notices.read(notice.id);
    if (!isArea(notice.area)) return;
    const target = NOTICE_SCREENS[notice.area];
    if ((target === 'billing' && !canSeeBilling) || (target === 'my-hosting' && !canSeeHosting)) return;
    go(target);
  }

  async function handleSignOut() {
    setSigningOut(true);
    const result = await signOut(session.csrfToken, fetchImpl);
    setSigningOut(false);
    // A 401/403 means the session is already gone or unusable here: leave either way.
    if (result.kind !== 'unavailable') navigate('/sign-in');
  }

  return (
    <AppShell
      nav={nav}
      current={shown === 'checkout' ? 'domains' : shown}
      onNavigate={(id) => go(id === 'domains' || id === 'my-domains' || id === 'dns' || id === 'hosting' || id === 'my-hosting' || id === 'billing' || id === 'security' || id === 'support' ? id : 'dashboard')}
      userName={session.fullName}
      userEmail={session.email}
      securityPage="security"
      topbarActions={
        <>
          <NotificationBell state={notices} iconFor={noticeIcon} empty={NO_NOTICES} onOpen={openNotice} onSeeAll={() => go('notifications')} />
          {canOrder && (
            <CartButton
              csrfToken={session.csrfToken}
              fetchImpl={fetchImpl}
              version={cartVersion}
              onChange={() => setCartVersion((v) => v + 1)}
              onCheckout={() => go('checkout')}
              onFindDomains={() => go('domains')}
            />
          )}
        </>
      }
      onSignOut={() => {
        if (!signingOut) void handleSignOut();
      }}
    >
      {shown === 'notifications' && <NotificationsScreen state={notices} about="What happened on your account in the last 90 days. We email you all of it too." empty={NO_NOTICES} iconFor={noticeIcon} onOpen={openNotice} />}
      {shown === 'dashboard' && (
        <DashboardScreen
          fullName={session.fullName}
          mfaEnabled={mfaEnabled ?? true}
          onFindDomain={canOrder ? () => go('domains') : undefined}
          onBilling={canSeeBilling ? () => go('billing') : undefined}
          onMyDomains={() => go('my-domains')}
          onMyHosting={canSeeHosting ? () => go('my-hosting') : undefined}
          canPay={can(session, 'payments.make')}
          csrfToken={session.csrfToken}
          onSetUpMfa={() => go('security')}
          fetchImpl={fetchImpl}
        />
      )}
      {shown === 'domains' && (
        <DomainSearchScreen
          csrfToken={session.csrfToken}
          fetchImpl={fetchImpl}
          onCheckout={() => go('checkout')}
          cartVersion={cartVersion}
          onCartChange={() => setCartVersion((v) => v + 1)}
        />
      )}
      {shown === 'my-domains' && (
        <MyDomainsScreen
          csrfToken={session.csrfToken}
          fetchImpl={fetchImpl}
          onFindDomains={canOrder ? () => go('domains') : undefined}
          canManage={can(session, 'domains.manage')}
          canRenew={canOrder}
          canAutoRenew={can(session, 'payments.make')}
          onBilling={canSeeBilling ? () => go('billing') : undefined}
          mfaEnabled={mfaEnabled ?? false}
        />
      )}
      {shown === 'dns' && (
        <DnsScreen
          csrfToken={session.csrfToken}
          fetchImpl={fetchImpl}
          canManage={can(session, 'domains.manage')}
          mfaEnabled={mfaEnabled ?? false}
          onBilling={canSeeBilling ? () => go('billing') : undefined}
          onFindDomains={canOrder ? () => go('domains') : undefined}
        />
      )}
      {shown === 'hosting' && (
        <HostingScreen
          csrfToken={session.csrfToken}
          fetchImpl={fetchImpl}
          onFindDomains={() => go('domains')}
          onCheckout={() => go('checkout')}
          onCartChange={() => setCartVersion((v) => v + 1)}
        />
      )}
      {shown === 'my-hosting' && (
        <MyHostingScreen csrfToken={session.csrfToken} fetchImpl={fetchImpl} canManage={can(session, 'hosting.manage')} canPoint={can(session, 'domains.manage')} canPay={can(session, 'payments.make')} onOrder={canOrder ? () => go('hosting') : undefined} onBilling={canSeeBilling ? () => go('billing') : undefined} />
      )}
      {shown === 'checkout' && (
        <CheckoutScreen
          csrfToken={session.csrfToken}
          fetchImpl={fetchImpl}
          onBack={() => go('domains')}
          onBilling={() => go('billing')}
          onCartChange={() => setCartVersion((v) => v + 1)}
        />
      )}
      {shown === 'billing' && paymentId !== null && (
        <PaymentReturnScreen key={paymentId} paymentId={paymentId} csrfToken={session.csrfToken} fetchImpl={fetchImpl} onBilling={() => go('billing')} />
      )}
      {shown === 'billing' && paymentId === null && (
        <BillingScreen
          csrfToken={session.csrfToken}
          fullName={session.fullName}
          fetchImpl={fetchImpl}
          canPay={can(session, 'payments.make')}
          canCancel={can(session, 'orders.cancel')}
          canEditDetails={can(session, 'account.billing_details')}
        />
      )}
      {shown === 'support' && <SupportScreen csrfToken={session.csrfToken} fetchImpl={fetchImpl} canManage={can(session, 'support.manage')} />}
      {shown === 'security' && <SecurityScreen csrfToken={session.csrfToken} fetchImpl={fetchImpl} onStatusChange={(status) => setMfaEnabled(status.totpEnabled)} />}
    </AppShell>
  );
}
