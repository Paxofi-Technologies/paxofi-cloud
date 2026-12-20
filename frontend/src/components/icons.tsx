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
