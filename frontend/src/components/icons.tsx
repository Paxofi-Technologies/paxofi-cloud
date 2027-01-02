// Minimal 20px stroke icons drawn for PaxofiCloud. Decorative only (aria-hidden).
const base = { width: 20, height: 20, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 1.8, strokeLinecap: 'round', strokeLinejoin: 'round' } as const;

export const HomeIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z" /></svg>
);
export const GlobeIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9" /><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18" /></svg>
);
export const ServerIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><rect x="3" y="4" width="18" height="7" rx="2" /><rect x="3" y="13" width="18" height="7" rx="2" /><path d="M7 7.5h.01M7 16.5h.01" /></svg>
);
export const CloudIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M7 18h10.5a4.5 4.5 0 0 0 .5-9A6.5 6.5 0 0 0 5.6 10.6 3.8 3.8 0 0 0 7 18Z" /></svg>
);
export const ReceiptIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2z" /><path d="M9 8h6M9 12h6" /></svg>
);
export const LifebuoyIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9" /><circle cx="12" cy="12" r="3.5" /><path d="m5.6 5.6 4 4M14.4 14.4l4 4M18.4 5.6l-4 4M9.6 14.4l-4 4" /></svg>
);
export const ShieldIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M12 3 4 6v6c0 4.5 3.4 8.2 8 9 4.6-.8 8-4.5 8-9V6z" /><path d="m9 12 2 2 4-4" /></svg>
);
export const SearchIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>
);
export const CheckIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="m5 12.5 4.5 4.5L19 7.5" /></svg>
);
export const UsersIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><circle cx="9" cy="8" r="3.5" /><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14a6.5 6.5 0 0 1 3.5 6" /></svg>
);
export const KeyIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><circle cx="8" cy="15" r="4" /><path d="m11 12 9-9M16 7l3 3M14 9l2 2" /></svg>
);
export const TagIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M3 12V4a1 1 0 0 1 1-1h8l9 9-9 9z" /><path d="M7.5 7.5h.01" /></svg>
);
export const UserIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><circle cx="12" cy="8" r="4" /><path d="M4 21a8 8 0 0 1 16 0" /></svg>
);
export const MenuIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M4 6h16M4 12h16M4 18h16" /></svg>
);
export const CloseIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6 6 18" /></svg>
);
export const ChevronDownIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="m6 9 6 6 6-6" /></svg>
);
export const CartIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M3 4h2l2.4 11.2a1.5 1.5 0 0 0 1.5 1.2h8.4a1.5 1.5 0 0 0 1.5-1.2L20.5 8H6.2" /><circle cx="9.5" cy="20" r="1.2" /><circle cx="17" cy="20" r="1.2" /></svg>
);
export const MailIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><rect x="3" y="5" width="18" height="14" rx="2" /><path d="m3 7 9 6 9-6" /></svg>
);
export const PulseIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M3 12h4l2.5-6 5 12 2.5-6h4" /></svg>
);
export const PowerIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M12 3v9" /><path d="M6.3 6.3a8 8 0 1 0 11.4 0" /></svg>
);
export const ListIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01" /></svg>
);
export const TransferIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M4 8h15M15 4l4 4-4 4M20 16H5M9 12l-4 4 4 4" /></svg>
);
export const RenewIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M20 11a8 8 0 0 0-14.3-4L4 9M4 4v5h5M4 13a8 8 0 0 0 14.3 4l1.7-2M20 20v-5h-5" /></svg>
);
export const SlidersIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M4 7h9M17 7h3M4 17h3M11 17h9" /><circle cx="15" cy="7" r="2" /><circle cx="9" cy="17" r="2" /></svg>
);
export const WalletIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M4 7a2 2 0 0 1 2-2h11v3" /><rect x="4" y="8" width="16" height="11" rx="2" /><path d="M16 13.5h.01" /></svg>
);
export const ClockIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9" /><path d="M12 7v5l3 2" /></svg>
);
export const ScreenIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><rect x="3" y="4" width="18" height="12" rx="2" /><path d="M9 20h6M12 16v4" /></svg>
);
export const SignOutIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9" /></svg>
);
export const BellIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M6 9a6 6 0 0 1 12 0c0 6 2.5 7 2.5 8h-17c0-1 2.5-2 2.5-8M10 20.5a2.2 2.2 0 0 0 4 0" /></svg>
);
export const BoldIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M7 5h6a3.5 3.5 0 0 1 0 7H7zM7 12h7a3.5 3.5 0 0 1 0 7H7z" strokeWidth="2.4" /></svg>
);
export const ItalicIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M10 5h7M7 19h7M14 5l-4 14" /></svg>
);
export const NumberedListIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M10 6h11M10 12h11M10 18h11M4 4.5 5.5 4v4.5M3.5 15.5c.4-1.2 2.6-1.2 2.6.3 0 1.2-2.6 2-2.6 3.7h2.8" /></svg>
);
export const PauseIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M9 6v12M15 6v12" /></svg>
);
export const PlayIcon = () => (
  <svg {...base} aria-hidden="true" focusable="false"><path d="M8 5.5v13l10.5-6.5z" /></svg>
);
