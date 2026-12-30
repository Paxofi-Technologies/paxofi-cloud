import type { OrderLevel } from './adminApi';

/** The settings of switches that are not only on or off, in words (THREAT-MODEL-OPERATING-SWITCHES OS-14, OS-25). */
export const ORDER_LEVEL_NAMES: Record<OrderLevel, string> = { on: 'On', backup: 'Backup only', test: 'Test customers only', off: 'Off', paused: 'Paused' };
