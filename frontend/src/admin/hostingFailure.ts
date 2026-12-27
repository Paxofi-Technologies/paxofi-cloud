import { describeWait, type ApiResult } from '../lib/api';
import { STEP_UP_CODE_WRONG } from './StepUpCode';

const REASONS: Record<string, string> = {
  step_up_failed: STEP_UP_CODE_WRONG,
  invalid: 'Some values are not accepted. Check them and try again.',
  taken: 'That name is already in use. Choose another.',
  changed_elsewhere: 'Someone else changed this while you were working. Close this window and refresh the page to see their change.',
  transition_not_allowed: 'That step is not possible from here. Refresh the page and try again.',
  retired: 'A retired plan can no longer be changed.',
  host_not_allowed: 'That server address is not one of ours. It must end in the address ending shown on this page.',
  no_fresh_reading: 'This server has not answered in the last 30 minutes, so it cannot be opened yet. New servers are checked within a few minutes.',
  own_stop: 'You stopped one of these accounts yourself, so a colleague has to approve deleting it.',
  daily_limit: 'That is more than can still be approved today. Choose fewer, or go on tomorrow.',
  nothing_due: 'There is no renewal invoice that can still be paid, so more time would change nothing.',
  not_found: 'This is not there any more. Refresh the page.',
  prices_incomplete: 'Add every price first.',
  cost_missing: 'Add what each billing period costs us first.',
  no_open_server: 'Open a hosting server first. The plan needs one to run on.',
  package_missing: 'An open server does not have the package used by this plan. Create the package on the server, wait for the next check, then try again.',
};

/** Plain words for a refused hosting change; the codes are fixed (HostingChangeRefused). */
export function hostingFailure(result: ApiResult): string {
  if (result.kind === 'throttled') return `Too many attempts. Try again ${describeWait(result.retryAfterSeconds)}.`;
  if (result.kind === 'rejected') return REASONS[result.code] ?? 'The change could not be saved. Try again.';
  return 'The change could not be saved. Try again.';
}
