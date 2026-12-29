const lagosHour = (now: Date): number => Number(now.toLocaleTimeString('en-GB', { hour: '2-digit', hourCycle: 'h23', timeZone: 'Africa/Lagos' }));

/** Good morning, afternoon or evening in Lagos, like every other time on these screens. */
export function greeting(now: Date): string {
  const hour = lagosHour(now);
  if (hour < 12) return 'Good morning';
  return hour < 17 ? 'Good afternoon' : 'Good evening';
}

/** Which picture goes with the greeting: by day until "Good evening", by night until 6:00. */
export function isDaytime(now: Date): boolean {
  const hour = lagosHour(now);
  return hour >= 6 && hour < 17;
}

/** Such as "Tuesday 29 December". */
export function longDay(now: Date): string {
  const parts = new Intl.DateTimeFormat('en-GB', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'Africa/Lagos' }).formatToParts(now);
  const part = (type: string) => parts.find((p) => p.type === type)?.value ?? '';
  return `${part('weekday')} ${part('day')} ${part('month')}`;
}

/** What the bell knows. Null while it is still being read; a failure is said, never shown as "none". */
export function alertsLine(unread: number | null, failed: boolean): string | null {
  if (failed) return 'Your alerts could not be checked. Try again in a moment.';
  if (unread === null) return null;
  if (unread === 0) return 'You have no new alerts.';
  return unread === 1 ? 'You have 1 new alert.' : `You have ${unread} new alerts.`;
}
