import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { AppShell } from './AppShell';

const nav = [
  { id: 'home', label: 'Overview', icon: <span /> },
  { id: 'costs', label: 'Domain costs', icon: <span /> },
  { id: 'later', label: 'Billing', icon: <span />, comingIn: 'Soon' },
];

function shell(onNavigate = vi.fn()) {
  render(
    <AppShell nav={nav} current="home" onNavigate={onNavigate} userName="Ada" userEmail="ada@example.ng" securityPage="costs" onSignOut={vi.fn()} envLabel="Staff console">
      <p>Page</p>
    </AppShell>,
  );
  return onNavigate;
}

const isOpen = () => document.querySelector('.pc-shell')?.classList.contains('pc-shell--menu-open') ?? false;

describe('AppShell sidebar drawer (phones)', () => {
  it('opens from the menu button and closes when a page is chosen', async () => {
    const user = userEvent.setup();
    const onNavigate = shell();
    const menu = screen.getByRole('button', { name: 'Open menu' });
    expect(menu).toHaveAttribute('aria-controls', 'pc-sidebar');
    expect(menu).toHaveAttribute('aria-expanded', 'false');

    await user.click(menu);
    expect(isOpen()).toBe(true);
    expect(menu).toHaveAttribute('aria-expanded', 'true');
    expect(screen.getByRole('button', { name: 'Close menu' })).toHaveFocus();

    await user.click(screen.getByRole('button', { name: 'Domain costs' }));
    expect(onNavigate).toHaveBeenCalledWith('costs');
    expect(isOpen()).toBe(false);
  });

  it('closes on Escape, the close button and the backdrop, and returns focus to the menu button', async () => {
    const user = userEvent.setup();
    shell();
    const menu = screen.getByRole('button', { name: 'Open menu' });

    await user.click(menu);
    await user.keyboard('{Escape}');
    expect(isOpen()).toBe(false);
    expect(menu).toHaveFocus();

    await user.click(menu);
    await user.click(screen.getByRole('button', { name: 'Close menu' }));
    expect(isOpen()).toBe(false);
    expect(menu).toHaveFocus();

    await user.click(menu);
    const backdrop = document.querySelector('.pc-shell__backdrop');
    expect(backdrop).not.toBeNull();
    await user.click(backdrop as Element);
    expect(isOpen()).toBe(false);
    expect(document.querySelector('.pc-shell__backdrop')).toBeNull();
  });

  it('keeps an area that is not built yet closed and unselectable', async () => {
    const user = userEvent.setup();
    const onNavigate = shell();
    await user.click(screen.getByRole('button', { name: 'Open menu' }));
    await user.click(screen.getByRole('button', { name: /Billing/ }));
    expect(onNavigate).not.toHaveBeenCalled();
    expect(isOpen()).toBe(true);
    expect(screen.getByText('Staff console')).toBeInTheDocument();
  });
});

describe('AppShell menu groups (dropdowns)', () => {
  const grouped = [
    { id: 'home', label: 'Overview', icon: <span /> },
    {
      id: 'api',
      label: 'API providers',
      icon: <span />,
      children: [
        { id: 'registrars', label: 'Domain registrars', icon: <span /> },
        { id: 'servers', label: 'Server providers', icon: <span /> },
      ],
    },
  ];

  function render2(current: string, onNavigate = vi.fn()) {
    const view = render(
      <AppShell nav={grouped} current={current} onNavigate={onNavigate} userName="Ada" userEmail="ada@example.ng" securityPage="costs" onSignOut={vi.fn()}>
        <p>Page</p>
      </AppShell>,
    );
    return { onNavigate, view };
  }

  it('starts closed when no page inside it is open, and opens and closes on click', async () => {
    const user = userEvent.setup();
    const { onNavigate } = render2('home');
    const toggle = screen.getByRole('button', { name: 'API providers' });
    expect(toggle).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByRole('button', { name: 'Domain registrars' })).toBeNull();

    await user.click(toggle);
    expect(toggle).toHaveAttribute('aria-expanded', 'true');
    expect(screen.getByRole('list', { name: 'API providers' })).toBeVisible();
    expect(onNavigate).not.toHaveBeenCalled();

    await user.click(screen.getByRole('button', { name: 'Server providers' }));
    expect(onNavigate).toHaveBeenCalledWith('servers');

    await user.click(toggle);
    expect(toggle).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByRole('button', { name: 'Server providers' })).toBeNull();
  });

  it('starts open on one of its pages, closes when navigation leaves it, and opens by itself when navigation lands inside it', async () => {
    const user = userEvent.setup();
    const { view } = render2('registrars');
    const at = (current: string) =>
      view.rerender(
        <AppShell nav={grouped} current={current} onNavigate={vi.fn()} userName="Ada" userEmail="ada@example.ng" securityPage="costs" onSignOut={vi.fn()}>
          <p>Page</p>
        </AppShell>,
      );
    const toggle = screen.getByRole('button', { name: 'API providers' });
    expect(toggle).toHaveAttribute('aria-expanded', 'true');
    expect(screen.getByRole('button', { name: 'Domain registrars' })).toHaveAttribute('aria-current', 'page');

    at('home');
    expect(toggle).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByRole('button', { name: 'Domain registrars' })).toBeNull();

    await user.click(toggle);
    expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await user.click(toggle);
    expect(toggle).toHaveAttribute('aria-expanded', 'false');
    at('servers');
    expect(toggle).toHaveAttribute('aria-expanded', 'true');
    expect(screen.getByRole('button', { name: 'Server providers' })).toHaveAttribute('aria-current', 'page');
  });

  it('marks a closed group that holds the current page', async () => {
    const user = userEvent.setup();
    render2('servers');
    const toggle = screen.getByRole('button', { name: 'API providers' });
    await user.click(toggle);
    expect(toggle).toHaveAttribute('aria-expanded', 'false');
    expect(toggle).toHaveClass('pc-nav__item--within');
  });

  it('keeps one group open at a time, and a closed group cannot be reached by keyboard', async () => {
    const user = userEvent.setup();
    const twoGroups = [
      ...grouped,
      { id: 'cat', label: 'Catalogue', icon: <span />, children: [{ id: 'costs', label: 'Domain costs', icon: <span /> }] },
    ];
    render(
      <AppShell nav={twoGroups} current="home" onNavigate={vi.fn()} userName="Ada" userEmail="ada@example.ng" securityPage="costs" onSignOut={vi.fn()}>
        <p>Page</p>
      </AppShell>,
    );
    const api = screen.getByRole('button', { name: 'API providers' });
    const cat = screen.getByRole('button', { name: 'Catalogue' });
    await user.click(api);
    expect(api).toHaveAttribute('aria-expanded', 'true');
    await user.click(cat);
    expect(cat).toHaveAttribute('aria-expanded', 'true');
    expect(api).toHaveAttribute('aria-expanded', 'false');
    const closedPanel = document.getElementById('pc-nav-group-api-pages')?.parentElement;
    expect(closedPanel).toHaveAttribute('inert');
    expect(closedPanel).toHaveAttribute('data-open', 'false');
    expect(document.getElementById('pc-nav-group-cat-pages')?.parentElement).not.toHaveAttribute('inert');
  });
});

describe('AppShell account menu', () => {
  it('keeps signing out behind the picture, with the security page beside it', async () => {
    const user = userEvent.setup();
    const onSignOut = vi.fn();
    const onNavigate = vi.fn();
    render(
      <AppShell nav={nav} current="home" onNavigate={onNavigate} userName="Ada" userEmail="ada@example.ng" securityPage="costs" onSignOut={onSignOut}>
        <p>Page</p>
      </AppShell>,
    );
    const button = screen.getByRole('button', { name: 'Account menu, Ada' });
    expect(button).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByRole('button', { name: 'Sign out' })).toBeNull();

    await user.click(button);
    expect(screen.getByRole('group', { name: 'Your account' })).toHaveTextContent('ada@example.ng');
    await user.keyboard('{Escape}');
    expect(screen.queryByRole('button', { name: 'Sign out' })).toBeNull();
    expect(button).toHaveFocus();

    await user.click(button);
    await user.click(screen.getByText('Page'));
    expect(screen.queryByRole('button', { name: 'Sign out' })).toBeNull();

    await user.click(button);
    await user.click(screen.getByRole('button', { name: 'Sign-in and security' }));
    expect(onNavigate).toHaveBeenCalledWith('costs');
    expect(onSignOut).not.toHaveBeenCalled();

    await user.click(button);
    await user.click(screen.getByRole('button', { name: 'Sign out' }));
    expect(onSignOut).toHaveBeenCalledTimes(1);
  });
});

describe('AppShell counts beside pages (identity §6.39)', () => {
  function withBadges(support: number, orders: number) {
    render(
      <AppShell
        nav={[
          { id: 'home', label: 'Overview', icon: <span /> },
          { id: 'support', label: 'Support', icon: <span />, badge: { count: support, label: `${support} tickets waiting for an answer` } },
          { id: 'orders', label: 'Orders', icon: <span />, badge: { count: orders, label: `${orders} orders waiting for staff` } },
        ]}
        current="home"
        onNavigate={vi.fn()}
        userName="Ada"
        userEmail="ada@example.ng"
        securityPage="home"
        onSignOut={vi.fn()}
      >
        <p>Page</p>
      </AppShell>,
    );
  }

  it('shows the count and reads the whole sentence as part of the page name', () => {
    withBadges(3, 0);

    const support = screen.getByRole('button', { name: 'Support, 3 tickets waiting for an answer' });
    expect(support.querySelector('.pc-nav__badge')).toHaveTextContent('3');
    expect(support.querySelector('.pc-nav__badge')).toHaveAttribute('aria-hidden', 'true');
  });

  it('shows nothing at zero', () => {
    withBadges(0, 0);

    expect(screen.getByRole('button', { name: 'Support' })).toBeInTheDocument();
    expect(document.querySelector('.pc-nav__badge')).toBeNull();
  });

  it('caps a long queue at 99+ but still reads the real number', () => {
    withBadges(1, 250);

    const orders = screen.getByRole('button', { name: 'Orders, 250 orders waiting for staff' });
    expect(orders.querySelector('.pc-nav__badge')).toHaveTextContent('99+');
  });
});
