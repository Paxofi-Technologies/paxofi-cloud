import { describeWait, type ApiResult } from '../lib/api';
import { STEP_UP_CODE_WRONG } from './StepUpCode';

/** Plain-language text for a refused switch action. */
export function switchRefusal(result: ApiResult): string {
  switch (result.kind) {
    case 'throttled':
      return `Too many attempts. Try again in ${describeWait(result.retryAfterSeconds)}.`;
    case 'invalid':
      return 'Some values are not accepted. Check them; a reason is one line of up to 500 characters.';
    case 'rejected':
      switch (result.code) {
        case 'step_up_required':
          return STEP_UP_CODE_WRONG;
        case 'second_person_required':
          return 'You asked for this, so a different staff member must approve it.';
        case 'not_requester':
          return 'Only the person who asked can withdraw this request.';
        case 'already_on':
          return 'This switch is already on.';
        case 'already_off':
          return 'This switch is already off.';
        case 'already_set':
          return 'It already has that setting.';
        case 'request_pending':
          return 'Someone has already asked for a change here. Approve or wait for that request instead.';
        case 'request_expired':
          return 'This request is more than 24 hours old and has expired. Ask again if it is still needed.';
        case 'request_not_found':
          return 'This request is no longer waiting: it was approved, cancelled or cancelled by a turn-off.';
        case 'switch_unavailable':
          return 'This registrar is not ready for this yet, so the switch cannot be turned on.';
        case 'switch_not_ready':
          return 'First add the emails that belong to Paxofi or are shared, on the Existing domains page. Then ask again.';
        case 'customer_not_found':
          return 'No customer found with this email who has confirmed it and has exactly one account.';
        case 'already_listed':
          return 'This customer is on the list already.';
        case 'list_full':
          return 'The list is full. Remove someone first.';
        case 'permission_denied':
          return 'Your roles do not include changing switches.';
        default:
          return 'Something went wrong. Please try again.';
      }
    default:
      return 'We could not reach PaxofiCloud. Check your connection and try again.';
  }
}
