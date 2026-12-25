import type { OrderLevel } from './adminApi';

/** The "New domain orders" settings in words (THREAT-MODEL-OPERATING-SWITCHES OS-14). */
export const ORDER_LEVEL_NAMES: Record<OrderLevel, string> = { on: 'On', backup: 'Backup only', off: 'Off', paused: 'Paused' };
