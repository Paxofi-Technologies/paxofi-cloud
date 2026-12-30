<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Support;

enum TicketStatus: string
{
    /** Waiting for us. */
    case Open = 'open';
    /** Waiting for the customer. */
    case Answered = 'answered';
    case Closed = 'closed';
}
