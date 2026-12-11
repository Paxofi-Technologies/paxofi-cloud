<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Provisioning;

/**
 * What a member may do with a job that needs staff
 * (THREAT-MODEL-PROVISIONING.md §4.2, PV-27 to PV-30). Each action's rule
 * depends only on the job's last code and uncertain flag, and on whether
 * the member confirmed they checked the registrar account (PV-29, PV-30).
 */
enum StaffJobAction: string
{
    case Retry = 'retry';
    case ApprovePrice = 'approve_price';
    case RegisterAgain = 'register_again';
    case GiveUp = 'give_up';

    public const string NOT_ALLOWED = 'action_not_allowed';
    public const string CONFIRM_REQUIRED = 'confirm_required';
    /** The code a job given up by staff ends with (PV-30). */
    public const string GAVE_UP_CODE = 'staff_gave_up';
    private const array PRICE_CODES = ['loss_hold', 'cost_unknown'];

    /** Null when the action may be taken; otherwise a fixed refusal reason. */
    public function refusal(?string $lastCode, bool $uncertain, bool $confirmed): ?string
    {
        return match ($this) {
            self::Retry => null,
            self::ApprovePrice => !$uncertain && in_array($lastCode, self::PRICE_CODES, true) ? null : self::NOT_ALLOWED,
            self::RegisterAgain => !$uncertain ? self::NOT_ALLOWED : ($confirmed ? null : self::CONFIRM_REQUIRED),
            self::GiveUp => !$uncertain || $confirmed ? null : self::CONFIRM_REQUIRED,
        };
    }

    /**
     * The actions to offer for a job in this condition (PV-32). Those that
     * only need the confirmation are offered; the form asks for it.
     *
     * @return list<self>
     */
    public static function offeredFor(?string $lastCode, bool $uncertain): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $action): bool => $action->refusal($lastCode, $uncertain, true) === null,
        ));
    }

    /** The state the job moves to. */
    public function nextState(): JobState
    {
        return $this === self::GiveUp ? JobState::Failed : JobState::Queued;
    }
}
