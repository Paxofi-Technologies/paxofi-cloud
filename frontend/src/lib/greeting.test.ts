import { describe, expect, it } from 'vitest';
import { alertsLine, greeting, isDaytime, longDay } from './greeting';

describe('greeting', () => {
  it('follows the clock in Lagos, one hour ahead of UTC', () => {
    expect(greeting(new Date('2026-12-28T23:00:00Z'))).toBe('Good morning');
    expect(greeting(new Date('2026-12-29T10:59:59Z'))).toBe('Good morning');
    expect(greeting(new Date('2026-12-29T11:00:00Z'))).toBe('Good afternoon');
    expect(greeting(new Date('2026-12-29T15:59:59Z'))).toBe('Good afternoon');
    expect(greeting(new Date('2026-12-29T16:00:00Z'))).toBe('Good evening');
    expect(greeting(new Date('2026-12-29T22:59:59Z'))).toBe('Good evening');
  });

  it('shows the day picture from 6:00 until "Good evening" in Lagos', () => {
    expect(isDaytime(new Date('2026-12-29T04:59:59Z'))).toBe(false);
    expect(isDaytime(new Date('2026-12-29T05:00:00Z'))).toBe(true);
    expect(isDaytime(new Date('2026-12-29T15:59:59Z'))).toBe(true);
    expect(isDaytime(new Date('2026-12-29T16:00:00Z'))).toBe(false);
  });

  it('names the day in Lagos', () => {
    expect(longDay(new Date('2026-12-29T12:00:00Z'))).toBe('Tuesday 29 December');
    expect(longDay(new Date('2026-12-29T23:30:00Z'))).toBe('Wednesday 30 December');
  });
});

describe('alertsLine', () => {
  it('never says "none" for alerts it could not read', () => {
    expect(alertsLine(null, false)).toBeNull();
    expect(alertsLine(null, true)).toContain('could not be checked');
    expect(alertsLine(0, true)).toContain('could not be checked');
    expect(alertsLine(0, false)).toBe('You have no new alerts.');
    expect(alertsLine(1, false)).toBe('You have 1 new alert.');
    expect(alertsLine(7, false)).toBe('You have 7 new alerts.');
  });
});
