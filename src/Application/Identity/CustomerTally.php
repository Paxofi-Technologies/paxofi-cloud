<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity;

/**
 * How many customers we have, for the staff Overview (identity §6.38).
 * Counts only: no id, name or address ever leaves the query.
 *
 * A customer is a sign-up (an identity; staff are kept apart in
 * staff_members) with a confirmed email, so active or suspended. Sign-ups
 * that own an account on the hosting test list (HO-94) are left out of every
 * figure but `testLeftOut`, so a test run never reads as growth.
 */
final readonly class CustomerTally
{
    public function __construct(
        /** Confirmed sign-ups, active or suspended, test accounts left out. */
        public int $customers,
        /** Of those, the ones who signed up on or after the start of this month in Lagos. */
        public int $newThisMonth,
        /** Of those, the ones whose own account has an order that was paid. */
        public int $paid,
        /** Of those, the ones whose sign-in is suspended. */
        public int $suspended,
        /** Sign-ups that never confirmed their email; not customers yet. */
        public int $unconfirmed,
        /** Sign-ups left out of every figure above because they own a test account. */
        public int $testLeftOut,
    ) {
    }
}
